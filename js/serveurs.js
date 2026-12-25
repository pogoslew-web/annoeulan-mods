/* Annoeu'LAN — accueil : bloc « Parties en cours » (api/serveurs.php).
 * Absent tant que ni « Serveurs AnnoeuLan » ni « Teeworlds Web » n'est lancé, et sur le site en ligne. */
(function () {
  'use strict';
  var AL = window.AL, main = document.querySelector('#view-home .home-main');
  if (!AL || !main || AL.online) return;
  var box = null, last = '', timer = 0, home = document.getElementById('view-home');
  var esc = function (t) { return String(t == null ? '' : t).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
  var ICON = '<svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="7" rx="2"/><rect x="3" y="13" width="18" height="7" rx="2"/><path d="M7 7.5h.01M7 16.5h.01"/></svg>';

  function card(s) {
    var n = s.known ? s.players + (s.max ? ' / ' + s.max : '') + ' joueur' + ((s.max || s.players) > 1 ? 's' : '') : '';
    return '<li class="gs-item"><div class="gs-main"><strong>' + esc(s.name) + '</strong><span class="gs-game">' + esc(s.game) + (s.host ? ' · chez ' + esc(s.host) : '') + (s.password ? ' · mot de passe' : '') + '</span></div>' +
      (n ? '<span class="gs-n">' + n + '</span>' : '') + (s.addr ? '<code>' + esc(s.addr) + '</code>' : '') +
      (s.play ? '<a class="gs-btn" target="_blank" rel="noopener" href="../teeworlds/?partie=' + Number(s.play) + '">Jouer</a>' : '') +
      (s.join ? '<a class="gs-btn" href="' + esc(s.join) + '">Rejoindre</a>' : '') + (s.how && !s.play ? '<small>' + esc(s.how) + '</small>' : '') + '</li>';
  }
  function draw(d) {
    var key = JSON.stringify(d); if (key === last) return; last = key;
    if (!d.on) { if (box) box.hidden = true; return; }
    if (!box) {
      box = document.createElement('div');
      box.className = 'home-section gs';
      main.insertBefore(box, main.firstChild);
    }
    box.hidden = false;
    box.innerHTML = '<div class="gs-head"><h3 class="section-heading">' + ICON + ' Parties en cours</h3>' + (d.port ? '<a class="gs-btn gs-all" href="http://' + esc(location.hostname) + ':' + d.port + '/">Voir les serveurs</a>' : '') + '</div>' +
      (d.servers.length ? '<ul class="gs-list">' + d.servers.map(card).join('') + '</ul>' : '<p class="al-empty">Aucune partie ouverte pour le moment.</p>');
  }
  function tick() {
    clearTimeout(timer);
    var next = function () { clearTimeout(timer); timer = setTimeout(tick, 10000); };
    if (document.hidden || !home.classList.contains('active')) return next();   // seulement quand l'accueil est affiché
    AL.api('serveurs.php').then(function (d) { if (d.api === 'annoeulan-serveurs') draw(d); }).catch(function () {}).then(next);
  }
  document.addEventListener('visibilitychange', function () { if (!document.hidden) tick(); });
  new MutationObserver(function () { if (home.classList.contains('active')) tick(); }).observe(home, { attributes: true, attributeFilter: ['class'] });
  tick();
})();
