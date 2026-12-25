/*
 * Annoeu'LAN — chat de la LAN.
 * Bulle flottante + panneau sur toutes les pages, ou page entière (chat.html, à superposer au jeu).
 * Salons, réponses, réactions, mentions @pseudo, « Qui joue ? » (invitation à une partie), modification et
 * suppression de ses messages, signalement, indicateur « écrit… », son de notification, messages épinglés.
 * Le pseudo est celui du site (js/core.js + api/pseudo.php). Sans serveur (site en ligne) : démo locale.
 */
(function () {
  'use strict';
  var AL = window.AL;
  if (!AL || document.querySelector('.ch-panel')) return;
  var PAGE = document.documentElement.classList.contains('al-chat-page');           // chat.html
  var DEMO = AL.online && location.protocol !== 'file:';
  var esc = AL.esc, fold = AL.fold, hue = AL.hue, store = AL.store;

  var ICON = (function () {
    var p = {
      chat: '<path d="M21 12a8 8 0 0 1-11.6 7.1L4 20.5l1.4-4.6A8 8 0 1 1 21 12z"/><path d="M8.5 11h7M8.5 14.5h4.5"/>',
      send: '<path d="M4 12 20 4l-5 16-3-7z"/><path d="m12 13 8-9"/>',
      close: '<path d="M6 6l12 12M18 6 6 18"/>',
      smile: '<circle cx="12" cy="12" r="9"/><path d="M8.5 14.5a4.5 4.5 0 0 0 7 0"/><path d="M9 9.5h.01M15 9.5h.01" stroke-width="3"/>',
      bell: '<path d="M6 16V11a6 6 0 0 1 12 0v5l1.5 2h-15z"/><path d="M10 20.5a2 2 0 0 0 4 0"/>',
      bellOff: '<path d="M6 16V11a6 6 0 0 1 9.3-5"/><path d="M18 11v5l1.5 2H8"/><path d="M10 20.5a2 2 0 0 0 4 0"/><path d="M4 4l16 16"/>',
      users: '<circle cx="9" cy="8" r="3.2"/><path d="M3 19c.6-3.2 3-5 6-5s5.4 1.8 6 5"/><path d="M16 4.8a3.2 3.2 0 0 1 0 6.4M17.5 14.3c1.8.6 3 2.2 3.5 4.7"/>',
      pop: '<rect x="3" y="5" width="18" height="14" rx="2"/><rect x="12" y="11" width="7" height="6" rx="1" fill="currentColor" stroke="none"/>',
      reply: '<path d="M9 7 4 12l5 5"/><path d="M4 12h10a6 6 0 0 1 6 6v1"/>',
      edit: '<path d="M4 20h4L19 9l-4-4L4 16z"/>',
      trash: '<path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/>',
      flag: '<path d="M5 21V4M5 4h11l-2 4 2 4H5"/>',
      react: '<circle cx="11" cy="12" r="8"/><path d="M7.5 14a4 4 0 0 0 7 0M8.5 9.5h.01M13.5 9.5h.01"/><path d="M19 3v5M16.5 5.5h5"/>',
      game: '<rect x="2.5" y="7" width="19" height="11" rx="5"/><path d="M7.5 10.5v4M5.5 12.5h4"/><circle cx="15.5" cy="11.5" r="1"/><circle cx="18" cy="13.5" r="1"/>',
      pin: '<path d="M9 4h6l-1 6 3 3H7l3-3z"/><path d="M12 13v7"/>',
      hash: '<path d="M5 9h14M5 15h14M10 4 8 20M16 4l-2 16"/>',
      lock: '<rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/>'
    };
    var o = {};
    Object.keys(p).forEach(function (k) { o[k] = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + p[k] + '</svg>'; });
    return o;
  })();

  /* ---------- emojis ---------- */
  var EMOJI = [
    ['Smileys', '😀 😄 😆 😂 🤣 😅 😊 😉 😍 🥰 😘 😎 🤩 🥳 😏 🤔 🤨 😐 🙄 😴 😮 😱 🥺 😢 😭 😤 😡 🤬 🤯 😈 💀 🤡 👻 🤖 👽 🙈'],
    ['Réactions', '👍 👎 👌 ✌️ 🤞 🤝 👏 🙌 🙏 💪 👀 🫡 ❤️ 🔥 💯 ✨ ⭐ 💥 ⚡ 🎉 🎊 🏆 🥇 👑 ✅ ❌ ⚠️ ❓ ❗ 💤'],
    ['Jeu', '🎮 🕹️ 🖥️ 💻 ⌨️ 🖱️ 🎧 🎯 🔫 💣 🗡️ ⚔️ 🛡️ 🏹 🧨 🚀 🏎️ 🚗 ⚽ 🏀 🎲 ♟️ 🧩 🐔 🐐 🦆 💾 📡 🔌 🐛'],
    ['Pause', '🍕 🍔 🍟 🌭 🥪 🌮 🍿 🍩 🍪 🍫 🍬 ☕ 🥤 🧃 🍺 🍻 💧 🛌 🚽 ⏰ ⏳ 🔜 👋 🌙']
  ].map(function (c) { return [c[0], c[1].split(' ')]; });
  var SHORT = { ':)': '🙂', ':-)': '🙂', ':D': '😄', ':-D': '😄', 'xD': '😆', 'XD': '😆', ';)': '😉', ';-)': '😉', ':P': '😛', ':p': '😛', ':(': '🙁', ':-(': '🙁', ":'(": '😢', ':o': '😮', ':O': '😮', '<3': '❤️', ':|': '😐', 'B)': '😎', '^^': '😊' };
  var shortcuts = function (t) { return t.split(/(\s+)/).map(function (w) { return Object.prototype.hasOwnProperty.call(SHORT, w) ? SHORT[w] : w; }).join(''); };
  var onlyEmoji = (function () { try { var r = new RegExp('^(?:\\p{Extended_Pictographic}|\\p{Emoji_Modifier}|\\u200d|\\ufe0f|\\s)+$', 'u'); return function (t) { return !!t && r.test(t) && Array.from(t.replace(/\s|\u200d|\ufe0f/g, '')).length <= 6; }; } catch (e) { return function () { return false; }; } })();
  var recent = function () { var r = store.get('chat-emojis', []); return Array.isArray(r) ? r.slice(0, 16) : []; };
  function pushRecent(e) { var r = recent().filter(function (x) { return x !== e; }); r.unshift(e); store.set('chat-emojis', r.slice(0, 16)); }

  /* ---------- son (Web Audio : aucun fichier, fonctionne sans Internet) ---------- */
  var AC = window.AudioContext || window.webkitAudioContext, actx = null, lastDing = 0;
  var soundOn = function () { return store.get('chat-sound', true) !== false; };
  function unlock() { if (!AC) return; try { if (!actx) actx = new AC(); if (actx.state === 'suspended') actx.resume(); } catch (e) {} }
  ['pointerdown', 'keydown', 'touchstart'].forEach(function (ev) { document.addEventListener(ev, unlock, { passive: true, capture: true }); });
  function ding(kind) {
    if (!soundOn() || !actx || actx.state !== 'running') return;
    var now = Date.now();
    if (now - lastDing < 1200) return;
    lastDing = now;
    var notes = kind === 'mention' ? [784, 988, 1319] : kind === 'org' ? [659, 880] : kind === 'test' ? [988, 1319] : [880, 1175];
    var t0 = actx.currentTime + 0.01, master = actx.createGain();
    master.gain.value = kind === 'mention' ? 0.22 : 0.15;
    master.connect(actx.destination);
    notes.forEach(function (f, i) {
      var o = actx.createOscillator(), g = actx.createGain(), t = t0 + i * 0.09;
      o.type = 'sine'; o.frequency.value = f;
      g.gain.setValueAtTime(0, t); g.gain.linearRampToValueAtTime(1, t + 0.015); g.gain.exponentialRampToValueAtTime(0.001, t + 0.32);
      o.connect(g); g.connect(master); o.start(t); o.stop(t + 0.34);
    });
  }

  /* ---------- état ---------- */
  var S = {
    up: false, open: PAGE, ch: store.get('chat-ch', 'general'), rev: null, prev: null, msgs: [], channels: [], pinned: null, on: true, slow: 0,
    reactions: ['👍', '😂', '🔥', '❤️', '😮', '😢', '🎮', '👀', '💀', '🏆'], editSeconds: 900, max: 500,
    me: { name: '', muted: 0, banned: 0, reason: '' }, presence: { online: [], typing: [] },
    seen: store.get('chat-seen', {}) || {}, reply: null, edit: 0, typing: 0, typingSent: 0, busy: false, timer: 0, fails: 0, games: null, drawer: ''
  };
  if (typeof S.seen !== 'object') S.seen = {};

  /* ---------- interface ---------- */
  var fab = null;
  if (!PAGE) {
    fab = document.createElement('button');
    fab.type = 'button'; fab.className = 'ch-fab'; fab.hidden = true;
    fab.setAttribute('aria-controls', 'ch-panel'); fab.setAttribute('aria-expanded', 'false'); fab.setAttribute('aria-label', 'Ouvrir le chat');
    fab.innerHTML = ICON.chat + '<span class="ch-fab-label">Chat</span><b class="ch-badge" hidden></b>';
  }
  var panel = document.createElement('section');
  panel.className = 'ch-panel' + (PAGE ? ' ch-page' : ''); panel.id = 'ch-panel'; panel.hidden = !PAGE;
  panel.setAttribute('role', PAGE ? 'main' : 'dialog'); panel.setAttribute('aria-label', 'Chat de la LAN');
  panel.innerHTML =
    '<header class="ch-head"><div class="ch-title">' + ICON.chat + '<div><strong>Chat de la LAN</strong><button type="button" class="ch-online" data-drawer="users"></button></div></div>' +
    '<div class="ch-tools">' +
      '<button type="button" class="ch-ico" data-drawer="users" aria-label="Joueurs en ligne" title="Joueurs en ligne">' + ICON.users + '</button>' +
      '<button type="button" class="ch-ico ch-sound"></button>' +
      '<button type="button" class="ch-ico" data-drawer="overlay" aria-label="Superposer le chat au jeu" title="Superposer au jeu">' + ICON.pop + '</button>' +
      (PAGE ? '' : '<button type="button" class="ch-ico ch-x" aria-label="Fermer le chat" title="Fermer (Échap)">' + ICON.close + '</button>') +
    '</div></header>' +
    '<nav class="ch-tabs" aria-label="Salons"></nav>' +
    '<div class="ch-pinned" hidden></div>' +
    '<div class="ch-body"><div class="ch-list" role="log" aria-live="polite" aria-relevant="additions"></div>' +
    '<button type="button" class="ch-jump" hidden>Nouveaux messages ↓</button>' +
    '<div class="ch-drawer" hidden></div></div>' +
    '<p class="ch-typing" aria-live="polite"></p>' +
    '<footer class="ch-foot"></footer>';
  (PAGE ? (document.querySelector('main') || document.body) : document.body).appendChild(panel);
  if (fab) document.body.appendChild(fab);
  var $ = function (s) { return panel.querySelector(s); };
  var list = $('.ch-list'), foot = $('.ch-foot'), jump = $('.ch-jump'), tabs = $('.ch-tabs'), pinnedEl = $('.ch-pinned'),
    drawer = $('.ch-drawer'), typingEl = $('.ch-typing'), onlineEl = $('.ch-online'), soundBtn = $('.ch-sound'), badge = fab && fab.querySelector('.ch-badge');

  // Téléphone : onglet « Chat » dans la barre du bas (mobile-nav.js)
  var navBtn = null, navBadge = null;
  function addNav() {
    var bar = document.querySelector('.mnav');
    if (PAGE || !bar || navBtn) return;
    navBtn = document.createElement('button');
    navBtn.type = 'button'; navBtn.className = 'mnav-chat';
    navBtn.setAttribute('aria-controls', 'ch-panel'); navBtn.setAttribute('aria-expanded', 'false');
    navBtn.innerHTML = ICON.chat.replace('stroke-width="2"', 'stroke-width="1.9"') + '<span>Chat</span><b class="mnav-badge" hidden></b>';
    bar.insertBefore(navBtn, bar.querySelector('.mnav-more'));
    navBadge = navBtn.querySelector('.mnav-badge');
    navBtn.addEventListener('click', function () {
      var sheet = document.querySelector('.mnav-sheet.open');
      if (sheet) { sheet.classList.remove('open'); var mb = document.querySelector('.mnav-more'); if (mb) mb.setAttribute('aria-expanded', 'false'); }
      setOpen(!S.open);
    });
    document.documentElement.classList.add('has-chat-nav');
  }
  function syncSound() {
    var on = soundOn();
    soundBtn.innerHTML = on ? ICON.bell : ICON.bellOff;
    soundBtn.setAttribute('aria-pressed', String(on));
    soundBtn.setAttribute('aria-label', on ? 'Son des notifications activé (cliquer pour couper)' : 'Son des notifications coupé (cliquer pour activer)');
    soundBtn.title = on ? 'Son activé' : 'Son coupé';
    soundBtn.classList.toggle('off', !on);
  }
  syncSound();
  soundBtn.addEventListener('click', function () { store.set('chat-sound', !soundOn()); syncSound(); unlock(); lastDing = 0; ding('test'); });

  /* ---------- outils ---------- */
  var hhmm = function (t) { var d = new Date(t * 1000); return ('0' + d.getHours()).slice(-2) + ':' + ('0' + d.getMinutes()).slice(-2); };
  var myName = function () { return S.me.name || ''; };
  var mentionsMe = function (t) { var n = fold(myName()); return !!n && fold(t).indexOf('@' + n) >= 0; };
  function linkify(t) {
    var h = esc(t).replace(/\bhttps?:\/\/[^\s<]+[^\s<.,;:!?)»"'&]/g, function (u) { return '<a href="' + u + '" target="_blank" rel="noopener noreferrer">' + u + '</a>'; });
    var names = S.presence.online.concat(myName() ? [myName()] : []).sort(function (a, b) { return b.length - a.length; });
    return h.replace(/(^|\s)@([^\s@<]{1,20}(?: [^\s@<]{1,20})?)/g, function (m, sp, who) {
      var hit = null, fw = fold(who);
      names.some(function (n) { if (fw.indexOf(fold(esc(n))) === 0) { hit = n; return true; } return false; });
      if (!hit) { var w = who.split(' ')[0]; return sp + '<mark class="ch-at">@' + w + '</mark>' + who.slice(w.length); }
      var len = esc(hit).length;
      return sp + '<mark class="ch-at' + (fold(hit) === fold(myName()) ? ' me' : '') + '">@' + who.slice(0, len) + '</mark>' + who.slice(len);
    });
  }
  function nearBottom() { return list.scrollHeight - list.scrollTop - list.clientHeight < 90; }
  function canModify(m) { return m.mine && Date.now() / 1000 - m.at < S.editSeconds; }
  function chan(id) { for (var i = 0; i < S.channels.length; i++) if (S.channels[i].id === id) return S.channels[i]; return null; }
  function err(t) { var e = foot.querySelector('.ch-err'); if (e) e.textContent = t || ''; }

  /* ---------- rendu ---------- */
  function renderTabs() {
    tabs.innerHTML = S.channels.map(function (c) {
      var unread = c.id !== S.ch && c.last > (+S.seen[c.id] || 0);
      return '<button type="button" data-ch="' + esc(c.id) + '" class="' + (c.id === S.ch ? 'on' : '') + (unread ? ' new' : '') + '" title="' + esc(c.desc || '') + '"' + (c.id === S.ch ? ' aria-current="true"' : '') + '>' +
        (c.org ? ICON.lock : ICON.hash) + '<span>' + esc(c.name) + '</span>' + (unread ? '<i aria-label="nouveaux messages"></i>' : '') + '</button>';
    }).join('');
    tabs.hidden = S.channels.length < 2;
  }
  function renderPinned() {
    var p = S.pinned;
    pinnedEl.hidden = !p;
    if (p) pinnedEl.innerHTML = ICON.pin + '<div><b>' + esc(p.name) + '</b> ' + linkify(p.text || (p.inv ? 'Partie de ' + p.inv.title : '')) + '</div>';
  }
  function invCard(m) {
    var i = m.inv, full = i.max > 0 && i.joined.length >= i.max;
    return '<div class="ch-inv"><div class="ch-inv-h">' + ICON.game + '<div><small>Qui joue ?</small><b>' + esc(i.title) + '</b></div><span class="ch-inv-n">' + i.joined.length + (i.max ? ' / ' + i.max : '') + ' joueur' + (i.joined.length > 1 ? 's' : '') + '</span></div>' +
      (m.text ? '<p>' + linkify(m.text) + '</p>' : '') +
      '<div class="ch-inv-who">' + i.joined.map(function (n) { return '<span style="--h:' + hue(n) + '">' + esc(n) + '</span>'; }).join('') + '</div>' +
      '<div class="ch-inv-a"><button type="button" class="ch-btn' + (i.in ? ' ghost' : '') + '" data-join="' + m.id + '"' + (!i.in && full ? ' disabled' : '') + '>' + (i.in ? 'Je ne joue plus' : full ? 'Complet' : 'Je joue !') + '</button>' +
      '<a href="' + esc(AL.root + 'fiches/' + i.game + '.html') + '"' + (PAGE ? ' target="_blank"' : '') + '>Fiche du jeu</a></div></div>';
  }
  function render(stick) {
    var html = '', prev = null, me = myName();
    if (!S.msgs.length) html = '<p class="ch-empty">' + (chan(S.ch) && chan(S.ch).org ? 'Les annonces de l’organisation s’afficheront ici.' : 'Aucun message pour l’instant.<br>Dis bonjour à tout le monde !') + '</p>';
    S.msgs.forEach(function (m) {
      var day = new Date(m.at * 1000).toDateString();
      if (!prev || new Date(prev.at * 1000).toDateString() !== day) html += '<p class="ch-day"><span>' + new Date(m.at * 1000).toLocaleDateString('fr-FR', { weekday: 'long', day: 'numeric', month: 'long' }) + '</span></p>';
      var grouped = prev && prev.name === m.name && prev.org === m.org && !m.re && !m.inv && !prev.inv && m.at - prev.at < 300 && new Date(prev.at * 1000).toDateString() === day;
      var cls = 'ch-msg' + (m.mine ? ' mine' : '') + (m.org ? ' org' : '') + (grouped ? ' cont' : '') + (!m.mine && mentionsMe(m.text) ? ' ping' : '') + (S.edit === m.id ? ' editing' : '');
      var acts = '<div class="ch-acts" role="toolbar" aria-label="Actions sur le message">' +
        (S.on && !(chan(S.ch) || {}).org ? '<button type="button" data-act="reply" aria-label="Répondre" title="Répondre">' + ICON.reply + '</button><button type="button" data-act="react" aria-label="Réagir" title="Réagir">' + ICON.react + '</button>' : '') +
        (canModify(m) ? '<button type="button" data-act="edit" aria-label="Modifier" title="Modifier">' + ICON.edit + '</button><button type="button" data-act="del" aria-label="Supprimer" title="Supprimer">' + ICON.trash + '</button>' : '') +
        (!m.mine && !m.org && me ? '<button type="button" data-act="report" aria-label="Signaler à l’organisation" title="Signaler">' + ICON.flag + '</button>' : '') + '</div>';
      html += '<article class="' + cls + '" data-id="' + m.id + '" style="--h:' + (m.org ? 45 : hue(m.name)) + '">' +
        (grouped ? '' : '<i class="ch-av" aria-hidden="true">' + esc(Array.from(m.name)[0] || '?').toUpperCase() + '</i>') +
        '<div class="ch-bub">' +
        (grouped ? '' : '<div class="ch-meta"><b>' + esc(m.name) + '</b>' + (m.org ? '<span class="ch-tag">Orga</span>' : '') + '<time datetime="' + new Date(m.at * 1000).toISOString() + '">' + hhmm(m.at) + '</time></div>') +
        (m.re ? '<button type="button" class="ch-quote" data-goto="' + m.re.id + '"><b>' + esc(m.re.name) + '</b> ' + esc(m.re.t) + '</button>' : '') +
        (m.inv ? invCard(m) : '<p' + (onlyEmoji(m.text) ? ' class="big"' : '') + '>' + linkify(m.text) + (m.ed ? ' <small class="ch-ed">(modifié)</small>' : '') + '</p>') +
        (m.rx && m.rx.length ? '<div class="ch-rx">' + m.rx.map(function (r) { return '<button type="button" data-rx="' + esc(r.e) + '" class="' + (r.me ? 'me' : '') + '" title="' + esc(r.who.join(', ')) + '">' + r.e + ' <b>' + r.n + '</b></button>'; }).join('') + '</div>' : '') +
        '</div>' + acts + '</article>';
      prev = m;
    });
    var keep = !stick && list.scrollHeight - list.scrollTop;
    list.innerHTML = html;
    if (stick) { list.scrollTop = list.scrollHeight; jump.hidden = true; }
    else if (keep) list.scrollTop = list.scrollHeight - keep;
  }
  function renderPresence() {
    var on = S.presence.online, n = on.length;
    onlineEl.textContent = n ? n + ' en ligne' : (S.up ? 'Personne en ligne' : 'Connexion…');
    var t = S.presence.typing.filter(function (x) { return x.c === S.ch && fold(x.n) !== fold(myName()); }).map(function (x) { return x.n; });
    typingEl.innerHTML = t.length ? '<span class="ch-dots"><i></i><i></i><i></i></span>' + esc(t.length > 2 ? t.length + ' joueurs écrivent…' : t.join(' et ') + (t.length > 1 ? ' écrivent…' : ' écrit…')) : '';
    if (S.drawer === 'users') openDrawer('users', true);
  }

  /* ---------- pied : écrire ---------- */
  function footer() {
    var c = chan(S.ch) || {}, n = myName();
    var note = '';
    if (S.me.banned) note = 'Tu as été exclu par l’organisation jusqu’à ' + hhmm(S.me.banned) + (S.me.reason ? ' (' + esc(S.me.reason) + ')' : '') + '.';
    else if (!S.on) note = 'Le chat est fermé par l’organisation.';
    else if (c.org) note = 'Seule l’organisation écrit dans ce salon.';
    else if (S.me.muted) note = 'Tu es en sourdine jusqu’à ' + hhmm(S.me.muted) + '.';
    if (note) { foot.innerHTML = '<p class="ch-note">' + note + '</p>'; return; }
    if (!n) { foot.innerHTML = '<div class="ch-join"><p>Choisis ton pseudo pour écrire dans le chat.</p><button type="button" class="ch-btn" data-act="name">Choisir mon pseudo</button></div>'; return; }
    var r = S.reply, ed = S.edit;
    foot.innerHTML =
      (DEMO ? '<p class="ch-demo"><b>Démo</b> Annoeu’Bot te répond, messages gardés sur cet appareil. Pendant la LAN, tous les joueurs se parlent en direct. <button type="button" data-act="demo-reset">Vider</button></p>' : '') +
      (r || ed ? '<div class="ch-ctx">' + (ed ? ICON.edit + '<span>Modification du message</span>' : ICON.reply + '<span>Réponse à <b>' + esc(r.name) + '</b> ' + esc((r.text || '').slice(0, 80)) + '</span>') + '<button type="button" data-act="ctx-x" aria-label="Annuler">' + ICON.close + '</button></div>' : '') +
      '<div class="ch-emo" hidden role="dialog" aria-label="Emojis"></div><div class="ch-mention" hidden role="listbox"></div>' +
      '<form class="ch-send"><button type="button" class="ch-ico ch-emo-btn" aria-label="Insérer un emoji" aria-expanded="false">' + ICON.smile + '</button>' +
      '<textarea name="t" rows="1" maxlength="' + S.max + '" autocomplete="off" placeholder="' + (S.slow ? 'Mode lent : un message toutes les ' + S.slow + ' s' : 'Message dans #' + esc(c.name || 'Général')) + '" aria-label="Message"></textarea>' +
      (DEMO ? '' : '<button type="button" class="ch-ico" data-drawer="invite" aria-label="Qui joue ? Proposer une partie" title="Qui joue ? Proposer une partie">' + ICON.game + '</button>') +
      '<button class="ch-ico ch-go" aria-label="' + (ed ? 'Enregistrer' : 'Envoyer') + '">' + ICON.send + '</button></form>' +
      '<div class="ch-me"><span>Pseudo : <b style="--h:' + hue(n) + '">' + esc(n) + '</b>' + (DEMO ? '' : AL.me().protected ? ' <small title="Protégé par ton code secret">🔒</small>' : '') + '</span><button type="button" data-act="name">Changer</button>' + (DEMO || AL.me().protected ? '' : '<button type="button" data-act="protect" class="ch-warn" title="Ajoute un code secret pour que personne ne prenne ton pseudo">Protéger</button>') + '<span class="ch-err" role="alert"></span></div>';
    var ta = foot.querySelector('textarea');
    if (ed) { var m = find(ed); if (m) ta.value = m.text; }
    grow(ta);
    if (S.open && (r || ed || matchMedia('(hover: hover)').matches)) ta.focus();
  }
  function grow(ta) { ta.style.height = 'auto'; ta.style.height = Math.min(ta.scrollHeight, 120) + 'px'; }
  function find(id) { for (var i = 0; i < S.msgs.length; i++) if (S.msgs[i].id === id) return S.msgs[i]; return null; }
  function picker(open) {
    var box = foot.querySelector('.ch-emo'), btn = foot.querySelector('.ch-emo-btn');
    if (!box) return;
    if (open === undefined) open = box.hidden;
    if (open) {
      var r = recent(), cats = (r.length ? [['Récents', r]] : []).concat(EMOJI);
      box.innerHTML = cats.map(function (c) { return '<p class="ch-emo-cat">' + c[0] + '</p><div class="ch-emo-grid">' + c[1].map(function (e) { return '<button type="button" data-emo="' + e + '" aria-label="' + e + '">' + e + '</button>'; }).join('') + '</div>'; }).join('');
    }
    box.hidden = !open; btn.setAttribute('aria-expanded', String(open)); btn.classList.toggle('on', open);
  }
  function insert(txt, replaceFrom) {
    var i = foot.querySelector('.ch-send textarea');
    if (!i) return;
    var a = replaceFrom != null ? replaceFrom : (i.selectionStart == null ? i.value.length : i.selectionStart), b = i.selectionEnd == null ? a : i.selectionEnd;
    if (i.value.length - (b - a) + txt.length > S.max) return;
    i.value = i.value.slice(0, a) + txt + i.value.slice(b);
    i.setSelectionRange(a + txt.length, a + txt.length);
    grow(i);
    i.focus();
  }
  // autocomplétion @pseudo
  function mentionBox() {
    var i = foot.querySelector('.ch-send textarea'), box = foot.querySelector('.ch-mention');
    if (!i || !box) return;
    var before = i.value.slice(0, i.selectionStart), m = before.match(/(^|\s)@([^\s@]{0,20})$/);
    var names = m ? S.presence.online.filter(function (n) { return fold(n) !== fold(myName()) && fold(n).indexOf(fold(m[2])) === 0; }).slice(0, 6) : [];
    box.hidden = !names.length;
    box.innerHTML = names.map(function (n, k) { return '<button type="button" role="option" data-at="' + esc(n) + '" data-from="' + (before.length - m[2].length - 1) + '"' + (k ? '' : ' class="on"') + '>@' + esc(n) + '</button>'; }).join('');
  }

  /* ---------- tiroir : joueurs, invitation, superposition ---------- */
  function openDrawer(kind, refresh) {
    if (!kind || (!refresh && S.drawer === kind)) { closeDrawer(); return; }
    S.drawer = kind;
    var h = '<div class="ch-dh"><b>' + ({ users: 'Joueurs en ligne', invite: 'Qui joue ? Proposer une partie', overlay: 'Superposer le chat au jeu' })[kind] + '</b><button type="button" class="ch-ico" data-act="drawer-x" aria-label="Fermer">' + ICON.close + '</button></div>';
    if (kind === 'users') {
      var on = S.presence.online;
      h += on.length ? '<ul class="ch-users">' + on.map(function (n) { return '<li><button type="button" data-mention="' + esc(n) + '"><i class="ch-av sm" style="--h:' + hue(n) + '">' + esc(Array.from(n)[0] || '?').toUpperCase() + '</i>' + esc(n) + (fold(n) === fold(myName()) ? ' <small>(toi)</small>' : '') + '</button></li>'; }).join('') + '</ul><p class="ch-hint">Clique sur un pseudo pour le mentionner (@pseudo) : il reçoit une notification.</p>' : '<p class="ch-hint">Personne en ligne pour l’instant.</p>';
    } else if (kind === 'invite') {
      if (!S.games) { h += '<p class="ch-hint">Chargement des jeux…</p>'; loadGames(); }
      else h += '<form class="ch-inv-form"><label>Jeu<select name="game" required><option value="">Choisis un jeu…</option>' + S.games.map(function (g) { return '<option value="' + esc(g.id) + '">' + esc(g.name) + (g.here ? '' : ' (absent du serveur)') + '</option>'; }).join('') + '</select></label>' +
        '<label>Nombre de joueurs<select name="max"><option value="0">Sans limite</option>' + [2, 3, 4, 5, 6, 8, 10, 12, 16, 24, 32].map(function (n) { return '<option value="' + n + '">' + n + ' joueurs</option>'; }).join('') + '</select></label>' +
        '<label>Message (facultatif)<input name="note" maxlength="200" placeholder="Ex. : partie dans 5 min, serveur chez moi"></label>' +
        '<button class="ch-btn">Publier dans #Cherche joueurs</button><p class="ch-err" role="alert"></p></form>';
    } else if (kind === 'overlay') {
      var url = AL.root + 'chat.html';
      var pipOk = 'documentPictureInPicture' in window;
      h += '<div class="ch-ov">' +
        (DEMO ? '' :
        '<div class="ch-ov-pro"><b>Chat par-dessus le jeu (Windows)</b>' +
        '<ul><li>Les messages apparaissent en bulles au-dessus du jeu puis s’effacent ; la souris et le clavier passent à travers.</li>' +
        '<li><kbd>Ctrl</kbd>+<kbd>Entrée</kbd> pour écrire, <kbd>Entrée</kbd> pour envoyer, <kbd>Échap</kbd> pour revenir au jeu.</li>' +
        '<li>Même pseudo que dans ce navigateur, rien à installer. Réglages : clic droit sur l’icône près de l’horloge.</li></ul>' +
        '<button type="button" class="ch-btn" data-act="ovl-exe">Télécharger « Chat AnnoeuLAN.exe »</button>' +
        '<p class="ch-hint ch-ov-st" aria-live="polite">Lance-le avant le jeu. Si Windows affiche « Windows a protégé votre ordinateur » : « Informations complémentaires » puis « Exécuter quand même ». Jeux en plein écran exclusif : choisis « Fenêtré sans bordure » dans leurs options vidéo pour voir les bulles (sinon le son et l’icône te préviennent).</p></div>') +
        '<p class="ch-hint">Sans programme, dans le navigateur :</p>' +
        (pipOk ? '<button type="button" class="ch-btn ghost" data-act="pip">Fenêtre toujours au premier plan</button>' : '') +
        '<button type="button" class="ch-btn ghost" data-act="popup">Ouvrir le chat dans une fenêtre</button>' +
        (DEMO ? '' : '<a class="ch-btn ghost" href="' + esc(AL.root + 'api/superposer.php?bat=1') + '" download>Ancien lanceur (.bat, Edge ou Chrome)</a>') +
        '<p class="ch-hint">Adresse de la fenêtre : <code>' + esc(url) + '</code></p></div>';
    }
    drawer.innerHTML = h;
    drawer.hidden = false;
    panel.classList.add('ch-has-drawer');
    var first = drawer.querySelector('select, input, button[data-mention], .ch-ov .ch-btn');
    if (first && kind !== 'users') first.focus();
  }
  function closeDrawer() { S.drawer = ''; drawer.hidden = true; drawer.innerHTML = ''; panel.classList.remove('ch-has-drawer'); }
  function loadGames() {
    AL.api('chat.php', null, { query: { games: 1, ch: S.ch } }).then(function (d) { S.games = d.games || []; if (S.drawer === 'invite') openDrawer('invite', true); }, function () { S.games = []; });
  }
  /* « Chat AnnoeuLAN.exe » : demandé avec l'identifiant de cet appareil (en-tête, jamais dans l'adresse),
     pour que le programme reprenne le même pseudo que ce navigateur. */
  function downloadOverlay(btn) {
    var st = drawer.querySelector('.ch-ov-st'), label = btn.textContent;
    btn.disabled = true; btn.textContent = 'Téléchargement…';
    fetch(AL.root + 'api/superposer.php', { headers: { 'X-AL-Device': AL.dev }, cache: 'no-store', credentials: 'same-origin' }).then(function (r) {
      var type = r.headers.get('Content-Type') || '';
      if (!r.ok || type.indexOf('portable-executable') < 0) throw new Error('absent');
      return r.blob();
    }).then(function (blob) {
      var u = URL.createObjectURL(blob), a = document.createElement('a');
      a.href = u; a.download = 'Chat AnnoeuLAN.exe'; document.body.appendChild(a); a.click(); a.remove();
      setTimeout(function () { URL.revokeObjectURL(u); }, 60000);
      btn.textContent = 'Téléchargé ✓';
      if (st) st.textContent = 'Ouvre « Chat AnnoeuLAN.exe » depuis tes téléchargements. Si Windows affiche « Windows a protégé votre ordinateur » : « Informations complémentaires » puis « Exécuter quand même ».';
    }).catch(function () {
      btn.textContent = label;
      if (st) st.textContent = 'Programme indisponible sur ce serveur : utilise une des solutions ci-dessous.';
    }).then(function () { btn.disabled = false; });
  }
  function popup() {
    var w = window.open(AL.root + 'chat.html', 'annoeulan-chat', 'popup=yes,width=400,height=640,left=' + Math.max(0, screen.availWidth - 420) + ',top=40');
    if (w) { w.focus(); if (!PAGE) setOpen(false); }
  }
  function pip() {
    window.documentPictureInPicture.requestWindow({ width: 380, height: 600 }).then(function (pw) {
      pw.document.title = 'Chat de la LAN';
      pw.document.body.style.cssText = 'margin:0;background:#0b0e14';
      var f = pw.document.createElement('iframe');
      f.src = AL.root + 'chat.html?pip=1';
      f.style.cssText = 'border:0;width:100vw;height:100vh;display:block';
      pw.document.body.appendChild(f);
      if (!PAGE) setOpen(false);
    }, popup);
  }

  /* ---------- serveur ---------- */
  function seenCh() {
    if (!S.open || document.hidden || !S.msgs.length) return;
    var last = S.msgs[S.msgs.length - 1].id;
    if ((+S.seen[S.ch] || 0) < last) { S.seen[S.ch] = last; store.set('chat-seen', S.seen); }
  }
  function unread() {
    seenCh();
    var seen = +S.seen[S.ch] || 0;
    var n = S.msgs.filter(function (m) { return m.id > seen && !m.mine; }).length;
    var other = S.channels.some(function (c) { return c.id !== S.ch && c.last > (+S.seen[c.id] || 0); });
    var label = n > 9 ? '9+' : n ? String(n) : other ? '•' : '';
    var show = !!label && (!S.open || document.hidden);
    if (badge) { badge.hidden = !show || S.open; badge.textContent = label; fab.classList.toggle('has-new', show && !S.open); fab.setAttribute('aria-label', 'Ouvrir le chat' + (n && !S.open ? ' (' + n + ' nouveau' + (n > 1 ? 'x' : '') + ' message' + (n > 1 ? 's' : '') + ')' : '')); }
    if (navBadge) { navBadge.hidden = !show || S.open; navBadge.textContent = label; }
    var t = document.title.replace(/^\(\d+\+?\) /, '');
    document.title = n && show ? '(' + (n > 9 ? '9+' : n) + ') ' + t : t;
  }
  function apply(d, stick) {
    if (!d || d.api !== 'annoeulan-chat') throw new Error('nojson');
    if (d.presence) { S.presence = d.presence; S.prev = d.presence.rev; }
    if (d.same) { renderPresence(); return; }
    var wasUp = S.up, oldIds = {}, oldMax = 0;
    S.msgs.forEach(function (m) { oldIds[m.id] = m; if (m.id > oldMax) oldMax = m.id; });
    var sameCh = d.ch === S.ch && wasUp;
    var hadMe = S.me.name, oldOn = S.on, oldMute = S.me.muted, oldBan = S.me.banned, oldCh = S.ch;
    S.ch = d.ch; S.rev = d.rev; S.on = d.on; S.slow = d.slow; S.channels = d.channels || []; S.pinned = d.pinned; S.reactions = d.reactions || S.reactions;
    S.editSeconds = d.edit_seconds || 900; S.max = d.max || 500;
    if (d.me) { S.me = d.me; if (!DEMO) AL.setMe({ api: 'annoeulan-pseudo', name: d.me.name, muted: d.me.muted, banned: d.me.banned, reason: d.me.reason }); }
    var near = stick || nearBottom() || !sameCh;
    var added = sameCh ? d.messages.filter(function (m) { return !oldIds[m.id] && m.id > oldMax; }) : [];
    var changed = !sameCh || JSON.stringify(S.msgs) !== JSON.stringify(d.messages);
    S.msgs = d.messages;
    if (S.edit && !find(S.edit)) S.edit = 0;
    if (!S.up) { S.up = true; if (fab) fab.hidden = false; addNav(); document.documentElement.classList.add('has-chat'); }
    renderTabs(); renderPinned(); renderPresence();
    if (changed) { render(near); if (!near && added.length) jump.hidden = false; }
    if (!wasUp || hadMe !== S.me.name || oldOn !== S.on || oldMute !== S.me.muted || oldBan !== S.me.banned || oldCh !== S.ch || (!foot.firstChild)) footer();
    // notifications (sauf ses propres messages)
    var others = added.filter(function (m) { return !m.mine; });
    if (others.length) {
      var away = !S.open || document.hidden || !nearBottom();
      if (others.some(function (m) { return mentionsMe(m.text); })) ding('mention');
      else if (away) ding(others.some(function (m) { return m.org; }) ? 'org' : 'msg');
    } else if (wasUp && S.channels.some(function (c) { return c.id !== S.ch && c.last > (+S.seen[c.id] || 0) && c.org; }) && !S._orgDing) { S._orgDing = 1; ding('org'); }
    unread();
  }
  function call(params) { return DEMO ? demo.call(params) : AL.api('chat.php', params, { query: { ch: S.ch } }); }
  function poll(full) {
    clearTimeout(S.timer);
    if (S.busy && !full) { S.timer = setTimeout(poll, 400); return; }
    var q = { ch: S.ch, t: Date.now() };
    if (!full && S.rev !== null) { q.rev = S.rev; q.prev = S.prev == null ? -1 : S.prev; }
    if (Date.now() - S.typing < 4000) q.typing = 1;
    var want = S.ch, seq = S.seq = (S.seq || 0) + 1;
    var p = DEMO ? demo.call(null) : AL.api('chat.php', null, { query: q });
    // réponse d'une requête dépassée (salon changé, requête plus récente partie) : ignorée
    p.then(function (d) { S.fails = 0; if (want === S.ch && seq === S.seq) apply(d); }).catch(function () {
      S.fails++;
      if (S.up && S.fails > 2) onlineEl.textContent = 'Connexion perdue… nouvelle tentative';
    }).then(function () {
      clearTimeout(S.timer);
      // 2 s chat ouvert, 5 s fermé, 20 s onglet caché ; sans serveur : on réessaie rarement
      var wait = DEMO ? 3000 : !S.up ? (S.fails < 3 ? 5000 : 120000) : document.hidden ? 20000 : S.open ? 2000 : 5000;
      S.timer = setTimeout(poll, wait);
    });
  }
  function act(params, okFn) {
    if (S.busy) return Promise.resolve();
    S.busy = true;
    params.ch = S.ch;
    var want = S.ch;
    S.seq = (S.seq || 0) + 1;                       // un relevé déjà parti ne doit pas écraser cette réponse
    return call(params).then(function (d) {
      if (d.api === 'annoeulan-chat' && !d.same && (want === S.ch || params.action === 'invite')) apply(d, params.action === 'send' || params.action === 'invite');
      if (d.ok === false) { err(d.error || 'Action impossible.'); return false; }
      err(d.notice || '');
      if (okFn) okFn(d);
      return true;
    }, function () { err('Serveur de la LAN injoignable, réessaie.'); return false; }).then(function (r) { S.busy = false; return r; });
  }
  function switchCh(id) {
    if (id === S.ch) return;
    S.ch = id; store.set('chat-ch', id); S.reply = null; S.edit = 0; S.rev = null; S.msgs = [];
    renderTabs(); render(true); footer();
    poll(true);
  }

  /* ---------- ouverture ---------- */
  function setOpen(o) {
    if (PAGE) return;
    S.open = o;
    panel.hidden = !o; fab.setAttribute('aria-expanded', String(o));
    if (navBtn) { navBtn.setAttribute('aria-expanded', String(o)); navBtn.classList.toggle('active', o); }
    document.documentElement.classList.toggle('ch-is-open', o);
    if (o) { render(true); footer(); poll(); } else { closeDrawer(); picker(false); (navBtn && navBtn.offsetParent ? navBtn : fab).focus({ preventScroll: true }); }
    unread();
  }
  if (fab) fab.addEventListener('click', function () { setOpen(!S.open); });
  window.addEventListener('al-chat-open', function () { if (S.up) setOpen(true); });

  /* ---------- événements ---------- */
  panel.addEventListener('click', function (e) {
    var t = e.target, b;
    if ((b = t.closest('.ch-x'))) return setOpen(false);
    if ((b = t.closest('[data-ch]'))) return switchCh(b.dataset.ch);
    if ((b = t.closest('[data-drawer]'))) return openDrawer(b.dataset.drawer);
    if ((b = t.closest('[data-mention]'))) { closeDrawer(); if (myName()) { var ta0 = foot.querySelector('textarea'); if (ta0) insert((ta0.value && !/\s$/.test(ta0.value) ? ' ' : '') + '@' + b.dataset.mention + ' '); } return; }
    if ((b = t.closest('[data-goto]'))) { var el = list.querySelector('[data-id="' + b.dataset.goto + '"]'); if (el) { el.scrollIntoView({ block: 'center', behavior: 'smooth' }); el.classList.add('flash'); setTimeout(function () { el.classList.remove('flash'); }, 1400); } return; }
    if ((b = t.closest('[data-join]'))) { if (!myName()) return AL.askName(); return act({ action: 'join', id: b.dataset.join }); }
    if ((b = t.closest('[data-rx]'))) { if (!myName()) return AL.askName(); return act({ action: 'react', id: b.closest('.ch-msg').dataset.id, e: b.dataset.rx }); }
    if ((b = t.closest('[data-quick]'))) { var mid = b.closest('.ch-msg').dataset.id; b.closest('.ch-quickrx').remove(); return act({ action: 'react', id: mid, e: b.dataset.quick }); }
    if ((b = t.closest('[data-emo]'))) { insert(b.dataset.emo); pushRecent(b.dataset.emo); return; }
    if ((b = t.closest('[data-at]'))) { insert('@' + b.dataset.at + ' ', +b.dataset.from); foot.querySelector('.ch-mention').hidden = true; return; }
    if (t.closest('.ch-emo-btn')) return picker();
    if ((b = t.closest('[data-act]'))) {
      var a = b.dataset.act, msg = b.closest('.ch-msg'), m = msg && find(+msg.dataset.id);
      if (a === 'name') return AL.askName().then(function (n) { if (n) { S.me.name = n; footer(); poll(true); } });
      if (a === 'protect') return AL.protect().then(function () { footer(); });
      if (a === 'drawer-x') return closeDrawer();
      if (a === 'popup') return popup();
      if (a === 'pip') return pip();
      if (a === 'ovl-exe') return downloadOverlay(b);
      if (a === 'demo-reset') return demo.reset();
      if (a === 'ctx-x') { S.reply = null; S.edit = 0; footer(); render(false); return; }
      if (!m) return;
      if (a === 'reply') { if (!myName()) return AL.askName(); S.reply = m; S.edit = 0; footer(); return; }
      if (a === 'edit') { S.edit = m.id; S.reply = null; footer(); render(false); return; }
      if (a === 'del') { if (confirm('Supprimer ce message ?')) act({ action: 'del', id: m.id }); return; }
      if (a === 'report') { var why = prompt('Signaler ce message de ' + m.name + ' à l’organisation.\nRaison (facultatif) :', ''); if (why !== null) act({ action: 'report', id: m.id, why: why }); return; }
      if (a === 'react') {
        if (!myName()) return AL.askName();
        var old = list.querySelector('.ch-quickrx'); if (old) { var same = old.parentNode === msg; old.remove(); if (same) return; }
        var q = document.createElement('div');
        q.className = 'ch-quickrx'; q.setAttribute('role', 'toolbar'); q.setAttribute('aria-label', 'Choisir une réaction');
        q.innerHTML = S.reactions.map(function (r) { return '<button type="button" data-quick="' + r + '" aria-label="' + r + '">' + r + '</button>'; }).join('');
        msg.appendChild(q);
        var f = q.querySelector('button'); if (f) f.focus();
        return;
      }
    }
    // téléphone : toucher un message affiche ses actions
    var art = t.closest('.ch-msg');
    if (art && !t.closest('a, button')) { list.querySelectorAll('.ch-msg.show').forEach(function (x) { if (x !== art) x.classList.remove('show'); }); art.classList.toggle('show'); }
    if (!t.closest('.ch-emo, .ch-emo-btn')) picker(false);
    if (!t.closest('.ch-quickrx, [data-act="react"]')) { var qr = list.querySelector('.ch-quickrx'); if (qr) qr.remove(); }
  });
  panel.addEventListener('submit', function (e) {
    e.preventDefault();
    var f = e.target;
    if (f.classList.contains('ch-inv-form')) {
      if (!f.game.value) return;
      var btn = f.querySelector('.ch-btn'); btn.disabled = true;
      var prevCh = S.ch;
      S.ch = 'joueurs';
      act({ action: 'invite', game: f.game.value, max: f.max.value, note: f.note.value }, function () { closeDrawer(); store.set('chat-ch', 'joueurs'); }).then(function (ok) {
        if (!ok) { S.ch = prevCh; var e2 = f.querySelector('.ch-err'); if (e2) e2.textContent = foot.querySelector('.ch-err') ? foot.querySelector('.ch-err').textContent : 'Impossible de publier.'; btn.disabled = false; }
      });
      return;
    }
    if (!f.classList.contains('ch-send')) return;
    var ta = f.t, txt = shortcuts(ta.value.trim()).slice(0, S.max);
    if (!txt || S.busy) return;
    picker(false);
    var p = S.edit ? { action: 'edit', id: S.edit, text: txt } : { action: 'send', text: txt, re: S.reply ? S.reply.id : '' };
    S.typing = 0;
    act(p, function () { ta.value = ''; grow(ta); if (S.edit || S.reply) { S.edit = 0; S.reply = null; footer(); render(true); } });
  });
  panel.addEventListener('input', function (e) {
    if (!e.target.matches('.ch-send textarea')) return;
    grow(e.target);
    mentionBox();
    if (DEMO || !e.target.value.trim()) return;
    S.typing = Date.now();
    if (Date.now() - S.typingSent > 3500) { S.typingSent = Date.now(); if (!S.busy) poll(); }
  });
  panel.addEventListener('keydown', function (e) {
    var ta = e.target.closest && e.target.closest('.ch-send textarea');
    if (ta) {
      var box = foot.querySelector('.ch-mention');
      if (box && !box.hidden && (e.key === 'Enter' || e.key === 'Tab' || e.key === 'ArrowDown' || e.key === 'ArrowUp')) {
        var opts = Array.prototype.slice.call(box.querySelectorAll('button')), cur = opts.findIndex(function (o) { return o.classList.contains('on'); });
        e.preventDefault();
        if (e.key === 'Enter' || e.key === 'Tab') { opts[Math.max(0, cur)].click(); return; }
        opts.forEach(function (o) { o.classList.remove('on'); });
        opts[(cur + (e.key === 'ArrowDown' ? 1 : opts.length - 1)) % opts.length].classList.add('on');
        return;
      }
      if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); ta.form.requestSubmit ? ta.form.requestSubmit() : ta.form.dispatchEvent(new Event('submit', { cancelable: true })); return; }
      if (e.key === 'ArrowUp' && !ta.value) {
        for (var i = S.msgs.length - 1; i >= 0; i--) if (canModify(S.msgs[i]) && !S.msgs[i].inv) { e.preventDefault(); S.edit = S.msgs[i].id; S.reply = null; footer(); render(false); return; }
      }
      if (e.key === 'Escape' && (S.edit || S.reply)) { e.preventDefault(); e.stopPropagation(); S.edit = 0; S.reply = null; footer(); render(false); return; }
    }
    if (e.key === 'Escape') {
      var emo = foot.querySelector('.ch-emo');
      if (emo && !emo.hidden) { picker(false); e.stopPropagation(); return; }
      if (S.drawer) { closeDrawer(); e.stopPropagation(); return; }
      var qr = list.querySelector('.ch-quickrx'); if (qr) { qr.remove(); e.stopPropagation(); return; }
      if (!PAGE) setOpen(false);
    }
  });
  jump.addEventListener('click', function () { list.scrollTop = list.scrollHeight; jump.hidden = true; });
  list.addEventListener('scroll', function () { if (nearBottom()) { jump.hidden = true; unread(); } }, { passive: true });
  document.addEventListener('visibilitychange', function () { if (!document.hidden && S.up) { poll(); unread(); } });
  AL.onMe(function (st) { if (st.name !== S.me.name) { S.me = { name: st.name, muted: st.muted, banned: st.banned, reason: st.reason }; if (S.up) { footer(); render(false); } } });
  setInterval(function () { if (S.up && S.open && S.msgs.some(function (m) { return m.mine && Date.now() / 1000 - m.at > S.editSeconds - 30 && Date.now() / 1000 - m.at < S.editSeconds + 30; })) render(false); }, 30000);

  /* ---------- démo (site en ligne, sans serveur) ---------- */
  var demo = {
    BOT: 'Annoeu’Bot',
    load: function () {
      var d = store.get('chat-demo', null);
      if (!d || !Array.isArray(d.msgs)) {
        var now = Math.floor(Date.now() / 1000);
        d = { seq: 2, name: '', msgs: [
          { id: 1, ch: 'general', name: 'Organisation', org: true, at: now, text: 'Bienvenue sur le chat de la LAN ! 🎮 Ici c’est une démo : pendant la LAN, tous les joueurs connectés au réseau se parlent en direct, avec salons, réponses, réactions et invitations « Qui joue ? ».' },
          { id: 2, ch: 'general', name: this.BOT, at: now, text: 'Salut 👋 Écris-moi un message, je te réponds. Ferme le chat juste après pour entendre la notification 🔔.' }
        ] };
      }
      return d;
    },
    save: function (d) { d.msgs = d.msgs.slice(-150); store.set('chat-demo', d); },
    state: function (d) {
      var ch = S.ch === 'general' || S.ch === 'joueurs' ? S.ch : 'general';
      var last = {}; d.msgs.forEach(function (m) { last[m.ch] = m.id; });
      return { ok: true, api: 'annoeulan-chat', rev: d.seq, ch: ch, on: true, slow: 0, pinned: null, edit_seconds: 900, max: 500,
        channels: [{ id: 'general', name: 'Général', desc: 'Discussion de toute la LAN', last: last.general || 0 }, { id: 'joueurs', name: 'Cherche joueurs', desc: 'Monter une partie', last: last.joueurs || 0 }],
        messages: d.msgs.filter(function (m) { return m.ch === ch; }).map(function (m) { var o = JSON.parse(JSON.stringify(m)); o.mine = !!m.me; o.rx = (m.rx || []).map(function (r) { return { e: r.e, n: r.who.length, me: r.who.indexOf('@me') >= 0, who: r.who.map(function (w) { return w === '@me' ? d.name : w; }) }; }); return o; }),
        me: { name: d.name, muted: 0, banned: 0, reason: '' }, presence: { rev: 0, online: [this.BOT].concat(d.name ? [d.name] : []), typing: S._botTyping ? [{ n: this.BOT, c: 'general' }] : [] } };
    },
    call: function (p) {
      var d = this.load(), self = this, now = Math.floor(Date.now() / 1000);
      if (p) {
        var m = null; d.msgs.forEach(function (x) { if (x.id === +p.id) m = x; });
        if (p.action === 'send') {
          var msg = { id: ++d.seq, ch: S.ch, name: d.name, text: p.text, at: now, me: true };
          if (p.re) { var o = null; d.msgs.forEach(function (x) { if (x.id === +p.re) o = x; }); if (o) msg.re = { id: o.id, name: o.name, t: o.text.slice(0, 90) }; }
          d.msgs.push(msg); this.save(d); this.reply(p.text);
        } else if (p.action === 'edit' && m && m.me) { m.text = p.text; m.ed = now; this.save(d); }
        else if (p.action === 'del' && m && m.me) { d.msgs.splice(d.msgs.indexOf(m), 1); this.save(d); }
        else if (p.action === 'react' && m) {
          m.rx = m.rx || []; var r = m.rx.filter(function (x) { return x.e === p.e; })[0];
          if (!r) { r = { e: p.e, who: [] }; m.rx.push(r); }
          var k = r.who.indexOf('@me'); if (k >= 0) r.who.splice(k, 1); else r.who.push('@me');
          m.rx = m.rx.filter(function (x) { return x.who.length; }); this.save(d);
        } else if (p.action === 'report') return Promise.resolve(Object.assign(this.state(d), { notice: 'Démo : pendant la LAN, l’organisation serait prévenue.' }));
      }
      return Promise.resolve(this.state(d));
    },
    setName: function (n) { var d = this.load(); d.name = n; this.save(d); },
    reply: function (t) {
      var self = this, d0 = this.load(), me = d0.name, q = /\?\s*$/.test(t);
      var R = ['GG 🔥', 'Carrément ! On lance une partie de CS ? 🔫', 'Je ramène les pizzas 🍕', 'Haha 😂', 'Bien vu 👀', 'Qui est chaud pour un Left 4 Dead ? 🧟', 'Ok, je te rejoins sur le serveur 🎮', 'Pause café ☕ et j’arrive'];
      var text = Math.random() < 0.4 ? '@' + me + ' ' + (q ? 'bonne question ! Demande à l’orga 😉' : 'tu viens jouer ? 🎮') : (q ? 'Bonne question 🤔 Sûrement oui !' : R[Math.floor(Math.random() * R.length)]);
      setTimeout(function () { S._botTyping = 1; poll(); }, 1200);
      setTimeout(function () { S._botTyping = 0; var d = self.load(); d.msgs.push({ id: ++d.seq, ch: 'general', name: self.BOT, text: text, at: Math.floor(Date.now() / 1000) }); self.save(d); poll(); }, 4200 + Math.random() * 1200);
    },
    reset: function () { store.del('chat-demo'); var n = this.load(); n.name = myName(); this.save(n); S.seen = {}; store.set('chat-seen', {}); poll(true); }
  };
  if (DEMO) {
    // pseudo de démo : gardé sur l'appareil (pas de serveur)
    AL.askName = function () {
      var n = prompt('Ton pseudo pour la démo du chat (2 à 20 caractères) :', myName() || '');
      n = (n || '').trim().replace(/\s+/g, ' ').slice(0, 20);
      if (n.length < 2) return Promise.resolve('');
      demo.setName(n); S.me.name = n;
      return Promise.resolve(n);
    };
  }

  if (PAGE) document.documentElement.classList.add('has-chat');
  Promise.resolve(DEMO || AL.lan).then(function (ok) { if (ok) poll(true); });
})();
