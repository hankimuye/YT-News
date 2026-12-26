/** Offline regression test of the shipped bridge. No theme code, website or network. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

async function main() {
    const file = process.argv[2] || path.resolve(__dirname, '../../../yt-news/assets/editor-template.js');
    const origin = 'https://rc1.example.invalid';
    const route = origin + '/wp-admin/admin-ajax.php?action=yt_news_builder&yt_news_editor=test&yt_news_guard=test';
    const config = {templateUrl: route + '&yootheme=yt-news/template', nonce: 'synthetic',
        template: {saved: 'ok', failed: 'failed', conflict: 'stale', invalid: 'invalid'}};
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
    let report;
    const request = {_url: 'page', catcher: (_, fn) => { report = fn; return request; }};
    beforeRequest(request, {method: 'GET'});
    beforeRequest({...request, _url: 'builder/library'}, {method: 'POST'});
    ui.config.route = route + '&different=1';
    beforeRequest(request, {method: 'POST'});
    assert.equal(report, undefined);
    ui.config.route = route;
    assert.equal(beforeRequest(request, {method: 'POST'}), request);
    for (const status of [409, 422]) {
        const failure = {status};
        assert.throws(() => report(failure), error => error === failure);
    }
    assert.deepEqual(notices, [['stale', 'danger'], ['invalid', 'danger']]);
    console.log('PASS Draft errors are explained only on this page request and remain rejected');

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
