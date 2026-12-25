/* Annoeu'LAN — onglet « Vote » : tirage au sort et vote pour choisir le prochain jeu.
 * Mode LAN : partagé entre tous les appareils via vote.php (serveur de la LAN).
 * Mode local : tout se passe sur cet appareil (site hors serveur, ex. GitHub Pages). */
(function () {
  'use strict';
  var root = document.getElementById('view-vote');
  if (!root) return;

  var AL = window.AL;                       // pseudo du site + stockage propre à ce site (js/core.js)
  var LS = 'annoeulan-vote:';
  var $ = function (s, el) { return (el || root).querySelector(s); };
  var esc = function (t) { return String(t).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
  var store = AL ? { get: function (k, d) { return AL.store.get('vote-' + k, d); }, set: function (k, v) { AL.store.set('vote-' + k, v); } } : {
    get: function (k, d) { try { var v = localStorage.getItem(LS + k); return v === null ? d : JSON.parse(v); } catch (e) { return d; } },
    set: function (k, v) { try { localStorage.setItem(LS + k, JSON.stringify(v)); } catch (e) {} }
  };
  var myName = function () { return AL ? AL.me().name : S.name; };

  /* ---------- catalogue : jeux LAN lus dans la page ---------- */
  function maxPlayers(tags) {
    var best = null;
    tags.forEach(function (t) {
      var m = t.match(/(\d+)\s*(?:à|-)\s*(\d+)\s*joueurs?/) || t.match(/(\d+)\s*joueurs?/);
      if (m) best = Math.max(best || 0, parseInt(m[2] || m[1], 10));
    });
    return best;
  }
  var GAMES = [].slice.call(document.querySelectorAll('#view-games .game-card')).map(function (card) {
    var info = card.querySelector('a[href*="fiches/"]');
    var href = info ? info.getAttribute('href') : '';
    var id = href ? href.replace(/^.*\//, '').replace(/\.html$/, '') : (card.dataset.name || '').replace(/[^a-z0-9]+/g, '-');
    var tags = (card.dataset.tags || '').toLowerCase().split(',').map(function (s) { return s.trim(); });
    var banner = card.querySelector('.game-banner');
    var img = banner && (banner.getAttribute('data-bg') ? [0, banner.getAttribute('data-bg')] : (banner.getAttribute('style') || '').match(/url\(['"]?([^'")]+)/));
    var h2 = card.querySelector('h2');
    var meta = card.querySelector('.game-meta');
    var dl = card.querySelector('.btn-download');
    return {
      id: id, name: h2 ? h2.textContent.trim() : id, href: href, img: img ? img[1] : '',
      meta: meta ? meta.textContent.trim() : '', max: parseInt(card.dataset.players, 10) || maxPlayers(tags),
      available: !(dl && dl.classList.contains('disabled')), orig: !(dl && dl.classList.contains('disabled'))
    };
  }).filter(function (g) { return g.id; });
  var byId = {};
  GAMES.forEach(function (g) { byId[g.id] = g; });

  /* ---------- état ---------- */
  var cid = store.get('cid', null);
  if (!cid) { cid = 'c' + Math.random().toString(36).slice(2) + Date.now().toString(36); store.set('cid', cid); }
  var S = {
    mode: 'detect',                 // 'lan' | 'local' | 'detect'
    name: '',
    joined: false,
    server: null,                   // dernière réponse de vote.php
    manualCount: store.get('count', 4),
    useManual: store.get('useManual', false),
    includeUnavailable: store.get('includeUnavail', false),
    picked: store.get('picked', []),       // jeux choisis pour le prochain vote
    local: store.get('local', { session: null, draw: null }),
    error: ''
  };

  function playerCount() {
    if (S.mode === 'lan' && !S.useManual && S.server) return Math.max(1, S.server.online.length);
    return S.manualCount;
  }
  function eligible() {
    var n = playerCount();
    return GAMES.filter(function (g) {
      return (S.includeUnavailable || g.available) && (g.max === null || g.max >= n);
    });
  }
  function shuffle(a) { a = a.slice(); for (var i = a.length - 1; i > 0; i--) { var j = Math.floor(Math.random() * (i + 1)); var t = a[i]; a[i] = a[j]; a[j] = t; } return a; }

  /* ---------- serveur ---------- */
  function api(action, data) {
    if (!AL || AL.online) return Promise.reject(new Error('nojson'));
    var params = action === 'state' ? null : Object.assign({ action: action, cid: cid }, data || {});
    return AL.api('vote.php', params, action === 'state' ? { query: { action: 'state', cid: cid, t: Date.now() } } : null).then(function (d) {
      if (!d || d.api !== 'annoeulan-vote') { if (d && d.error) throw new Error(d.error); throw new Error('nojson'); }
      if (!d.ok) throw new Error(d.error || 'Erreur');
      return d;
    });
  }
  function onServer(d) {
    var had = !!S.server;
    var prevDraw = had && S.server.draw ? S.server.draw.id : null;
    var prevClosed = had && S.server.session && S.server.session.status === 'closed';
    var key = JSON.stringify([d.online, d.session, d.draw, d.admin_only, d.is_admin]);
    var same = had && key === S.key && !S.error;
    S.server = d; S.error = ''; S.key = key;
    S.joined = d.online.some(function (p) { return p.me; });
    if (!same) render();                     // rien n'a changé : pas de nouveau rendu (page fluide)
    if (had && d.draw && d.draw.id !== prevDraw) spin(d.draw.game, '#vt-draw-result');
    if (had && d.session && d.session.status === 'closed' && !prevClosed) celebrate();
  }
  function act(action, data) {
    if (S.mode !== 'lan') return Promise.resolve();
    return api(action, data).then(onServer).catch(function (e) { S.error = e.message === 'nojson' ? 'Serveur de vote injoignable.' : e.message; render(); });
  }
  function detect() {
    if (location.protocol === 'file:') { S.mode = 'local'; render(); return; }
    api('state').then(function (d) {
      S.mode = 'lan';
      S.name = myName();
      if (S.name) api('join', { name: S.name }).then(onServer).catch(function () { onServer(d); }); else onServer(d);
      loop();
    }).catch(function () { S.mode = 'local'; render(); });
  }
  var timer = null;
  function loop() {
    clearTimeout(timer);
    var visible = root.classList.contains('active') && !document.hidden;
    timer = setTimeout(function () {
      var call = S.joined && myName() ? api('join', { name: myName() }) : api('state');
      call.then(onServer).catch(function () { S.error = 'Connexion au serveur de vote perdue… nouvelle tentative.'; render(); }).then(loop);
    }, visible ? 3000 : document.hidden ? 25000 : 10000);   // en veille : assez pour rester « connecté » (40 s)
  }
  // retour sur la page ou ouverture de l'onglet Vote : état relu tout de suite (sinon jusqu'à 10 à 25 s d'attente)
  var lastNow = 0;
  function now() {
    if (S.mode !== 'lan' || document.hidden || !root.classList.contains('active') || Date.now() - lastNow < 1500) return loop();
    lastNow = Date.now(); clearTimeout(timer);
    var call = S.joined && myName() ? api('join', { name: myName() }) : api('state');
    call.then(onServer).catch(function () {}).then(loop);
  }
  document.addEventListener('visibilitychange', now);
  document.addEventListener('annoeulan:view', function (e) { if (e.detail === 'view-vote') now(); });

  /* ---------- actions communes (LAN ou local) ---------- */
  function currentSession() { return S.mode === 'lan' ? (S.server && S.server.session) : S.local.session; }
  function currentDraw() { return S.mode === 'lan' ? (S.server && S.server.draw) : S.local.draw; }
  function saveLocal() { store.set('local', S.local); }

  function doDraw(pool) {
    if (!pool.length) return;
    if (S.mode === 'lan') return act('draw', { games: pool.map(function (g) { return g.id; }) });
    var g = pool[Math.floor(Math.random() * pool.length)];
    S.local.draw = { id: String(Date.now()), game: g.id, pool: pool.length, by: 'cet appareil', at: Date.now() / 1000 };
    saveLocal(); render(); spin(g.id, '#vt-draw-result');
  }
  function startVote(ids) {
    if (ids.length < 2) return;
    if (S.mode === 'lan') return act('start_vote', { games: ids });
    S.local.session = { id: String(Date.now()), status: 'open', games: ids, ballots: [], by: 'cet appareil', winner: null, tie: false };
    saveLocal(); render();
  }
  function castVote(id) {
    if (S.mode === 'lan') return act('vote', { game: id });
    var s = S.local.session; if (!s || s.status !== 'open') return;
    s.ballots.push(id); saveLocal();
    S.flash = 'Vote n° ' + s.ballots.length + ' enregistré. Passe l’appareil à la personne suivante.';
    render();
  }
  function closeVote() {
    if (S.mode === 'lan') return act('close_vote');
    var s = S.local.session; if (!s || s.status !== 'open') return;
    var count = {}; s.ballots.forEach(function (g) { count[g] = (count[g] || 0) + 1; });
    var max = Math.max.apply(null, [0].concat(Object.keys(count).map(function (k) { return count[k]; })));
    var best = max ? Object.keys(count).filter(function (k) { return count[k] === max; }) : s.games.slice();
    s.winner = best[Math.floor(Math.random() * best.length)]; s.tie = best.length > 1; s.status = 'closed';
    saveLocal(); render(); celebrate();
  }
  function reset() {
    if (S.mode === 'lan') return act('reset');
    S.local = { session: null, draw: null }; saveLocal(); render();
  }
  function tallyOf(s) {
    if (s.tally) return s.tally;
    var t = {}; s.games.forEach(function (g) { t[g] = 0; }); (s.ballots || []).forEach(function (g) { if (g in t) t[g]++; }); return t;
  }

  /* ---------- effets ---------- */
  function spin(finalId, sel) {
    var box = $(sel); if (!box) return;
    var pool = eligible(); if (pool.length < 2) pool = GAMES;
    var name = box.querySelector('.vt-spin-name'); if (!name) return;
    box.classList.add('spinning');
    var steps = 18, i = 0;
    (function tick() {
      if (i < steps) { name.textContent = pool[Math.floor(Math.random() * pool.length)].name; i++; setTimeout(tick, 45 + i * i * 1.6); }
      else { box.classList.remove('spinning'); render(); }
    })();
  }
  function celebrate() {
    var w = $('.vt-winner'); if (!w) return;
    w.classList.remove('pop'); void w.offsetWidth; w.classList.add('pop');
  }

  /* ---------- rendu ---------- */
  function gameTile(g, extra) {
    return '<div class="vt-tile' + (extra && extra.cls ? ' ' + extra.cls : '') + '" data-id="' + esc(g.id) + '">' +
      '<div class="vt-tile-img"' + (g.img ? ' style="background-image:url(\'' + esc(g.img) + '\')"' : '') + '></div>' +
      '<div class="vt-tile-body"><strong>' + esc(g.name) + '</strong><small>' + esc(g.meta) +
      (g.max ? ' · jusqu’à ' + g.max + ' joueurs' : '') + '</small>' + (extra && extra.html ? extra.html : '') + '</div></div>';
  }
  function resultCard(g, label, sub) {
    if (!g) return '';
    return '<div class="vt-winner">' + (g.img ? '<div class="vt-winner-img" style="background-image:url(\'' + esc(g.img) + '\')"></div>' : '') +
      '<div class="vt-winner-body"><span class="vt-eyebrow">' + esc(label) + '</span><h3>' + esc(g.name) + '</h3><p>' + esc(sub) + '</p>' +
      (g.href ? '<a class="vt-btn vt-btn-ghost" href="' + esc(g.href) + '">Voir la fiche du jeu</a>' : '') + '</div></div>';
  }

  var lastHtml = '';
  function render() {
    if (root.querySelector('.spinning')) return;
    var n = playerCount(), pool = eligible(), s = currentSession(), d = currentDraw();
    var lan = S.mode === 'lan', online = lan && S.server ? S.server.online : [];
    var h = '';

    /* bandeau de mode */
    h += '<div class="vt-mode ' + (lan ? 'is-lan' : 'is-local') + '"><span class="vt-dot"></span><div>' +
      (S.mode === 'detect' ? '<strong>Connexion au serveur de vote…</strong>' :
        lan ? '<strong>Mode LAN — partagé en direct</strong><small>Tous les appareils connectés au site de la LAN voient le même tirage et le même vote.</small>' :
          '<strong>Mode un seul appareil</strong><small>Le serveur de vote de la LAN n’est pas joignable ici : le tirage et le vote se font sur cet appareil (on se le passe pour voter).</small>') +
      '</div></div>';
    if (S.error) h += '<p class="vt-alert">' + esc(S.error) + '</p>';

    /* joueurs */
    h += '<section class="vt-card"><header class="vt-card-head"><h3>Joueurs présents</h3><span class="vt-count">' + (lan && !S.useManual ? online.length : n) + '</span></header><div class="vt-card-body">';
    if (lan) {
      h += '<form class="vt-join" autocomplete="off">' + (myName() ? '<span class="vt-muted">Pseudo : <strong>' + esc(myName()) + '</strong></span>' : '') +
        '<button class="vt-btn" type="submit">' + (S.joined ? 'Changer de pseudo' : myName() ? 'Je suis là' : 'Choisir mon pseudo') + '</button>' +
        (S.joined ? '<button class="vt-btn vt-btn-ghost" type="button" data-act="leave">Je pars</button>' : '') + '</form>';
      h += '<div class="vt-people">' + (online.length ? online.map(function (p) {
        return '<span class="vt-person' + (p.me ? ' me' : '') + '"><i>' + esc(p.name.charAt(0).toUpperCase()) + '</i>' + esc(p.name) + (p.me ? ' (toi)' : '') + '</span>';
      }).join('') : '<p class="vt-muted">Personne pour l’instant : entre ton pseudo pour apparaître.</p>') + '</div>';
      h += '<label class="vt-check"><input type="checkbox" data-opt="manual"' + (S.useManual ? ' checked' : '') + '> Indiquer le nombre de joueurs à la main</label>';
    }
    if (!lan || S.useManual) {
      h += '<div class="vt-stepper"><button class="vt-step" data-step="-1" aria-label="Un joueur de moins">−</button><output>' + S.manualCount +
        ' joueur' + (S.manualCount > 1 ? 's' : '') + '</output><button class="vt-step" data-step="1" aria-label="Un joueur de plus">+</button></div>';
    }
    h += '<label class="vt-check"><input type="checkbox" data-opt="unavail"' + (S.includeUnavailable ? ' checked' : '') + '> Inclure les jeux absents du serveur, indisponibles ou à venir</label>';
    h += '<p class="vt-muted"><strong>' + pool.length + ' jeu' + (pool.length > 1 ? 'x' : '') + '</strong> du catalogue se jouent à ' + n + ' joueur' + (n > 1 ? 's' : '') + '.</p>';
    h += '</div></section>';

    /* tirage */
    var dg = d && byId[d.game];
    h += '<section class="vt-card"><header class="vt-card-head"><h3>Tirage au sort</h3></header><div class="vt-card-body">' +
      '<p class="vt-muted">Un jeu au hasard parmi les ' + pool.length + ' jeux compatibles.</p>' +
      '<div class="vt-actions"><button class="vt-btn vt-btn-big" data-act="draw"' + (pool.length ? '' : ' disabled') + '>🎲 Tirer un jeu au hasard</button>' +
      '<button class="vt-btn vt-btn-ghost" data-act="draw-vote"' + (pool.length >= 3 ? '' : ' disabled') + '>Tirer 3 jeux et les soumettre au vote</button></div>' +
      '<div id="vt-draw-result" class="vt-spin"><span class="vt-spin-name"></span>' +
      (dg ? resultCard(dg, 'Le hasard a choisi', 'Tiré parmi ' + d.pool + ' jeux' + (lan ? ' par ' + d.by : '') + '.') : '') + '</div></div></section>';

    /* vote */
    h += '<section class="vt-card vt-card-wide"><header class="vt-card-head"><h3>Vote</h3>' +
      (s ? '<span class="vt-pill ' + (s.status === 'open' ? 'open' : 'closed') + '">' + (s.status === 'open' ? 'En cours' : 'Terminé') + '</span>' : '') + '</header><div class="vt-card-body">';
    if (!s) {
      var picked = S.picked.filter(function (id) { return byId[id]; });
      h += '<p class="vt-muted">Choisis les jeux à proposer (2 minimum), puis lance le vote. Chacun vote depuis ' + (lan ? 'son appareil' : 'cet appareil, à tour de rôle') + '.</p>' +
        '<div class="vt-actions"><button class="vt-btn vt-btn-ghost" data-act="pick-random" data-n="3">3 jeux au hasard</button>' +
        '<button class="vt-btn vt-btn-ghost" data-act="pick-random" data-n="5">5 jeux au hasard</button>' +
        '<button class="vt-btn vt-btn-ghost" data-act="pick-clear"' + (picked.length ? '' : ' disabled') + '>Tout décocher</button></div>' +
        '<div class="vt-picker">' + pool.map(function (g) {
          var on = picked.indexOf(g.id) >= 0;
          return '<button class="vt-pick' + (on ? ' on' : '') + '" data-pick="' + esc(g.id) + '" aria-pressed="' + on + '">' + esc(g.name) + (g.max ? '<small>' + g.max + ' j.</small>' : '') + '</button>';
        }).join('') + '</div>' +
        '<div class="vt-actions vt-sticky"><button class="vt-btn vt-btn-big" data-act="start"' + (picked.length >= 2 ? '' : ' disabled') + '>Lancer le vote (' + picked.length + ' jeu' + (picked.length > 1 ? 'x' : '') + ')</button></div>';
    } else {
      var tally = tallyOf(s), total = Object.keys(tally).reduce(function (a, k) { return a + tally[k]; }, 0);
      var max = Math.max.apply(null, [0].concat(Object.keys(tally).map(function (k) { return tally[k]; })));
      var showCounts = lan || s.status === 'closed';
      if (s.status === 'closed') {
        var w = byId[s.winner];
        h += resultCard(w, s.tie ? 'Égalité départagée au hasard' : 'Le jeu choisi', total + ' vote' + (total > 1 ? 's' : '') + ' au total.');
      } else {
        h += '<p class="vt-muted">' + (lan ? (s.voters || 0) + ' vote' + ((s.voters || 0) > 1 ? 's' : '') + ' sur ' + online.length + ' joueur' + (online.length > 1 ? 's' : '') + ' connecté' + (online.length > 1 ? 's' : '') + '. Tu peux changer ton vote tant que le vote est ouvert.'
          : (s.ballots.length) + ' vote' + (s.ballots.length > 1 ? 's' : '') + ' enregistré' + (s.ballots.length > 1 ? 's' : '') + '. Les résultats restent cachés jusqu’à la fin.') + '</p>';
        if (S.flash) { h += '<p class="vt-flash">' + esc(S.flash) + '</p>'; }
      }
      h += '<div class="vt-tiles">' + s.games.map(function (id) {
        var g = byId[id] || { id: id, name: id, meta: '', img: '' }, c = tally[id] || 0, pct = total ? Math.round(c * 100 / total) : 0;
        var mine = lan && s.my_vote === id, win = s.status === 'closed' && s.winner === id;
        var extra = '';
        if (showCounts) extra += '<div class="vt-bar"><span style="width:' + pct + '%"></span></div><em>' + c + ' vote' + (c > 1 ? 's' : '') + ' · ' + pct + '%</em>';
        if (s.status === 'open') extra += '<button class="vt-btn' + (mine ? '' : ' vt-btn-ghost') + '" data-vote="' + esc(id) + '"' + (lan && !S.joined ? ' disabled title="Entre ton pseudo pour voter"' : '') + '>' + (mine ? '✓ Ton vote' : 'Voter') + '</button>';
        return gameTile(g, { cls: (mine ? 'mine' : '') + (win ? ' win' : '') + (showCounts && c === max && c > 0 ? ' lead' : ''), html: extra });
      }).join('') + '</div>';
      if (lan && !S.joined && s.status === 'open') h += '<p class="vt-alert">Entre ton pseudo dans « Joueurs présents » pour voter.</p>';
      h += '<div class="vt-actions">' + (s.status === 'open' ? '<button class="vt-btn vt-btn-big" data-act="close">Clore le vote et voir le résultat</button>' : '<button class="vt-btn vt-btn-big" data-act="reset">Nouveau vote</button>') +
        (s.status === 'open' ? '<button class="vt-btn vt-btn-ghost" data-act="reset">Annuler le vote</button>' : '') + '</div>' +
        (lan && s.by ? '<p class="vt-muted vt-small">Vote lancé par ' + esc(s.by) + (s.closed_by ? ', clos par ' + esc(s.closed_by) : '') + '.</p>' : '');
    }
    h += '</div></section>';

    if (lan && S.server && S.server.admin_only && !S.server.is_admin) {   // option du panneau : seul l'organisateur pilote
      h = h.replace(/(<button[^>]*data-act="(?:draw|draw-vote|start|close|reset)")/g, '$1 disabled title="Réservé à l’organisateur"');
      h = h.replace('<section class="vt-card">', '<p class="vt-flash vt-orga">Tirages et votes sont lancés par l’organisateur. Tu peux voter dès qu’un vote est ouvert.</p><section class="vt-card">');
    }
    var box = $('.vt-root');
    if (h !== lastHtml) {                       // on ne touche au DOM que si quelque chose a changé
      var keepFocus = document.activeElement && document.activeElement.name === 'pseudo' && root.contains(document.activeElement);
      var typed = keepFocus ? document.activeElement.value : null;
      var y = window.scrollY;
      box.innerHTML = h;
      lastHtml = h;
      if (keepFocus) { var i = $('.vt-input'); i.value = typed; i.focus(); i.setSelectionRange(typed.length, typed.length); }
      if (Math.abs(window.scrollY - y) > 2) window.scrollTo(0, y);
    }
    var badge = document.querySelector('.nav-links a[data-view="view-vote"] .poll-nav-badge');
    if (badge) { badge.textContent = s && s.status === 'open' ? '!' : (lan ? online.length : ''); badge.style.display = badge.textContent ? '' : 'none'; }
  }

  /* ---------- évènements ---------- */
  root.addEventListener('click', function (e) {
    var b = e.target.closest('button'); if (!b || b.disabled) return;
    if (b.dataset.step) { S.manualCount = Math.min(64, Math.max(1, S.manualCount + parseInt(b.dataset.step, 10))); store.set('count', S.manualCount); render(); return; }
    if (b.dataset.pick) {
      var id = b.dataset.pick, i = S.picked.indexOf(id);
      if (i >= 0) S.picked.splice(i, 1); else if (S.picked.length < 30) S.picked.push(id);
      store.set('picked', S.picked); render(); return;
    }
    if (b.dataset.vote) { S.flash = ''; castVote(b.dataset.vote); return; }
    switch (b.dataset.act) {
      case 'draw': doDraw(eligible()); break;
      case 'draw-vote': startVote(shuffle(eligible()).slice(0, 3).map(function (g) { return g.id; })); break;
      case 'pick-random': S.picked = shuffle(eligible()).slice(0, parseInt(b.dataset.n, 10)).map(function (g) { return g.id; }); store.set('picked', S.picked); render(); break;
      case 'pick-clear': S.picked = []; store.set('picked', S.picked); render(); break;
      case 'start': startVote(S.picked.filter(function (id) { return byId[id]; })); break;
      case 'close': if (confirm('Clore le vote maintenant ?')) closeVote(); break;
      case 'reset': if (!currentSession() || currentSession().status === 'closed' || confirm('Annuler le vote en cours ?')) { S.flash = ''; reset(); } break;
      case 'leave': S.joined = false; act('leave'); break;
    }
  });
  root.addEventListener('submit', function (e) {
    e.preventDefault();
    if (!AL) return;
    (S.joined ? AL.askName() : AL.ensureName('Pour apparaître dans les joueurs présents,')).then(function (v) { if (v) { S.name = v; act('join', { name: v }); } });
  });
  root.addEventListener('change', function (e) {
    var o = e.target.dataset.opt;
    if (o === 'manual') { S.useManual = e.target.checked; store.set('useManual', S.useManual); }
    if (o === 'unavail') { S.includeUnavailable = e.target.checked; store.set('includeUnavail', S.includeUnavailable); }
    render();
  });
  document.querySelectorAll('.nav-links a[data-view="view-vote"]').forEach(function (a) {
    a.addEventListener('click', function () { setTimeout(function () { render(); if (S.mode === 'lan') loop(); }, 0); });
  });

  // jeux réellement présents sur le serveur (détection du panneau) : le vote et le tirage ne proposent qu'eux par défaut
  document.addEventListener('annoeulan:site', function (e) {
    var d = e.detail || {}, f = d.files, over = d.games || {}, web = d.web || {};
    if (!f || typeof f !== 'object') return;
    var changed = false;
    GAMES.forEach(function (g) {
      var st = over[g.id] && over[g.id].status, av = !!(f[g.id] || web[g.id]) && st !== 'soon' && st !== 'off' && st !== 'hidden';
      if (g.available !== av) { g.available = av; changed = true; }
    });
    if (changed) render();
  });
  if (AL) AL.onMe(function (st) { if (S.mode === 'lan' && st.name && st.name !== S.name) { S.name = st.name; if (S.joined) act('join', { name: st.name }); else render(); } });

  render();
  detect();
})();
