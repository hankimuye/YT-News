/* Only the signed newsletter editor loads this field. Its state stays outside the layout. */
(() => {
    'use strict';
    function install() {
        const fields = window.$fields;
        const config = document.getElementById('yt-news-articles-config');
        if (!config || !fields || fields.FieldYtNewsArticle) return;
        const {url, nonce, labels} = JSON.parse(config.textContent);

        fields.FieldYtNewsArticle = {
            inject: ['Builder', '$node'],
            props: ['field', 'values'],
            data() {
                return {
                    query: '', items: [], selected: '', pending: null, status: '',
                    include: {image: true, date: true, excerpt: true, button: true},
                };
            },
            mounted() { this.search(); },
            beforeDestroy() { this.cancel(); },
            methods: {
                cancel() {
                    this.pending?.abort();
                    this.pending = null;
                },
                async request(params, accept) {
                    this.cancel();
                    const current = new AbortController();
                    this.pending = current;
                    this.status = labels.loading;
                    try {
                        const target = new URL(url, location.href);
                        for (const [key, value] of Object.entries(params)) target.searchParams.set(key, value);
                        const response = await fetch(target, {
                            headers: {'X-XSRF-TOKEN': nonce},
                            mode: 'same-origin', credentials: 'same-origin', cache: 'no-store',
                            redirect: 'error', signal: current.signal,
                        });
                        if (!response.ok) throw new Error();
                        const data = await response.json();
                        if (this.pending === current) accept(data);
                    } catch {
                        if (this.pending === current) this.status = labels.failed;
                    } finally {
                        if (this.pending === current) this.pending = null;
                    }
                },
                reset() {
                    this.cancel();
                    this.items = [];
                    this.selected = '';
                    this.status = '';
                },
                search() {
                    if (this.pending) return;
                    this.reset();
                    this.request({q: this.query.trim()}, ({items}) => {
                        if (!Array.isArray(items) || items.some(item => !Number.isSafeInteger(item.id)
                            || item.id < 1 || typeof item.title !== 'string')) throw new Error();
                        this.items = items;
                        this.status = items.length ? labels.results + ' (' + items.length + ')' : labels.empty;
                    });
                },
                insert() {
                    if (this.pending || !this.items.some(item => String(item.id) === this.selected)) return;
                    const node = this.$node;
                    const parent = this.Builder.parent(node);
                    if (node.type !== 'section' || !parent) {
                        this.status = labels.failed;
                        return;
                    }
                    const params = {id: this.selected};
                    for (const [key, value] of Object.entries(this.include)) params[key] = value ? '1' : '0';
                    this.request(params, ({section, missingImage}) => {
                        if (node !== this.$node || this.Builder.parent(node) !== parent
                            || section?.type !== 'section' || !Array.isArray(section.children)
                            || !section.children.length) throw new Error();
                        this.Builder.after(node, this.Builder.clone(section));
                        this.selected = '';
                        this.status = labels.inserted + (missingImage ? ' ' + labels.missingImage : '');
                    });
                },
            },
            render(h) {
                const busy = Boolean(this.pending);
                const inserting = busy && Boolean(this.selected);
                return h('div', [
                    h('p', {class: 'uk-text-muted uk-margin-small-bottom'}, [labels.oneline]),
                    h('div', {class: 'uk-flex uk-flex-middle'}, [
                        h('input', {
                            class: 'uk-input uk-flex-1',
                            attrs: {type: 'search', 'aria-label': labels.query, placeholder: labels.query,
                                maxlength: 256, disabled: inserting},
                            domProps: {value: this.query},
                            on: {
                                input: event => { this.reset(); this.query = event.target.value; },
                                keydown: event => {
                                    if (event.key !== 'Enter' || event.isComposing) return;
                                    event.preventDefault();
                                    event.stopPropagation();
                                    this.search();
                                },
                            },
                        }),
                        h('button', {
                            class: 'uk-button uk-button-default uk-margin-small-left',
                            attrs: {type: 'button', disabled: busy}, on: {click: this.search},
                        }, [labels.search]),
                    ]),
                    h('select', {
                        class: 'uk-select uk-margin-small-top',
                        attrs: {'aria-label': labels.results, disabled: busy || !this.items.length},
                        domProps: {value: this.selected},
                        on: {change: event => { this.selected = event.target.value; this.status = ''; }},
                    }, [
                        h('option', {attrs: {value: ''}}, [labels.choose]),
                        ...this.items.map(({id, title}) => h('option', {key: id, attrs: {value: String(id)}},
                            [title + ' (#' + id + ')'])),
                    ]),
                    h('div', {class: 'uk-margin-small-top'}, Object.keys(this.include).map(key =>
                        h('label', {key, class: 'uk-display-block uk-margin-small-bottom'}, [
                            h('input', {
                                class: 'uk-checkbox', attrs: {type: 'checkbox', disabled: inserting},
                                domProps: {checked: this.include[key]},
                                on: {change: event => { this.include[key] = event.target.checked; }},
                            }),
                            ' ' + labels[key],
                        ])
                    )),
                    h('button', {
                        class: 'uk-button uk-button-primary uk-width-1-1',
                        attrs: {type: 'button', disabled: busy || !this.selected}, on: {click: this.insert},
                    }, [labels.insert]),
                    h('div', {class: 'uk-margin-small-top', attrs: {role: 'status', 'aria-live': 'polite'}},
                        [this.status]),
                ]);
            },
        };
    }

    // The theme module initializes the field registry before it mounts the customizer.
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', install, {capture: true, once: true});
    } else install();
})();
