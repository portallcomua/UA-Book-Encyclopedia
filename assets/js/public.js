(function () {
  'use strict';
  function ready(fn) {
    if (document.readyState !== 'loading') { fn(); }
    else { document.addEventListener('DOMContentLoaded', fn); }
  }
  function normQuery(str) {
    return String(str || '')
      .toLowerCase()
      .replace(/[«»"“”„'’ʼ`.,:;!?—–\-()\[\]]+/g, ' ')
      .replace(/\s+/g, ' ')
      .trim();
  }
  ready(function () {
    // Делегування кліку: підвантаження крилатих фраз AJAX-ом лише при відкритті книги.
    document.addEventListener('click', function (e) {
      var btn = e.target.closest('.uabe-phrase-toggle');
      if (!btn) { return; }
      var panelId = btn.getAttribute('aria-controls');
      var panel = panelId ? document.getElementById(panelId) : null;
      if (!panel) { return; }
      var expanded = btn.getAttribute('aria-expanded') === 'true';
      var mark = btn.querySelector('.uabe-phrase-chevron');
      btn.setAttribute('aria-expanded', expanded ? 'false' : 'true');
      if (expanded) {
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

    // Пошук на сторінці крилатих фраз: шукає по самій фразі, значенню, контексту, назві книги та автору.
    var filterInput = document.querySelector('.uabe-phrase-filter');
    if (filterInput) {
      var statusEl = document.querySelector('.uabe-phrase-status');
      var emptyEl = document.querySelector('.uabe-phrase-empty');
      var books = Array.prototype.slice.call(document.querySelectorAll('.uabe-phrase-book'));
      var applyFilter = function () {
        var q = normQuery(filterInput.value);
        var tokens = q ? q.split(' ') : [];
        var visible = 0;
        books.forEach(function (book) {
          var hay = book.getAttribute('data-search');
          if (!hay) {
            var btn = book.querySelector('.uabe-phrase-toggle');
            hay = normQuery(btn ? btn.textContent : book.textContent);
          }
          var hit = !tokens.length || tokens.every(function (t) { return hay.indexOf(t) !== -1; });
          book.style.display = hit ? '' : 'none';
          if (hit) { visible++; }
        });
        if (statusEl) {
          var label = (window.UABEPublic && UABEPublic.countLabel) || 'Книг із фразами:';
          statusEl.textContent = label + ' ' + visible;
        }
        if (emptyEl) {
          emptyEl.hidden = visible > 0 || books.length === 0;
        }
      };
      filterInput.addEventListener('input', applyFilter);
      filterInput.addEventListener('search', applyFilter);
    }

    // Підсвічування активного пункту змісту.
    var links = document.querySelectorAll('.uabe-toc a');
    if (links.length && 'IntersectionObserver' in window) {
      var map = {};
      links.forEach(function (a) {
        var href = a.getAttribute('href') || '';
        if (href.charAt(0) === '#') { map[href.slice(1)] = a; }
      });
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
