/*
 * Annoeu'LAN — socle commun (chargé avant chat.js, comments.js, vote.js, content.js).
 * - stockage propre à CE site (deux sites sur le même serveur ne mélangent plus pseudos ni réglages)
 * - identité de l'appareil : jeton secret aléatoire envoyé au serveur (en-tête X-AL-Device)
 * - pseudo unique par site (api/pseudo.php), fenêtre « Choisis ton pseudo » partagée par tout le site
 * - AL.lan : promesse « le serveur de la LAN répond » (false sur le site en ligne)
 */
(function () {
  'use strict';
  if (window.AL) return;
  var me = document.currentScript;
  var ROOT = new URL('../', me ? me.src : location.href);
  var PREFIX = 'al:' + ROOT.pathname + ':';
  var store = {
    get: function (k, d) { try { var v = localStorage.getItem(PREFIX + k); return v === null ? d : JSON.parse(v); } catch (e) { return d; } },
    set: function (k, v) { try { localStorage.setItem(PREFIX + k, JSON.stringify(v)); } catch (e) {} },
    del: function (k) { try { localStorage.removeItem(PREFIX + k); } catch (e) {} }
  };
  // jeton de l'appareil (32 caractères hexadécimaux), COMMUN à tous les sites du serveur (le registre des pseudos l'est aussi) :
  // gardé dans le navigateur d'une LAN à l'autre. Les anciens jetons propres à un site sont envoyés une fois (X-AL-Prev)
  // pour que le serveur rattache leur pseudo à ce jeton, puis effacés.
  var HEX = /^[a-f0-9]{32}$/, GKEY = 'al:appareil', prev = [], dev = '';
  try { dev = localStorage.getItem(GKEY) || ''; } catch (e) {}
  try {
    for (var i = 0; i < localStorage.length; i++) {
      var k = localStorage.key(i);
      if (/^al:.*:dev$/.test(k)) { var v = ''; try { v = JSON.parse(localStorage.getItem(k)); } catch (e) {} if (HEX.test(v) && v !== dev && prev.indexOf(v) < 0) prev.push(v); }
    }
  } catch (e) {}
  if (!HEX.test(dev)) dev = store.get('dev', '');                    // le jeton de CE site devient le jeton commun
  if (!HEX.test(dev)) {
    var a = new Uint8Array(16);
    (window.crypto || window.msCrypto).getRandomValues(a);
    dev = Array.prototype.map.call(a, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
  }
  prev = prev.filter(function (t) { return t !== dev; }).slice(0, 6);
  try { localStorage.setItem(GKEY, dev); } catch (e) {}
  function forgetPrev() { try { for (var i = localStorage.length - 1; i >= 0; i--) { var k = localStorage.key(i); if (/^al:.*:dev$/.test(k)) localStorage.removeItem(k); } } catch (e) {} prev = []; }
  // ancien pseudo (avant la gestion par site) : proposé dans la fenêtre, jamais pris d'office
  var legacy = '';
  try { legacy = JSON.parse(localStorage.getItem('annoeulan-vote:name') || '""') || localStorage.getItem('al:pseudo') || ''; } catch (e) {}

  var esc = function (s) { return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;'); };
  var fold = function (s) { return String(s || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, ''); };
  var size = function (b) { b = +b || 0; return b >= 1073741824 ? (b / 1073741824).toFixed(1).replace('.', ',') + ' Go' : b >= 1048576 ? Math.max(1, Math.round(b / 1048576)) + ' Mo' : Math.max(1, Math.round(b / 1024)) + ' Ko'; };
  var hue = function (s) { var h = 0; s = fold(s); for (var i = 0; i < s.length; i++) h = (h * 31 + s.charCodeAt(i)) % 360; return h; };

  /** Appel d'une API du site. params : objet (POST) ou null (GET). Rejette si le serveur ne répond pas en JSON. */
  function api(file, params, opt) {
    opt = opt || {};
    var url = new URL('api/' + file, ROOT);
    var init = { headers: { 'X-AL-Device': dev }, cache: 'no-store', credentials: 'same-origin' };
    if (prev.length && file === 'pseudo.php') init.headers['X-AL-Prev'] = prev.join(',');
    if (opt.query) Object.keys(opt.query).forEach(function (k) { url.searchParams.set(k, opt.query[k]); });
    if (params) {
      init.method = 'POST';
      if (params instanceof FormData || params instanceof URLSearchParams) init.body = params;
      else { var b = new URLSearchParams(); Object.keys(params).forEach(function (k) { var v = params[k]; if (Array.isArray(v)) v.forEach(function (x) { b.append(k + '[]', x); }); else if (v != null) b.append(k, v); }); init.body = b; }
    }
    if (opt.signal) init.signal = opt.signal;
    return fetch(url.href, init).then(function (r) {
      return r.text().then(function (t) {
        var d; try { d = JSON.parse(t); } catch (e) {
          // site désactivé par l'organisateur pendant que la page est ouverte : on affiche sa page (qui revient seule)
          if (r.status === 403 && t.indexOf('site-desactive') > 0 && !api.off) { api.off = 1; location.reload(); }
          var err = new Error('nojson'); err.offline = true; throw err;
        }
        d._status = r.status;
        return d;
      });
    });
  }

  /* ---------- le serveur de la LAN répond-il ? ---------- */
  var ONLINE_SITE = /(^|\.)github\.io$/.test(location.hostname) || location.protocol === 'file:';
  var state = { name: '', banned: 0, muted: 0, reason: '' };
  var listeners = [];
  function setState(d) {
    if (!d || d.api !== 'annoeulan-pseudo') return;
    state = { name: d.name || '', protected: d.protected === undefined ? state.protected : !!d.protected, banned: +d.banned || 0, muted: +d.muted || 0, reason: d.reason || '' };
    keepName();
    listeners.forEach(function (f) { try { f(state); } catch (e) {} });
  }
  /* pseudo donné aux jeux du navigateur (page /teeworlds) : celui du site. Changé dans le jeu, il y reste, jusqu'au
     prochain changement sur le site. */
  function keepName() {
    if (!state.name) return;
    try { if (localStorage.getItem('al:pseudo-site') !== state.name) { localStorage.setItem('al:pseudo-site', state.name); localStorage.setItem('al:pseudo', state.name); } } catch (e) {}
  }
  var lan = ONLINE_SITE ? Promise.resolve(false) : api('pseudo.php', null).then(function (d) { if (d.api === 'annoeulan-pseudo') forgetPrev(); setState(d); nudge(); return d.api === 'annoeulan-pseudo'; }, function () { return false; });
  /* pseudo créé avant les codes secrets : la fenêtre s'ouvre (une fois par visite) pour ajouter le code, obligatoire pour écrire */
  function nudge() {
    firstName();
    if (!state.name || state.protected || window.top !== window) return;
    try { if (sessionStorage.getItem('al-nudge')) return; sessionStorage.setItem('al-nudge', '1'); } catch (e) {}
    askName('Chaque pseudo est maintenant protégé par un code secret : ajoute le tien pour garder « ' + state.name + ' » d’une LAN à l’autre.');
  }


  /* première visite de la liste des jeux : le pseudo est demandé une seule fois, il sert ensuite partout (jeux du navigateur compris) */
  function firstName() {
    var v = document.getElementById('view-games');
    if (state.name || !v || window.top !== window) return;
    var ask = function () {
      if (state.name || !v.classList.contains('active')) return;
      try { if (sessionStorage.getItem('al-first')) return; sessionStorage.setItem('al-first', '1'); } catch (e) { return; }
      askName('Il servira aussi dans les jeux qui se jouent dans le navigateur, sans te le redemander.');
    };
    ask();
    if (window.MutationObserver) new MutationObserver(ask).observe(v, { attributes: true, attributeFilter: ['class'] });
  }

  /* ---------- fenêtre « Choisis ton pseudo » ---------- */
  var modal = null, pending = null;
  function css() {
    if (document.getElementById('al-core-css')) return;
    var s = document.createElement('style');
    s.id = 'al-core-css';
    s.textContent =
      '.al-modal{position:fixed;inset:0;z-index:3000;display:flex;align-items:center;justify-content:center;padding:16px;background:rgba(5,7,12,.72);backdrop-filter:blur(4px)}' +
      '.al-modal[hidden]{display:none}' +
      '.al-modal-box{width:min(400px,100%);background:#121722;border:1px solid rgba(255,255,255,.12);border-radius:16px;padding:22px;color:#e6e9ef;font:15px/1.5 "Segoe UI",Arial,sans-serif;box-shadow:0 24px 60px rgba(0,0,0,.6)}' +
      '.al-modal-box h2{margin:0 0 6px;font-size:19px}.al-modal-box p{margin:0 0 14px;color:#a3abbb;font-size:14px}' +
      '.al-modal-box input{width:100%;box-sizing:border-box;padding:11px 13px;border-radius:10px;border:1px solid rgba(255,255,255,.16);background:#0b0e14;color:#fff;font:inherit;font-size:16px}' +
      '.al-modal-box input:focus{outline:2px solid var(--ch-a,#7aa2ff);outline-offset:1px}' +
      '.al-modal-err{min-height:20px;margin:8px 0 0!important;color:#f87171!important;font-size:13px!important}' +
      '.al-modal-row{display:flex;gap:10px;justify-content:flex-end;margin-top:12px}' +
      '.al-modal-row button{padding:10px 18px;border-radius:10px;border:1px solid rgba(255,255,255,.14);background:transparent;color:#e6e9ef;font:600 14px "Segoe UI",Arial,sans-serif;cursor:pointer}' +
      '.al-modal-row .al-ok{background:var(--ch-a,#7aa2ff);border-color:transparent;color:#0b0e14}' +
      '.al-modal-row button:disabled{opacity:.6;cursor:wait}.al-modal-row{align-items:center}.al-modal-row .al-alt{padding:8px 0;border:0;color:var(--ch-a,#7aa2ff);text-decoration:underline}' +
      '.al-f{display:block;margin:0 0 10px}.al-f[hidden]{display:none}.al-f span{display:block;margin:0 0 4px;font-size:13px;color:#c5ccd8;font-weight:600}' +
      '.al-show{display:flex;align-items:center;gap:6px;font-size:13px;color:#a3abbb;cursor:pointer}.al-show input{width:auto}' +
      '.al-hint{margin:8px 0 0!important;font-size:12.5px!important;color:#8b93a5!important}' +
      '.al-me-badge{display:inline-flex;align-items:center;gap:7px;max-width:220px;height:34px;padding:0 12px 0 4px;border-radius:999px;border:1px solid rgba(255,255,255,.14);background:rgba(255,255,255,.04);color:inherit;font:600 13px/1 inherit;cursor:pointer;white-space:nowrap;flex:none}' +
      '.top-inner .al-me-badge{margin-left:auto}.al-me-badge:hover{border-color:var(--ch-a,#7aa2ff)}.al-me-badge span{overflow:hidden;text-overflow:ellipsis}.al-me-badge small{font-size:11px}' +
      '.al-me-av{display:grid;place-items:center;width:26px;height:26px;border-radius:50%;font-style:normal;font-weight:700;font-size:12px;background:hsl(var(--h,220) 45% 32%);color:#fff;flex:none}' +
      '.al-me-badge.empty .al-me-av{background:rgba(255,255,255,.12)}.al-me-badge.warn{border-color:rgba(251,191,36,.55)}.al-me-warn{color:#fbbf24}' +
      'html[data-theme=light] .al-me-badge{border-color:rgba(0,0,0,.15);background:#fff}' +
      '@media (max-width:1100px){.al-me-badge{padding:0 3px;gap:0}.al-me-badge span,.al-me-badge small{display:none}.al-me-badge.warn .al-me-av{box-shadow:0 0 0 2px #fbbf24}}' +
      '.al-toast{position:fixed;left:50%;bottom:22px;transform:translateX(-50%);z-index:2500;max-width:min(460px,92vw);display:flex;flex-direction:column;gap:3px;text-align:left;padding:12px 16px;border-radius:12px;border:1px solid var(--ch-a,#7aa2ff);background:#121722;color:#e6e9ef;font:14px/1.4 "Segoe UI",Arial,sans-serif;cursor:pointer;box-shadow:0 12px 30px rgba(0,0,0,.5)}.al-toast span{color:#a3abbb;font-size:13px}';
    document.head.appendChild(s);
  }
  function askName(why, mode) {
    if (pending) return pending;
    css();
    if (!modal) {
      modal = document.createElement('div');
      modal.className = 'al-modal';
      modal.hidden = true;
      modal.innerHTML = '<form class="al-modal-box" role="dialog" aria-modal="true" aria-labelledby="al-pseudo-t" autocomplete="off"><h2 id="al-pseudo-t">Ton pseudo</h2>' +
        '<p class="al-why"></p>' +
        '<label class="al-f al-f-n"><span>Pseudo</span><input name="n" maxlength="20" autocomplete="nickname" placeholder="Ex. : Momo"></label>' +
        '<label class="al-f al-f-o"><span>Code secret actuel</span><input name="o" type="password" maxlength="32" autocomplete="current-password"></label>' +
        '<label class="al-f al-f-c"><span class="al-c-l">Code secret</span><input name="c" type="password" maxlength="32" autocomplete="new-password" placeholder="4 caractères minimum"></label>' +
        '<label class="al-show"><input type="checkbox" name="s"> Afficher les codes</label>' +
        '<p class="al-hint"></p><p class="al-modal-err" role="alert"></p>' +
        '<div class="al-modal-row"><button type="button" class="al-alt"></button><span style="flex:1"></span><button type="button" class="al-cancel">Annuler</button><button class="al-ok">Valider</button></div></form>';
      document.body.appendChild(modal);
    }
    var f = modal.querySelector('form'), err = f.querySelector('.al-modal-err'), ok = f.querySelector('.al-ok'), alt = f.querySelector('.al-alt');
    var back = document.activeElement;
    function setup(m) {
      mode = m;
      var has = !!state.name, prot = !!state.protected;
      f.querySelector('.al-f-n').hidden = m === 'code';
      f.querySelector('.al-f-o').hidden = m !== 'code' || !prot;
      f.querySelector('.al-c-l').textContent = m === 'code' ? 'Nouveau code secret' : m === 'recover' ? 'Code secret de ce pseudo' : has && prot ? 'Code secret (facultatif)' : 'Code secret';
      f.querySelector('#al-pseudo-t').textContent = m === 'code' ? 'Code secret de « ' + state.name + ' »' : m === 'recover' ? 'Récupérer mon pseudo' : has ? 'Ton pseudo' : 'Choisis ton pseudo';
      f.querySelector('.al-why').textContent = m === 'code' ? 'Le code protège ton pseudo : personne ne peut le prendre ni l’utiliser sans lui.'
        : m === 'recover' ? 'Tu as déjà un pseudo protégé (autre appareil, autre navigateur, historique effacé) ? Entre-le avec son code secret pour le retrouver ici.'
        : (why ? why + ' ' : '') + 'Il est unique sur le serveur de la LAN, gardé d’une LAN à l’autre, et sert partout (chat, vote, tournois, commentaires).';
      f.querySelector('.al-hint').textContent = m === 'code' ? '4 à 32 caractères. Note-le bien : l’organisation peut le réinitialiser si tu l’oublies.'
        : m === 'recover' ? 'Après 5 codes faux, il faut attendre 15 minutes.'
        : has && prot ? 'Ton pseudo est protégé par ton code secret. Pour changer de pseudo, le code n’est pas nécessaire.'
        : has ? 'Ajoute un code secret (4 à 32 caractères) pour protéger ton pseudo : personne ne pourra le prendre, et tu le retrouveras sur un autre appareil.'
        : 'Le code secret (4 à 32 caractères) protège ton pseudo : personne d’autre ne peut le prendre, et tu le retrouves sur un autre appareil avec « Récupérer mon pseudo ».';
      alt.textContent = m === 'claim' ? (has && prot ? 'Changer mon code' : 'Récupérer mon pseudo') : 'Retour';
      alt.hidden = m === 'claim' && has && !prot;
      f.n.value = m === 'recover' ? '' : (state.name || legacy || '');
      f.c.value = ''; f.o.value = ''; err.textContent = '';
      var i = m === 'code' ? (prot ? f.o : f.c) : f.n; i.focus(); if (i.select) i.select();
    }
    f.s.onchange = function () { f.c.type = f.o.type = f.s.checked ? 'text' : 'password'; };
    alt.onclick = function () { setup(mode === 'claim' ? (state.name && state.protected ? 'code' : 'recover') : 'claim'); };
    modal.hidden = false;
    setup(mode || 'claim');
    pending = new Promise(function (resolve) {
      function close(v) { modal.hidden = true; f.onsubmit = null; modal.onclick = null; f.onkeydown = null; pending = null; if (back && back.focus) back.focus({ preventScroll: true }); resolve(v); }
      f.querySelector('.al-cancel').onclick = function () { close(''); };
      modal.onclick = function (e) { if (e.target === modal) close(''); };
      f.onkeydown = function (e) { if (e.key === 'Escape') { e.stopPropagation(); close(''); } };
      f.onsubmit = function (e) {
        e.preventDefault();
        var n = f.n.value.trim().replace(/\s+/g, ' '), c = f.c.value;
        if (mode !== 'code' && n.length < 2) { err.textContent = 'Pseudo : 2 caractères minimum.'; return; }
        var needCode = mode !== 'claim' || !state.protected;
        if (needCode && c.length < 4) { err.textContent = 'Code secret : 4 caractères minimum.'; f.c.focus(); return; }
        ok.disabled = true; err.textContent = '';
        var req = mode === 'code' ? { action: 'code', old: f.o.value, 'new': c } : { action: 'claim', name: n, code: c, recover: mode === 'recover' ? '1' : '' };
        api('pseudo.php', req).then(function (d) {
          setState(d);
          if (d.ok) { if (d.notice && mode !== 'claim') alert(d.notice); close(d.name); }
          else {
            err.textContent = d.error || 'Pseudo refusé.';
            if (/déjà pris et protégé/.test(d.error || '') && mode === 'claim') { var keep = n; setup('recover'); f.n.value = keep; err.textContent = d.error; f.c.focus(); }
          }
        }, function () { err.textContent = 'Serveur de la LAN injoignable, réessaie.'; }).then(function () { ok.disabled = false; });
      };
    });
    return pending;
  }
  /** Garantit un pseudo protégé : le renvoie tout de suite, sinon ouvre la fenêtre (choix du pseudo ou ajout du code ; '' si annulé). */
  function ensureName(why) { return state.name && state.protected ? Promise.resolve(state.name) : askName(why); }

  /* ---------- badge « mon pseudo » dans la barre du haut (toutes les pages) ---------- */
  function badge() {
    if (ONLINE_SITE) return;
    var host = document.querySelector('.sidebar') || document.querySelector('.top-inner');
    if (!host) return;
    css();
    var b = document.querySelector('.al-me-badge');
    if (!b) {
      b = document.createElement('button');
      b.type = 'button'; b.className = 'al-me-badge';
      b.addEventListener('click', function () { askName('', state.name && !state.protected ? 'claim' : undefined); });
      var th = host.querySelector('.dv-theme-btn');
      if (th) host.insertBefore(b, th); else host.appendChild(b);
    }
    var n = state.name, h = hue(n || '?');
    b.classList.toggle('warn', !!n && !state.protected);
    b.classList.toggle('empty', !n);
    b.setAttribute('aria-label', n ? 'Mon pseudo : ' + n : 'Choisir mon pseudo');
    b.title = !n ? 'Choisir ton pseudo, ou récupérer celui que tu as déjà (avec son code secret)'
      : state.protected ? 'Ton pseudo, protégé par ton code secret : clic pour le changer ou changer le code'
      : 'Ton pseudo n’est pas protégé : clic pour ajouter un code secret';
    b.innerHTML = !n ? '<i class="al-me-av">?</i><span>Choisir mon pseudo</span>'
      : '<i class="al-me-av" style="--h:' + h + '">' + esc(Array.from(n)[0] || '?').toUpperCase() + '</i><span>' + esc(n) + '</span>' + (state.protected ? '<small aria-label="protégé">🔒</small>' : '<small class="al-me-warn">à protéger</small>');
  }
  listeners.push(badge);
  lan.then(function (ok) { if (ok) { if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', badge); else badge(); } });

  /* Fiches des jeux préchargées quand la souris s'arrête sur leur lien (ou au premier appui) : la page est déjà
     là au clic. Uniquement les pages du site, une fois chacune, jamais pendant un téléchargement de jeu. */
  (function () {
    var done = {}, t = 0;
    var ok = document.createElement('link').relList;
    if (!ok || !ok.supports || !ok.supports('prefetch')) return;
    function link(e) { var a = e.target && e.target.closest && e.target.closest('a[href]'); return a && /(^|\/)fiches\/[a-z0-9._-]+\.html$/.test(a.getAttribute('href')) ? a : null; }
    function go(a) {
      var u = a.href.split('#')[0];
      if (done[u] || u.indexOf(location.origin) !== 0 || u === location.href.split('#')[0]) return;
      done[u] = 1;
      var l = document.createElement('link'); l.rel = 'prefetch'; l.href = u; document.head.appendChild(l);
    }
    document.addEventListener('mouseover', function (e) { var a = link(e); clearTimeout(t); if (a) t = setTimeout(function () { go(a); }, 65); }, { passive: true });
    document.addEventListener('mousedown', function (e) { var a = link(e); if (a) go(a); }, { passive: true });
  })();

  window.AL = {
    root: ROOT.href, store: store, dev: dev, api: api, lan: lan, online: ONLINE_SITE,
    esc: esc, fold: fold, size: size, hue: hue,
    me: function () { return state; },
    protect: function () { return askName('', state.name && state.protected ? 'code' : 'claim'); },
    setMe: setState,
    onMe: function (f) { listeners.push(f); },
    askName: askName, ensureName: ensureName,
    lanUrl: function () {
      var e = document.querySelector('.srv-ip'), ip = (e && e.textContent.trim()) || store.get('lan-ip', '') || location.host + ROOT.pathname.replace(/\/$/, '');
      if (e) store.set('lan-ip', ip);
      return 'http://' + ip.replace(/^https?:\/\//, '').replace(/\/+$/, '').replace(/\/index\.html$/, '') + '/';
    }
  };
})();
