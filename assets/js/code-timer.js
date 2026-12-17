/* assets/js/code-timer.js
   GabayMed - live "Code expires in 4:59" line under a one-time-code box
   (2026-12-15, polish rule 14: say urgency in words, not only colour).

   Markup (the page prints the first value, so it reads right without JS):
     <p class="code-timer" data-expires-in="SECONDS">
         Code expires in <span class="num">9:59</span>
     </p>
   SECONDS is worked out on the server, so a wrong phone clock can't skew
   it; the count runs on this device's clock from the moment the page loads.

   - Last minute: the line turns amber and says so ("less than a minute").
   - At zero: red, "This code has expired. Send a new code below."
   - Screen readers hear it twice only (one minute left, expired), not
     every second. */
(function () {
    'use strict';

    function fmt(s) {
        var m = Math.floor(s / 60), r = s % 60;
        return m + ':' + (r < 10 ? '0' : '') + r;
    }

    function start(el) {
        var left = parseInt(el.getAttribute('data-expires-in'), 10);
        if (isNaN(left)) return;
        var end = Date.now() + left * 1000;

        // A quiet live region beside the line for the two announcements.
        var say = document.createElement('span');
        say.className = 'code-timer-sr';
        say.setAttribute('aria-live', 'polite');
        el.parentNode.insertBefore(say, el.nextSibling);

        var warned = false, timer = null;
        function draw() {
            var s = Math.max(0, Math.round((end - Date.now()) / 1000));
            if (s <= 0) {
                el.classList.remove('is-soon');
                el.classList.add('is-expired');
                el.textContent = 'This code has expired. Send a new code below.';
                say.textContent = 'Your code has expired. Send a new code.';
                if (timer) clearInterval(timer);
                return;
            }
            if (s <= 60) {
                el.classList.add('is-soon');
                el.innerHTML = 'Code expires in <span class="num">' + fmt(s) + '</span> &middot; less than a minute left';
                if (!warned) { warned = true; say.textContent = 'Less than a minute left to enter your code.'; }
            } else {
                el.innerHTML = 'Code expires in <span class="num">' + fmt(s) + '</span>';
            }
        }
        draw();
        if (left > 0) timer = setInterval(draw, 1000);
        // Coming back to a tab that slept: redraw straight away.
        document.addEventListener('visibilitychange', function () { if (!document.hidden) draw(); });
    }

    function init() { document.querySelectorAll('.code-timer[data-expires-in]').forEach(start); }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})();
