/* Plugins tab: runs the check in small steps, filters the list, turns the daily check on and off. The server renders the list. */
(function () {
    'use strict';
    const root = document.getElementById('nss-plugins'), T = window.nssPlugins; if (!root || !T) return;
    const body = root.querySelector('.nss-plug-body'), button = root.querySelector('[data-nss-plug-check]'), daily = root.querySelector('[data-nss-plug-daily]'), bar = root.querySelector('.nss-plug-progress'), status = root.querySelector('.nss-plug-status');
    let filter = 'all';
    button.hidden = root.querySelector('[data-nss-plug-auto]').hidden = false;

    async function ask(fields) {
        const data = new URLSearchParams(Object.assign({ action: 'ns_shield_plugins', nonce: T.nonce }, fields));
        const reply = await (await fetch(T.ajax, { method: 'POST', credentials: 'same-origin', body: data })).json();
        if (!reply || !reply.success) throw new Error('refused');
        return reply.data;
    }
    function say(text, tone) { status.hidden = !text; status.textContent = text; status.dataset.tone = tone || ''; }
    function show(name) {
        const chosen = body.querySelector('[data-nss-plug-filter="' + name + '"]'); filter = chosen && !chosen.disabled ? name : 'all';
        body.querySelectorAll('[data-nss-plug-filter]').forEach(function (item) { item.setAttribute('aria-pressed', item.dataset.nssPlugFilter === filter ? 'true' : 'false'); });
        body.querySelectorAll('[data-nss-plug]').forEach(function (row) { row.hidden = filter !== 'all' && !row.dataset.nssPlug.split(' ').includes(filter); });
    }
    function draw(html) { body.innerHTML = html; show(filter); }

    async function check() {
        let failed = 0; button.disabled = true; button.setAttribute('aria-busy', 'true'); bar.hidden = false; bar.firstElementChild.style.width = '4%'; say(T.looking);
        try {
            let reply = await ask({ op: 'begin' }); const all = reply.left; let left = all; failed = reply.failed; draw(reply.html);
            while (left > 0) {
                say(T.asking.replace('%1$d', all - left).replace('%2$d', all)); bar.firstElementChild.style.width = Math.max(4, 100 * (all - left) / all) + '%';
                reply = await ask({ op: 'step' }); failed += reply.failed; draw(reply.html);
                if (reply.left >= left) break; // No progress: never loop for ever.
                left = reply.left;
            }
            bar.firstElementChild.style.width = '100%'; say(failed ? T.partly : T.done, failed ? 'warn' : 'good');
        } catch (error) { say(T.error, 'warn'); }
        button.disabled = false; button.removeAttribute('aria-busy'); setTimeout(function () { bar.hidden = true; }, 600);
    }
    button.addEventListener('click', check);
    body.addEventListener('click', function (event) { const chosen = event.target.closest('[data-nss-plug-filter]'); if (chosen) show(chosen.dataset.nssPlugFilter); });
    daily.addEventListener('change', async function () {
        const on = daily.checked; daily.disabled = true;
        try { await ask({ op: 'daily', on: on ? '1' : '0' }); say(on ? T.daily_on : T.daily_off, 'good'); } catch (error) { daily.checked = !on; say(T.error, 'warn'); }
        daily.disabled = false;
    });
}());
