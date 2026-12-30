/* Native form submission remains authoritative; no optimistic protection status. */
(function () {
    'use strict';
    const panel = document.getElementById('netsensai-shield-plugin');
    if (!panel || typeof nssPanel !== 'object') return;
    const theme = panel.querySelector('#nss-theme');
    function setTheme(value) { panel.dataset.theme = value === 'dark' ? 'dark' : 'light'; if (theme) theme.setAttribute('aria-pressed', panel.dataset.theme === 'dark' ? 'true' : 'false'); }
    try { setTheme(localStorage.getItem('nss-panel-theme')); } catch (error) { setTheme('light'); }
    if (theme) theme.addEventListener('click', function () { setTheme(panel.dataset.theme === 'dark' ? 'light' : 'dark'); try { localStorage.setItem('nss-panel-theme', panel.dataset.theme); } catch (error) { /* Display still works without storage. */ } });
    // Full screen: the whole page goes full screen, not only the panel, so windows added to the body (2FA) stay visible.
    // The browser leaves full screen on every page load; the panel then still fills the window until the user turns it off.
    const full = panel.querySelector('#nss-full'), root = document.documentElement;
    if (full) {
        const enter = full.title; let leaving = false;
        const setFull = function (on) {
            root.classList.toggle('nss-full', on); full.setAttribute('aria-pressed', on ? 'true' : 'false');
            full.title = on ? full.dataset.exit : enter; full.setAttribute('aria-label', enter);
            try { if (on) sessionStorage.setItem('nss-panel-full', '1'); else sessionStorage.removeItem('nss-panel-full'); } catch (error) { /* Works without storage, for this page only. */ }
            if (!on && document.fullscreenElement) document.exitFullscreen().catch(function () {});
        };
        full.hidden = false;
        try { if (sessionStorage.getItem('nss-panel-full')) setFull(true); } catch (error) { /* Starts in the normal view. */ }
        full.addEventListener('click', function () {
            const on = !root.classList.contains('nss-full'); setFull(on);
            if (on && root.requestFullscreen) { const asked = root.requestFullscreen(); if (asked) asked.catch(function () {}); }
        });
        window.addEventListener('pagehide', function () { leaving = true; }); window.addEventListener('pageshow', function () { leaving = false; });
        document.addEventListener('fullscreenchange', function () { if (!document.fullscreenElement && !leaving) setFull(false); });
        document.addEventListener('keydown', function (event) {
            if (event.key !== 'Escape' || !root.classList.contains('nss-full') || document.fullscreenElement) return;
            if (!document.querySelector('#nss-scene:not([hidden]),.nss-tsg:not([hidden]),.nss-bell[open],.nss-2fa-open')) setFull(false);
        }, true);
    }
    // Cloud card: the data dot moves only while the card is on screen and this browser tab is shown.
    const flow = panel.querySelector('.nss-offer-cloud');
    if (flow && 'IntersectionObserver' in window) {
        let seen = false;
        const live = function () { flow.classList.toggle('nss-live', seen && !document.hidden); };
        new IntersectionObserver(function (entries) { seen = entries[entries.length - 1].isIntersecting; live(); }).observe(flow.querySelector('.nss-offer-art'));
        document.addEventListener('visibilitychange', live);
    }
    const twoFactor = panel.querySelector('#nss-2fa-switch');
    if (twoFactor) twoFactor.addEventListener('click', function () { const details = panel.querySelector('#nss-2fa-details'); details.open = true; details.querySelector('summary').focus(); });
    panel.querySelectorAll('.nss-toggle-control').forEach(function (control) {
        control.addEventListener('keydown', function (event) { if (event.key === 'Escape') control.classList.add('nss-hide-tooltip'); });
        control.addEventListener('pointerleave', function () { control.classList.remove('nss-hide-tooltip'); });
        control.addEventListener('focusout', function () { control.classList.remove('nss-hide-tooltip'); });
    });
    const form = panel.querySelector('#nss-settings-form');
    const status = panel.querySelector('#nss-save-state');
    let dirty = false, submitting = false, tabsReady = false;
    if (form) {
        // The proof fields exist only for the change that needs them: hidden and disabled fields stop nothing and send nothing.
        function confirmBoxes() {
            form.querySelectorAll('[data-nss-confirm]').forEach(function (box) {
                const needed = !form.querySelector('input[type=checkbox][name="' + box.dataset.nssConfirm + '"]').checked;
                box.hidden = !needed;
                box.querySelectorAll('input').forEach(function (input) { input.disabled = !needed; input.required = needed; });
            });
        }
        confirmBoxes();
        const initial = new URLSearchParams(new FormData(form)).toString();
        function update() {
            confirmBoxes();
            dirty = new URLSearchParams(new FormData(form)).toString() !== initial;
            status.textContent = dirty ? nssPanel.dirty : nssPanel.unchanged;
            status.classList.toggle('nss-dirty', dirty); if (tabsReady) refreshNotice();
            form.querySelectorAll('.nss-option:not(.nss-two-factor) .nss-toggle').forEach(function (label) {
                label.querySelector('[data-nss-state]').textContent = label.querySelector('input').checked ? nssPanel.on : nssPanel.off;
                const dependent = label.closest('.nss-option').querySelector('.nss-dependent'); if (dependent) dependent.hidden = !label.querySelector('input').checked;
            });
        }
        form.addEventListener('input', update); form.addEventListener('change', update);
        form.addEventListener('submit', function () { submitting = true; status.textContent = nssPanel.saving; refreshNotice(); });
        window.addEventListener('beforeunload', function (event) { if (dirty && !submitting) { event.preventDefault(); event.returnValue = ''; } });
        window.nssPanelUnsaved = function () { return dirty && !submitting; };
        window.nssPanelDiscard = function () { submitting = true; };
        window.addEventListener('pageshow', function () { submitting = false; update(); });
        update();
    }
    // Tabs: one visible panel at a time; hidden panels stay in the DOM so the form and its fields are untouched.
    const tabs = Array.from(panel.querySelectorAll('.nss-tabs [role=tab]'));
    const settingsTab = tabs.find(function (tab) { return tab.getAttribute('aria-controls') === 'nss-protection'; });
    const notice = panel.querySelector('#nss-tab-notice');
    function panelOf(tab) { return document.getElementById(tab.getAttribute('aria-controls')); }
    function refreshNotice() {
        // The guide lists the unsaved changes itself.
        const away = dirty && !submitting && settingsTab && !tabs.some(function (tab) { return tab.classList.contains('nss-tab-active') && (tab === settingsTab || tab.id === 'nss-tab-start'); });
        if (settingsTab) settingsTab.classList.toggle('nss-tab-dirty', dirty && !submitting);
        if (notice) { notice.hidden = !away; notice.textContent = away ? nssPanel.dirty : ''; }
    }
    function activate(tab, focus) {
        tabs.forEach(function (item) {
            const on = item === tab;
            item.classList.toggle('nss-tab-active', on); item.setAttribute('aria-selected', on ? 'true' : 'false'); item.tabIndex = on ? 0 : -1;
            panelOf(item).classList.toggle('nss-tab-active', on);
        });
        if (focus) tab.focus();
        refreshNotice();
    }
    function fromHash() {
        const id = decodeURIComponent(location.hash.slice(1)); const target = id && document.getElementById(id);
        const host = target && panel.contains(target) ? target.closest('.nss-tabpanel') : null;
        if (!host) return false;
        activate(tabs.find(function (tab) { return panelOf(tab) === host; }), false); return true;
    }
    if (tabs.length) {
        tabs.forEach(function (tab, index) {
            tab.addEventListener('click', function (event) {
                event.preventDefault(); activate(tab, false);
                try { history.replaceState(null, '', '#' + panelOf(tab).id); } catch (error) { /* The tab still switches. */ }
            });
            tab.addEventListener('keydown', function (event) {
                const last = tabs.length - 1; let next = -1;
                if (event.key === 'ArrowRight' || event.key === 'ArrowDown') next = index === last ? 0 : index + 1;
                else if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') next = index === 0 ? last : index - 1;
                else if (event.key === 'Home') next = 0; else if (event.key === 'End') next = last;
                if (next < 0) return;
                event.preventDefault(); activate(tabs[next], true);
                try { history.replaceState(null, '', '#' + panelOf(tabs[next]).id); } catch (error) { /* The tab still switches. */ }
            });
        });
        window.addEventListener('hashchange', fromHash); fromHash(); tabsReady = true;
    }
    // License tab. The server answers with ready text; nothing here decides what the licence is.
    panel.querySelectorAll('.nss-lic-tab,[data-nss-license]').forEach(function (service) {
        function reveal(id, open) {
            const box = document.getElementById(id); if (!box) return;
            box.classList.toggle('is-open', open);
            service.querySelectorAll('[data-nss-reveal="' + id + '"]').forEach(function (button) { button.setAttribute('aria-expanded', open ? 'true' : 'false'); });
            if (open) { const first = box.querySelector('textarea,input:not([type=hidden]),button'); if (first) first.focus(); }
        }
        function closeOthers(keep) {
            const row = keep.closest('.nss-lic-body,.nss-exchange');
            row.querySelectorAll('.nss-lic-reveal.is-open').forEach(function (box) { if (box.id !== keep.dataset.nssReveal) reveal(box.id, false); });
        }
        function busy(button, on) {
            if (!button) return;
            if (on) { button.dataset.nssLabel = button.textContent; button.textContent = button.dataset.nssBusy || button.textContent; button.disabled = true; button.setAttribute('aria-busy', 'true'); }
            else if (button.dataset.nssLabel) { button.textContent = button.dataset.nssLabel; button.disabled = false; button.removeAttribute('aria-busy'); }
        }
        // The two-minute pause before "Send again" ends by itself; the server would ignore an earlier click anyway.
        function resendTimer() {
            service.querySelectorAll('[data-nss-wait]').forEach(function (button) {
                setTimeout(function () { button.disabled = false; }, parseInt(button.dataset.nssWait, 10) * 1000);
            });
        }
        function valueField(form) {
            const choice = form.querySelector('input[name=method]:checked'); const label = form.querySelector('[data-nss-value-label]');
            if (!choice || !label) return;
            label.textContent = choice.dataset.nssLabel;
            const input = form.querySelector('[name=value]'); input.type = choice.value === 'email' ? 'email' : 'text'; input.autocomplete = choice.value === 'email' ? 'email' : 'off';
        }
        function result(form) { return form.querySelector('.nss-lic-result') || service.querySelector('.nss-exchange > .nss-lic-result'); }
        function show(form, html) { const box = result(form); if (!box) return; box.innerHTML = html; const button = box.querySelector('button'); if (button) button.focus(); }
        async function send(form, extra, button) {
            const data = new FormData(form); data.set('action', 'ns_shield_license_ui'); data.set('op', extra.op || form.dataset.nssOp);
            Object.keys(extra).forEach(function (key) { data.set(key, extra[key]); });
            const field = form.querySelector('textarea,[name=value]');
            if (field) field.removeAttribute('aria-invalid');
            busy(button, true); show(form, '');
            let reply = null;
            try {
                const response = await fetch(nssPanel.ajax, { method: 'POST', credentials: 'same-origin', body: data });
                reply = await response.json();
            } catch (error) { reply = null; }
            if (reply && reply.success && reply.data.reload) { location.assign(reply.data.reload); return; }
            busy(button, false);
            if (reply && reply.success && reply.data.exchange) {
                const old = service.querySelector('#nss-exchange'); old.outerHTML = reply.data.exchange;
                const fresh = service.querySelector('#nss-exchange'); fresh.querySelectorAll('form').forEach(valueField); resendTimer();
                const focus = fresh.querySelector('[data-nss-focus]') || fresh.querySelector('summary'); focus.focus();
                return;
            }
            if (reply && reply.data && reply.data.html) { show(form, reply.data.html); }
            else { show(form, '<div class="nss-lic-msg nss-type-error"><p></p></div>'); result(form).querySelector('p').textContent = nssPanel.error; }
            if (field && !result(form).querySelector('button')) { field.setAttribute('aria-invalid', 'true'); field.focus(); }
            if (reply && reply.data && 'old_key' === reply.data.code) { const fold = service.querySelector('#nss-exchange'); if (fold) fold.open = true; }
        }
        service.addEventListener('click', function (event) {
            const open = event.target.closest('[data-nss-reveal]');
            if (open) { const box = document.getElementById(open.dataset.nssReveal); closeOthers(open); reveal(open.dataset.nssReveal, !box.classList.contains('is-open')); if (!box.classList.contains('is-open')) open.focus(); return; }
            const close = event.target.closest('[data-nss-close]');
            if (close) { reveal(close.dataset.nssClose, false); const opener = service.querySelector('[data-nss-reveal="' + close.dataset.nssClose + '"]'); if (opener) opener.focus(); return; }
            const move = event.target.closest('[data-nss-transfer]');
            if (move) { send(move.closest('form'), { op: 'transfer', release_ref: move.dataset.nssTransfer }, move); }
        });
        service.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                const box = event.target.closest('.nss-lic-reveal.is-open');
                if (box) { reveal(box.id, false); const opener = service.querySelector('[data-nss-reveal="' + box.id + '"]'); if (opener) opener.focus(); }
            }
            // The key field looks like one line, so Enter sends it; Shift+Enter still adds a line for a pasted e-mail.
            if (event.key === 'Enter' && !event.shiftKey && event.target.name === 'license') { event.preventDefault(); event.target.form.requestSubmit(); }
        });
        service.addEventListener('input', function (event) {
            if (event.target.name !== 'license') return;
            event.target.rows = event.target.value.includes('\n') ? 5 : 1;
        });
        service.addEventListener('change', function (event) { if (event.target.name === 'method') valueField(event.target.form); });
        service.addEventListener('submit', function (event) {
            const form = event.target; const button = form.querySelector('[type=submit]');
            if (!form.dataset.nssOp) { if (button && button.dataset.nssBusy) busy(button, true); return; }
            event.preventDefault(); send(form, {}, button);
        });
        service.querySelectorAll('form').forEach(valueField); resendTimer();
        if (location.search.includes('nss_service_result=')) {
            const clean = new URL(location.href); clean.searchParams.delete('nss_service_result');
            try { history.replaceState(null, '', clean); } catch (error) { /* The message stays until the next reload. */ }
        }
    });
    // Notification centre: a toast is a short view of a history entry; reading is saved per user and survives reloads.
    const notify = panel.querySelector('#nss-notify');
    if (notify) {
        const bell = notify.querySelector('.nss-bell');
        const summary = bell.querySelector('summary');
        const count = notify.querySelector('.nss-bell-count');
        const unreadLabel = notify.querySelector('.nss-bell-unread');
        const readAll = notify.querySelector('.nss-read-all');
        const scroll = notify.querySelector('.nss-note-scroll');
        const newGroup = notify.querySelector('[data-nss-group=new]');
        const readGroup = notify.querySelector('[data-nss-group=read]');
        function setCount(value) {
            count.textContent = value; count.hidden = !value;
            count.classList.remove('nss-count-bump'); void count.offsetWidth; count.classList.add('nss-count-bump');
            unreadLabel.textContent = nssPanel.unread.replace('%d', value);
            summary.setAttribute('aria-label', nssPanel.notifications.replace('%d', value));
            readAll.hidden = !value;
        }
        function markRead(item) {
            item.classList.remove('is-unread');
            const button = item.querySelector('[name=read]'); if (button) button.remove();
            readGroup.querySelector('ul').prepend(item);
            readGroup.hidden = false; newGroup.hidden = !newGroup.querySelector('li');
        }
        function leave(toast) {
            toast.classList.add('nss-toast-leave');
            summary.classList.add('nss-bell-pulse');
            setTimeout(function () { toast.remove(); summary.classList.remove('nss-bell-pulse'); }, 400);
        }
        notify.querySelectorAll('.nss-toast').forEach(function (toast) {
            let left = parseInt(toast.dataset.ms, 10), started = 0, timer = 0;
            function run() { started = Date.now(); timer = setTimeout(function () { leave(toast); }, left); }
            function hold() { clearTimeout(timer); left -= Date.now() - started; }
            toast.addEventListener('mouseenter', hold); toast.addEventListener('mouseleave', run);
            toast.addEventListener('focusin', hold); toast.addEventListener('focusout', run);
            toast.querySelector('.nss-toast-close').addEventListener('click', function () { clearTimeout(timer); leave(toast); });
            run();
        });
        // Opening the list never marks anything as read. Long texts can only be measured once the list is visible.
        bell.addEventListener('toggle', function () {
            if (!bell.open) return;
            notify.querySelectorAll('.nss-note-text:not(.is-open)').forEach(function (text) {
                text.nextElementSibling.hidden = text.scrollHeight <= text.clientHeight + 1;
            });
        });
        const list = notify.querySelector('.nss-bell-panel');
        list.addEventListener('click', function (event) {
            const more = event.target.closest('.nss-note-more');
            if (more) {
                const open = more.previousElementSibling.classList.toggle('is-open');
                more.setAttribute('aria-expanded', open ? 'true' : 'false');
                more.textContent = open ? nssPanel.less : nssPanel.more;
            } else if (event.target.closest('.nss-note-actions a')) { bell.open = false; }
        });
        list.addEventListener('submit', function (event) {
            event.preventDefault();
            const button = event.submitter;
            const which = button ? button.value : 'all';
            const data = new FormData(list); data.set('read', which);
            fetch(nssPanel.ajax, { method: 'POST', credentials: 'same-origin', body: data })
                .then(function (response) { return response.json(); })
                .then(function (result) {
                    if (!result.success) return;
                    if (which === 'all') { Array.from(newGroup.querySelectorAll('li')).reverse().forEach(markRead); scroll.focus(); }
                    else { markRead(button.closest('.nss-note')); const next = newGroup.querySelector('[name=read]'); (next || scroll).focus(); }
                    setCount(result.data.unread);
                });
        });
        document.addEventListener('click', function (event) { if (bell.open && !bell.contains(event.target)) bell.open = false; });
        document.addEventListener('keydown', function (event) { if (event.key === 'Escape' && bell.open) { bell.open = false; summary.focus(); } });
    }
}());
/* Help and access tab: send, copy and save the sign-in details shown there. */
(function () {
    'use strict';
    const box = document.getElementById('nss-access'); if (!box) return;
    const status = box.querySelector('.nss-help-status');
    const lines = function () { return Array.from(box.querySelectorAll('.nss-help-rows div'), function (row) { return row.children[0].textContent + ': ' + row.children[1].textContent; }); };
    function say(text, bad) { status.hidden = !text; status.textContent = text; status.dataset.tone = bad ? 'bad' : ''; }
    async function send(button) {
        const label = button.textContent; button.disabled = true; button.textContent = box.dataset.sending; say('');
        try {
            const reply = await (await fetch(box.dataset.ajax, { method: 'POST', credentials: 'same-origin', body: new URLSearchParams({ action: 'ns_shield_access', nonce: box.dataset.nonce }) })).json();
            say(reply.data.message, !reply.success);
        } catch (error) { say(box.dataset.error, true); }
        button.disabled = false; button.textContent = label;
    }
    async function copy() {
        const field = box.querySelector('.nss-help-rows dd');
        try { await navigator.clipboard.writeText(field.textContent); say(box.dataset.copied); }
        catch (error) { window.getSelection().selectAllChildren(field); } // Without HTTPS there is no clipboard: the address is selected instead.
    }
    function save() {
        const link = document.createElement('a'), url = URL.createObjectURL(new Blob(['\ufeffNETSENSAI Shield\r\n\r\n' + lines().join('\r\n') + '\r\n'], { type: 'text/plain;charset=utf-8' }));
        link.href = url; link.download = box.dataset.file; document.body.appendChild(link); link.click(); link.remove(); setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
    }
    box.addEventListener('click', function (event) {
        const button = event.target.closest('[data-nss-access]'); if (!button) return;
        ({ send: send, copy: copy, file: save })[button.dataset.nssAccess](button);
    });
}());
