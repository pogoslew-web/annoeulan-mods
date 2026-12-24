/* Annoeu'LAN — chat de la LAN : bouton flottant + panneau. N'apparaît que si le serveur de la LAN répond (chat.php). */
(function () {
  'use strict';
  var API = new URL('chat.php', document.currentScript.src).href;
  var NAME_KEY = 'annoeulan-vote:name', CID_KEY = 'annoeulan-vote:cid', SEEN_KEY = 'annoeulan-chat:seen', SOUND_KEY = 'annoeulan-chat:sound', RECENT_KEY = 'annoeulan-chat:emojis';
  var ls = {
    get: function (k, d) { try { var v = localStorage.getItem(k); return v === null ? d : JSON.parse(v); } catch (e) { return d; } },
    set: function (k, v) { try { localStorage.setItem(k, JSON.stringify(v)); } catch (e) {} }
  };
  // Site en ligne (GitHub Pages, pas de serveur) : chat en mode démo, local à l'appareil, avec un robot qui répond.
  var DEMO = /(^|\.)github\.io$/.test(location.hostname) || /[?&]chat=demo\b/.test(location.search), DEMO_KEY = 'annoeulan-chat:demo', BOT = 'Annoeu’Bot';
  if (DEMO) SEEN_KEY += '-demo';
  // adresse du serveur de la LAN (affichée sur l'accueil, modifiable dans l'administration)
  var lanUrl = function () { var e = document.querySelector('.srv-ip'), ip = (e && e.textContent.trim()) || ls.get('annoeulan-chat:lan-ip', '') || '169.254.1.10/annoeulan-mods'; if (e) ls.set('annoeulan-chat:lan-ip', ip); return 'http://' + ip.replace(/^https?:\/\//, '').replace(/\/+$/, '').replace(/\/index\.html$/, '') + '/'; };
  var cid = ls.get(CID_KEY, null);
  if (!cid) { cid = 'c' + Math.random().toString(36).slice(2) + Date.now().toString(36); ls.set(CID_KEY, cid); }
  var name = function () { return String(ls.get(NAME_KEY, '') || ''); };

  var S = { up: false, open: false, on: true, last: 0, msgs: [], online: [], seen: +ls.get(SEEN_KEY, 0) || 0, busy: false, timer: 0, fails: 0, rev: null, needFull: false };
  var esc = function (s) { return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;'); };
  var fold = function (s) { return String(s).toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, ''); };
  var hue = function (s) { var h = 0; s = fold(s); for (var i = 0; i < s.length; i++) h = (h * 31 + s.charCodeAt(i)) % 360; return h; };
  var hhmm = function (t) { var d = new Date(t * 1000); return ('0' + d.getHours()).slice(-2) + ':' + ('0' + d.getMinutes()).slice(-2); };
  var ICON = {
    chat: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12a8 8 0 0 1-11.6 7.1L4 20.5l1.4-4.6A8 8 0 1 1 21 12z"/><path d="M8.5 11h7M8.5 14.5h4.5"/></svg>',
    send: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 12 20 4l-5 16-3-7z"/><path d="m12 13 8-9"/></svg>',
    close: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>',
    smile: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M8.5 14.5a4.5 4.5 0 0 0 7 0"/><path d="M9 9.5h.01M15 9.5h.01" stroke-width="3"/></svg>',
    bell: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 16V11a6 6 0 0 1 12 0v5l1.5 2h-15z"/><path d="M10 20.5a2 2 0 0 0 4 0"/></svg>',
    bellOff: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 16V11a6 6 0 0 1 9.3-5"/><path d="M18 11v5l1.5 2H8"/><path d="M10 20.5a2 2 0 0 0 4 0"/><path d="M4 4l16 16"/></svg>',
    edit: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 20h4L19 9l-4-4L4 16z"/></svg>'
  };

  /* ---------- emojis ---------- */
  var EMOJI = [
    ['Smileys', '😀 😄 😆 😂 🤣 😅 😊 😉 😍 🥰 😘 😎 🤩 🥳 😏 🤔 🤨 😐 🙄 😴 😮 😱 🥺 😢 😭 😤 😡 🤬 🤯 😈 💀 🤡 👻 🤖 👽 🙈'],
    ['Réactions', '👍 👎 👌 ✌️ 🤞 🤝 👏 🙌 🙏 💪 👀 🫡 ❤️ 🔥 💯 ✨ ⭐ 💥 ⚡ 🎉 🎊 🏆 🥇 👑 ✅ ❌ ⚠️ ❓ ❗ 💤'],
    ['Jeu', '🎮 🕹️ 🖥️ 💻 ⌨️ 🖱️ 🎧 🎯 🔫 💣 🗡️ ⚔️ 🛡️ 🏹 🧨 🚀 🏎️ 🚗 ⚽ 🏀 🎲 ♟️ 🧩 🐔 🐐 🦆 💾 📡 🔌 🐛'],
    ['Pause', '🍕 🍔 🍟 🌭 🥪 🌮 🍿 🍩 🍪 🍫 🍬 ☕ 🥤 🧃 🍺 🍻 💧 🛌 🚽 ⏰ ⏳ 🔜 👋 🌙']
  ].map(function (c) { return [c[0], c[1].split(' ')]; });
  var SHORT = { ':)': '🙂', ':-)': '🙂', ':D': '😄', ':-D': '😄', 'xD': '😆', 'XD': '😆', ';)': '😉', ';-)': '😉', ':P': '😛', ':p': '😛', ':(': '🙁', ':-(': '🙁', ":'(": '😢', ':o': '😮', ':O': '😮', '<3': '❤️', ':|': '😐', 'B)': '😎', '^^': '😊' };
  // « :) » → 🙂 seulement pour un symbole isolé (pas dans un lien ni un mot)
  var shortcuts = function (t) { return t.split(/(\s+)/).map(function (w) { return SHORT.hasOwnProperty(w) ? SHORT[w] : w; }).join(''); };
  var onlyEmoji = (function () { try { var r = new RegExp('^(?:\\p{Extended_Pictographic}|\\p{Emoji_Modifier}|\\u200d|\\ufe0f|\\s)+$', 'u'); return function (t) { return r.test(t) && Array.from(t.replace(/\s|\u200d|\ufe0f/g, '')).length <= 6; }; } catch (e) { return function () { return false; }; } })();
  var recent = function () { var r = ls.get(RECENT_KEY, []); return Array.isArray(r) ? r.slice(0, 16) : []; };
  function pushRecent(e) { var r = recent().filter(function (x) { return x !== e; }); r.unshift(e); ls.set(RECENT_KEY, r.slice(0, 16)); }

  /* ---------- son de notification (Web Audio : aucun fichier, fonctionne sans Internet) ---------- */
  var AC = window.AudioContext || window.webkitAudioContext, actx = null, lastDing = 0;
  var soundOn = function () { return ls.get(SOUND_KEY, true) !== false; };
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
      o.type = 'sine'; o.frequency.setValueAtTime(f, t);
      g.gain.setValueAtTime(0.0001, t); g.gain.exponentialRampToValueAtTime(1, t + 0.012); g.gain.exponentialRampToValueAtTime(0.0001, t + 0.28);
      o.connect(g); g.connect(master); o.start(t); o.stop(t + 0.3);
    });
    if (kind === 'mention' && navigator.vibrate) try { navigator.vibrate([60, 40, 60]); } catch (e) {}
  }

  /* ---------- interface ---------- */
  var fab = document.createElement('button');
  fab.type = 'button'; fab.className = 'ch-fab'; fab.hidden = true;
  fab.setAttribute('aria-haspopup', 'dialog'); fab.setAttribute('aria-expanded', 'false'); fab.setAttribute('aria-controls', 'ch-panel');
  fab.innerHTML = ICON.chat + '<span class="ch-fab-label">Chat</span><b class="ch-badge" hidden></b>';
  var panel = document.createElement('section');
  panel.className = 'ch-panel'; panel.id = 'ch-panel'; panel.hidden = true;
  panel.setAttribute('role', 'dialog'); panel.setAttribute('aria-label', 'Chat de la LAN');
  panel.innerHTML =
    '<header class="ch-head"><div class="ch-title">' + ICON.chat + '<div><strong>Chat de la LAN</strong><small class="ch-online"></small></div></div>' +
    '<div class="ch-tools"><button type="button" class="ch-sound"></button><button type="button" class="ch-x" aria-label="Fermer le chat">' + ICON.close + '</button></div></header>' +
    '<div class="ch-list" aria-live="polite" aria-relevant="additions"></div>' +
    '<button type="button" class="ch-jump" hidden>Nouveaux messages ↓</button>' +
    '<footer class="ch-foot"></footer>';
  document.body.appendChild(panel);
  document.body.appendChild(fab);
  var list = panel.querySelector('.ch-list'), foot = panel.querySelector('.ch-foot'), jump = panel.querySelector('.ch-jump'),
    onlineEl = panel.querySelector('.ch-online'), badge = fab.querySelector('.ch-badge'), soundBtn = panel.querySelector('.ch-sound');
  // Téléphone : onglet « Chat » dans la barre du bas (créée par mobile-nav.js), à la place de la bulle flottante
  var navBtn = null, navBadge = null;
  function addNav() {
    var bar = document.querySelector('.mnav');
    if (!bar || navBtn) return;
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
  soundBtn.addEventListener('click', function () { ls.set(SOUND_KEY, !soundOn()); syncSound(); unlock(); lastDing = 0; ding('test'); });

  function footer(editName) {
    var n = name();
    if (!S.on) { foot.innerHTML = '<p class="ch-note">Le chat est fermé par l’organisation.</p>'; return; }
    if (!n || editName) {
      foot.innerHTML = '<form class="ch-name-form"><label for="ch-name">Choisis ton pseudo pour écrire</label><div class="ch-row">' +
        '<input id="ch-name" name="n" maxlength="24" autocomplete="nickname" placeholder="Ton pseudo" value="' + esc(n) + '" required>' +
        '<button class="ch-btn">OK</button></div><p class="ch-err" role="alert"></p></form>';
      var i = foot.querySelector('input'); if (S.open) i.focus(); return;
    }
    foot.innerHTML = (DEMO ? '<p class="ch-demo"><b>Démo</b> ' + BOT + ' te répond, messages gardés sur cet appareil. <button type="button" class="ch-demo-reset">Vider</button></p>' +
      '<a class="ch-golan" href="' + esc(lanUrl()) + '">' + ICON.chat + '<span><b>Tu es à la LAN ?</b> Ouvre le site du serveur pour le chat en direct</span><i>' + esc(lanUrl().replace(/^http:\/\//, '').replace(/\/$/, '')) + '</i></a>' : '') +
      '<div class="ch-me">Tu écris en tant que <b style="--h:' + hue(n) + '">' + esc(n) + '</b> <button type="button" class="ch-rename">' + ICON.edit + 'Changer</button></div>' +
      '<div class="ch-emo" hidden role="dialog" aria-label="Emojis"></div>' +
      '<form class="ch-send"><button type="button" class="ch-emo-btn" aria-label="Insérer un emoji" aria-expanded="false">' + ICON.smile + '</button><input name="t" maxlength="300" autocomplete="off" placeholder="Écris un message…" aria-label="Message"><button class="ch-btn" aria-label="Envoyer">' + ICON.send + '</button></form><p class="ch-err" role="alert"></p>';
    if (S.open && matchMedia('(hover: hover)').matches) foot.querySelector('input').focus();
  }
  function err(t) { var e = foot.querySelector('.ch-err'); if (e) e.textContent = t || ''; }
  function picker(open) {
    var box = foot.querySelector('.ch-emo'), btn = foot.querySelector('.ch-emo-btn');
    if (!box) return;
    if (open === undefined) open = box.hidden;
    if (open) {
      var r = recent(), cats = (r.length ? [['Récents', r]] : []).concat(EMOJI);
      box.innerHTML = cats.map(function (c) {
        return '<p class="ch-emo-cat">' + c[0] + '</p><div class="ch-emo-grid">' + c[1].map(function (e) { return '<button type="button" data-emo="' + e + '" aria-label="' + e + '">' + e + '</button>'; }).join('') + '</div>';
      }).join('');
    }
    box.hidden = !open; btn.setAttribute('aria-expanded', String(open)); btn.classList.toggle('on', open);
  }
  function insert(e) {
    var i = foot.querySelector('.ch-send input');
    if (!i) return;
    var a = i.selectionStart == null ? i.value.length : i.selectionStart, b = i.selectionEnd == null ? a : i.selectionEnd;
    if (i.value.length - (b - a) + e.length > 300) return;
    i.value = i.value.slice(0, a) + e + i.value.slice(b);
    i.setSelectionRange(a + e.length, a + e.length);
    if (matchMedia('(hover: hover)').matches) i.focus();
    pushRecent(e);
  }

  function linkify(t) {
    var me = fold(name());
    var h = esc(t).replace(/\bhttps?:\/\/[^\s<]+[^\s<.,;:!?)»"']/g, function (u) { return '<a href="' + u + '" target="_blank" rel="noopener noreferrer">' + u + '</a>'; });
    return h.replace(/(^|\s)@([\wÀ-ÿ'-]{2,24})/g, function (m, sp, who) { return sp + '<mark class="' + (me && fold(who) === me ? 'ch-at me' : 'ch-at') + '">@' + who + '</mark>'; });
  }
  function nearBottom() { return list.scrollHeight - list.scrollTop - list.clientHeight < 80; }
  function render(stick) {
    var me = fold(name()), html = '', prev = null;
    if (!S.msgs.length) html = '<p class="ch-empty">Aucun message pour l’instant.<br>Dis bonjour à tout le monde !</p>';
    S.msgs.forEach(function (m) {
      var mine = !m.org && me && fold(m.name) === me;
      var day = new Date(m.at * 1000).toDateString();
      if (!prev || new Date(prev.at * 1000).toDateString() !== day) html += '<p class="ch-day">' + new Date(m.at * 1000).toLocaleDateString('fr-FR', { weekday: 'long', day: 'numeric', month: 'long' }) + '</p>';
      var grouped = prev && prev.name === m.name && !!prev.org === !!m.org && m.at - prev.at < 300 && new Date(prev.at * 1000).toDateString() === day;
      var cls = 'ch-msg' + (mine ? ' mine' : '') + (m.org ? ' org' : '') + (grouped ? ' cont' : '') + (me && !mine && fold(m.text).indexOf('@' + me) >= 0 ? ' ping' : '');
      html += '<div class="' + cls + '" style="--h:' + hue(m.name) + '">' +
        (grouped ? '' : '<div class="ch-meta"><b>' + esc(m.name) + '</b>' + (m.org ? '<span class="ch-tag">Orga</span>' : '') + '<time>' + hhmm(m.at) + '</time></div>') +
        '<p' + (onlyEmoji(m.text) ? ' class="big"' : '') + '>' + linkify(m.text) + '</p></div>';
      prev = m;
    });
    list.innerHTML = html;
    if (stick) { list.scrollTop = list.scrollHeight; jump.hidden = true; }
  }
  function unread() {
    var me = fold(name());
    var n = S.msgs.filter(function (m) { return m.id > S.seen && !(me && !m.org && fold(m.name) === me); }).length;
    badge.hidden = !n || S.open; badge.textContent = n > 9 ? '9+' : n;
    var t = document.title.replace(/^\(\d+\+?\) /, '');
    document.title = n && (!S.open || document.hidden) ? '(' + (n > 9 ? '9+' : n) + ') ' + t : t;
    fab.classList.toggle('has-new', !!n && !S.open);
    fab.setAttribute('aria-label', 'Ouvrir le chat' + (n && !S.open ? ' (' + n + ' nouveau' + (n > 1 ? 'x' : '') + ' message' + (n > 1 ? 's' : '') + ')' : ''));
    if (navBadge) { navBadge.hidden = badge.hidden; navBadge.textContent = badge.textContent; navBtn.setAttribute('aria-label', fab.getAttribute('aria-label') || 'Chat'); }
  }
  function markSeen() { if (S.open && S.last > S.seen) { S.seen = S.last; ls.set(SEEN_KEY, S.seen); } unread(); }

  /* ---------- serveur ---------- */
  function apply(d, forceStick, full) {
    if (!d || d.api !== 'annoeulan-chat') throw new Error('nojson');
    var wasOn = S.on, stick = forceStick || nearBottom(), changed = false;
    S.on = !!d.on; S.online = d.online || [];
    if (full) { changed = JSON.stringify(S.msgs) !== JSON.stringify(d.messages || []); S.msgs = (d.messages || []).slice(-200); }
    else {
      var have = {};
      S.msgs.forEach(function (m) { have[m.id] = 1; });
      var added = (d.messages || []).filter(function (m) { return !have[m.id]; });
      if (added.length) { S.msgs = S.msgs.concat(added).slice(-200); changed = true; }
      if (S.up && added.length) {
        var me = fold(name());
        var others = added.filter(function (m) { return m.org || !me || fold(m.name) !== me; });
        var mention = me && others.some(function (m) { return fold(m.text).indexOf('@' + me) >= 0; });
        var away = !S.open || document.hidden || !nearBottom();
        if (mention) ding('mention');
        else if (others.length && away) ding(others.some(function (m) { return m.org; }) ? 'org' : 'msg');
      }
    }
    // l'organisation a supprimé des messages : on recharge tout au prochain passage
    if (S.rev !== null && d.rev !== S.rev && !full) S.needFull = true;
    S.rev = d.rev;
    S.last = Math.max(full ? 0 : S.last, d.last);
    onlineEl.textContent = S.online.length ? S.online.length + ' en ligne : ' + S.online.slice(0, 6).join(', ') + (S.online.length > 6 ? '…' : '') : 'Personne d’autre pour l’instant';
    if (wasOn !== S.on) footer();
    if (!S.up) { S.up = true; fab.hidden = false; addNav(); document.documentElement.classList.add('has-chat'); footer(); render(true); }
    else if (changed || forceStick) { render(stick); if (!stick && changed) jump.hidden = false; }
    markSeen();
    if (S.needFull && !full) { clearTimeout(S.timer); S.timer = setTimeout(poll, 50); }
  }
  function req(body) {
    if (body) return fetch(API, { method: 'POST', body: body }).then(function (r) { return r.json(); });
    var full = !S.up || S.needFull;
    S.needFull = false;
    var url = API + '?since=' + (full ? 0 : S.last) + '&cid=' + encodeURIComponent(cid) + '&name=' + encodeURIComponent(name()) + '&t=' + Date.now();
    return fetch(url, { cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (d) { return { d: d, full: full }; });
  }
  // pendant la LAN : toutes les 2 s chat ouvert, 6 s fermé, 30 s onglet en arrière-plan ; sans serveur : on réessaie de temps en temps
  function poll() {
    clearTimeout(S.timer);
    if (DEMO) { if (!S.up) demo.init(); return; }
    if (location.protocol === 'file:') return;
    req().then(function (r) { S.fails = 0; apply(r.d, false, r.full); }).catch(function () {
      S.fails++;
      if (S.up && S.fails > 2) onlineEl.textContent = 'Connexion au serveur perdue… nouvelle tentative';
    }).then(function () {
      clearTimeout(S.timer);
      var wait = !S.up ? (S.fails < 3 ? 4000 : 120000) : document.hidden ? 30000 : S.open ? 2000 : 6000;
      S.timer = setTimeout(poll, S.needFull ? 50 : wait);
    });
  }
  document.addEventListener('visibilitychange', function () { if (!document.hidden && S.up) { poll(); unread(); } });

  /* ---------- actions ---------- */
  function setOpen(o) {
    S.open = o;
    panel.hidden = !o; fab.setAttribute('aria-expanded', String(o));
    if (navBtn) { navBtn.setAttribute('aria-expanded', String(o)); navBtn.classList.toggle('active', o); }
    document.documentElement.classList.toggle('ch-is-open', o);
    if (o) { footer(); render(true); poll(); } else (navBtn && navBtn.offsetParent ? navBtn : fab).focus({ preventScroll: true });
    markSeen();
  }
  fab.addEventListener('click', function () { setOpen(!S.open); });
  panel.querySelector('.ch-x').addEventListener('click', function () { setOpen(false); });
  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape' || !S.open) return;
    var box = foot.querySelector('.ch-emo');
    if (box && !box.hidden) { picker(false); var i = foot.querySelector('.ch-send input'); if (i) i.focus(); } else setOpen(false);
  });
  document.addEventListener('click', function (e) { if (!e.target.closest('.ch-emo, .ch-emo-btn')) picker(false); });
  jump.addEventListener('click', function () { list.scrollTop = list.scrollHeight; jump.hidden = true; });
  list.addEventListener('scroll', function () { if (nearBottom()) jump.hidden = true; }, { passive: true });
  foot.addEventListener('click', function (e) {
    if (e.target.closest('.ch-rename')) footer(true);
    if (e.target.closest('.ch-demo-reset')) demo.reset();
    if (e.target.closest('.ch-emo-btn')) picker();
    var em = e.target.closest('[data-emo]');
    if (em) insert(em.dataset.emo);
  });
  foot.addEventListener('submit', function (e) {
    e.preventDefault();
    var f = e.target;
    if (f.classList.contains('ch-name-form')) {
      var n = f.n.value.trim().replace(/\s+/g, ' ').slice(0, 24);
      if (n.length < 2) return err('2 caractères minimum.');
      if (/^(organisation|orga|admin|administrateur|annoeu'?lan)$/i.test(n)) return err('Ce pseudo est réservé à l’organisation.');
      ls.set(NAME_KEY, n); footer(); render(true); poll(); return;
    }
    var t = shortcuts(f.t.value.trim()).slice(0, 300);
    if (!t || S.busy) return;
    picker(false);
    if (DEMO) { f.t.value = ''; err(''); demo.send(t); return; }
    S.busy = true; f.querySelector('.ch-btn').disabled = true;
    var b = new URLSearchParams({ action: 'send', cid: cid, name: name(), text: t, since: S.last });
    req(b).then(function (d) {
      if (d.ok === false && d.error) { err(d.error); if (d.api) apply(d); return; }
      f.t.value = ''; err(''); apply(d, true);
    }, function () { err('Serveur de la LAN injoignable, réessaie.'); }).then(function () {
      S.busy = false; var btn = foot.querySelector('.ch-send .ch-btn'); if (btn) btn.disabled = false;
      var i = foot.querySelector('.ch-send input'); if (i) i.focus();
    });
  });

  /* ---------- mode démo (site en ligne) ---------- */
  var demo = {
    data: null, n: 0,
    save: function () { ls.set(DEMO_KEY, { seq: this.data.seq, msgs: this.data.msgs.slice(-100) }); },
    online: function () { return [BOT].concat(name() ? [name()] : []); },
    seed: function () {
      var now = Math.floor(Date.now() / 1000);
      this.data = { seq: 2, msgs: [
        { id: 1, name: 'Organisation', org: true, at: now, text: 'Bienvenue sur le chat de la LAN ! 🎮 Ici c’est une démo : pendant la LAN, tous les joueurs connectés au réseau se parlent en direct.' },
        { id: 2, name: BOT, at: now, text: 'Salut 👋 Écris-moi un message, je te réponds. Ferme le chat juste après pour entendre la notification 🔔 (pense à monter le son).' }
      ] };
      this.save();
    },
    init: function () {
      var d = ls.get(DEMO_KEY, null);
      if (d && Array.isArray(d.msgs) && d.msgs.length) this.data = d; else this.seed();
      apply({ api: 'annoeulan-chat', on: true, rev: 0, last: this.data.seq, messages: this.data.msgs, online: this.online() }, false, true);
    },
    push: function (m, stick) {
      m.id = ++this.data.seq; m.at = Math.floor(Date.now() / 1000);
      this.data.msgs.push(m); this.save();
      apply({ api: 'annoeulan-chat', on: true, rev: 0, last: this.data.seq, messages: [m], online: this.online() }, stick, false);
    },
    send: function (t) {
      var self = this;
      this.push({ name: name(), text: t }, true);
      var me = name(), q = /\?\s*$/.test(t), n = ++this.n;
      var R = ['GG 🔥', 'Carrément ! On lance une partie de CS ? 🔫', 'Je ramène les pizzas 🍕', 'Haha 😂', 'Bien vu 👀', 'Qui est chaud pour un Left 4 Dead ? 🧟', 'Ok, je te rejoins sur le serveur 🎮', 'Pause café ☕ et j’arrive'];
      var text = n % 2 === 0 ? '@' + me + ' ' + (q ? 'bonne question ! Demande à l’orga 😉' : 'tu viens jouer ? 🎮') : (q ? 'Bonne question 🤔 Sûrement oui !' : R[Math.floor(Math.random() * R.length)]);
      setTimeout(function () { self.push({ name: BOT, text: text }, false); }, 4000 + Math.random() * 1500);
    },
    reset: function () { this.seed(); this.n = 0; S.seen = 0; ls.set(SEEN_KEY, 0); apply({ api: 'annoeulan-chat', on: true, rev: 0, last: this.data.seq, messages: this.data.msgs, online: this.online() }, true, true); footer(); }
  };

  poll();
})();
