'use strict';
// affichée dans le panneau LAN (http://localhost/lan-admin/) : menu en haut, sans logo
if (/[?&]integre\b/.test(location.search) || window.top !== window) document.documentElement.classList.add('integre');
// ---- petits outils
const $ = (s, r = document) => r.querySelector(s);
function el(tag, props, ...kids) {
  const [t, ...cls] = tag.split('.');
  const e = document.createElement(t || 'div');
  if (cls.length) e.className = cls.join(' ');
  for (const k in props || {}) {
    const v = props[k];
    if (v == null || v === false) continue;
    if (k.startsWith('on')) e.addEventListener(k.slice(2), v);
    else if (k === 'class') e.className += ' ' + v;
    else if (['value', 'checked', 'disabled', 'selected', 'hidden', 'open'].includes(k)) e[k] = v;
    else e.setAttribute(k, v === true ? '' : v);
  }
  for (const k of kids.flat(3)) if (k != null && k !== false) e.append(k);
  return e;
}
const svg = (t, a, ...kids) => { const e = document.createElementNS('http://www.w3.org/2000/svg', t); for (const k in a) e.setAttribute(k, a[k]); e.append(...kids); return e; };
const plural = (n, w) => `${n} ${w}${n > 1 ? 's' : ''}`;
const nf = (x, d = 0) => x.toLocaleString('fr-FR', { maximumFractionDigits: d });
function bytes(n) { const u = ['o', 'Ko', 'Mo', 'Go', 'To']; let i = 0; while (n >= 1000 && i < 4) { n /= 1000; i++; } return nf(n, n < 10 && i > 2 ? 1 : 0) + ' ' + u[i]; }
function ago(s) { s = Math.max(0, Math.round(s)); if (s < 60) return s + ' s'; if (s < 3600) return Math.floor(s / 60) + ' min'; if (s < 86400) return Math.floor(s / 3600) + ' h ' + String(Math.floor(s % 3600 / 60)).padStart(2, '0'); return Math.floor(s / 86400) + ' j ' + Math.floor(s % 86400 / 3600) + ' h'; }
const STATES = { stopped: 'Arrêté', starting: 'Démarrage…', running: 'En ligne', silent: 'Ne répond pas', stopping: 'Arrêt…', crashed: 'En panne' };
const LEVELS = { tested: ['Testé', 'Un vrai serveur de ce jeu a été lancé et vérifié pendant la fabrication du panneau.'], documented: ['À essayer', 'Réglages repris de serveurs connus. Fais un essai avant la LAN.'], check: ['À confirmer', 'Peu documenté : il faudra peut-être ajuster la fiche. Fais un essai avant la LAN.'] };
const NETS = { yes: ['Sans internet', 'Fonctionne sur le réseau local, avec la même version pour tout le monde.'], steam: ['Steam à préparer', 'Avant la LAN, chaque joueur ouvre Steam et le jeu une fois avec internet, puis passe Steam en mode hors connexion.'], maybe: ['À essayer sans internet', 'Cela dépend de l\'édition du jeu : fais un essai avec deux PC, internet coupé.'], no: ['Impossible sans internet', 'Le multijoueur de ce jeu a besoin d\'internet.'] };
function toast(t, kind) { const e = el('div.toast', { class: kind || '' }, t); const box = $('#toasts'); box.append(e); if (box.showPopover) { if (box.matches(':popover-open')) box.hidePopover(); box.showPopover(); } // toujours devant les fenêtres
  setTimeout(() => e.remove(), kind === 'bad' ? 9000 : 4500); }
async function api(path, data, method) {
  const o = { method: method || (data === undefined ? 'GET' : 'POST'), headers: { 'X-AnnoeuLan': '1' } };
  if (data !== undefined) { o.body = JSON.stringify(data); o.headers['Content-Type'] = 'application/json'; }
  let r;
  try { r = await fetch('/api/' + path, o); } catch { const e = new Error('Le panneau ne répond plus'); e.offline = true; throw e; }
  const j = await r.json().catch(() => ({}));
  if (!r.ok) { const e = new Error(j.error || 'Erreur ' + r.status); e.code = r.status; throw e; }
  return j;
}
// Lance une action de bouton : bloqué pendant l'attente, erreur affichée
const act = (f) => async (ev) => {
  if (ev && ev.type === 'submit') ev.preventDefault();
  const t = ev && ev.currentTarget; const b = t && (t.tagName === 'FORM' ? t.querySelector('[type=submit]') : t);
  if (b) b.disabled = true;
  try { await f(ev); } catch (e) { if (e.code === 401) { boot(); } toast(e.message, 'bad'); } finally { if (b) b.disabled = false; }
};
async function copy(t) {
  try { await navigator.clipboard.writeText(t); } catch { // page sans https : ancienne méthode
    const a = el('textarea', { value: t, style: 'position:fixed;opacity:0' }); (document.querySelector('dialog[open]') || document.body).append(a); a.select(); document.execCommand('copy'); a.remove();
  }
  toast('Copié : ' + t);
}
function dialog(title, content, big) {
  const d = el('dialog', { class: big ? 'big' : '' }, el('h2', {}, title), content);
  d.addEventListener('close', () => { d.remove(); d.onend && d.onend(); });
  document.body.append(d); d.showModal(); return d;
}
function confirmBox(title, text, yes, danger) {
  return new Promise(res => {
    let ok = false;
    const d = dialog(title, el('div', {}, el('p', {}, text), el('div.foot', {}, el('button.btn', { onclick: () => d.close() }, 'Annuler'), el('button.btn', { class: danger ? 'danger' : 'main', onclick: () => { ok = true; d.close(); } }, yes))));
    d.onend = () => res(ok);
  });
}
const ICON = { site: 'M3 4h18v13h-7l-5 4v-4H3zM7 8h10v2H7zM7 12h6v2H7z', down: 'M10 3h4v8h4l-6 6-6-6h4zM4 18h16v3H4z', home: 'M3 11 12 3l9 8v10h-6v-6H9v6H3z', games: 'M7 7h10a5 5 0 0 1 5 6l-1 5a2 2 0 0 1-4 1l-2-3H9l-2 3a2 2 0 0 1-4-1l-1-5a5 5 0 0 1 5-6zm0 3v2H5v2h2v2h2v-2h2v-2H9v-2zm9 0v2h2v-2zm-2 3v2h2v-2z', chart: 'M3 3h2v16h16v2H3zm4 14v-5h3v5zm5 0V7h3v10zm5 0v-8h3v8z', log: 'M5 2h14v20H5zm3 4v2h8V6zm0 5v2h8v-2zm0 5v2h5v-2z', gear: 'M10 2h4l1 3 3 1 3-1 2 4-3 2v2l3 2-2 4-3-1-3 1-1 3h-4l-1-3-3-1-3 1-2-4 3-2v-2L1 9l2-4 3 1 3-1zm2 7a3 3 0 1 0 0 6 3 3 0 0 0 0-6z' };
const icon = n => svg('svg', { viewBox: '0 0 24 24', fill: 'currentColor', 'fill-rule': 'evenodd', 'aria-hidden': 'true' }, svg('path', { d: ICON[n] }));
// logo commun aux sites et au panneau LAN ; le titre choisi dans les réglages reste affiché dessous
const brand = title => el('a.brand', { href: '#/' }, el('img', { src: '/logo.svg', alt: '' }), el('span', {}, 'Annoeu\'', el('em', {}, 'LAN'), el('small', {}, title && title !== 'Serveurs AnnoeuLan' ? title : 'Serveurs de jeux')));

// ---- état
let S = null, G = null, SES = null, view = null, timer = 0, gen = 0;
const byId = id => S && S.servers.find(s => s.id === id);
const game = id => G && G.games.find(g => g.id === id);
async function loadGames() { G = await api('games'); }

async function boot() {
  clearTimeout(timer); gen++;
  document.querySelectorAll('dialog').forEach(d => d.close());
  try { SES = await api('session'); } catch { offline(true); timer = setTimeout(boot, 3000); return; }
  offline(false);
  S = null; view = null;
  if (SES.admin) { await loadGames(); shell(); } else publicPage();
  tick(gen);
}
function offline(on) { let o = $('.off'); if (on && !o) document.body.append(el('div.off', { role: 'alert' }, 'Le panneau ne répond plus, nouvel essai…')); if (!on && o) o.remove(); }
async function tick(g) {
  if (g !== gen) return;
  try {
    S = await api(SES.admin ? 'state' : 'public'); offline(false);
    if (g !== gen) return;
    if (!SES.admin && S.admin) return boot();
    document.title = S.title; update();
  } catch (e) {
    if (e.code === 401) return boot();
    if (e.offline) offline(true); else console.error(e);
  }
  if (g === gen) timer = setTimeout(() => tick(g), document.hidden ? 8000 : 2000);
}
document.addEventListener('visibilitychange', () => { if (!document.hidden) { clearTimeout(timer); tick(gen); } });

// ---- page des joueurs
function publicPage() {
  const app = $('#app'); app.textContent = '';
  const site = el('a.btn', { href: `http://${location.hostname}/`, hidden: true }, 'Site de la LAN'), cards = el('div.cards'), files = el('div'), msg = el('div.msg', { hidden: true }), head = el('div'), empty = el('div.panel.empty', { hidden: true }, el('h2', {}, 'Aucune partie ouverte pour l\'instant'), el('p', {}, 'Les parties apparaissent ici toutes seules.'));
  app.append(el('div.pub', {}, el('header', {}, head, el('div.row', {}, site, el('button.btn', { onclick: login }, 'Organisateur'))), msg, cards, empty, files)); let shown = '';
  const seen = new Map();
  view = { update() {
    if (!head.firstChild) head.append(brand(S.title));
    site.hidden = !S.site; msg.hidden = !S.message; msg.textContent = S.message;
    syncCards(cards, S.servers, seen, publicCard); empty.hidden = S.servers.length > 0;
    const k = JSON.stringify(S.files); if (k !== shown) { shown = k; files.textContent = ''; if (S.files.length) files.append(el('section.panel', { style: 'margin-top:22px' }, el('h2', {}, 'Télécharger les jeux'), el('p.small.muted', {}, 'Depuis le PC serveur, sans internet.'), fileList(S.files))); }
  } };
  if (!SES.ready) SES.local ? setup() : app.firstChild.prepend(el('div.warnbox', {}, 'Le panneau n\'est pas encore réglé : ouvre cette page sur le PC serveur.'));
}
function syncCards(box, list, seen, make) {
  const ids = new Set(list.map(s => s.id));
  for (const [id, c] of seen) if (!ids.has(id)) { c.node.remove(); seen.delete(id); }
  list.forEach((s, i) => {
    const { since, ...rest } = s; const key = JSON.stringify([rest, S.nets]);
    let c = seen.get(s.id);
    if (!c || c.key !== key) {
      const node = make(s); const had = c && c.node.contains(document.activeElement) && document.activeElement.dataset.k;
      if (c) c.node.replaceWith(node); c = { key, node }; seen.set(s.id, c);
      if (had) { const f = node.querySelector(`[data-k="${had}"]`); f && f.focus(); }
    }
    if (box.children[i] !== c.node) box.insertBefore(c.node, box.children[i] || null);
  });
}
// le nom que le jeu montre (« Verdurette »), sinon celui du fichier (« dm1 »)
const mapName = (g, x) => (g && g.maps && g.maps.names || {})[x] || x;
const byName = (g, l) => [...l].sort((a, b) => mapName(g, a).localeCompare(mapName(g, b), 'fr'));
const hasImg = id => !G || (game(id) || {}).img;
function art(s, href) {
  const a = el(href ? 'a.art' : 'div.art', href ? { href, tabindex: '-1', 'aria-hidden': 'true' } : {});
  if (hasImg(s.game)) a.style.backgroundImage = `url(/img/${s.game}.jpg)`; else a.append(el('span.noimg', {}, s.gameName));
  a.append(el('span.state', {}, el('span.pill', { class: s.state }, s.host ? 'Hébergée par ' + s.host : STATES[s.state])));
  return a;
}
function facts(s) {
  const f = el('dl.facts'); const add = (k, v) => v && f.append(el('dt', {}, k), el('dd', {}, v));
  add('Jeu', s.gameName); add('Carte', s.mapName || s.map); add('Mode', s.mode); add('Mot de passe', s.password && (SES.admin ? 'Oui' : 'Oui, demande à l\'organisateur')); add('Note', s.note);
  return f;
}
function playersLine(s) {
  if (!s.max && !s.players) return null;
  const t = s.max ? `${s.players} / ${s.max} joueurs` : plural(s.players, 'joueur');
  return el('div', {}, el('div.small.num', { style: 'margin-bottom:4px;font-weight:800' }, t + (s.bots ? ` + ${plural(s.bots, 'bot')}` : '')), el('div.fill', {}, el('i', { style: `width:${Math.min(100, 100 * s.players / (s.max || 1))}%` })));
}
// Teeworlds web : l'adresse à donner est IP/teeworlds (page du site, elle garde le pseudo), jamais l'IP seule, qui est celle du site
const webAddr = (s, ip = s.ip) => s.play ? ip + '/teeworlds' : `http://${ip}:${s.port}`;
// connexions ouvertes aux joueurs : le câble du switch et le Wi-Fi de la box, chacun avec son adresse
const LINKS = { cable: 'Câble', wifi: 'Wi-Fi' };
const openNets = () => (S.nets || []).filter(n => n.open && LINKS[n.kind]);
function address(s) {
  if (SES.admin && !s.host && !isOn(s)) return null;
  const line = (a, full, tag) => el('div.addr.num', {}, tag && el('small.net', {}, tag), el('span', {}, a), el('button.btn.mini', { 'data-k': 'copy' + (tag || ''), 'aria-label': 'Copier ' + a, onclick: () => copy(full) }, 'Copier'));
  const one = (ip, tag) => { if (!s.web) { const a = ip + (s.port ? ':' + s.port : ''); return line(a, a, tag); } const a = webAddr(s, ip); return line(a, a.startsWith('http') ? a : 'http://' + a, tag); };
  if (!s.ip) return null;
  const l = SES.admin && !s.host && !s.one ? openNets() : [];
  return el('div.addrs', {}, l.length > 1 ? l.map(n => one(n.ip, LINKS[n.kind])) : one(l.length ? l[0].ip : s.ip, ''), s.web && SES.local && !s.play && el('div.small.muted', {}, 'L\'adresse courte « IP/teeworlds » revient quand WAMP est lancé et ouvert au réseau.'));
}
const playWeb = s => s.web && el('a.btn.main', { 'data-k': 'play', href: s.play ? `http://${location.hostname}/teeworlds/?partie=${s.port}` : `http://${location.hostname}:${s.port}/`, target: '_blank', rel: 'noopener' }, 'Jouer');
const fileUrl = n => '/telecharger/' + encodeURIComponent(n);
const fileList = l => el('ul.list', {}, l.map(f => el('li', {}, el('div.grow', { style: 'overflow-wrap:anywhere' }, el('b', {}, f.name), el('div.small.muted', {}, bytes(f.size) + (f.how ? '. ' + f.how : ''))), !f.kept && el('a.btn.mini', { href: fileUrl(f.name), download: f.name }, 'Télécharger'))));
function publicCard(s) {
  const f = S.files.find(x => x.game === s.game);
  return el('article.card', {}, art(s), el('div.in', {}, el('h3', {}, s.name), facts(s), s.known ? playersLine(s) : null, s.list && el('div.small.muted', {}, s.list.join(', ')), address(s),
    s.joinText && el('div.small.muted', {}, s.joinText), (s.join || f || s.web) && el('div.acts', {}, playWeb(s), s.join && el('a.btn.main', { href: s.join }, 'Rejoindre avec Steam'), f && el('a.btn', { href: fileUrl(f.name), download: f.name, title: f.how }, 'Télécharger le jeu'))));
}
function login() {
  const i = el('input', { type: 'password', autocomplete: 'current-password', required: true, 'aria-label': 'Code organisateur' });
  const d = dialog('Espace organisateur', el('form', { onsubmit: act(async () => { await api('login', { code: i.value }); d.close(); location.hash = '#/'; boot(); }) }, el('label.field', {}, el('span', {}, 'Code organisateur'), i), el('div.foot', {}, el('button.btn', { type: 'button', onclick: () => d.close() }, 'Annuler'), el('button.btn.main', { type: 'submit' }, 'Entrer'))));
  i.focus();
}
function codeForm(url, done, label) {
  const a = el('input', { type: 'password', autocomplete: 'new-password', minlength: 6, maxlength: 64, required: true }), b = el('input', { type: 'password', autocomplete: 'new-password', required: true });
  return el('form', { onsubmit: act(async () => { if (a.value !== b.value) throw new Error('Les deux codes sont différents'); await api(url, { code: a.value }); done(); }) },
    el('div.form', {}, el('label.field', {}, el('span', {}, 'Code organisateur'), a, el('small', {}, '6 caractères ou plus')), el('label.field', {}, el('span', {}, 'Encore une fois'), b)), el('div.foot', {}, el('button.btn.main', { type: 'submit' }, label)));
}
function setup() {
  const d = dialog('Bienvenue !', el('div', {}, el('p', {}, 'Choisis le code organisateur. Il permet de gérer les serveurs depuis n\'importe quel PC ou téléphone de la LAN. Les joueurs n\'en ont pas besoin.'), codeForm('setup', () => { d.close(); boot(); }, 'Commencer')));
}

