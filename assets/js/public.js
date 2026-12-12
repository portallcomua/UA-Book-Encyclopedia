(function () {
  'use strict';
  function ready(fn) { if (document.readyState !== 'loading') { fn(); } else { document.addEventListener('DOMContentLoaded', fn); } }
  ready(function () {
    // AJAX-акордеон: вміст книги завантажується тільки після натискання на назву.
    document.addEventListener('click', function (event) {
      var btn = event.target.closest('.uabe-phrase-toggle');
      if (!btn) { return; }
      var panel = document.getElementById(btn.getAttribute('aria-controls'));
      if (!panel) { return; }
      var opening = btn.getAttribute('aria-expanded') !== 'true';
      btn.setAttribute('aria-expanded', opening ? 'true' : 'false');
      var mark = btn.querySelector('.uabe-phrase-chevron');
      if (!opening) {
        panel.hidden = true;
        if (mark) { mark.textContent = '＋'; }
        return;
      }
      panel.hidden = false;
      if (mark) { mark.textContent = '−'; }
      if (panel.dataset.loaded === '1' || panel.dataset.loading === '1') { return; }
      panel.dataset.loading = '1';
      panel.innerHTML = '<p class="uabe-phrase-loading">' + ((window.UABEPublic && UABEPublic.loading) || 'Завантаження…') + '</p>';
      var data = new FormData();
      data.append('action', 'uabe_phrase_panel');
      data.append('nonce', (window.UABEPublic && UABEPublic.nonce) || '');
      data.append('book_ids', btn.getAttribute('data-book-ids') || '');
      fetch((window.UABEPublic && UABEPublic.ajaxUrl) || '/wp-admin/admin-ajax.php', {
        method: 'POST', credentials: 'same-origin', body: data
      }).then(function (response) {
        if (!response.ok) { throw new Error('HTTP ' + response.status); }
        return response.json();
      }).then(function (result) {
        if (!result || !result.success || !result.data || typeof result.data.html !== 'string') { throw new Error('Invalid response'); }
        panel.innerHTML = result.data.html;
        panel.dataset.loaded = '1';
      }).catch(function () {
        panel.innerHTML = '<p class="uabe-phrase-error">' + ((window.UABEPublic && UABEPublic.error) || 'Не вдалося завантажити. Натисніть, щоб повторити.') + '</p>';
      }).finally(function () {
        delete panel.dataset.loading;
      });
    });

    // Фільтр: знаходить назви книг, а вміст не завантажує завчасно.
    var f = document.querySelector('.uabe-phrase-filter');
    if (f) {
      f.addEventListener('input', function () {
        var q = f.value.trim().toLowerCase();
        document.querySelectorAll('.uabe-phrase-book').forEach(function (book) {
          var btn = book.querySelector('.uabe-phrase-toggle');
          var hit = !q || (btn && btn.textContent.toLowerCase().indexOf(q) !== -1);
          book.style.display = hit ? '' : 'none';
        });
      });
    }

    // Підсвічування активного пункту змісту.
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
