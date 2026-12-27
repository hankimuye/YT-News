/** Offline regression test of the shipped bridge. No theme code, website or network. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

async function main() {
    const file = process.argv[2] || path.resolve(__dirname, '../../../yt-news/assets/editor-template.js');
    const origin = 'https://rc1.example.org';
    const route = origin + '/wp-admin/admin-ajax.php?action=yt_news_builder&yt_news_editor=test&yt_news_guard=test';
    const config = {templateUrl: route + '&yootheme=yt-news/template', nonce: 'synthetic',
        template: {saved: 'ok', failed: 'failed', conflict: 'stale', invalid: 'invalid',
            unsaved: 'Concept niet opgeslagen.', unconfirmed: 'connection'}};
    const events = {};
    const notices = [];
    const requests = [];
    const state = {data: {page: {id: 21, preview: false, collision: {contentHash: 'first'}}}};
    const store = {library: {}, $subscribe(fn) { this.watch = fn; return () => { delete this.watch; }; }};
    let save, close;
    const ui = {
        config: {route}, http: {addons: []},
        store: {usePreviewStore: () => state, useBuilderLibraryStore: () => store},
        uikit: {
            notify: (label, type) => notices.push([label, type]),
            promptModal: (_, props) => new Promise(resolve => { save = props.saveCopy; close = resolve; }),
        },
    };
    const Vue = {
        events: {on(name, handler) { events[name] = handler; }},
        set(target, id, value) { target[id] = value; },
    };
    const key = 'yt-news-template-' + 'a'.repeat(32);
    const context = {
        URL, location: new URL(origin), window: {Vue, yootheme: ui},
        document: {readyState: 'complete', getElementById: () => ({textContent: JSON.stringify(config)})},
        fetch: async (url, opts) => {
            const {name, layout} = JSON.parse(opts.body);
            requests.push({url, opts});
            if (name === 'Existing') return {ok: false, status: 409, json: async () => ({message: 'duplicate'})};
            return {ok: true, status: 201, json: async () => ({key, element: {...layout, name}})};
        },
    };
    vm.runInNewContext(fs.readFileSync(file, 'utf8'), context);
    const hash = () => state.data.page.collision.contentHash;
    function saved(id, contentHash) { events.savedPage({}, {id, collision: {contentHash}}); }
    saved(21, 'second');
    assert.equal(hash(), 'second');
    saved(21, 'third');
    for (const [event, contentHash] of [['readyPreview', 'first'], ['patchPreview', 'second']]) {
        state.data.page = {id: 21, preview: true, collision: {contentHash}};
        events[event]();
        assert.equal(hash(), 'third');
    }
    state.data.page.collision.contentHash = 'other';
    events.readyPreview();
    saved(13, 'unrelated');
    assert.equal(hash(), 'other');
    state.data.page.preview = false;
    events.readyPreview();
    Object.assign(state.data.page, {preview: true, collision: {contentHash: 'first'}});
    events.readyPreview();
    assert.equal(hash(), 'first');
    console.log('PASS Consecutive saves, late previews, unknown revisions and reopened drafts');

    const {beforeRequest} = ui.http.addons[0];
    const pageUrl = route + '&yootheme=page';
    let report, fallback;
    const request = {
        _url: 'page',
        catcher(statuses, fn) {
            assert.deepEqual(Array.from(statuses), [409, 422]);
            report = fn;
            return this;
        },
        catcherFallback(fn) { fallback = fn; return this; },
    };
    beforeRequest(request, {method: 'GET'});
    beforeRequest({...request, _url: 'builder/library'}, {method: 'POST'});
    beforeRequest({...request, _url: pageUrl + '&extra=1'}, {method: 'POST'});
    ui.config.route = route + '&different=1';
    beforeRequest(request, {method: 'POST'});
    assert.equal(report, undefined);
    ui.config.route = route;
    assert.equal(beforeRequest(request, {method: 'POST'}), request);
    // Model the native HTTP error, including the JSON text read from the cloned response.
    const response = {url: pageUrl, status: 422, redirected: false,
        headers: {get: () => 'application/json; charset=UTF-8'}};
    const issue = {code: 'yt_news_draft_invalid', message: 'Sectie 1 → Rij 2 → Afbeelding 3 — Kies een afbeelding.'};
    const failure = {status: 422, response, message: JSON.stringify(issue)};
    function expectNotice(handler, error, expected) {
        const previous = notices.length;
        assert.throws(() => handler(error), caught => caught === error);
        assert.deepEqual(notices.slice(previous), [[expected, 'danger']]);
        assert.equal(hash(), 'first');
    }
    expectNotice(report, failure, config.template.unsaved + ' ' + issue.message);
    expectNotice(report, {...failure, message: JSON.stringify({...issue, message: 'Text & links'})},
        config.template.unsaved + ' Text &amp; links');
    for (const message of ['invalid JSON', JSON.stringify('private'), JSON.stringify({message: 'private'}),
        JSON.stringify({...issue, code: 'other'}), JSON.stringify({...issue, debug: 'private'}),
        JSON.stringify({...issue, message: '<b>unexpected markup</b>'}), JSON.stringify({...issue, message: 'x'.repeat(601)})]) {
        expectNotice(report, {...failure, message}, 'invalid');
    }
    for (const change of [{url: config.templateUrl}, {redirected: true}, {status: 500}, {headers: {get: () => 'text/html'}}]) {
        expectNotice(report, {...failure, response: {...response, ...change}}, 'invalid');
    }
    expectNotice(report, {status: 422}, 'invalid');
    expectNotice(report, {...failure, status: 409}, 'stale');
    expectNotice(fallback, new TypeError('private network error'), 'connection');
    expectNotice(fallback, {...failure, status: 503}, 'connection');
    console.log('PASS Draft save errors preserve the revision and distinguish validation, conflict and connection failures');
    console.log('PASS Only a signed page response can supply an item location, with no raw error or HTML disclosure');

    const node = {type: 'layout', version: '5.0.59', children: [{type: 'section', name: 'Original'}]};
    const builder = {node, prefix: 'page#', clone: value => JSON.parse(JSON.stringify(value))};
    let stopped = 0;
    const event = {stopPropagation() { ++stopped; }};
    await events.saveNode(event, node.children[0], builder);
    assert.equal(stopped, 0);
    const opened = events.saveNode(event, node, builder);
    assert.equal(stopped, 1);
    assert.equal(await save('Existing'), 'duplicate');
    assert.equal(Object.keys(store.library).length, 0);
    assert.equal(await save('Morgenblad'), '');
    close();
    await opened;
    node.children[0].name = 'Edited';
    const savedCopy = store.library[key];
    assert.equal(savedCopy.children[0].name, 'Original');
    store.library = {earlier: {type: 'layout'}};
    store.watch();
    assert.equal(store.library[key], savedCopy);
    assert.ok(store.library.earlier && !store.watch);
    assert.deepEqual(notices.at(-1), ['ok', 'success']);
    assert.equal(requests.length, 2);
    for (const {url, opts} of requests) {
        assert.equal(url, config.templateUrl);
        assert.equal(opts.headers['X-XSRF-TOKEN'], config.nonce);
        assert.equal(opts.method, 'POST');
        assert.equal(opts.mode, 'same-origin');
    }
    console.log('PASS New template only, duplicate rejection, independent copy and a late library response');
}
main().catch(error => { console.error(error); process.exitCode = 1; });
