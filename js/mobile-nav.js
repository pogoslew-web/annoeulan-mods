/* Annoeu'LAN — barre d'onglets en bas de l'écran sur téléphone (accueil et fiches). */
(function () {
  'use strict';
  var I = {
    home: '<path d="M3 11.5 12 4l9 7.5"/><path d="M5.5 10v10h13V10"/><path d="M10 20v-5h4v5"/>',
    games: '<rect x="2.5" y="7" width="19" height="11" rx="5"/><path d="M7.5 10.5v4M5.5 12.5h4"/><circle cx="15.5" cy="11.5" r="1"/><circle cx="18" cy="13.5" r="1"/>',
    vote: '<path d="M4 13h16v7H4z"/><path d="M8 13V5.5a1.5 1.5 0 0 1 1.5-1.5h5A1.5 1.5 0 0 1 16 5.5V13"/><path d="m9.5 8.5 1.8 1.8 3.4-3.6"/>',
    solo: '<circle cx="12" cy="8" r="3.5"/><path d="M5 20c.8-3.6 3.6-5.5 7-5.5s6.2 1.9 7 5.5"/>',
    more: '<circle cx="5" cy="12" r="1.6"/><circle cx="12" cy="12" r="1.6"/><circle cx="19" cy="12" r="1.6"/>',
    utils: '<path d="M14.5 6.5a4 4 0 0 0-5.3 5L3.5 17.2a1.8 1.8 0 0 0 2.5 2.5l5.7-5.7a4 4 0 0 0 5-5.3l-2.4 2.4-2.3-.4-.4-2.3z"/>',
    tournament: '<path d="M8 4h8v5a4 4 0 0 1-8 0z"/><path d="M8 6H5a3 3 0 0 0 3 4M16 6h3a3 3 0 0 1-3 4M12 13v4M8.5 20h7"/>',
    rules: '<path d="M6 3.5h9l3 3V20.5H6z"/><path d="M9 10h6M9 13.5h6M9 17h4"/>',
    lans: '<rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="9" cy="10" r="1.6"/><path d="m21 15-5-5-8 9"/>'
  };
  var MAIN = [['view-home', 'Accueil', 'home'], ['view-games', 'Jeux LAN', 'games'], ['view-vote', 'Vote', 'vote'], ['view-solo-games', 'Jeux solo', 'solo']];
  var MORE = [['view-utils', 'Utilitaires', 'utils'], ['view-tournament', 'Tournois', 'tournament'], ['view-rules', 'Règles', 'rules'], ['view-lans', 'Nos LAN', 'lans']];

  var isIndex = !!document.querySelector('.nav-links a[data-view]');
  var base = isIndex ? '' : '../index.html';
  var page = location.pathname.split('/').pop() || '';
  var ficheView = /^solo-/.test(page) ? 'view-solo-games' : 'view-games';
  var svg = function (k) { return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + I[k] + '</svg>'; };
  var exists = function (v) { return !isIndex || document.querySelector('.nav-links a[data-view="' + v + '"]'); };

  var bar = document.createElement('nav');
  bar.className = 'mnav';
  bar.setAttribute('aria-label', 'Navigation');
  var item = function (v) { return '<a href="' + base + '#' + v[0] + '" data-view="' + v[0] + '">' + svg(v[2]) + '<span>' + v[1] + '</span></a>'; };
  bar.innerHTML = MAIN.filter(function (v) { return exists(v[0]); }).map(item).join('') +
    '<button type="button" class="mnav-more" aria-expanded="false" aria-controls="mnav-sheet">' + svg('more') + '<span>Plus</span></button>';

  var sheet = document.createElement('div');
  sheet.className = 'mnav-sheet';
  sheet.id = 'mnav-sheet';
  sheet.setAttribute('role', 'dialog');
  sheet.setAttribute('aria-label', 'Autres pages');
  sheet.innerHTML = '<div class="mnav-sheet-panel"><span class="mnav-grip"></span><div class="mnav-grid">' +
    MORE.filter(function (v) { return exists(v[0]); }).map(item).join('') + '</div></div>';

  document.body.appendChild(sheet);
  document.body.appendChild(bar);
  document.documentElement.classList.add('has-mnav');

  var moreBtn = bar.querySelector('.mnav-more');
  function openSheet(open) {
    sheet.classList.toggle('open', open);
    moreBtn.setAttribute('aria-expanded', String(open));
  }
  moreBtn.addEventListener('click', function () { openSheet(!sheet.classList.contains('open')); });
  sheet.addEventListener('click', function (e) { if (e.target === sheet) openSheet(false); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') openSheet(false); });

  function setActive(v) {
    var inMore = MORE.some(function (m) { return m[0] === v; });
    [].forEach.call(document.querySelectorAll('.mnav a, .mnav-sheet a'), function (a) {
      var on = a.dataset.view === v;
      a.classList.toggle('active', on);
      if (on) a.setAttribute('aria-current', 'page'); else a.removeAttribute('aria-current');
    });
    moreBtn.classList.toggle('active', inMore);
  }

  if (isIndex) {
    // une adresse #view-… ouvre l'onglet : on reste en haut de page au lieu de sauter à la section
    var top = function () { if (/^#view-/.test(location.hash)) setTimeout(function () { window.scrollTo(0, 0); }, 0); };
    if (document.readyState === 'complete') top(); else window.addEventListener('load', top);
    window.addEventListener('hashchange', top);
    [].forEach.call(document.querySelectorAll('.mnav a, .mnav-sheet a'), function (a) {
      a.addEventListener('click', function (e) {
        e.preventDefault();
        openSheet(false);
        if (typeof window.goToTab === 'function') window.goToTab(a.dataset.view);
      });
    });
    var sync = function () {
      var a = document.querySelector('.nav-links a[data-view].active');
      if (a) setActive(a.dataset.view);
    };
    document.addEventListener('click', function (e) { if (e.target.closest('.nav-links a, .home-stat, [onclick*="goToTab"]')) setTimeout(sync, 0); });
    window.addEventListener('hashchange', function () { setTimeout(sync, 0); });
    sync();
  } else {
    setActive(ficheView);
  }
})();
