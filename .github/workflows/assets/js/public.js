(function () {
  'use strict';
  function ready(fn) { if (document.readyState !== 'loading') { fn(); } else { document.addEventListener('DOMContentLoaded', fn); } }
  ready(function () {
    // Акордеон крилатих фраз
    document.querySelectorAll('.uabe-phrase-toggle').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var panel = btn.nextElementSibling, open = btn.getAttribute('aria-expanded') === 'true';
        btn.setAttribute('aria-expanded', open ? 'false' : 'true');
        if (panel) { panel.hidden = open; }
      });
    });
    // Фільтр фраз
    var f = document.querySelector('.uabe-phrase-filter');
    if (f) {
      f.addEventListener('input', function () {
        var q = f.value.trim().toLowerCase();
        document.querySelectorAll('.uabe-phrase-book').forEach(function (b) {
          var hit = !q || b.textContent.toLowerCase().indexOf(q) !== -1;
          b.style.display = hit ? '' : 'none';
          var btn = b.querySelector('.uabe-phrase-toggle'), panel = b.querySelector('.uabe-phrase-panel');
          if (q && hit && btn && panel) { btn.setAttribute('aria-expanded', 'true'); panel.hidden = false; }
        });
      });
    }
    // Підсвічування активного пункту змісту
    var links = document.querySelectorAll('.uabe-toc a');
    if (links.length && 'IntersectionObserver' in window) {
      var map = {};
      links.forEach(function (a) { map[a.getAttribute('href').slice(1)] = a; });
      var io = new IntersectionObserver(function (entries) {
        entries.forEach(function (e) {
          if (e.isIntersecting && map[e.target.id]) {
            links.forEach(function (a) { a.classList.remove('is-active'); });
            map[e.target.id].classList.add('is-active');
          }
        });
      }, { rootMargin: '-20% 0px -70% 0px' });
      Object.keys(map).forEach(function (id) { var el = document.getElementById(id); if (el) { io.observe(el); } });
    }
  });
})();
