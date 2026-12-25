/* Annoeu'LAN — administration : recherche des jeux sur les disques quand le Panneau LAN n'est pas installé (api/analyse.php).
 * Relancée toute seule si la dernière a plus de 6 heures. La carte #analyse n'existe que sur la page Jeux. */
(function () {
  'use strict';
  var box = document.getElementById('analyse'), run = false;
  var set = function (t, w) { if (!box) return; box.querySelector('.an-t').textContent = t; if (w != null) box.querySelector('.an-b i').style.width = w + '%'; };
  function call(a, more) {
    var o = { cache: 'no-store' };
    if (a) { var b = new URLSearchParams(more || {}); b.set('a', a); o.method = 'POST'; o.headers = { 'X-AnnoeuLan': '1' }; o.body = b; }
    return fetch('api/analyse.php', o).then(function (r) { return r.json(); }).then(function (d) { if (!d.ok) throw new Error(d.error || 'Erreur'); return d; });
  }
  function step() {
    call('etape').then(function (d) {
      if (d.busy) return setTimeout(step, 800);
      if (d.done) { run = false; set(d.found + ' jeux et utilitaires trouvés sur ' + d.total + '.', 100); if (box) setTimeout(function () { location.reload(); }, 900); return; }
      set('Recherche en cours : ' + d.found + ' trouvés, ' + d.dirs + ' dossiers parcourus. ' + (d.cur || ''), Math.min(96, 100 * d.dirs / (d.dirs + d.left + 1)));
      setTimeout(step, 60);
    }).catch(function () { set('Connexion interrompue, nouvelle tentative…'); setTimeout(step, 3000); });
  }
  function start(more) {
    if (run) return; run = true; set('Recherche en cours…', 2);
    call('lancer', more).then(function (d) { if (d.warn) alert(d.warn); step(); }).catch(function (e) { run = false; set(e.message, 0); });
  }
  if (box) box.addEventListener('submit', function (e) { e.preventDefault(); start({ dossiers: box.querySelector('textarea').value }); });
  call().then(function (d) {
    if (d.panneau) return;
    if (d.en_cours) { run = true; step(); } else if (Date.now() / 1000 - d.at > 6 * 3600 && (d.disques.length || d.dossiers.length)) start();
  }).catch(function () {});
})();
