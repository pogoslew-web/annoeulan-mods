/* Annoeu'LAN — fiche d'un jeu : le bouton « Télécharger le jeu » n'est actif que si le jeu
 * a été trouvé sur le PC serveur (panneau http://localhost/lan-admin/). Sur le site en ligne : inchangé. */
(function () {
  var a = document.querySelector('a.download, span.download');
  if (!a || !window.fetch) return;
  var id = location.pathname.split('/').pop().replace(/\.html$/, '');
  if (!/^[a-z0-9][a-z0-9._-]*$/.test(id)) return;
  var svg = a.querySelector('svg'), icon = svg ? svg.outerHTML + ' ' : '';
  var size = function (b) { return b >= 1073741824 ? (b / 1073741824).toFixed(1).replace('.0', '') + ' Go' : Math.max(1, Math.round(b / 1048576)) + ' Mo'; };
  fetch('../telecharger.php?info=1&jeu=' + encodeURIComponent(id), { cache: 'no-store' })
    .then(function (r) { return r.json(); })
    .then(function (d) {
      if (!d || d.api !== 'annoeulan-jeux') return;
      a.removeAttribute('onclick');
      if (d.found) {
        if (a.tagName !== 'A') {   // jeu annoncé « indisponible » mais présent sur le serveur
          var l = document.createElement('a'); l.innerHTML = a.innerHTML; a.parentNode.replaceChild(l, a); a = l;
          var n = a.parentNode.querySelector('.notice'); if (n) n.hidden = true;
        }
        a.className = 'download';
        a.href = '../telecharger.php?jeu=' + encodeURIComponent(id);
        a.setAttribute('download', '');
        a.title = 'Télécharger depuis le serveur de la LAN';
        a.innerHTML = icon + 'Télécharger le jeu (' + size(d.size) + ')';
      } else if (a.tagName === 'A') {
        a.className = 'download is-absent';
        a.href = '#';
        a.setAttribute('aria-disabled', 'true');
        a.onclick = function () { return false; };
        a.title = 'Ce jeu n’a pas été trouvé sur le PC serveur';
        a.innerHTML = icon + 'Absent du serveur';
        a.style.opacity = '.55'; a.style.cursor = 'not-allowed'; a.style.filter = 'grayscale(1)';
      }
    })
    .catch(function () {});
})();
