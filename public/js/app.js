// The collection page: add-set dialog, search, sold filter, card menus, rename, sold and delete.
// The shared chrome (menu, theme, language) is in chrome.js.
// Strings come from the JSON in <script id="i18n">; changes go to api.php with the X-Studstash header.
(function () {
    'use strict';
    const I18N = JSON.parse(document.getElementById('i18n').textContent);
    const status = document.getElementById('status');
    const search = document.getElementById('search');
    const cards = document.getElementById('cards');
    const count = document.getElementById('count');
    const showSoldBox = document.getElementById('show-sold');
    const soldCount = document.getElementById('sold-count');
    const emptyFiltered = document.getElementById('empty-filtered');

    // sprintf-lite: replaces %s and %d in order
    function tr(key, ...args) {
        const s = I18N[key] || key;
        let i = 0;
        return s.replace(/%[sd]/g, () => (i < args.length ? String(args[i++]) : ''));
    }

    async function post(action, params) {
        const res = await fetch('api.php?action=' + action, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
                'Accept': 'application/json',
                'X-Studstash': '1',
            },
            body: new URLSearchParams(params).toString(),
        });
        return res.json();
    }

    function setStatus(msg, ok) {
        status.textContent = msg;
        status.className = 'toast ' + (ok ? 'ok' : 'err');
    }

    // ---- add-set dialog (#12): one box, the whole page locked while the download runs ----
    const ADDED = 'studstash.added';
    const fab = document.getElementById('add-open');
    const dialog = document.getElementById('add-dialog');
    const addForm = document.getElementById('add-form');
    const addInput = document.getElementById('add-number');
    const addSubmit = document.getElementById('add-submit');
    const addCancel = document.getElementById('add-cancel');
    const progress = document.getElementById('add-progress');
    const progressText = document.getElementById('add-progress-text');
    const jobsBox = document.getElementById('add-jobs');
    const addError = document.getElementById('add-error');
    const choicesBox = document.getElementById('add-choices');
    const copiesBox = document.getElementById('add-copies');
    // advanced mode with more than one source (#52): automatic, or one chosen source
    const sourceSelect = document.getElementById('add-source');
    let busy = false;
    let added = [];
    // #225: the switched-off sources that might have a set the switched-on ones had nothing for
    const otherPanel = dialog.querySelector('[data-other]');
    let offer = null;
    // brand first (#147): LEGO and COBI download by number; every other brand goes to the by-hand form
    const BRAND_KEY = 'studstash.addBrand';
    const brandPick = document.getElementById('brand-pick');
    const brandButtons = Array.from(brandPick.querySelectorAll('button'));
    const AUTO_BRANDS = JSON.parse(brandPick.dataset.auto);
    // the colour chip of each brand (set here: the page's policy does not allow inline styles)
    for (const b of brandButtons) b.style.setProperty('--chip', 'hsl(' + Number(b.dataset.hue) + ' 65% 45%)');
    const addLabel = document.querySelector('label[for="add-number"]');
    const addHint = document.getElementById('add-hint');
    let brand = 'lego';
    const shown = (n) => n.replace(/^cobi\//, '');
    // COBI numbers go to the COBI source as cobi/<number>
    const withBrand = (n) => (brand === 'cobi' && !n.includes('/') ? 'cobi/' + n : n);

    function lock(on) {
        busy = on;
        dialog.setAttribute('aria-busy', on ? 'true' : 'false');
        dialog.classList.toggle('is-busy', on);
        // visibly locked: the box and both buttons are disabled until the download has finished
        addInput.disabled = on;
        for (const b of brandButtons) b.disabled = on;
        addSubmit.disabled = on;
        addCancel.disabled = on;
        progress.hidden = !on;
    }

    function showErrors(messages) {
        addError.replaceChildren(...messages.map((m) => {
            const p = document.createElement('p');
            p.textContent = m;
            return p;
        }));
    }

    // Several sets share a number (#16): big buttons, one per variant; a tap puts the variant in
    // the box in place of the number and sends again
    function showChoices(pending) {
        choicesBox.hidden = pending === null;
        if (pending === null) return;
        const question = document.createElement('p');
        question.className = 'choices-question';
        question.textContent = tr('add.choose', pending.number);
        const buttons = pending.choices.map((c) => {
            const b = document.createElement('button');
            b.type = 'button';
            b.className = 'btn choice';
            const name = document.createElement('strong');
            name.textContent = c.name;
            const details = document.createElement('span');
            details.textContent = ['#' + c.number, c.year, c.pieces === null ? null : tr('add.pieces', c.pieces), c.owned ? tr('add.owned') : null]
                .filter((x) => x !== null).join(' · ');
            b.append(name, details);
            b.addEventListener('click', () => {
                addInput.value = addInput.value.split(/[\s,]+/).map((n) => (n === pending.number ? c.number : n)).join(', ');
                addForm.requestSubmit();
            });
            return b;
        });
        choicesBox.replaceChildren(question, ...buttons);
        buttons[0].focus();
    }

    function openDialog() {
        added = [];
        addCancel.textContent = tr('add.cancel');
        showErrors([]);
        showChoices(null);
        let remembered = 'lego';
        try {
            remembered = window.localStorage.getItem(BRAND_KEY) || 'lego';
        } catch (err) {
            // no storage: LEGO
        }
        chooseBrand(brandButtons.some((b) => b.dataset.brand === remembered) ? remembered : 'lego', false);
        dialog.showModal();
        if (AUTO_BRANDS.includes(brand)) {
            addInput.focus();
            addInput.select();
        } else {
            document.getElementById('manual-name').focus();
        }
    }

    function chooseBrand(slug, remember) {
        brand = slug;
        for (const b of brandButtons) b.setAttribute('aria-pressed', b.dataset.brand === slug ? 'true' : 'false');
        if (remember) {
            try {
                window.localStorage.setItem(BRAND_KEY, slug);
            } catch (err) {
                // not remembered
            }
        }
        const auto = AUTO_BRANDS.includes(slug);
        if (auto) {
            const cobi = slug === 'cobi';
            addLabel.textContent = tr(cobi ? 'add.label_cobi' : 'add.label');
            addHint.textContent = tr(cobi ? 'add.hint_cobi' : 'add.hint');
        } else {
            const select = document.getElementById('manual-brand');
            if (select) select.value = slug;
        }
        showManual(!auto, remember);
    }

    for (const b of brandButtons) b.addEventListener('click', () => { if (!busy) chooseBrand(b.dataset.brand, true); });

    function finish() {
        // something was added: show the collection with the new cards highlighted
        if (added.length > 0) {
            sessionStorage.setItem(ADDED, JSON.stringify(added));
            window.location.reload();
        }
    }

    fab.addEventListener('click', openDialog);
    addCancel.addEventListener('click', () => dialog.close());
    dialog.addEventListener('close', finish);
    // Escape closes the dialog only when nothing runs
    dialog.addEventListener('cancel', (e) => {
        if (busy) e.preventDefault();
    });

    /**
     * One set: null when it was added; {choices} when several variants share the number; {message}
     * when it is already in the collection (not kept in the box); else the message for the person.
     */
    // Per-file progress (#57): while the download request runs, the server counts the files in
    // api.php?action=progress; the dialog shows "2 of 7 files". A late answer for an earlier set is
    // ignored.
    let watching = null;
    async function watchProgress(number) {
        try {
            const p = await (await fetch('api.php?action=progress&set_id=' + encodeURIComponent(number), { headers: { 'Accept': 'application/json' } })).json();
            if (watching !== number || !p.active) return;
            if (p.phase === 'files' && p.total > 0) progressText.textContent = tr('add.files', number, p.done, p.total);
            else if (p.phase === 'storing') progressText.textContent = tr('add.storing', number);
        } catch (err) {
            // the download's own answer reports problems
        }
    }

    async function addOne(number) {
        let data;
        watching = number;
        const timer = window.setInterval(() => watchProgress(number), 300);
        try {
            const params = { set_id: number, only_new: '1' };
            if (sourceSelect && sourceSelect.value !== '') params.source = sourceSelect.value;
            data = await post('download', params);
        } catch (err) {
            return tr('add.error.network');
        } finally {
            window.clearInterval(timer);
            watching = null;
        }
        if (data.owned) {
            const o = Object.values(data.owned)[0];
            return { message: tr('add.already', o.name, o.number), copy: { id: Object.keys(data.owned)[0], number: o.number, name: o.name } };
        }
        if (data.needs_choice) return { number: number, choices: Object.values(data.choices)[0] };
        if (data.ok) {
            const id = Object.keys(data.results)[0];
            added.push({ id: id, number: number, missing: data.no_instructions.includes(id) });
            if (data.no_instructions.includes(id)) offer = { id: id, number: number, kept: true };
            return null;
        }
        if (data.kind === 'invalid') return tr('add.error.invalid', shown(data.invalid));
        if (data.kind === 'source') return tr('add.error.source', sourceSelect.value);
        const kind = Object.values(data.kinds || {})[0] || 'failed';
        if (kind === 'partial') added.push({ id: Object.keys(data.results)[0], number: number, missing: false });
        if (kind === 'not_found') offer = { id: Object.keys(data.kinds)[0], number: number, kept: false };
        const keys = { not_found: 'add.error.not_found', partial: 'add.error.partial' };
        return tr(keys[kind] || 'add.error.failed', shown(number));
    }

    // Several numbers (#116): one request puts them in the download queue (docs/queue.md); then the
    // dialog follows api.php?action=queue and shows what each set is doing until all are finished.
    const key = (n) => (n.includes('/') ? n : 'lego/' + n);
    const wait = (ms) => new Promise((resolve) => window.setTimeout(resolve, ms));
    const FAIL_TEXT = { unknown: 'add.error.not_found', partial: 'add.error.partial' };

    function showJobs(rows) {
        jobsBox.replaceChildren(...rows.map((r) => {
            const li = document.createElement('li');
            li.dataset.state = r.state;
            li.textContent = tr('queue.set_number', r.number) + ': ' + r.text;
            return li;
        }));
    }

    /** What a set's job is doing, for the list and for the end: null while it is still open. */
    function jobOutcome(job) {
        if (job.state === 'done') return { ok: true, missing: job.result === 'no_instructions', text: tr('queue.state.done') };
        if (job.state === 'failed' || job.reason === 'retry') return { ok: false, partial: job.reason === 'partial', key: FAIL_TEXT[job.reason] || 'add.error.failed' };
        return null;
    }

    function jobText(job) {
        if (job.state !== 'running') return tr('queue.state.queued');
        if (job.phase === 'files' && job.total > 0) return tr('queue.files', job.done, job.total);
        if (job.phase === 'storing') return tr('queue.phase.storing');
        return job.phase === 'files' ? tr('queue.phase.files') : tr('queue.phase.lookup');
    }

    async function addQueued(numbers) {
        const out = { failed: [], messages: [], copies: [], pending: null };
        let list = numbers.slice();
        let jobs = null;
        progressText.textContent = tr('add.queue_working', numbers.length);
        while (list.length > 0 && jobs === null) {
            const params = { set_id: list.join(','), only_new: '1', queue: '1' };
            if (sourceSelect && sourceSelect.value !== '') params.source = sourceSelect.value;
            let data;
            try {
                data = await post('download', params);
            } catch (err) {
                out.messages.push(tr('add.error.network'));
                out.failed.push(...list);
                return out;
            }
            if (data.owned) {
                // named, not queued again; the rest goes on
                for (const [id, o] of Object.entries(data.owned)) {
                    out.messages.push(tr('add.already', o.name, o.number));
                    out.copies.push({ id: id, number: o.number, name: o.name });
                }
                const rest = list.filter((n) => !(key(n) in data.owned));
                if (rest.length === list.length) {
                    out.failed.push(...list);
                    return out;
                }
                list = rest;
            } else if (data.kind === 'invalid') {
                out.messages.push(tr('add.error.invalid', data.invalid));
                out.failed.push(data.invalid);
                list = list.filter((n) => n !== data.invalid);
            } else if (data.needs_choice) {
                // nothing is queued until the person has said which set is meant
                const first = Object.keys(data.choices)[0];
                out.pending = { number: list.find((n) => key(n) === first) || first.split('/').pop(), choices: data.choices[first] };
                out.failed.push(...list);
                return out;
            } else if (data.ok && data.queued) {
                jobs = data.jobs;
            } else {
                out.messages.push(data.kind === 'source' ? tr('add.error.source', sourceSelect.value) : tr('add.error.failed', list.map(shown).join(', ')));
                out.failed.push(...list);
                return out;
            }
        }
        if (jobs === null) return out;
        const ids = Object.keys(jobs);
        const number = (id) => shown(list.find((n) => key(n) === id) || id.split('/').pop());
        progressText.textContent = tr('add.queue_working', ids.length);
        const outcomes = {};
        const absent = {};
        let misses = 0;
        while (Object.keys(outcomes).length < ids.length) {
            let view;
            try {
                view = await (await fetch('api.php?action=queue', { headers: { 'Accept': 'application/json' } })).json();
                misses = 0;
            } catch (err) {
                misses += 1;
                if (misses >= 5) {
                    out.messages.push(tr('add.error.network'));
                    out.failed.push(...ids.filter((id) => !(id in outcomes)).map(number));
                    break;
                }
                await wait(1000);
                continue;
            }
            const rows = [];
            for (const id of ids) {
                const job = (view.jobs || []).find((j) => j.set === id);
                let outcome = id in outcomes ? outcomes[id] : null;
                if (outcome === null && job === undefined) {
                    // gone from the queue (removed by somebody): give it a moment, then say it did not work
                    absent[id] = (absent[id] || 0) + 1;
                    if (absent[id] >= 5) outcome = { ok: false, key: 'add.error.failed' };
                } else if (outcome === null) {
                    outcome = jobOutcome(job);
                }
                if (outcome !== null) outcomes[id] = outcome;
                rows.push({
                    number: number(id),
                    state: outcome === null ? (job ? job.state : 'queued') : (outcome.ok ? 'done' : 'failed'),
                    text: outcome === null ? jobText(job || { state: 'queued' }) : (outcome.ok ? outcome.text : tr(outcome.key, number(id))),
                });
            }
            showJobs(rows);
            if (Object.keys(outcomes).length < ids.length) await wait(700);
        }
        for (const id of ids) {
            const o = outcomes[id];
            if (o === undefined) continue;
            if (o.ok || o.partial) added.push({ id: id, number: number(id), missing: o.ok && o.missing });
            if (!o.ok) {
                out.messages.push(tr(o.key, number(id)));
                out.failed.push(number(id));
            }
        }
        return out;
    }

    /**
     * Offers the switched-off sources for the set of the last single download (#225): after "not
     * found" or after a set was kept without instructions; advanced mode only (the panel is not in
     * the simple page). True when shown.
     */
    function offerOthers() {
        const o = offer;
        if (o === null || otherPanel === null || brand !== 'lego') return false;
        window.StudstashOther.show(otherPanel, o.id, o.kept ? tr('other.kept', shown(o.number)) : '', (id) => {
            added = added.filter((a) => a.id !== id);
            added.push({ id: id, number: shown(o.number), missing: false });
            dialog.close();
        });
        return true;
    }

    addForm.addEventListener('submit', async (e) => {
        e.preventDefault();
        if (busy) return;
        const numbers = addInput.value.split(/[\s,]+/).filter((n) => n !== '').map(withBrand);
        if (numbers.length === 0) {
            showErrors([tr('add.error.empty')]);
            addInput.focus();
            return;
        }
        // words without any number ("fire station"): search the catalog by name (#24)
        if (numbers.every((n) => !/^[0-9]/.test(shown(n))) && /\p{L}/u.test(addInput.value)) {
            if (brand !== 'lego') {
                showErrors([tr('add.error.name_lego_only')]);
                addInput.focus();
                return;
            }
            await searchByName(addInput.value.trim());
            return;
        }
        showErrors([]);
        showChoices(null);
        showCopies([]);
        offer = null;
        if (otherPanel !== null) window.StudstashOther.hide(otherPanel);
        lock(true);
        jobsBox.replaceChildren();
        let failed = [];
        let messages = [];
        let copies = [];
        let pending = null;
        if (numbers.length > 1) {
            ({ failed, messages, copies, pending } = await addQueued(numbers));
        } else {
            // a single number keeps the direct flow: the request itself downloads the set
            progressText.textContent = tr('add.looking_up', shown(numbers[0]));
            const answer = await addOne(numbers[0]);
            if (answer !== null) {
                failed.push(numbers[0]);
                if (typeof answer === 'string') messages.push(answer);
                else if (answer.choices) pending = answer;
                else {
                    failed.pop();
                    messages.push(answer.message);
                    copies.push(answer.copy);
                }
            }
        }
        if (failed.length === 0 && messages.length === 0) {
            progressText.textContent = tr('add.done');
            await askMandatory();
            if (offerOthers()) {
                // kept without instructions: the dialog stays for the other sources; Close shows the set
                lock(false);
                tagsBox.hidden = true;
                addInput.value = '';
                addCancel.textContent = tr('add.close');
                return;
            }
            dialog.close();
            return;
        }
        lock(false);
        // the box keeps what did not work, so a typo is fixed in place
        addInput.value = failed.map(shown).join(', ');
        if (added.length > 0) addCancel.textContent = tr('add.close');
        showErrors(messages);
        addInput.focus();
        showChoices(pending);
        showCopies(copies);
        offerOthers();
    });

    // ---- tags (#20) ----
    const TAGS = JSON.parse(document.getElementById('tag-groups').textContent);
    const tagsBox = document.getElementById('add-tags');

    async function saveTags(ids, assign) {
        const params = new URLSearchParams({ set_ids: ids.join(',') });
        for (const [group, value] of Object.entries(assign)) params.append('tags[' + group + ']', value);
        try {
            const res = await fetch('api.php?action=tags_set', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json', 'X-Studstash': '1' },
                body: params.toString(),
            });
            return await res.json();
        } catch (err) {
            return { ok: false, error: tr('add.error.network') };
        }
    }

    // Mandatory tag groups: after adding, big buttons ask for a value of each before the dialog
    // closes (children choose where the set goes); resolves once the tags are saved
    function askMandatory() {
        const groups = Object.entries(TAGS).filter(([, g]) => g.mandatory && g.values.length > 0);
        if (groups.length === 0 || added.length === 0) return Promise.resolve();
        progress.hidden = true;
        const chosen = {};
        return new Promise((resolve) => {
            const parts = [];
            const error = document.createElement('p');
            error.className = 'add-error';
            error.setAttribute('role', 'alert');
            for (const [slug, group] of groups) {
                const question = document.createElement('p');
                question.className = 'choices-question';
                question.textContent = tr('tags.where', group.name);
                const row = document.createElement('div');
                row.className = 'tag-buttons';
                row.setAttribute('role', 'group');
                row.setAttribute('aria-label', group.name);
                for (const value of group.values) {
                    const b = document.createElement('button');
                    b.type = 'button';
                    b.className = 'btn btn-big tag-choice';
                    b.textContent = value;
                    b.setAttribute('aria-pressed', 'false');
                    b.addEventListener('click', async () => {
                        chosen[slug] = value;
                        for (const other of row.children) other.setAttribute('aria-pressed', other === b ? 'true' : 'false');
                        if (Object.keys(chosen).length < groups.length) return;
                        const r = await saveTags(added.map((a) => a.id), chosen);
                        if (r.ok) resolve();
                        else error.textContent = r.error;
                    });
                    row.append(b);
                }
                parts.push(question, row);
            }
            tagsBox.replaceChildren(...parts, error);
            tagsBox.hidden = false;
            tagsBox.querySelector('button').focus();
        });
    }

    // ---- a set by name or picture (#24): the local catalog, big pictures to tap ----
    async function searchByName(query) {
        showErrors([]);
        showChoices(null);
        lock(true);
        progressText.textContent = tr('add.searching', query);
        let data;
        try {
            data = await (await fetch('api.php?action=search_sets&q=' + encodeURIComponent(query), { headers: { 'Accept': 'application/json' } })).json();
        } catch (err) {
            data = null;
        }
        lock(false);
        addInput.focus();
        if (data === null) return showErrors([tr('add.error.network')]);
        if (!data.available) return showErrors([tr('add.search_no_catalog')]);
        if (data.sets.length === 0) return showErrors([tr('add.search_none', query)]);
        showResults(data.sets);
    }

    function showResults(sets) {
        const question = document.createElement('p');
        question.className = 'choices-question';
        question.textContent = tr('add.search_question');
        const grid = document.createElement('div');
        grid.className = 'search-results';
        const buttons = sets.map((set) => {
            const b = document.createElement('button');
            b.type = 'button';
            b.className = 'btn search-result';
            b.dataset.year = set.year === null ? '' : String(set.year);
            if (set.image !== null) {
                const img = document.createElement('img');
                img.src = set.image;
                img.alt = '';
                img.loading = 'lazy';
                b.append(img);
            }
            const name = document.createElement('strong');
            name.textContent = set.name;
            const details = document.createElement('span');
            details.textContent = ['#' + set.set_num, set.year].filter((x) => x !== null).join(' · ');
            b.append(name, details);
            b.addEventListener('click', () => {
                addInput.value = set.set_num;
                addForm.requestSubmit();
            });
            return b;
        });
        grid.append(...buttons);
        const parts = [question];
        // a year to narrow many results down
        const years = [...new Set(sets.map((set) => set.year).filter((y) => y !== null))].sort((a, b) => b - a);
        if (years.length > 1) {
            const label = document.createElement('label');
            label.className = 'field-label';
            label.textContent = tr('add.search_year');
            const select = document.createElement('select');
            select.className = 'search-year';
            select.append(new Option(tr('add.search_all_years'), ''), ...years.map((y) => new Option(String(y), String(y))));
            select.addEventListener('change', () => {
                for (const b of buttons) b.hidden = select.value !== '' && b.dataset.year !== select.value;
            });
            label.append(select);
            parts.push(label);
        }
        parts.push(grid);
        choicesBox.replaceChildren(...parts);
        choicesBox.hidden = false;
        buttons[0].focus();
    }

    // A set already owned (#29, #63): a button adds one more copy; it only ever adds, so it works
    // in simple mode too
    function showCopies(owned) {
        copiesBox.hidden = owned.length === 0;
        copiesBox.replaceChildren(...owned.map((o) => {
            const b = document.createElement('button');
            b.type = 'button';
            b.className = 'btn add-copy';
            b.textContent = tr('add.another_copy', o.name);
            b.addEventListener('click', async () => {
                b.disabled = true;
                let data;
                try {
                    data = await post('add_copy', { set_id: o.id });
                } catch (err) {
                    data = { ok: false };
                }
                const note = document.createElement('p');
                note.className = 'add-copy-note';
                if (data.ok) {
                    note.textContent = tr('add.copy_added', o.name, data.quantity);
                    added.push({ id: o.id, number: o.number, missing: false });
                    addCancel.textContent = tr('add.close');
                } else {
                    note.textContent = tr('add.error.failed', o.number);
                }
                b.replaceWith(note);
            });
            return b;
        }));
    }

    // ---- adding a set by hand (#61, advanced mode): brand, name, number, PDFs or booklet photos, cover ----
    const manualForm = document.getElementById('manual-form');

    function showManual(on, focus) {
        addForm.hidden = on;
        manualForm.hidden = !on;
        if (focus) (on ? document.getElementById('manual-name') : addInput).focus();
    }

    {
        const fields = document.getElementById('manual-fields');
        const brandSelect = document.getElementById('manual-brand');
        const newBrand = document.getElementById('manual-new-brand');
        const brandName = document.getElementById('manual-brand-name');
        const name = document.getElementById('manual-name');
        const number = document.getElementById('manual-number');
        const files = document.getElementById('manual-files');
        const cover = document.getElementById('manual-cover');
        const manualError = document.getElementById('manual-error');
        const manualProgress = document.getElementById('manual-progress');
        const manualSubmit = document.getElementById('manual-submit');
        const manualBack = document.getElementById('manual-cancel');

        const manualLock = (on) => {
            busy = on;
            dialog.setAttribute('aria-busy', on ? 'true' : 'false');
            dialog.classList.toggle('is-busy', on);
            fields.disabled = on;
            manualSubmit.disabled = on;
            manualBack.disabled = on;
            for (const b of brandButtons) b.disabled = on;
            manualProgress.hidden = !on;
        };
        const fail = (message, field) => {
            manualError.textContent = message;
            if (field) field.focus();
        };
        // the request with the files; multipart, so no Content-Type of our own
        const send = async (action, body) => {
            const res = await fetch('api.php?action=' + action, { method: 'POST', headers: { 'Accept': 'application/json', 'X-Studstash': '1' }, body: body });
            return { status: res.status, data: await res.json() };
        };

        manualBack.addEventListener('click', () => dialog.close());
        brandSelect.addEventListener('change', () => {
            newBrand.hidden = brandSelect.value !== '__new';
            if (!newBrand.hidden) brandName.focus();
            for (const b of brandButtons) b.setAttribute('aria-pressed', b.dataset.brand === brandSelect.value ? 'true' : 'false');
        });

        manualForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            manualError.textContent = '';
            if (name.value.trim() === '') return fail(tr('manual.error.name'), name);
            if (brandSelect.value === '__new' && brandName.value.trim() === '') return fail(tr('manual.error.brand_name'), brandName);
            manualLock(true);
            document.getElementById('manual-progress-text').textContent = tr('manual.saving', name.value.trim());
            let message;
            try {
                let slug = brandSelect.value;
                if (slug === '__new') {
                    const made = await send('brand', new URLSearchParams({ name: brandName.value.trim() }));
                    if (!made.data.ok) throw new Error(made.data.error);
                    slug = made.data.id;
                }
                const body = new FormData();
                body.append('brand', slug);
                body.append('name', name.value.trim());
                body.append('number', number.value.trim());
                for (const f of files.files) body.append('instructions[]', f);
                if (cover.files.length > 0) body.append('cover', cover.files[0]);
                const r = await send('add', body);
                if (r.data.ok) {
                    added.push({ id: r.data.id, number: r.data.id.split('/')[1], missing: false });
                    manualProgress.hidden = true;
                    await askMandatory();
                    dialog.close();
                    return;
                }
                message = r.status === 409 ? tr('manual.error.exists') : tr('manual.error.failed', r.data.error);
            } catch (err) {
                message = err instanceof TypeError || err instanceof SyntaxError ? tr('add.error.network') : tr('manual.error.failed', err.message);
            }
            manualLock(false);
            fail(message, name);
        });
    }

    if (!cards) return;
    let items = Array.from(cards.children);
    // the collection is paged by the server (#124): the first cards are in the page, the next ones
    // come with the scrolling (public/js/lists.js), a filter asks the server again
    const more = document.getElementById('cards-more');
    let nextOffset = more && more.dataset.next ? Number(more.dataset.next) : null;
    let total = Number(cards.dataset.total || items.length);
    let soldTotal = Number(cards.dataset.sold || 0);
    let generation = 0;

    // the sets just added: highlighted, the first one scrolled into view, and a toast
    const justAdded = JSON.parse(sessionStorage.getItem(ADDED) || '[]');
    sessionStorage.removeItem(ADDED);
    async function showJustAdded() {
        for (const a of justAdded) await loadUntil(a.id);
        const fresh = justAdded.map((a) => cards.querySelector('.card[data-id="' + CSS.escape(a.id) + '"]')).filter((c) => c !== null);
        fresh.forEach((c) => c.classList.add('is-new'));
        if (fresh.length > 0) fresh[0].scrollIntoView({ block: 'center' });
        const missing = justAdded.filter((a) => a.missing).map((a) => a.number);
        setStatus(tr('add.added', justAdded.map((a) => a.number).join(', '))
            + (missing.length > 0 ? ' ' + tr('add.no_instructions', missing.join(', ')) : ''), true);
    }

    function refreshCount() {
        count.textContent = tr(total === 1 ? 'count.set' : 'count.sets', total);
        // the sold filter exists in advanced mode only (#14)
        if (soldCount) soldCount.textContent = tr('filter.sold_count', soldTotal);
        emptyFiltered.hidden = total > 0;
    }

    // search, brand filter (#61), tag filter and the sold sets go to the server, which pages the answer
    const brandFilter = document.getElementById('brand-filter');
    const tagFilter = document.getElementById('tag-filter');
    // the order (#151): advanced mode, remembered in this browser through a cookie the server reads too
    const sortOrder = document.getElementById('sort-order');
    function pageUrl(offset) {
        const p = new URLSearchParams({ fragment: '1', offset: String(offset) });
        if (search.value.trim() !== '') p.set('q', search.value);
        if (brandFilter && brandFilter.value !== '') p.set('brand', brandFilter.value);
        if (tagFilter && tagFilter.value !== '') p.set('tag', tagFilter.value);
        if (sortOrder) p.set('sort', sortOrder.value);
        return 'index.php?' + p.toString();
    }
    function addCards(html) {
        const holder = document.createElement('template');
        holder.innerHTML = html;
        const added = Array.from(holder.content.children);
        cards.append(...added);
        items.push(...added);
    }
    function setMore(next) {
        nextOffset = next;
        if (more) more.hidden = next === null;
    }
    async function fetchCards(offset) {
        const res = await fetch(pageUrl(offset), { headers: { 'Accept': 'application/json' } });
        return res.json();
    }
    // the next page, until the end of the list nears the viewport again
    async function loadMore() {
        if (nextOffset === null) return false;
        const gen = generation;
        let data;
        try {
            data = await fetchCards(nextOffset);
        } catch (err) {
            return false;
        }
        if (gen !== generation) return true;
        addCards(data.html);
        setMore(data.next);
        return data.next !== null;
    }
    const scroller = more ? window.StudstashLists.scroll({ sentinel: more, load: loadMore }) : null;
    // the sets just added are found by loading pages until they are there
    async function loadUntil(id) {
        while (nextOffset !== null && cards.querySelector('.card[data-id="' + CSS.escape(id) + '"]') === null) {
            if ((await loadMore()) === false) break;
        }
    }
    async function applyFilters() {
        generation += 1;
        const gen = generation;
        let data;
        try {
            data = await fetchCards(0);
        } catch (err) {
            return;
        }
        if (gen !== generation) return;
        for (const it of items) it.remove();
        items = [];
        addCards(data.html);
        total = data.count;
        soldTotal = data.sold;
        setMore(data.next);
        refreshCount();
        if (scroller) scroller.reset();
    }
    let typing = null;
    search.addEventListener('input', () => {
        clearTimeout(typing);
        typing = setTimeout(applyFilters, 150);
    });
    if (brandFilter) brandFilter.addEventListener('change', applyFilters);
    if (tagFilter) tagFilter.addEventListener('change', applyFilters);
    if (sortOrder) sortOrder.addEventListener('change', () => {
        document.cookie = 'sets_sort=' + sortOrder.value + '; path=/; max-age=' + (365 * 24 * 3600) + '; samesite=lax';
        applyFilters();
    });
    if (justAdded.length > 0) showJustAdded();

    // ---- the tag dialog for one set (card menu) or the selected ones (#20) ----
    const tagDialog = document.getElementById('tag-dialog');
    const tagError = document.getElementById('tag-error');
    let tagIds = [];

    function openTagDialog(ids, current) {
        tagIds = ids;
        tagError.textContent = '';
        document.getElementById('tag-for').textContent = tr('tags.for', ids.length);
        for (const select of tagDialog.querySelectorAll('.tag-select')) {
            // one set: its tags; several: nothing changes unless a group is set
            select.querySelector('option[value="__keep"]').hidden = current !== null;
            select.value = current === null ? '__keep' : (current[select.dataset.group] || '');
        }
        tagDialog.showModal();
        tagDialog.querySelector('.tag-select').focus();
    }

    document.getElementById('tag-cancel').addEventListener('click', () => tagDialog.close());
    document.getElementById('tag-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        const assign = {};
        for (const select of tagDialog.querySelectorAll('.tag-select')) {
            if (select.value !== '__keep') assign[select.dataset.group] = select.value;
        }
        const r = await saveTags(tagIds, assign);
        if (r.ok) window.location.reload();
        else tagError.textContent = r.error;
    });

    function tagsOf(card) {
        return Object.fromEntries(card.dataset.tags.split('|').filter((t) => t.includes('=')).map((t) => [t.slice(0, t.indexOf('=')), t.slice(t.indexOf('=') + 1)]));
    }

    // ---- selecting several cards to tag them together ----
    const selectStart = document.getElementById('select-start');
    const selectBar = document.getElementById('select-bar');
    const selectCount = document.getElementById('select-count');
    const selectTag = document.getElementById('select-tag');
    const selected = () => items.filter((it) => it.classList.contains('is-selected'));

    function refreshSelection() {
        const n = selected().length;
        selectCount.textContent = tr('tags.selected', n);
        selectTag.disabled = n === 0;
    }

    function endSelection() {
        cards.classList.remove('selecting');
        for (const it of items) it.classList.remove('is-selected');
        selectBar.hidden = true;
    }

    if (selectStart) {
        selectStart.addEventListener('click', () => {
            cards.classList.add('selecting');
            selectBar.hidden = false;
            refreshSelection();
        });
        document.getElementById('select-cancel').addEventListener('click', endSelection);
        selectTag.addEventListener('click', () => openTagDialog(selected().map((it) => it.dataset.id), null));
        // while selecting, a click on a card selects it instead of opening anything
        cards.addEventListener('click', (e) => {
            if (!cards.classList.contains('selecting')) return;
            const card = e.target.closest('.card');
            if (!card) return;
            e.preventDefault();
            e.stopImmediatePropagation();
            // the count in the bar is a live region, so the change is announced
            card.classList.toggle('is-selected');
            refreshSelection();
        }, true);
    }

    // "Show sold sets": kept in a cookie so the server renders the same state next time
    if (showSoldBox) showSoldBox.addEventListener('change', () => {
        cards.classList.toggle('show-sold', showSoldBox.checked);
        document.cookie = 'show_sold=' + (showSoldBox.checked ? '1' : '0') + '; path=/; max-age=' + (365 * 24 * 3600) + '; samesite=lax';
        applyFilters();
    });

    function closeAllMenus(except) {
        for (const p of document.querySelectorAll('.card-menu-popover')) {
            if (p === except) continue;
            p.hidden = true;
            p.parentElement.querySelector('.card-menu-btn').setAttribute('aria-expanded', 'false');
            p.closest('.card').classList.remove('menu-open');
        }
    }

    document.addEventListener('click', (e) => {
        if (!e.target.closest('.card-menu')) closeAllMenus(null);
    });

    // "/" focuses the search, Escape closes menus and clears the search
    document.addEventListener('keydown', (e) => {
        const tag = e.target.tagName.toLowerCase();
        if (e.key === '/' && tag !== 'input' && tag !== 'textarea') {
            e.preventDefault();
            search.focus();
        } else if (e.key === 'Escape') {
            closeAllMenus(null);
            if (document.activeElement === search) {
                search.value = '';
                search.dispatchEvent(new Event('input'));
            }
        }
    });

    cards.addEventListener('click', (e) => {
        const card = e.target.closest('.card');
        if (e.target.closest('.card-menu-btn')) {
            e.stopPropagation();
            toggleMenu(card);
        } else if (e.target.closest('.card-tags-edit')) {
            closeAllMenus(null);
            openTagDialog([card.dataset.id], tagsOf(card));
        } else if (e.target.closest('.card-rename')) {
            closeAllMenus(null);
            startRename(card);
        } else if (e.target.closest('.card-sold')) {
            closeAllMenus(null);
            toggleSold(card, e.target.closest('.card-sold'));
        } else if (e.target.closest('.card-delete')) {
            closeAllMenus(null);
            deleteSet(card, e.target.closest('.card-delete'));
        }
    });

    function toggleMenu(card) {
        const trigger = card.querySelector('.card-menu-btn');
        const popover = card.querySelector('.card-menu-popover');
        const willOpen = popover.hidden;
        closeAllMenus(willOpen ? popover : null);
        popover.hidden = !willOpen;
        trigger.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
        // lifts the card above its neighbours so the menu is not painted under the next row
        card.classList.toggle('menu-open', willOpen);
    }

    async function deleteSet(card, button) {
        const id = card.dataset.id;
        if (!window.confirm(tr('delete.confirm', card.dataset.number))) return;
        button.disabled = true;
        card.classList.add('deleting');
        try {
            const data = await post('delete', { set_id: id });
            if (data.ok) {
                card.remove();
                items = items.filter((it) => it !== card);
                total -= 1;
                if (card.classList.contains('is-sold')) soldTotal -= 1;
                if (nextOffset !== null) nextOffset -= 1;
                refreshCount();
                setStatus(tr('delete.success', card.dataset.number), true);
                return;
            }
            setStatus(data.error || tr('delete.failed'), false);
        } catch (err) {
            setStatus(tr('status.network_error', err.message), false);
        }
        button.disabled = false;
        card.classList.remove('deleting');
    }

    function applySoldState(card, sold, soldOn) {
        card.classList.toggle('is-sold', sold);
        let badge = card.querySelector('.sold-badge');
        if (sold && !badge) {
            badge = document.createElement('span');
            badge.className = 'sold-badge';
            badge.textContent = tr('card.sold_badge');
            card.querySelector('.card-extras').appendChild(badge);
        } else if (!sold && badge) {
            badge.remove();
        }
        let dateEl = card.querySelector('.card-sold-on');
        if (sold && soldOn) {
            if (!dateEl) {
                dateEl = document.createElement('span');
                dateEl.className = 'card-sold-on';
                card.querySelector('.card-id').appendChild(dateEl);
            }
            dateEl.textContent = ' · ' + tr('card.sold_on', soldOn);
        } else if (dateEl) {
            dateEl.remove();
        }
        card.querySelector('.card-sold').textContent = tr(sold ? 'menu.mark_unsold' : 'menu.mark_sold');
    }

    async function toggleSold(card, button) {
        const next = !card.classList.contains('is-sold');
        button.disabled = true;
        try {
            const data = await post('sold', { set_id: card.dataset.id, sold: next ? '1' : '0' });
            if (data.ok) {
                applySoldState(card, data.sold, data.sold_on);
                soldTotal += data.sold ? 1 : -1;
                // a sold set leaves the list while the sold sets are hidden: the server's pages shift
                if (data.sold && !cards.classList.contains('show-sold')) {
                    total -= 1;
                    if (nextOffset !== null) nextOffset -= 1;
                }
                refreshCount();
                setStatus(tr(data.sold ? 'sold.success' : 'unsold.success', card.dataset.number), true);
            } else {
                setStatus(data.error || tr('sold.failed'), false);
            }
        } catch (err) {
            setStatus(tr('status.network_error', err.message), false);
        }
        button.disabled = false;
    }

    function startRename(card) {
        if (card.classList.contains('renaming')) return;
        const titleEl = card.querySelector('.card-title');
        const original = titleEl.textContent;
        card.classList.add('renaming');

        const renameForm = document.createElement('form');
        renameForm.className = 'rename-form';
        const field = document.createElement('input');
        field.type = 'text';
        field.className = 'rename-input';
        field.value = original;
        field.maxLength = 200;
        field.setAttribute('aria-label', tr('rename.label'));
        const save = document.createElement('button');
        save.type = 'submit';
        save.className = 'rename-save';
        save.textContent = tr('rename.save');
        const cancel = document.createElement('button');
        cancel.type = 'button';
        cancel.className = 'rename-cancel';
        cancel.textContent = tr('rename.cancel');
        renameForm.append(field, save, cancel);
        titleEl.replaceWith(renameForm);
        field.focus();
        field.select();

        const setDisabled = (disabled) => {
            save.disabled = disabled;
            cancel.disabled = disabled;
            field.disabled = disabled;
        };
        // the title keeps its link to the set page (#80)
        const finish = (title) => {
            titleEl.querySelector('.card-link').textContent = title;
            renameForm.replaceWith(titleEl);
            card.classList.remove('renaming');
            card.dataset.title = title.toLowerCase();
        };

        cancel.addEventListener('click', () => finish(original));
        field.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') {
                e.preventDefault();
                e.stopPropagation();
                finish(original);
            }
        });
        renameForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            const next = field.value.trim();
            if (!next || next === original) {
                finish(original);
                return;
            }
            setDisabled(true);
            try {
                const data = await post('rename', { set_id: card.dataset.id, name: next });
                if (data.ok) {
                    finish(data.name);
                    setStatus(tr('rename.success', card.dataset.number), true);
                    return;
                }
                setStatus(data.error || tr('rename.failed'), false);
            } catch (err) {
                setStatus(tr('status.network_error', err.message), false);
            }
            setDisabled(false);
        });
    }
})();
