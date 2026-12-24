/* Annoeu'LAN — panneau d'administration en ligne (GitHub Pages).
 *
 * Le site en ligne est statique : le contenu géré ici est enregistré dans content/site.json,
 * directement dans le dépôt GitHub, et le site se met à jour tout seul en une minute environ.
 *
 * Sécurité : seul un jeton GitHub ayant le droit d'écrire dans le dépôt permet de publier.
 * Ce jeton est chiffré dans le navigateur (AES-GCM, clé dérivée du code par PBKDF2) et
 * n'est jamais enregistré en clair : sans le code, il est inutilisable. 5 codes faux = 5 min de blocage.
 */
(function () {
  'use strict';

  var REPO = 'pogoslew-web/annoeulan-mods';
  var BRANCH = 'main';
  var FILE = 'content/site.json';
  var API = 'https://api.github.com/repos/' + REPO;
  var STORE = 'annoeulan-mods-admin:v1';
  var MAX_FAILS = 5, LOCK_MS = 5 * 60 * 1000, IDLE_MS = 30 * 60 * 1000, ITER = 310000;

  var STATUS = { '': 'Comme sur le site', dispo: 'Disponible', soon: 'À venir', off: 'Indisponible', bug: 'Bug signalé', hidden: 'Masqué' };
  var ORIG = { dispo: 'Disponible', soon: 'À venir', off: 'Indisponible', bug: 'Bug signalé', missing: 'Fichier manquant' };
  var TSTATUS = { open: 'Inscriptions ouvertes', closed: 'Inscriptions fermées', running: 'En cours', done: 'Terminé' };
  var NAV = { dashboard: 'Tableau de bord', announce: 'Annonce', news: 'Actualités', tournaments: 'Tournois', games: 'Jeux', suggestions: 'Suggestions', rules: 'Règles', settings: 'Réglages' };

  var app = document.getElementById('app');
  var enc = new TextEncoder(), dec = new TextDecoder();
  var token = null, site = null, sha = null, catalog = [], orig = { news: [], rules: [], suggestions: [] };
  var SST = { '': 'En attente', ok: 'Retenu', added: 'Ajouté au catalogue', no: 'Refusé (masqué)' };
  var page = 'dashboard', editId = '', flashMsg = null, busy = false, lastAct = Date.now(), history = null;

  /* ---------- outils ---------- */
  function esc(t) { return String(t == null ? '' : t).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function uid() { return Array.prototype.map.call(crypto.getRandomValues(new Uint8Array(8)), function (b) { return ('0' + b.toString(16)).slice(-2); }).join(''); }
  function clone(o) { return JSON.parse(JSON.stringify(o)); }
  function clip(v, n) { return String(v == null ? '' : v).replace(/\r/g, '').trim().slice(0, n); }
  function today() { var d = new Date(); return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2); }
  function frDate(iso) { var p = String(iso || '').split('-'); return p.length === 3 ? p[2] + '/' + p[1] + '/' + p[0] : iso; }
  function frDateTime(s) { var d = new Date(s); return isNaN(d) ? '' : d.toLocaleDateString('fr-FR', { day: '2-digit', month: '2-digit' }) + ' ' + d.toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' }); }
  function opts(list, sel) { return Object.keys(list).map(function (k) { return '<option value="' + esc(k) + '"' + (String(k) === String(sel == null ? '' : sel) ? ' selected' : '') + '>' + esc(list[k]) + '</option>'; }).join(''); }
  function toB64(u8) { var s = ''; for (var i = 0; i < u8.length; i += 0x8000) s += String.fromCharCode.apply(null, u8.subarray(i, i + 0x8000)); return btoa(s); }
  function fromB64(s) { var b = atob(String(s).replace(/\s/g, '')), u = new Uint8Array(b.length); for (var i = 0; i < b.length; i++) u[i] = b.charCodeAt(i); return u; }
  function lower(s) { return String(s).toLowerCase(); }

  /* ---------- stockage local chiffré ---------- */
  function readStore() { try { return JSON.parse(localStorage.getItem(STORE) || 'null'); } catch (e) { return null; } }
  function writeStore(s) { localStorage.setItem(STORE, JSON.stringify(s)); }
  function deriveKey(code, salt) {
    return crypto.subtle.importKey('raw', enc.encode(code), 'PBKDF2', false, ['deriveKey']).then(function (base) {
      return crypto.subtle.deriveKey({ name: 'PBKDF2', salt: salt, iterations: ITER, hash: 'SHA-256' }, base, { name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']);
    });
  }
  function seal(tok, code) {
    var salt = crypto.getRandomValues(new Uint8Array(16)), iv = crypto.getRandomValues(new Uint8Array(12));
    return deriveKey(code, salt).then(function (k) { return crypto.subtle.encrypt({ name: 'AES-GCM', iv: iv }, k, enc.encode(tok)); })
      .then(function (ct) { return { salt: toB64(salt), iv: toB64(iv), ct: toB64(new Uint8Array(ct)) }; });
  }
  function unseal(box, code) {
    return deriveKey(code, fromB64(box.salt)).then(function (k) { return crypto.subtle.decrypt({ name: 'AES-GCM', iv: fromB64(box.iv) }, k, fromB64(box.ct)); })
      .then(function (pt) { return dec.decode(pt); });
  }

  /* ---------- GitHub ---------- */
  function gh(path, opt, tok) {
    opt = opt || {};
    var headers = { Accept: 'application/vnd.github+json', 'X-GitHub-Api-Version': '2022-11-28', Authorization: 'Bearer ' + (tok || token) };
    if (opt.body) headers['Content-Type'] = 'application/json';
    return fetch(API + path, { method: opt.method || 'GET', body: opt.body, headers: headers, cache: 'no-store' }).then(function (r) {
      return r.text().then(function (t) {
        var d = null; try { d = JSON.parse(t); } catch (e) {}
        if (!r.ok) {
          var msg = (d && d.message) || ('Erreur ' + r.status);
          if (r.status === 401) msg = 'Jeton GitHub refusé (expiré ou supprimé). Enregistre un nouveau jeton dans Réglages → Cet appareil.';
          else if (r.status === 403 && opt.method === 'PUT') msg = 'Le jeton n’a pas le droit d’écrire dans le dépôt : il faut la permission « Contents : Read and write » sur ' + REPO + '.';
          else if (r.status === 403) msg = 'Accès refusé par GitHub (' + msg + ').';
          var err = new Error(msg); err.status = r.status; err.data = d; throw err;
        }
        return d;
      });
    }, function () { throw new Error('GitHub injoignable : vérifie ta connexion Internet.'); });
  }
  function defaults() {
    return { announcement: { on: false, text: '', level: 'info' }, news: null, rules: null, games: {}, tournaments: [], suggestions: null,
      settings: { server_ip: '', vote_admin_only: false, next_lan: '', lan_name: '' } };
  }
  function normalize(d) {
    var def = defaults(), out = {};
    d = d && typeof d === 'object' ? d : {};
    Object.keys(def).forEach(function (k) { out[k] = d[k] === undefined ? def[k] : d[k]; });
    out.announcement = Object.assign({}, def.announcement, out.announcement || {});
    out.settings = Object.assign({}, def.settings, out.settings || {});
    if (!out.games || Array.isArray(out.games)) out.games = {};
    if (!Array.isArray(out.tournaments)) out.tournaments = [];
    out.tournaments.forEach(function (t) {
      t.players = (t.players || []).map(function (p) { return typeof p === 'string' ? { name: p, at: Math.floor(Date.now() / 1000) } : p; });
    });
    return out;
  }
  function loadRemote() {
    return gh('/contents/' + FILE + '?ref=' + BRANCH).then(function (d) {
      sha = d.sha;
      site = normalize(JSON.parse(dec.decode(fromB64(d.content))));
    }, function (e) {
      if (e.status !== 404) throw e;
      sha = null; site = normalize({});
    });
  }
  function publishBody(d, msg) {
    var out = Object.assign({ api: 'annoeulan-site', version: 1, static: true, updated: new Date().toISOString() }, d);
    var body = { message: 'Admin : ' + msg, content: toB64(enc.encode(JSON.stringify(out, null, 2) + '\n')), branch: BRANCH };
    if (sha) body.sha = sha;
    return JSON.stringify(body);
  }
  /* Applique une modification sur une copie du contenu, puis publie. En cas de conflit
   * (contenu modifié depuis un autre appareil), recharge et réapplique une fois. */
  function save(msg, mutate, onOk) {
    if (busy) return Promise.resolve(false);
    var attempt = function (retried) {
      var draft = clone(site);
      var err = mutate(draft);
      if (typeof err === 'string') { busy = false; flash('err', err); render(); return Promise.resolve(false); }
      return gh('/contents/' + FILE, { method: 'PUT', body: publishBody(draft, msg) }).then(function (d) {
        busy = false;
        sha = d.content.sha; site = draft; history = null;
        if (onOk) onOk();
        flash('ok', msg + ' — publié. Visible sur le site d’ici une minute environ.');
        render();
        return true;
      }, function (e) {
        if ((e.status === 409 || e.status === 422) && !retried) return loadRemote().then(function () { return attempt(true); });
        busy = false; flash('err', e.message); render();
        return false;
      });
    };
    busy = true; setBusy(true);
    return attempt(false).catch(function (e) { busy = false; flash('err', e.message); render(); return false; });
  }
  function setBusy(on) { [].forEach.call(app.querySelectorAll('main button'), function (b) { b.disabled = on; }); var m = app.querySelector('.busy'); if (m) m.hidden = !on; }

  /* ---------- contenu d'origine du site (index.html) ---------- */
  function loadIndex() {
    return fetch('index.html', { cache: 'no-store' }).then(function (r) { return r.text(); }).then(function (html) {
      var doc = new DOMParser().parseFromString(html.replace(/\son[a-z]+\s*=/gi, ' data-off='), 'text/html');
      catalog = [];
      [['view-games', 'lan'], ['view-solo-games', 'solo']].forEach(function (v) {
        [].forEach.call(doc.querySelectorAll('#' + v[0] + ' .game-card'), function (c) {
          var a = c.querySelector('a[href^="fiches/"]'); if (!a) return;
          var id = a.getAttribute('href').replace(/^fiches\//, '').replace(/\.html$/, '');
          var h = c.querySelector('h2'), t = c.innerHTML, st = 'dispo';
          if (c.querySelector('.sb-upcoming') || t.indexOf('Bientôt disponible') >= 0) st = 'soon';
          if (/<\/svg>\s*Indisponible/.test(t)) st = 'off';
          if (c.querySelector('.sb-bug')) st = 'bug';
          if (c.querySelector('.missing-badge')) st = 'missing';
          catalog.push({ id: id, name: (h ? h.textContent : id).trim(), cat: v[1], state: st });
        });
      });
      orig.news = [].map.call(doc.querySelectorAll('#view-home .news-item'), function (n) {
        var d = (n.querySelector('.news-date') || {}).textContent || '', p = d.trim().split('/');
        return { id: uid(), date: p.length === 3 ? p[2] + '-' + p[1] + '-' + p[0] : today(), title: ((n.querySelector('strong') || {}).textContent || '').trim(),
          text: ((n.querySelector('p') || {}).textContent || '').replace(/\\n/g, '\n').trim(), pinned: false };
      });
      orig.suggestions = [].map.call(doc.querySelectorAll('.sugg-item[data-sid]'), function (it) {
        var id = it.getAttribute('data-sid'), t = /^s_(\d{9,11})_/.exec(id);
        return { id: id.replace(/[^a-z0-9_]/g, ''), jeu: ((it.querySelector('.sugg-item-name') || {}).textContent || '').trim(),
          pseudo: ((it.querySelector('.sugg-item-meta') || {}).textContent || '').replace(/^\s*proposé par\s*/, '').trim(),
          votes: parseInt((it.querySelector('.sugg-count') || {}).textContent, 10) || 0, at: t ? +t[1] : 0, status: '', voters: [] };
      });
      orig.rules = [].map.call(doc.querySelectorAll('#view-rules .rule-item'), function (r) {
        return { id: uid(), title: ((r.querySelector('strong') || {}).textContent || '').trim(), text: ((r.querySelector('p') || {}).textContent || '').trim() };
      });
    }).catch(function () {});
  }
  function gname(id) { for (var i = 0; i < catalog.length; i++) if (catalog[i].id === id) return catalog[i].name; return id; }

  /* ---------- écrans de connexion ---------- */
  function flash(type, msg) { flashMsg = [type, msg]; }
  function flashHtml() { if (!flashMsg) return ''; var f = flashMsg; flashMsg = null; return '<p class="flash ' + esc(f[0]) + '" role="status">' + esc(f[1]) + '</p>'; }
  function shell(inner) { app.innerHTML = inner; var a = app.querySelector('[autofocus]'); if (a) a.focus(); }

  function screenSetup() {
    shell('<form class="card narrow" data-f="setup" autocomplete="off"><h1>Panneau d’administration</h1>' + flashHtml()
      + '<p class="muted">Première connexion sur cet appareil. Le site en ligne est publié depuis le dépôt GitHub <code>' + esc(REPO) + '</code> : pour le modifier, le panneau a besoin d’un <strong>jeton GitHub</strong> qui donne accès à ce dépôt, puis tu choisis ton <strong>code</strong>.</p>'
      + '<details class="help"><summary>Comment créer le jeton (2 min)</summary><ol>'
      + '<li>Ouvre <a href="https://github.com/settings/personal-access-tokens/new" target="_blank" rel="noopener">github.com → Fine-grained token</a>.</li>'
      + '<li>Nom : « Annoeu’LAN admin », expiration au choix.</li>'
      + '<li>Repository access : <strong>Only select repositories</strong> → <code>annoeulan-mods</code>.</li>'
      + '<li>Permissions → Repository permissions → <strong>Contents : Read and write</strong>.</li>'
      + '<li>Generate token, puis copie-le ici.</li></ol></details>'
      + '<label>Jeton GitHub<input type="password" name="token" required autofocus placeholder="github_pat_…" spellcheck="false"></label>'
      + '<div class="row"><label class="grow">Ton code (6 caractères min.)<input type="password" name="code" minlength="6" required autocomplete="new-password"></label>'
      + '<label class="grow">Confirmer le code<input type="password" name="confirm" minlength="6" required autocomplete="new-password"></label></div>'
      + '<p class="muted small">Le jeton est chiffré avec ton code et reste uniquement dans ce navigateur. Sans le code, personne ne peut s’en servir.</p>'
      + '<button class="btn">Valider</button><a class="link" href="index.html">Retour au site</a></form>');
  }
  function screenLogin() {
    var s = readStore(), locked = s.until && s.until > Date.now();
    shell('<form class="card narrow" data-f="login"><h1>Panneau d’administration</h1>' + flashHtml()
      + (locked ? '<p class="flash err">Trop d’essais : réessaie dans ' + Math.ceil((s.until - Date.now()) / 60000) + ' min.</p>' : '')
      + '<label>Code<input type="password" name="code" required autofocus autocomplete="current-password"' + (locked ? ' disabled' : '') + '></label>'
      + '<button class="btn"' + (locked ? ' disabled' : '') + '>Entrer</button>'
      + '<p class="muted small">Code oublié ? <button type="button" class="link" data-a="forget">Réinitialiser cet appareil</button> (il faudra saisir à nouveau un jeton GitHub).</p>'
      + '<a class="link" href="index.html">Retour au site</a></form>');
  }

  /* ---------- panneau ---------- */
  function render() {
    if (!token) return readStore() ? screenLogin() : screenSetup();
    var nav = Object.keys(NAV).map(function (k) { return '<button type="button" data-page="' + k + '"' + (k === page ? ' class="on" aria-current="page"' : '') + '>' + NAV[k] + '</button>'; }).join('');
    var y = window.scrollY;
    shell('<header class="top"><a class="brand" href="#" data-page="dashboard">ANNOEU<span>\'LAN</span> <em>admin</em></a><div class="top-r"><a class="btn ghost small" href="index.html" target="_blank" rel="noopener">Voir le site</a>'
      + '<button type="button" class="btn ghost small" data-a="lock">Verrouiller</button></div></header><nav class="tabs">' + nav + '</nav>'
      + '<main class="wrap"><h1>' + NAV[page] + '</h1>' + flashHtml() + '<p class="flash warn busy" hidden>Publication en cours…</p>' + (PAGES[page] || PAGES.dashboard)() + '</main>');
    window.scrollTo(0, y);
    if (page === 'dashboard') loadHistory();
  }
  function goto(p, id) { page = NAV[p] ? p : 'dashboard'; editId = id || ''; render(); window.scrollTo(0, 0); }

  function newsSorted() {
    return (site.news || []).slice().sort(function (a, b) { return (!!b.pinned - !!a.pinned) || String(b.date).localeCompare(String(a.date)); });
  }
  function announceForm(compact) {
    var a = site.announcement;
    return '<form data-f="announce">' + (compact ? '<label>Message affiché en haut du site<textarea name="text" rows="3" maxlength="400" placeholder="Ex. : Pizza à 20 h ! Tournoi Worms à 21 h.">' + esc(a.text) + '</textarea></label>'
      + '<div class="row"><select name="level" aria-label="Style">' + opts({ info: 'Information', warn: 'Important', success: 'Bonne nouvelle' }, a.level) + '</select>'
      + '<label class="check"><input type="checkbox" name="on" value="1"' + (a.on ? ' checked' : '') + '> Afficher</label><button class="btn">Enregistrer</button></div>'
      : '<label>Message<textarea name="text" rows="4" maxlength="400">' + esc(a.text) + '</textarea></label>'
      + '<label>Style<select name="level">' + opts({ info: 'Information (bleu)', warn: 'Important (orange)', success: 'Bonne nouvelle (vert)' }, a.level) + '</select></label>'
      + '<label class="check"><input type="checkbox" name="on" value="1"' + (a.on ? ' checked' : '') + '> Afficher l’annonce sur le site</label><button class="btn">Enregistrer</button>') + '</form>';
  }

  var PAGES = {
    dashboard: function () {
      var openT = site.tournaments.filter(function (t) { return t.status === 'open' && !t.hidden; }).length;
      var over = Object.keys(site.games).length;
      var stat = function (p, b, s) { return '<a class="stat" href="#" data-page="' + p + '"><b>' + esc(b) + '</b><span>' + esc(s) + '</span></a>'; };
      return '<div class="stats">' + stat('tournaments', openT, 'tournoi' + (openT > 1 ? 's' : '') + ' ouvert' + (openT > 1 ? 's' : ''))
        + stat('tournaments', site.tournaments.length, 'tournoi' + (site.tournaments.length > 1 ? 's' : '') + ' au total')
        + stat('news', Array.isArray(site.news) ? site.news.length : orig.news.length, 'actualités')
        + stat('games', over, 'jeu' + (over > 1 ? 'x' : '') + ' modifié' + (over > 1 ? 's' : ''))
        + stat('rules', Array.isArray(site.rules) ? site.rules.length : orig.rules.length, 'règles')
        + stat('announce', site.announcement.on ? 'Affichée' : 'Masquée', 'annonce') + '</div>'
        + '<div class="grid2"><section class="card"><h2>Annonce rapide</h2>' + announceForm(true) + '</section>'
        + '<section class="card"><h2>Dernières publications</h2><div id="history"><p class="muted">Chargement…</p></div>'
        + '<p class="muted small">Chaque modification est enregistrée dans le dépôt GitHub : l’historique complet reste consultable sur GitHub.</p></section></div>'
        + '<section class="card"><h2>Bon à savoir</h2><p class="muted">Sur le site en ligne, les joueurs ne peuvent pas s’inscrire eux-mêmes aux tournois ni voter ensemble (il n’y a pas de serveur) : ajoute les inscrits ici. Pendant la LAN, le serveur ' + esc(site.settings.server_ip || '169.254.1.10/annoeulan-mods') + ' a son propre panneau (admin.php) avec inscriptions et votes en direct.</p></section>';
    },
    announce: function () {
      var a = site.announcement;
      return '<section class="card"><h2>Annonce sur le site</h2><p class="muted">Un bandeau affiché en haut de l’accueil : horaires, repas, tournoi qui commence…</p>' + announceForm(false)
        + (a.text ? '<h3>Aperçu</h3><div class="announce ' + esc(a.level) + '">' + esc(a.text).replace(/\n/g, '<br>') + '</div>' : '') + '</section>';
    },
    news: function () {
      var list = Array.isArray(site.news) ? site.news : null, e = null;
      if (list) list.forEach(function (n) { if (n.id === editId) e = n; });
      var f = e || { id: '', date: today(), title: '', text: '', pinned: false };
      var h = '<section class="card"><h2>' + (e ? 'Modifier l’actualité' : 'Publier une actualité') + '</h2><form data-f="news"><input type="hidden" name="id" value="' + esc(f.id) + '">'
        + '<div class="row"><label>Date<input type="date" name="date" value="' + esc(f.date) + '"></label><label class="grow">Titre<input name="title" maxlength="120" required value="' + esc(f.title) + '"></label></div>'
        + '<label>Texte<textarea name="text" rows="5" maxlength="4000">' + esc(f.text) + '</textarea></label>'
        + '<label class="check"><input type="checkbox" name="pinned" value="1"' + (f.pinned ? ' checked' : '') + '> Épingler en premier</label>'
        + '<div class="row"><button class="btn">' + (e ? 'Enregistrer' : 'Publier') + '</button>' + (e ? '<button type="button" class="btn ghost" data-page="news">Annuler</button>' : '') + '</div></form></section>';
      h += '<section class="card"><h2>Actualités publiées</h2>';
      if (!list) {
        h += '<p class="muted">Le site affiche ses actualités d’origine (' + orig.news.length + '). Publier une actualité ou les importer permet de les gérer ici.</p>'
          + '<button class="btn ghost" data-a="news-import">Importer les actualités du site pour les modifier</button>'
          + orig.news.map(function (n) { return '<article class="item"><div><span class="date">' + esc(frDate(n.date)) + '</span><h3>' + esc(n.title) + '</h3><p class="clip">' + esc(n.text) + '</p></div></article>'; }).join('');
      } else {
        if (!list.length) h += '<p class="muted">Aucune actualité : le site affiche « Aucune actualité pour le moment ».</p>';
        h += newsSorted().map(function (n) {
          return '<article class="item"><div><span class="date">' + esc(frDate(n.date)) + '</span>' + (n.pinned ? ' <span class="pill open">Épinglée</span>' : '') + '<h3>' + esc(n.title) + '</h3><p class="clip">' + esc(n.text) + '</p></div>'
            + '<div class="actions"><button class="btn ghost small" data-a="news-edit" data-id="' + esc(n.id) + '">Modifier</button><button class="btn danger small" data-a="news-del" data-id="' + esc(n.id) + '">Supprimer</button></div></article>';
        }).join('');
        h += '<button class="link" data-a="news-reset">Revenir aux actualités d’origine du site</button>';
      }
      return h + '</section>';
    },
    rules: function () {
      var list = Array.isArray(site.rules) ? site.rules : null, e = null;
      if (list) list.forEach(function (r) { if (r.id === editId) e = r; });
      var f = e || { id: '', title: '', text: '' };
      var h = '<section class="card"><h2>' + (e ? 'Modifier la règle' : 'Ajouter une règle') + '</h2><form data-f="rule"><input type="hidden" name="id" value="' + esc(f.id) + '">'
        + '<label>Titre<input name="title" maxlength="120" required value="' + esc(f.title) + '"></label><label>Texte<textarea name="text" rows="3" maxlength="600">' + esc(f.text) + '</textarea></label>'
        + '<div class="row"><button class="btn">Enregistrer</button>' + (e ? '<button type="button" class="btn ghost" data-page="rules">Annuler</button>' : '') + '</div></form></section><section class="card"><h2>Règles affichées</h2>';
      if (!list) {
        h += '<p class="muted">Le site affiche ses règles d’origine (' + orig.rules.length + ').</p><button class="btn ghost" data-a="rules-import">Importer les règles du site pour les modifier</button>'
          + orig.rules.map(function (r, i) { return '<article class="item"><div><span class="date">' + String(i + 1).padStart(2, '0') + '</span><h3>' + esc(r.title) + '</h3><p class="clip">' + esc(r.text) + '</p></div></article>'; }).join('');
      } else {
        if (!list.length) h += '<p class="muted">Aucune règle.</p>';
        h += list.map(function (r, i) {
          return '<article class="item"><div><span class="date">' + String(i + 1).padStart(2, '0') + '</span><h3>' + esc(r.title) + '</h3><p class="clip">' + esc(r.text) + '</p></div><div class="actions">'
            + '<button class="btn ghost small" data-a="rule-up" data-id="' + esc(r.id) + '" aria-label="Monter"' + (i ? '' : ' disabled') + '>↑</button>'
            + '<button class="btn ghost small" data-a="rule-down" data-id="' + esc(r.id) + '" aria-label="Descendre"' + (i < list.length - 1 ? '' : ' disabled') + '>↓</button>'
            + '<button class="btn ghost small" data-a="rule-edit" data-id="' + esc(r.id) + '">Modifier</button><button class="btn danger small" data-a="rule-del" data-id="' + esc(r.id) + '">Supprimer</button></div></article>';
        }).join('') + '<button class="link" data-a="rules-reset">Revenir aux règles d’origine du site</button>';
      }
      return h + '</section>';
    },
    games: function () {
      var rows = '';
      [['lan', 'Jeux LAN'], ['solo', 'Jeux solo']].forEach(function (c) {
        rows += '<h3>' + c[1] + '</h3>';
        catalog.filter(function (g) { return g.cat === c[0]; }).forEach(function (g) {
          var o = site.games[g.id] || { status: '', note: '' };
          rows += '<div class="game-row' + (o.status || o.note ? ' changed' : '') + '" data-n="' + esc(lower(g.name)) + '" data-id="' + esc(g.id) + '"><div class="gname"><strong>' + esc(g.name) + '</strong><small>Sur le site : ' + esc(ORIG[g.state] || g.state) + '</small></div>'
            + '<select name="status" aria-label="État de ' + esc(g.name) + '">' + opts(STATUS, o.status) + '</select>'
            + '<input name="note" maxlength="140" placeholder="Note (facultatif)" value="' + esc(o.note) + '" aria-label="Note pour ' + esc(g.name) + '"></div>';
        });
      });
      if (!catalog.length) rows = '<p class="flash err">Impossible de lire la liste des jeux dans index.html.</p>';
      return '<section class="card"><h2>État des jeux</h2><p class="muted">Change la disponibilité affichée sur le site (badge et bouton de téléchargement), ajoute une note, ou masque un jeu. « Comme sur le site » garde l’état d’origine.</p>'
        + '<input class="search" type="search" placeholder="Filtrer les jeux…" data-filter aria-label="Filtrer les jeux"><form data-f="games">' + rows + '<div class="sticky"><button class="btn">Enregistrer les changements</button></div></form></section>';
    },
    suggestions: function () {
      var list = (Array.isArray(site.suggestions) ? site.suggestions : orig.suggestions).slice()
        .sort(function (a, b) { return (b.votes - a.votes) || (b.at - a.at); });
      var h = '<section class="card"><h2>Suggestions des joueurs (' + list.length + ')</h2><p class="muted">Les joueurs proposent des jeux et votent pendant la LAN (sur le site du serveur). Indique ici ta décision : elle s’affiche à côté de la suggestion sur le site en ligne. « Refusé » la masque.</p>';
      if (!list.length) h += '<p class="muted">Aucune suggestion.</p>';
      h += list.map(function (g) {
        var cls = g.status === 'added' ? ' done' : g.status === 'ok' ? ' open' : g.status === 'no' ? ' closed' : '';
        return '<article class="item"><div><span class="pill' + cls + '">' + esc(SST[g.status || '']) + '</span><h3>' + esc(g.jeu) + '</h3><p class="muted">' + g.votes + ' vote' + (g.votes > 1 ? 's' : '') + ' · proposé par ' + esc(g.pseudo || 'Anonyme') + (g.at ? ' le ' + new Date(g.at * 1000).toLocaleDateString('fr-FR') : '') + '</p></div>'
          + '<div class="actions"><form data-f="sugg"><input type="hidden" name="id" value="' + esc(g.id) + '"><div class="row"><select name="status" aria-label="Décision pour ' + esc(g.jeu) + '">' + opts(SST, g.status || '') + '</select><button class="btn ghost small">OK</button></div></form>'
          + '<button class="btn danger small" data-a="sugg-del" data-id="' + esc(g.id) + '">Supprimer</button></div></article>';
      }).join('');
      return h + '</section>';
    },
    tournaments: function () {
      var e = null;
      site.tournaments.forEach(function (t) { if (t.id === editId) e = t; });
      var f = e || { id: '', name: '', game: '', game_name: '', date: '', format: '', description: '', max: 0, status: 'open', hidden: false, players: [], winner: '' };
      var gopts = { '': '— Autre jeu (préciser) —' };
      catalog.forEach(function (g) { if (g.cat === 'lan') gopts[g.id] = g.name; });
      var h = '<section class="card"><h2>' + (e ? 'Tournoi : ' + esc(f.name) : 'Créer un tournoi') + '</h2><form data-f="tour"><input type="hidden" name="id" value="' + esc(f.id) + '">'
        + '<label>Nom<input name="name" maxlength="80" required value="' + esc(f.name) + '" placeholder="Ex. : Coupe Worms du samedi"></label>'
        + '<div class="row"><label class="grow">Jeu<select name="game">' + opts(gopts, f.game) + '</select></label><label class="grow">Autre jeu<input name="game_free" maxlength="60" value="' + esc(f.game ? '' : f.game_name) + '"></label></div>'
        + '<div class="row"><label>Date et heure<input type="datetime-local" name="date" value="' + esc(f.date) + '"></label><label>Places (0 = illimité)<input type="number" name="max" min="0" max="512" value="' + (parseInt(f.max, 10) || 0) + '"></label>'
        + '<label class="grow">Format<input name="format" maxlength="80" value="' + esc(f.format) + '" placeholder="Ex. : 1v1, élimination directe"></label></div>'
        + '<label>Description / règlement<textarea name="description" rows="4" maxlength="1500">' + esc(f.description) + '</textarea></label>'
        + '<div class="row"><label class="grow">Statut<select name="status">' + opts(TSTATUS, f.status) + '</select></label><label class="check"><input type="checkbox" name="hidden" value="1"' + (f.hidden ? ' checked' : '') + '> Masquer sur le site</label></div>'
        + '<div class="row"><button class="btn">' + (e ? 'Enregistrer' : 'Créer le tournoi') + '</button>' + (e ? '<button type="button" class="btn ghost" data-page="tournaments">Fermer</button>' : '') + '</div></form>';
      if (e) {
        h += '<h3>Inscrits (' + e.players.length + (e.max ? ' / ' + e.max : '') + ')</h3>'
          + (e.players.length ? '<div class="chips">' + e.players.map(function (p) { return '<span class="chip">' + esc(p.name) + '<button class="x" data-a="player-del" data-name="' + esc(p.name) + '" aria-label="Retirer ' + esc(p.name) + '">×</button></span>'; }).join('') + '</div>' : '<p class="muted">Aucun inscrit pour l’instant.</p>')
          + '<form data-f="player"><div class="row"><input class="grow" name="player" maxlength="24" placeholder="Pseudo à inscrire" required aria-label="Pseudo à inscrire"><button class="btn ghost">Inscrire</button></div></form>';
        var w = { '': '— Pas encore de vainqueur —' };
        e.players.forEach(function (p) { w[p.name] = p.name; });
        h += '<h3>Vainqueur</h3><form data-f="winner"><div class="row"><select class="grow" name="player" aria-label="Vainqueur">' + opts(w, e.winner) + '</select><button class="btn ghost">Valider</button></div></form>'
          + '<p></p><button class="btn danger" data-a="tour-del">Supprimer ce tournoi</button>';
      }
      h += '</section><section class="card"><h2>Tous les tournois</h2>';
      if (!site.tournaments.length) h += '<p class="muted">Aucun tournoi. Le site affiche « Aucun tournoi en cours ».</p>';
      h += site.tournaments.map(function (t) {
        var info = [t.game_name, t.date ? frDateTime(t.date) : '', t.players.length + ' inscrit(s)', t.winner ? '🏆 ' + t.winner : ''].filter(Boolean).join(' · ');
        return '<article class="item"><div><span class="pill ' + esc(t.status) + '">' + esc(TSTATUS[t.status] || t.status) + '</span>' + (t.hidden ? ' <span class="pill">Masqué</span>' : '') + '<h3>' + esc(t.name) + '</h3><p class="muted">' + esc(info) + '</p></div>'
          + '<div class="actions"><button class="btn ghost small" data-a="tour-edit" data-id="' + esc(t.id) + '">Gérer</button></div></article>';
      }).join('');
      return h + '</section>';
    },
    settings: function () {
      var s = site.settings;
      return '<section class="card"><h2>Réglages du site</h2><form data-f="settings">'
        + '<label>Nom de la LAN (facultatif)<input name="lan_name" maxlength="80" value="' + esc(s.lan_name) + '" placeholder="Ex. : Annoeu’LAN #12"></label>'
        + '<div class="row"><label class="grow">Date de la prochaine LAN<input type="date" name="next_lan" value="' + esc(s.next_lan) + '"></label>'
        + '<label class="grow">Adresse du serveur affichée<input name="server_ip" maxlength="100" value="' + esc(s.server_ip) + '" placeholder="169.254.1.10/annoeulan-mods (vide = inchangée)"></label></div>'
        + '<button class="btn">Enregistrer</button></form></section>'
        + '<section class="card"><h2>Changer le code</h2><form data-f="code"><label>Code actuel<input type="password" name="old" required autocomplete="current-password"></label>'
        + '<div class="row"><label class="grow">Nouveau code<input type="password" name="new" minlength="6" required autocomplete="new-password"></label><label class="grow">Confirmer<input type="password" name="confirm" minlength="6" required autocomplete="new-password"></label></div>'
        + '<button class="btn ghost">Changer le code</button></form></section>'
        + '<section class="card"><h2>Cet appareil</h2><p class="muted">Le jeton GitHub est enregistré, chiffré, dans ce navigateur. Pour utiliser le panneau sur un autre appareil, refais la première connexion là-bas avec un jeton (le même ou un nouveau).</p>'
        + '<form data-f="token"><div class="row"><label class="grow">Remplacer le jeton GitHub<input type="password" name="token" required placeholder="github_pat_…" spellcheck="false"></label><label class="grow">Ton code<input type="password" name="code" required autocomplete="current-password"></label></div><button class="btn ghost">Remplacer le jeton</button></form>'
        + '<p></p><button class="btn danger" data-a="forget">Oublier cet appareil</button></section>'
        + '<section class="card"><h2>Sauvegarde</h2><p class="muted">Exporte tout le contenu (annonce, actualités, tournois, jeux, règles, réglages) dans un fichier, compatible avec le panneau du serveur LAN.</p>'
        + '<div class="row"><button class="btn ghost" data-a="export">Télécharger une sauvegarde</button></div><form data-f="import"><div class="row"><input type="file" name="backup" accept=".json,application/json" required aria-label="Fichier de sauvegarde"><button class="btn ghost">Restaurer</button></div></form></section>';
    }
  };

  function loadHistory() {
    var box = document.getElementById('history'); if (!box) return;
    var show = function (list) {
      var b = document.getElementById('history'); if (!b) return;
      b.innerHTML = list.length ? '<div class="log">' + list.map(function (c) { return '<div><time>' + esc(frDateTime(c.commit.author.date)) + '</time><span>' + esc(c.commit.message.split('\n')[0].replace(/^Admin : /, '')) + '</span><small></small></div>'; }).join('') + '</div>' : '<p class="muted">Rien pour l’instant.</p>';
    };
    if (history) return show(history);
    gh('/commits?path=' + encodeURIComponent(FILE) + '&per_page=8&sha=' + BRANCH).then(function (l) { history = l || []; show(history); }, function () { var b = document.getElementById('history'); if (b) b.innerHTML = '<p class="muted">Historique indisponible.</p>'; });
  }

  /* ---------- actions ---------- */
  function byId(list, id) { for (var i = 0; i < list.length; i++) if (list[i].id === id) return i; return -1; }
  function curTour(d) { var i = byId(d.tournaments, editId); return i < 0 ? null : d.tournaments[i]; }

  function enter(tok) {
    token = tok; flash('ok', 'Bienvenue dans le panneau d’administration !');
    app.innerHTML = '<div class="card narrow center"><p class="muted">Chargement du contenu…</p></div>';
    return Promise.all([loadRemote(), loadIndex()]).then(function () { goto('dashboard'); }, function (e) { token = null; flash('err', e.message); render(); });
  }

  var FORMS = {
    setup: function (fd) {
      var tok = clip(fd.get('token'), 300), code = String(fd.get('code') || '');
      if (code.length < 6) return flash('err', 'Le code doit faire au moins 6 caractères.'), render();
      if (code !== fd.get('confirm')) return flash('err', 'Les deux codes ne correspondent pas.'), render();
      return gh('', {}, tok).then(function () { return seal(tok, code); }).then(function (box) {
        writeStore({ box: box, fails: 0, until: 0 });
        return enter(tok);
      }, function (e) {
        flash('err', e.status === 404 || e.status === 401 ? 'Ce jeton ne donne pas accès au dépôt ' + REPO + '. Vérifie qu’il est valide et que le dépôt est sélectionné.' : e.message); render();
      });
    },
    login: function (fd) {
      var s = readStore();
      if (s.until && s.until > Date.now()) return render();
      return unseal(s.box, String(fd.get('code') || '')).then(function (tok) {
        s.fails = 0; s.until = 0; writeStore(s);
        return enter(tok);
      }, function () {
        s.fails = (s.fails || 0) + 1;
        if (s.fails >= MAX_FAILS) { s.fails = 0; s.until = Date.now() + LOCK_MS; flash('err', 'Trop d’essais : accès bloqué 5 minutes sur cet appareil.'); }
        else flash('err', 'Code incorrect (' + s.fails + '/' + MAX_FAILS + ').');
        writeStore(s); render();
      });
    },
    announce: function (fd) {
      return save(fd.get('on') ? 'Annonce affichée' : 'Annonce enregistrée', function (d) {
        d.announcement = { on: !!fd.get('on'), text: clip(fd.get('text'), 400), level: ['info', 'warn', 'success'].indexOf(fd.get('level')) >= 0 ? fd.get('level') : 'info' };
        if (d.announcement.on && !d.announcement.text) return 'Écris un message avant d’afficher l’annonce.';
      });
    },
    news: function (fd) {
      var id = fd.get('id'), n = { id: id || uid(), date: clip(fd.get('date'), 10) || today(), title: clip(fd.get('title'), 120), text: clip(fd.get('text'), 4000), pinned: !!fd.get('pinned') };
      if (!n.title) return flash('err', 'Le titre est obligatoire.'), render();
      return save(id ? 'Actualité modifiée' : 'Actualité publiée', function (d) {
        if (!Array.isArray(d.news)) d.news = clone(orig.news);
        var i = byId(d.news, id);
        if (i >= 0) d.news[i] = n; else d.news.push(n);
      }, function () { editId = ''; });
    },
    rule: function (fd) {
      var id = fd.get('id'), r = { id: id || uid(), title: clip(fd.get('title'), 120), text: clip(fd.get('text'), 600) };
      if (!r.title) return flash('err', 'Le titre est obligatoire.'), render();
      return save(id ? 'Règle modifiée' : 'Règle ajoutée', function (d) {
        if (!Array.isArray(d.rules)) d.rules = clone(orig.rules);
        var i = byId(d.rules, id);
        if (i >= 0) d.rules[i] = r; else d.rules.push(r);
      }, function () { editId = ''; });
    },
    games: function (fd, form) {
      var g = {}, n = 0;
      [].forEach.call(form.querySelectorAll('.game-row'), function (row) {
        var st = row.querySelector('select').value, note = clip(row.querySelector('input').value, 140);
        if (STATUS[st] === undefined) st = '';
        if (st || note) g[row.dataset.id] = { status: st, note: note };
        var o = site.games[row.dataset.id] || { status: '', note: '' };
        if (o.status !== st || o.note !== note) n++;
      });
      if (!n) return flash('warn', 'Aucun changement.'), render();
      return save(n + ' jeu(x) mis à jour', function (d) { d.games = g; });
    },
    tour: function (fd) {
      var id = fd.get('id'), game = String(fd.get('game') || ''), known = catalog.some(function (c) { return c.id === game; });
      if (!known) game = '';
      var t = { name: clip(fd.get('name'), 80), game: game, game_name: game ? gname(game) : clip(fd.get('game_free'), 60), date: clip(fd.get('date'), 16),
        format: clip(fd.get('format'), 80), description: clip(fd.get('description'), 1500), max: Math.max(0, Math.min(512, parseInt(fd.get('max'), 10) || 0)),
        status: TSTATUS[fd.get('status')] ? fd.get('status') : 'open', hidden: !!fd.get('hidden') };
      if (!t.name) return flash('err', 'Le nom est obligatoire.'), render();
      var newId = id || uid();
      return save(id ? 'Tournoi modifié' : 'Tournoi créé', function (d) {
        var i = byId(d.tournaments, id);
        if (i >= 0) Object.assign(d.tournaments[i], t);
        else d.tournaments.push(Object.assign({ id: newId, players: [], winner: '', created: Math.floor(Date.now() / 1000) }, t));
      }, function () { editId = newId; });
    },
    player: function (fd) {
      var name = clip(String(fd.get('player') || '').replace(/\s+/g, ' '), 24);
      if (!name) return render();
      return save('Joueur inscrit : ' + name, function (d) {
        var t = curTour(d); if (!t) return 'Tournoi introuvable.';
        if (t.players.some(function (p) { return lower(p.name) === lower(name); })) return 'Ce pseudo est déjà inscrit.';
        if (t.max > 0 && t.players.length >= t.max) return 'Le tournoi est complet (' + t.max + ' places).';
        t.players.push({ name: name, at: Math.floor(Date.now() / 1000) });
      });
    },
    winner: function (fd) {
      var w = String(fd.get('player') || '');
      return save(w ? 'Vainqueur : ' + w : 'Vainqueur retiré', function (d) {
        var t = curTour(d); if (!t) return 'Tournoi introuvable.';
        t.winner = w;
        if (w) t.status = 'done';
      });
    },
    sugg: function (fd) {
      var id = fd.get('id'), st = SST[fd.get('status')] !== undefined ? fd.get('status') : '';
      return save('Suggestion mise à jour', function (d) {
        if (!Array.isArray(d.suggestions)) d.suggestions = clone(orig.suggestions);
        var i = byId(d.suggestions, id); if (i < 0) return 'Suggestion introuvable.';
        d.suggestions[i].status = st;
      });
    },
    settings: function (fd) {
      return save('Réglages modifiés', function (d) {
        d.settings.lan_name = clip(fd.get('lan_name'), 80);
        d.settings.next_lan = clip(fd.get('next_lan'), 10);
        d.settings.server_ip = clip(fd.get('server_ip'), 100);
      });
    },
    code: function (fd) {
      var s = readStore(), nw = String(fd.get('new') || '');
      if (nw.length < 6) return flash('err', 'Le nouveau code doit faire au moins 6 caractères.'), render();
      if (nw !== fd.get('confirm')) return flash('err', 'Les deux nouveaux codes ne correspondent pas.'), render();
      return unseal(s.box, String(fd.get('old') || '')).then(function (tok) { return seal(tok, nw); }).then(function (box) {
        s.box = box; writeStore(s); flash('ok', 'Code changé.'); render();
      }, function () { flash('err', 'Code actuel incorrect.'); render(); });
    },
    token: function (fd) {
      var s = readStore(), tok = clip(fd.get('token'), 300), code = String(fd.get('code') || '');
      return unseal(s.box, code).then(function () {
        return gh('', {}, tok).then(function () { return seal(tok, code); }).then(function (box) {
          s.box = box; writeStore(s); token = tok; flash('ok', 'Jeton remplacé.'); render();
        }, function (e) { flash('err', 'Ce jeton ne donne pas accès au dépôt (' + e.message + ').'); render(); });
      }, function () { flash('err', 'Code incorrect.'); render(); });
    },
    import: function (fd) {
      var file = fd.get('backup');
      if (!file || !file.size) return render();
      return file.text().then(function (t) {
        var j = null; try { j = JSON.parse(t); } catch (e) {}
        if (!j || j.type !== 'annoeulan-backup' || !j.site || typeof j.site !== 'object') { flash('err', 'Fichier de sauvegarde invalide.'); return render(); }
        if (!confirm('Remplacer tout le contenu actuel par cette sauvegarde ?')) return render();
        return save('Sauvegarde restaurée', function (d) { var n = normalize(j.site); Object.keys(d).forEach(function (k) { delete d[k]; }); Object.assign(d, n); });
      });
    }
  };

  var ACTIONS = {
    lock: function () { token = null; site = null; sha = null; flash('ok', 'Panneau verrouillé.'); render(); },
    forget: function () {
      if (!confirm('Effacer le jeton enregistré sur cet appareil ? Il faudra refaire la première connexion.')) return;
      localStorage.removeItem(STORE); token = null; site = null; flash('ok', 'Cet appareil a été réinitialisé.'); render();
    },
    'news-import': function () { return save('Actualités du site importées', function (d) { d.news = clone(orig.news); }); },
    'news-reset': function () { if (confirm('Revenir aux actualités d’origine ? Les actualités gérées ici seront effacées.')) return save('Retour aux actualités d’origine', function (d) { d.news = null; }); },
    'news-edit': function (b) { goto('news', b.dataset.id); },
    'news-del': function (b) { if (confirm('Supprimer cette actualité ?')) return save('Actualité supprimée', function (d) { d.news = (d.news || []).filter(function (n) { return n.id !== b.dataset.id; }); }); },
    'rules-import': function () { return save('Règles du site importées', function (d) { d.rules = clone(orig.rules); }); },
    'rules-reset': function () { if (confirm('Revenir aux règles d’origine ?')) return save('Retour aux règles d’origine', function (d) { d.rules = null; }); },
    'rule-edit': function (b) { goto('rules', b.dataset.id); },
    'rule-del': function (b) { if (confirm('Supprimer cette règle ?')) return save('Règle supprimée', function (d) { d.rules = (d.rules || []).filter(function (r) { return r.id !== b.dataset.id; }); }); },
    'rule-up': function (b) { return move(b.dataset.id, -1); },
    'rule-down': function (b) { return move(b.dataset.id, 1); },
    'tour-edit': function (b) { goto('tournaments', b.dataset.id); },
    'sugg-del': function (b) {
      if (confirm('Supprimer cette suggestion ?')) return save('Suggestion supprimée', function (d) {
        if (!Array.isArray(d.suggestions)) d.suggestions = clone(orig.suggestions);
        d.suggestions = d.suggestions.filter(function (g) { return g.id !== b.dataset.id; });
      });
    },
    'tour-del': function () {
      if (!confirm('Supprimer définitivement ce tournoi et ses inscrits ?')) return;
      var id = editId;
      return save('Tournoi supprimé', function (d) { d.tournaments = d.tournaments.filter(function (t) { return t.id !== id; }); }, function () { editId = ''; });
    },
    'player-del': function (b) {
      var name = b.dataset.name;
      if (confirm('Retirer ' + name + ' ?')) return save('Joueur retiré : ' + name, function (d) {
        var t = curTour(d); if (!t) return 'Tournoi introuvable.';
        t.players = t.players.filter(function (p) { return p.name !== name; });
        if (t.winner === name) t.winner = '';
      });
    },
    export: function () {
      var blob = new Blob([JSON.stringify({ type: 'annoeulan-backup', version: 1, at: Math.floor(Date.now() / 1000), site: site }, null, 2)], { type: 'application/json' });
      var a = document.createElement('a');
      a.href = URL.createObjectURL(blob); a.download = 'annoeulan-sauvegarde-' + today() + '.json';
      document.body.appendChild(a); a.click(); a.remove();
      setTimeout(function () { URL.revokeObjectURL(a.href); }, 1000);
    }
  };
  function move(id, dir) {
    return save('Règles réordonnées', function (d) {
      var i = byId(d.rules || [], id), j = i + dir;
      if (i < 0 || j < 0 || j >= d.rules.length) return 'Déplacement impossible.';
      var t = d.rules[i]; d.rules[i] = d.rules[j]; d.rules[j] = t;
    });
  }

  /* ---------- événements ---------- */
  app.addEventListener('submit', function (e) {
    var f = e.target.closest('form[data-f]'); if (!f) return;
    e.preventDefault();
    if (busy) return;
    var fn = FORMS[f.dataset.f];
    if (!fn) return;
    var btn = f.querySelector('button:not([type=button])');
    if (btn) btn.disabled = true;
    Promise.resolve(fn(new FormData(f), f)).catch(function (err) { flash('err', err.message || String(err)); render(); });
  });
  app.addEventListener('click', function (e) {
    var p = e.target.closest('[data-page]');
    if (p) { e.preventDefault(); goto(p.dataset.page); return; }
    var b = e.target.closest('[data-a]');
    if (b && ACTIONS[b.dataset.a] && !busy) { e.preventDefault(); Promise.resolve(ACTIONS[b.dataset.a](b)).catch(function (err) { flash('err', err.message); render(); }); }
  });
  app.addEventListener('input', function (e) {
    if (e.target.matches('[data-filter]')) {
      var q = lower(e.target.value);
      [].forEach.call(app.querySelectorAll('.game-row'), function (r) { r.hidden = r.dataset.n.indexOf(q) < 0; });
      [].forEach.call(app.querySelectorAll('form[data-f=games] h3'), function (h) {
        var n = h.nextElementSibling, any = false;
        while (n && n.classList.contains('game-row')) { if (!n.hidden) any = true; n = n.nextElementSibling; }
        h.hidden = !any;
      });
    }
    if (e.target.closest('.game-row')) e.target.closest('.game-row').classList.add('changed');
  });
  ['pointerdown', 'keydown'].forEach(function (t) { document.addEventListener(t, function () { lastAct = Date.now(); }, { passive: true }); });
  setInterval(function () {
    if (token && Date.now() - lastAct > IDLE_MS) { token = null; site = null; flash('warn', 'Panneau verrouillé après 30 min d’inactivité.'); render(); }
    var s = !token && readStore();
    if (s && s.until && s.until <= Date.now() && app.querySelector('form[data-f=login] input[disabled]')) render();
  }, 15000);

  if (!window.crypto || !crypto.subtle) {
    app.innerHTML = '<div class="card narrow center"><h1>Administration</h1><p>Ce navigateur ne permet pas le chiffrement nécessaire : ouvre le panneau en https (site en ligne) avec un navigateur récent.</p></div>';
    return;
  }
  render();
})();
