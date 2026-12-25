/* Panneau LAN — page « Performances » : le PC serveur en direct et les journaux d'erreurs.
   Les mesures ne sont demandées que quand la page est ouverte et visible (2 s), les journaux toutes les 5 s. */
(function () {
  'use strict';
  var pane = document.getElementById('p-perf'); if (!pane || !window.fetch) return;
  var $ = function (id) { return document.getElementById(id); };
  var NS = 'http://www.w3.org/2000/svg';
  var C_IN = '#6b93f5', C_OUT = '#d9823a';   // réception / envoi (validés pour les daltoniens sur fond sombre)
  var lv = 'problems', srcs = { apache: true, php: true, jeux: true }, seen = 0, logs = [], events = [], files = {};
  try { seen = +localStorage.getItem('lan-admin-logs-seen') || 0; } catch (e) {}

  function h(tag, cls, text) { var e = document.createElement(tag); if (cls) e.className = cls; if (text != null) e.textContent = text; return e; }
  function size(b) { if (b == null) return '—'; var u = ['o', 'Ko', 'Mo', 'Go', 'To'], i = 0; while (b >= 1024 && i < 4) { b /= 1024; i++; } return (i ? b.toFixed(b < 10 ? 1 : 0).replace('.', ',') : Math.round(b)) + ' ' + u[i]; }
  function rate(b) { return size(b) + '/s'; }
  function dur(s) { s = Math.max(0, Math.round(s)); var d = Math.floor(s / 86400), hh = Math.floor(s % 86400 / 3600), m = Math.floor(s % 3600 / 60); return d ? d + ' j ' + hh + ' h' : hh ? hh + ' h ' + m + ' min' : m ? m + ' min' : s + ' s'; }
  function when(t) { var d = new Date(t * 1000), now = new Date(), p = function (n) { return (n < 10 ? '0' : '') + n; };
    var hm = p(d.getHours()) + ':' + p(d.getMinutes()) + ':' + p(d.getSeconds());
    return d.toDateString() === now.toDateString() ? hm : p(d.getDate()) + '/' + p(d.getMonth() + 1) + ' ' + hm; }
  function level(pct) { return pct >= 90 ? 'err' : pct >= 70 ? 'warn' : ''; }
  function gauge(tile, pct) { var g = tile.querySelector('.pf-g'); g.className = 'pf-g ' + level(pct); g.firstChild.style.width = Math.min(100, pct) + '%'; }

  /* courbe des 5 dernières minutes, avec la valeur au survol */
  function spark(box, pts, series, max, fmt) {
    var W = box.clientWidth || 260, H = 56, n = pts.length;
    var top = max || 1; if (!max) pts.forEach(function (p) { series.forEach(function (s) { top = Math.max(top, p.v[s.k] || 0); }); });
    top *= max ? 1 : 1.15;
    var x = function (i) { return n < 2 ? W : i * W / (n - 1); }, y = function (v) { return H - 2 - (H - 6) * Math.min(1, (v || 0) / top); };
    var svg = document.createElementNS(NS, 'svg'); svg.setAttribute('viewBox', '0 0 ' + W + ' ' + H); svg.setAttribute('preserveAspectRatio', 'none');
    var base = document.createElementNS(NS, 'line'); base.setAttribute('x1', 0); base.setAttribute('x2', W); base.setAttribute('y1', H - 1.5); base.setAttribute('y2', H - 1.5); base.setAttribute('stroke', 'rgba(255,255,255,.1)'); svg.appendChild(base);
    series.forEach(function (s, si) {
      if (n < 2) return;
      var d = pts.map(function (p, i) { return (i ? 'L' : 'M') + x(i).toFixed(1) + ' ' + y(p.v[s.k]).toFixed(1); }).join(' ');
      if (si === 0) { var a = document.createElementNS(NS, 'path'); a.setAttribute('d', d + ' L' + W + ' ' + H + ' L0 ' + H + ' Z'); a.setAttribute('fill', s.c); a.setAttribute('opacity', '.12'); svg.appendChild(a); }
      var l = document.createElementNS(NS, 'path'); l.setAttribute('d', d); l.setAttribute('fill', 'none'); l.setAttribute('stroke', s.c); l.setAttribute('stroke-width', '2'); l.setAttribute('vector-effect', 'non-scaling-stroke'); l.setAttribute('stroke-linejoin', 'round'); svg.appendChild(l);
    });
    var cur = document.createElementNS(NS, 'line'); cur.setAttribute('y1', 0); cur.setAttribute('y2', H); cur.setAttribute('stroke', 'rgba(255,255,255,.35)'); cur.setAttribute('vector-effect', 'non-scaling-stroke'); cur.style.display = 'none'; svg.appendChild(cur);
    box.textContent = ''; box.appendChild(svg);
    var tip = h('div', 'tip'); tip.hidden = true; box.appendChild(tip);
    box.onmousemove = function (e) {
      if (n < 2) return;
      var r = box.getBoundingClientRect(), i = Math.max(0, Math.min(n - 1, Math.round((e.clientX - r.left) / r.width * (n - 1)))), p = pts[i];
      cur.setAttribute('x1', x(i)); cur.setAttribute('x2', x(i)); cur.style.display = '';
      tip.hidden = false; tip.style.left = Math.max(60, Math.min(r.width - 60, x(i) / W * r.width)) + 'px';
      tip.textContent = when(p.t) + ' · ' + series.map(function (s) { return (s.n ? s.n + ' ' : '') + fmt(p.v[s.k] || 0); }).join(' · ');
    };
    box.onmouseleave = function () { tip.hidden = true; cur.style.display = 'none'; };
  }
  function key(c, label, val) { var k = h('span', 'k'), i = h('i'); i.style.background = c; k.appendChild(i); k.appendChild(document.createTextNode(label + ' ' + val)); return k; }
  function table(cols, rows, empty) {
    if (!rows.length) return h('p', 'muted', empty);
    var t = h('table', 'pf-tab'), tr = h('tr');
    cols.forEach(function (c) { tr.appendChild(h('th', c[1] ? 'n' : '', c[0])); }); t.appendChild(h('thead')).appendChild(tr);
    var b = t.appendChild(h('tbody'));
    rows.forEach(function (r) { var tr = h('tr'); r.forEach(function (v, i) { tr.appendChild(h('td', cols[i][1] ? 'n' : '', v)); }); b.appendChild(tr); });
    return t;
  }

  function drawPerf(d) {
    var p = d.perf;
    $('pf-live').hidden = !p; $('pf-off').hidden = !!p;
    if (!p) {
      $('pf-off-t').textContent = d.gp ? 'Mets à jour le programme des serveurs de jeux' : 'Mesures en direct indisponibles';
      $('pf-off-p').innerHTML = d.gp ? 'La version ouverte ne donne pas encore les mesures : double-clique sur <b>« Panneau LAN »</b> sur le Bureau, la nouvelle version la remplace toute seule.'
        : 'Les mesures du PC viennent du programme des serveurs de jeux : double-clique sur <b>« Panneau LAN »</b> sur le Bureau. ' + (d.disk.free != null ? 'Disque des sites : ' + size(d.disk.free) + ' libres sur ' + size(d.disk.total) + '. ' : '') + 'Les journaux d’erreurs ci-dessous restent lisibles.';
      events = []; drawLogs(); return;
    }
    var o = p.host, hist = p.hist || [], ram = o.memTotal ? 100 * o.memUsed / o.memTotal : 0;
    $('pf-host').textContent = [o.name, o.cpuName && o.cpuName.trim() + ' (' + o.cores + ' cœurs)', o.os, 'allumé depuis ' + dur(o.uptime), 'PHP ' + d.php].filter(Boolean).join(' · ');
    var al = $('pf-alerts'); al.textContent = '';
    (p.alerts || []).forEach(function (t) { var b = h('div', 'flash warn'); b.appendChild(h('span', 'lvl warn', 'Alerte')); b.appendChild(document.createTextNode(' ' + t)); al.appendChild(b); });

    var t = $('pt-cpu'); t.querySelector('.pf-v').textContent = Math.round(o.cpu) + ' %';
    t.querySelector('.pf-s').textContent = o.cpu >= 90 ? 'Saturé : les parties peuvent ramer' : o.cpu >= 70 ? 'Chargé' : 'Normal';
    gauge(t, o.cpu); spark(t.querySelector('.spark'), hist, [{ k: 'cpu', c: C_IN }], 100, function (v) { return Math.round(v) + ' %'; });

    t = $('pt-ram'); t.querySelector('.pf-v').textContent = Math.round(ram) + ' %';
    t.querySelector('.pf-s').textContent = size(o.memUsed) + ' utilisés sur ' + size(o.memTotal);
    gauge(t, ram); spark(t.querySelector('.spark'), hist, [{ k: 'ram', c: C_IN }], 100, function (v) { return Math.round(v) + ' %'; });

    t = $('pt-net'); t.querySelector('.pf-v').textContent = rate(o.down + o.up);
    var s = t.querySelector('.pf-s'); s.textContent = ''; s.appendChild(key(C_IN, '↓ reçu', rate(o.down))); s.appendChild(key(C_OUT, '↑ envoyé', rate(o.up)));
    spark(t.querySelector('.spark'), hist, [{ k: 'down', c: C_IN, n: '↓' }, { k: 'up', c: C_OUT, n: '↑' }], 0, function (v) { return rate(v * 1000); });

    t = $('pt-io'); t.querySelector('.pf-v').textContent = rate(o.read + o.write);
    s = t.querySelector('.pf-s'); s.textContent = ''; s.appendChild(key(C_IN, 'lecture', rate(o.read))); s.appendChild(key(C_OUT, 'écriture', rate(o.write)));
    spark(t.querySelector('.spark'), hist, [{ k: 'read', c: C_IN, n: 'lecture' }, { k: 'write', c: C_OUT, n: 'écriture' }], 0, function (v) { return rate(v * 1000); });

    var cores = $('pf-cores'); if (cores.children.length !== (o.perCore || []).length) { cores.textContent = ''; (o.perCore || []).forEach(function (_, i) { var c = h('div', 'pf-core'), b = h('div', 'b'); b.appendChild(h('i')); c.appendChild(b); c.appendChild(h('span')); cores.appendChild(c); }); }
    (o.perCore || []).forEach(function (v, i) { var c = cores.children[i]; c.querySelector('i').style.height = Math.min(100, v) + '%'; c.lastChild.textContent = '#' + (i + 1) + ' ' + Math.round(v) + '%'; c.title = 'Cœur ' + (i + 1) + ' : ' + Math.round(v) + ' %'; });

    var dk = $('pf-disks'); dk.textContent = '';
    (o.disks || []).forEach(function (x) {
      var used = x.total ? 100 * (x.total - x.free) / x.total : 0, w = h('div', 'pf-disk'), tt = h('div', 't');
      tt.appendChild(h('b', '', x.path)); tt.appendChild(h('span', '', size(x.free) + ' libres sur ' + size(x.total)));
      var g = h('div', 'pf-g ' + level(used)); g.appendChild(h('i')).style.width = used + '%';
      w.appendChild(tt); w.appendChild(g); dk.appendChild(w);
    });
    if (!dk.children.length) dk.appendChild(h('p', 'muted', 'Aucun disque mesuré.'));

    var pr = $('pf-procs'); pr.textContent = '';
    pr.appendChild(table([['Programme'], ['Processeur', 1], ['Mémoire', 1]], (p.procs || []).map(function (x) { return [x.name, x.cpu.toFixed(1).replace('.', ',') + ' %', size(x.mem)]; }), 'Mesure en cours…'));
    var sv = $('pf-srv'); sv.textContent = '';
    var ST = { running: 'En marche', starting: 'Démarre', stopping: 'S’arrête', crashed: 'Arrêté sur une erreur', silent: 'Ne répond plus' };
    sv.appendChild(table([['Partie'], ['État'], ['Joueurs', 1], ['Processeur', 1], ['Mémoire', 1]], (p.servers || []).map(function (x) {
      return [x.name + (x.game && x.game !== x.name ? ' (' + x.game + ')' : ''), ST[x.state] || x.state, x.players + (x.max ? ' / ' + x.max : ''), x.cpu.toFixed(1).replace('.', ',') + ' %', size(x.mem)];
    }), 'Aucune partie lancée.'));

    events = (p.events || []).map(function (e) { return { t: e.t, lv: e.level === 'ok' ? 'info' : e.level, src: 'jeux', msg: (e.name ? e.name + ' : ' : '') + e.text, kind: '', who: '' }; });
    drawLogs();
  }

  /* journaux : Apache, PHP et événements des serveurs de jeux, les plus récents d'abord */
  var LV = [['problems', 'Erreurs et avertissements'], ['error', 'Erreurs'], ['all', 'Tout']];
  var SRC = [['apache', 'Apache'], ['php', 'PHP'], ['jeux', 'Serveurs de jeux']];
  var LVL = { error: 'Erreur', warn: 'Avertissement', info: 'Info' };
  function chips() {
    var a = $('pf-lv'); a.textContent = '';
    LV.forEach(function (x) { var b = h('button', 'chip', x[1]); b.type = 'button'; b.setAttribute('aria-pressed', String(lv === x[0])); b.onclick = function () { lv = x[0]; chips(); drawLogs(); }; a.appendChild(b); });
    var s = $('pf-src'); s.textContent = '';
    SRC.forEach(function (x) { var b = h('button', 'chip', x[1]); b.type = 'button'; b.setAttribute('aria-pressed', String(srcs[x[0]])); b.onclick = function () { srcs[x[0]] = !srcs[x[0]]; chips(); drawLogs(); }; s.appendChild(b); });
  }
  function drawLogs() {
    var all = logs.concat(events).sort(function (a, b) { return b.t - a.t; });
    var fresh = all.filter(function (e) { return e.lv === 'error' && e.t > seen; }).length;
    $('nav-err').textContent = fresh ? fresh : ''; $('nav-err').title = fresh ? fresh + ' erreur(s) pas encore vue(s)' : '';
    var list = all.filter(function (e) { return srcs[e.src] && (lv === 'all' || e.lv === 'error' || (lv === 'problems' && e.lv === 'warn')); }).slice(0, 250);
    var box = $('pf-logs'); box.textContent = '';
    if (!list.length) { box.appendChild(h('p', 'muted', lv === 'all' ? 'Rien dans les journaux.' : 'Aucune erreur : tout va bien.')).style.padding = '14px'; }
    list.forEach(function (e) {
      var r = h('div', 'lg' + (e.t <= seen ? ' old' : e.lv === 'error' ? ' new' : '')), tm = h('time', '', when(e.t)), w = h('div', 'w'), m = h('div');
      tm.dateTime = new Date(e.t * 1000).toISOString();
      w.appendChild(h('span', 'lvl ' + e.lv, LVL[e.lv] || e.lv)); w.appendChild(h('span', 'src', { apache: 'Apache', php: 'PHP', jeux: 'Serveurs de jeux' }[e.src]));
      if (e.kind) m.appendChild(h('div', 'kind', e.kind + (e.who ? ' · ' + e.who : ''))); else if (e.who) m.appendChild(h('div', 'kind', e.who));
      m.appendChild(h('pre', '', e.msg));
      r.appendChild(tm); r.appendChild(w); r.appendChild(m); box.appendChild(r);
    });
    var f = [];
    if (files.apache !== undefined) f.push('Apache : ' + (files.apache || 'journal introuvable'));
    if (files.php !== undefined) f.push('PHP : ' + (files.php || 'journal introuvable'));
    $('pf-files').textContent = f.length ? 'Fichiers lus — ' + f.join(' · ') : '';
  }
  $('pf-seen').onclick = function () { seen = Math.floor(Date.now() / 1000); try { localStorage.setItem('lan-admin-logs-seen', seen); } catch (e) {} drawLogs(); };

  var on = function () { return pane.classList.contains('on') && !document.hidden; };
  var busyP = false, busyL = false, lastL = 0;
  function perf() {
    if (busyP || !on()) return; busyP = true;
    fetch('?part=perf', { cache: 'no-store' }).then(function (r) { return r.json(); }).then(drawPerf).catch(function () {}).then(function () { busyP = false; });
  }
  function readLogs(force) {
    if (busyL || (!force && !on() && Date.now() - lastL < 60000)) return; busyL = true; lastL = Date.now();   // hors de la page : une fois par minute, pour le compteur du menu
    fetch('?part=logs', { cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (d) { logs = d.entries || []; files = d.files || {}; drawLogs(); }).catch(function () {}).then(function () { busyL = false; });
  }
  chips(); readLogs(true);
  setInterval(perf, 2000);
  setInterval(function () { if (on()) readLogs(true); else readLogs(false); }, 5000);
  window.addEventListener('hashchange', function () { setTimeout(function () { perf(); readLogs(true); }, 0); });
  document.addEventListener('visibilitychange', perf);
  setTimeout(perf, 0);
})();
