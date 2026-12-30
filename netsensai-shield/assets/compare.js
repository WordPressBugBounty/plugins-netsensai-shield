/* "Free and PRO" tab: one stage for all differences. The drawings come from option-scenes.js; the words are in the buttons. */
(function () {
    'use strict';
    const root = document.querySelector('#netsensai-shield-plugin [data-nss-compare]');
    if (!root || !window.nssSceneSvg) return;
    const stage = root.querySelector('.nss-cmp-stage'), drawing = stage.querySelector('[data-nss-drawing]'), title = stage.querySelector('strong'), words = stage.querySelector('p');
    const halves = Array.from(stage.querySelectorAll('.nss-scene-tabs button')), rows = Array.from(root.querySelectorAll('[data-cmp]')), still = window.matchMedia('(prefers-reduced-motion:reduce)');
    let row = rows[0], turn = 0;

    function play(half, on) {
        clearTimeout(turn);
        drawing.innerHTML = window.nssSceneSvg(row.dataset.cmp, half);
        title.textContent = row.querySelector('b').textContent;
        words.textContent = half ? row.dataset.pro : row.dataset.free;
        stage.dataset.half = half ? 'on' : 'off'; stage.classList.toggle('is-running', !still.matches); stage.classList.toggle('is-turning', !!on && !still.matches);
        halves.forEach(function (button, n) { button.setAttribute('aria-pressed', n === half ? 'true' : 'false'); });
        rows.forEach(function (button) { button.setAttribute('aria-pressed', button === row ? 'true' : 'false'); });
        if (on && !still.matches && !half) turn = setTimeout(function () { play(1, true); }, 3600);
    }
    halves.forEach(function (button, n) { button.addEventListener('click', function () { play(n, false); }); });
    rows.forEach(function (button) {
        button.addEventListener('click', function () { row = button; play(still.matches ? 1 : 0, true); stage.scrollIntoView({ block: 'nearest', behavior: still.matches ? 'auto' : 'smooth' }); });
    });
    // Plays each time the tab opens; stops when it is left, so nothing runs in the background.
    new IntersectionObserver(function (seen) { if (seen[0].isIntersecting) play(still.matches ? 1 : 0, true); else clearTimeout(turn); }).observe(root);
}());
