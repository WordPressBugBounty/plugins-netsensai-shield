/* First steps: moves between the steps, mirrors the switches of the Protection form and saves by submitting that form. */
(function () {
    'use strict';
    const panel = document.getElementById('netsensai-shield-plugin'), root = document.getElementById('nss-start');
    if (!panel || !root || typeof nssStart !== 'object') return;
    const T = nssStart.text, KEY = 'nss-start-next', tab = document.getElementById('nss-tab-start'), form = document.getElementById('nss-settings-form');
    const steps = Array.from(root.querySelectorAll('[data-nss-step-id]')), order = steps.map(function (step) { return step.dataset.nssStepId; });
    const next = root.querySelector('[data-nss-next]'), back = root.querySelector('[data-nss-back]'), advise = root.querySelector('[data-nss-advise]'), skip = root.querySelector('.nss-start-foot [data-nss-goto]'), list = root.querySelector('[data-nss-changes]');
    const mirrors = Array.from(root.querySelectorAll('[data-nss-mirror]')), map = root.querySelector('.nss-map');
    let current = root.dataset.step, api = null, finished = false;

    function send(data) {
        const body = new FormData(); body.set('action', 'ns_shield_start'); body.set('nonce', nssStart.nonce);
        Object.keys(data).forEach(function (key) { body.set(key, data[key]); });
        return fetch(nssStart.ajax, { method: 'POST', credentials: 'same-origin', body: body }).then(function (response) { return response.json(); }).then(function (reply) { if (!reply.success) throw new Error('refused'); return reply.data; });
    }
    function remember(step) { try { sessionStorage.setItem(KEY, step); } catch (error) { /* The guide then opens at its first step. */ } }

    // The real field on the Protection tab. A hidden companion with the same name is not it.
    function real(mirror) { return form && Array.from(form.elements).find(function (field) { return field.name === mirror.dataset.nssMirror && field.type !== 'hidden'; }); }
    function changed(field) { return field.type === 'checkbox' || field.type === 'radio' ? field.checked !== field.defaultChecked : field.tagName === 'SELECT' ? Array.from(field.options).some(function (option) { return option.selected !== option.defaultSelected; }) : field.value !== field.defaultValue; }
    function title(field) {
        const mirror = mirrors.find(function (item) { return real(item) === field; });
        const label = (mirror && mirror.labels && mirror.labels[0]) || (field.labels && field.labels[0]);
        return label ? (label.querySelector('span') || label).textContent.trim() : field.name;
    }
    function pending() { return form ? Array.from(form.elements).filter(function (field) { return field.name && field.type !== 'hidden' && !field.disabled && field.type !== 'submit' && field.type !== 'button' && changed(field); }) : []; }
    function sync() {
        mirrors.forEach(function (mirror) {
            const field = real(mirror); if (!field) return;
            if (mirror.type === 'checkbox') {
                mirror.checked = field.checked;
                const row = mirror.closest('.nss-start-row'), proof = form.querySelector('[data-nss-confirm="' + field.name + '"]'), warn = row.querySelector('[data-nss-warn]');
                row.classList.toggle('is-changed', changed(field));
                warn.hidden = !(proof && !proof.hidden); warn.textContent = warn.hidden ? '' : T.confirm;
                row.querySelectorAll('[data-nss-with]').forEach(function (line) { line.hidden = !field.checked; });
            } else if (mirror.value !== field.value) mirror.value = field.value;
        });
        bar();
    }
    function bar() {
        const fields = pending(), onMap = current === 'map', step = steps[order.indexOf(current)];
        list.textContent = '';
        if (fields.length) {
            const lead = document.createElement('strong'); lead.textContent = T.changes + ' '; list.append(lead);
            list.append(fields.map(function (field) { return title(field) + ': ' + (field.type === 'checkbox' ? (field.checked ? T.on : T.off).toLocaleLowerCase(document.documentElement.lang || undefined) : T.changed); }).join(', '));
        } else if (step.querySelector('[data-nss-mirror]')) list.textContent = T.none;
        root.classList.toggle('nss-start-on-map', onMap); root.classList.toggle('nss-start-unsaved', fields.length > 0);
        next.textContent = fields.length ? T.save : T.next;
        next.hidden = onMap && !fields.length; skip.hidden = onMap; back.hidden = current === order[0];
        advise.hidden = !Array.from(step.querySelectorAll('[data-nss-advised]')).some(function (item) { return !item.checked && real(item); });
    }
    function visible() { return tab.classList.contains('nss-tab-active'); }
    function live() { if (api) api.show(visible() && current === 'map'); }
    function go(step, focus) {
        if (order.indexOf(step) < 0) return;
        current = step;
        steps.forEach(function (item) { item.classList.toggle('is-current', item.dataset.nssStepId === step); });
        root.querySelectorAll('.nss-start-steps button').forEach(function (button) { if (button.dataset.nssGoto === step) button.setAttribute('aria-current', 'step'); else button.removeAttribute('aria-current'); });
        bar(); live();
        if (step === 'map' && visible() && !finished) { finished = true; send({ op: 'done' }).catch(function () { finished = false; }); }
        if (focus) { const heading = steps[order.indexOf(step)].querySelector('h3,h4'); if (heading) { heading.tabIndex = -1; heading.focus({ preventScroll: true }); } if (root.getBoundingClientRect().top < 0) root.scrollIntoView(); }
    }

    root.addEventListener('click', function (event) {
        const to = event.target.closest('[data-nss-goto]'); if (to) go(to.dataset.nssGoto, true);
    });
    back.addEventListener('click', function () { go(order[order.indexOf(current) - 1], true); });
    advise.addEventListener('click', function () {
        steps[order.indexOf(current)].querySelectorAll('[data-nss-advised]').forEach(function (mirror) { const field = real(mirror); if (field && !field.checked) { field.checked = true; field.dispatchEvent(new Event('change', { bubbles: true })); } });
    });
    next.addEventListener('click', function () {
        const following = order[Math.min(order.indexOf(current) + 1, order.length - 1)];
        if (!pending().length) { go(following, true); return; }
        // A hidden form cannot show its own hints: say what is wrong here, next to the button.
        const wrong = Array.from(form.elements).find(function (field) { return field.willValidate && !field.checkValidity(); });
        if (wrong) {
            const mirror = mirrors.find(function (item) { return real(item) === wrong && item.offsetParent && item.closest('.is-current'); });
            const proof = wrong.closest('[data-nss-confirm]');
            list.textContent = proof ? T.confirm : mirror ? title(wrong) + ': ' + wrong.validationMessage : T.invalid;
            if (mirror) mirror.focus();
            return;
        }
        remember(following); next.disabled = true; next.textContent = T.saving; form.requestSubmit();
    });
    mirrors.forEach(function (mirror) {
        const field = real(mirror); if (!field) { mirror.disabled = true; return; }
        ['required', 'pattern', 'minLength', 'placeholder'].forEach(function (name) { if (field[name] && field[name] !== -1 && name !== 'required') mirror[name] = field[name]; });
        mirror.addEventListener(mirror.type === 'checkbox' ? 'change' : 'input', function () {
            if (mirror.type === 'checkbox') field.checked = mirror.checked; else field.value = mirror.value;
            field.dispatchEvent(new Event(mirror.type === 'checkbox' ? 'change' : 'input', { bubbles: true }));
        });
    });
    if (form) { form.addEventListener('input', sync); form.addEventListener('change', sync); window.addEventListener('pageshow', function () { next.disabled = false; sync(); }); }
    // Activating the licence reloads the page on the licence tab; the guide then goes on from the next step.
    let activating = false;
    root.addEventListener('submit', function () { activating = true; }, true);
    window.addEventListener('pagehide', function () { if (activating) remember('license'); });

    if (map) {
        const text = map.querySelector('[data-map-text]'), act = map.querySelector('[data-map-act]'), link = map.querySelector('[data-map-link]'), scene = map.querySelector('[data-map-scene]'), shut = map.querySelector('[data-map-close]'), pause = map.querySelector('[data-map-pause]');
        let open = null, stopped = false;
        api = window.nssProtectionMap(map, nssStart.map);
        function close() { if (open) open.setAttribute('aria-pressed', 'false'); open = null; api.select(false); text.textContent = T.idle; act.hidden = link.hidden = scene.hidden = shut.hidden = true; }
        function show(chip) {
            close(); open = chip; chip.setAttribute('aria-pressed', 'true'); api.select(true);
            const name = document.createElement('strong'); name.textContent = chip.querySelector('b').textContent;
            text.textContent = ''; text.append(name, ' · ' + chip.dataset.label, document.createElement('br'), chip.dataset.about);
            act.hidden = !(chip.dataset.check || chip.dataset.declare || (chip.dataset.step && chip.dataset.state !== 'on')); act.textContent = chip.dataset.check ? T.test : chip.dataset.declare ? (chip.dataset.state === 'on' ? T.havenot : T.have) : T.go;
            link.hidden = !chip.dataset.link; if (chip.dataset.link) { link.href = chip.dataset.link; link.textContent = chip.dataset.linkText; const out = /^https:/.test(chip.dataset.link) && new URL(chip.dataset.link).host !== location.host; link.target = out ? '_blank' : ''; link.rel = out ? 'noopener noreferrer' : ''; }
            scene.hidden = !(window.nssScenes && nssScenes.list[chip.dataset.mapId]); scene.dataset.nssScene = chip.dataset.mapId;
            shut.hidden = false;
        }
        function label() { pause.textContent = stopped ? T.play : T.pause; pause.setAttribute('aria-pressed', stopped ? 'true' : 'false'); }
        map.addEventListener('click', function (event) { const chip = event.target.closest('.nss-map-chip'); if (chip) { if (chip === open) close(); else show(chip); } });
        map.addEventListener('keydown', function (event) { if (event.key === 'Escape' && open) { const chip = open; close(); chip.focus(); } });
        shut.addEventListener('click', function () { const chip = open; close(); if (chip) chip.focus(); });
        pause.addEventListener('click', function () { stopped = !stopped; api.pause(stopped); label(); });
        pause.hidden = window.matchMedia('(prefers-reduced-motion:reduce)').matches;
        act.addEventListener('click', function () {
            const chip = open; if (!chip) return;
            if (chip.dataset.check) {
                act.disabled = true; act.textContent = T.testing;
                send({ op: 'dnssec' }).then(function (found) {
                    chip.dataset.state = found.state; chip.dataset.label = found.label; chip.dataset.about = found.about; chip.querySelector('small').textContent = found.label;
                    api.redraw(); if (open === chip) show(chip);
                }).catch(function () { if (open === chip) { act.textContent = T.test; text.textContent = T.unclear; } }).then(function () { act.disabled = false; });
                return;
            }
            if (!chip.dataset.declare) { const id = chip.dataset.step; close(); go(id, true); return; }
            const on = chip.dataset.state !== 'on'; act.disabled = true;
            send({ op: 'declare', item: chip.dataset.mapId, on: on ? '1' : '0' }).then(function () {
                chip.dataset.state = on ? 'on' : 'ask'; chip.dataset.label = on ? T.mine : chip.dataset.mapId === 'access' ? T.missing : T.check; chip.querySelector('small').textContent = chip.dataset.label;
                if (on) { chip.classList.add('is-new'); setTimeout(function () { chip.classList.remove('is-new'); }, 650); }
                api.redraw(); if (open === chip) show(chip);
            }).catch(function () { if (open === chip) text.textContent = T.error; }).then(function () { act.disabled = false; });
        });
        close(); label();
    }
    new MutationObserver(function () { live(); if (visible() && current === 'map') go('map', false); }).observe(tab, { attributes: true, attributeFilter: ['class'] });

    let resume = null;
    try { resume = sessionStorage.getItem(KEY); sessionStorage.removeItem(KEY); } catch (error) { /* Starts at the first step. */ }
    if (resume === 'license') resume = root.dataset.licensed ? 'access' : null;
    if (resume) { tab.click(); go(resume, false); } else go(current, false);
    if (form) sync();
}());
