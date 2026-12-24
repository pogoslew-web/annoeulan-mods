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
  // jeton de l'appareil (32 caractères hexadécimaux), propre à ce site
  var dev = store.get('dev', '');
  if (!/^[a-f0-9]{32}$/.test(dev)) {
    var a = new Uint8Array(16);
    (window.crypto || window.msCrypto).getRandomValues(a);
    dev = Array.prototype.map.call(a, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
    store.set('dev', dev);
  }
  // ancien pseudo (avant la gestion par site) : proposé dans la fenêtre, jamais pris d'office
  var legacy = '';
  try { legacy = JSON.parse(localStorage.getItem('annoeulan-vote:name') || '""') || ''; } catch (e) {}

  var esc = function (s) { return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;'); };
  var fold = function (s) { return String(s || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, ''); };
  var size = function (b) { b = +b || 0; return b >= 1073741824 ? (b / 1073741824).toFixed(1).replace('.', ',') + ' Go' : b >= 1048576 ? Math.max(1, Math.round(b / 1048576)) + ' Mo' : Math.max(1, Math.round(b / 1024)) + ' Ko'; };
  var hue = function (s) { var h = 0; s = fold(s); for (var i = 0; i < s.length; i++) h = (h * 31 + s.charCodeAt(i)) % 360; return h; };

  /** Appel d'une API du site. params : objet (POST) ou null (GET). Rejette si le serveur ne répond pas en JSON. */
  function api(file, params, opt) {
    opt = opt || {};
    var url = new URL('api/' + file, ROOT);
    var init = { headers: { 'X-AL-Device': dev }, cache: 'no-store', credentials: 'same-origin' };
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
    var old = state.name;
    state = { name: d.name || '', banned: +d.banned || 0, muted: +d.muted || 0, reason: d.reason || '' };
    if (old !== state.name || true) listeners.forEach(function (f) { try { f(state); } catch (e) {} });
  }
  var lan = ONLINE_SITE ? Promise.resolve(false) : api('pseudo.php', null).then(function (d) { setState(d); return d.api === 'annoeulan-pseudo'; }, function () { return false; });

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
      '.al-modal-row button:disabled{opacity:.6;cursor:wait}';
    document.head.appendChild(s);
  }
  function askName(why) {
    if (pending) return pending;
    css();
    if (!modal) {
      modal = document.createElement('div');
      modal.className = 'al-modal';
      modal.hidden = true;
      modal.innerHTML = '<form class="al-modal-box" role="dialog" aria-modal="true" aria-labelledby="al-pseudo-t"><h2 id="al-pseudo-t">Ton pseudo</h2>' +
        '<p class="al-why"></p><input name="n" maxlength="20" autocomplete="nickname" required aria-label="Pseudo" placeholder="Ex. : Momo">' +
        '<p class="al-modal-err" role="alert"></p><div class="al-modal-row"><button type="button" class="al-cancel">Annuler</button><button class="al-ok">Valider</button></div></form>';
      document.body.appendChild(modal);
    }
    var f = modal.querySelector('form'), inp = f.n, err = f.querySelector('.al-modal-err'), ok = f.querySelector('.al-ok');
    f.querySelector('.al-why').textContent = (why ? why + ' ' : '') + 'Il sert partout sur ce site (chat, vote, tournois, commentaires) et personne d’autre ne peut le prendre. 2 à 20 caractères.';
    inp.value = state.name || legacy || '';
    err.textContent = '';
    modal.hidden = false;
    var back = document.activeElement;
    setTimeout(function () { inp.focus(); inp.select(); }, 30);
    pending = new Promise(function (resolve) {
      function close(v) { modal.hidden = true; f.onsubmit = null; modal.onclick = null; f.onkeydown = null; pending = null; if (back && back.focus) back.focus({ preventScroll: true }); resolve(v); }
      f.querySelector('.al-cancel').onclick = function () { close(''); };
      modal.onclick = function (e) { if (e.target === modal) close(''); };
      f.onkeydown = function (e) { if (e.key === 'Escape') { e.stopPropagation(); close(''); } };
      f.onsubmit = function (e) {
        e.preventDefault();
        var n = inp.value.trim().replace(/\s+/g, ' ');
        if (n.length < 2) { err.textContent = '2 caractères minimum.'; return; }
        ok.disabled = true; err.textContent = '';
        api('pseudo.php', { action: 'claim', name: n }).then(function (d) {
          setState(d);
          if (d.ok) close(d.name); else err.textContent = d.error || 'Pseudo refusé.';
        }, function () { err.textContent = 'Serveur de la LAN injoignable, réessaie.'; }).then(function () { ok.disabled = false; });
      };
    });
    return pending;
  }
  /** Garantit un pseudo : le renvoie tout de suite s'il existe, sinon ouvre la fenêtre ('' si annulé). */
  function ensureName(why) { return state.name ? Promise.resolve(state.name) : askName(why); }

  window.AL = {
    root: ROOT.href, store: store, dev: dev, api: api, lan: lan, online: ONLINE_SITE,
    esc: esc, fold: fold, size: size, hue: hue,
    me: function () { return state; },
    setMe: setState,
    onMe: function (f) { listeners.push(f); },
    askName: askName, ensureName: ensureName,
    lanUrl: function () {
      var e = document.querySelector('.srv-ip'), ip = (e && e.textContent.trim()) || store.get('lan-ip', '') || '169.254.1.10' + ROOT.pathname.replace(/\/$/, '');
      if (e) store.set('lan-ip', ip);
      return 'http://' + ip.replace(/^https?:\/\//, '').replace(/\/+$/, '').replace(/\/index\.html$/, '') + '/';
    }
  };
})();
