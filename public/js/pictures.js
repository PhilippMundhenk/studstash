// The pictures of one set (#217): "Use this picture as the main picture", adding pictures (choose,
// drop or paste) and the address of the LEGO shop page. Only in advanced mode; strings come from
// <script id="pictures-i18n">. Works on plain http: no clipboard API, only the paste event.
(function () {
    'use strict';
    const section = document.getElementById('set-gallery');
    if (!section) return;
    const I18N = JSON.parse(document.getElementById('pictures-i18n').textContent);
    const status = document.getElementById('picture-status');
    const id = section.dataset.id;
    const HEADERS = { Accept: 'application/json', 'X-Studstash': '1' };

    function tr(key, ...args) {
        let i = 0;
        return I18N[key].replace(/%[sd]/g, () => String(args[i++]));
    }

    function say(target, text, kind) {
        target.textContent = text;
        target.className = 'set-status' + (kind ? ' ' + kind : '');
    }

    // sends a form to the API; true when the server said ok, otherwise the reason is shown
    async function send(action, body, target, failKey) {
        try {
            const res = await fetch('api.php?action=' + action, { method: 'POST', headers: HEADERS, body });
            const data = await res.json();
            if (data.ok) return data;
            say(target, tr(failKey, data.error), 'err');
        } catch (err) {
            say(target, tr('status.network_error', err.message), 'err');
        }
        return null;
    }

    for (const button of section.querySelectorAll('.picture-use')) {
        button.addEventListener('click', async () => {
            const body = new URLSearchParams({ set_id: id, file: button.dataset.file });
            if (await send('main_picture', body, status, 'pictures.main_failed')) window.location.reload();
        });
    }

    async function upload(files) {
        const pictures = Array.from(files).filter((f) => f.type === 'image/jpeg' || f.type === 'image/png');
        if (pictures.length === 0) {
            say(status, I18N['pictures.not_a_picture'], 'err');
            return;
        }
        say(status, I18N['pictures.adding'], '');
        const body = new FormData();
        body.append('set_id', id);
        // pasted pictures are all called image.png: the server names them itself
        for (const file of pictures) body.append('pictures[]', file, file.name || 'pasted.png');
        if (await send('add_pictures', body, status, 'pictures.failed')) window.location.reload();
    }

    const input = document.getElementById('picture-files');
    const drop = document.getElementById('picture-drop');
    if (input && drop) {
        input.addEventListener('change', () => upload(input.files));
        drop.addEventListener('dragover', (event) => {
            event.preventDefault();
            drop.classList.add('picture-drop--over');
        });
        drop.addEventListener('dragleave', () => drop.classList.remove('picture-drop--over'));
        drop.addEventListener('drop', (event) => {
            event.preventDefault();
            drop.classList.remove('picture-drop--over');
            upload(event.dataTransfer.files);
        });
        // a picture copied from another page (the LEGO shop page) pasted anywhere on the set page
        document.addEventListener('paste', (event) => {
            const target = event.target;
            if (target && (target.tagName === 'INPUT' || target.tagName === 'TEXTAREA')) return;
            const files = Array.from(event.clipboardData ? event.clipboardData.items : [])
                .filter((item) => item.kind === 'file')
                .map((item) => item.getAsFile())
                .filter(Boolean);
            if (files.length === 0) return;
            event.preventDefault();
            upload(files);
        });
    }

    const shop = document.getElementById('shop-form');
    if (shop) {
        const shopStatus = document.getElementById('shop-status');
        shop.addEventListener('submit', async (event) => {
            event.preventDefault();
            const field = document.getElementById('shop-url');
            const data = await send('shop_url', new URLSearchParams({ set_id: id, url: field.value }), shopStatus, 'pictures.shop_failed');
            if (!data) return;
            field.value = data.url;
            document.getElementById('set-shop').href = data.url;
            say(shopStatus, I18N['pictures.shop_saved'], 'ok');
        });
    }
})();
