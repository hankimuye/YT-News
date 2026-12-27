/* A native builder field, scoped to the signed newsletter customizer. No queries in delivered email. */
(() => {
    'use strict';
    function install() {
        const fields = window.$fields;
        const config = document.getElementById('yt-news-articles-config');
        if (!fields || !config || fields.FieldYtNewsPosts) return;
        const {postsUrl, nonce, posts: t, labels} = JSON.parse(config.textContent);
        if (!postsUrl) return;

        fields.FieldYtNewsPosts = {
            inject: ['Builder', '$node'],
            props: ['field', 'values'],
            data() {
                return {mode: '', rule: {}, terms: null, pending: null, status: '', dirty: false};
            },
            computed: {
                saved() { return this.$node.props?.yt_news_posts || ''; },
                grid() { return this.$node.type === 'grid'; },
            },
            watch: {
                saved() { this.restore(); },
                $node() { this.restore(); },
            },
            mounted() { this.restore(); },
            beforeDestroy() { this.cancel(); },
            methods: {
                cancel() {
                    this.pending?.abort();
                    this.pending = null;
                },
                restore() {
                    this.cancel();
                    this.mode = this.saved ? 'posts' : '';
                    this.dirty = false;
                    this.rule = this.saved ? JSON.parse(atob(this.saved)).rule : {
                        category: 0, tag: 0, order: 'newest', offset: 0, count: this.grid ? 4 : 5,
                        image: this.grid, date: this.grid, excerpt: this.grid, link: true,
                    };
                    if (this.mode && !this.terms) this.loadTerms();
                },
                async request(params, accept) {
                    this.cancel();
                    const current = new AbortController();
                    const node = this.$node;
                    const parent = this.Builder.parent(node);
                    const before = JSON.stringify(node);
                    this.pending = current;
                    this.status = labels.loading;
                    try {
                        const url = new URL(postsUrl, location.href);
                        for (const [key, value] of Object.entries(params)) {
                            url.searchParams.set(key, typeof value === 'boolean' ? Number(value) : value);
                        }
                        const response = await fetch(url, {
                            headers: {'X-XSRF-TOKEN': nonce}, mode: 'same-origin', credentials: 'same-origin',
                            cache: 'no-store', redirect: 'error', signal: current.signal,
                        });
                        const data = await response.json();
                        if (this.pending !== current) return;
                        if (node !== this.$node || !parent || this.Builder.parent(node) !== parent
                            || before !== JSON.stringify(node)) throw new Error();
                        if (!response.ok) {
                            this.status = response.status === 422 && typeof data?.message === 'string' ? data.message : t.failed;
                            return;
                        }
                        accept(data);
                    } catch {
                        if (this.pending === current) this.status = t.failed;
                    } finally {
                        if (this.pending === current) this.pending = null;
                    }
                },
                loadTerms() {
                    this.request({}, data => {
                        if (!Array.isArray(data.category) || !Array.isArray(data.tag)) throw new Error();
                        this.terms = data;
                        this.status = this.dirty ? t.pending : '';
                    });
                },
                select(mode) {
                    this.cancel();
                    this.status = '';
                    this.mode = mode;
                    this.dirty = Boolean(mode) !== Boolean(this.saved);
                    if (mode && !this.terms) this.loadTerms();
                    else if (mode) this.restoreSelection();
                },
                restoreSelection() {
                    this.restore();
                    this.mode = 'posts';
                    if (!this.saved) { this.dirty = true; this.status = t.pending; }
                },
                change(key, value) {
                    this.rule[key] = value;
                    this.dirty = true;
                    this.status = t.pending;
                },
                apply() {
                    const {offset, count} = this.rule;
                    if (!Number.isInteger(offset) || offset < 0 || offset > 100
                        || !Number.isInteger(count) || count < 1 || count > 10) {
                        this.status = t.invalid;
                        return;
                    }
                    const node = this.$node;
                    this.request({type: node.type, ...this.rule}, ({element, missingImage}) => {
                        if (element?.type !== node.type || !element.props?.yt_news_posts
                            || !Array.isArray(element.children) || !element.children.length
                            || element.children.some(child => child.type !== node.type + '_item')) throw new Error();
                        const copy = this.Builder.clone(element);
                        if (!node.props) this.$set(node, 'props', {});
                        this.$set(node.props, 'yt_news_posts', element.props.yt_news_posts);
                        if (this.grid) this.$set(node.props, 'grid_medium', '2');
                        this.$set(node, 'children', copy.children);
                        this.dirty = false;
                        this.status = t.applied + (missingImage ? ' ' + t.missing : '');
                    });
                },
                detach() {
                    this.cancel();
                    this.$delete(this.$node.props, 'yt_news_posts');
                    this.status = '';
                },
            },
            render(h) {
                const busy = Boolean(this.pending);
                const r = this.rule;
                const select = (label, value, options, change) => h('label', {class: 'uk-display-block uk-margin-small-bottom'}, [
                    label, h('select', {
                        class: 'uk-select', attrs: {disabled: busy, 'aria-label': label || this.field.label},
                        domProps: {value: String(value)}, on: {change: e => change(e.target.value)},
                    }, options.map(([id, text]) => h('option', {key: String(id), attrs: {value: String(id)}}, [text]))),
                ]);
                const term = key => {
                    const options = [[0, t.all], ...this.terms[key].map(({id, title}) => [id, title])];
                    if (r[key] && !options.some(([id]) => id === r[key])) options.push([r[key], '#' + r[key]]);
                    return select(t[key], r[key], options, v => this.change(key, Number(v)));
                };
                const number = (key, label, add, max) => h('label', {class: 'uk-width-1-2'}, [
                    label, h('input', {
                        class: 'uk-input', attrs: {type: 'number', min: 1, max, disabled: busy, 'aria-label': label},
                        domProps: {value: r[key] + add},
                        on: {input: e => this.change(key, Number(e.target.value) - add)},
                    }),
                ]);
                const button = (text, click) => h('button', {
                    class: 'uk-button uk-button-primary uk-width-1-1 uk-margin-small-top',
                    attrs: {type: 'button', disabled: busy}, on: {click},
                }, [text]);
                const controls = [select('', this.mode, [['', t.manual], ['posts', t.source]], this.select)];
                if (this.mode === 'posts' && this.terms) {
                    controls.push(term('category'), term('tag'),
                        select(t.order, r.order, ['newest','oldest','title'].map(k => [k, t[k]]), v => this.change('order', v)),
                        h('div', {class: 'uk-flex uk-margin-small-bottom'}, [
                            number('offset', t.start, 1, 101), number('count', t.count, 0, 10),
                        ]),
                        h('div', {class: 'uk-margin-small-bottom'}, [t.include]));
                    for (const key of ['image','date','excerpt','link']) {
                        if (key === 'image' && !this.grid) continue;
                        controls.push(h('label', {key, class: 'uk-display-block uk-margin-small-bottom'}, [
                            h('input', {
                                class: 'uk-checkbox', attrs: {type: 'checkbox', disabled: busy},
                                domProps: {checked: r[key]}, on: {change: e => this.change(key, e.target.checked)},
                            }), ' ' + (key === 'link' ? t.link : labels[key]),
                        ]));
                    }
                    controls.push(button(!this.saved && this.$node.children?.length ? t.replace : t.apply, this.apply),
                        h('p', {class: 'uk-text-muted uk-margin-small'}, [t.hint]));
                } else if (this.mode === 'posts' && !busy) {
                    controls.push(button(t.source, this.loadTerms));
                } else if (!this.mode && this.saved) {
                    controls.push(button(t.disconnect, this.detach));
                }
                controls.push(h('div', {attrs: {role: 'status', 'aria-live': 'polite'}}, [this.status]));
                return h('div', controls);
            },
        };
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', install, {capture: true, once: true});
    } else install();
})();
