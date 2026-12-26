/* Only update the suggested wording. Leave custom or browser-restored text alone. */
(() => {
    'use strict';
    const title = document.getElementById('yt-news-title');
    const language = document.getElementById('yt-locale');
    const notice = document.getElementById('yt-notice');
    if (!title || !language || !notice) return;
    let suggestion = notice.defaultValue;
    function refresh() {
        const option = language.options[language.selectedIndex];
        if (!option) return;
        notice.lang = option.value;
        if (notice.value !== suggestion) return;
        const name = title.value.trim() || option.dataset.fallback;
        suggestion = option.dataset.pattern.replace('%s', () => name);
        notice.value = suggestion;
    }
    title.addEventListener('input', refresh);
    language.addEventListener('change', refresh);
    refresh();
})();
