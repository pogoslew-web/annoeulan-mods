/* Annoeu'LAN — applique sur l'accueil le contenu géré dans le panneau d'administration.
 * Sur le serveur de la LAN : site.php (admin.php), avec inscriptions aux tournois en direct.
 * Sur le site en ligne (GitHub Pages) : content/site.json (contenu figé, aucune administration en ligne). */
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
    var q = { t: Date.now() };
    if (!body && data && data.h && !isStatic) q.h = data.h;    // le serveur répond « rien de neuf » si l'empreinte n'a pas changé
    return (AL ? AL.api('site.php', body || null, body ? null : { query: q }) : Promise.reject(new Error('nocore'))).then(function (d) {
      if (!d || d.api !== 'annoeulan-site') throw new Error('nojson');
      if (d.same) { if (!data || data.h !== d.h) throw new Error('nojson'); return data; }   // inchangé : mêmes données, rien à refaire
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
  var playSvg = '<svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M10 8.5v7l6-3.5z"/></svg>';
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
  /* jeu qui se joue dans le navigateur (Teeworlds) : « Jouer », jamais de téléchargement */
  function webGame(card, dl, on) {
    var k = on ? 'y0' : 'n';
    if (card.dataset.alFile === k && dl.dataset.alFile === k) return;
    card.dataset.alFile = dl.dataset.alFile = k;
    dl.removeAttribute('download'); dl.removeAttribute('onclick');
    dl.className = 'btn btn-download' + (on ? '' : ' disabled');
    dl.setAttribute('href', on ? '../teeworlds/' : '#');
    if (on) { dl.target = '_blank'; dl.rel = 'noopener'; } else { dl.removeAttribute('target'); dl.setAttribute('onclick', 'return false;'); }
    dl.title = on ? 'Jouer dans le navigateur, sans rien installer' : 'Pas encore installé sur le PC serveur';
    dl.innerHTML = playSvg + (on ? ' Jouer' : ' Absent du serveur');
  }
  function files(found, over, web) {
    if (!found || typeof found !== 'object') return;
    [].forEach.call(document.querySelectorAll('.game-card'), function (card) {
      var dl = card.querySelector('.btn-download'); if (!dl) return;
      var id = gameId(card), o = over && over[id], size = found[id];
      if (o && (o.status === 'soon' || o.status === 'off' || o.status === 'hidden')) { dl.setAttribute('data-al-file', 'admin'); return; }   // choix de l'organisateur
      if (id in web) return webGame(card, dl, web[id]);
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
      if (dl.closest('[data-web]')) { dl.title = 'Se joue dans le navigateur, pendant la LAN'; dl.setAttribute('onclick', "alert('Ce jeu se joue dans le navigateur pendant la LAN : ouvre le site de la LAN.');return false;"); }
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
  var TROPHY = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 21h8M12 17v4M7 4h10v5a5 5 0 0 1-10 0V4z"/><path d="M17 5h3v2a4 4 0 0 1-4 4M7 5H4v2a4 4 0 0 0 4 4"/></svg>';
  var FULL = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 3H5a2 2 0 0 0-2 2v3M21 8V5a2 2 0 0 0-2-2h-3M3 16v3a2 2 0 0 0 2 2h3M16 21h3a2 2 0 0 0 2-2v-3"/></svg>';
  function hueOf(s) { var h = 0; s = String(s).toLowerCase(); for (var i = 0; i < s.length; i++) h = (h * 31 + s.charCodeAt(i)) % 360; return h; }
  function av(n) { return '<i class="tb-av" style="--h:' + hueOf(n) + '" aria-hidden="true">' + esc((Array.from(n)[0] || '?').toUpperCase()) + '</i>'; }
  /** Bannière du jeu, reprise de sa carte dans l'onglet Jeux LAN (image locale du site). */
  function gameBg(id) {
    if (!id || !/^[a-z0-9._-]+$/.test(id)) return '';
    var a = document.querySelector('.game-card a[href="fiches/' + id + '.html"]'), c = a && a.closest('.game-card'), b = c && c.querySelector('.game-banner[data-bg]');
    var u = b ? b.getAttribute('data-bg') : '';
    if (!/^assets\/[\w\/.-]+$/.test(u)) return '';
    try { return new URL(u, location.href).href; } catch (e) { return ''; }
  }
  function roundName(r, R) { var l = R - r; return l === 1 ? 'Finale' : l === 2 ? 'Demi-finales' : l === 3 ? 'Quarts de finale' : l === 4 ? 'Huitièmes de finale' : 'Tour ' + (r + 1); }
  /** Lecture de l'arbre : numéros des matchs, progression, prochain match, celui du joueur, vainqueur. */
  function bkInfo(rounds, me) {
    var R = rounds.length, lm = (me || '').toLowerCase(), o = { R: R, total: 0, played: 0, next: null, mine: null, out: false, champ: '', nums: [] }, num = 0;
    function isMe(n) { return lm && (n || '').toLowerCase() === lm; }
    rounds.forEach(function (col, r) {
      o.nums[r] = [];
      col.forEach(function (m, i) {
        if (m.bye) { o.nums[r][i] = 0; return; }
        o.nums[r][i] = ++num; o.total++;
        if (m.w) { o.played++; if ((isMe(m.a) || isMe(m.b)) && !isMe(m.w)) o.out = true; return; }
        if (!m.a || !m.b) return;
        if (!o.next) o.next = { r: r, i: i, m: m };
        if (!o.mine && (isMe(m.a) || isMe(m.b))) o.mine = { r: r, i: i, m: m };
      });
    });
    o.champ = (rounds[R - 1] && rounds[R - 1][0] && rounds[R - 1][0].w) || '';
    return o;
  }
  function slot(n, m, lm, sd) {
    if (!n) return '<div class="tb-slot tbd"><i class="tb-av" aria-hidden="true">?</i><span class="tb-n">À déterminer</span></div>';
    var st = m.bye ? ' win' : m.w ? (m.w === n ? ' win' : ' lose') : '';
    var sc = sd && typeof m.sa === 'number' && typeof m.sb === 'number' ? m['s' + sd] : null;   // score saisi par l'organisation
    return '<div class="tb-slot' + st + (lm && n.toLowerCase() === lm ? ' me' : '') + '">' + av(n) + '<span class="tb-n">' + esc(n) + '</span>' +
      (m.bye ? '' : sc !== null ? '<b class="tb-res sc" title="' + (st === ' win' ? 'Victoire' : 'Défaite') + ' · score">' + (+sc) + '</b>' :
        st === ' win' ? '<b class="tb-res" title="Victoire">V</b>' : st === ' lose' ? '<b class="tb-res" title="Défaite">D</b>' : '') + '</div>';
  }
  /** Arbre en grille : un match du tour r occupe 2^r lignes, les traits de liaison sont dessinés en CSS. */
  function bracketHtml(t, me, info) {
    var rounds = t.bracket, R = rounds.length, M0 = rounds[0].length, lm = (me || '').toLowerCase(), h = '';
    rounds.forEach(function (col, r) {
      var span = Math.pow(2, r), real = col.filter(function (m) { return !m.bye; }).length;
      h += '<div class="tb-rh" style="grid-column:' + (r + 1) + '">' + roundName(r, R) + '<small>' + real + ' match' + (real > 1 ? 's' : '') + '</small></div>';
      col.forEach(function (m, i) {
        var st = m.bye ? 'bye' : m.w ? 'done' : (m.a && m.b) ? 'ready' : 'wait';
        var nx = info.next && info.next.r === r && info.next.i === i;
        h += '<div class="tb-cell ' + (i % 2 ? 'odd' : 'even') + (r ? ' in' : '') + (r === R - 1 ? ' final' : '') + (m.w ? ' won' : '') + (m.a && m.b || m.bye ? ' fed' : '') + '" style="grid-column:' + (r + 1) + ';grid-row:' + (2 + i * span) + ' / span ' + span + '">' +
          (m.bye ? '<div class="tb-match bye" title="Pas d’adversaire au premier tour : qualifié d’office">' + slot(m.a, m, lm).replace('</div>', '<small class="tb-bye">exempté</small></div>') + '</div></div>' :
          '<div class="tb-match ' + st + (nx ? ' next' : '') + '"><div class="tb-mh"><span>Match ' + info.nums[r][i] + '</span><em>' +
          (nx ? 'Prochain match' : st === 'done' ? 'Terminé' : st === 'ready' ? 'À jouer' : 'En attente') + '</em></div>' + slot(m.a, m, lm, 'a') + slot(m.b, m, lm, 'b') +
          (m.srv && st === 'ready' ? '<div class="tb-srv">Serveur : <b>' + esc(m.srv) + '</b></div>' : '') + '</div></div>');
      });
    });
    h += '<div class="tb-rh" style="grid-column:' + (R + 1) + '">Vainqueur<small>&nbsp;</small></div>' +
      '<div class="tb-cell champ" style="grid-column:' + (R + 1) + ';grid-row:2 / span ' + M0 + '"><div class="tb-champ' + (info.champ ? ' on' : '') + '">' + TROPHY +
      (info.champ ? av(info.champ) + '<strong>' + esc(info.champ) + '</strong><span>Champion du tournoi</span>' : '<strong>?</strong><span>Finale à venir</span>') + '</div></div>';
    return '<div class="tb-scroll" data-tid="' + esc(t.id) + '"><div class="tb-grid" style="--cols:' + (R + 1) + ';--rows:' + M0 + '" role="group" aria-label="Arbre du tournoi ' + esc(t.name) + '">' + h + '</div></div>';
  }
  /** Message en tête de l'arbre : vainqueur, ton prochain match, ton élimination, ou le prochain match. */
  function callout(info, me) {
    var R = info.R;
    function vs(x) { return '<span class="tb-vs">' + av(x.m.a) + esc(x.m.a) + '<i>contre</i>' + av(x.m.b) + esc(x.m.b) + '</span>'; }
    if (info.champ) return '<div class="tb-call gold">' + TROPHY + '<div><small>Tournoi terminé</small><b>' + esc(info.champ) + '</b> remporte le tournoi !</div></div>';
    var out = '';
    if (info.mine) out += '<div class="tb-call me"><div><small>Ton prochain match · ' + roundName(info.mine.r, R) + '</small>' + vs(info.mine) + '</div></div>';
    else if (info.out && me) out += '<div class="tb-call"><div><small>Ton parcours</small>Tu es éliminé·e. Merci d’avoir joué, place au spectacle !</div></div>';
    if (info.next && (!info.mine || info.next.m !== info.mine.m)) out += '<div class="tb-call"><div><small>Prochain match · ' + roundName(info.next.r, R) + '</small>' + vs(info.next) + '</div></div>';
    return out ? '<div class="tb-calls">' + out + '</div>' : '';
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
    var scroll = {};                                             // garde la position de défilement de chaque arbre
    [].forEach.call(page.querySelectorAll('.tb-scroll[data-tid]'), function (el) { scroll[el.dataset.tid] = el.scrollLeft; });
    var focus = page.dataset.focus || '';
    page.innerHTML = '<div class="al-tourns">' + list.map(function (t) {
      var mine = me && t.players.some(function (p) { return p.toLowerCase() === me.toLowerCase(); });
      var full = t.max > 0 && t.players.length >= t.max;
      var info = t.bracket && t.bracket.length && t.bracket[0].length ? bkInfo(t.bracket, me) : null;
      var form = '';
      if (t.status === 'open' && isStatic) {
        form = full ? '<p class="al-t-full">Complet</p>' : '<p class="vt-muted">Inscriptions auprès de l’organisateur' + (t.max ? ' (' + (t.max - t.players.length) + ' place' + (t.max - t.players.length > 1 ? 's' : '') + ' restante' + (t.max - t.players.length > 1 ? 's' : '') + ')' : '') + '.</p>';
      } else if (t.status === 'open') {
        form = mine
          ? '<div class="al-t-row"><span class="al-t-ok">✓ Tu es inscrit·e sous « ' + esc(me) + ' »</span><button class="vt-btn vt-btn-ghost" data-unreg="' + esc(t.id) + '">Me désinscrire</button></div>'
          : full ? '<p class="al-t-full">Complet</p>'
            : '<form class="al-t-row" data-reg="' + esc(t.id) + '">' + (me ? '<span class="vt-muted">Pseudo : <strong>' + esc(me) + '</strong></span>' : '') + '<button class="vt-btn">' + (me ? 'M’inscrire' : 'Choisir mon pseudo et m’inscrire') + '</button></form>';
      }
      var bg = gameBg(t.game);
      var chips = (t.date ? '<span class="tb-chip">🗓 ' + esc(fmtDate(t.date)) + '</span>' : '') + (t.format ? '<span class="tb-chip">⚔ ' + esc(t.format) + '</span>' : '') +
        '<span class="tb-chip">👥 ' + t.players.length + (t.max ? ' / ' + t.max : '') + ' inscrit' + (t.players.length > 1 ? 's' : '') + '</span>' +
        (t.winner && !info ? '<span class="tb-chip gold">🏆 ' + esc(t.winner) + '</span>' : '');
      var prog = info ? '<div class="tb-prog"><div class="tb-prog-t"><span>' + (info.champ ? 'Tournoi terminé' : info.next ? 'Phase en cours : <b>' + roundName(info.next.r, info.R) + '</b>' : 'En attente des résultats') + '</span><span><b>' + info.played + '</b> / ' + info.total + ' matchs joués</span></div>' +
        '<div class="tb-bar" role="progressbar" aria-valuemin="0" aria-valuemax="' + info.total + '" aria-valuenow="' + info.played + '"><i style="width:' + Math.round(100 * info.played / Math.max(1, info.total)) + '%"></i></div></div>' : '';
      var people = t.players.length ? '<div class="vt-people">' + t.players.map(function (p) { return '<span class="vt-person' + (me && p.toLowerCase() === me.toLowerCase() ? ' me' : '') + '"><i>' + esc(p.charAt(0).toUpperCase()) + '</i>' + esc(p) + '</span>'; }).join('') + '</div>' : '';
      return '<article class="al-t vt-card tb' + (info ? ' al-t-wide' : '') + (focus === t.id ? ' focus' : '') + '" data-t="' + esc(t.id) + '">' +
        '<div class="tb-hero' + (bg ? ' has-bg' : '') + '"' + (bg ? ' style="--tb-img:url(\'' + esc(bg) + '\')"' : '') + '><div class="tb-hero-in"><div class="tb-hero-l">' +
        '<p class="tb-eyebrow">Tournoi' + (t.game_name ? ' · ' + (t.game ? '<a href="fiches/' + esc(t.game) + '.html">' + esc(t.game_name) + '</a>' : esc(t.game_name)) : '') + '</p>' +
        '<h3>' + esc(t.name) + '</h3><div class="tb-chips">' + chips + '</div></div><div class="tb-hero-r"><span class="tb-status s-' + esc(t.status) + '">' + esc(ST[t.status] || t.status) + '</span>' +
        (info ? '<button type="button" class="tb-full" data-tfull="' + esc(t.id) + '" title="Afficher l’arbre en plein écran (TV, vidéoprojecteur)">' + FULL + '<span>' + (document.fullscreenElement ? 'Quitter le plein écran' : 'Plein écran') + '</span></button>' : '') + '</div></div>' + prog + '</div>' +
        '<div class="vt-card-body tb-body">' +
        (info ? callout(info, me) + bracketHtml(t, me, info) : '') +
        (t.description ? '<p class="vt-muted tb-desc">' + esc(t.description) + '</p>' : '') +
        (info ? (people ? '<details class="tb-people"><summary>Inscrits (' + t.players.length + ')</summary>' + people + '</details>' : '') : people) +
        form + '<p class="al-t-msg vt-muted" data-msg="' + esc(t.id) + '"></p></div></article>';
    }).join('') + '</div>';
    [].forEach.call(page.querySelectorAll('.tb-scroll[data-tid]'), function (el) {
      if (el.scrollWidth <= el.clientWidth) return;
      if (el.dataset.tid in scroll) { el.style.scrollBehavior = 'auto'; el.scrollLeft = scroll[el.dataset.tid]; el.style.scrollBehavior = ''; return; }
      var nx = el.querySelector('.tb-match.next');                // première fois : le prochain match est visible
      if (nx) { var c = nx.parentNode; if (c.offsetLeft + c.offsetWidth > el.clientWidth) el.scrollLeft = c.offsetLeft - 24; }
    });
  }
  /* plein écran : l'arbre d'un tournoi seul, pour la TV ou le vidéoprojecteur (reste en plein écran pendant les mises à jour) */
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-tfull]'); if (!b) return;
    var page = document.querySelector('#view-tournament .tourn-page'); if (!page) return;
    if (document.fullscreenElement) { document.exitFullscreen(); return; }
    page.dataset.focus = b.dataset.tfull;
    [].forEach.call(page.querySelectorAll('.al-t'), function (a) { a.classList.toggle('focus', a.dataset.t === b.dataset.tfull); });
    if (page.requestFullscreen) page.requestFullscreen().catch(function () { delete page.dataset.focus; });
  });
  document.addEventListener('fullscreenchange', function () {
    var page = document.querySelector('#view-tournament .tourn-page');
    if (page && document.fullscreenElement !== page) { delete page.dataset.focus; [].forEach.call(page.querySelectorAll('.al-t.focus'), function (a) { a.classList.remove('focus'); }); }
    [].forEach.call(document.querySelectorAll('.tb-full span'), function (s) { s.textContent = document.fullscreenElement ? 'Quitter le plein écran' : 'Plein écran'; });
  });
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
    if (!d || d.api !== 'annoeulan-site' || d === data) return;   // d === data : réponse « rien de neuf »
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
    var tw = document.getElementById('nav-teeworlds'); if (tw) tw.hidden = !(d.web && d.web['lan-teeworlds-2007']);   // seulement si Teeworlds web est sur le PC serveur
    // le reste (téléchargements, tournois, suggestions, vote) : seulement si quelque chose a changé
    var all = JSON.stringify([d.files, d.web, d.games, d.tournaments, d.suggestions, d.comments, isStatic]);
    if (all === lastAll) return;
    lastAll = all;
    files(d.files, d.games, d.web || {});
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
  var loadTimer = 0, lastLoad = 0;
  function load() {
    clearTimeout(loadTimer); lastLoad = Date.now();
    fetchSite().then(function (d) {
      goOnline(d);
      var live = (d.tournaments || []).some(function (t) { return t.bracket && t.status === 'running'; });
      clearTimeout(loadTimer); loadTimer = setTimeout(load, document.hidden ? 60000 : live ? 8000 : 20000);
    }).catch(function () {
      if (online) { clearTimeout(loadTimer); loadTimer = setTimeout(load, 60000); return; }
      offlineDownloads();
      loadStatic();
    });
  }
  // Sans serveur de LAN : contenu publié en ligne. À chaque rafraîchissement, on revérifie d'abord
  // le serveur de la LAN (une erreur passagère au chargement ne doit pas figer la page en lecture seule).
  // retour sur la page (autre fenêtre, jeu en plein écran…) : état relu tout de suite, pas au prochain tour (jusqu'à 60 s)
  document.addEventListener('visibilitychange', function () { if (!document.hidden && online && Date.now() - lastLoad > 3000) load(); });
  // ouverture de l'onglet Tournois : arbre et inscrits relus tout de suite
  document.addEventListener('annoeulan:view', function (e) { if (e.detail === 'view-tournament' && online && Date.now() - lastLoad > 3000) load(); });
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

/* Catalogue : filtres en plus des genres et modes — taille du jeu, et « Sur le serveur » (jeux prêts à télécharger
 * pendant la LAN). Ils s'ajoutent à la recherche et aux tags de la page (les deux doivent correspondre). */
(function () {
  'use strict';
  var GB = 1073741824;
  var SIZES = [['s', 'Moins de 2 Go', function (b) { return b > 0 && b < 2 * GB; }], ['m', '2 à 10 Go', function (b) { return b >= 2 * GB && b <= 10 * GB; }], ['l', 'Plus de 10 Go', function (b) { return b > 10 * GB; }]];
  var css = document.createElement('style');
  css.textContent = '.game-card.al-off{display:none!important}';
  document.head.appendChild(css);
  function sizeOf(card) {
    var f = card.dataset.alFile || '';
    return f.charAt(0) === 'y' ? +f.slice(1) || 0 : parseInt(card.dataset.size, 10) || 0;
  }
  function setup(id) {
    var view = document.getElementById(id), all = view && view.querySelector('.tag-btn[data-tag=""]');
    if (!all) return;
    var bar = all.parentNode, noRes = document.getElementById(id.replace('view-', '') + '-no-result');
    var want = { size: {}, srv: false }, timer = 0;
    var group = function (t) { var s = document.createElement('span'); s.className = 'tag-group'; s.textContent = t; bar.appendChild(s); return s; };
    var button = function (t, on) { var b = document.createElement('button'); b.type = 'button'; b.className = 'tag-btn'; b.textContent = t; b.setAttribute('aria-pressed', 'false'); b.onclick = function () { on(b); apply(); }; bar.appendChild(b); return b; };
    var mark = function (b, v) { b.classList.toggle('active', v); b.setAttribute('aria-pressed', String(v)); };
    group('Taille');
    var sizeBtns = SIZES.map(function (s) { return button(s[1], function (b) { want.size[s[0]] = !want.size[s[0]]; mark(b, want.size[s[0]]); }); });
    var srvGroup = group('Serveur'), srvBtn = button('Sur le serveur', function (b) { want.srv = !want.srv; mark(b, want.srv); });
    srvGroup.hidden = srvBtn.hidden = true;                    // seulement sur le site de la LAN, une fois les fichiers repérés
    function apply() {
      var sz = SIZES.filter(function (s) { return want.size[s[0]]; }), vis = 0, cards = view.querySelectorAll('.game-card');
      var lan = false;
      [].forEach.call(cards, function (c) {
        var f = c.dataset.alFile || '';
        if (f.charAt(0) === 'y' || f === 'n') lan = true;
        var b = sizeOf(c);
        var ok = (!sz.length || sz.some(function (s) { return s[2](b); })) && (!want.srv || f.charAt(0) === 'y');
        c.classList.toggle('al-off', !ok);
        if (ok && c.style.display !== 'none' && !c.classList.contains('al-hidden')) vis++;
      });
      srvGroup.hidden = srvBtn.hidden = !lan;
      if (!lan && want.srv) { want.srv = false; mark(srvBtn, false); }
      if (noRes) noRes.style.display = cards.length && !vis ? 'block' : 'none';
    }
    var later = function () { clearTimeout(timer); timer = setTimeout(apply, 60); };
    all.addEventListener('click', function () { want = { size: {}, srv: false }; sizeBtns.concat(srvBtn).forEach(function (b) { mark(b, false); }); later(); });
    view.addEventListener('click', function (e) { if (e.target.closest && e.target.closest('.tag-btn')) later(); });
    view.addEventListener('input', later);
    new MutationObserver(later).observe(view, { subtree: true, attributes: true, attributeFilter: ['data-al-file'] });   // fichiers repérés sur le serveur
    later();
  }
  setup('view-games');
  setup('view-solo-games');
})();
