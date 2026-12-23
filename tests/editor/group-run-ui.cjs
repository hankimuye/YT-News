/* Offline unit tests. Feed rendered PHP forms into the real controller using small UI and timer doubles. */
'use strict';
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const vm = require('node:vm');
const path = require('node:path');
const fixture = path.join(__dirname, 'group-run-fixture.php');
const run = params => JSON.parse(execFileSync(process.env.YT_NEWS_PHP || 'php', [fixture],
    {input: JSON.stringify(params), encoding: 'utf8'}));
const attrs = source => Object.fromEntries([...source.matchAll(/([a-z_-]+)="([^"]*)"/g)].map(m => [m[1],m[2]]));
const element = props => Object.assign({
    addEventListener(event, fn) { this[event] = fn; },
    focus() { this.focused = true; },
    querySelector(key) { return this[key]; },
}, props);

let passed = 0;
function check(name, value) {
    assert.ok(value, name);
    console.log('PASS', name);
    passed++;
}

function harness({size=12, locale='en', scenario='', initial=null, delay=false, error='', script=true}={}) {
    const audience = Math.min(size + 2, 1000);
    const view = run({size,audience,locale,state:initial});
    assert.equal(view.status,200);
    assert.deepEqual(view.calls,[]);
    const html = view.body;
    const fields = {};
    for (let tag of html.matchAll(/<input [^>]+>/g)) {
        const field = attrs(tag[0]);
        fields[field.name] = field.value;
    }
    const action = attrs(html.match(/<form [^>]+>/)[0]).action;
    const ack = element({checked:false});
    const first = {textContent:'selected'};
    const later = Array.from(html.matchAll(/data-batch="later"/g), () => element({dataset:{batch:'later'},small:{}}));
    const review = element({querySelectorAll() {return later;}, '[data-batch=now] small':first});
    const labels = attrs(html.match(/<section hidden id="ytn-run"[^>]*>/)[0]);
    const bar = attrs(html.match(/<progress [^>]+>/)[0]);
    const panel = element({hidden:true, dataset:Object.fromEntries(Object.entries(labels)
        .filter(([key]) => key.startsWith('data-')).map(([key,v])=>[key.substring(5),v])),
        progress:{value:Number(bar.value),max:Number(bar.max)},button:element(),a:{hidden:true},'[role=status]':{}});
    const form = element({elements:{namedItem:()=>ack},button:{},action:{name:'action'},
        getAttribute:key=>key==='action'?action:null,reportValidity:()=>ack.checked});
    const ids = {'yt-news-send-group':form,'ytn-run':panel,'ytn-review':review,'ytn-count':{},'ytn-note':{},'ytn-scope':{}};
    const timers = new Map();
    let state = initial, now=1800000000, release, posts=0;
    const calls = [];
    const window = element({URLSearchParams,AbortController,scrollTo(){}});
    window.FormData = class extends URLSearchParams { constructor(source){assert.equal(source, form); super(fields);} };
    window.fetch = async (url, options) => {
        assert.equal(url, 'https://example.invalid/wp-admin/admin-post.php');
        assert.equal(options.method, 'POST');
        assert.equal(options.redirect, 'error');
        assert.equal(options.referrerPolicy, 'no-referrer');
        const submitted=Object.fromEntries(options.body);
        assert.equal(submitted.run, 'yes');
        assert.equal(submitted.ack, 'yes');
        assert.equal(submitted.issued, fields.issued);
        assert.equal(submitted.request, fields.request);
        assert.ok(!JSON.stringify(submitted).includes('@'));
        posts++;
        const reply=run({fields:submitted, size, audience, locale, state, time:now, case:posts===1?scenario:''});
        state=reply.state;
        calls.push(...reply.calls);
        if (delay) await new Promise(resolve=>{release=resolve;});
        if (error==='network') throw Error('lost');
        return {ok:reply.status===200 && error!=='http',json:async()=>{
            const data=JSON.parse(reply.body);
            if (error==='invalid') data.accepted=0;
            return data;
        }};
    };
    const context = {window, ...window, URL, location:{origin:'https://example.invalid',href:'https://example.invalid/wp-admin/admin-post.php'},
        document:{documentElement:{lang:locale},getElementById:id=>ids[id],querySelector:()=>({})},
        setTimeout(fn,ms) {timers.set(fn,ms); return fn;}, clearTimeout(fn) {timers.delete(fn);}};
    if (!script) window.fetch=null;
    const source = html.match(/<script nonce="[^"]+">([\s\S]*?)<\/script>/)[1];
    vm.runInNewContext(source,context);
    const settle=()=>new Promise(resolve=>setImmediate(resolve));
    return {form,ack,panel,calls,labels:panel.dataset,later,window,timers,ids,
        get posts(){return posts;},get state(){return state;},
        get message(){return panel['[role=status]'].textContent;},
        async submit(checked=true){ack.checked=checked;form.submit({preventDefault(){}});await settle();},
        async reply(){release();await settle();},
        async advance(){assert.equal(timers.size,1);const [[fn,ms]]=timers;timers.delete(fn);
            now+=Math.ceil(ms/1000);await fn();return ms;}};
}

(async()=>{
    let app=harness({size:1000});
    check('Review shows all 1,000 with no handoff', app.posts===0 && !app.ack.checked && app.panel.hidden &&
        app.later.length===995 && app.later.every(el=>el.dataset.batch==='now') &&
        app.panel.progress.max===1000 && app.form.button.textContent==='Send newsletter to 1000 subscribers');
    await app.submit(false);
    check('Unchecked submission is inert',!app.posts);
    await app.submit();
    await app.submit();
    check('Double submit is ignored, remaining progress is visible', app.posts===1 && app.panel.focused &&
        !app.panel.hidden && app.message===app.labels.next && app.panel.progress.value===5);
    let quotaWindows=0;
    for (let n=10; n<=1000; n+=5) {
        const waiting = (n-5)%20===0;
        if (waiting) {
            assert.ok(app.message.startsWith('Site limit reached.'));
            quotaWindows++;
        }
        // After 20, each prior batch frees five slots in turn. The controller adds one second.
        assert.equal(await app.advance(),waiting?55000:(n<=20?1800:2000));
        assert.equal(app.panel.progress.value,n,app.message);
        assert.equal(app.ids['ytn-count'].textContent,n+' of 1000 accepted by the mail service');
        assert.equal(app.posts,n/5);
        assert.equal(app.calls.length,n);
        if (n%100===0) console.log('Controller progress',n,'of 1000');
    }
    check('200 batches of five complete in order across 50 rolling site windows',
        quotaWindows===49 && app.posts===200 && new Set(app.calls).size===1000 &&
        app.calls.every((email,i)=>email==='reader'+(i+1)+'@example.org') &&
        !app.timers.size && app.message===app.labels.complete && !app.panel.a.hidden);
    check('The last batch fills the 1,000 hourly allowance with all results accepted',
        app.state.results.length===1000 && app.state.results.every(s=>s==='accepted') &&
        app.state.times.length===1000 && app.state.times.every((stamp,i,times)=>i<20 || stamp-times[i-20]>=60));
    app=harness({size:100,scenario:'throttle'});
    await app.submit();
    assert.ok(app.message.startsWith('Site limit reached.'));
    app.panel.button.click();
    check('Pause cancels the scheduled quota wait and leaves 95 untouched', !app.timers.size &&
        app.posts===1 && app.message===app.labels.paused && app.state.results.filter(r=>r==='waiting').length===95);
    app=harness({locale:'nl',delay:true});
    await app.submit();
    app.panel.button.click();
    check('Dutch pause during handoff', app.message==='De verzending pauzeert na de huidige reeks…');
    await app.reply();
    check('Current batch finishes and no new one starts',app.calls.length===5 && !app.timers.size &&
        app.message.startsWith('Verzending gepauzeerd.') && app.panel.progress.value===5);
    app=harness({initial:app.state,locale:'nl'});
    check('Reopened mailing labels only the remaining seven',app.form.button.textContent==='Nieuwsbrief naar 7 abonnees verzenden');
    await app.submit();
    await app.advance();
    check('Resuming seven skips all previous copies',app.calls.length===7 && app.calls[0]==='reader6@example.org' &&
        app.panel.progress.value===12 && app.message.startsWith('De maildienst heeft alle e-mails geaccepteerd.'));
    for(const event of ['pagehide','pause']){
        app=harness();
        await app.submit();
        if (event==='pagehide') app.window.pagehide(); else app.panel.button.click();
        check(event+' cancels the next timer',!app.timers.size && app.posts===1 && app.message===app.labels.paused);
    }
    app=harness({size:8,scenario:'limit'});
    await app.submit();
    check('Short window shows the limit and accepts three',app.panel.progress.value===3 && app.message.startsWith('Site limit reached.'));
    check('Automatic continuation respects the pause',await app.advance()===60000 && app.calls.length===8 && app.message===app.labels.complete);
    for(const error of ['http','network','invalid']){
        app=harness({error});
        await app.submit();
        check(error+' response never triggers a retry',app.posts===1 && app.message===app.labels.stopped && !app.timers.size);
    }
    app=harness({scenario:'lost'});
    await app.submit();
    check('Unknown mail outcome leaves the remaining copies untouched',app.calls.length===1 && app.message===app.labels.stopped && !app.timers.size);
    app=harness({script:false});
    check('Unavailable fetch leaves manual form alone',!app.form.submit && !app.posts && app.later.every(el=>el.dataset.batch==='later'));
    console.log(passed+' controller cases passed');
})().catch(error=>{console.error(error);process.exitCode=1;});
