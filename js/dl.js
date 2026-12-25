/*
 * Annoeu'LAN — fiche d'un jeu : bouton « Télécharger le jeu ».
 * - LAN : actif seulement si le jeu a été trouvé sur le PC serveur (panneau http://localhost/lan-admin/), avec la taille
 *   réelle du fichier ; sinon « Absent du serveur » et une note dans l'installation. Pendant la vérification : « Vérification… ».
 * - Site en ligne : « Disponible pendant la LAN ».
 */
(function () {
  'use strict';
  /* « Télécharger » : passe par la file d'attente du serveur (js/dlq.js, chargé au premier clic) */
  if (!window.__alDlq) {
    window.__alDlq = 1;
    document.addEventListener('click', function (e) {
      var a = e.target && e.target.closest ? e.target.closest('a[href*="telecharger.php?jeu="]') : null;
      if (!a || a.hasAttribute('data-al-go') || e.defaultPrevented || e.button || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
      e.preventDefault();
      var go = function () { window.ALDL.get(a); };
      if (window.ALDL) return go();
      var s = document.createElement('script');
      s.src = a.href.replace(/api\/telecharger\.php.*$/, 'js/dlq.js?v=d600c590');
      s.onload = go; s.onerror = function () { location.href = a.href; };
      document.head.appendChild(s);
    });
  }
  var a = document.querySelector('a.download, span.download');
  var root = document.documentElement;
  var done = function () { root.classList.remove('al-check'); if (a) a.setAttribute('data-al-file', '1'); };
  if (!a) return done();
  var id = (location.pathname.split('/').pop() || '').replace(/\.html$/, '');
  var svg = a.querySelector('svg'), icon = svg ? svg.outerHTML + ' ' : '';
  var size = function (b) { return b >= 1073741824 ? (b / 1073741824).toFixed(1).replace('.', ',') + ' Go' : Math.max(1, Math.round(b / 1048576)) + ' Mo'; };
  var unavailable = a.tagName !== 'A';          // fiche marquée « indisponible » à l'origine
  function note(text, where) {
    var p = document.createElement('p');
    p.className = 'al-dl-note';
    p.setAttribute('role', 'note');
    p.style.cssText = 'margin:10px 0 0;padding:9px 12px;border-radius:10px;border:1px solid rgba(251,191,36,.35);background:rgba(251,191,36,.08);color:#fde68a;font-size:.9rem;line-height:1.45';
    p.textContent = text;
    if (where === 'install') { var rt = document.querySelector('#installation .rich-text') || document.querySelector('#installation'); if (rt) rt.insertBefore(p, rt.firstChild.nextSibling || null); }
    else a.insertAdjacentElement('afterend', p);
  }
  function offline() {
    if (a.hasAttribute('data-web')) {
      a.onclick = function () { alert('Ce jeu se joue dans le navigateur pendant la LAN : ouvre le site de la LAN.'); return false; };
      a.title = 'Se joue dans le navigateur, pendant la LAN'; a.textContent = 'Disponible pendant la LAN';
    } else if (!unavailable) {
      a.removeAttribute('onclick');
      a.onclick = function () { alert('Le téléchargement se fait pendant la LAN, sur le réseau du serveur : ouvre cette fiche depuis le site de la LAN.'); return false; };
      a.title = 'Le téléchargement se fait depuis le serveur, pendant la LAN';
      a.innerHTML = icon + 'Disponible pendant la LAN';
    }
    done();
  }
  if (!/^[a-z0-9][a-z0-9._-]*$/.test(id) || /(^|\.)github\.io$/.test(location.hostname) || location.protocol === 'file:' || !window.fetch) return offline();

  fetch('../api/telecharger.php?info=1&jeu=' + encodeURIComponent(id), { cache: 'no-store' })
    .then(function (r) { return r.json(); })
    .then(function (d) {
      if (!d || d.api !== 'annoeulan-jeux') throw new Error('nojson');
      a.removeAttribute('onclick');
      if ('web' in d) {                             // se joue dans le navigateur : jamais de téléchargement
        a.className = 'download' + (d.web ? '' : ' disabled'); a.removeAttribute('download');
        a.href = d.web ? '../../teeworlds/' : '#'; a.onclick = d.web ? null : function () { return false; };
        if (d.web) { a.target = '_blank'; a.rel = 'noopener'; }
        a.title = d.web ? 'Jouer dans le navigateur, sans rien installer' : 'Pas encore installé sur le PC serveur';
        a.textContent = d.web ? 'Jouer dans le navigateur' : 'Absent du serveur';
      } else if (d.found) {
        if (unavailable) {                          // annoncé « indisponible » mais présent sur le serveur
          var l = document.createElement('a'); l.innerHTML = a.innerHTML; a.parentNode.replaceChild(l, a); a = l;
          var n = a.parentNode.querySelector('.notice'); if (n) n.hidden = true;
        }
        a.className = 'download';
        a.href = '../api/telecharger.php?jeu=' + encodeURIComponent(id);
        a.setAttribute('download', '');
        a.onclick = null;
        a.title = 'Télécharger depuis le serveur de la LAN : ' + d.name;
        a.innerHTML = icon + 'Télécharger le jeu (' + size(d.size) + ')';
        // taille réelle du fichier dans « Taille du jeu »
        [].forEach.call(document.querySelectorAll('.fact-row > div'), function (f) {
          if (/Taille du jeu/i.test(f.textContent)) { var s = f.querySelector('strong'); if (s) s.textContent = size(d.size); }
        });
      } else if (!unavailable) {
        a.className = 'download is-absent';
        a.href = '#';
        a.setAttribute('aria-disabled', 'true');
        a.onclick = function () { return false; };
        a.title = 'Ce jeu n’a pas été trouvé sur le PC serveur';
        a.innerHTML = icon + 'Absent du serveur';
        a.style.opacity = '.55'; a.style.cursor = 'not-allowed'; a.style.filter = 'grayscale(1)';
        note('Ce jeu n’est pas encore sur le serveur de la LAN : demande à l’organisation de l’ajouter.');
        note('Le jeu n’est pas encore sur le serveur : les étapes ci-dessous serviront dès qu’il sera ajouté (demande à l’organisation).', 'install');
      }
      done();
    })
    .catch(offline);
})();
