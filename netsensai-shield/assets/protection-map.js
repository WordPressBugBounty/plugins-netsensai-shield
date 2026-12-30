/* Protection map: draws the levels and wires around the options and sends sample requests through them.
 * The options themselves are plain buttons, so the state is readable without the drawing. No libraries, no requests. */
(function () {
    'use strict';
    var NS = 'http://www.w3.org/2000/svg';
    function el(tag, attrs, parent) { var n = document.createElementNS(NS, tag); for (var k in attrs) { n.setAttribute(k, attrs[k]); } if (parent) { parent.appendChild(n); } return n; }

    window.nssProtectionMap = function (root, cfg) {
        var stage = root.querySelector('.nss-map-stage'), svg = stage.querySelector('svg'), text = root.querySelector('[data-map-text]'),
            still = matchMedia('(prefers-reduced-motion:reduce)'), paused = false, seen = false, raf = 0, shown = false, last = 0, wait = 2200, turn = 0, routes = {}, live = [], layer, selected = false;
        function chip(id) { return root.querySelector('[data-map-id="' + id + '"]'); }
        function on(id) { var c = chip(id); return !!c && c.dataset.state === 'on'; }
        /** Layout position inside the stage. Offsets, not getBoundingClientRect: the entrance animation must not shift the wires. */
        function box(n) { var x = 0, y = 0, w = n.offsetWidth, h = n.offsetHeight, e = n; while (e && e !== stage) { x += e.offsetLeft; y += e.offsetTop; e = e.offsetParent; } return { x: x, y: y, w: w, h: h, cx: x + w / 2, cy: y + h / 2, b: y + h, r: x + w }; }
        function wire(d, lit) { var p = el('path', { d: d, 'class': 'wire' + (lit ? ' on' : '') }, svg); if (lit) { p.setAttribute('pathLength', 1); } return p; }

        function cloud(b) {
            var up = [24, 34, 22, 30, 38, 26, 32, 20], n = Math.max(3, Math.min(8, Math.round(b.w / 150))), s = (b.w - 40) / n, d = 'M' + (b.x + 20) + ' ' + (b.y + 8), i;
            for (i = 0; i < n; i++) { d += 'a' + s * .56 + ' ' + up[i] + ' 0 0 1 ' + s + ' 0'; }
            return d + 'a22 24 0 0 1 20 24V' + (b.b - 26) + 'q0 26 -26 26H' + (b.x + 26) + 'q-26 0 -26 -26V' + (b.y + 32) + 'a22 24 0 0 1 20 -24z';
        }
        function shield(b) {
            var q = b.w / 4;
            return 'M' + b.x + ' ' + (b.y + 2) + 'Q' + (b.x + q) + ' ' + (b.y + 8) + ' ' + b.cx + ' ' + (b.y - 9) + 'Q' + (b.r - q) + ' ' + (b.y + 8) + ' ' + b.r + ' ' + (b.y + 2)
                + 'V' + (b.b - 26) + 'Q' + (b.r - 2) + ' ' + (b.b - 12) + ' ' + (b.r - q * .7) + ' ' + (b.b - 7) + 'Q' + (b.cx + q * .5) + ' ' + (b.b - 2) + ' ' + b.cx + ' ' + (b.b + 20)
                + 'Q' + (b.cx - q * .5) + ' ' + (b.b - 2) + ' ' + (b.x + q * .7) + ' ' + (b.b - 7) + 'Q' + (b.x + 2) + ' ' + (b.b - 12) + ' ' + b.x + ' ' + (b.b - 26) + 'z';
        }
        function site(b, g) {
            el('path', { d: 'M' + b.x + ' ' + (b.y + 8) + 'q0 -8 8 -8H' + (b.r - 8) + 'q8 0 8 8V' + (b.b - 8) + 'q0 8 -8 8H' + (b.x + 8) + 'q-8 0 -8 -8z', 'class': 'site' }, g);
            el('path', { d: 'M' + b.x + ' ' + (b.y + 8) + 'q0 -8 8 -8H' + (b.r - 8) + 'q8 0 8 8V' + (b.y + 30) + 'H' + b.x + 'z', 'class': 'bar' }, g);
            for (var i = 0; i < 3; i++) { el('circle', { cx: b.x + 16 + i * 13, cy: b.y + 15, r: 4, 'class': 'dot' }, g); }
        }

        function draw() {
            svg.textContent = ''; live = []; routes = {};
            var levels = [].map.call(stage.querySelectorAll('.nss-map-level'), box), g, narrow, cols;
            if (!levels[0].w) { return; }
            [0, 1, 2].forEach(function (i) {
                g = el('g', { 'class': 'shape', style: '--l:' + i }, svg);
                if (i === 0) { el('path', { d: cloud(levels[0]), 'class': 'cloud' }, g); }
                if (i === 1) { el('path', { d: shield(levels[1]), 'class': 'shield' }, g); }
                if (i === 2) { site(levels[2], g); }
            });
            cols = [].map.call(stage.querySelectorAll('.nss-map-col'), function (c) {
                var chips = [].slice.call(c.querySelectorAll('.nss-map-chip')), b = box(c), first = box(chips[0]), end = box(chips[chips.length - 1]);
                return { x: b.x + 7, top: first.y, end: end.cy, chips: chips, lit: chips.some(function (n) { return n.dataset.state === 'on'; }) };
            });
            narrow = cols.length > 1 && Math.abs(cols[0].x - cols[1].x) < 2;
            var railTop = levels[1].y, railEnd = levels[1].b + 4;
            function bend(x1, y1, x2, y2) { var m = (y1 + y2) / 2; return 'M' + x1 + ' ' + y1 + 'C' + x1 + ' ' + m + ' ' + x2 + ' ' + m + ' ' + x2 + ' ' + y2; }
            if (narrow) { wire('M' + cols[0].x + ' 22V' + (levels[2].b - 20), true); }
            cols.forEach(function (c) {
                if (!narrow) { wire('M' + c.x + ' ' + railTop + 'V' + railEnd, c.lit); }
                c.chips.forEach(function (n) { var b = box(n), lit = n.dataset.state === 'on'; wire('M' + c.x + ' ' + b.cy + 'H' + b.x, lit); el('circle', { cx: c.x, cy: b.cy, r: 3.5, 'class': 'port' + (lit ? ' on' : '') }, svg); });
            });
            cfg.links.top.forEach(function (l) {
                var b = box(chip(l[0])), low = box(chip(l[2])), c = cols[l[1]], lit = on(l[0]) || on(l[2]);
                if (!narrow) { wire('M' + b.cx + ' 22V' + b.y, lit); wire('M' + b.cx + ' ' + b.b + 'V' + low.y, lit); wire(bend(b.cx, low.b, c.x, railTop), lit && c.lit); }
                routes[l[0]] = { x: b.cx, cb: low.b, col: c };
            });
            cfg.links.bottom.forEach(function (l) { var b = box(chip(l[1])), c = cols[l[0]]; if (!narrow) { wire(bend(c.x, railEnd, b.cx, b.y), on(l[1]) && c.lit); } });
            Object.keys(routes).forEach(function (k) { routes[k].path = function (to) {
                var r = routes[k], t = box(chip(to)); if (narrow) { return 'M' + r.col.x + ' 22V' + t.cy; }
                return 'M' + r.x + ' 22V' + r.cb + bend(r.x, r.cb, r.col.x, railTop).replace(/^M[^C]*/, '') + 'V' + railEnd + bend(r.col.x, railEnd, t.cx, t.y).replace(/^M[^C]*/, '');
            }; });
            layer = el('g', {}, svg);
            stage.dataset.narrow = narrow ? '1' : '';
        }

        function say(html) { if (!selected) { text.innerHTML = html; } }
        function name(id) { var c = chip(id); return c.querySelector('b').textContent + (c.querySelector('.nss-map-pro') ? ' (PRO)' : ''); }
        function esc(s) { var d = document.createElement('i'); d.textContent = s; return d.innerHTML; }

        /** One sample request. An attack stops at the first enabled option that handles it. */
        function send(s) {
            var r = routes[s.from], path, stop, y, len, lo, hi, m, i, b, n;
            if (!r) { return; }
            stop = (s.by || []).filter(on)[0]; path = el('path', { d: r.path(s.to), fill: 'none' }, layer); len = path.getTotalLength();
            if (stop) {
                b = box(chip(stop)); y = !stage.dataset.narrow && b.w && chip(stop).parentNode.classList.contains('nss-map-row') ? b.y - 4 : b.cy;
                for (lo = 0, hi = len, i = 0; i < 18; i++) { m = (lo + hi) / 2; if (path.getPointAtLength(m).y < y) { lo = m; } else { hi = m; } } len = lo;
            }
            n = [0, 1, 2, 3].map(function (i) { return s.by ? el('rect', { x: -4.5 + i, y: -4.5 + i, width: 9 - 2 * i, height: 9 - 2 * i, 'class': 'bad', opacity: 1 - i * .26 }, layer) : el('circle', { r: 4.5 - i, 'class': 'good', opacity: 1 - i * .26 }, layer); }).reverse();
            live.push({ s: s, path: path, len: len, at: 0, n: n, stop: stop });
        }
        function flash(id, c) { var n = chip(id); n.classList.remove('is-block', 'is-hit'); void n.offsetWidth; n.classList.add(c); setTimeout(function () { n.classList.remove(c); }, 850); }
        function finish(p) {
            var pt = p.path.getPointAtLength(p.len), ring, bad = p.s.by && !p.stop;
            p.n.forEach(function (n) { n.remove(); }); p.path.remove();
            if (!p.s.by) { return; }
            flash(p.stop || p.s.to, bad ? 'is-hit' : 'is-block');
            ring = el('circle', { cx: pt.x, cy: pt.y, r: 4, 'class': 'burst' + (bad ? ' hit' : '') }, layer);
            ring.animate([{ r: '4px', opacity: 1 }, { r: '17px', opacity: 0 }], { duration: 550, easing: 'ease-out' }).onfinish = function () { ring.remove(); };
            say(esc(bad ? cfg.text.through : cfg.text.stopped).replace('%1$s', function () { return '<strong>' + esc(p.s.name) + '</strong>'; }).replace('%2$s', function () { return '<strong>' + esc(name(bad ? p.s.help : p.stop)) + '</strong>'; }));
        }
        function frame(now) {
            raf = 0; var dt = Math.min(50, now - last || 16); last = now; wait -= dt;
            if (wait <= 0) { wait = 620; var bad = turn % 3 === 0; send(bad ? cfg.attacks[(turn / 3) % cfg.attacks.length] : cfg.visits[turn % cfg.visits.length]); turn++; }
            live = live.filter(function (p) {
                p.at += dt * .17; if (p.at >= p.len) { finish(p); return false; }
                p.n.forEach(function (n, i) { var q = p.path.getPointAtLength(Math.max(0, p.at - (p.n.length - 1 - i) * 7)); n.setAttribute('transform', 'translate(' + q.x + ' ' + q.y + ')' + (p.s.by ? 'rotate(45)' : '')); });
                return true;
            });
            run();
        }
        function run() { if (!raf && seen && shown && !paused && !still.matches && !document.hidden) { raf = requestAnimationFrame(frame); } }

        /* Only a visible, unpaused map uses the processor. */
        new IntersectionObserver(function (e) { var was = seen; seen = e[e.length - 1].isIntersecting; if (seen && !was && shown && !still.matches) { intro(); } last = 0; if (!seen && raf) { cancelAnimationFrame(raf); raf = 0; } run(); }).observe(stage);
        document.addEventListener('visibilitychange', function () { last = 0; run(); });
        still.addEventListener('change', function () { draw(); run(); });
        var size = ''; new ResizeObserver(function () { var s = stage.offsetWidth + 'x' + stage.offsetHeight; if (s !== size) { size = s; draw(); } }).observe(stage);
        var timer; function intro() { root.classList.remove('is-intro'); void root.offsetWidth; root.classList.add('is-intro'); clearTimeout(timer); timer = setTimeout(function () { root.classList.remove('is-intro'); }, 2400); wait = 2000; }
        draw();
        return {
            redraw: draw, replay: function () { draw(); if (!still.matches) { intro(); } },
            pause: function (v) { paused = v; last = 0; if (v && raf) { cancelAnimationFrame(raf); raf = 0; } run(); },
            /** The tab and the step tell when the map is on screen: a hidden panel keeps its place, so the observer alone cannot know. */
            show: function (v) { var was = shown; shown = v; last = 0; if (!v && raf) { cancelAnimationFrame(raf); raf = 0; } if (v && !was) { draw(); if (seen && !still.matches) { intro(); } } run(); },
            select: function (v) { selected = v; }
        };
    };
}());
