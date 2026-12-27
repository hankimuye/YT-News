/* Only update the suggested wording. Leave custom or browser-restored text alone. */
(() => {
    'use strict';
    const title = document.getElementById('yt-news-title');
    const language = document.getElementById('yt-locale');
    const notice = document.getElementById('yt-notice');
    if (!language || !notice) return;
    let suggestion = notice.defaultValue;
    function refresh() {
        const option = language.options[language.selectedIndex];
        if (!option) return;
        notice.lang = option.value.replace('_', '-');
        if (notice.value !== suggestion) return;
        if (option.dataset.suggestion !== undefined) {
            suggestion = option.dataset.suggestion;
        } else if (title && option.dataset.pattern) {
            const name = title.value.trim() || option.dataset.fallback;
            suggestion = option.dataset.pattern.replace('%s', () => name);
        } else return; // A published consent notice must always be edited explicitly.
        notice.value = suggestion;
    }
    title?.addEventListener('input', refresh);
    language.addEventListener('change', refresh);
    refresh();
})();
