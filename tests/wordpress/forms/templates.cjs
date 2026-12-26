/** Offline browser checks against markup produced by the isolated WordPress template workflow. */
const {chromium}=require('playwright');
const {readFileSync}=require('node:fs');
const {join}=require('node:path');
const assert=require('node:assert/strict');

async function main() {
    assert.equal(process.env.YT_NEWS_DISPOSABLE,'yes');
    assert.equal(process.env.RC_WIZARD,'yes');
    const browser=await chromium.launch({executablePath:process.env.CHROMIUM_PATH});
    try {
        for (const screen of ['save','use']) {
            const page=await browser.newPage();
            page.setDefaultTimeout(4500);
            await page.route('**/*',route=>route.abort());
            const html=readFileSync('template-'+screen+'.html','utf8');
            await page.setContent('<!doctype html><html><body class="wp-admin wp-core-ui"><main id="wpbody-content">'+html+'</main></body></html>');
            for (const path of ['wp-admin/css/common.css','wp-admin/css/forms.css','wp-includes/css/buttons.css']) {
                await page.addStyleTag({path:join(process.env.YT_NEWS_WP_CORE,path)});
            }
            const assets='wp-content/plugins/yt-news/assets/';
            for (const path of ['admin-tabs.css','templates.css']) await page.addStyleTag({path:assets+path});
            await page.addScriptTag({path:assets+'templates.js'});
            const wrapper=page.locator('.ytn-templates').first();
            const form=page.locator('form.ytn-template-form').first();
            const groups=form.locator('fieldset.ytn-article-group');
            const title=form.locator('[name="'+(screen==='save'?'name':'title')+'"]');
            assert.ok(await wrapper.isVisible() && await form.isVisible() && await title.isVisible(),screen+' screen');
            await title.fill('Practice edition');
            if (screen==='use') {
                assert.equal(await groups.count(),1);
                assert.equal(await form.locator('[name="rules[0][heading]"]').inputValue(),'News');
                assert.equal(await form.locator('[name="rules[0][count]"]').inputValue(),'2');
            }
            const before=await groups.count();
            const add=form.locator('.ytn-add-group');
            await add.focus();
            await page.keyboard.press('Enter');
            assert.equal(await groups.count(),before+1);
            const added=groups.last();
            assert.ok(await added.isVisible());
            await added.locator('select[data-field="mode"]').selectOption('manual');
            const picker=added.locator('select.ytn-post-picker');
            const ids=added.locator('input[data-field="ids"]');
            const choices=await picker.evaluate(node=>Array.from(node.options,opt=>opt.value).filter(v=>/^[1-9]\d*$/.test(v)));
            assert.ok(choices.length>=2);
            for (const id of choices.slice(0,2)) {
                await picker.selectOption(id);
                await added.locator('.ytn-pick-post').click();
            }
            assert.equal(await ids.inputValue(),choices.slice(0,2).join(','));
            await added.locator('.ytn-picked li').nth(1).locator('.ytn-up').click();
            assert.equal(await ids.inputValue(),choices[1]+','+choices[0]);
            for (const width of [320,402,768,1200]) {
                await page.setViewportSize({width,height:900});
                assert.ok(await wrapper.evaluate(node=>node.getBoundingClientRect().right<=window.innerWidth+1 &&
                    node.scrollWidth<=node.clientWidth+1),screen+' fits at '+width);
            }
            await added.locator('.ytn-picked li').first().locator('.ytn-remove').click();
            assert.equal(await ids.inputValue(),choices[0]);
            await added.locator('.ytn-remove-group').focus();
            await page.keyboard.press('Enter');
            assert.equal(await groups.count(),before);
            assert.equal(await title.inputValue(),'Practice edition');
            await page.close();
        }
        console.log('PASS Template controls fit four widths with keyboard group changes and manual article selection, ordering and removal');
    } finally { await browser.close(); }
}
main().catch(error=>{console.error(error);process.exitCode=1;});
