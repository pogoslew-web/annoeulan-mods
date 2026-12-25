/* Annoeu'LAN — moniteur du PC serveur, en haut à droite : processeur, mémoire, disque, réseau, et tout le détail au clic.
 * Le même fichier est dans serveurs/source/web/moniteur.js et dans lan-admin/moniteur.js (fabriquer.sh vérifie qu'ils sont égaux).
 *   var m = Moniteur({ href: '#perf' });  document.body.append(m.node);  m.set({ host, hist, servers, alerts });   m.set(null) : indisponible */
(function () {
  'use strict';
  var CSS = '.mo{position:relative;flex:none;font:13px/1.35 "Segoe UI","Helvetica Neue",Arial,sans-serif;color:#e6e9ef}' +
    '.mo *{box-sizing:border-box}.mo-b{display:flex;align-items:stretch;padding:0;border:1px solid rgba(255,255,255,.12);border-radius:12px;background:#131822;color:inherit;font:inherit;cursor:pointer;text-align:left;overflow:hidden}' +
    '.mo-b:hover,.mo-b[aria-expanded=true]{border-color:#7aa2ff}.mo-b:focus-visible{outline:3px solid #7aa2ff;outline-offset:2px}' +
    '.mo-c{display:grid;grid-template-columns:auto auto;gap:0 12px;align-items:end;padding:7px 14px 8px;border-left:1px solid rgba(255,255,255,.08);min-width:112px}.mo-c:first-child{border-left:0}' +
    '.mo-l{font-size:11.5px;color:#a3abbd;font-weight:600;white-space:nowrap}.mo-v{grid-row:2;font-size:16px;font-weight:700;font-variant-numeric:tabular-nums;white-space:nowrap}.mo-v small{font-size:12px;font-weight:600;color:#a3abbd}' +
    '.mo-g{grid-row:1/3;grid-column:2;width:58px;height:30px;justify-self:end}.mo-g svg{display:block;width:100%;height:100%;overflow:visible}' +
    '.mo-bar{display:block;height:6px;border-radius:3px;background:rgba(255,255,255,.09);overflow:hidden}.mo-bar i{display:block;height:100%;border-radius:3px;background:#7aa2ff;transition:width .4s}.mo-c>.mo-bar{grid-row:3;grid-column:1/3;height:4px;margin-top:5px}' +
    '.mo .warn .mo-bar i,.mo-bar.warn i{background:#fbbf24}.mo .hot .mo-bar i,.mo-bar.hot i{background:#f87171}.mo .warn .mo-v{color:#fbbf24}.mo .hot .mo-v{color:#f87171}' +
    '.mo-off{padding:12px 16px;color:#a3abbd}' +
    '.mo-p{position:absolute;right:0;top:calc(100% + 8px);z-index:70;width:min(430px,calc(100vw - 32px));max-height:min(720px,calc(100vh - 110px));overflow:auto;padding:16px 18px;border:1px solid rgba(255,255,255,.14);border-radius:14px;background:#10141c;box-shadow:0 18px 50px rgba(0,0,0,.6)}' +
    '.mo-p h3{margin:16px 0 7px;font-family:inherit;font-size:13px;font-weight:700;line-height:1.3;letter-spacing:0;color:#a3abbd;text-shadow:none;display:flex;justify-content:space-between;gap:10px}.mo-p h3 b{color:#e6e9ef;font-variant-numeric:tabular-nums;text-align:right}.mo-t{font-size:15px;font-weight:700}.mo-s{color:#a3abbd;overflow-wrap:anywhere}' +
    '.mo-cores{display:grid;grid-template-columns:repeat(auto-fill,minmax(20px,1fr));gap:4px}.mo-cores span{display:block;height:34px;border-radius:4px;background:rgba(255,255,255,.07);position:relative;overflow:hidden}.mo-cores i{position:absolute;left:0;right:0;bottom:0;background:#7aa2ff;transition:height .4s}.mo-cores .hot i{background:#f87171}' +
    '.mo-r{display:flex;justify-content:space-between;gap:12px;padding:4px 0}.mo-r span:last-child{color:#a3abbd;text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}.mo-r span:first-child{min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.mo-d+.mo-d{margin-top:7px}' +
    '.mo-io{display:grid;grid-template-columns:1fr 1fr;gap:4px 18px}.mo-io div{display:flex;justify-content:space-between;gap:8px}.mo-io b{font-variant-numeric:tabular-nums}.mo-k{display:inline-block;width:10px;height:3px;border-radius:2px;margin-right:7px;vertical-align:middle}.mo-net{height:46px;margin-top:8px}.mo-net svg{display:block;width:100%;height:100%}' +
    '.mo-al{margin-top:12px;padding:8px 11px;border-radius:9px;background:#43340f;border:1px solid #8a6a17}.mo-a{display:inline-block;margin-top:16px;color:#9db8ff;font-weight:700}' +
    '@media(max-width:1180px){.mo-g{display:none}.mo-c{min-width:0;padding:7px 12px 8px}}' +
    '@media(max-width:620px){.mo{width:100%}.mo-b{width:100%}.mo-c{flex:1 1 0;padding:7px 9px 8px}.mo-v{font-size:14px}.mo-v small{display:none}}' +
    '@media(prefers-reduced-motion:reduce){.mo *{transition:none!important}}';
  var BLUE = '#7aa2ff', ORANGE = '#d9823a', NS = 'http://www.w3.org/2000/svg';
  function h(tag, cls, text) { var e = document.createElement(tag); if (cls) e.className = cls; if (text != null) e.textContent = text; return e; }
  function size(b) { var u = ['o', 'Ko', 'Mo', 'Go', 'To'], i = 0; b = b || 0; while (b >= 1000 && i < 4) { b /= 1024; i++; } return (i > 1 && b < 10 ? b.toFixed(1).replace('.', ',') : Math.round(b)) + '\u00a0' + u[i]; }
  function pct(x) { return Math.round(x) + '\u00a0%'; }
  function dur(s) { var d = Math.floor(s / 86400), o = Math.floor(s % 86400 / 3600), m = Math.floor(s % 3600 / 60); return d ? d + ' j ' + o + ' h' : o ? o + ' h ' + m + ' min' : m + ' min'; }
  function level(x) { return x >= 90 ? 'hot' : x >= 75 ? 'warn' : ''; }
  function dlevel(x) { return x >= 95 ? 'hot' : x >= 90 ? 'warn' : ''; }   // un disque bien rempli n'est pas une alerte
  function bar(x, lv) { var b = h('span', 'mo-bar ' + (lv == null ? level(x) : lv)); b.appendChild(h('i')).style.width = Math.min(100, x) + '%'; return b; }
  /** Courbe sans axe ; max absent : à l'échelle de ses valeurs. */
  function spark(pts, series, max, W, H) {
    var top = max || 100, s = document.createElementNS(NS, 'svg'); s.setAttribute('viewBox', '0 0 ' + W + ' ' + H); s.setAttribute('preserveAspectRatio', 'none'); s.setAttribute('aria-hidden', 'true');
    if (!max) pts.forEach(function (p) { series.forEach(function (x) { top = Math.max(top, p.v[x.k] || 0); }); });
    if (pts.length > 1) series.forEach(function (x, n) {
      var d = pts.map(function (p, i) { return (i ? 'L' : 'M') + (i * W / (pts.length - 1)).toFixed(1) + ' ' + (H - 1.5 - (H - 3) * Math.min(1, (p.v[x.k] || 0) / top)).toFixed(1); }).join('');
      if (!n) { var a = document.createElementNS(NS, 'path'); a.setAttribute('d', d + 'L' + W + ' ' + H + 'L0 ' + H + 'Z'); a.setAttribute('fill', x.c); a.setAttribute('opacity', '.14'); s.appendChild(a); }
      var l = document.createElementNS(NS, 'path'); l.setAttribute('d', d); l.setAttribute('fill', 'none'); l.setAttribute('stroke', x.c); l.setAttribute('stroke-width', '1.6'); l.setAttribute('vector-effect', 'non-scaling-stroke'); s.appendChild(l);
    });
    return s;
  }
  var count = 0;
  window.Moniteur = function (opt) {
    if (!document.getElementById('mo-css')) { var st = h('style'); st.id = 'mo-css'; st.textContent = CSS; document.head.appendChild(st); }
    var node = h('div', 'mo'), btn = h('button', 'mo-b'), pop = h('div', 'mo-p'), last = null, id = 'mo-p' + (++count);
    btn.type = 'button'; btn.setAttribute('aria-expanded', 'false'); btn.setAttribute('aria-controls', id); pop.id = id; pop.hidden = true; pop.setAttribute('role', 'region'); pop.setAttribute('aria-label', 'Performances du PC serveur');
    node.appendChild(btn); node.appendChild(pop);
    function open(on) { pop.hidden = !on; btn.setAttribute('aria-expanded', String(on)); if (on) detail(); }
    btn.addEventListener('click', function () { if (last) open(pop.hidden); });
    document.addEventListener('pointerdown', function (e) { if (!pop.hidden && !node.contains(e.target)) open(false); });
    window.addEventListener('blur', function () { if (document.activeElement && document.activeElement.tagName === 'IFRAME') open(false); });   // clic dans la page affichée à l'intérieur
    node.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !pop.hidden) { open(false); btn.focus(); } });
    function cell(label, value, unit, lv, graph, p) {
      var c = h('span', 'mo-c ' + (lv || '')), v = h('span', 'mo-v', value); c.appendChild(h('span', 'mo-l', label)); if (unit) { v.appendChild(document.createTextNode(' ')); v.appendChild(h('small', '', unit)); } c.appendChild(v);
      if (graph) c.appendChild(h('span', 'mo-g')).appendChild(graph); if (p != null) c.appendChild(bar(p, lv)); return c;
    }
    function draw() {
      btn.textContent = ''; if (!last) { btn.appendChild(h('span', 'mo-off', opt.off || 'Performances du PC indisponibles')); open(false); return; }
      var o = last.host, hist = (last.hist || []).slice(-60), ram = 100 * o.memUsed / (o.memTotal || 1), dk = null;
      (o.disks || []).forEach(function (d) { d.used = d.total ? 100 * (1 - d.free / d.total) : 0; if (!dk || d.used > dk.used) dk = d; });   // le plus rempli
      btn.appendChild(cell('Processeur', pct(o.cpu), '', level(o.cpu), spark(hist, [{ k: 'cpu', c: BLUE }], 100, 58, 30), o.cpu));
      btn.appendChild(cell('Mémoire', pct(ram), size(o.memUsed), level(ram), null, ram));
      if (dk) btn.appendChild(cell('Disque ' + dk.path.replace(/\\$/, ''), pct(dk.used), size(dk.free) + ' libres', dlevel(dk.used), null, dk.used));
      btn.appendChild(cell('Réseau', size(o.down + o.up) + '/s', '', '', spark(hist, [{ k: 'down', c: BLUE }, { k: 'up', c: ORANGE }], 0, 58, 30)));
      btn.setAttribute('aria-label', 'Performances du PC serveur : processeur ' + pct(o.cpu) + ', mémoire ' + pct(ram) + (dk ? ', disque ' + dk.path + ' ' + pct(dk.used) : '') + '. Tout voir');
    }
    function detail() {
      if (pop.hidden || !last) return;
      var o = last.host, ram = 100 * o.memUsed / (o.memTotal || 1), y = pop.scrollTop, had = pop.contains(document.activeElement);
      var title = function (t, v) { var e = h('h3', '', t); if (v) e.appendChild(h('b', '', v)); pop.appendChild(e); };
      pop.textContent = '';
      pop.appendChild(h('div', 'mo-t', o.name || 'PC serveur')); pop.appendChild(h('div', 'mo-s', [(o.os || '').trim(), 'allumé depuis ' + dur(o.uptime || 0)].filter(Boolean).join(', ')));
      (last.alerts || []).forEach(function (a) { pop.appendChild(h('div', 'mo-al', a)); });
      title('Processeur', pct(o.cpu)); if (o.cpuName) pop.appendChild(h('div', 'mo-s', o.cpuName.trim() + ', ' + o.cores + ' cœurs')).style.marginBottom = '7px';
      var cs = h('div', 'mo-cores'); (o.perCore || []).forEach(function (x, i) { var c = h('span', x >= 90 ? 'hot' : ''); c.title = 'Cœur ' + (i + 1) + ' : ' + pct(x); c.appendChild(h('i')).style.height = Math.min(100, x) + '%'; cs.appendChild(c); }); pop.appendChild(cs);
      title('Mémoire', size(o.memUsed) + ' sur ' + size(o.memTotal)); pop.appendChild(bar(ram));
      if ((o.disks || []).length) title('Disques');
      (o.disks || []).forEach(function (d) { var w = h('div', 'mo-d'), r = h('div', 'mo-r'), u = d.total ? 100 * (1 - d.free / d.total) : 0; r.appendChild(h('span', '', d.path)); r.appendChild(h('span', '', size(d.free) + ' libres sur ' + size(d.total))); w.appendChild(r); w.appendChild(bar(u, dlevel(u))); pop.appendChild(w); });
      title('Débits'); var io = h('div', 'mo-io');
      [['Réseau reçu', o.down, BLUE], ['Disque lu', o.read], ['Réseau envoyé', o.up, ORANGE], ['Disque écrit', o.write]].forEach(function (x) { var d = h('div'), l = h('span', 'mo-s'); if (x[2]) l.appendChild(h('i', 'mo-k')).style.background = x[2]; l.appendChild(document.createTextNode(x[0])); d.appendChild(l); d.appendChild(h('b', '', size(x[1]) + '/s')); io.appendChild(d); }); pop.appendChild(io);
      pop.appendChild(h('div', 'mo-net')).appendChild(spark((last.hist || []).slice(-150), [{ k: 'down', c: BLUE }, { k: 'up', c: ORANGE }], 0, 390, 46));
      var sv = (last.servers || []).slice().sort(function (a, b) { return b.cpu - a.cpu; }); title('Serveurs de jeux lancés', String(sv.length));
      sv.slice(0, 6).forEach(function (s) { var r = h('div', 'mo-r'); r.appendChild(h('span', '', s.name)); r.appendChild(h('span', '', s.cpu.toFixed(1).replace('.', ',') + '\u00a0%, ' + size(s.mem))); pop.appendChild(r); });
      if (!sv.length) pop.appendChild(h('div', 'mo-s', 'Aucun serveur lancé.'));
      if (opt.href) { var a = h('a', 'mo-a', 'Toutes les mesures'); a.href = opt.href; a.addEventListener('click', function () { open(false); }); pop.appendChild(a); if (had) a.focus({ preventScroll: true }); }
      pop.scrollTop = y;
    }
    draw();
    return { node: node, set: function (d) { last = d && d.host ? d : null; draw(); detail(); } };
  };
})();
