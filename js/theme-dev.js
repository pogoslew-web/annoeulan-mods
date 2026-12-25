/* Annoeu'LAN — bascule clair / sombre (mémorisée sur l'appareil, aucun accès internet) */
(function () {
  var KEY = 'annoeulan-theme', d = document.documentElement, t = null;
  try { t = localStorage.getItem(KEY); } catch (e) {}
  if (t === 'light') d.setAttribute('data-theme', 'light');
  function set(v) {
    if (v === 'light') d.setAttribute('data-theme', 'light'); else d.removeAttribute('data-theme');
    try { localStorage.setItem(KEY, v); } catch (e) {}
    var m = document.querySelector('meta[name="theme-color"]'); if (m) m.setAttribute('content', v === 'light' ? '#f6f7f9' : '#0b0e14');
  }
  function mount() {
    if (document.querySelector('.dv-theme-btn')) return;
    var b = document.createElement('button');
    b.type = 'button'; b.className = 'dv-theme-btn'; b.title = 'Mode clair / sombre'; b.setAttribute('aria-label', 'Basculer entre mode clair et mode sombre');
    b.innerHTML = '<svg class="i-moon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/></svg>'
      + '<svg class="i-sun" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></svg>';
    b.addEventListener('click', function () { set(d.getAttribute('data-theme') === 'light' ? 'dark' : 'light'); });
    var host = document.querySelector('.sidebar') || document.querySelector('.top-inner') || document.querySelector('.top-r') || document.querySelector('.top');
    if (host) host.appendChild(b); else { b.className += ' dv-float'; document.body.appendChild(b); }
  }
  /* liens vers internet : signalés, car la LAN n'a jamais d'accès internet */
  function markExternal() {
    var here = location.host;
    [].forEach.call(document.querySelectorAll('a[href^="http"]'), function (a) {
      if (a.host === here || a.classList.contains('dv-ext')) return;
      a.classList.add('dv-ext');
      if (!a.title) a.title = 'Lien internet : ne fonctionne pas pendant la LAN (pas d\u2019acc\u00e8s internet)';
    });
  }
  /* barre des fiches : fondu à droite seulement s'il reste des onglets cachés */
  function navFade() {
    var n = document.querySelector('.topbar .site-nav'); if (!n) return;
    function upd() { n.classList.toggle('al-more', n.scrollWidth - n.scrollLeft - n.clientWidth > 2); }
    n.addEventListener('scroll', upd, { passive: true }); addEventListener('resize', upd); upd();
    var c = n.querySelector('.current'); if (c && c.offsetLeft + c.offsetWidth > n.clientWidth) n.scrollLeft = c.offsetLeft - 20;
  }
  function ready() { mount(); markExternal(); navFade(); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', ready); else ready();
  if (t === 'light') set('light');
})();