// ---- cadre organisateur
const NAV = [['', 'Jeux et serveurs', 'games'], ['fichiers', 'Fichiers', 'down'], ['mesures', 'État du PC', 'chart'], ['journal', 'Journal', 'log'], ['reglages', 'Réglages', 'gear']];
let seenSeq = +(localStorage.getItem('vu') || 0);
function shell() {
  const app = $('#app'); app.textContent = '';
  const side = el('nav.side', { 'aria-label': 'Menu' }, el('div.top'), NAV.filter(x => !SES.solo || x[0] !== 'fichiers').map(([h, t, i]) => el('a.nav', { href: '#/' + h, 'data-h': h }, icon(i), SES.solo && !h ? 'Serveurs' : t)), SES.site && !document.documentElement.classList.contains('integre') && el('a.nav.site', { href: 'http://localhost/lan-admin/', target: '_top' }, icon('site'), 'Panneau LAN'), el('div.end', {}, SES.local ? el('p.small.muted', {}, 'Sur le PC serveur : pas de code à taper.') : el('button.btn.ghost', { onclick: act(async () => { await api('logout', {}); boot(); }) }, 'Se déconnecter')));
  mon = Moniteur({ href: '#/mesures' }); hist = [];
  api('history?range=10m&id=').then(h => { hist = h.slice(-150); feed(); }).catch(() => {});
  app.append(el('div.shell', {}, side, el('div.col', {}, el('header.topbar', {}, el('a.onair', { href: '#/' }), mon.node), el('main', { id: 'main', tabindex: '-1' }))));
  route();
}
// moniteur du PC et nombre de serveurs, en haut de toutes les pages
let mon = null, hist = [];
function feed() {
  if (!mon || !S || !S.host) return; const h = S.host, t = S.now;
  if (!hist.length || t > hist[hist.length - 1].t) { hist.push({ t, v: { cpu: h.cpu, ram: 100 * h.memUsed / (h.memTotal || 1), down: h.down / 1000, up: h.up / 1000 } }); if (hist.length > 150) hist.shift(); }
  const on = S.servers.filter(s => s.admin && s.state !== 'stopped' && s.state !== 'crashed');
  mon.set({ host: h, hist, servers: on.map(s => ({ name: s.name, cpu: s.admin.cpu, mem: s.admin.mem })), alerts: S.alerts });
  const n = S.servers.filter(s => s.state === 'running' && !s.host).length, w = S.servers.filter(s => s.state === 'starting').length, live = $('.onair');
  live.className = 'onair' + (w ? ' wait' : n ? ' on' : ''); live.textContent = w ? `${plural(w, 'serveur')} en cours de lancement` : n ? `${plural(n, 'serveur')} en ligne, ${plural(S.servers.reduce((x, s) => x + s.players, 0), 'joueur')}` : 'Aucun serveur lancé';
}
function route() {
  if (!SES || !SES.admin) return;
  const p = location.hash.replace(/^#\/?/, '').split('/');
  const m = $('#main'); if (!m) return;
  if (view && view.end) view.end();
  m.textContent = '';
  if (SES.solo && (p[0] === 'fichiers' || p[0] === 'jeux')) { location.replace('#/'); return; }
  const top = p[0] === 'serveur' ? '' : p[0] === 'nouveau' || p[0] === 'jeux' ? '' : p[0];
  document.querySelectorAll('.nav').forEach(a => { const on = a.dataset.h === top; a.classList.toggle('on', on); on ? a.setAttribute('aria-current', 'page') : a.removeAttribute('aria-current'); });
  const pages = { '': homeView, serveur: serverView, nouveau: newServerView, jeux: homeView, fichiers: filesView, mesures: metricsView, journal: eventsView, reglages: settingsView };
  view = (pages[p[0]] || homeView)(m, p[1], p[2]) || {};
  scrollTo(0, 0); update();
}
addEventListener('hashchange', route);
function update() {
  if (!S || !view) return;
  const t = $('.side .top'); if (t && t.dataset.t !== S.title) { t.textContent = ''; t.append(brand(S.title)); t.dataset.t = S.title; }
  if (SES.admin && S.alerts) {
    const a = $('.nav[data-h=journal]'); let b = $('.badge', a);
    const n = S.alerts.length + S.servers.filter(s => s.state === 'crashed' || s.state === 'silent').length;
    if (n && !b) a.append(b = el('span.badge')); if (!n && b) b.remove(); else if (b) b.textContent = n;
  }
  feed(); if (view.update) view.update();
}

// ---- accueil
// quelles connexions les joueurs peuvent utiliser ; détecté tout seul, changé d'un clic sur le PC serveur
function netPanel() {
  const node = el('section.panel.netbar', { 'aria-label': 'Connexions' }); let key = '';
  return { node, update() {
    const k = JSON.stringify([S.nets, S.net, S.netWarning]); if (k === key) return; key = k;
    const had = node.contains(document.activeElement); node.textContent = '';
    const state = kind => { const l = (S.nets || []).filter(n => n.kind === kind), on = l.length && l[0].open; return el('div.netst', { class: on ? 'on' : '' }, el('i'), el('b', {}, LINKS[kind]), el('span', {}, !l.length ? 'pas connecté' : l.map(n => n.ip).join(', ') + (on ? '' : ' · désactivé'))); };
    const opts = [['', 'Câble et Wi-Fi'], ['cable', 'Câble seulement'], ['wifi', 'Wi-Fi seulement']];
    node.append(el('div.row', {}, el('div.grow.nets', {}, state('cable'), state('wifi')), SES.local ? el('div.seg', { role: 'radiogroup', 'aria-label': 'Connexions ouvertes aux joueurs' }, opts.map(([v, t]) => el('button', { type: 'button', role: 'radio', 'aria-checked': String(v === (S.net || '')), onclick: act(async () => {
      if (v === (S.net || '')) return; const n = S.servers.reduce((x, s) => x + (s.web ? s.players : 0), 0);
      if (v && n && !await confirmBox(t + ' ?', `${plural(n, 'joueur')} dans Teeworlds : ceux de l'autre connexion seront déconnectés.`, t, true)) return;
      Object.assign(S, await api('local/net', { net: v })); toast(v ? t + ' pour les joueurs' : 'Câble et Wi-Fi ouverts aux joueurs'); clearTimeout(timer); tick(gen);
    }) }, t))) : ''), S.netWarning ? el('p.small', { role: 'alert', style: 'margin:10px 0 0;color:#ffd27a' }, '⚠ ' + S.netWarning) : '');
    if (had) { const f = node.querySelector('[aria-checked=true]'); if (f) f.focus(); }
  } };
}
// Teeworlds Web : un seul jeu, donc pas de catalogue
const newHref = g => '#/nouveau/' + (g ? g.id : 'teeworldsweb');
const missing = s => !s.host && s.admin && !s.admin.install;   // réglé d'avance : le jeu n'est pas encore sur ce PC
const refresh = () => { clearTimeout(timer); return tick(gen); };
const plain = t => t.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');
const AVAIL = { ready: ['Prêt', 'ok'], zip: ['À préparer', 'y'], host: ['Hébergé par un joueur', ''], absent: ['Jeu à ajouter', 'no'] };
const AVAIL_ORDER = { ready: 0, zip: 1, absent: 2, host: 3 };
// un clic pour jouer : reprend le serveur déjà réglé, sinon en crée un avec les réglages habituels, puis le démarre
async function quickStart(g) {
  if (!g.installs.length && g.zips.length) { await api('local/prepare', { game: g.id, zip: g.zips[0] }); prepDialog(g, () => { const now = game(g.id); if (now.installs.length) quickStart(now).catch(e => toast(e.message, 'bad')); }); return; }
  let s = S.servers.find(x => x.game === g.id && !x.host && !isOn(x) && x.state !== 'stopping'), id = s && s.id;
  if (!id) {
    const ask = (g.settings || []).find(x => x.required && !x.default);
    if (ask) { location.hash = newHref(g); toast(ask.required, 'warn'); return; }
    const o = await api(`options?game=${g.id}&install=${encodeURIComponent(g.installs[0])}`);
    id = (await api('servers', { game: g.id, install: g.installs[0], settings: {}, ports: o.ports, public: true, autoRestart: true })).id;
  }
  try { await api(`servers/${id}/start`, {}); toast(g.name + ' démarre'); } finally { await refresh(); }
  scrollTo({ top: 0, behavior: 'smooth' });
}
const addGame = s => el('button.btn.main', { 'data-k': 'add', onclick: () => gameDialog(game(s.game)) }, 'Ajouter le jeu');
// serveur arrêté : une ligne, avec l'essentiel de ses réglages
function serverRow(s) {
  const href = '#/serveur/' + s.id, no = missing(s);
  return el('article.srow', { class: s.state }, el('a.th', { href, tabindex: '-1', 'aria-hidden': 'true', style: hasImg(s.game) ? `background-image:url(/img/${s.game}.jpg)` : '' }),
    el('div.grow', {}, el('h3', {}, el('a', { href, 'data-k': 'name' }, s.name), s.state === 'crashed' && el('span.pill.crashed', {}, STATES.crashed), no && el('span.tag.no', {}, 'Jeu à ajouter')),
      el('p.small.muted', {}, [s.name !== s.gameName && s.gameName, s.mode, s.mapName || s.map, s.max && `${s.max} places`, s.port && 'port ' + s.port].filter(Boolean).join(' · ')), s.error && el('div.err', {}, s.error)),
    el('div.row', {}, no && SES.local ? addGame(s) : actions(s), el('a.btn', { href, 'data-k': 'manage' }, 'Régler')));
}
function homeView(m, gid) {
  const net = netPanel(), on = el('div.cards'), off = el('div.rows'), seenOn = new Map(), seenOff = new Map(), ports = el('div.ports'), alerts = el('div'), plate = el('small');
  const sw = el('div.switch', { role: 'group', 'aria-label': 'Vue rapide des serveurs' }, el('div.plate', {}, 'ANNOEULAN', plate), ports);
  const nOn = el('span.count'), nOff = el('span.count'), idle = el('p.idle', {}, SES.solo ? 'Aucune partie lancée.' : 'Aucun serveur lancé. Choisis un jeu plus bas : « Lancer » le démarre tout de suite.');
  const offBox = el('section.block', {}, el('h2', {}, 'Serveurs arrêtés ', nOff), off), cat = SES.solo ? null : catalogue(gid);
  m.append(el('div.head', {}, el('h1', {}, SES.solo ? 'Serveurs' : 'Jeux et serveurs'), el('button.btn', { onclick: messageDialog }, 'Message aux joueurs'), !SES.solo && el('button.btn', { title: 'Une partie créée par un joueur depuis son jeu', onclick: () => hostedDialog() }, 'Annoncer la partie d\'un joueur'), SES.solo && SES.local && el('a.btn.main', { href: newHref() }, 'Nouvelle partie')), alerts, net.node,
    el('section.block', {}, el('h2', {}, 'En cours ', nOn), sw, on, idle), offBox, cat ? cat.node : '');
  let pk = '';
  return { end() { cat && cat.end(); }, update() {
    const rank = { starting: 0, stopping: 1, silent: 2, running: 3 }, live = S.servers.filter(s => s.host || isOn(s) || s.state === 'stopping').sort((a, b) => rank[a.state] - rank[b.state]), rest = S.servers.filter(s => !live.includes(s)).sort((a, b) => (b.state === 'crashed') - (a.state === 'crashed') || missing(a) - missing(b));
    net.update(); syncCards(on, live, seenOn, adminCard); syncCards(off, rest, seenOff, serverRow);
    nOn.textContent = live.length || ''; nOff.textContent = rest.length || ''; idle.hidden = live.length > 0; offBox.hidden = !rest.length; sw.hidden = live.length < 5; // peu de serveurs : les cartes suffisent
    for (const t of on.querySelectorAll('[data-since]')) t.textContent = ago(S.now - t.dataset.since);
    plate.textContent = `${live.filter(s => s.state === 'running').length} en ligne · ${plural(live.reduce((n, s) => n + s.players, 0), 'joueur')}`;
    const k = JSON.stringify([live.map(s => [s.id, s.state, s.name, s.players > 0]), S.alerts, S.firewall]);
    if (k !== pk) {
      pk = k; ports.textContent = '';
      for (const s of live) ports.append(el('a.port', { class: `${s.state} plug ${s.players ? 'active' : ''}`, href: s.host ? null : '#/serveur/' + s.id, title: `${s.name} : ${STATES[s.state]}`, 'aria-label': `${s.name} : ${STATES[s.state]}` }, el('i'), el('span', {}, s.name.replace(/^AnnoeuLan /i, ''))));
      alerts.textContent = ''; if (S.firewall) alerts.append(el('div.warnbox', {}, 'Le pare-feu de Windows peut cacher des serveurs aux autres PC. ', el('a', { href: '#/reglages' }, 'Régler le pare-feu'))); for (const a of S.alerts) alerts.append(el('div.warnbox', { role: 'alert' }, '⚠ ' + a));
    }
    if (cat) cat.update();
  } };
}
// tous les jeux, présents ou non : lancer, régler un serveur, ajouter le jeu, annoncer une partie
function catalogue(gid) {
  let filter = 'all', key = '', n = 0; const q = el('input.search', { type: 'search', placeholder: 'Chercher un jeu', 'aria-label': 'Chercher un jeu' }), grid = el('div.games'), chips = el('div.chips'), info = el('div.scaninfo');
  const F = [['all', 'Tous'], ['ready', 'Prêts'], ['absent', 'À ajouter'], ['host', 'Hébergés par un joueur']];
  const pass = (g, f) => f === 'all' || (f === 'ready' ? g.avail === 'ready' || g.avail === 'zip' : g.avail === f);
  const prepAll = el('button.btn', { hidden: true, onclick: act(async () => { await api('local/prepare', {}); prepDialog(null, () => refreshGames()); }) });
  const scanTxt = () => {
    const z = G.games.filter(g => g.avail === 'zip').length; prepAll.hidden = !SES.local || !z; prepAll.textContent = `Préparer ${plural(z, 'jeu').replace('jeus', 'jeux')}`;
    const sc = G.scan || {}; info.textContent = ''; info.className = 'scaninfo' + (sc.running ? ' run' : '');
    info.append(el('i'), el('span', {}, sc.running ? 'Recherche des jeux sur les disques en cours, ' + nf(sc.seen || 0) + ' dossiers vus' : sc.last ? 'Jeux cherchés tout seuls sur les disques de ce PC, il y a ' + ago(Date.now() / 1000 - sc.last) : 'La recherche des jeux démarre quelques secondes après le lancement.'),
      SES.local && !sc.running && el('button.btn.mini', { onclick: scanDialog }, 'Chercher maintenant'));
  };
  const tile = g => {
    const l = S ? S.servers.filter(s => s.game === g.id) : [], up = l.filter(s => s.host || isOn(s)), run = up.find(s => !s.host), av = AVAIL[g.avail] || AVAIL.absent, k = a => g.id + a;
    const tune = el('a.btn', { 'data-k': k('new'), href: newHref(g) }, l.some(s => !s.host) ? 'Nouveau serveur' : 'Régler');
    const acts = !SES.local ? [] : g.kind === 'host' ? [el('button.btn', { 'data-k': k('host'), onclick: () => hostedDialog(null, g.id) }, 'Annoncer une partie')]
      : g.avail === 'absent' ? [el('a.btn.main', { 'data-k': k('new'), href: newHref(g) }, 'Créer un serveur'), el('button.btn', { 'data-k': k('add'), onclick: () => gameDialog(g) }, 'Ajouter le jeu')]
        : [run ? el('a.btn', { 'data-k': k('go'), href: '#/serveur/' + run.id }, 'Gérer') : el('button.btn.main', { 'data-k': k('go'), onclick: act(() => quickStart(g)) }, g.avail === 'zip' ? 'Préparer et lancer' : 'Lancer'), tune];
    return el('article.game', { class: up.length ? 'live' : g.avail }, el('button.pic', { 'data-k': k('pic'), 'aria-label': 'Fiche de ' + g.name, style: g.img ? `background-image:url(/img/${g.id}.jpg)` : '', onclick: () => gameDialog(g) }, g.img ? null : g.name),
      el('div.t', {}, el('h3', {}, g.name), el('div.tags', {}, up.length ? el('span.tag.ok', {}, `${up.length} en cours`) : el('span.tag', { class: av[1] }, av[0]), g.kind === 'dedicated' && g.avail !== 'absent' && !up.length && el('span.tag', { title: LEVELS[g.level || 'check'][1] }, LEVELS[g.level || 'check'][0]), g.net && g.net !== 'yes' && el('span.tag', { title: g.netNote || NETS[g.net][1] }, NETS[g.net][0])), acts.length ? el('div.acts', {}, acts) : ''));
  };
  const draw = () => {
    const had = grid.contains(document.activeElement) && document.activeElement.dataset.k;
    chips.textContent = ''; for (const [k, t] of F) chips.append(el('button.btn', { 'aria-pressed': String(k === filter), onclick: () => { filter = k; draw(); } }, `${t} (${G.games.filter(g => pass(g, k)).length})`));
    grid.textContent = ''; const w = plain(q.value), l = G.games.filter(g => pass(g, filter) && plain(g.name).includes(w)).sort((a, b) => AVAIL_ORDER[a.avail] - AVAIL_ORDER[b.avail]);
    for (const g of l) grid.append(tile(g));
    if (!l.length) grid.append(el('p.muted', {}, filter === 'ready' && !w ? 'Aucun jeu trouvé sur ce PC pour l\'instant. Copie les jeux (dossiers ou zips) sur un disque : ils seront trouvés tout seuls.' : 'Aucun jeu ne correspond.'));
    if (had) { const f = grid.querySelector(`[data-k="${had}"]`); if (f) f.focus({ preventScroll: true }); }
    scanTxt();
  };
  q.addEventListener('input', draw);
  const node = el('section.block', { id: 'tous-les-jeux' }, el('div.head', {}, el('h2', {}, 'Tous les jeux'), prepAll), SES.local ? '' : el('div.warnbox', {}, 'Les serveurs se créent et se lancent depuis le PC serveur.'), G.errors.length ? el('div.warnbox', {}, G.errors.map(x => el('div', {}, x))) : '', info, el('div.row.gfilter', {}, el('div.grow', {}, chips), q), grid);
  const stamp = () => JSON.stringify([S && S.servers.map(s => [s.game, s.id, s.host, isOn(s)])]);
  refreshGames = async () => { await loadGames(); draw(); };
  // pendant une recherche, la liste suit ; sinon une fois par minute
  const poll = setInterval(async () => { if (document.hidden || (!(G.scan && G.scan.running) && ++n % 15)) return; const was = JSON.stringify(G.games.map(g => [g.id, g.avail])); try { await loadGames(); JSON.stringify(G.games.map(g => [g.id, g.avail])) === was ? scanTxt() : draw(); } catch (e) {} }, 4000);
  draw();
  if (location.hash.startsWith('#/jeux')) setTimeout(() => { node.scrollIntoView(); if (gid && game(gid)) gameDialog(game(gid)); }, 0);
  return { node, end() { clearInterval(poll); refreshGames = loadGames; }, update() { const k = stamp(); if (k !== key) { key = k; draw(); } } };
}
const isOn = s => ['running', 'starting', 'silent'].includes(s.state);
async function doAct(s, a, value) { const r = await api(`servers/${s.id}/${a}`, { value }); clearTimeout(timer); tick(gen); return r; }
// full : la page du serveur ; sur les cartes, « Gérer » mène à cette page
function actions(s, full) {
  const n = s.players; const sure = async (t, y) => !n || await confirmBox(t, `${plural(n, 'joueur')} en train de jouer sur « ${s.name} ».`, y, true);
  if (s.state === 'stopping') return [el('button.btn', { disabled: true }, 'Arrêt…'), el('button.btn.danger', { 'data-k': 'kill', onclick: act(() => doAct(s, 'kill')) }, 'Forcer')];
  if (SES.local && missing(s)) return [addGame(s)];
  if (!SES.local) return isOn(s) ? [el('button.btn.danger', { 'data-k': 'stop', onclick: act(async () => { if (await sure('Arrêter ?', 'Arrêter')) await doAct(s, 'stop'); }) }, 'Arrêter')] : [el('span.small.muted', { 'data-k': 'here' }, 'Se lance depuis le PC serveur')];
  if (isOn(s)) return [full && el('button.btn', { 'data-k': 'restart', onclick: act(async () => { if (await sure('Redémarrer ?', 'Redémarrer')) await doAct(s, 'restart'); }) }, 'Redémarrer'), el('button.btn.danger', { 'data-k': 'stop', onclick: act(async () => { if (await sure('Arrêter ?', 'Arrêter')) await doAct(s, 'stop'); }) }, 'Arrêter')];
  return [el('button.btn.main', { 'data-k': 'start', onclick: act(() => doAct(s, 'start')) }, 'Démarrer')];
}
function adminCard(s) {
  if (s.host) return el('article.card', {}, art(s), el('div.in', {}, el('h3', {}, s.name), facts(s), s.known ? playersLine(s) : null, address(s), el('div.acts', {}, el('button.btn', { onclick: () => hostedDialog(s) }, 'Modifier'), el('button.btn.danger', { onclick: act(async () => { await api('hosted/' + s.id, undefined, 'DELETE'); clearTimeout(timer); tick(gen); }) }, 'Retirer'))));
  const href = '#/serveur/' + s.id;
  return el('article.card', {}, art(s, href), el('div.in', {}, el('h3', {}, el('a', { href, 'data-k': 'name' }, s.name)), s.error && el('div.err', {}, s.error), facts(s), s.state === 'starting' && el('div.boot', { role: 'status' }, el('div', {}, 'Lancement depuis ', el('b.num', { 'data-since': s.since })), el('div.run', {}, el('i')), s.admin.line && el('code', {}, s.admin.line)), s.state === 'running' && s.known ? playersLine(s) : null,
    s.state === 'running' && el('div.use.num', {}, el('span', {}, 'Processeur ', el('b', {}, nf(s.admin.cpu, 1) + ' %')), el('span', {}, 'Mémoire ', el('b', {}, bytes(s.admin.mem)))), address(s), el('div.acts', {}, playWeb(s), !isOn(s) && s.state !== 'stopping' && actions(s), el('a.btn', { href, 'data-k': 'manage' }, 'Gérer'), (isOn(s) || s.state === 'stopping') && actions(s))));
}
// un seul endroit pour écrire aux joueurs : dans les parties en cours, ou en haut de leur page
function messageDialog() {
  const on = S.servers.filter(s => s.state === 'running' && !s.host); let where = on.length ? 'jeu' : 'page';
  const i = el('input', { maxlength: 150, 'aria-label': 'Message' }), help = el('small'), go = el('button.btn.main', { type: 'submit' }), seg = el('div.seg', { role: 'radiogroup', 'aria-label': 'Où l\'afficher' });
  const draw = () => {
    seg.textContent = ''; for (const [k, t] of [['jeu', 'Dans les parties'], ['page', 'Sur la page des joueurs']]) seg.append(el('button', { type: 'button', role: 'radio', 'aria-checked': String(k === where), disabled: k === 'jeu' && !on.length, onclick: () => { where = k; if (k === 'page' && !i.value) i.value = S.message || ''; draw(); i.focus(); } }, t));
    const j = where === 'jeu'; i.placeholder = j ? 'Le tournoi commence dans 5 minutes !' : 'Tournoi à 21 h sur Teeworlds !'; i.required = j; go.textContent = j ? 'Envoyer' : 'Afficher';
    help.textContent = j ? `Envoyé tout de suite dans ${plural(on.length, 'partie')} : ${on.map(s => s.name).join(', ')}. Teeworlds l'affiche en grand au milieu de l'écran, les autres jeux dans le chat.` : 'Affiché en haut de la page des joueurs, jusqu\'à ce que tu l\'effaces.' + (on.length ? '' : ' Aucune partie en cours pour l\'instant.');
  };
  const d = dialog('Message aux joueurs', el('form', { onsubmit: act(async () => {
    if (where === 'page') { await api('message', { message: i.value }); S.message = i.value; d.close(); toast(i.value ? 'Message affiché' : 'Message retiré'); return; }
    const r = await api('broadcast', { value: i.value }); d.close(); toast(r.sent ? `Envoyé dans ${plural(r.sent, 'partie')}` : 'Aucune partie en cours', r.sent ? '' : 'warn'); if (r.missed.length) toast('Pas reçu : ' + r.missed.join(', '), 'warn');
  }) }, seg, el('label.field', { style: 'margin-top:14px' }, el('span', {}, 'Message'), i, help), el('div.foot', {}, el('button.btn', { type: 'button', onclick: () => d.close() }, 'Annuler'), go)));
  if (where === 'page') i.value = S.message || ''; draw(); i.focus();
}
function hostedDialog(s, gid) {
  const sel = el('select', {}, G.games.filter(g => g.id !== 'teeworldsweb').map(g => el('option', { value: g.id, selected: g.id === (s ? s.game : gid) }, g.name)));
  const f = { host: el('input', { value: s ? s.host : '', required: true, maxlength: 40 }), name: el('input', { value: s ? s.name : '', maxlength: 60 }), addr: el('input', { value: s ? s.ip : '', placeholder: '192.168.1.20' }), port: el('input', { type: 'number', value: s && s.port || '', min: 1, max: 65535 }), note: el('input', { value: s && s.note || '', maxlength: 150 }) }, pw = el('input', { type: 'checkbox', checked: !!(s && s.password) });
  const fd = (l, i, h) => el('label.field', {}, el('span', {}, l), i, h && el('small', {}, h));
  const d = dialog(s ? 'Modifier l\'annonce' : 'Annoncer la partie d\'un joueur', el('form', { onsubmit: act(async () => { await api('hosted', { id: s ? s.id : '', game: sel.value, host: f.host.value, name: f.name.value, addr: f.addr.value, port: +f.port.value || 0, note: f.note.value, password: pw.checked }); d.close(); location.hash = '#/'; clearTimeout(timer); tick(gen); }) },
    el('p.muted', {}, 'Pour une partie qu\'un joueur héberge depuis son jeu.'), el('div.form', {}, fd('Jeu', sel), fd('Hébergée par', f.host), fd('Nom de la partie', f.name, 'Vide : le nom du jeu'), fd('Adresse du PC', f.addr, 'Facultatif'), fd('Port', f.port, 'Facultatif'), fd('Note', f.note, 'Exemple : version 1.0, équipes de 4'), el('label.check', {}, pw, 'Mot de passe')),
    el('div.foot', {}, el('button.btn', { type: 'button', onclick: () => d.close() }, 'Annuler'), el('button.btn.main', { type: 'submit' }, s ? 'Enregistrer' : 'Annoncer'))), true);
}

// ---- page d'un serveur
function serverView(m, id, tab) {
  tab = tab || 'partie';
  const tabs = [['partie', 'Partie en cours'], ['reglages', 'Réglages'], ['mesures', 'Mesures']];
  const title = el('h1'), pill = el('span.pill'), acts = el('div.row'), err = el('div'), box = el('div');
  m.append(el('div.head', {}, el('div', {}, el('a.small', { href: '#/' }, '← Serveurs'), el('div.row', {}, title, pill)), acts), err, el('div.tabs', {}, tabs.map(([k, t]) => el('a', { href: `#/serveur/${id}/${k}`, class: k === tab ? 'on' : '', 'aria-current': k === tab ? 'page' : null }, t))), box);
  let inner = null, key = '';
  return {
    end() { inner && inner.end && inner.end(); },
    update() {
      const s = byId(id);
      if (!s) { m.textContent = ''; m.append(el('div.panel.empty', {}, el('h2', {}, 'Ce serveur n\'existe plus'), el('a.btn', { href: '#/' }, 'Retour'))); if (inner && inner.end) inner.end(); view = { update() { if (byId(id)) route(); } }; return; }
      title.textContent = s.name; pill.className = 'pill ' + s.state; pill.textContent = STATES[s.state];
      const k = JSON.stringify([s.state, s.error, s.name, s.players, s.web, s.play, s.port, missing(s)]);
      if (k !== key) { key = k; acts.textContent = ''; acts.append(...[playWeb(s), ...actions(s, true)].filter(Boolean)); err.textContent = ''; if (s.error) err.append(el('div.warnbox', { role: 'alert' }, s.error)); if (missing(s)) err.append(waitBox(game(s.game))); }
      if (!inner) inner = { partie: playTab, reglages: settingsTab, mesures: metricsTab }[tab](box, s, id) || {};
      if (inner.update) inner.update(s);
    }
  };
}
function playTab(box, s0, id) {
  const g = game(s0.game) || { cmd: {} };
  const info = el('div'), plist = el('div'), con = el('pre.console', { tabindex: '0', role: 'log', 'aria-label': 'Console' }), dead = { v: false };
  const inp = el('input', { placeholder: g.control ? 'Commande du serveur' : '', 'aria-label': 'Commande', autocomplete: 'off', spellcheck: 'false' }), hist = []; let hi = 0;
  const say = el('input', { placeholder: 'Message aux joueurs dans le jeu', maxlength: 150, 'aria-label': 'Message' });
  const put = (t, c) => { const bottom = con.scrollHeight - con.scrollTop - con.clientHeight < 40; con.append(c ? el('span', { class: c }, t) : t); while (con.childNodes.length > 600) con.firstChild.remove(); if (bottom) con.scrollTop = con.scrollHeight; };
  const form = g.control && el('form.row', { onsubmit: act(async () => { const v = inp.value.trim(); if (!v) return; hist.push(v); hi = hist.length; inp.value = ''; put('> ' + v + '\n', 'you'); const r = await api(`servers/${id}/command`, { value: v }); if (r.output) put(r.output.replace(/\n*$/, '\n')); con.scrollTop = con.scrollHeight; inp.focus(); }) }, el('div.grow', {}, inp), el('button.btn', { type: 'submit' }, 'Envoyer'));
  inp.addEventListener('keydown', e => { if (e.key === 'ArrowUp' || e.key === 'ArrowDown') { e.preventDefault(); hi = Math.max(0, Math.min(hist.length, hi + (e.key === 'ArrowUp' ? -1 : 1))); inp.value = hist[hi] || ''; } });
  // le mode et la carte se choisissent ensemble : la capture du drapeau ne se joue que sur les cartes qui ont des drapeaux
  const mapSet = (g.settings || []).find(x => x.key === 'map'), modeSet = (g.settings || []).find(x => x.key === 'mode' && x.live), mapSel = el('select', { 'aria-label': 'Carte', onchange: () => drawQuick() }), seg = el('div.seg', { role: 'radiogroup', 'aria-label': 'Mode de jeu' });
  let opt = { maps: [], flags: [] }, mode = '', cls = true, touched = false; const now = { mode: '', map: '', classes: true }, clsSet = (g.settings || []).find(x => x.key === 'classes' && x.live), clsSeg = el('div.seg', { role: 'radiogroup', 'aria-label': 'Armes' }), go = el('button.btn.main'), qnote = el('p.small.muted', { style: 'margin:0' });
  const drawQuick = () => {
    const s = byId(id) || s0; seg.textContent = '';
    if (modeSet) for (const o of modeSet.options) seg.append(el('button', { type: 'button', role: 'radio', 'aria-checked': String(o.v === mode), onclick: () => { mode = o.v; touched = true; fillMaps(); drawQuick(); } }, o.label));
    clsSeg.textContent = ''; if (clsSet) for (const [v, t] of [[true, 'Six classes'], [false, 'Jeu de base']]) clsSeg.append(el('button', { type: 'button', role: 'radio', 'aria-checked': String(v === cls), title: v ? 'Sniper, Médecin, Ingénieur, Soutien, Chimiste, Assaut' : 'Le Teeworlds d\'origine, avec ses armes à ramasser', onclick: () => { cls = v; drawQuick(); } }, t));
    const same = mode === now.mode && mapSel.value === now.map && cls === now.classes; touched = !same; go.disabled = same; go.textContent = isOn(s) ? 'Lancer' : 'Enregistrer';
    qnote.textContent = same ? (isOn(s) ? 'C\'est la partie en cours.' : 'Sera utilisé au démarrage.') : !isOn(s) ? 'Sera utilisé au démarrage.' : g.cmd.reload || (!modeSet && g.cmd.map) ? 'Change tout de suite. Les joueurs restent dans la partie.' : 'Le serveur redémarre pour changer.';
  };
  const fillMaps = () => { const was = mapSel.value || now.map, only = mode === 'ctf' && opt.flags && opt.flags.length, l = only ? opt.flags : opt.maps; mapSel.textContent = ''; for (const x of byName(g, l)) mapSel.append(el('option', { value: x }, mapName(g, x))); const hit = l.find(x => x.toLowerCase() === was.toLowerCase()); if (hit) mapSel.value = hit; else if (!only && was) { mapSel.prepend(el('option', { value: was }, mapName(g, was))); mapSel.value = was; } };
  const sync = s => { // ce qui se joue vraiment, y compris après un vote des joueurs
    const m = modeSet ? ((modeSet.options.find(o => o.label === s.mode) || {}).v || now.mode) : '', p = s.map || now.map; if (m === now.mode && p === now.map && go.textContent) return drawQuick();
    now.mode = m; now.map = p; if (!touched) { mode = m; mapSel.textContent = ''; fillMaps(); } drawQuick();
  };
  go.addEventListener('click', act(async () => {
    const s = byId(id), hot = g.cmd.reload || (!modeSet && g.cmd.map);
    if (isOn(s) && !hot && !await confirmBox('Changer la partie ?', 'Ce jeu doit redémarrer pour changer.', 'Redémarrer')) return;
    const label = modeSet ? modeSet.options.find(o => o.v === mode).label + ', ' + mapName(g, mapSel.value) : mapSel.value;
    if (cls !== now.classes) { // les réglages enregistrés, avec le mode et la carte choisis
      const c = await api('servers/' + id), was = c.settings; await api('servers/' + id, { ...c, settings: { ...was, mode, map: mapSel.value, classes: cls } }); now.classes = cls;
      if ((was.mode !== mode || now.mode === mode) && (was.map !== mapSel.value || now.map === mapSel.value)) { toast((isOn(s) ? 'Nouvelle partie : ' : 'Enregistré : ') + label); clearTimeout(timer); tick(gen); return; }
    }
    const r = await doAct(s, modeSet ? 'mode' : 'map', modeSet ? mode + ' ' + mapSel.value : mapSel.value); touched = false; toast(r && r.output && !hot ? r.output : (isOn(s) ? 'Nouvelle partie : ' : 'Enregistré : ') + label);
  }));
  go.addEventListener('click', () => setTimeout(drawQuick, 50));
  const right = el('div', {}, el('section.panel', {}, el('h2', {}, 'En ce moment'), info));
  const quick = el('div', { style: 'display:grid;gap:12px' }, mapSet && el('div', { style: 'display:grid;gap:10px' }, modeSet && seg, clsSet && clsSeg, el('div.row', {}, el('div.grow', {}, mapSel), go), qnote),
    g.cmd.say && el('form.row', { onsubmit: act(async () => { if (!say.value.trim()) return; await api(`servers/${id}/say`, { value: say.value }); say.value = ''; toast('Message envoyé'); }) }, el('div.grow', {}, say), el('button.btn', { type: 'submit' }, 'Envoyer')),
    g.actions && el('div.row', {}, g.actions.map(a => el('button.btn', { onclick: act(async () => { await api(`servers/${id}/command`, { value: a.cmd }); toast(a.label); }) }, a.label))),
    g.links && el('div.row', {}, g.links.map(l => el('button.btn', { onclick: act(async () => { const c = await api('servers/' + id); window.open(`http://${S.ip}:${c.ports[l.port]}/`, '_blank', 'noopener'); }) }, l.label))));
  // la console sert surtout aux pannes : repliée, ouverte toute seule quand le serveur a un problème
  const conBox = el('details.panel', { open: ['crashed', 'silent'].includes(s0.state) || !quick.childNodes.length }, el('summary', {}, el('h2', { style: 'display:inline' }, 'Console')), el('div', { style: 'margin-top:12px' }, con, form, g.control && cmdHelp(g, inp), !g.control && el('p.small.muted', {}, 'Ce jeu n\'accepte pas de commandes depuis le panneau.')));
  conBox.addEventListener('toggle', () => { con.scrollTop = con.scrollHeight; });
  box.append(el('div.two', {}, el('div', {}, quick.childNodes.length ? el('section.panel', {}, el('h2', {}, modeSet ? 'Mode et carte' : 'Actions'), quick) : null, el('section.panel', {}, el('h2', {}, 'Joueurs'), plist), conBox), right));
  if (mapSet) Promise.all([api(`options?game=${g.id}&install=${encodeURIComponent(s0.admin.install)}`), api('servers/' + id)]).then(([o, c]) => { opt = o; now.mode = String((c.settings || {}).mode || ''); if (clsSet) cls = now.classes = (c.settings || {}).classes !== false; now.map = ''; go.textContent = ''; const s = byId(id) || s0; sync({ ...s, map: s.map || (c.settings || {}).map || '' }); }).catch(() => {});
  let pos = '', key = '', t;
  (async function loop() {
    if (dead.v) return;
    try {
      const r = await api(`servers/${id}/log?pos=${pos}&key=${encodeURIComponent(key)}`);
      if (dead.v) return;
      if (r.reset) con.textContent = ''; if (r.text) put(r.text); pos = r.pos; key = r.key;
      if (!con.textContent && !con.dataset.e) { con.dataset.e = 1; }
      con.classList.toggle('muted', !con.textContent);
    } catch { }
    t = setTimeout(loop, document.hidden ? 5000 : 1000);
  })();
  let pt; const kickable = !!g.cmd.kick;
  // équipes (Teeworlds) : spectateur, rouge, bleu ; dans les modes sans équipes : joueur ou spectateur
  const TEAMS = ['tdm', 'ctf', 'lts', 'zone'];
  const teamSel = p => { const sel = el('select.mini', { 'aria-label': 'Équipe de ' + p.name, onchange: act(async () => { const r = await doAct({ id }, 'team', p.id + ' ' + sel.value); toast(`${p.name} : ${sel.selectedOptions[0].textContent.toLowerCase()}`); sel.value = ''; }) }, el('option', { value: '' }, 'Équipe…'), (TEAMS.includes(now.mode) ? [['0', 'Rouge'], ['1', 'Bleue']] : [['0', 'Joueur']]).map(([v, t]) => el('option', { value: v }, t)), el('option', { value: '-1' }, 'Spectateur')); return sel; };
  (async function loop() {
    if (dead.v) return;
    const s = byId(id);
    if (s && s.state === 'running' && s.known) {
      try {
        const l = await api(`servers/${id}/players`); if (dead.v) return;
        const k = JSON.stringify([l, now.mode]); if (k !== plist.dataset.k) {
          plist.dataset.k = k; plist.textContent = '';
          if (!l.length) plist.append(el('p.muted', {}, 'Personne pour l\'instant.'));
          else plist.append(el('div.scroll', {}, el('table', {}, el('tr', {}, el('th', {}, 'Nom'), el('th.num', {}, 'Score'), kickable && el('th')), l.map(p => el('tr', {}, el('td', {}, p.name || '(sans nom)', p.bot && el('span.muted', {}, ' (bot)')), el('td.num', {}, p.score ?? ''), kickable && el('td.num.pacts', {}, g.cmd.team && p.id !== undefined && p.id !== '' && teamSel(p), g.cmd.slay && p.kick && el('button.btn.mini', { title: 'Il réapparaît aussitôt, sans perdre de point', onclick: act(async () => { const r = await api(`servers/${id}/slay`, { value: p.id }); toast(/no living player/.test(r?.output || '') ? `${p.name} n'est pas en jeu en ce moment` : p.name + ' tué'); }) }, 'Tuer'), p.kick && el('button.btn.mini.danger', { onclick: act(async () => { if (await confirmBox('Exclure ?', `${p.name} va être sorti de la partie.`, 'Exclure', true)) { await api(`servers/${id}/kick`, { value: p.id }); toast(p.name + ' exclu'); } }) }, 'Exclure')))))));
        }
      } catch { }
    } else { plist.dataset.k = ''; plist.textContent = ''; plist.append(el('p.muted', {}, s && !s.known && isOn(s) ? 'Ce jeu ne donne pas la liste des joueurs.' : 'Le serveur est arrêté.')); }
    pt = setTimeout(loop, 4000);
  })();
  let ik = '';
  return { end() { dead.v = true; clearTimeout(t); clearTimeout(pt); }, update(s) {
    if (mapSet && opt.maps.length) sync(s); if (s.state === 'crashed' && !ik.includes('"crashed"')) conBox.open = true;
    const k = JSON.stringify([s, S.nets]); if (k === ik) return; ik = k; info.textContent = '';
    const f = facts(s); const add = (a, b) => f.append(el('dt', {}, a), el('dd', {}, b));
    if (isOn(s)) { add('Lancé depuis', ago(S.now - s.since)); add('Processeur', nf(s.admin.cpu, 1) + ' %'); add('Mémoire', bytes(s.admin.mem)); }
    if (s.admin.restarts) add('Relances', String(s.admin.restarts));
    const src = mapImg(g, s.admin.install, s.map);
    info.append(el('div', { style: 'display:grid;gap:12px' }, src && el('img.curmap', { src, alt: 'Carte ' + (s.mapName || s.map), onerror: e => e.target.remove() }), f, isOn(s) && s.known ? playersLine(s) : null, address(s), s.joinText && el('div.small.muted', {}, s.joinText)));
  } };
}

// aide de la console : les commandes utiles du jeu, un clic les met dans la ligne de commande
function cmdHelp(g, inp) {
  const l = g.cmdHelp || []; if (!l.length) return el('p.small.muted', { style: 'margin-top:10px' }, 'Flèches haut et bas : reprendre une commande déjà envoyée.');
  const groups = [...new Set(l.map(x => x.g))]; let cur = 'Tout'; const tabs = el('div.tabs'), body = el('tbody'), q = el('input', { type: 'search', placeholder: 'Chercher une commande', 'aria-label': 'Chercher une commande', style: 'margin-bottom:8px' });
  const draw = () => {
    tabs.textContent = ''; for (const t of ['Tout', ...groups]) tabs.append(el('button.btn.mini', { type: 'button', 'aria-pressed': String(t === cur), onclick: () => { cur = t; draw(); } }, t));
    body.textContent = ''; const f = q.value.toLowerCase();
    for (const x of l.filter(x => (cur === 'Tout' || x.g === cur) && (x.c + ' ' + x.d).toLowerCase().includes(f)))
      body.append(el('tr', { tabindex: '0', title: 'Mettre dans la ligne de commande', onclick: () => put(x), onkeydown: e => { if (e.key === 'Enter') put(x); } }, el('td', {}, el('code', {}, x.c, x.a && el('i', {}, ' ' + x.a))), el('td', {}, x.d)));
  };
  const put = x => { inp.value = x.c + (x.a ? ' ' : ''); inp.focus(); inp.setSelectionRange(inp.value.length, inp.value.length); };
  q.addEventListener('input', draw); draw();
  return el('details.cmdhelp', {}, el('summary', {}, '❔ Commandes possibles (' + l.length + ')'), el('div.in', {}, tabs, q, el('table', {}, body), el('p.hint', {}, 'Clique une commande pour la mettre dans la ligne, complète ce qui est entre < > puis Entrée. [ ] : facultatif. Flèches haut et bas : reprendre une commande déjà envoyée.')));
}
// Formulaire commun : création et réglages, en sections claires avec un résumé à côté
const mapImg = (g, install, name) => g.maps && g.maps.preview && install && name ? `/api/mapimg?game=${encodeURIComponent(g.id)}&install=${encodeURIComponent(install)}&map=${encodeURIComponent(name)}` : '';
// aperçu en grand au survol d'un nom de carte
let tipBox;
function mapTip(target, src, name) {
  if (!src) return;
  target.addEventListener('mouseenter', () => {
    if (!tipBox) { tipBox = el('div.maptip', { 'aria-hidden': 'true' }, el('img', { alt: '' }), el('b')); document.body.append(tipBox); tipBox.firstChild.onerror = () => tipBox.classList.add('noimg'); tipBox.firstChild.onload = () => tipBox.classList.remove('noimg'); }
    const host = target.closest('dialog') || document.body; if (tipBox.parentNode !== host) host.append(tipBox);   // devant les fenêtres
    tipBox.classList.remove('noimg'); tipBox.firstChild.src = src; tipBox.lastChild.textContent = name; tipBox.classList.add('on');
    const r = target.getBoundingClientRect(), w = 420, right = r.right + 14 + w < innerWidth;
    tipBox.style.left = (right ? r.right + 14 : Math.max(8, r.left - w - 14)) + 'px'; tipBox.style.top = Math.max(8, Math.min(innerHeight - 300, r.top - 40)) + 'px';
  });
  target.addEventListener('mouseleave', () => tipBox && tipBox.classList.remove('on'));
}
function mapPick(g, install, all, val, onchange) {   // une carte : vignettes (avec aperçu) ou boutons
  let cur = val; const q = el('input.search', { type: 'search', placeholder: `Chercher parmi ${all.length} cartes`, 'aria-label': 'Chercher une carte' }), grid = el('div.mapgrid', { role: 'radiogroup', 'aria-label': 'Carte' });
  const pics = !!(g.maps && g.maps.preview);
  const draw = () => {
    grid.textContent = ''; const f = q.value.toLowerCase();
    for (const x of byName(g, all).filter(x => (x + ' ' + mapName(g, x)).toLowerCase().includes(f)).slice(0, 300)) {
      const src = mapImg(g, install, x);
      const b = el('button.mapc', { type: 'button', role: 'radio', 'aria-checked': String(x === cur), class: pics ? 'pic' : '', onclick: () => { cur = x; draw(); onchange(); } }, pics && el('span.th', {}, el('img', { src, alt: '', loading: 'lazy', onerror: e => e.target.remove() })), el('span.n', {}, mapName(g, x)));
      if (pics) mapTip(b, src, mapName(g, x)); grid.append(b);
    }
    if (!grid.children.length) grid.append(el('p.muted', {}, 'Aucune carte ne correspond.'));
  };
  q.addEventListener('input', draw); draw();
  return { node: el('div', {}, all.length > 12 && el('div', { style: 'margin-bottom:10px' }, q), grid), get: () => cur, set: x => { cur = x; draw(); } };
}
function mapsField(g, install, st, all, val, onchange) {   // suite de cartes, dans l'ordre
  let chosen = [...val]; const left = el('ul'), right = el('ul'), q = el('input', { type: 'search', placeholder: 'Chercher une carte', 'aria-label': 'Chercher une carte' });
  const draw = () => {
    left.textContent = right.textContent = ''; const f = q.value.toLowerCase();
    for (const x of byName(g, all).filter(x => !chosen.includes(x) && (x + ' ' + mapName(g, x)).toLowerCase().includes(f)).slice(0, 400)) { const b = el('button.grow', { type: 'button', title: 'Ajouter à la suite', onclick: () => { chosen.push(x); draw(); onchange(); } }, el('span.plus', {}, '+'), mapName(g, x)); mapTip(b, mapImg(g, install, x), mapName(g, x)); left.append(el('li', {}, b)); }
    chosen.forEach((x, i) => { const n = el('span.grow', {}, el('span.num', {}, i + 1), mapName(g, x)); mapTip(n, mapImg(g, install, x), mapName(g, x)); right.append(el('li', {}, n, el('button', { type: 'button', 'aria-label': 'Monter ' + mapName(g, x), disabled: !i, onclick: () => { chosen.splice(i - 1, 0, chosen.splice(i, 1)[0]); draw(); onchange(); } }, '↑'), el('button', { type: 'button', 'aria-label': 'Retirer ' + mapName(g, x), onclick: () => { chosen.splice(i, 1); draw(); onchange(); } }, '✕'))); });
    if (!chosen.length) right.append(el('li.muted.small', { style: 'padding:10px' }, 'Aucune : la même carte recommence. Clique une carte à gauche pour l\'ajouter.'));
  };
  q.addEventListener('input', draw); draw();
  return { node: el('div.maps', {}, el('div', {}, el('div.cap', {}, 'Cartes du jeu'), q, el('div', { style: 'height:6px' }), left), el('div', {}, el('div.cap', {}, 'Ordre de passage après la première'), right)), get: () => chosen };
}
const CFG_GROUPS = [
  ['partie', 'Partie', 'Ce que les joueurs voient dans la liste : le nom, le mode de jeu et le nombre de places.'],
  ['cartes', 'Cartes', 'La carte du début, puis celles qui suivent.'],
  ['regles', 'Règles', 'Comment on gagne et combien de temps dure une manche.'],
  ['bots', 'Bots', 'Des joueurs gérés par l\'ordinateur pour compléter les équipes.'],
  ['options', 'Options du jeu', 'À activer ou non selon l\'ambiance de la LAN.'],
  ['reseau', 'Serveur et démarrage', 'Le port du jeu et ce que fait le serveur tout seul.'],
  ['avance', 'Avancé', 'Rarement utile : les valeurs proposées conviennent.']];
const groupOf = st => st.advanced ? 'avance' : st.key === 'ram' ? 'reseau' : st.key.startsWith('bot') ? 'bots' : ['name', 'password', 'max', 'mode', 'world', 'seed', 'eula'].includes(st.key) ? 'partie' : st.type === 'map' || st.type === 'maps' ? 'cartes' : st.type === 'bool' ? 'options' : 'regles';
async function serverForm(g, cur, install, onsave, label, second) {
  const o = await api(`options?game=${g.id}&install=${encodeURIComponent(install.value)}`), get = {}, loc = SES.local, inst = install.value;
  const sec = {}; for (const [k] of CFG_GROUPS) sec[k] = el('div.cfg-body');
  let sum = () => {}, setMap = null;
  const changed = () => { // capture du drapeau : il faut une carte avec des drapeaux
    if (setMap && get.mode && get.map && get.mode() === 'ctf' && (o.flags || []).length && !o.flags.includes(get.map())) { const was = get.map(); setMap(o.flags[0]); toast(`« ${mapName(g, was)} » n'a pas de drapeaux : carte ${mapName(g, o.flags[0])} choisie`, 'warn'); }
    sum();
  };
  const field = (st, input, wide) => el('div.cfg-f', { class: wide ? 'wide' : '' }, el('label.cfg-l', {}, st.label), input, st.help && el('small', {}, st.help));
  const labels = {};   // valeur -> texte, pour le résumé
  for (const st of g.settings || []) {
    const v = cur.settings && st.key in cur.settings ? cur.settings[st.key] : st.default, off = st.local && !loc; let n, i;
    if (st.type === 'bool') {
      i = el('input', { type: 'checkbox', checked: !!v, disabled: off, onchange: changed });
      n = el('label.cfg-sw', {}, el('span', {}, el('b', {}, st.label), st.help && el('small', {}, st.help)), i); get[st.key] = () => i.checked;
    } else if (st.type === 'maps') { const f = mapsField(g, inst, st, o.maps, v || [], changed); n = el('div.cfg-f.wide', {}, el('label.cfg-l', {}, st.label), f.node, st.help && el('small', {}, st.help)); get[st.key] = f.get; }
    else if (st.type === 'map') {
      let val = String(v); const l = [...o.maps]; if (!l.includes(val)) { const same = l.find(x => x.toLowerCase() === val.toLowerCase()); if (same) val = same; else if (cur.id || !l.length) l.unshift(val); else val = l[0]; }
      const f = mapPick(g, inst, l, val, changed); n = el('div.cfg-f.wide', {}, el('label.cfg-l', {}, st.label), f.node, st.help && el('small', {}, st.help)); get[st.key] = f.get; setMap = f.set;
    } else if (st.type === 'select') {
      const l = [...st.options, ...(o.scan[st.key] || [])]; let val = String(v); if (!l.some(x => x.v === val)) val = (l[0] || {}).v;
      labels[st.key] = Object.fromEntries(l.map(x => [x.v, x.label]));
      if (l.length <= 6 && !off) {   // peu de choix : des boutons, tout est visible d'un coup
        let curv = val; const seg = el('div.seg', { role: 'radiogroup', 'aria-label': st.label });
        const draw = () => { seg.textContent = ''; for (const x of l) seg.append(el('button', { type: 'button', role: 'radio', 'aria-checked': String(x.v === curv), onclick: () => { curv = x.v; draw(); changed(); } }, x.label)); };
        draw(); n = field(st, seg, true); get[st.key] = () => curv;
      } else { i = el('select', { disabled: off, onchange: changed }, l.map(x => el('option', { value: x.v, selected: x.v === val }, x.label))); n = field(st, i); get[st.key] = () => i.value; }
    } else if (st.type === 'int') {
      i = el('input', { type: 'number', value: v, min: st.min, max: st.max || null, required: true, disabled: off, oninput: changed });
      const bump = d => () => { const x = Math.max(st.min ?? -1e9, Math.min(st.max ?? 1e9, (+i.value || 0) + d)); i.value = x; changed(); };
      n = field({ ...st, help: [st.help, st.max != null ? `De ${nf(st.min ?? 0)} à ${nf(st.max)}.` : ''].filter(Boolean).join(' ') }, el('div.step', {}, el('button', { type: 'button', 'aria-label': 'Moins', disabled: off, onclick: bump(-1) }, '−'), i, el('button', { type: 'button', 'aria-label': 'Plus', disabled: off, onclick: bump(1) }, '+')));
      get[st.key] = () => +i.value;
    } else if (st.type === 'area') { i = el('textarea', { value: v || '', disabled: off, spellcheck: 'false' }); n = field(st, i, true); get[st.key] = () => i.value; }
    else if (st.type === 'password') {
      i = el('input', { type: 'password', value: v || '', maxlength: 30, disabled: off, autocomplete: 'off', placeholder: 'Aucun', oninput: changed });
      n = field(st, el('div.pw', {}, i, el('button', { type: 'button', 'aria-label': 'Montrer le mot de passe', onclick: () => { i.type = i.type === 'password' ? 'text' : 'password'; } }, '👁')));
      get[st.key] = () => i.value;
    } else { i = el('input', { type: 'text', value: v || '', maxlength: st.max || 300, disabled: off, autocomplete: 'off', oninput: changed, class: st.key === 'name' ? 'big' : '' }); n = field(st, i, st.key === 'name'); get[st.key] = () => i.value; }
    if (off) n.append(el('small', {}, 'Modifiable sur le PC serveur seulement.'));
    sec[groupOf(st)].append(n);
  }
  const ports = {}; const pv = cur.id ? cur.ports : o.ports;
  for (const p of g.ports) {
    if (p.offset || p.fixed) continue;
    const i = el('input', { type: 'number', value: pv[p.key], min: p.lan ? p.default : 1024, max: p.lan || 65500, required: true, oninput: changed }); ports[p.key] = i;
    const help = [p.lan ? `De ${p.default} à ${p.lan}, un port par partie.` : '', p.lan || p.default === pv[p.key] ? '' : `Habituel : ${p.default}.`].filter(Boolean).join(' ');
    sec[p.advanced ? 'avance' : 'reseau'].append(field({ label: p.label + ' (' + p.proto.toUpperCase() + ')', help }, i));
  }
  const sw = (t, h, v) => { const i = el('input', { type: 'checkbox', checked: v, onchange: changed }); return [i, el('label.cfg-sw', {}, el('span', {}, el('b', {}, t), el('small', {}, h)), i)]; };
  const [pub, n1] = sw('Visible par les joueurs', 'Affiché sur la page des parties quand il est lancé.', cur.public ?? true), [ar, n2] = sw('Relancer après une panne', 'Il s\'arrête d\'insister après 5 pannes en 10 minutes.', cur.autoRestart ?? true), [as, n3] = sw('Démarrer avec le panneau', 'Se lance tout seul quand le PC serveur démarre le panneau.', cur.autoStart ?? false), [win, n4] = sw('Montrer la fenêtre du serveur', 'Sur le PC serveur. Utile pour comprendre une panne.', cur.window ?? false);
  sec.reseau.append(el('div.cfg-sws', {}, n1, n2, n3));
  const args = el('input', { value: cur.args || '', disabled: !loc, autocomplete: 'off', spellcheck: 'false' });
  if (g.console && !g.visible) sec.avance.append(el('div.cfg-sws', {}, n4));
  sec.avance.append(field({ label: 'Options de lancement en plus', help: loc ? 'Ajoutées à la fin de la ligne de commande.' : 'Modifiable sur le PC serveur seulement.' }, args, true));
  // les interrupteurs côte à côte dans une même liste
  const opts = [...sec.options.children]; if (opts.length) { sec.options.textContent = ''; sec.options.append(el('div.cfg-sws', {}, opts)); }
  const used = CFG_GROUPS.filter(([k]) => sec[k].children.length), id = 'cfg' + Math.random().toString(36).slice(2, 7);
  const nav = el('nav.cfg-nav', { 'aria-label': 'Étapes' }, used.map(([k, t], n) => el('a', { href: `#${id}-${k}`, onclick: e => { e.preventDefault(); const t2 = document.getElementById(`${id}-${k}`); if (k === 'avance') t2.open = true; t2.scrollIntoView({ behavior: 'smooth', block: 'start' }); } }, el('span', {}, n + 1), t)));
  const sections = used.map(([k, t, h], n) => {
    const head = [el('span.cfg-n', {}, n + 1), el('div', {}, el('h3', {}, t), el('p', {}, h))];
    return k === 'avance' ? el('details.cfg-sec', { id: `${id}-${k}` }, el('summary.cfg-h', {}, head), sec[k]) : el('section.cfg-sec', { id: `${id}-${k}` }, el('div.cfg-h', {}, head), sec[k]);
  });
  // résumé en direct
  const sumBox = el('div.cfg-sumlist'), pic = el('div.cfg-pic'), dirty = el('p.small.cfg-dirty', { role: 'status', hidden: true }, 'Modifications pas encore enregistrées'); let base = null;
  const values = () => { const st = {}; for (const k in get) st[k] = get[k](); const pp = {}; for (const k in ports) pp[k] = +ports[k].value; return { game: g.id, install: install.value, settings: st, ports: pp, public: pub.checked, autoRestart: ar.checked, autoStart: as.checked, window: win.checked, args: args.value }; };
  install.addEventListener('change', () => sum());
  sum = () => {
    const v = {}; for (const k in get) v[k] = get[k](); sumBox.textContent = '';
    const line = (a, b) => b !== '' && b != null && sumBox.append(el('div', {}, el('span', {}, a), el('b', {}, b)));
    line('Nom', v.name); if ('mode' in v) line('Mode', (labels.mode || {})[v.mode] || v.mode); if ('max' in v) line('Places', plural(v.max, 'joueur'));
    if ('map' in v) line('Carte', mapName(g, v.map)); if (v.maps && v.maps.length) line('Ensuite', plural(v.maps.length, 'carte')); if ('password' in v) line('Mot de passe', v.password ? 'Oui' : 'Non');
    for (const p of g.ports) if (ports[p.key] && !p.advanced) line('Port', ports[p.key].value);
    line('Visible', pub.checked ? 'Oui' : 'Non');
    const noFlag = v.mode === 'ctf' && (o.flags || []).length ? (v.maps || []).filter(x => !o.flags.includes(x)) : []; if (noFlag.length) sumBox.append(el('p.small', { style: 'color:#ffd27a;margin:8px 0' }, 'Sans drapeaux, à retirer de la suite : ' + noFlag.map(x => mapName(g, x)).join(', ')));
    const cs = JSON.stringify(values()); if (base === null) base = cs; dirty.hidden = !cur.id || cs === base;
    const src = mapImg(g, inst, v.map); pic.textContent = ''; if (src) pic.append(el('img', { src, alt: 'Aperçu de ' + v.map, onerror: e => e.target.remove() }));
  };
  const form = el('form.cfg', { onsubmit: act(async ev => {
    const v = values(); await onsave(v, !(ev.submitter && ev.submitter.value === 'second')); base = JSON.stringify(v); sum();
  }) }, nav, el('div.cfg-main', {}, sections), el('aside.cfg-sum', {}, el('div.cfg-sumc', {}, el('div.cfg-sumt', {}, g.img && el('img', { src: `/img/${g.id}.jpg`, alt: '' }), el('div', {}, el('small', {}, cur.id ? 'Réglages du serveur' : 'Nouveau serveur'), el('b', {}, g.name))), pic, sumBox, dirty, el('button.btn.main.wide', { type: 'submit' }, label), second && el('button.btn.wide', { type: 'submit', value: 'second' }, second), el('p.small.muted', {}, !cur.id ? (g.installs.length ? 'Tous ces réglages se changent plus tard.' : 'Réglages gardés : le serveur attend le jeu.') : (g.settings || []).some(x => x.reload) ? 'Appliqué tout de suite dans la partie en cours. Le port, le dossier et les options de lancement demandent un redémarrage.' : 'Certains réglages demandent de redémarrer le serveur.'))));
  form.addEventListener('invalid', e => { const d = e.target.closest('details'); if (d) d.open = true; }, true);
  sum();
  return form;
}
// page « nouveau serveur » : plus de place qu'une fenêtre pour bien régler la partie
function newServerView(m, gid, dir) {
  const g = game(gid);
  if (!SES.local) { m.append(el('div.panel.empty', {}, el('h2', {}, 'Sur le PC serveur seulement'), el('p', {}, 'Les serveurs se créent et se lancent depuis le PC serveur.'), el('a.btn', { href: '#/jeux' }, 'Retour aux jeux'))); return; }
  if (!g || g.kind !== 'dedicated') { m.append(el('div.panel.empty', {}, el('h2', {}, 'Ce jeu n\'a pas de serveur dédié'), el('a.btn', { href: '#/jeux' }, 'Retour aux jeux'))); return; }
  dir = dir ? decodeURIComponent(dir) : ''; if (!g.installs.includes(dir)) dir = g.installs[0] || '';
  const ready = g.installs.length > 0, zip = !ready && g.zips[0], wait = ready ? '' : waitBox(g);
  const install = el('select', { 'aria-label': 'Dossier du jeu', onchange: () => load() }, (ready ? g.installs : ['']).map(x => el('option', { value: x, selected: x === dir }, x))), fb = el('div');
  let from = {}; const tpl = el('div.tpl-pick');
  const done = async (v, start) => {
    const { id } = await api('servers', v);
    if (ready && start) { try { await api(`servers/${id}/start`, {}); toast('Serveur créé, il démarre'); } catch (e) { toast(e.message, 'bad'); } } else toast(ready ? 'Serveur créé' : 'Serveur créé : il pourra démarrer dès que le jeu sera sur ce PC');
    await refresh(); location.hash = ready && start ? '#/serveur/' + id : '#/';
    if (zip && start) { await api('local/prepare', { game: g.id, zip }); prepDialog(g, () => refresh()); }
  };
  const load = async () => { fb.textContent = ''; try { fb.append(await serverForm(g, from, install, done, ready ? 'Créer et démarrer' : zip ? 'Créer et préparer le jeu' : 'Créer le serveur', (ready || zip) && 'Créer seulement')); } catch (e) { toast(e.message, 'bad'); } };
  api('templates').then(l => { l = l.filter(t => t.game === g.id); if (!l.length) return; const draw = cur => { tpl.textContent = ''; tpl.append(el('span.small.muted', {}, 'Partir d\'un modèle :'), el('button.btn.mini', { 'aria-pressed': String(!cur), onclick: () => { from = {}; draw(); load(); } }, 'Réglages habituels'), ...l.map(t => el('button.btn.mini', { 'aria-pressed': String(cur === t.id), onclick: () => { from = { settings: t.settings, public: t.public, autoRestart: t.autoRestart, window: t.window }; draw(t.id); load(); } }, t.name))); }; draw(); }).catch(() => {});
  m.append(el('div.head', {}, el('div', {}, el('a.small.muted', { href: SES.solo ? '#/' : '#/jeux' }, SES.solo ? '← Serveurs' : '← Tous les jeux'), el('h1', {}, 'Nouveau serveur ' + g.name))), wait, notes(g),
    g.installs.length > 1 ? el('label.field', { style: 'margin-bottom:16px;max-width:640px' }, el('span', {}, 'Dossier du jeu'), install) : '', tpl, fb);
  load();
}
// modèles : les réglages d'un serveur gardés pour en créer d'autres en un clic (et les matchs de tournoi)
function templatesPanel(g, cur) {
  const list = el('div.tpl-list'), name = el('input', { maxlength: 50, value: cur.settings && cur.settings.name || g.name, 'aria-label': 'Nom du modèle' });
  const draw = async () => {
    const l = (await api('templates')).filter(t => t.game === g.id); list.textContent = '';
    if (!l.length) list.append(el('p.small.muted', {}, 'Aucun modèle pour ' + g.name + '.'));
    for (const t of l) list.append(el('div.tpl', {}, el('b', {}, t.name), el('span.small.muted', {}, [t.settings.mode && (g.settings.find(x => x.key === 'mode') || { options: [] }).options.find(o => o.v === String(t.settings.mode))?.label, mapName(g, t.settings.map), t.settings.max && plural(t.settings.max, 'joueur')].filter(Boolean).join(' · ')),
      el('button.btn.mini.ghost', { 'aria-label': 'Supprimer le modèle ' + t.name, onclick: act(async () => { if (await confirmBox('Supprimer ce modèle ?', `« ${t.name} » ne sera plus proposé. Les serveurs déjà créés restent.`, 'Supprimer', true)) { await api('local/templates/' + t.id, undefined, 'DELETE'); draw(); } }) }, 'Supprimer')));
  };
  draw().catch(e => toast(e.message, 'bad'));
  return el('details.panel', { style: 'margin-top:20px' }, el('summary', {}, el('h2', { style: 'display:inline' }, 'Modèles')), el('p.small.muted', { style: 'margin-top:10px' }, 'Garde les réglages enregistrés de ce serveur sous un nom (par exemple « CTF 8 joueurs »). Ils sont proposés à la création d\'un serveur, et pour lancer les matchs d\'un tournoi (administration du site > Tournois).'),
    el('form.row', { onsubmit: act(async () => { const t = await api('local/templates', { name: name.value, server: cur.id }); toast('Modèle « ' + t.name + ' » enregistré'); draw(); }) }, el('div.grow', {}, name), el('button.btn', { type: 'submit' }, 'Enregistrer comme modèle')), list);
}
function settingsTab(box, s, id) {
  const g = game(s.game);
  if (!g) { box.append(el('div.warnbox', {}, 'La fiche de ce jeu n\'existe plus.')); return; }
  (async () => {
    const cur = await api('servers/' + id);
    const install = el('select', { 'aria-label': 'Dossier du jeu' }, [...new Set([cur.install, ...g.installs])].map(d => el('option', { value: d, selected: d === cur.install }, d || 'Pas encore trouvé sur ce PC')));
    const form = await serverForm(g, cur, install, async v => {
      const r = await api('servers/' + id, v); clearTimeout(timer); tick(gen);
      if (r.restart) { if (await confirmBox('Enregistré', `À appliquer au prochain démarrage : ${r.need.join(', ').toLowerCase()}. Redémarrer maintenant ?`, 'Redémarrer')) await doAct({ id }, 'restart'); } else toast(r.live ? 'Enregistré et appliqué dans la partie en cours' : 'Enregistré');
    }, 'Enregistrer');
    box.append(notes(g), form, SES.local && templatesPanel(g, cur), el('details.panel', { style: 'margin-top:20px' }, el('summary', {}, el('h2', { style: 'display:inline' }, 'Dossier du jeu, suppression')), el('div.row', { style: 'margin-top:12px' }, el('div.grow', {}, install), SES.local && cur.install && el('button.btn', { onclick: act(() => api('local/open', { id })) }, 'Ouvrir')), SES.local && el('div.foot', {}, el('button.btn.danger', { onclick: act(async () => { if (await confirmBox('Supprimer ce serveur ?', 'Il disparaît du panneau. Le jeu et ses fichiers restent sur le disque.', 'Supprimer', true)) { await api('servers/' + id, undefined, 'DELETE'); location.hash = '#/'; clearTimeout(timer); tick(gen); toast('Serveur supprimé'); } }) }, 'Supprimer ce serveur'))));
  })().catch(e => toast(e.message, 'bad'));
}
// serveur réglé avant que le jeu soit là : ce qu'il manque, et comment l'ajouter
function waitBox(g) {
  return el('div.waitbox', {}, el('div.grow', {}, el('b', {}, g.zips.length ? 'Le zip du jeu est sur ce PC, il reste à le préparer.' : 'Ce jeu n\'est pas encore sur ce PC.'), el('p.small', {}, g.zips.length ? 'Le serveur pourra démarrer juste après.' : 'Règle le serveur dès maintenant. Copie ensuite le jeu (dossier ou zip) sur un disque : le serveur s\'y relie tout seul et devient prêt à démarrer. ' + (g.install || ''))), SES.local && el('button.btn', { type: 'button', onclick: () => gameDialog(g) }, 'Ajouter le jeu'));
}
function notes(g) {
  const l = [...(g.notes || [])]; if (g.level && g.level !== 'tested') l.unshift(LEVELS[g.level][1]);
  return l.length ? el('div.warnbox', {}, l.map(x => el('div', {}, x))) : '';
}

// ---- fiche d'un jeu
let refreshGames = loadGames;
async function gameDialog(g) {
  const box = el('div'); const d = dialog(g.name, box, true);
  const draw = async () => {
    g = game(g.id); let zips = [];
    if (SES.local && g.kind === 'dedicated' && !g.installs.length) try { zips = (await api('share')).games.find(x => x.id === g.id).zips || []; } catch (e) { toast(e.message, 'bad'); }
    box.textContent = '';
    if (g.about) box.append(el('p', {}, g.about));
    if (g.net) box.append(el('p', {}, el('b', {}, NETS[g.net][0] + '. '), g.netNote || NETS[g.net][1]));
    if (g.kind === 'host') { box.append(el('p', {}, 'Ce jeu n\'a pas de serveur dédié utilisable : un joueur crée la partie depuis son jeu. Tu peux l\'annoncer pour que tout le monde voie qui héberge et à quelle adresse.'), el('div.foot', {}, el('button.btn', { onclick: () => d.close() }, 'Fermer'), el('button.btn.main', { onclick: () => { d.close(); hostedDialog(null, g.id); } }, 'Annoncer une partie'))); return; }
    box.append(notes(g));
    const add = async dir => { await api('local/install', { game: g.id, dir }); await refreshGames(); toast('Dossier ajouté'); draw(); };
    const tools = SES.local && el('div.row', {}, el('button.btn', { class: g.installs.length ? '' : 'main', onclick: () => folderDialog('Dossier de ' + g.name, add) }, 'Choisir le dossier'), el('button.btn', { onclick: () => folderDialog('Zip de ' + g.name, async zip => { await api('local/prepare', { game: g.id, zip }); prepDialog(g, draw); }, true) }, 'Choisir un zip'));
    if (!g.installs.length) { box.append(g.avail === 'absent' ? el('div.warnbox', {}, el('b', {}, 'Jeu à ajouter. '), 'Il n\'a pas été trouvé sur les disques du PC serveur. Copie son dossier ou son zip sur un disque de ce PC : il sera trouvé tout seul (ou choisis-le ci-dessous).') : '', el('h3', {}, 'Où est le jeu ?'), el('p', {}, g.install), el('p.small.muted', {}, 'Fichier recherché : ' + g.exe.slice(0, 3).join(' ou ')), zips.map(z => el('div.row', { style: 'margin:12px 0' }, el('div.grow', { style: 'overflow-wrap:anywhere' }, el('b', {}, 'Trouvé : ' + z.name), el('div.small.muted', {}, z.path)), el('button.btn.main', { onclick: act(async () => { await api('local/prepare', { game: g.id, zip: z.path }); prepDialog(g, draw); }) }, 'Préparer le serveur'))), tools || el('p', {}, 'Ajoute son dossier ou son zip depuis le PC serveur.'), SES.local && el('div.foot', {}, el('button.btn', { onclick: () => { d.close(); location.hash = newHref(g); } }, 'Régler un serveur dès maintenant'))); return; }
    const install = el('select', {}, g.installs.map(x => el('option', { value: x }, x)));
    box.append(el('label.field', { style: 'margin-bottom:18px' }, el('span', {}, 'Dossier du jeu'), install),
      SES.local ? el('div.foot', { style: 'justify-content:flex-start;margin-top:0' }, el('button.btn.main', { onclick: () => { d.close(); location.hash = '#/nouveau/' + g.id + '/' + encodeURIComponent(install.value); } }, 'Créer un serveur')) : el('p.small.muted', {}, 'Les serveurs se créent sur le PC serveur.'));
    if (tools) { tools.append(el('button.btn.ghost', { onclick: act(async () => { await api('local/install', { game: g.id, dir: install.value }, 'DELETE'); await refreshGames(); draw(); }) }, 'Oublier ce dossier')); box.append(el('details', {}, el('summary', {}, 'Autres dossiers'), tools)); }
  };
  draw();
}
function folderDialog(title, done, zip) { // zip : on choisit un fichier .zip au lieu d'un dossier
  const list = el('ul.list'), cur = el('input', { 'aria-label': 'Dossier', spellcheck: 'false' }), box = el('div', {}, el('form.row', { onsubmit: act(() => go(cur.value)) }, el('div.grow', {}, cur), el('button.btn', { type: 'submit' }, 'Aller')), el('div.scroll', { style: 'margin-top:10px;height:320px' }, list));
  let nb = 0;
  const go = async p => { const n = ++nb, was = cur.value, r = await api('local/folders?path=' + encodeURIComponent(p)); if (n !== nb || cur.value !== was) return; cur.value = r.path; list.textContent = ''; if (r.path) list.append(el('li', {}, el('button.btn.ghost.mini', { onclick: act(() => go(r.up)) }, '↑ Dossier au-dessus'))); for (const x of r.dirs) list.append(el('li', {}, el('button.btn.ghost.mini', { onclick: act(() => go(x)) }, r.path ? x.split(/[\\/]/).filter(Boolean).pop() : x))); if (zip) for (const x of r.zips) list.append(el('li', {}, el('div.grow', { style: 'overflow-wrap:anywhere' }, x.split(/[\\/]/).pop()), el('button.btn.mini.main', { onclick: act(async () => { await done(x); d.close(); }) }, 'Choisir'))); if (zip && r.path && !r.dirs.length && !r.zips.length) list.append(el('li.muted', {}, 'Aucun zip ici.')); };
  const d = dialog(title, box); box.append(el('div.foot', {}, el('button.btn', { onclick: () => d.close() }, 'Annuler'), !zip && el('button.btn.main', { onclick: act(async () => { if (!cur.value) throw new Error('Ouvre d\'abord un dossier'); await done(cur.value); d.close(); }) }, 'Choisir ce dossier')));
  go('').catch(e => toast(e.message, 'bad'));
}
function scanDialog() {
  const txt = el('p'), list = el('ul.list'), foot = el('div.foot'); let dead = false;
  const d = dialog('Recherche des jeux', el('div', {}, txt, el('div.scroll', {}, list), foot)); d.onend = () => { dead = true; refreshGames(); };
  const run = async (start) => {
    try {
      if (start) { const r = await api('local/scan'); if (!r.running) await api('local/scan', {}); }
      const r = await api('local/scan'); if (dead) return;
      txt.textContent = r.running ? `${nf(r.seen)} dossiers vus. ${r.dir}` : `Terminé : ${plural(r.found.filter(f => !f.zip).length, 'dossier')} et ${plural(r.found.filter(f => f.zip).length, 'zip')} de jeu. Les zips se préparent dans la liste des jeux.`; txt.style.overflowWrap = 'anywhere';
      list.textContent = ''; for (const f of r.found) list.append(el('li', {}, el('div.grow', {}, el('b', {}, (game(f.game) || {}).name), el('div.small.muted', {}, f.dir)), f.zip && el('span.tag', {}, 'zip')));
      foot.textContent = ''; foot.append(r.running ? el('button.btn', { onclick: act(() => api('local/scan', { stop: true })) }, 'Arrêter') : el('button.btn.main', { onclick: () => d.close() }, 'Fermer'));
      if (r.running) setTimeout(run, 500);
    } catch (e) { toast(e.message, 'bad'); }
  }; run(true);
}
const prepLine = r => el('div', { role: 'status', style: 'margin:12px 0' }, `${(game(r.game) || {}).name || ''} : ${r.step.toLowerCase()}${r.total ? `, ${bytes(r.got)} sur ${bytes(r.total)}` : ''}`, el('div.fill', { style: 'margin-top:8px' }, el('i', { style: `width:${r.total ? Math.min(100, r.got / r.total * 100) : 0}%` })));
function prepDialog(g, done) {
  const t = el('div'), foot = el('div.foot'); let dead = false;
  const d = dialog(g ? 'Préparation de ' + g.name : 'Préparation des serveurs', el('div', {}, t, foot)); d.onend = () => { dead = true; };
  (async function run() {
    try {
      const r = await api('share'); if (dead) return; const bad = r.games.filter(y => y.error), x = g ? r.games.find(y => y.id === g.id) : { state: bad.length ? '' : 'ready', error: bad.map(y => y.name + ' : ' + y.error).join(' ') }; t.textContent = ''; foot.textContent = '';
      if (r.running) { t.append(prepLine(r)); foot.append(el('button.btn.danger', { onclick: act(() => api('local/prepare', { stop: true })) }, 'Arrêter')); setTimeout(run, 700); return; }
      await refreshGames(); if (x.state === 'ready') { d.close(); toast('Serveur prêt'); } else { t.append(el('p', {}, x.error || 'Préparation arrêtée.')); foot.append(el('button.btn.main', { onclick: () => d.close() }, 'Fermer')); } done();
    } catch (e) { toast(e.message, 'bad'); if (!dead) setTimeout(run, 3000); }
  })();
}

// ---- téléchargements
function filesView(m) {
  const box = el('div'); let dead = false, t = 0, key = '';
  m.append(el('div.head', {}, el('div', {}, el('h1', {}, 'Fichiers pour les joueurs'), el('p.muted', { style: 'margin:4px 0 0' }, 'Ce que les joueurs peuvent télécharger depuis le PC serveur, sans internet.'))), box);
  const load = async () => {
    clearTimeout(t); const r = await api('share'); if (dead) return;
    t = setTimeout(() => load().catch(() => { t = setTimeout(() => load().catch(() => {}), 5000); }), 6000);
    const k = JSON.stringify([r.dir, r.files]); if (k === key) return; const was = document.activeElement && document.activeElement.dataset.k; key = k; box.textContent = '';
    box.append(el('section.panel', {}, el('h2', {}, 'Dossier proposé aux joueurs'), el('p', {}, 'Tout fichier posé dans ce dossier peut être téléchargé : cartes, mods, correctifs, jeux libres. Pour un jeu payant, chaque joueur doit avoir le sien.'), el('div.addr', {}, el('span', { style: 'overflow-wrap:anywhere' }, r.dir)),
      SES.local && el('div.row', { style: 'margin:12px 0' }, el('button.btn', { 'data-k': 'open', onclick: act(() => api('local/share', { open: true })) }, 'Ouvrir le dossier'), el('button.btn', { 'data-k': 'dir', onclick: () => folderDialog('Dossier des téléchargements', async dir => { await api('local/share', { dir }); toast('Dossier changé'); await load(); }) }, 'Changer de dossier')),
      r.files.length ? fileList(r.files) : el('p.muted', {}, 'Le dossier est vide.'), el('p.small.muted', { style: 'margin-top:12px' }, 'Teeworlds n\'est pas dans cette liste : il se joue dans le navigateur, sans téléchargement. Les zips de serveurs se préparent dans ', el('a', { href: '#/jeux' }, 'la liste des jeux'), '.')));
    if (was) { const f = box.querySelector(`[data-k="${was}"]`); if (f) f.focus(); }
  };
  load().catch(e => toast(e.message, 'bad'));
  return { end() { dead = true; clearTimeout(t); } };
}

// ---- mesures
// Une courbe par graphique (deux pour le réseau), repère au survol et au clavier, tableau disponible.
function chart(title, series, opt = {}) {
  const box = el('div.chart'), tb = el('div.scroll', { hidden: true }), btn = el('button.btn.mini.ghost', { 'aria-pressed': 'false', onclick: () => { tb.hidden = !tb.hidden; box.hidden = !tb.hidden; btn.textContent = tb.hidden ? 'Tableau' : 'Courbe'; draw(); } }, 'Tableau');
  const node = el('section.panel', {}, el('div.row', { style: 'margin-bottom:8px' }, el('h3.grow', {}, title), btn), series.length > 1 && el('div.legend', {}, series.map(s => el('span', {}, el('i', { style: 'background:' + s.color }), s.label))), box, tb);
  let pts = [], step = 2, at = -1; const fmt = opt.fmt || (x => nf(x)); const time = (t, s) => new Date(t * 1000).toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit', second: s ? '2-digit' : undefined });
  const nice = m => { const p = Math.pow(10, Math.floor(Math.log10(m))); return [1, 2, 4, 5, 10].map(x => x * p).find(x => x >= m); };
  function draw() {
    if (!tb.hidden) { const every = Math.max(1, Math.ceil(pts.length / 120)); tb.textContent = ''; tb.append(el('table', {}, el('tr', {}, el('th', {}, 'Heure'), series.map(s => el('th.num', {}, s.label))), pts.filter((_, i) => (pts.length - 1 - i) % every === 0).reverse().map(p => el('tr', {}, el('td', {}, time(p.t, step < 10)), series.map(s => el('td.num', {}, fmt(p.v[s.key] || 0))))))); return; }
    const W = Math.max(260, box.clientWidth || 460), H = 190, L = 58, R = 10, T = 12, B = 24; box.textContent = '';
    if (pts.length < 2) { box.append(el('p.muted', { style: 'height:190px;display:grid;place-items:center;margin:0' }, 'Les mesures arrivent…')); return; }
    const max = opt.max || nice(Math.max(opt.min || 1, ...pts.flatMap(p => series.map(s => p.v[s.key] || 0)))), t0 = pts[0].t, t1 = pts[pts.length - 1].t, x = t => L + (W - L - R) * (t - t0) / Math.max(1, t1 - t0), y = v => H - B - (H - B - T) * Math.min(v, max) / max;
    const g = svg('svg', { viewBox: `0 0 ${W} ${H}`, role: 'img', tabindex: '0', 'aria-label': `${title}. Dernière valeur : ${series.map(s => fmt(pts[pts.length - 1].v[s.key] || 0)).join(', ')}` });
    for (const f of [0, .5, 1]) { const Y = y(max * f); g.append(svg('line', { x1: L, x2: W - R, y1: Y, y2: Y, stroke: '#2a4a73', 'stroke-width': 1 }), svg('text', { x: L - 8, y: Y + 4, 'text-anchor': 'end' }, fmt(max * f))); }
    const secs = t1 - t0 < 240;
    for (const f of [0, .5, 1]) g.append(svg('text', { x: L + (W - L - R) * f, y: H - 5, 'text-anchor': ['start', 'middle', 'end'][f * 2] }, time(t0 + (t1 - t0) * f, secs)));
    for (const s of series) { let d = '', prev = null; for (const p of pts) { d += (prev === null || p.t - prev > step * 4 ? 'M' : 'L') + x(p.t).toFixed(1) + ' ' + y(p.v[s.key] || 0).toFixed(1); prev = p.t; } g.append(svg('path', { d, fill: 'none', stroke: s.color, 'stroke-width': 2, 'stroke-linejoin': 'round', 'stroke-linecap': 'round' })); }
    const cross = svg('g', { visibility: 'hidden' }), tip = el('div.tip', { hidden: true }); g.append(cross);
    const show = i => {
      at = i; const p = pts[i]; cross.textContent = ''; tip.textContent = '';
      if (!p) { cross.setAttribute('visibility', 'hidden'); tip.hidden = true; return; }
      const X = x(p.t); cross.setAttribute('visibility', 'visible'); cross.append(svg('line', { x1: X, x2: X, y1: T, y2: H - B, stroke: '#8ea6c6', 'stroke-width': 1 }));
      for (const s of series) cross.append(svg('circle', { cx: X, cy: y(p.v[s.key] || 0), r: 4, fill: s.color, stroke: '#122a4a', 'stroke-width': 2 }));
      tip.hidden = false; tip.append(el('div.muted', {}, time(p.t, step < 10)), ...series.map(s => el('div', {}, el('i', { style: 'background:' + s.color }), el('b', {}, fmt(p.v[s.key] || 0)), ' ' + s.label)));
      const w = tip.offsetWidth, px = X * box.clientWidth / W; tip.style.left = (px + 12 + w > box.clientWidth ? Math.max(0, px - w - 12) : px + 12) + 'px';
    };
    const near = e => { const b = g.getBoundingClientRect(), t = t0 + (t1 - t0) * ((e.clientX - b.left) * W / b.width - L) / (W - L - R); let k = 0; pts.forEach((p, i) => { if (Math.abs(p.t - t) < Math.abs(pts[k].t - t)) k = i; }); show(k); };
    g.addEventListener('pointermove', near); g.addEventListener('pointerdown', near); g.addEventListener('pointerleave', () => show(-1)); g.addEventListener('blur', () => show(-1));
    g.addEventListener('keydown', e => { if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') { e.preventDefault(); show(Math.max(0, Math.min(pts.length - 1, (at < 0 ? pts.length : at) + (e.key === 'ArrowLeft' ? -1 : 1)))); } });
    box.append(g, tip);
  }
  return { node, set(p, st) { pts = p; step = st; if (at < 0 && !box.contains(document.activeElement)) draw(); }, draw };
}
function rangeRow(on) { let r = '10m'; const b = [['10m', '10 dernières minutes'], ['24h', '24 dernières heures']].map(([k, t]) => el('button.btn.mini', { 'aria-pressed': String(k === r), onclick: e => { r = k; b.forEach(x => x.setAttribute('aria-pressed', String(x === e.currentTarget))); on(r); } }, t)); return el('div.chips', { style: 'margin-bottom:16px' }, b); }
function chartSet(box, id, list) {
  let range = '10m', dead = false, t; const wrap = el('div.charts', {}, list.map(c => c.node)); box.append(rangeRow(r => { range = r; clearTimeout(t); load(); }), wrap);
  async function load() { if (dead) return; const r = range; try { const p = await api(`history?range=${r}&id=${id}`); if (dead || r !== range) return; list.forEach(c => c.set(p, r === '24h' ? 60 : 2)); } catch { } t = setTimeout(load, r === '24h' ? 30000 : 4000); }
  const rs = () => list.forEach(c => c.draw()); addEventListener('resize', rs); load();
  return () => { dead = true; clearTimeout(t); removeEventListener('resize', rs); };
}
const BLUE = '#3987e5', ORANGE = '#c98500', pct = x => nf(x) + ' %', kb = x => bytes(x * 1000);
function metricsTab(box, s) {
  const end = chartSet(box, s.id, [chart('Processeur', [{ key: 'cpu', label: 'Processeur', color: BLUE }], { fmt: x => nf(x, 1) + ' %', min: 5 }), chart('Mémoire', [{ key: 'ram', label: 'Mémoire', color: BLUE }], { fmt: x => bytes(x * 1e6), min: 50 }), chart('Joueurs', [{ key: 'players', label: 'Joueurs', color: BLUE }], { min: 4 })]);
  return { end };
}
function metricsView(m) {
  const stats = el('div.stats'), tab = el('div'); m.append(el('div.head', {}, el('h1', {}, 'Mesures du PC serveur')), stats);
  const end = chartSet(m, '', [chart('Processeur', [{ key: 'cpu', label: 'Processeur', color: BLUE }], { fmt: pct, max: 100 }), chart('Mémoire', [{ key: 'ram', label: 'Mémoire', color: BLUE }], { fmt: pct, max: 100 }), chart('Réseau', [{ key: 'down', label: 'Reçu par seconde', color: BLUE }, { key: 'up', label: 'Envoyé par seconde', color: ORANGE }], { fmt: kb, min: 100 }), chart('Joueurs', [{ key: 'players', label: 'Joueurs', color: BLUE }], { min: 4 })]);
  m.append(el('section.panel', { style: 'margin-top:18px' }, el('h2', {}, 'Par serveur'), tab));
  const stat = (l, v, s, p) => el('div.stat', {}, el('div.l', {}, l), el('div.v', {}, v), p != null && el('div.meter', { class: p >= 90 ? 'hot' : '' }, el('i', { style: `width:${p}%` })), el('div.s', {}, s));
  return { end, update() {
    const h = S.host; stats.textContent = ''; const mp = 100 * h.memUsed / (h.memTotal || 1);
    stats.append(stat('Processeur', pct(h.cpu), `${h.cores} cœurs${h.cpuName ? ', ' + h.cpuName : ''}`, h.cpu), stat('Mémoire', pct(mp), `${bytes(h.memUsed)} sur ${bytes(h.memTotal)}`, mp), ...(h.disks || []).map(d => stat('Disque ' + d.path, bytes(d.free), 'libres sur ' + bytes(d.total), 100 * (1 - d.free / d.total))), stat('Réseau', bytes(h.down + h.up) + '/s', `Reçu ${bytes(h.down)}/s, envoyé ${bytes(h.up)}/s`), stat('PC allumé depuis', ago(h.uptime), h.name));
    const l = S.servers.filter(s => s.admin && isOn(s)); tab.textContent = '';
    if (!l.length) return tab.append(el('p.muted', {}, 'Aucun serveur lancé.'));
    tab.append(el('div.scroll', {}, el('table', {}, el('tr', {}, el('th', {}, 'Serveur'), el('th.num', {}, 'Processeur'), el('th.num', {}, 'Mémoire'), el('th.num', {}, 'Joueurs'), el('th.num', {}, 'Lancé depuis')), l.sort((a, b) => b.admin.cpu - a.admin.cpu).map(s => el('tr', {}, el('td', {}, el('a', { href: `#/serveur/${s.id}/mesures` }, s.name)), el('td.num', {}, nf(s.admin.cpu, 1) + ' %'), el('td.num', {}, bytes(s.admin.mem)), el('td.num', {}, s.known ? String(s.players) : '–'), el('td.num', {}, ago(S.now - s.since)))))));
  } };
}

// ---- journal
function eventsView(m) {
  const list = el('div'); let seq = -1; const IC = { ok: ['✓', 'Bien'], info: ['•', 'Information'], warn: ['!', 'Attention'], error: ['✕', 'Erreur'] };
  m.append(el('div.head', {}, el('h1', {}, 'Journal')), el('section.panel', {}, list));
  return { async update() {
    if (S.seq === seq) return; seq = S.seq;
    try { const l = await api('events'); list.textContent = ''; if (!l.length) list.append(el('p.muted', {}, 'Rien pour l\'instant.')); for (const e of l) { const d = new Date(e.t * 1000), today = d.toDateString() === new Date().toDateString(); list.append(el('div.ev', { class: e.level }, el('time.num', {}, (today ? '' : d.toLocaleDateString('fr-FR', { day: '2-digit', month: '2-digit' }) + ' ') + d.toLocaleTimeString('fr-FR')), el('span.ic', { title: IC[e.level][1], 'aria-label': IC[e.level][1] }, IC[e.level][0]), el('div', {}, e.name && el('b', {}, e.name + ' : '), e.text))); } } catch (e) { seq = -1; }
  } };
}

// ---- réglages du panneau
function settingsView(m) {
  m.append(el('div.head', {}, el('h1', {}, 'Réglages du panneau')));
  if (!SES.local) { m.append(el('div.panel.empty', {}, el('h2', {}, 'Sur le PC serveur seulement'), el('p', {}, 'Pour ta sécurité, ces réglages se changent sur le PC serveur lui-même.'), el('button.btn', { onclick: act(async () => { await api('logout', {}); boot(); }) }, 'Se déconnecter'))); return; }
  const box = el('div'); m.append(box);
  const load = async () => {
    const [c, w] = await Promise.all([api('local/settings'), api('local/site'), S || api('state').then(x => { S = S || x; })]); // page ouverte directement : l'état n'est pas encore lu
    box.textContent = '';
    const f = { title: el('input', { value: c.title, maxlength: 50, required: true }), ip: el('select', {}, el('option', { value: '' }, 'Choix automatique (' + S.ip + ')'), c.nets.map(n => el('option', { value: n.ip, selected: n.ip === c.ip }, `${LINKS[n.kind] || n.name} : ${n.ip}`))), port: el('input', { type: 'number', value: c.port, min: 1024, max: 65500, required: true }), java: el('input', { value: c.java, placeholder: c.javaFound || 'Java introuvable' }), auto: el('input', { type: 'checkbox', checked: c.autostart, disabled: !c.windows }), cpu: el('input', { type: 'number', value: c.alerts.cpu, min: 0, max: 100 }), ram: el('input', { type: 'number', value: c.alerts.ram, min: 0, max: 100 }), disk: el('input', { type: 'number', value: c.alerts.disk, min: 0, max: 10000 }) };
    const fd = (l, i, h) => el('label.field', {}, el('span', {}, l), i, h && el('small', {}, h)); const urls = (openNets().length ? openNets() : [{ ip: S.ip }]).map(n => [LINKS[n.kind], `http://${n.ip}:${S.port}`]);
    box.append(el('section.panel', {}, el('h2', {}, 'Page des parties, pour les joueurs'), el('p', {}, 'La liste des parties en cours. Pour jouer à Teeworlds, donne plutôt l\'adresse « IP/teeworlds » affichée sur sa carte.'), urls.map(([t, u]) => el('div.addr', { style: 'max-width:420px;margin-bottom:6px' }, t && el('small.net', {}, t), el('span', {}, u), el('button.btn.mini', { onclick: () => copy(u) }, 'Copier')))),
      el('section.panel', {}, el('h2', {}, 'Pare-feu Windows'), c.firewall.length ? el('div', {}, el('p', {}, `${plural(c.firewall.length, 'programme')} sans autorisation : les autres PC risquent de ne pas voir ces serveurs.`), el('details', { style: 'margin-bottom:10px' }, el('summary', {}, 'Voir la liste'), el('ul.small.muted', {}, c.firewall.map(x => el('li', { style: 'overflow-wrap:anywhere' }, x))))) : el('p', {}, '✓ Tout est autorisé sur le réseau local.'), el('p.small.muted', {}, 'Windows demande une confirmation. Seul le réseau local est autorisé, pas internet.'), el('button.btn', { class: c.firewall.length ? 'main' : '', onclick: act(async () => { await api('local/firewall', {}); toast('Demande envoyée à Windows'); setTimeout(() => load().catch(() => {}), 6000); }) }, 'Autoriser dans le pare-feu')),
      SES.solo ? '' : el('section.panel', {}, el('h2', {}, 'Panneau LAN du site'), el('p', {}, 'Gère les sites de la LAN dans WAMP : activer, désactiver, modération du chat, jeux à télécharger. Les deux panneaux se relient tout seuls.'),
        el('p', {}, w.linked ? `✓ Relié${w.version ? ', version ' + w.version : ''}.` : w.version ? 'Trouvé, pas encore relié.' : 'Pas encore installé : lance installer-wamp.bat, dans le dossier Panneau-LAN.'), w.www && el('p.small.muted', { style: 'overflow-wrap:anywhere' }, w.www),
        el('div.row', {}, w.version && !w.linked && el('button.btn.main', { onclick: act(async () => { await api('local/site', { dir: w.www }); toast('Panneaux reliés'); SES.site = true; shell(); }) }, 'Relier'), w.linked && el('a.btn', { href: 'http://localhost/lan-admin/' }, 'Ouvrir'), el('button.btn', { onclick: () => folderDialog('Dossier www de WAMP', async dir => { await api('local/site', { dir }); toast('Panneaux reliés'); SES.site = true; shell(); }) }, 'Choisir le dossier www'))),
      el('section.panel', {}, el('h2', {}, 'Panneau'), el('form', { onsubmit: act(async () => { const r = await api('local/settings', { title: f.title.value, ip: f.ip.value, port: +f.port.value, java: f.java.value, autostart: f.auto.checked, alerts: { cpu: +f.cpu.value, ram: +f.ram.value, disk: +f.disk.value } }); toast(r.restart ? 'Enregistré. Le nouveau port servira au prochain lancement du panneau.' : 'Enregistré'); clearTimeout(timer); tick(gen); }) }, el('div.form', {}, fd('Titre', f.title), fd('Adresse donnée en premier', f.ip, 'Chaque joueur reçoit de toute façon celle de sa connexion.'), fd('Port de la page', f.port), SES.solo ? '' : fd('Java (Minecraft)', f.java, 'Vide : trouvé tout seul.'), fd('Alerte processeur (%)', f.cpu, '0 : jamais'), fd('Alerte mémoire (%)', f.ram, '0 : jamais'), fd('Alerte disque (Go libres)', f.disk), el('label.field.check', {}, f.auto, el('span', { style: 'margin:0' }, 'Lancer le panneau avec Windows'))), el('div.foot', {}, el('button.btn.main', { type: 'submit' }, 'Enregistrer')))),
      el('section.panel', {}, el('h2', {}, 'Changer le code organisateur'), el('p.small.muted', {}, 'Tous les autres appareils seront déconnectés.'), codeForm('local/code', () => { toast('Code changé'); load(); }, 'Changer le code')),
      el('section.panel', {}, el('h2', {}, 'Quitter'), el('p', {}, 'Arrête proprement tous les serveurs, puis le panneau.'), el('button.btn.danger', { onclick: act(async () => { if (await confirmBox('Tout arrêter ?', 'Tous les serveurs de jeu et le panneau vont se fermer.', 'Tout arrêter', true)) { await api('local/quit', {}); gen++; clearTimeout(timer); $('#app').textContent = ''; $('#app').append(el('p.loading', {}, 'Le panneau s\'arrête. Tu peux fermer cette page.')); } }) }, 'Tout arrêter et quitter')), el('p.small.muted', {}, `Version ${c.version}. Réglages dans ${c.data}`));
  }; load().catch(e => toast(e.message, 'bad'));
}
boot();
