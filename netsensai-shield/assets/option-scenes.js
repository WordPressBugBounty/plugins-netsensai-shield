/* Short scenes, one per option: what happens without it and what changes with it. Drawn here in SVG, moved by CSS (start.css). No library, no request.
 * Everything in a scene is drawn in its final place and only travels there, so without motion the picture is complete. The words are below the drawing. */
(function () {
    'use strict';
    const panel = document.getElementById('netsensai-shield-plugin');
    if (!panel || typeof nssScenes !== 'object') return;
    const T = nssScenes.text, still = window.matchMedia('(prefers-reduced-motion:reduce)');

    // --- Parts. d = delay in seconds from the start of the phase.
    const at = function (d, body, cls) { return '<g class="' + (cls || 'in') + '" style="--d:' + d + 's">' + body + '</g>'; };
    const text = function (x, y, words, cls) { return '<text x="' + x + '" y="' + y + '" class="' + (cls || '') + '">' + words + '</text>'; };
    const move = function (x, y, body) { return '<g transform="translate(' + x + ' ' + y + ')">' + body + '</g>'; };
    const bot = function (x, y) { return move(x, y, '<path class="ln bad" d="M0-22v-7"/><circle class="fb" cy="-31" r="3"/><rect class="act" x="-19" y="-22" width="38" height="30" rx="8"/><circle class="fb" cx="-7" cy="-8" r="3.5"/><circle class="fb" cx="7" cy="-8" r="3.5"/><path class="ln bad" d="M-7 2H7"/><path class="act" d="M-13 12h26l4 14h-34z"/>'); };
    const thief = function (x, y) { return move(x, y, '<circle class="act" cy="-10" r="13"/><path class="fb" d="M-13-15h26v8h-26z"/><circle class="fw" cx="-5" cy="-11" r="2"/><circle class="fw" cx="5" cy="-11" r="2"/><path class="act" d="M-20 26c0-14 8-20 20-20s20 6 20 20z"/>'); };
    const person = function (x, y) { return move(x, y, '<circle class="me" cy="-10" r="11"/><path class="me" d="M-18 24c0-13 7-19 18-19s18 6 18 19z"/>'); };
    const win = function (title, body, x, y, w, h) {
        x = x || 254; y = y || 26; w = w || 134; h = h || 142;
        return '<rect class="win" x="' + x + '" y="' + y + '" width="' + w + '" height="' + h + '" rx="7"/><path class="bar" d="M' + x + ' ' + (y + 20) + 'v-13q0-7 7-7h' + (w - 14) + 'q7 0 7 7v13z"/><circle class="fm" cx="' + (x + 10) + '" cy="' + (y + 10) + '" r="2.5"/><circle class="fm" cx="' + (x + 18) + '" cy="' + (y + 10) + '" r="2.5"/>' + text(x + 27, y + 13.5, title, 'c') + (body || '');
    };
    const shield = function (x, y) { return at(0, move(x, y, '<path class="gate" d="M0-30 24-21v19c0 15-10 25-24 32-14-7-24-17-24-32v-19z"/><path class="ln ok" d="M-9 0l6 7L10-8"/>'), 'pop'); };
    const wall = function (x, y, d) { return '<path class="ln wall" d="M' + x + ' ' + y + 'v' + (d || 110) + '"/>'; };
    const no = function (x, y, d) { return at(d, move(x, y, '<circle class="fb" r="8"/><path class="ln w" d="M-3-3l6 6m0-6l-6 6"/>'), 'pop'); };
    const yes = function (x, y, d) { return at(d, move(x, y, '<circle class="fg" r="8"/><path class="ln w" d="M-4 0l3 3 5-6"/>'), 'pop'); };
    /** A label that travels to its place from the left (or from "from" pixels away). */
    const tok = function (x, y, words, d, cls, from) {
        const w = Math.max(18, words.replace(/&[a-z]+;/g, 'x').length * 5.2 + 12);
        return '<g class="fly" style="--d:' + d + 's;--x:' + (from === undefined ? 70 - x : from) + 'px"><rect class="tok ' + (cls || 'tb') + '" x="' + (x - w / 2) + '" y="' + (y - 8) + '" width="' + w + '" height="16" rx="8"/>' + text(x, y + 3.3, words, 'c m w') + '</g>';
    };
    const field = function (y, words, cls) { return '<rect class="fld" x="266" y="' + y + '" width="110" height="18" rx="4"/>' + text(273, y + 12.5, words, cls || 'c'); };
    const lock = function (x, y, open) { return move(x, y, '<path class="ln ' + (open ? 'bad' : 'ok') + '" d="M-6-2v-5a6 6 0 0 1 12 0' + (open ? 'v-1' : 'v5') + '"' + (open ? ' transform="rotate(-24 -6 -2)"' : '') + '/><rect class="' + (open ? 'fb' : 'fg') + '" x="-9" y="-2" width="18" height="14" rx="3"/>'); };
    const list = function (rows, d, cls) { return rows.map(function (row, i) { return at(d + i * .35, text(268, 66 + i * 18, row, 'c ' + (cls || ''))); }).join(''); };
    const big = function (words, d, y) { return at(d, text(321, y || 108, words, 'h m')); };
    const host = 'example.com', dots = '••••••';

    // --- Scenes: [always, without the option, with the option].
    const login = field(56, 'login') + field(80, dots);
    const sniff = function (y) { return thief(170, y || 142); };
    const S = {
        '2fa': [thief(40, 100) + win('wp-login.php', login), tok(222, 90, dots, .3) + at(1.4, lock(321, 122, true)) + big('wp-admin', 1.6, 154),
            tok(222, 90, dots, .2) + at(1.2, field(104, '_ _ _  _ _ _')) + at(1.6, lock(321, 140)) + no(388, 113, 2) + at(1.3, person(130, 140) + '<rect class="win" x="154" y="118" width="54" height="42" rx="6"/>' + text(181, 136, '2FA', 'c m') + text(181, 151, '482 913', 'c m ok'))],
        limit: [bot(40, 100) + win('wp-login.php', login), tok(214, 60, '123456', .1) + tok(214, 80, 'qwerty', .5) + tok(214, 100, 'admin1', .9) + tok(214, 120, 'letmein', 1.3) + at(2.2, lock(321, 122, true)) + big('wp-admin', 2.4, 154),
            tok(214, 56, '123456', .1) + tok(214, 76, 'qwerty', .3) + no(262, 56, .8) + no(262, 76, 1) + at(1.3, wall(190, 92, 74)) + shield(190, 130) + tok(130, 116, 'admin1', 1.6) + tok(130, 142, 'letmein', 1.9) + big('15 min', 1.4, 134)],
        url: [bot(40, 70) + win(host, ''), tok(206, 64, '/wp-login.php', .3) + at(1.3, field(66, 'login') + field(92, dots)),
            tok(206, 64, '/wp-login.php', .2) + at(1.1, text(321, 76, '404', 'h m')) + person(40, 142) + tok(206, 136, '/my-door', 1.4, 'tg') + at(2.2, field(112, 'login') + field(136, dots))],
        admin: [bot(40, 100) + win('wp-login.php', ''), tok(214, 76, 'admin', .2) + at(1.1, field(62, 'admin', 'c')) + yes(382, 71, 1.3) + tok(214, 108, '123456', 1.5) + tok(214, 130, 'qwerty', 1.8) + at(2.3, field(98, '?', 'c')),
            tok(214, 76, 'admin', .2) + at(1.1, field(62, 'admin', 'c')) + no(382, 71, 1.3) + person(150, 150) + tok(214, 128, 'k.nowak', 1.6, 'tg', -40) + at(2.2, field(118, 'k.nowak')) + yes(382, 127, 2.4)],
        rest: [bot(40, 74) + win('/wp/v2/users'), tok(206, 70, 'GET', .2) + list(['admin', 'anna', 'k.nowak'], 1) + at(2.2, tok(120, 100, 'admin, anna…', 0, 'tb', 120)),
            tok(140, 70, 'GET', .2) + shield(196, 74) + no(168, 70, 1) + person(40, 146) + tok(196, 142, 'GET', 1.3, 'tg') + yes(270, 142, 2.2) + big('401', 1, 80)],
        xmlrpc: [bot(40, 100) + win('xmlrpc.php'), tok(200, 62, '123456', .1) + tok(214, 84, 'qwerty', .3) + tok(200, 106, 'admin1', .5) + tok(214, 128, '111111', .7) + tok(200, 150, 'letmein', .9) + list(['login? ×100', 'login? ×200', 'login? ×300'], 1.2, 'bad'),
            tok(128, 62, '123456', .1) + tok(136, 84, 'qwerty', .3) + tok(128, 106, 'admin1', .5) + tok(136, 128, '111111', .7) + wall(196, 40, 120) + shield(196, 100) + no(196, 150, 1.3) + big('403', 1)],
        app: [thief(40, 100) + win('wp-admin') + '<path class="ln way" d="M70 74H250M70 128H250"/><rect class="win" x="172" y="60" width="44" height="28" rx="6"/>' + text(194, 78, '2FA', 'c m'), tok(140, 74, dots, .2) + no(164, 74, 1) + tok(214, 128, 'abcd efgh', 1.2) + at(2.2, lock(321, 100, true)),
            tok(140, 74, dots, .2) + no(164, 74, 1) + tok(128, 128, 'abcd efgh', 1.2) + shield(194, 128) + at(1.8, lock(321, 100))],
        author: [bot(40, 100) + win(host), tok(206, 80, '/?author=1', .2) + at(1.2, text(321, 84, '/author/', 'c m')) + big('anna', 1.4) + at(2.2, tok(140, 128, 'login: anna', 0, 'tb', 120)),
            tok(206, 80, '/?author=1', .2) + big('404', 1.2)],
        reg: [bot(40, 62) + win('/register'), bot(40, 138) + tok(214, 62, 'bot-1', .2) + tok(214, 86, 'bot-2', .5) + tok(214, 134, 'bot-3', .8) + list(['bot-1@…', 'bot-2@…', 'bot-3@…', 'bot-4@…', 'bot-5@…'], .9, 'bad'),
            tok(136, 56, 'bot-1', .2) + tok(136, 80, 'bot-2', .5) + wall(196, 34, 66) + shield(196, 66) + person(40, 146) + tok(214, 142, 'anna', 1.4, 'tg') + at(2.1, text(268, 146, 'anna@…', 'c')) + yes(376, 142, 2.3)],
        ts: [bot(40, 62) + person(40, 146) + win('/register'), tok(214, 62, 'bot-1', .2) + tok(214, 86, 'bot-2', .5) + tok(214, 142, 'anna', .8, 'tg') + list(['bot-1@…', 'bot-2@…', 'bot-3@…'], .9, 'bad') + at(2, text(268, 146, 'anna@…', 'c')),
            '<rect class="win" x="152" y="36" width="88" height="124" rx="7"/>' + text(196, 54, 'Turnstile', 'b m') + tok(118, 78, 'bot-1', .2) + tok(118, 100, 'bot-2', .5) + no(196, 88, 1.1) + tok(118, 142, 'anna', 1.3, 'tg') + yes(196, 138, 2) + at(2.3, text(268, 146, 'anna@…', 'c'))],
        dir: [bot(40, 100) + win('/uploads/'), tok(206, 90, '/uploads/', .2) + list(['backup.zip', 'invoice.pdf', 'clients.csv', 'photo.jpg'], 1, 'bad'), tok(206, 90, '/uploads/', .2) + big('403', 1.1) + at(1.3, lock(321, 130))],
        editor: [thief(40, 100) + win('functions.php'), tok(206, 100, '+ code', 1) + list(['&lt;?php', 'add_action(', '  …', ');'], 0) + at(1.9, '<rect class="hit" x="262" y="128" width="118" height="20" rx="3"/>' + text(268, 142, 'eval(…);', 'c bad')),
            tok(206, 100, '+ code', .3) + no(248, 100, 1.2) + at(.6, lock(321, 100))],
        src: [bot(40, 62) + bot(40, 138) + win('log'), tok(206, 62, 'login', .2) + tok(206, 138, 'login', .5) + big('?', 1.2),
            tok(206, 62, 'login', .2) + tok(206, 138, 'login', .5) + at(1.1, text(264, 70, '203.0.113.7', 'c')) + at(1.3, text(378, 70, '×14', 'c e bad')) + at(1.5, text(264, 92, '198.51.100.23', 'c')) + at(1.7, text(378, 92, '×6', 'c e bad'))],
        chart: [bot(40, 100) + win('Shield'), tok(206, 62, 'login', .1) + tok(206, 100, 'REST', .4) + tok(206, 138, 'login', .7) + big('?', 1.2),
            tok(206, 62, 'login', .1) + tok(206, 100, 'REST', .4) + tok(206, 138, 'login', .7) + '<path class="ln" d="M266 152H378"/>' + [14, 22, 18, 34, 28, 62, 84].map(function (h, i) { return at(1 + i * .16, '<rect class="' + (i > 4 ? 'fb' : 'me') + '" x="' + (268 + i * 16) + '" y="' + (151 - h) + '" width="11" height="' + h + '" rx="2"/>', 'grow'); }).join('') + at(2.3, text(300, 74, '×147', 'h m bad'))],
        role: [thief(40, 100) + win('2FA') + field(56, 'admin') + field(88, 'editor') + field(120, 'shop'), yes(364, 65, .3) + no(364, 97, .6) + no(364, 129, .9) + tok(206, 97, dots, 1.3) + at(2.3, lock(247, 97, true)),
            yes(364, 65, .3) + yes(364, 97, .6) + yes(364, 129, .9) + tok(150, 97, dots, 1.3) + shield(212, 97) + no(180, 97, 2.2)],
        head: [person(40, 100) + win('free-phone.xyz', '', 110, 16, 278, 160), at(.4, win(host, '<rect class="fld" x="216" y="88" width="70" height="20" rx="4"/>' + text(251, 102, 'OK', 'c m'), 170, 50, 160, 100)) + at(1.2, '<rect class="trap" x="206" y="80" width="90" height="36" rx="6"/>' + text(251, 139, '100% FREE', 'h m bad')) + tok(90, 96, 'click', 1.8, 'tg', -20),
            at(.4, '<rect class="empty" x="170" y="50" width="160" height="100" rx="7"/>') + shield(250, 98)],
        hsts: [person(40, 70) + sniff(148) + win('shop.' + host), tok(120, 66, 'http://', .2) + '<path class="ln way" d="M150 66H250"/>' + at(1.1, tok(170, 100, dots, 0, 'tb', 0)) + at(1.6, lock(321, 100, true)),
            '<path class="ln way" d="M70 66H250"/>' + tok(156, 66, 'https://', .3, 'tg') + at(1.2, lock(321, 100)) + no(170, 104, 1.7)],
        preload: [person(40, 70) + sniff(148) + win(host) + text(40, 116, '1.', 'h m'), tok(120, 66, 'http://', .2) + '<path class="ln way" d="M150 66H250"/>' + at(1.3, tok(170, 100, '301?', 0, 'tb', 0)),
            at(.2, '<rect class="win" x="84" y="28" width="92" height="50" rx="6"/>' + text(130, 44, 'HTTPS', 'b m') + text(130, 62, host + ' ✓', 'c m ok')) + tok(214, 66, 'https://', 1.2, 'tg', -30) + at(2, lock(321, 100)) + no(170, 104, 2.2)],
        csp: [win(host, '', 90, 16, 220, 160), [['http://…/photo.jpg', 54], ['&lt;object&gt;', 92], ['&lt;base href="…"&gt;', 130]].map(function (r, i) { return at(i * .5, '<rect class="fld" x="104" y="' + r[1] + '" width="192" height="26" rx="4"/>' + text(114, r[1] + 16.5, r[0], 'c')) + at(i * .5 + .5, text(284, r[1] + 17, '!', 'h m bad')); }).join(''),
            [['https://…/photo.jpg', 54, 1], ['&lt;object&gt;', 92], ['&lt;base href="…"&gt;', 130]].map(function (r, i) { return at(i * .5, '<rect class="fld" x="104" y="' + r[1] + '" width="192" height="26" rx="4"/>' + text(114, r[1] + 16.5, r[0], 'c')) + (r[2] ? yes : no)(282, r[1] + 13, i * .5 + .5); }).join('')]
    };

    // --- The window: one for all options.
    const box = document.createElement('div');
    box.id = 'nss-scene'; box.className = 'nss-scene'; box.hidden = true; box.tabIndex = -1;
    box.setAttribute('role', 'dialog'); box.setAttribute('aria-labelledby', 'nss-scene-title');
    box.innerHTML = '<div class="nss-scene-head"><strong id="nss-scene-title"></strong><button type="button" class="nss-scene-close"><span aria-hidden="true">×</span></button></div><div data-nss-drawing></div><div class="nss-scene-tabs"><button type="button"><span></span></button><button type="button"><span></span></button></div><p aria-live="polite"></p>';
    panel.append(box);
    const drawing = box.querySelector('[data-nss-drawing]'), words = box.querySelector('p'), shut = box.querySelector('.nss-scene-close'), parts = Array.from(box.querySelectorAll('.nss-scene-tabs button'));
    shut.setAttribute('aria-label', T.close); parts[0].append(T.without); parts[1].append(T.with);
    let id = '', from = null, pinned = false, turn = 0, wait = 0;

    /** One half of a scene as a drawing. Also used by the comparison in Free (compare.js). */
    window.nssSceneSvg = function (scene, half) { return '<svg viewBox="0 0 400 190" aria-hidden="true" focusable="false">' + S[scene][0] + S[scene][half + 1] + '</svg>'; };

    /** Draws one half of the scene from its beginning. */
    function play(half, on) {
        clearTimeout(turn);
        drawing.innerHTML = window.nssSceneSvg(id, half);
        words.textContent = nssScenes.list[id][half + 1];
        box.dataset.half = half ? 'on' : 'off'; box.classList.toggle('is-running', !!on && !still.matches);
        parts.forEach(function (part, n) { part.setAttribute('aria-pressed', n === half ? 'true' : 'false'); });
        if (on && !still.matches && !half) turn = setTimeout(function () { play(1, true); }, 3600);
    }
    /** Not further left than the panel: the WordPress menu lies above everything in the page. */
    function place() {
        const spot = from.getBoundingClientRect(), edge = panel.getBoundingClientRect().left + 12, wide = document.documentElement.clientWidth, w = box.offsetWidth, h = box.offsetHeight;
        box.style.left = Math.max(12, Math.min(wide - w - 12, Math.max(edge, spot.left + spot.width / 2 - w / 2))) + 'px';
        const below = spot.bottom + 8; box.style.top = Math.max(52, below + h > window.innerHeight - 12 ? spot.top - h - 8 : below) + 'px';
    }
    function open(button, pin) {
        clearTimeout(wait);
        const next = button.dataset.nssScene; if (!S[next] || !nssScenes.list[next]) return;
        if (from && from !== button) from.setAttribute('aria-expanded', 'false');
        const fresh = box.hidden || id !== next; from = button; id = next; box.hidden = false; box.querySelector('strong').textContent = nssScenes.list[id][0];
        if (fresh) play(still.matches ? 1 : 0, true);
        if (pin) { pinned = true; button.setAttribute('aria-expanded', 'true'); box.focus({ preventScroll: true }); }
        place();
    }
    function close(back) {
        clearTimeout(wait); clearTimeout(turn); if (box.hidden) return;
        box.hidden = true; pinned = false; drawing.textContent = ''; from.setAttribute('aria-expanded', 'false'); if (back) from.focus({ preventScroll: true });
    }
    parts.forEach(function (part, n) { part.addEventListener('click', function () { play(n, false); box.classList.toggle('is-running', !still.matches); }); });
    shut.addEventListener('click', function () { close(true); });
    box.addEventListener('keydown', function (event) { if (event.key === 'Escape') { event.stopPropagation(); close(true); } });
    panel.querySelectorAll('[data-nss-scene]').forEach(function (button) {
        button.setAttribute('aria-haspopup', 'dialog'); button.setAttribute('aria-expanded', 'false');
        button.addEventListener('click', function () { if (pinned && from === button) close(false); else open(button, true); });
        button.addEventListener('pointerenter', function (event) { if (event.pointerType === 'mouse' && !pinned) { clearTimeout(wait); wait = setTimeout(function () { open(button, false); }, 250); } });
    });
    panel.addEventListener('pointerover', function (event) {
        if (event.pointerType !== 'mouse' || pinned || box.hidden) return;
        if (box.contains(event.target) || from.contains(event.target)) clearTimeout(wait); else if (!event.target.closest('[data-nss-scene]')) { clearTimeout(wait); wait = setTimeout(function () { close(false); }, 350); }
    });
    document.addEventListener('pointerdown', function (event) { if (!box.hidden && !box.contains(event.target) && !from.contains(event.target)) close(false); });
    window.addEventListener('resize', function () { if (!box.hidden) place(); });
    window.addEventListener('scroll', function () { if (!box.hidden) { if (pinned) place(); else close(false); } }, { passive: true, capture: true });
}());
