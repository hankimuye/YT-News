/* Only loaded in a signed newsletter editor. Save Layout and Save Draft are separate actions. */
(() => {
    'use strict';

    // 5.0.59 serializes the preview's revision token on Save. The iframe can still be
    // showing a previous revision when the user saves again. Only advance a token that
    // this window has seen superseded. A different editor must still trigger a conflict.
    function syncDraft(events, labels) {
        const current = () => window.yootheme?.store?.usePreviewStore?.()?.data?.page;
        const previous = new Set();
        let latest;
        events.on('savedPage', (event, reply) => {
            const page = current();
            if (!page || page.id !== reply?.id || !reply.collision?.contentHash) return;
            if (latest?.id !== page.id) previous.clear();
            if (page.collision?.contentHash) previous.add(page.collision.contentHash);
            if (typeof reply.emailIssue === 'string' && reply.emailIssue) {
                const message = document.createElement('span');
                message.textContent = labels.attention + ' ' + reply.emailIssue;
                window.yootheme?.uikit?.notify?.(message.innerHTML, 'warning');
            }
            latest = reply;
            page.collision = reply.collision;
        });
        const reconcile = () => {
            const page = current();
            if (!page?.preview || page.id !== latest?.id) {
                latest = undefined;
                previous.clear();
            } else if (previous.has(page.collision?.contentHash)) {
                page.collision = latest.collision;
            }
        };
        events.on('readyPreview', reconcile, -10);
        events.on('patchPreview', reconcile, -10);
    }

    function addDesign(Vue, key, element) {
        const store = window.yootheme.store.useBuilderLibraryStore();
        const entries = store.library;
        const empty = !Object.keys(entries).length;
        Vue.set(entries, key, element);
        // A slow initial GET can replace the entire map after the first save. Merge
        // just this session's new designs once, keeping entries already in the reply.
        if (empty && typeof store.$subscribe === 'function') {
            const stop = store.$subscribe(() => {
                if (store.library === entries) return;
                stop();
                for (const [id, copy] of Object.entries(entries)) {
                    if (/^yt-news-template-[a-f0-9]{32}$/.test(id) && !(id in store.library)) {
                        Vue.set(store.library, id, copy);
                    }
                }
            }, {detached: true});
        }
        return Boolean(entries[key]);
    }

    // YOOtheme 5.0.59 puts a clone of the failed response body in the HTTP error message.
    // Never forward raw errors, redirects, login pages or unrelated JSON to the notification.
    function draftError(error, url, labels) {
        if (error?.status === 409) return labels.conflict;
        if (error?.status !== 422) return labels.unconfirmed;
        const response = error.response;
        if (response?.status !== 422 || response.redirected || (response.url && response.url !== url)
            || !/^application\/json(?:\s*;|$)/i.test(response.headers?.get?.('Content-Type') || '')
            || typeof error.message !== 'string' || error.message.length > 4096) return labels.invalid;
        try {
            const data = JSON.parse(error.message);
            if (data?.code === 'yt_news_draft_invalid' && Object.keys(data).length === 2
                && typeof data.message === 'string' && data.message.trim() && data.message.length <= 600
                && !/[<>\x00-\x1f\x7f]/.test(data.message)) {
                return labels.unsaved + ' ' + data.message;
            }
        } catch { /* A malformed error response still leaves the draft unsaved. */ }
        return labels.invalid;
    }

    // The native page saver leaves edits in place after an error but can hide the reason.
    // Match this draft's exact POST route only. Preserve the theme's rejected promise.
    function saveFeedback(url, labels) {
        const ui = window.yootheme;
        if (!Array.isArray(ui?.http?.addons) || !ui.config?.route || !url) return;
        const signed = new URL(url, location.href);
        signed.searchParams.set('yootheme', 'page');
        if (signed.origin !== location.origin || signed.searchParams.get('action') !== 'yt_news_builder'
            || !signed.searchParams.get('yt_news_editor') || !signed.searchParams.get('yt_news_guard')) return;
        ui.http.addons.push({
            beforeRequest(request, options) {
                if (options.method !== 'POST' || typeof request.catcher !== 'function'
                    || (request._url !== 'page' && request._url !== signed.href)) return request;
                if (request._url === 'page') {
                    const target = new URL(ui.config.route, location.href);
                    target.searchParams.set('yootheme', 'page');
                    if (target.href !== signed.href) return request;
                }
                const report = error => {
                    try {
                        // UIkit accepts HTML. Render the translated message as text.
                        const message = draftError(error, signed.href, labels);
                        ui.uikit?.notify?.(message.replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;'), 'danger');
                    } finally {
                        throw error;
                    }
                };
                const checked = request.catcher([409, 422], report);
                // Keep status-specific handlers, including YOOtheme's session recovery.
                return typeof checked.catcherFallback === 'function' ? checked.catcherFallback(report) : checked;
            },
        });
    }

    function install() {
        const config = document.getElementById('yt-news-articles-config');
        const Vue = window.Vue;
        if (!config || !Vue?.events?.on) return;
        const {templateUrl, nonce, template: labels} = JSON.parse(config.textContent);
        syncDraft(Vue.events, labels);
        saveFeedback(templateUrl, labels);
        let open = false;
        let pending = false;

        // Use the editor's stacked dialog and focus management. Render all entered text as text.
        const form = {
            props: ['saveCopy'],
            data() {
                return {name: '', busy: false, error: ''};
            },
            methods: {
                async submit(event) {
                    event.preventDefault();
                    const name = this.name.trim();
                    if (!name || this.busy) return;
                    this.error = '';
                    this.busy = true;
                    try {
                        const result = await this.saveCopy(name);
                        if (result) {
                            // Escape may dismiss a stacked dialog while the server is processing it.
                            if (!open) {
                                window.yootheme.uikit.notify(labels.failed, 'danger');
                                return;
                            }
                            this.error = result;
                            this.$nextTick(() => this.$refs.name?.focus());
                        } else {
                            this.$emit('resolve', true);
                        }
                    } finally {
                        this.busy = false;
                    }
                },
            },
            render(h) {
                const id = 'yt-news-template-name';
                return h('form', {on: {submit: this.submit}}, [
                    h('div', {class: 'uk-modal-header'}, [
                        h('h2', {class: 'uk-modal-title'}, [labels.title]),
                    ]),
                    h('div', {class: 'uk-modal-body uk-form-stacked'}, [
                        h('label', {class: 'uk-form-label', attrs: {for: id}}, [labels.name]),
                        h('input', {
                            ref: 'name', class: 'uk-input',
                            attrs: {id, type: 'text', required: true, autofocus: true, disabled: this.busy,
                                maxlength: 160, 'aria-describedby': id + '-hint'},
                            domProps: {value: this.name},
                            on: {input: event => { this.name = event.target.value; this.error = ''; }},
                        }),
                        h('p', {class: 'uk-text-meta uk-margin-small-top', attrs: {id: id + '-hint'}}, [labels.hint]),
                        this.error && h('p', {class: 'uk-text-danger', attrs: {role: 'alert'}}, [this.error]),
                    ]),
                    h('div', {class: 'uk-modal-footer uk-text-right'}, [
                        h('button', {
                            class: 'uk-button uk-button-default', attrs: {type: 'button', disabled: this.busy},
                            on: {click: () => this.$emit('resolve')},
                        }, [labels.cancel]),
                        h('button', {
                            class: 'uk-button uk-button-primary uk-margin-small-left',
                            attrs: {type: 'submit', disabled: this.busy || !this.name.trim()},
                        }, [this.busy ? labels.saving : labels.save]),
                    ]),
                ]);
            },
        };

        // Catch only the full newsletter layout. Never use the site's saveElement or overwrite path.
        Vue.events.on('saveNode', async (event, node, builder) => {
            if (builder?.prefix !== 'page#' || node !== builder.node || node?.type !== 'layout') return;
            event.stopPropagation();
            if (open || pending) return;
            open = true;
            const ui = window.yootheme.uikit;
            try {
                const layout = builder.clone(node);
                const saveCopy = async name => {
                    if (pending) return labels.failed;
                    pending = true;
                    try {
                        const response = await fetch(templateUrl, {
                            method: 'POST', body: JSON.stringify({name, layout}),
                            headers: {'Content-Type': 'application/json', 'X-XSRF-TOKEN': nonce},
                            mode: 'same-origin', credentials: 'same-origin', cache: 'no-store', redirect: 'error',
                        });
                        const data = await response.json();
                        if (response.status !== 201 || !/^yt-news-template-[a-f0-9]{32}$/.test(data?.key)
                            || data.element?.type !== 'layout' || data.element.name !== name) {
                            return !response.ok && typeof data?.message === 'string' ? data.message : labels.failed;
                        }
                        let added = false;
                        try {
                            added = addDesign(Vue, data.key, data.element);
                        } catch { /* The server has saved the design even if this view needs a reload. */ }
                        ui.notify(added ? labels.saved : labels.reload, 'success');
                        return '';
                    } catch {
                        return labels.failed;
                    } finally {
                        pending = false;
                    }
                };
                await ui.promptModal(form, {saveCopy}, {width: 'large'});
            } catch {
                ui?.notify?.(labels.failed, 'danger');
            } finally {
                open = false;
            }
        }, 10);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', install, {capture: true, once: true});
    } else install();
})();
