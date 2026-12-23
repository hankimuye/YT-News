/* Runs only inside the private, nonce-protected group review. No background work or retries. */
(() => {
    'use strict';
    const form = document.getElementById('yt-news-send-group');
    const endpoint = form && form.getAttribute('action');
    const panel = document.getElementById('ytn-run');
    if (!endpoint || !panel || !window.fetch || !window.AbortController || !window.URLSearchParams ||
        !window.FormData || new URL(endpoint, location.href).origin !== location.origin) return;

    const labels = panel.dataset;
    const review = document.getElementById('ytn-review');
    const note = document.getElementById('ytn-note');
    const bar = panel.querySelector('progress');
    const status = panel.querySelector('[role=status]');
    const count = document.getElementById('ytn-count');
    const pause = panel.querySelector('button');
    const back = panel.querySelector('a');
    const ack = form.elements.namedItem('ack');
    const button = form.querySelector('button');
    const first = review.querySelector('[data-batch=now] small');
    const later = review.querySelectorAll('[data-batch=later]');
    if (!first || !later.length || !labels.nonce || !labels.send || !labels.scope) return;

    let started = false;
    let paused = false;
    let pending = false;
    let timer;
    let fields;

    function showCount(value) {
        bar.value = value;
        count.textContent = labels.count.replace('%1$d', value).replace('%2$d', bar.max);
    }

    function finish(message) {
        clearTimeout(timer);
        fields = null;
        status.textContent = message;
        pause.hidden = note.hidden = true;
        back.hidden = false;
    }

    function stop() {
        if (!fields || paused) return;
        paused = true;
        clearTimeout(timer);
        pause.disabled = true;
        if (pending) status.textContent = labels.pausing;
        else finish(labels.paused);
    }

    async function sendBatch() {
        if (paused || pending || !fields) return;
        pending = true;
        status.textContent = labels.sending;
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 60000);
        try {
            const response = await fetch(endpoint, {
                method: 'POST', mode: 'same-origin', credentials: 'same-origin',
                cache: 'no-store', redirect: 'error', referrerPolicy: 'no-referrer',
                signal: controller.signal, body: fields
            });
            if (!response.ok) return finish(labels.stopped);
            const data = await response.json();
            if (data.total !== bar.max || !Number.isInteger(data.accepted) ||
                data.accepted < bar.value || data.accepted > Math.min(bar.max, bar.value + 5)) {
                return finish(labels.stopped);
            }
            const advanced = data.accepted > bar.value;
            showCount(data.accepted);
            if (data.status === 'complete' && data.accepted === bar.max) return finish(labels.complete);
            if (data.status === 'paused') return finish(labels.paused);
            if (data.status !== 'more' || !advanced || data.accepted === bar.max ||
                !Number.isInteger(data.wait) || data.wait < 0 || data.wait >= 600 ||
                typeof data.next !== 'string' || !data.next || data.next === fields.get('binding') ||
                typeof data.nonce !== 'string' || !data.nonce) return finish(labels.stopped);
            if (paused) return finish(labels.paused);

            // Keep continuation credentials only in memory, never in the URL or saved form.
            fields.set('binding', data.next);
            fields.set('_wpnonce', data.nonce);
            const delay = data.wait ? (data.wait + 1) * 1000 : 1800;
            status.textContent = data.wait ? labels.wait.replace('%s',
                new Date(Date.now() + delay).toLocaleTimeString(document.documentElement.lang || undefined))
                : labels.next;
            timer = setTimeout(sendBatch, delay);
        } catch {
            // A missing response can still mean the mail service took the message.
            finish(labels.stopped);
        } finally {
            pending = false;
            clearTimeout(timeout);
        }
    }

    pause.addEventListener('click', stop);
    window.addEventListener('pagehide', stop);
    form.addEventListener('submit', event => {
        event.preventDefault();
        if (started || !ack.checked || !form.reportValidity()) return;
        started = true;
        fields = new URLSearchParams(new FormData(form));
        fields.set('run', 'yes');
        fields.set('_wpnonce', labels.nonce);
        ack.checked = false;
        button.disabled = true;
        review.hidden = true;
        document.querySelector('h1').textContent = labels.title;
        showCount(bar.value);
        panel.hidden = false;
        panel.focus();
        window.scrollTo(0, 0);
        sendBatch();
    });

    // If scripting is unavailable, the original form and nonce cover the first batch only.
    ack.checked = false;
    for (const item of later) {
        item.dataset.batch = 'now';
        item.querySelector('small').textContent = first.textContent;
    }
    document.getElementById('ytn-scope').textContent = labels.scope;
    button.textContent = labels.send;
})();
