/* Annoeu'LAN — applique sur l'accueil le contenu géré dans le panneau d'administration.
 * Sur le serveur de la LAN : site.php (admin.php), avec inscriptions aux tournois en direct.
 * Sur le site en ligne (GitHub Pages) : content/site.json (contenu figé, aucune administration en ligne). */
(function () {
  'use strict';
  var esc = function (t) { return String(t == null ? '' : t).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
  // actualités déjà présentes dans la page : les « \n » saisis deviennent de vrais retours à la ligne (texte inchangé)
  [].forEach.call(document.querySelectorAll('#view-home .news-body p'), function (p) { if (p.textContent.indexOf('\\n') >= 0) p.innerHTML = esc(p.textContent).replace(/\\n/g, '<br>'); });
  // pseudo du site (js/core.js + api/pseudo.php) : un seul pseudo par appareil pour le chat, le vote, les tournois et les commentaires
  var AL = window.AL;
  var myName = function () { return AL ? AL.me().name : ''; };
  var online = false, isStatic = false, data = null, lastKey = '';
  var adminLinks = [].slice.call(document.querySelectorAll('a')).filter(function (a) { return /panel d.administration|^\s*Administration\s*$/i.test(a.textContent); });

  /* lien « Administration » : visible uniquement sur le PC serveur de la LAN (comme le chat, rien en ligne) */
  adminLinks.forEach(function (a) { a.setAttribute('href', 'admin.php'); a.setAttribute('rel', 'nofollow'); a.hidden = true; a.style.display = 'none'; });
  var showAdmin = function (on) { adminLinks.concat([].slice.call(document.querySelectorAll('[data-admin-sep]'))).forEach(function (a) { a.hidden = !on; a.style.display = on ? '' : 'none'; }); };

  function fetchSite(body) {
    if (AL && AL.online) return Promise.reject(new Error('online'));
    return (AL ? AL.api('site.php', body || null, body ? null : { query: { t: Date.now() } }) : Promise.reject(new Error('nocore'))).then(function (d) {
      if (!d || d.api !== 'annoeulan-site') throw new Error('nojson');
      return d;
    });
  }

  /* contenu publié par le panneau en ligne : même format que site.php, filtré et trié ici */
  function fetchStatic() {
    return fetch('content/site.json?t=' + Date.now(), { cache: 'no-store' }).then(function (r) { if (!r.ok) throw new Error('nojson'); return r.json(); }).then(function (d) {
      if (!d || d.api !== 'annoeulan-site') throw new Error('nojson');
      var rank = { open: 0, running: 1, closed: 2, done: 3 };
      d.tournaments = (d.tournaments || []).filter(function (t) { return !t.hidden; }).map(function (t) {
        return { id: t.id, name: t.name, game: t.game, game_name: t.game_name || '', date: t.date || '', format: t.format || '', description: t.description || '',
          max: +t.max || 0, status: t.status, winner: t.winner || '', players: (t.players || []).map(function (p) { return typeof p === 'string' ? p : p.name; }),
          bracket: t.bracket && Array.isArray(t.bracket.rounds) ? t.bracket.rounds : (Array.isArray(t.bracket) ? t.bracket : null) };
      }).sort(function (a, b) { return ((rank[a.status] || 9) - (rank[b.status] || 9)) || String(a.date).localeCompare(String(b.date)); });
      if (Array.isArray(d.news)) d.news = d.news.slice().sort(function (a, b) { return (!!b.pinned - !!a.pinned) || String(b.date).localeCompare(String(a.date)); });
      d.admin = false;
      return d;
    });
  }

  /* ---------- annonce ---------- */
  function announce(a) {
    var el = document.getElementById('al-announce');
    if (!a || !a.on || !a.text) { if (el) el.remove(); return; }
    if (!el) {
      el = document.createElement('div');
      el.id = 'al-announce';
      el.setAttribute('role', 'status');
      var head = document.querySelector('.main-content > header');
      if (head) head.insertAdjacentElement('afterend', el); else document.body.prepend(el);
    }
    el.className = 'al-announce ' + (a.level || 'info');
    el.innerHTML = '<span class="al-ico">' + (a.level === 'warn' ? '!' : a.level === 'success' ? '✓' : 'i') + '</span><p>' + esc(a.text).replace(/\n/g, '<br>') + '</p>';
  }

  /* ---------- actualités ---------- */
  function news(list) {
    var box = document.querySelector('#view-home .news-list');
    if (!box || !Array.isArray(list)) return;
    box.innerHTML = list.length ? list.map(function (n) {
      var d = (n.date || '').split('-');
      return '<div class="news-item card-in"><span class="news-date">' + esc(d.length === 3 ? d[2] + '/' + d[1] + '/' + d[0] : n.date) + '</span><div class="news-body"><strong>' +
        (n.pinned ? '📌 ' : '') + esc(n.title) + '</strong><p>' + esc(n.text).replace(/\\n|\n/g, '<br>') + '</p></div></div>';
    }).join('') : '<p class="al-empty">Aucune actualité pour le moment.</p>';
  }

  /* ---------- règles ---------- */
  function rules(list) {
    var wrap = document.querySelector('#view-rules .rules-wrap');
    if (!wrap || !Array.isArray(list)) return;
    var icon = wrap.querySelector('.rule-item svg');
    var svg = icon ? icon.outerHTML : '';
    [].forEach.call(wrap.querySelectorAll('.rule-item'), function (r) { r.remove(); });
    wrap.insertAdjacentHTML('beforeend', list.map(function (r, i) {
      return '<div class="rule-item"><span class="num">' + String(i + 1).padStart(2, '0') + '</span>' + svg + '<div class="text"><strong>' + esc(r.title) + '</strong><p>' + esc(r.text) + '</p></div></div>';
    }).join(''));
  }

  /* ---------- état des jeux ---------- */
  var badgeSvg = {};
  ['sb-upcoming', 'sb-bug'].forEach(function (c) { var b = document.querySelector('.' + c + ' svg'); badgeSvg[c] = b ? b.outerHTML : ''; });
  var dlSvg = (function () { var b = document.querySelector('.btn-download svg'); return b ? b.outerHTML : ''; })();
  var original = new WeakMap();
  function games(over) {
    [].forEach.call(document.querySelectorAll('.game-card a[href^="fiches/"]'), function (a) {
      var id = a.getAttribute('href').replace(/^fiches\//, '').replace(/\.html$/, '');
      var card = a.closest('.game-card');
      if (!original.has(card)) original.set(card, card.innerHTML);
      var o = over && over[id];
      if (card.dataset.alState === JSON.stringify(o || null)) return;
      card.innerHTML = original.get(card);
      if (window.alLazy) window.alLazy(card);
      card.classList.remove('al-hidden');
      card.dataset.alState = JSON.stringify(o || null);
      if (!o) return;
      var banner = card.querySelector('.game-banner'), dl = card.querySelector('.btn-download');
      var setBadge = function (cls, text) {
        if (!banner) return;
        [].forEach.call(banner.querySelectorAll('.status-badge-corner,.missing-badge'), function (b) { b.remove(); });
        if (cls) banner.insertAdjacentHTML('beforeend', '<span class="status-badge-corner ' + cls + '">' + (badgeSvg[cls] || '') + ' ' + text + '</span>');
      };
      var setDl = function (enabled, text) {
        if (!dl) return;
        if (enabled) { delete card.dataset.alFile; delete dl.dataset.alFile; return; }   // « Télécharger » : décidé par la détection des fichiers (files)
        dl.className = 'btn btn-download disabled';
        dl.setAttribute('onclick', 'return false;');
        dl.setAttribute('data-al-file', 'admin');
        dl.innerHTML = dlSvg + ' ' + text;
      };
      if (o.status === 'hidden') card.classList.add('al-hidden');
      if (o.status === 'dispo') { setBadge('', ''); card.classList.remove('missing'); setDl(true, 'Télécharger'); }
      if (o.status === 'soon') { setBadge('sb-upcoming', 'À venir'); setDl(false, 'Bientôt disponible'); }
      if (o.status === 'off') { setBadge('', ''); setDl(false, 'Indisponible'); }
      if (o.status === 'bug') setBadge('sb-bug', 'Bug signalé');
      if (o.note) { var info = card.querySelector('.game-info'); if (info) info.insertAdjacentHTML('beforeend', '<p class="al-note">' + esc(o.note) + '</p>'); }
    });
  }

  /* ---------- jeux présents sur le serveur : « Télécharger » seulement si le fichier a été trouvé ---------- */
  var gameId = function (card) {
    var a = card.querySelector('a[href^="fiches/"]');
    if (a) return a.getAttribute('href').replace(/^fiches\//, '').replace(/\.html$/, '');
    var n = (card.getAttribute('data-name') || '').toLowerCase();
    if (n.normalize) n = n.normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    return 'util-' + n.replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
  };
  var fmtSize = function (b) { return b >= 1073741824 ? (b / 1073741824).toFixed(1).replace('.0', '') + ' Go' : Math.max(1, Math.round(b / 1048576)) + ' Mo'; };
  function files(found, over) {
    if (!found || typeof found !== 'object') return;
    [].forEach.call(document.querySelectorAll('.game-card'), function (card) {
      var dl = card.querySelector('.btn-download'); if (!dl) return;
      var id = gameId(card), o = over && over[id], size = found[id];
      if (o && (o.status === 'soon' || o.status === 'off' || o.status === 'hidden')) { dl.setAttribute('data-al-file', 'admin'); return; }   // choix de l'organisateur
      var k = size ? 'y' + size : 'n';
      if (card.dataset.alFile === k && dl.dataset.alFile === k) return;
      card.dataset.alFile = dl.dataset.alFile = k;
      dl.removeAttribute('onclick');
      if (size) {
        dl.className = 'btn btn-download';
        dl.setAttribute('href', 'api/telecharger.php?jeu=' + encodeURIComponent(id));
        dl.setAttribute('download', '');
        dl.title = 'Télécharger depuis le serveur de la LAN (' + fmtSize(size) + ')';
        dl.innerHTML = dlSvg + ' Télécharger';
        card.classList.remove('missing');
        card.classList.remove('status-upcoming');
        [].forEach.call(card.querySelectorAll('.missing-badge, .status-badge-corner.sb-upcoming'), function (b) { b.remove(); });
        var sb = card.querySelector('.size-badge'); if (sb) { if (!sb.dataset.orig) sb.dataset.orig = sb.textContent; sb.textContent = fmtSize(size); sb.title = 'Taille du fichier sur le serveur'; }   // taille réelle
      } else {
        dl.className = 'btn btn-download disabled';
        dl.setAttribute('href', '#');
        dl.removeAttribute('download');
        dl.setAttribute('onclick', 'return false;');
        dl.title = 'Ce jeu n’a pas été trouvé sur le PC serveur';
        dl.innerHTML = dlSvg + ' Absent du serveur';
        var sb2 = card.querySelector('.size-badge'); if (sb2 && sb2.dataset.orig) sb2.textContent = sb2.dataset.orig;
      }
    });
    document.documentElement.classList.remove('al-check');
  }
  /* site en ligne (ou serveur injoignable) : le téléchargement se fait pendant la LAN */
  function offlineDownloads() {
    [].forEach.call(document.querySelectorAll('.game-card .btn-download'), function (dl) {
      if (dl.dataset.alFile === 'admin' || dl.classList.contains('disabled')) { dl.setAttribute('data-al-file', dl.dataset.alFile || 'admin'); return; }
      dl.setAttribute('data-al-file', 'offline');
      dl.className = 'btn btn-download lan-only';
      dl.setAttribute('href', '#');
      dl.setAttribute('onclick', "alert('Le téléchargement se fait pendant la LAN, sur le réseau du serveur : ouvre le site de la LAN.');return false;");
      dl.title = 'Le téléchargement se fait depuis le serveur, pendant la LAN';
      dl.innerHTML = dlSvg + ' Disponible pendant la LAN';
    });
    document.documentElement.classList.remove('al-check');
  }

  /* ---------- tournois ---------- */
  var ST = { open: 'Inscriptions ouvertes', closed: 'Inscriptions fermées', running: 'En cours', done: 'Terminé' };
  function fmtDate(s) {
    if (!s) return '';
    var d = new Date(s);
    return isNaN(d) ? s : d.toLocaleDateString('fr-FR', { weekday: 'long', day: 'numeric', month: 'long' }) + ' à ' + d.toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' });
  }
  function tournaments(list) {
    var page = document.querySelector('#view-tournament .tourn-page');
    if (!page) return;
    var me = myName();
    var key = JSON.stringify(list) + '|' + me;
    if (key === page.dataset.alKey) return;
    var typed = page.querySelector('.al-t-input:focus');
    if (typed) return;                                         // ne pas effacer une saisie en cours
    page.dataset.alKey = key;
    var nav = document.querySelector('.nav-links a[data-view="view-tournament"]');
    var openN = list.filter(function (t) { return t.status === 'open'; }).length;
    if (nav) nav.dataset.subtitle = list.length ? list.length + ' tournoi' + (list.length > 1 ? 's' : '') + (openN ? ' · ' + openN + ' ouvert' + (openN > 1 ? 's' : '') + ' aux inscriptions' : '') : 'Aucun tournoi actif';
    var stat = document.querySelector('.home-stat[onclick*="view-tournament"]');
    if (stat) { var num = stat.querySelector('strong, .num, b, span'); if (num && /^\d+$/.test(num.textContent.trim())) num.textContent = list.length; }
    if (!list.length) { page.innerHTML = '<div class="tourn-empty"><p>Aucun tournoi en cours pour le moment.</p><p style="margin-top:10px;font-size:0.8rem;">L’organisateur en créera depuis le panneau d’administration.</p></div>'; return; }
    page.innerHTML = '<div class="al-tourns">' + list.map(function (t) {
      var mine = me && t.players.some(function (p) { return p.toLowerCase() === me.toLowerCase(); });
      var full = t.max > 0 && t.players.length >= t.max;
      var form = '';
      if (t.status === 'open' && isStatic) {
        form = full ? '<p class="al-t-full">Complet</p>' : '<p class="vt-muted">Inscriptions auprès de l’organisateur' + (t.max ? ' (' + (t.max - t.players.length) + ' place' + (t.max - t.players.length > 1 ? 's' : '') + ' restante' + (t.max - t.players.length > 1 ? 's' : '') + ')' : '') + '.</p>';
      } else if (t.status === 'open') {
        form = mine
          ? '<div class="al-t-row"><span class="al-t-ok">✓ Tu es inscrit·e sous « ' + esc(me) + ' »</span><button class="vt-btn vt-btn-ghost" data-unreg="' + esc(t.id) + '">Me désinscrire</button></div>'
          : full ? '<p class="al-t-full">Complet</p>'
            : '<form class="al-t-row" data-reg="' + esc(t.id) + '">' + (me ? '<span class="vt-muted">Pseudo : <strong>' + esc(me) + '</strong></span>' : '') + '<button class="vt-btn">' + (me ? 'M’inscrire' : 'Choisir mon pseudo et m’inscrire') + '</button></form>';
      }
      return '<article class="al-t vt-card' + (t.bracket ? ' al-t-wide' : '') + '"><header class="vt-card-head"><h3>' + esc(t.name) + '</h3><span class="vt-pill ' + (t.status === 'open' ? 'open' : 'closed') + '">' + esc(ST[t.status] || t.status) + '</span></header><div class="vt-card-body">' +
        '<div class="al-t-meta">' + (t.game_name ? '<span>🎮 ' + (t.game ? '<a href="fiches/' + esc(t.game) + '.html">' + esc(t.game_name) + '</a>' : esc(t.game_name)) + '</span>' : '') +
        (t.date ? '<span>🗓 ' + esc(fmtDate(t.date)) + '</span>' : '') + (t.format ? '<span>⚔ ' + esc(t.format) + '</span>' : '') +
        '<span>👥 ' + t.players.length + (t.max ? ' / ' + t.max : '') + ' inscrit' + (t.players.length > 1 ? 's' : '') + '</span></div>' +
        (t.winner ? '<p class="al-t-win">🏆 Vainqueur : <strong>' + esc(t.winner) + '</strong></p>' : '') +
        (t.bracket ? bracketHtml(t.bracket, me) : '') +
        (t.description ? '<p class="vt-muted" style="white-space:pre-line">' + esc(t.description) + '</p>' : '') +
        (t.players.length ? '<div class="vt-people">' + t.players.map(function (p) { return '<span class="vt-person' + (me && p.toLowerCase() === me.toLowerCase() ? ' me' : '') + '"><i>' + esc(p.charAt(0).toUpperCase()) + '</i>' + esc(p) + '</span>'; }).join('') + '</div>' : '') +
        form + '<p class="al-t-msg vt-muted" data-msg="' + esc(t.id) + '"></p></div></article>';
    }).join('') + '</div>';
  }
  /* arbre du tournoi (élimination directe), en lecture : les résultats sont saisis par l'organisateur */
  function roundName(r, R) { var l = R - r; return l === 1 ? 'Finale' : l === 2 ? 'Demi-finales' : l === 3 ? 'Quarts de finale' : l === 4 ? 'Huitièmes de finale' : 'Tour ' + (r + 1); }
  function bracketHtml(rounds, me) {
    var R = rounds.length, lm = (me || '').toLowerCase(), next = null, mineNext = null;
    rounds.forEach(function (col, r) { col.forEach(function (m) {
      if (m.bye || m.w || !m.a || !m.b) return;
      if (!next) next = { m: m, r: r };
      if (!mineNext && lm && (m.a.toLowerCase() === lm || m.b.toLowerCase() === lm)) mineNext = { m: m, r: r };
    }); });
    function p(n, m, cls) {
      if (!n) return '<div class="bk-p tbd">à déterminer</div>';
      var st = m.w ? (m.w === n ? ' win' : ' lose') : '';
      return '<div class="bk-p' + st + (cls || '') + (lm && n.toLowerCase() === lm ? ' me' : '') + '">' + esc(n) + (st === ' win' ? ' <span aria-label="gagnant">✓</span>' : '') + '</div>';
    }
    var cols = rounds.map(function (col, r) {
      return '<div class="bk-col"><h4>' + roundName(r, R) + '</h4><div class="bk-ms">' + col.map(function (m) {
        if (m.bye) return '<div class="bk-m done">' + p(m.a, { w: m.a }) + '<div class="bk-p bye">qualifié d’office</div></div>';
        var live = next && next.m === m;
        return '<div class="bk-m' + (m.w ? ' done' : '') + (live ? ' live' : '') + '">' + p(m.a, m) + p(m.b, m) + '</div>';
      }).join('') + '</div></div>';
    }).join('');
    var champ = rounds[R - 1] && rounds[R - 1][0] && rounds[R - 1][0].w;
    var info = champ ? '' : (mineNext ? '<p class="bk-next me">🎮 Ton prochain match (' + roundName(mineNext.r, R).toLowerCase() + ') : <b>' + esc(mineNext.m.a) + '</b> contre <b>' + esc(mineNext.m.b) + '</b></p>' : '') +
      (next && next !== mineNext && (!mineNext || next.m !== mineNext.m) ? '<p class="bk-next">⏭ Prochain match (' + roundName(next.r, R).toLowerCase() + ') : <b>' + esc(next.m.a) + '</b> contre <b>' + esc(next.m.b) + '</b></p>' : '');
    return '<div class="al-bk">' + info + '<div class="bk" role="group" aria-label="Arbre du tournoi">' + cols + '</div></div>';
  }
  document.addEventListener('submit', function (e) {
    var f = e.target.closest('form[data-reg]'); if (!f) return;
    e.preventDefault();
    if (!AL) return;
    AL.ensureName('Pour t’inscrire au tournoi,').then(function (name) { if (name) send('register', f.dataset.reg, name); });
  });
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-unreg]'); if (!b) return;
    if (confirm('Te désinscrire de ce tournoi ?')) send('unregister', b.dataset.unreg, myName());
  });
  function send(action, tid, name) {
    fetchSite({ action: action, tid: tid, name: name }).then(function (d) {
      apply(d);
      if (!d.ok) { var m = document.querySelector('[data-msg="' + tid + '"]'); if (m) m.textContent = d.error || 'Erreur.'; }
    }).catch(function () { alert('Serveur de la LAN injoignable.'); });
  }

  /* ---------- suggestions de jeux ---------- */
  var SG = (function () {
    var box = document.querySelector('.sugg-box');
    if (!box) return null;
    var fold = function (t) { return String(t || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, ''); };
    var key = function (t) { return fold(t).replace(/[^a-z0-9]+/g, ''); };
    var catalog = [].map.call(document.querySelectorAll('#view-games .game-card, #view-solo-games .game-card'), function (c) {
      var a = c.querySelector('a[href^="fiches/"]'), h = c.querySelector('h2');
      return { name: h ? h.textContent.trim() : '', key: key(c.dataset.name), alias: fold(c.dataset.search || '').split(/\s+/).filter(function (w) { return w.length > 2; }), href: a ? a.getAttribute('href') : '' };
    }).filter(function (c) { return c.key; });
    function inCatalog(name) {
      var k = key(name); if (k.length < 2) return null;
      for (var i = 0; i < catalog.length; i++) {
        var c = catalog[i];
        if (c.key === k || (k.length >= 6 && c.key.indexOf(k) >= 0) || (c.key.length >= 6 && k.indexOf(c.key) >= 0) || c.alias.indexOf(fold(name).trim()) >= 0) return c;
      }
      return null;
    }
    // suggestions présentes dans la page (contenu d'origine)
    var original = [].map.call(box.querySelectorAll('.sugg-item[data-sid]'), function (it) {
      var id = it.getAttribute('data-sid'), t = /^s_(\d{9,11})_/.exec(id);
      return { id: id, jeu: ((it.querySelector('.sugg-item-name') || {}).textContent || '').trim(),
        pseudo: ((it.querySelector('.sugg-item-meta') || {}).textContent || '').replace(/^\s*proposé par\s*/, '').trim(),
        votes: parseInt((it.querySelector('.sugg-count') || {}).textContent, 10) || 0, at: t ? +t[1] : 0, status: '', voted: false };
    });
    var intro = (box.querySelector('.sugg-intro') || {}).textContent || '';
    var crit = [].map.call(box.querySelectorAll('.sugg-criteria li'), function (li) { return li.textContent.trim(); });
    var head = box.querySelector('h3');
    var ICON = {
      plus: '<svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>',
      game: '<svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="7" width="20" height="11" rx="5"/><path d="M7 11v3M5.5 12.5h3"/><circle cx="16" cy="11.5" r="1" fill="currentColor"/><circle cx="18" cy="13.5" r="1" fill="currentColor"/></svg>',
      up: '<svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 15l6-6 6 6"/></svg>',
      check: '<svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>'
    };
    box.classList.add('sg');
    box.innerHTML = '';
    if (head) box.appendChild(head);
    box.insertAdjacentHTML('beforeend',
      '<span class="sg-stats" aria-live="polite"></span>'
      + '<p class="sg-intro">' + esc(intro) + '</p>'
      + (crit.length ? '<ul class="sg-criteria" aria-label="Critères pour être retenu">' + crit.map(function (c) { return '<li>' + ICON.check + esc(c) + '</li>'; }).join('') + '</ul>' : '')
      + '<div class="sg-compose"></div><p class="sg-hint" aria-live="polite"></p>'
      + '<div class="sg-toolbar"><span class="sg-title">Classement</span><div class="sg-sort" role="group" aria-label="Trier les suggestions"><button type="button" data-sort="top" class="on" aria-pressed="true">Populaires</button><button type="button" data-sort="new" aria-pressed="false">Récentes</button></div></div>'
      + '<ol class="sg-list"></ol><button type="button" class="sg-more" hidden></button>');
    var compose = box.querySelector('.sg-compose'), hint = box.querySelector('.sg-hint'), listEl = box.querySelector('.sg-list'),
      more = box.querySelector('.sg-more'), stats = box.querySelector('.sg-stats');
    var state = { list: original, sort: 'top', open: false, mode: '' };

    function setMode(mode) {
      if (state.mode === mode) return;
      state.mode = mode;
      compose.innerHTML = mode === 'lan'
        ? '<form class="sg-form" novalidate><label class="sg-field">' + ICON.game + '<input name="jeu" maxlength="80" placeholder="Quel jeu aimerais-tu voir à la LAN ?" autocomplete="off" aria-label="Nom du jeu"></label>'
          + '<input name="pseudo" class="sg-pseudo" maxlength="24" placeholder="Ton pseudo" aria-label="Ton pseudo (facultatif)" value="' + esc(myName()) + '">'
          + '<button class="sg-submit">' + ICON.plus + '<span>Proposer</span></button></form>'
        : '<p class="sg-note">' + ICON.game + '<span>Les propositions et les votes se font <strong>pendant la LAN</strong>, depuis le site du serveur. Voici le classement actuel.</span></p>';
    }
    function ago(ts) {
      if (!ts) return '';
      var d = Math.max(0, Date.now() / 1000 - ts), day = 86400;
      if (d < 3600) return 'à l’instant';
      if (d < day) return 'il y a ' + Math.floor(d / 3600) + ' h';
      if (d < 30 * day) { var n = Math.floor(d / day); return n === 1 ? 'hier' : 'il y a ' + n + ' jours'; }
      if (d < 365 * day) return 'il y a ' + Math.floor(d / 30 / day) + ' mois';
      var y = Math.floor(d / 365 / day); return 'il y a ' + y + ' an' + (y > 1 ? 's' : '');
    }
    function render() {
      var list = state.list.filter(function (g) { return g.status !== 'no'; }).slice();
      list.sort(state.sort === 'new' ? function (a, b) { return (b.at - a.at) || (b.votes - a.votes); } : function (a, b) { return (b.votes - a.votes) || (a.at - b.at); });
      var top = list.reduce(function (m, g) { return Math.max(m, g.votes); }, 0) || 1;
      var total = list.reduce(function (m, g) { return m + g.votes; }, 0);
      stats.textContent = list.length ? list.length + ' proposition' + (list.length > 1 ? 's' : '') + ' · ' + total + ' vote' + (total > 1 ? 's' : '') : '';
      var limit = state.open ? list.length : 5, canVote = state.mode === 'lan';
      listEl.innerHTML = list.length ? list.slice(0, limit).map(function (g, i) {
        var cat = inCatalog(g.jeu), rank = state.sort === 'top' && g.votes > 0 ? i + 1 : 0;
        var badge = g.status === 'added' ? '<span class="sg-badge added">' + ICON.check + 'Ajouté au catalogue</span>'
          : g.status === 'ok' ? '<span class="sg-badge ok">Retenu</span>'
          : cat ? '<a class="sg-badge added" href="' + esc(cat.href) + '" title="Voir la fiche de ' + esc(cat.name) + '">' + ICON.check + 'Déjà au catalogue</a>' : '';
        return '<li class="sg-item' + (rank && rank <= 3 ? ' sg-podium sg-p' + rank : '') + (g.voted ? ' is-voted' : '') + '" data-sid="' + esc(g.id) + '">'
          + '<span class="sg-rank" aria-hidden="true">' + (rank || '•') + '</span>'
          + '<div class="sg-body"><div class="sg-line"><strong class="sg-name">' + esc(g.jeu) + '</strong>' + badge + '</div>'
          + '<span class="sg-meta">par ' + esc(g.pseudo || 'Anonyme') + (g.at ? ' · ' + ago(g.at) : '') + '</span>'
          + '<span class="sg-meter" aria-hidden="true"><i style="width:' + Math.round(g.votes * 100 / top) + '%"></i></span></div>'
          + '<button type="button" class="sg-vote' + (g.voted ? ' on' : '') + '" data-vote="' + esc(g.id) + '"' + (canVote ? '' : ' disabled') + ' aria-pressed="' + (g.voted ? 'true' : 'false') + '" aria-label="' + (g.voted ? 'Retirer mon vote pour ' : 'Voter pour ') + esc(g.jeu) + ' (' + g.votes + ' vote' + (g.votes > 1 ? 's' : '') + ')">'
          + ICON.up + '<b>' + g.votes + '</b></button></li>';
      }).join('') : '<li class="sg-empty">Aucune suggestion pour l’instant : propose le premier jeu !</li>';
      more.hidden = list.length <= 5;
      more.textContent = state.open ? 'Réduire la liste' : 'Voir les ' + (list.length - 5) + ' autres suggestions';
    }
    function checkInput() {
      var f = box.querySelector('.sg-form'); if (!f) return;
      var v = f.jeu.value.trim(), btn = f.querySelector('.sg-submit'), cat = v.length >= 2 && inCatalog(v), dup = null;
      state.list.forEach(function (g) { if (v.length >= 2 && key(g.jeu) === key(v)) dup = g; });
      btn.disabled = !v || !!cat || !!dup;
      hint.className = 'sg-hint' + (cat || dup ? ' info' : '');
      hint.innerHTML = cat ? '« ' + esc(cat.name) + ' » est déjà au catalogue. <a href="' + esc(cat.href) + '">Voir la fiche</a>'
        : dup ? '« ' + esc(dup.jeu) + ' » est déjà proposé : <button type="button" class="sg-link" data-goto="' + esc(dup.id) + '">vote pour lui</button>' : '';
    }
    function say(msg, ok) { hint.className = 'sg-hint ' + (ok ? 'ok' : 'err'); hint.textContent = msg; }
    box.addEventListener('input', function (e) { if (e.target.name === 'jeu') checkInput(); });
    box.addEventListener('submit', function (e) {
      e.preventDefault();
      var f = e.target, jeu = f.jeu.value.trim(), name = f.pseudo.value.trim();
      if (!jeu) return say('Indique le nom du jeu.', false);
      var btn = f.querySelector('.sg-submit'); btn.disabled = true;
      fetchSite({ action: 'suggest', jeu: jeu, name: name }).then(function (d) {
        apply(d);
        if (d.ok) {
          f.jeu.value = ''; state.sort = 'new'; syncSort(); render();
          say('Merci ! « ' + jeu + ' » est ajouté à la liste. Les autres joueurs peuvent maintenant voter.', true);
          var first = listEl.querySelector('.sg-item'); if (first) first.classList.add('sg-new');
        } else { say(d.error || 'Impossible d’ajouter la suggestion.', false); btn.disabled = false; }
      }).catch(function () { say('Serveur de la LAN injoignable.', false); btn.disabled = false; });
    });
    box.addEventListener('click', function (e) {
      var v = e.target.closest('[data-vote]'), s = e.target.closest('[data-sort]'), g = e.target.closest('[data-goto]');
      if (s) { state.sort = s.dataset.sort; syncSort(); render(); }
      if (e.target.closest('.sg-more')) { state.open = !state.open; render(); }
      if (g) {
        state.open = true; render();
        var it = listEl.querySelector('[data-sid="' + g.dataset.goto + '"]');
        if (it) { it.scrollIntoView({ behavior: 'smooth', block: 'center' }); it.classList.remove('sg-flash'); void it.offsetWidth; it.classList.add('sg-flash'); }
      }
      if (v && !v.disabled) {
        v.disabled = true;
        var sid = v.dataset.vote;
        var flip = function () { state.list.forEach(function (x) { if (x.id === sid) { x.voted = !x.voted; x.votes += x.voted ? 1 : -1; } }); };
        flip(); state.key = '';                            // affichage immédiat, confirmé par le serveur
        render();
        fetchSite({ action: 'sugg_vote', sid: sid }).then(function (d) {
          apply(d);
          if (!d.ok) say(d.error || 'Vote impossible.', false);
        }).catch(function () { flip(); render(); say('Serveur de la LAN injoignable.', false); });
      }
    });
    function syncSort() { [].forEach.call(box.querySelectorAll('[data-sort]'), function (b) { var on = b.dataset.sort === state.sort; b.classList.toggle('on', on); b.setAttribute('aria-pressed', on ? 'true' : 'false'); }); }
    setMode('readonly'); render();
    return {
      update: function (list, mode) {
        setMode(mode);
        var k = mode + '|' + JSON.stringify(list);
        if (k === state.key) return;
        state.key = k;
        if (Array.isArray(list)) state.list = list.map(function (g) { return { id: g.id, jeu: g.jeu, pseudo: g.pseudo || '', votes: +g.votes || 0, at: +g.at || 0, status: g.status || '', voted: !!g.voted }; });
        var focus = document.activeElement && box.contains(document.activeElement) && document.activeElement.matches('input');
        render(); if (!focus) checkInput();
      }
    };
  })();

  /* ---------- Nos LAN : sessions clôturées depuis l'admin (le message d'attente reste si la liste est vide) ---------- */
  function lans(list) {
    var wrap = document.querySelector('#view-lans .lans-wrap');
    if (!wrap || !Array.isArray(list)) return;
    var empty = wrap.querySelector('.lans-empty'), box = wrap.querySelector('.lans-list');
    if (empty) empty.hidden = list.length > 0;
    if (!list.length) { if (box) box.remove(); var rk = wrap.querySelector('.lans-rank'); if (rk) rk.remove(); return; }
    if (!box) { box = document.createElement('div'); box.className = 'lans-list'; wrap.appendChild(box); }
    ranking(wrap, list);
    box.innerHTML = list.map(function (l) {
      var d = (l.date || '').split('-'), n = (l.players || []).length;
      return '<article class="lan-card card-in"><div class="lan-head"><span class="lan-date">' + esc(d.length === 3 ? d[2] + '/' + d[1] + '/' + d[0] : l.date) + '</span><h3>' + esc(l.title) + '</h3></div>' +
        (l.note ? '<p class="lan-note">' + esc(l.note).replace(/\\n|\n/g, '<br>') + '</p>' : '') +
        '<ul class="lan-facts">' + (n ? '<li><b>' + n + '</b> joueur' + (n > 1 ? 's' : '') + '</li>' : '') + (l.tournaments && l.tournaments.length ? '<li><b>' + l.tournaments.length + '</b> tournoi' + (l.tournaments.length > 1 ? 's' : '') + '</li>' : '') +
        (l.messages ? '<li><b>' + l.messages + '</b> message' + (l.messages > 1 ? 's' : '') + ' dans le chat</li>' : '') + '</ul>' +
        (l.tournaments && l.tournaments.length ? '<ul class="lan-wins">' + l.tournaments.map(function (t) { return '<li><span class="lan-cup">🏆</span><span><b>' + esc(t.winner) + '</b> remporte ' + esc(t.name) + (t.game && t.game !== t.name ? ' <small>(' + esc(t.game) + ')</small>' : '') + '</span></li>'; }).join('') + '</ul>' : '') +
        (l.vote ? '<p class="lan-vote">🗳 Jeu choisi au vote : <b>' + esc(l.vote.game) + '</b>' + (l.vote.votes ? ' <small>(' + l.vote.votes + ' vote' + (l.vote.votes > 1 ? 's' : '') + ')</small>' : '') + '</p>' : '') +
        (n ? '<details class="lan-players"><summary>Les joueurs présents</summary><p>' + l.players.map(esc).join(' · ') + '</p></details>' : '') + '</article>';
    }).join('');
  }

  /* ---------- classement général : victoires en tournoi cumulées d'une LAN à l'autre ---------- */
  function ranking(wrap, list) {
    var by = {}, order = [];
    function get(n) { var k = String(n).trim().toLowerCase(); if (!k) return null; if (!by[k]) { by[k] = { name: String(n).trim(), wins: 0, lans: 0, titles: [] }; order.push(k); } return by[k]; }
    list.slice().reverse().forEach(function (l) {                     // de la plus ancienne à la plus récente
      var seen = {};
      (l.players || []).forEach(function (n) { var p = get(n); if (p && !seen[n.toLowerCase()]) { seen[n.toLowerCase()] = 1; p.lans++; p.name = String(n).trim(); } });
      (l.tournaments || []).forEach(function (t) { var p = get(t.winner); if (!p) return; p.wins++; p.titles.push(t.name); if (!seen[t.winner.toLowerCase()]) { seen[t.winner.toLowerCase()] = 1; p.lans++; } });
    });
    var rows = order.map(function (k) { return by[k]; }).filter(function (p) { return p.wins > 0; });
    rows.sort(function (a, b) { return b.wins - a.wins || a.lans - b.lans || a.name.localeCompare(b.name, 'fr'); });
    var box = wrap.querySelector('.lans-rank');
    if (!rows.length) { if (box) box.remove(); return; }
    if (!box) { box = document.createElement('section'); box.className = 'lans-rank'; wrap.insertBefore(box, wrap.querySelector('.lans-list')); }
    var rank = 0, prev = -1, medal = ['🥇', '🥈', '🥉'];
    function row(p, i) {
      if (p.wins !== prev) { rank = i + 1; prev = p.wins; }
      return '<tr' + (rank <= 3 ? ' class="top"' : '') + '><td class="r">' + (medal[rank - 1] || rank) + '</td><td><b>' + esc(p.name) + '</b></td><td class="n">' + p.wins + '</td><td class="n">' + p.lans + '</td>' +
        '<td class="t">' + esc(p.titles.slice(-3).reverse().join(' · ')) + (p.titles.length > 3 ? ' …' : '') + '</td></tr>';
    }
    var head = '<thead><tr><th class="r">#</th><th>Joueur</th><th class="n">Victoires</th><th class="n">LAN</th><th class="t">Derniers titres</th></tr></thead>';
    var all = rows.map(row);
    box.innerHTML = '<h2>Classement général</h2><p class="lans-rank-sub">Victoires en tournoi, toutes LAN confondues (' + list.length + ' LAN). Les joueurs à égalité partagent la même place.</p>' +
      '<div class="lans-rank-t"><table>' + head + '<tbody>' + all.slice(0, 10).join('') + '</tbody></table></div>' +
      (all.length > 10 ? '<details class="lans-rank-more"><summary>Voir les ' + (all.length - 10) + ' autres</summary><div class="lans-rank-t"><table><tbody>' + all.slice(10).join('') + '</tbody></table></div></details>' : '');
  }

  /* ---------- tout appliquer ---------- */
  function apply(d) {
    if (!d || d.api !== 'annoeulan-site') return;
    data = d;
    var key = JSON.stringify([d.announcement, d.news, d.rules, d.games, d.settings, d.lans]);
    if (key !== lastKey) {
      lastKey = key;
      announce(d.announcement);
      news(d.news);
      rules(d.rules);
      lans(d.lans);
      games(d.games);
      if (d.settings && d.settings.server_ip) [].forEach.call(document.querySelectorAll('.srv-ip'), function (e) { e.textContent = d.settings.server_ip; });
    }
    // le reste (téléchargements, tournois, suggestions, vote) : seulement si quelque chose a changé
    var all = JSON.stringify([d.files, d.games, d.tournaments, d.suggestions, d.comments, isStatic]);
    if (all === lastAll) return;
    lastAll = all;
    files(d.files, d.games);
    tournaments(d.tournaments || []);
    if (SG) SG.update(Array.isArray(d.suggestions) ? d.suggestions : null, isStatic ? 'readonly' : 'lan');
    document.dispatchEvent(new CustomEvent('annoeulan:site', { detail: d }));
  }
  var lastAll = '';
  // Premier essai : si site.php ne répond pas (pas de serveur), on n'insiste pas.
  // Ensuite : rafraîchissement toutes les 20 s (60 s si la page est en arrière-plan).
  function goOnline(d) {
    if (!online) { online = true; isStatic = false; }
    showAdmin(!!d.local);
    apply(d);
  }
  function load() {
    fetchSite().then(function (d) {
      goOnline(d);
      var live = (d.tournaments || []).some(function (t) { return t.bracket && t.status === 'running'; });
      setTimeout(load, document.hidden ? 60000 : live ? 8000 : 20000);
    }).catch(function () {
      if (online) return setTimeout(load, 60000);
      offlineDownloads();
      loadStatic();
    });
  }
  // Sans serveur de LAN : contenu publié en ligne. À chaque rafraîchissement, on revérifie d'abord
  // le serveur de la LAN (une erreur passagère au chargement ne doit pas figer la page en lecture seule).
  var tries = 0;
  function loadStatic() {
    tries++;
    var next = function () { setTimeout(function () { fetchSite().then(function (d) { goOnline(d); setTimeout(load, 20000); }, loadStatic); }, tries < 3 ? 3000 : (document.hidden ? 300000 : 120000)); };
    fetchStatic().then(function (d) {
      if (online) return;
      isStatic = true;
      apply(d);
      next();
    }).catch(next);
  }
  if (AL) AL.onMe(function () { if (data && !isStatic) { tournaments(data.tournaments || []); if (SG) SG.update(Array.isArray(data.suggestions) ? data.suggestions : null, 'lan'); } });
  if (location.protocol !== 'file:') load(); else offlineDownloads();
})();
