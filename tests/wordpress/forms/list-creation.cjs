/** Test the actual list admin markup and installed assets without loading a live website. */
const {chromium} = require('playwright');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {join} = require('node:path');

async function main() {
    assert.equal(process.env.YT_NEWS_DISPOSABLE, 'yes');
    const browser = await chromium.launch({executablePath:process.env.CHROMIUM_PATH});
    try {
        const page = await browser.newPage();
        await page.route('**/*', route => route.abort());
        page.setDefaultTimeout(4000);
        const assets = 'wp-content/plugins/yt-news/assets/';
        const html = readFileSync('lists.html', 'utf8');
        await page.setContent('<!doctype html><html><body class="wp-admin wp-core-ui"><main id="wpbody-content">'+html+'</main></body></html>');
        for (const style of ['common','forms','list-tables']) {
            await page.addStyleTag({path:join(process.env.YT_NEWS_WP_CORE,'wp-admin/css',style+'.css')});
        }
        await page.addStyleTag({path:join(process.env.YT_NEWS_WP_CORE,'wp-includes/css/buttons.css')});
        await page.addStyleTag({path:assets+'admin-tabs.css'});
        await page.addScriptTag({path:assets+'list-notice.js'});
        const title = page.locator('#yt-news-title');
        const language = page.locator('#yt-locale');
        const notice = page.locator('#yt-notice');
        assert.equal(await page.locator('#yt-controller').inputValue(), 'Disposable');
        await title.fill('Weekly $& Co');
        assert.match(await notice.inputValue(), /^I agree to receive Weekly \$& Co by email/);
        await language.selectOption('nl');
        assert.match(await notice.inputValue(), /^Ik ga ermee akkoord dat ik Weekly \$& Co/);
        await notice.fill('A custom notice');
        await language.selectOption('en');
        await title.fill('Custom weekly');
        assert.equal(await notice.inputValue(), 'A custom notice');
        assert.equal(await page.locator('form').first().evaluate(node=>node.checkValidity()),true);
        const action = page.getByRole('link', {name:'Add consent notice'});
        assert.match(await action.getAttribute('href'), /edit_list=\d+/);
        for (const width of [320,402,768,1024]) {
            await page.setViewportSize({width,height:900});
            const result=await page.locator('.ytn-mailing-lists').evaluate(table=>{
                const buttons=Array.from(table.querySelectorAll('.button'));
                const cells=Array.from(table.querySelectorAll('td'));
                return {
                    display:getComputedStyle(table).display,
                    labelled:cells.every(cell=>cell.dataset.label===table.rows[0].cells[cell.cellIndex].textContent),
                    fits:table.getBoundingClientRect().right<=window.innerWidth+1 &&
                        cells.every(cell=>cell.scrollWidth<=cell.clientWidth+1),
                    tap:buttons.every(button=>button.getBoundingClientRect().height>=44)
                };
            });
            assert.equal(result.display,width<=782?'block':'table');
            assert.ok(result.labelled && result.fits,'List cells fit and have matching headers at '+width);
            if(width<=782) assert.ok(result.tap,'Mobile actions at '+width);
        }
        console.log('PASS WordPress list markup, English and Dutch suggestions, custom text and four viewport widths');
    } finally { await browser.close(); }
}
main().catch(err=>{ console.error(err); process.exitCode=1; });
