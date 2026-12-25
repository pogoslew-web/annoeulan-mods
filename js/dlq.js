/*
 * Annoeu'LAN — file d'attente des téléchargements de jeux (chargé au premier clic sur « Télécharger »).
 * Le serveur limite le nombre de téléchargements en même temps (administration > Réglages) : au-delà, le joueur
 * voit sa place dans la file et son téléchargement part tout seul quand c'est son tour.
 */
(function () {
  'use strict';
  if (window.ALDL) return;
  var box, jobs = {};
  function ui() {
    if (box) return box;
    box = document.createElement('div');
    box.setAttribute('role', 'status'); box.setAttribute('aria-live', 'polite');
    box.style.cssText = 'position:fixed;right:16px;bottom:16px;z-index:2147483000;display:flex;flex-direction:column;gap:8px;max-width:min(360px,calc(100vw - 32px));font:14px/1.45 system-ui,-apple-system,"Segoe UI",sans-serif';
    document.body.appendChild(box);
    return box;
  }
  function card(job) {
    if (!job.el) {
      job.el = document.createElement('div');
      job.el.style.cssText = 'padding:12px 14px;border-radius:12px;background:#121722;color:#e6e9ef;border:1px solid rgba(255,255,255,.12);box-shadow:0 10px 30px rgba(0,0,0,.45)';
      ui().appendChild(job.el);
    }
    return job.el;
  }
  function show(job, html, cls) {
    var el = card(job);
    el.style.borderColor = cls === 'go' ? 'rgba(74,222,128,.55)' : cls === 'err' ? 'rgba(248,113,113,.6)' : 'rgba(251,191,36,.5)';
    el.innerHTML = '<div style="font-weight:700;margin-bottom:2px">' + esc(job.name) + '</div>' + html;
    var b = el.querySelector('button');
    if (b) b.onclick = function () { stop(job); };
  }
  function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function stop(job, later) {
    clearTimeout(job.timer); delete jobs[job.url];
    if (job.el) setTimeout(function () { if (job.el && job.el.parentNode) job.el.parentNode.removeChild(job.el); }, later || 0);
  }
  var btn = '<button type="button" style="margin-top:8px;padding:5px 12px;border-radius:8px;border:1px solid rgba(255,255,255,.2);background:none;color:inherit;font:inherit;cursor:pointer">Annuler</button>';
  function start(job, t) {
    var l = document.createElement('a');
    l.href = job.url + (t ? '&t=' + t : ''); l.setAttribute('download', ''); l.setAttribute('data-al-go', ''); l.style.display = 'none';
    document.body.appendChild(l); l.click(); document.body.removeChild(l);
    show(job, '<span style="color:#86efac">C’est parti : le téléchargement démarre.</span>', 'go');
    stop(job, 7000);
  }
  function poll(job) {
    var x = new XMLHttpRequest();
    x.open('GET', job.url + '&file=1&t=' + encodeURIComponent(job.t || '') + '&_=' + Date.now());
    x.timeout = 10000;
    x.onload = function () {
      var d; try { d = JSON.parse(x.responseText); } catch (e) { d = null; }
      if (!jobs[job.url]) return;
      if (!d || !d.ok) return show(job, '<span>' + esc(d && d.error || 'Le serveur ne répond pas.') + '</span>' + btn, 'err');
      if (d.error) { show(job, '<span>' + esc(d.error) + '</span>', 'err'); return stop(job, 6000); }
      job.t = d.t;
      if (d.go) return start(job, d.t);
      show(job, '<span>En file d’attente : tu es <b>' + (d.pos === 1 ? '1er' : d.pos + 'e') + '</b>' + (d.busy ? ' (' + d.busy + ' téléchargement' + (d.busy > 1 ? 's' : '') + ' en cours)' : '') + '.</span><br><small style="color:#9aa3b5">Il partira tout seul : garde cette page ouverte.</small><br>' + btn, 'wait');
      job.timer = setTimeout(function () { poll(job); }, 3000);
    };
    x.onerror = x.ontimeout = function () { if (jobs[job.url]) { show(job, '<span>Connexion au serveur perdue, nouvel essai…</span>' + btn, 'err'); job.timer = setTimeout(function () { poll(job); }, 5000); } };
    x.send();
  }
  window.ALDL = {
    get: function (a) {
      var url = a.href.replace(/[&?]t=[a-f0-9]*/, '');
      if (jobs[url]) return;
      var c = a.closest ? (a.closest('.game-card') || document) : document;
      var h = c.querySelector('h3, h1');
      var job = jobs[url] = { url: url, name: (h && h.textContent.trim()) || 'Téléchargement' };
      show(job, '<span>Demande de ta place…</span>', 'wait');
      poll(job);
    }
  };
})();
