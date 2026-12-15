/* assets/js/landing.js
 * The landing page's motion and the contact form (index.php).
 * 2026-12-14: ported from the approved design, docs/landing-draft/index.html,
 * with the same timings and easing.
 *
 *   - header: white bar after 60px of scrolling, sliding pill on the active link
 *   - menu button (≤ 1140px)
 *   - reveal footer: the page lifts off the fixed footer; phones and short
 *     screens get a normal footer (body.pf-static)
 *   - curved section tops flatten as they scroll in
 *   - scroll reveal, counters, "Show all" on the lab lists
 *   - contact form: checks, POST to contact-message.php, in-card wipe
 *
 * prefers-reduced-motion: everything is shown in its final state at once.
 */
(function () {
  'use strict';

  var mq = window.matchMedia ? matchMedia('(prefers-reduced-motion: reduce)') : null;
  var reduced = function () { return !!(mq && mq.matches); };
  var ease = function (t) { return t < .5 ? 4 * t * t * t : 1 - Math.pow(-2 * t + 2, 3) / 2; };
  function tween(ms, fn) {
    return new Promise(function (r) {
      var t0 = performance.now();
      (function f(n) {
        var t = Math.min(1, (n - t0) / ms);
        fn(ease(t));
        if (t < 1) requestAnimationFrame(f); else r();
      })(t0);
    });
  }
  var $ = function (id) { return document.getElementById(id); };

  /* ---------- REVEAL FOOTER ---------- */
  var footer = $('pfFooter'), spacer = $('pfSpacer'), fin = $('pfIn'), pc = $('pc');
  var pcSvg = pc ? pc.ownerSVGElement : null;
  if (pc) pc.setAttribute('d', 'M0 0 L100 0 Q50 10 0 0Z');   // full depth; scaled below
  function revealProgress() {
    if (!footer || !spacer || document.body.classList.contains('pf-static')) return;
    var fh = footer.offsetHeight;
    var left = document.documentElement.scrollHeight - innerHeight - scrollY; // px still to scroll
    var p = Math.max(0, Math.min(1, 1 - left / fh));                           // 0 hidden, 1 fully shown
    // the bottom edge of the page bulges down, then flattens as it lifts off the footer
    // (transform only: the hump's path is fixed; scaleY sets its depth)
    if (pcSvg) pcSvg.style.transform = 'scaleY(' + (reduced() ? .5 : (1 - p)).toFixed(3) + ')';
    if (!fin) return;
    if (reduced()) { fin.style.opacity = 1; fin.style.transform = 'none'; return; }
    fin.style.opacity = (.25 + .75 * p).toFixed(3);
    fin.style.transform = 'translateY(' + ((1 - p) * 40) + 'px) scale(' + (.97 + .03 * p) + ')';
  }
  function sizeFooter() {
    if (!footer || !spacer) return;
    var fh = footer.offsetHeight;
    var tooTall = fh > innerHeight * 0.9 || innerWidth < 560; // fall back to a normal footer
    document.body.classList.toggle('pf-static', tooTall);
    spacer.style.height = tooTall ? '0' : fh + 'px';
    if (tooTall && fin) { fin.style.opacity = ''; fin.style.transform = ''; }
    revealProgress();
  }
  if (footer && window.ResizeObserver) new ResizeObserver(sizeFooter).observe(footer);
  addEventListener('resize', sizeFooter);

  /* ---------- CURVES FLATTEN AS SECTIONS SCROLL IN ---------- */
  // Transform only (2026-12-15): each hump is drawn once at full height and
  // scaleY(k) flattens it, instead of rewriting the path on every scroll frame.
  var curves = [].slice.call(document.querySelectorAll('.curved'));
  curves.forEach(function (s) {
    var path = s.querySelector('.curve path');
    if (path) path.setAttribute('d', 'M0 10 Q50 -9 100 10Z');
  });
  function curvesUpdate() {
    curves.forEach(function (s) {
      var svg = s.querySelector('.curve');
      if (!svg) return;
      var top = s.getBoundingClientRect().top;
      // k = 1 when the section's top is at the bottom of the screen, 0 at 35% from the top
      var k = reduced() ? .5 : Math.max(0, Math.min(1, (top - innerHeight * .35) / (innerHeight * .65)));
      svg.style.transform = 'scaleY(' + k.toFixed(3) + ')';
    });
  }
  var ticking = false;
  addEventListener('scroll', function () {
    if (ticking) return;
    ticking = true;
    requestAnimationFrame(function () { revealProgress(); curvesUpdate(); ticking = false; });
  }, { passive: true });

  /* ---------- HEADER ---------- */
  var hdr = $('hdr'), linkBox = $('links'), pill = $('pill');
  var links = linkBox ? [].slice.call(linkBox.querySelectorAll('a')) : [];
  var mlinks = [].slice.call(document.querySelectorAll('#mnav a.mlink[data-sec]'));
  var active = null;
  var hovering = function () { return links.some(function (a) { return a.matches(':hover'); }); };
  function movePill(a) {
    if (!pill) return;
    if (!a || !a.offsetWidth) { pill.style.opacity = 0; return; }
    pill.style.opacity = 1;
    pill.style.width = a.offsetWidth + 'px';
    pill.style.transform = 'translateX(' + a.offsetLeft + 'px)';
  }
  function headerUpdate() {
    if (!hdr) return;
    // a small gap between the on/off points so it doesn't flicker at the edge
    var y = scrollY;
    if (y > 60) hdr.classList.add('scrolled'); else if (y < 20) hdr.classList.remove('scrolled');
    // the active link = the last section whose top has passed 40% of the screen
    var cur = links[0];
    links.forEach(function (a) {
      var s = $(a.dataset.sec);
      if (s && s.getBoundingClientRect().top < innerHeight * .4) cur = a;
    });
    if (cur !== active) {
      links.forEach(function (a) { a.classList.toggle('on', a === cur); });
      if (cur) mlinks.forEach(function (a) { a.classList.toggle('on', a.dataset.sec === cur.dataset.sec); });
      active = cur;
      if (!hovering()) movePill(cur);
    }
  }
  links.forEach(function (a) {
    a.addEventListener('mouseenter', function () { movePill(a); });
    a.addEventListener('focus', function () { movePill(a); });
  });
  if (linkBox) linkBox.addEventListener('mouseleave', function () { movePill(active); });
  addEventListener('resize', function () { movePill(active); });
  addEventListener('scroll', function () { requestAnimationFrame(headerUpdate); }, { passive: true });

  /* ---------- PHONE MENU ---------- */
  var tog = $('navToggle'), mnav = $('mnav');
  function setMenu(open) {
    if (!tog || !mnav) return;
    tog.setAttribute('aria-expanded', String(open));
    tog.setAttribute('aria-label', open ? 'Close menu' : 'Open menu');
    mnav.classList.toggle('open', open);
    if (open && hdr) hdr.classList.add('scrolled');
    else headerUpdate();
  }
  if (tog && mnav) {
    tog.addEventListener('click', function () { setMenu(tog.getAttribute('aria-expanded') !== 'true'); });
    mnav.addEventListener('click', function (e) { if (e.target.closest('a')) setMenu(false); });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && mnav.classList.contains('open')) { setMenu(false); tog.focus(); }
    });
    document.addEventListener('click', function (e) {
      if (mnav.classList.contains('open') && !e.target.closest('#hdr')) setMenu(false);
    });
    addEventListener('resize', function () { if (innerWidth > 1140) setMenu(false); });
  }

  /* ---------- REVEAL + COUNTERS + "SHOW ALL" ---------- */
  function countUp(c) {
    if (!c.dataset || !c.dataset.count || isNaN(+c.dataset.count) || c.dataset.done) return;
    c.dataset.done = 1;
    var to = +c.dataset.count;
    if (reduced()) { c.textContent = to; return; }
    var t0 = performance.now();
    (function f(n) {
      var t = Math.min(1, (n - t0) / 900);
      c.textContent = Math.round(to * (1 - Math.pow(1 - t, 3)));
      if (t < 1) requestAnimationFrame(f);
    })(t0);
  }
  if ('IntersectionObserver' in window) {
    var io = new IntersectionObserver(function (es) {
      es.forEach(function (e) {
        if (!e.isIntersecting) return;
        var el = e.target;
        el.classList.add('in');
        io.unobserve(el);
        [el].concat([].slice.call(el.querySelectorAll('[data-count]'))).forEach(countUp);
      });
    }, { threshold: .12 });
    document.querySelectorAll('#page .rv').forEach(function (el) {
      if (el.closest('#contact')) return;
      var sib = [].filter.call(el.parentElement.children, function (x) { return x.classList.contains('rv'); });
      el.style.transitionDelay = Math.min(sib.indexOf(el) * .07, .5) + 's';
      io.observe(el);
    });
    document.querySelectorAll('.trust-row, h2 [data-count]').forEach(function (el) { io.observe(el); });

    // the contact section has its own, slightly slower stagger
    var io2 = new IntersectionObserver(function (es) {
      es.forEach(function (e) { if (e.isIntersecting) { e.target.classList.add('in'); io2.unobserve(e.target); } });
    }, { threshold: .15 });
    document.querySelectorAll('#contact .rv').forEach(function (el, i) {
      el.style.transitionDelay = (el.classList.contains('ct-card') ? .15 : i * .08) + 's';
      io2.observe(el);
    });
  } else {
    document.querySelectorAll('.rv').forEach(function (el) { el.classList.add('in'); });
  }

  document.querySelectorAll('.lab .more').forEach(function (b) {
    b.addEventListener('click', function () {
      var lab = b.parentElement;
      var hid = lab.querySelectorAll('li[hidden]');
      if (hid.length) {
        hid.forEach(function (li, i) { li.hidden = false; li.classList.add('show'); li.style.animationDelay = (i * 25) + 'ms'; });
        b.textContent = 'Show less ↑';
        b.setAttribute('aria-expanded', 'true');
      } else {
        var all = [].slice.call(lab.querySelectorAll('li'));
        all.slice(6).forEach(function (li) { li.hidden = true; li.classList.remove('show'); });
        b.textContent = 'Show all ' + all.length + ' ↓';
        b.setAttribute('aria-expanded', 'false');
      }
    });
  });

  /* ---------- CONTACT FORM ---------- */
  (function () {
    var f = $('ctForm'), done = $('ctDone'), send = $('cfSend'), fail = $('ctFail');
    if (!f || !done || !send) return;
    var sel = $('cfAbout'), msg = $('cfMsg'), cnt = $('cfCnt'), ph = $('cfPhone'), agree = $('cfAgree');
    if (sel) sel.addEventListener('change', function () { sel.parentElement.classList.toggle('filled', !!sel.value); });
    if (msg && cnt) msg.addEventListener('input', function () { cnt.textContent = msg.value.length + ' / 1000'; });
    if (ph) ph.addEventListener('input', function () { ph.value = ph.value.replace(/[^\d+ ]/g, '').slice(0, 16); });

    var RULE = {
      req: function (v) { return v.trim() !== ''; },
      email: function (v) { return /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(v.trim()); },
      phone: function (v) { return !v.trim() || /^(09\d{9}|\+?639\d{9})$/.test(v.replace(/\s/g, '')); },
      msg: function (v) { return v.trim().length >= 10; }
    };
    var MSG = {
      req: 'Please fill this in.',
      email: 'Enter a valid email so we can reply.',
      phone: 'Use 09XXXXXXXXX or +639XXXXXXXXX.',
      msg: 'Please write at least 10 characters.'
    };
    function shake(el) {
      if (reduced()) return;
      el.classList.remove('shake'); void el.offsetWidth; el.classList.add('shake');
      el.addEventListener('animationend', function () { el.classList.remove('shake'); }, { once: true });
    }
    function chk(el) {
      var w = el.closest('.cf'), r = el.dataset.r, ok = RULE[r](el.value);
      w.classList.toggle('err', !ok);
      var m = w.querySelector('.em');
      if (!ok) {
        if (!m) { m = document.createElement('span'); m.className = 'em'; m.id = el.id + 'Err'; w.appendChild(m); }
        m.textContent = '⚠ ' + MSG[r];
        el.setAttribute('aria-describedby', m.id);
      } else if (m) { m.remove(); el.removeAttribute('aria-describedby'); }
      el.setAttribute('aria-invalid', String(!ok));
      return ok;
    }
    f.querySelectorAll('[data-r]').forEach(function (el) {
      el.addEventListener(el.tagName === 'SELECT' ? 'change' : 'input', function () { if (el.closest('.cf.err')) chk(el); });
    });
    if (agree) agree.addEventListener('change', function () { if (agree.checked) agree.parentElement.classList.remove('err'); });

    function showFail(text) {
      if (!fail) return;
      var tel = f.dataset.tel, phone = f.dataset.phone;
      fail.textContent = text + ' ';
      if (tel && phone) {
        fail.appendChild(document.createTextNode('You can also call the hospital at '));
        var a = document.createElement('a'); a.href = 'tel:' + tel; a.textContent = phone;
        fail.appendChild(a); fail.appendChild(document.createTextNode('.'));
      }
      fail.hidden = false;
    }
    // The in-card wipe, transform only (2026-12-15). The edge is a flat line
    // that slides (y) with a parabola bulge whose depth is b; the bulge is a
    // fixed shape stretched by scaleY(b / 18). Same path as the old redrawn SVG.
    var wBox = $('ctWipe'), wPanel = wBox && wBox.querySelector('.ct-wp-panel'), wBulge = wBox && wBox.querySelector('.ct-wp-bulge'), wMode = '';
    var cover = function (t) { return ['cover', t]; };
    var uncover = function (t) { return ['uncover', t]; };
    var setWipe = function (st) {
      if (!wBox) return;
      if (!st) { wMode = ''; wBox.className = 'ct-wipe'; return; }
      var m = st[0], t = st[1], H = wBox.clientHeight, y = 100 - 100 * t, b = Math.sin(Math.PI * t) * 18;
      if (m !== wMode) {
        wMode = m;
        wBox.className = 'ct-wipe on ct-' + m;
        wBulge.querySelector('path').setAttribute('d', m === 'cover' ? 'M0 11.25 Q50 -11.25 100 11.25Z' : 'M0 0 Q50 22.5 100 0Z');
      }
      // edge line: y + b/4 (cover) or y - b/4 (uncover), in % of the card height
      var edge = (m === 'cover' ? y + b * .25 : y - b * .25) / 100 * H;
      wPanel.style.transform = 'translate3d(0,' + (m === 'cover' ? edge : edge - H * 1.3).toFixed(1) + 'px,0)';
      wBulge.style.transform = 'scaleY(' + (b / 18).toFixed(4) + ')';
    };

    f.addEventListener('submit', function (e) {
      e.preventDefault();
      if (send.disabled) return;
      if (fail) fail.hidden = true;
      var first = null;
      f.querySelectorAll('[data-r]').forEach(function (el) { if (!chk(el)) { shake(el); first = first || el; } });
      if (agree) {
        agree.parentElement.classList.toggle('err', !agree.checked);
        if (!agree.checked) { shake(agree.parentElement); first = first || agree; }
      }
      if (first) { shake(send); first.focus(); return; }

      send.classList.add('busy'); send.disabled = true;
      var stopBusy = function () { send.classList.remove('busy'); send.disabled = false; };
      fetch(f.getAttribute('action'), {
        method: 'POST', body: new FormData(f), credentials: 'same-origin',
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'fetch' }
      }).then(function (res) {
        return res.json().catch(function () { return null; }).then(function (data) { return { res: res, data: data }; });
      }).then(function (o) {
        var data = o.data;
        if (!o.res.ok || !data || !data.ok) {
          stopBusy();
          // per-field errors from the server, if it sent any
          if (data && data.errors) {
            Object.keys(data.errors).forEach(function (name) {
              var el = f.elements[name];
              if (!el || !el.dataset || !el.dataset.r) return;
              var w = el.closest('.cf'); w.classList.add('err');
              var m = w.querySelector('.em') || w.appendChild(Object.assign(document.createElement('span'), { className: 'em' }));
              m.textContent = '⚠ ' + data.errors[name]; el.setAttribute('aria-invalid', 'true');
            });
          }
          showFail((data && data.message) || 'Your message could not be sent right now. Please try again later.');
          shake(send);
          return;
        }
        $('ctTo').textContent = $('cfEmail').value.trim();
        $('ctRef').textContent = data.ref || '';
        var reveal = function () { f.hidden = true; done.hidden = false; };
        if (reduced()) { reveal(); stopBusy(); done.focus(); return; }
        // the same curved wipe as the page transitions, but inside the card
        return tween(650, function (t) { setWipe(cover(t)); }).then(function () {
          reveal(); done.classList.remove('play'); void done.offsetWidth; done.classList.add('play');
          return tween(650, function (t) { setWipe(uncover(t)); });
        }).then(function () { setWipe(''); stopBusy(); done.focus(); });
      }).catch(function () {
        stopBusy();
        showFail('Your message could not be sent right now. Please check your connection and try again.');
        shake(send);
      });
    });

    var again = $('ctAgain');
    if (again) again.addEventListener('click', function () {
      var go = function () {
        f.reset();
        f.querySelectorAll('.cf').forEach(function (c) { c.classList.remove('err', 'filled'); });
        f.querySelectorAll('.em').forEach(function (m) { m.remove(); });
        f.querySelectorAll('[aria-invalid]').forEach(function (el) { el.removeAttribute('aria-invalid'); el.removeAttribute('aria-describedby'); });
        if (agree) agree.parentElement.classList.remove('err');
        if (cnt) cnt.textContent = '0 / 1000';
        if (fail) fail.hidden = true;
        send.classList.remove('busy'); send.disabled = false;
        done.hidden = true; done.classList.remove('play'); f.hidden = false;
      };
      if (reduced()) { go(); $('cfFirst').focus(); return; }
      tween(550, function (t) { setWipe(cover(t)); }).then(function () {
        go();
        return tween(550, function (t) { setWipe(uncover(t)); });
      }).then(function () { setWipe(''); $('cfFirst').focus(); });
    });
  })();

  /* ---------- start ---------- */
  function refresh() { sizeFooter(); curvesUpdate(); revealProgress(); }
  if (mq) {
    if (mq.addEventListener) mq.addEventListener('change', refresh);
    else if (mq.addListener) mq.addListener(refresh);
  }
  sizeFooter(); curvesUpdate(); headerUpdate();
  if (document.fonts && document.fonts.ready) document.fonts.ready.then(function () { movePill(active); sizeFooter(); });
  addEventListener('load', sizeFooter);
})();
