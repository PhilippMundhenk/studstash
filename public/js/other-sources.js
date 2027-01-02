// The switched-off sources that might have a set without instructions (#225), in the add dialog
// and in the dialog of a card (src/templates/other-sources.php). Nothing is fetched from such a
// source without a click: "Look" asks it about this one set, "Download" then fetches the set from
// it for this set only, "Switch on" turns it on for every set in config.json (advanced mode).
// app.js calls window.StudstashOther.show() for the add dialog; the cards' buttons are handled here.
(function () {
    'use strict';
    const I18N = JSON.parse(document.getElementById('i18n').textContent);

    function tr(key, ...args) {
        const s = I18N[key] || key;
        let i = 0;
        return s.replace(/%[sd]/g, () => (i < args.length ? String(args[i++]) : ''));
    }

    /** POSTs a form; the answer's JSON and status, or null when the server could not be reached. */
    async function call(url, params) {
        try {
            const res = await fetch(url, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json', 'X-Studstash': '1' },
                body: new URLSearchParams(params).toString(),
            });
            return { status: res.status, data: await res.json() };
        } catch (err) {
            return null;
        }
    }

    /** What the panel is showing now: the set and what happens when it was downloaded. */
    const state = new WeakMap();

    async function look(panel, item) {
        const { id } = state.get(panel);
        const name = item.dataset.source;
        const button = item.querySelector('.other-look');
        const result = item.querySelector('.other-result');
        button.disabled = true;
        result.textContent = tr('other.looking', name);
        const answer = await call('api.php?action=source_look', { set_id: id, source: name });
        button.disabled = false;
        const data = answer === null ? null : answer.data;
        if (data === null) {
            result.textContent = tr('other.network');
        } else if (!data.ok) {
            result.textContent = tr('other.look_failed', name);
        } else if (data.found) {
            result.textContent = data.pages > 0 ? tr('other.found_pages', name, data.pages) : tr('other.found_pdfs', name, data.pdfs);
            const get = item.querySelector('.other-get');
            get.hidden = false;
            get.focus();
        } else {
            result.textContent = tr(data.reason === 'none' ? 'other.none' : 'other.unreachable', name);
        }
    }

    async function get(panel, item) {
        const { id, onAdded } = state.get(panel);
        const name = item.dataset.source;
        const buttons = Array.from(item.querySelectorAll('button'));
        const result = item.querySelector('.other-result');
        for (const b of buttons) b.disabled = true;
        result.textContent = tr('other.downloading', name);
        const answer = await call('api.php?action=download', { set_id: id, source: name, once: '1' });
        if (answer !== null && answer.data.ok) {
            onAdded(Object.keys(answer.data.results)[0]);
            return;
        }
        for (const b of buttons) b.disabled = false;
        result.textContent = answer === null ? tr('other.network') : tr('other.download_failed', name);
    }

    async function enable(item) {
        const name = item.dataset.source;
        const button = item.querySelector('.other-enable');
        const result = item.querySelector('.other-result');
        button.disabled = true;
        const answer = await call('settings-api.php?action=set', { section: 'sources', key: item.dataset.key, value: '1' });
        button.disabled = false;
        if (answer !== null && answer.data.ok) {
            button.hidden = true;
            result.textContent = tr('other.enabled', name);
        } else if (answer !== null && answer.data.kind === 'environment') {
            result.textContent = tr('other.enable_env');
        } else {
            result.textContent = answer === null ? tr('other.network') : tr('other.enable_failed');
        }
    }

    function bind(panel) {
        panel.addEventListener('click', (e) => {
            const button = e.target.closest('button');
            const item = button === null ? null : button.closest('.other-source');
            if (item === null) return;
            if (button.classList.contains('other-look')) look(panel, item);
            else if (button.classList.contains('other-get')) get(panel, item);
            else if (button.classList.contains('other-enable')) enable(item);
        });
    }

    /**
     * Shows the panel for one set: id "lego/2847", kept the text above the sources (or ''),
     * onAdded(id) after a download from one of them.
     */
    function show(panel, id, kept, onAdded) {
        state.set(panel, { id: id, onAdded: onAdded });
        const keptText = panel.querySelector('.other-kept');
        keptText.textContent = kept;
        keptText.hidden = kept === '';
        for (const item of panel.querySelectorAll('.other-source')) {
            for (const b of item.querySelectorAll('button')) b.disabled = false;
            const getButton = item.querySelector('.other-get');
            if (getButton !== null) getButton.hidden = true;
            const result = item.querySelector('.other-result');
            if (result !== null) result.textContent = '';
        }
        panel.hidden = false;
    }

    function hide(panel) {
        panel.hidden = true;
    }

    const panels = Array.from(document.querySelectorAll('[data-other]'));
    for (const panel of panels) bind(panel);
    window.StudstashOther = { show: show, hide: hide };

    // the card of a set without instructions (advanced mode): its own dialog
    const dialog = document.getElementById('other-dialog');
    if (dialog === null) return;
    const panel = dialog.querySelector('[data-other]');
    document.getElementById('other-close').addEventListener('click', () => dialog.close());
    document.addEventListener('click', (e) => {
        const open = e.target.closest('.other-open');
        if (open === null) return;
        document.getElementById('other-dialog-title').textContent = tr('other.dialog_title', open.dataset.number);
        show(panel, open.dataset.id, '', () => window.location.reload());
        dialog.showModal();
        panel.querySelector('button').focus();
    });
})();
