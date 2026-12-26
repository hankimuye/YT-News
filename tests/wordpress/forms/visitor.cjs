/** Offline checks of the opt-in and withdrawal responses captured by the paired WordPress runner. */
const {chromium} = require('playwright');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');

const screens = [
    {name:'confirm', action:'yt_news_confirm_subscription', label:'Confirmation code',
     preview:'Review subscription', buttons:[['Confirm my subscription','confirm','yes']]},
    {name:'withdraw', action:'yt_news_unsubscribe', label:'Unsubscribe code',
     preview:'View unsubscribe options', buttons:[['Unsubscribe from this list','scope','list'],
                                                ['Unsubscribe from all newsletters','scope','all']]}
];
let stage = 'setup';

async function tab(page, target) {
    await page.keyboard.press('Tab');
    assert.ok(await target.evaluate(node => node.matches(':focus-visible') &&
        getComputedStyle(node).outlineStyle !== 'none'));
}

async function check(context, screen, entry) {
    const file = screen.name + (entry ? '-entry.html' : '.html');
    stage = file + ' loading';
    const html = readFileSync(file, 'utf8');
    const url = 'https://rc1.example.org/wp-admin/admin-post.php?action=' + screen.action;
    const page = await context.newPage();
    let blocked = 0;
    await page.route('**/*', route => {
        const request = route.request();
        if (request.method() === 'GET' && request.url().split('#')[0] === url)
            return route.fulfill({contentType:'text/html; charset=utf-8', body:html});
        if (request.method() === 'GET' && request.resourceType() === 'stylesheet' &&
            /^https:\/\/rc1\.example\.org\/wp-content\/themes\/rc-stub\/css\/theme\.css\?v=\d+$/.test(request.url()))
            return route.fulfill({contentType:'text/css',body:
                'body{margin:0} .uk-container{padding:16px}.uk-input{width:100%;height:44px;box-sizing:border-box} .uk-button{max-width:100%}'});
        ++blocked;
        return route.abort();
    });
    await page.goto(url);
    stage = file + ' defaults';
    assert.equal(await page.locator('form').count(), 1);
    assert.ok(await page.locator('form').evaluate((form, url) =>
        form.action === url && form.method === 'post' && window.actions.length === 0, url));
    assert.equal(await page.getByRole('link',{name:'Contact the website owner'}).count(), 1);
    const buttons = entry ? [[screen.preview]] : screen.buttons;
    assert.equal(await page.getByRole('button').count(), buttons.length);
    if (entry) {
        const code = page.getByRole('textbox',{name:screen.label});
        assert.ok(await code.evaluate(node => node.required && node.value === '' &&
            node.validity.valueMissing && node.form.elements.step.value === 'preview'));
        await tab(page, code);
    } else {
        assert.ok(await page.getByRole('heading',{name:'Één nieuwsbrief', exact:true}).isVisible());
        if (screen.name === 'confirm') {
            assert.equal(await page.locator('section[lang="nl"] blockquote').innerText(), 'Ik ontvang deze testbrief.');
            assert.ok(await page.getByText('Consent notice version 1',{exact:true}).isVisible());
        }
    }
    for (const [name, field, value] of buttons) {
        stage = file + ' keyboard ' + name;
        await tab(page, page.getByRole('button',{name, exact:true}));
        if (!entry) {
            await page.keyboard.press('Enter');
            assert.deepEqual(await page.evaluate(() => window.actions.splice(0)), [[screen.name, field, value]]);
        }
    }
    for (const width of [320,402,1024]) {
        stage = file + ' layout ' + width;
        await page.setViewportSize({width,height:800});
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth &&
            Array.from(document.querySelectorAll('button, input:not([type=hidden])')).every(node => {
                const box = node.getBoundingClientRect();
                return box.left >= 0 && box.right <= innerWidth && box.height >= 44 &&
                    node.scrollWidth <= node.clientWidth + 1;
            })));
    }
    if (entry) {
        // A new document load runs the fragment handler, unlike changing the hash on an open page.
        stage = file + ' fragment';
        await page.goto('about:blank');
        await page.goto(url + '#' + 'X'.repeat(96));
        assert.equal(page.url(), url);
        assert.deepEqual(await page.evaluate(() => window.actions), [['preview',true]]);
    }
    assert.equal(blocked, 0);
    await page.close();
}

async function main() {
    assert.equal(process.env.YT_NEWS_DISPOSABLE, 'yes');
    assert.equal(process.cwd(), process.env.YT_NEWS_WP_WORK);
    const browser = await chromium.launch({executablePath:process.env.CHROMIUM_PATH});
    try {
        const context = await browser.newContext({offline:true, serviceWorkers:'block'});
        context.setDefaultTimeout(4000);
        // Record only the chosen action. Neither submission path sends a request or logs form data.
        await context.addInitScript(() => {
            window.actions = [];
            HTMLFormElement.prototype.submit = function() {
                const code = this.elements.token;
                window.actions.push([this.elements.step.value, location.hash === '' &&
                    code.type === 'hidden' && code.value === 'X'.repeat(96)]);
            };
            document.addEventListener('submit', event => {
                event.preventDefault();
                const button = event.submitter;
                window.actions.push([event.target.elements.step.value, button.name, button.value]);
            });
        });
        for (const screen of screens) {
            await check(context, screen, true);
            await check(context, screen, false);
        }
        console.log('PASS Visitor review links, notice, keyboard choices and layouts at 320, 402 and 1024 pixels');
    } finally { await browser.close(); }
}
main().catch(() => { console.error('FAIL Visitor browser ' + stage); process.exitCode = 1; });
