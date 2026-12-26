/** Run the dashboard forms from the disposable WordPress process. No network. */
const {chromium}=require('playwright');
const {readFileSync}=require('node:fs');
const {join}=require('node:path');
const assert=require('node:assert/strict');

async function main(){
    assert.equal(process.env.YT_NEWS_DISPOSABLE,'yes');
    assert.equal(process.env.RC_WIZARD,'yes');
    const browser=await chromium.launch({executablePath:process.env.CHROMIUM_PATH});
    try {
        const page=await browser.newPage();
        page.setDefaultTimeout(4000);
        await page.route('**/*',r=>r.abort());
        const wp=process.env.YT_NEWS_WP_CORE;
        const assets='wp-content/plugins/yt-news/assets/';
        for (const step of ['welcome','list','contact','draft']) {
            const html=readFileSync('wizard-'+step+'.html','utf8');
            await page.setContent('<!doctype html><html><body class="wp-admin wp-core-ui"><main id="wpbody-content">'+html+'</main></body></html>');
            for (const path of ['wp-admin/css/common.css','wp-admin/css/forms.css','wp-includes/css/buttons.css']) {
                await page.addStyleTag({path:join(wp,path)});
            }
            for (const path of ['admin-tabs.css','setup-wizard.css']) await page.addStyleTag({path:assets+path});
            const wizard=page.locator('.ytn-wizard[data-step="'+step+'"]');
            const form=page.locator('form.ytn-wizard-primary');
            const skip=page.locator('form.ytn-wizard-skip').getByRole('button');
            assert.ok(await wizard.isVisible() && await form.isVisible() && await skip.isVisible(),step);
            for (const width of [320,402,768,1200]) {
                await page.setViewportSize({width,height:800});
                assert.ok(await wizard.evaluate(node=>node.getBoundingClientRect().right<=window.innerWidth+1 &&
                    node.scrollWidth<=node.clientWidth+1),step+' fits at '+width);
            }
            if (step==='list') {
                await page.addScriptTag({path:assets+'list-notice.js'});
                await form.locator('#yt-news-title').fill('Monthly');
                await form.locator('#yt-locale').selectOption('nl');
                assert.match(await form.locator('#yt-notice').inputValue(),/^Ik ga ermee akkoord dat ik Monthly/);
            }
            // Exercise Skip with required fields empty, including keyboard activation.
            await form.evaluate(node=>{
                for (const input of node.querySelectorAll('[required]')) input.value='';
            });
            await page.evaluate(()=>{
                window.submitted='';
                document.onsubmit=event=>{
                    event.preventDefault();
                    window.submitted=new FormData(event.target).get('task');
                };
            });
            await skip.focus();
            await page.keyboard.press('Enter');
            assert.equal(await page.evaluate(()=>window.submitted),'skip',step+' keyboard skip');
        }
        console.log('PASS All four wizard screens fit four widths and support keyboard skip with empty required fields');
    } finally { await browser.close(); }
}
main().catch(err=>{console.error(err);process.exitCode=1;});
