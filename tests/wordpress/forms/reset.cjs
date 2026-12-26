/** Check only captured maintenance markup. No requests to a WordPress site. */
const {chromium} = require('playwright');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {join} = require('node:path');
let stage='startup';
async function main() {
    assert.equal(process.env.YT_NEWS_DISPOSABLE, 'yes');
    assert.equal(process.cwd(),process.env.YT_NEWS_WP_WORK);
    const browser=await chromium.launch({executablePath:process.env.CHROMIUM_PATH});
    try {
        const page=await browser.newPage({offline:true});
        await page.route('**/*',route=>route.abort());
        page.setDefaultTimeout(4000);
        await page.setContent('<!doctype html><body class="wp-admin wp-core-ui"><div class="wrap ytn-maintenance">'
            +readFileSync('reset.html','utf8')+'</div></body>');
        for (const style of ['wp-admin/css/common','wp-admin/css/forms','wp-includes/css/buttons']) {
            await page.addStyleTag({path:join(process.env.YT_NEWS_WP_CORE,style+'.css')});
        }
        await page.addStyleTag({path:'wp-content/plugins/yt-news/assets/admin-tabs.css'});
        const ack=page.getByRole('checkbox');
        const field=page.getByRole('textbox',{name:/Type RESET YT NEWS/});
        const submit=page.getByRole('button',{name:'Delete all YT News test data'});
        stage='empty controls';
        assert.equal(await ack.isChecked(),false);
        assert.equal(await field.inputValue(),'');
        await page.evaluate(()=>{
            window.attempts=0;
            document.addEventListener('submit',e=>{ e.preventDefault(); window.attempts++; });
        });
        for (const width of [320,402,1024]) {
            stage='layout '+width;
            await page.setViewportSize({width,height:800});
            assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth &&
                [...document.querySelectorAll('button, input:not([type=hidden])')].every(node=>{
                    const box=node.getBoundingClientRect();
                    return box.left>=0 && box.right<=innerWidth;
                })));
        }
        stage='native confirmation';
        await submit.click();
        await field.fill('RESET YT NEWS');
        await submit.click();
        await ack.check();
        await field.fill('RESET');
        await submit.click();
        assert.equal(await page.evaluate(()=>window.attempts),0);
        await field.fill('RESET YT NEWS');
        await page.keyboard.press('Tab');
        assert.ok(await submit.evaluate(node=>node.matches(':focus-visible')));
        await page.keyboard.press('Enter');
        assert.equal(await page.evaluate(()=>window.attempts),1);
        console.log('PASS Reset confirmation and keyboard controls at 320, 402 and 1024 pixels');
    } finally { await browser.close(); }
}
main().catch(()=>{console.error('FAIL Reset browser '+stage);process.exitCode=1;});
