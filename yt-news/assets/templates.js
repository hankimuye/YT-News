/* Enhance the newsletter form in place. The server validates each submitted rule. */
(() => {
    'use strict';
    const groups = document.querySelector('.ytn-templates #ytn-groups');
    const form = groups?.closest('form');
    if (!form) return;
    const root = form.closest('.ytn-templates');
    const add = root.querySelector('.ytn-add-group');
    const prototype = root.querySelector('#ytn-group-prototype');
    const labels = form.dataset;
    const all = () => Array.from(groups.querySelectorAll('.ytn-article-group'));
    const readIds = input => input.value.split(',').map(id => id.trim()).filter(Boolean);
    const groupMode = group => group.querySelector('select[data-field="mode"]');
    const create = form.querySelector('button[name="task"][value="create"]');
    const review = form.querySelector('.ytn-review-button');
    const prompt = document.createElement('p');
    prompt.className = 'ytn-review-prompt';
    prompt.setAttribute('role', 'status');
    if (create && review) review.parentElement.before(prompt);

    function changed() {
        if (!create || !review || create.disabled) return;
        create.disabled = true;
        review.classList.add('button-primary');
        form.querySelectorAll('.ytn-review').forEach(el => { el.hidden = true; });
        prompt.textContent = labels.changed;
    }

    for (const event of ['input', 'change']) {
        groups.addEventListener(event, e => {
            if (e.target.matches('[data-field]')) changed();
        });
    }

    function reindex() {
        const list = all();
        list.forEach((group, index) => {
            group.querySelectorAll('.ytn-group-number').forEach(el => { el.textContent = String(index + 1); });
            group.querySelectorAll('[data-field]').forEach(el => {
                el.name = 'rules[' + index + '][' + el.dataset.field + ']';
            });
        });
        if (add) add.disabled = list.length >= 6;
    }

    function manualPicker(panel) {
        const search = panel.querySelector('.ytn-search');
        const picker = panel.querySelector('.ytn-post-picker');
        const pick = panel.querySelector('.ytn-pick-post');
        const list = panel.querySelector('.ytn-picked');
        const ids = panel.querySelector('input[data-field="ids"]');
        const status = panel.querySelector('.ytn-search-status');
        if (!search || !picker || !pick || !list || !ids || !status) return;
        const initial = Array.from(picker.options, opt => ({id: opt.value, title: opt.textContent}));
        const names = new Map(initial.map(item => [item.id, item.title]));
        const selected = readIds(ids);
        const fallback = panel.querySelector('.ytn-ids');
        ids.type = 'hidden';
        if (fallback) fallback.hidden = true;
        status.setAttribute('role', 'status');
        list.setAttribute('aria-live', 'polite');

        function draw() {
            ids.value = selected.join(',');
            list.replaceChildren();
            selected.forEach((id, index) => {
                const item = document.createElement('li');
                const title = document.createElement('span');
                title.textContent = names.get(id) || '#' + id;
                item.append(title);
                const controls = document.createElement('div');
                controls.className = 'ytn-pick-actions';
                for (const action of ['up', 'down', 'remove']) {
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.className = 'button button-small ytn-' + action;
                    button.textContent = labels[action];
                    button.setAttribute('aria-label', labels[action] + ' · ' + title.textContent);
                    button.disabled = (action === 'up' && index === 0)
                        || (action === 'down' && index === selected.length - 1);
                    button.addEventListener('click', () => {
                        const next = index + (action === 'up' ? -1 : action === 'down' ? 1 : 0);
                        selected.splice(index, 1);
                        if (action !== 'remove') selected.splice(next, 0, id);
                        status.textContent = '';
                        draw();
                        changed();
                        const row = list.children[next] || list.lastElementChild;
                        const target = row?.querySelector('.ytn-' + action + ':enabled')
                            || row?.querySelector('button:enabled') || picker;
                        target.focus();
                    });
                    controls.append(button);
                }
                item.append(controls);
                list.append(item);
            });
        }
        draw();
        pick.addEventListener('click', () => {
            const id = picker.value;
            if (!/^[1-9][0-9]*$/.test(id)) {
                status.textContent = labels.empty;
                return;
            }
            if (all().some(group => groupMode(group)?.value === 'manual'
                && readIds(group.querySelector('[data-field="ids"]')).includes(id))) {
                status.textContent = labels.duplicate;
                return;
            }
            if (selected.length >= 10) {
                status.textContent = labels.limit;
                return;
            }
            selected.push(id);
            status.textContent = '';
            draw();
            changed();
        });

        let timer;
        let pending;
        function options(posts) {
            picker.replaceChildren();
            for (const post of posts) {
                const id = String(post.id);
                names.set(id, post.title);
                picker.add(new Option(post.title, id));
            }
            pick.disabled = !posts.length;
            status.textContent = posts.length ? '' : labels.empty;
        }

        function lookup(delay) {
            clearTimeout(timer);
            pending?.abort();
            const term = search.value.trim();
            if (!term) {
                options(initial);
                picker.removeAttribute('aria-busy');
                return;
            }
            pick.disabled = true;
            picker.replaceChildren();
            picker.setAttribute('aria-busy', 'true');
            status.textContent = '';
            const request = new AbortController();
            pending = request;
            timer = setTimeout(async () => {
                if (!panel.isConnected) return;
                try {
                    const result = await fetch(labels.ajax, {
                        method: 'POST', credentials: 'same-origin', signal: request.signal,
                        body: new URLSearchParams({action: 'yt_news_post_lookup', term, _wpnonce: labels.searchNonce}),
                    });
                    const json = await result.json();
                    if (!result.ok || !json.success || !Array.isArray(json.data)) throw new Error();
                    if (!request.signal.aborted && panel.isConnected) {
                        options(json.data.map(post => ({id: post.id, title: post.title + ' (#' + post.id + ')'})));
                    }
                } catch {
                    if (!request.signal.aborted) status.textContent = labels.failed;
                } finally {
                    if (!request.signal.aborted) picker.removeAttribute('aria-busy');
                }
            }, delay);
        }
        search.addEventListener('input', () => lookup(280));
        search.addEventListener('keydown', event => {
            if (event.key === 'Enter' && !event.isComposing) {
                event.preventDefault();
                lookup(0);
            }
        });
    }

    function setup(group) {
        const mode = groupMode(group);
        const toggle = () => {
            for (const kind of ['latest', 'manual']) {
                group.querySelectorAll('.ytn-' + kind).forEach(el => {
                    el.hidden = mode.value !== kind;
                    // Out-of-mode inputs retain their values but cannot block browser validation.
                    el.querySelectorAll('[data-field]').forEach(field => { field.disabled = el.hidden; });
                });
            }
        };
        if (mode) {
            mode.addEventListener('change', toggle);
            toggle();
        }
        const panel = group.querySelector('.ytn-manual');
        if (panel) manualPicker(panel);
        group.querySelector('.ytn-remove-group')?.addEventListener('click', () => {
            const index = all().indexOf(group);
            group.remove();
            reindex();
            changed();
            const next = all()[index] || all().at(-1);
            (next?.querySelector('select') || add)?.focus();
        });
    }
    all().forEach(setup);
    reindex();
    add?.addEventListener('click', () => {
        if (!prototype || all().length >= 6) return;
        const group = prototype.content.querySelector('.ytn-article-group').cloneNode(true);
        groups.append(group);
        setup(group);
        reindex();
        changed();
        (groupMode(group) || group.querySelector('input, select'))?.focus();
    });
})();
