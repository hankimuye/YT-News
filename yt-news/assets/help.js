/* Filter only the text already rendered for this account. No requests or persistent state. */
(() => {
    'use strict';
    const root = document.querySelector('.ytn-help');
    if (!root) return;
    const search = root.querySelector('#ytn-help-search');
    const reset = root.querySelector('#ytn-help-reset');
    const results = root.querySelector('#ytn-help-results');
    const empty = root.querySelector('#ytn-help-empty');
    const normalize = text => text.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '')
        .replace(/[-‐‑–]/g, '').trim();
    const groups = Array.from(root.querySelectorAll('.ytn-help-section'), section => {
        const heading = section.querySelector('h2');
        const link = root.querySelector('.ytn-help-index a[href="#' + heading.id + '"]');
        const articles = Array.from(section.querySelectorAll('details'), item => ({
            item,
            text: normalize(heading.textContent + ' ' + item.querySelector('summary').textContent + ' ' +
                Array.from(item.querySelectorAll('li'), li => li.textContent).join(' '))
        }));
        return {section, link, articles};
    });
    function filter() {
        const value = normalize(search.value);
        const words = value ? value.split(/\s+/) : [];
        let total = 0;
        for (const {section, link, articles} of groups) {
            let count = 0;
            for (const {item, text} of articles) {
                item.hidden = !words.every(word => text.includes(word));
                if (!item.hidden) count++;
            }
            section.hidden = link.hidden = !count;
            total += count;
        }
        root.querySelector('.ytn-help-content').hidden = !total;
        empty.hidden = total !== 0;
        results.hidden = !value || !total;
        results.textContent = results.hidden ? '' : total === 1 ? results.dataset.one :
            results.dataset.many.replace('%d', String(total));
        reset.hidden = !search.value;
    }
    function clear() {
        search.value = '';
        filter();
        search.focus();
    }
    search.addEventListener('input', filter);
    search.addEventListener('keydown', event => {
        if (event.key === 'Escape' && search.value) {
            event.preventDefault();
            clear();
        }
    });
    reset.addEventListener('click', clear);
    window.addEventListener('pageshow', filter);
    filter();
    root.querySelector('.ytn-help-filter').hidden = false;
})();
