/* NETSENSAI Shield 2FA: draws the setup QR code locally, offers backup codes as a file, copies keys and links, and runs the setup dialog of the panel. No external network requests. */
(function () {
	'use strict';
	var cfg = window.nssTwoFactor || {};

	// The QR library comes with the page on the setup page; on the panel it is fetched once, when the dialog opens (cfg.qr).
	var qrLoading = null;
	function loadQr() {
		if (typeof window.qrcode === 'function') { return Promise.resolve(); }
		if (!cfg.qr) { return Promise.reject(new Error('qr')); }
		if (!qrLoading) {
			qrLoading = new Promise(function (resolve, reject) {
				var script = document.createElement('script');
				script.src = cfg.qr;
				script.async = true;
				script.onload = resolve;
				script.onerror = function () { script.remove(); reject(new Error('qr')); };
				document.head.appendChild(script);
			});
			qrLoading.catch(function () { qrLoading = null; });
		}
		return qrLoading;
	}

	function drawQr(box, uri) {
		if (!box || typeof window.qrcode !== 'function') { return; }
		var qr = window.qrcode(0, 'M');
		qr.addData(uri);
		qr.make();
		box.innerHTML = qr.createSvgTag(5, 0);
		box.setAttribute('role', 'img');
		box.setAttribute('aria-label', box.getAttribute('data-label') || 'QR');
	}

	var box = document.getElementById('nss-2fa-qr');
	if (box) { drawQr(box, box.getAttribute('data-uri')); }

	document.addEventListener('click', function (event) {
		if (event.target.closest('[data-nss-print]')) { window.print(); return; }
		var copy = event.target.closest('[data-nss-copy]');
		if (copy) {
			var source = document.querySelector(copy.getAttribute('data-nss-copy'));
			if (!source) { return; }
			var text = 'value' in source ? source.value : source.textContent.replace(/\s+/g, '');
			var done = function () {
				var note = copy.parentNode.querySelector('.nss-2fa-copied');
				if (note) { note.textContent = cfg.copied || 'Copied.'; setTimeout(function () { note.textContent = ''; }, 2500); }
			};
			if (navigator.clipboard && navigator.clipboard.writeText) { navigator.clipboard.writeText(text).then(done); }
			else if (source.select) { source.select(); document.execCommand('copy'); done(); }
			return;
		}
		var button = event.target.closest('[data-nss-download]');
		if (!button) { return; }
		var blob = new Blob([button.getAttribute('data-nss-download')], { type: 'text/plain;charset=utf-8' });
		var link = document.createElement('a');
		link.href = URL.createObjectURL(blob);
		link.download = button.getAttribute('data-nss-filename') || 'backup-codes.txt';
		document.body.appendChild(link);
		link.click();
		setTimeout(function () { URL.revokeObjectURL(link.href); link.remove(); }, 0);
	});

	// --- Setup dialog (panel button). The key and QR code live only in the page while the dialog is open. ---
	var modal = document.getElementById('nss-2fa-modal');
	var openers = document.querySelectorAll('[data-nss-2fa-open]');
	if (!modal || !openers.length || !cfg.ajax) { return; }

	// The dialog must not sit inside the page wrapper that is made inert while it is open.
	if (modal.parentNode !== document.body) { document.body.appendChild(modal); }
	var dialog = modal.querySelector('.nss-2fa-dialog');
	var alertBox = modal.querySelector('.nss-2fa-alert');
	var form = modal.querySelector('.nss-2fa-form');
	var codeInput = document.getElementById('nss-2fa-modal-code');
	var qrBox = document.getElementById('nss-2fa-modal-qr');
	var keyBox = document.getElementById('nss-2fa-modal-key');
	var codesBox = document.getElementById('nss-2fa-modal-codes');
	var lastFocus = null, finished = false, inerted = [];

	function step(name) {
		modal.querySelectorAll('[data-nss-step]').forEach(function (el) { el.hidden = el.getAttribute('data-nss-step') !== name; });
	}

	function say(message) {
		alertBox.hidden = !message;
		alertBox.textContent = message || '';
	}

	function post(action, extra) {
		var data = new FormData();
		data.set('action', action);
		data.set('nonce', cfg.nonce);
		Object.keys(extra || {}).forEach(function (k) { data.set(k, extra[k]); });
		return fetch(cfg.ajax, { method: 'POST', credentials: 'same-origin', cache: 'no-store', body: data })
			.then(function (response) { return response.json().catch(function () { return { success: false, data: { message: cfg.error } }; }); })
			.catch(function () { return { success: false, data: { message: cfg.error } }; });
	}

	// Nothing of the key stays in the page once the dialog closes or the setup is done.
	function wipe() {
		qrBox.innerHTML = '';
		keyBox.textContent = '';
		codeInput.value = '';
	}

	function focusables() {
		return Array.prototype.filter.call(dialog.querySelectorAll('a[href], button, input, select, textarea, [tabindex]'), function (el) {
			return !el.disabled && el.tabIndex >= 0 && el.offsetParent !== null;
		});
	}

	function theme() {
		var root = document.getElementById('netsensai-shield-plugin');
		modal.setAttribute('data-theme', root && root.getAttribute('data-theme') === 'dark' ? 'dark' : 'light');
	}

	function open(event) {
		if (event) { event.preventDefault(); }
		lastFocus = document.activeElement;
		finished = false;
		theme();
		say('');
		step('loading');
		modal.hidden = false;
		document.body.classList.add('nss-2fa-open');
		['wpwrap', 'wpadminbar'].forEach(function (id) { var el = document.getElementById(id); if (el) { el.inert = true; inerted.push(el); } });
		dialog.focus();
		var qrReady = loadQr();
		qrReady.catch(function () {}); // Handled below once the key arrives; this only keeps a failure that comes first from being reported as unhandled.
		post('nss_2fa_setup_start').then(function (result) {
			if (modal.hidden) { return; }
			if (!result.success) { say(result.data && result.data.message ? result.data.message : cfg.error); step('none'); return; }
			qrReady.then(function () {
				if (modal.hidden) { return; } // Closed while the library was loading: nothing of the key may be written.
				drawQr(qrBox, result.data.uri);
				keyBox.textContent = result.data.key;
				step('setup');
				codeInput.focus();
			}, function () {
				if (modal.hidden) { return; }
				say(cfg.error);
				step('none');
			});
		});
	}

	function close() {
		modal.hidden = true;
		wipe();
		document.body.classList.remove('nss-2fa-open');
		inerted.forEach(function (el) { el.inert = false; });
		inerted = [];
		if (finished) { window.location.reload(); return; }
		if (lastFocus && lastFocus.focus) { lastFocus.focus(); }
	}

	openers.forEach(function (el) { el.addEventListener('click', open); });
	modal.addEventListener('click', function (event) {
		if (event.target.closest('[data-nss-close]')) { close(); }
		else if (event.target.closest('[data-nss-finish]')) { finished = true; close(); }
	});

	form.addEventListener('submit', function (event) {
		event.preventDefault();
		say('');
		var submit = form.querySelector('[type=submit]');
		submit.disabled = true;
		post('nss_2fa_setup_confirm', { nss2fa_code: codeInput.value }).then(function (result) {
			submit.disabled = false;
			if (!result.success) { say(result.data && result.data.message ? result.data.message : cfg.error); codeInput.select(); return; }
			wipe();
			codesBox.textContent = result.data.codes.join('\n');
			modal.querySelector('[data-nss-download]').setAttribute('data-nss-download', result.data.text);
			finished = true; // The panel shows the new state when the dialog is closed.
			step('done');
			modal.querySelector('[data-nss-finish]').focus();
		});
	});

	// Esc closes; Tab stays inside the dialog.
	document.addEventListener('keydown', function (event) {
		if (modal.hidden) { return; }
		if (event.key === 'Escape') { event.preventDefault(); close(); return; }
		if (event.key !== 'Tab') { return; }
		var items = focusables();
		if (!items.length) { event.preventDefault(); dialog.focus(); return; }
		var first = items[0], last = items[items.length - 1], active = document.activeElement;
		if (event.shiftKey && (active === first || active === dialog)) { event.preventDefault(); last.focus(); }
		else if (!event.shiftKey && active === last) { event.preventDefault(); first.focus(); }
		else if (!dialog.contains(active)) { event.preventDefault(); first.focus(); }
	});
}());
