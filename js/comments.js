/*
 * Annoeu'LAN — commentaires des fiches de jeux, avec dépôt de fichiers (réseau de la LAN uniquement).
 * Section « Commentaires » ajoutée en bas de la fiche (avant la navigation entre jeux) + lien dans le sommaire.
 * Fichiers envoyés par morceaux de 1 Mo (compatible avec les réglages PHP par défaut de WAMP), avec progression.
 */
(function () {
  'use strict';
  var AL = window.AL;
  var main = document.querySelector('main.wrap');
  if (!AL || !main || document.getElementById('commentaires')) return;
  var PAGE = (location.pathname.split('/').pop() || '').replace(/\.html$/, '');
  if (!/^[a-z0-9][a-z0-9._-]{0,120}$/.test(PAGE)) return;
  var esc = AL.esc, hue = AL.hue;
  var IMG = /^(png|jpe?g|gif|webp)$/;
  var ICON = {
    chat: '<svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12a8 8 0 0 1-11.6 7.1L4 20.5l1.4-4.6A8 8 0 1 1 21 12z"/><path d="M8.5 11h7M8.5 14.5h4.5"/></svg>',
    clip: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m21 11-8.5 8.5a5 5 0 0 1-7-7L14 4a3.5 3.5 0 0 1 5 5l-8.5 8.5a2 2 0 0 1-3-3L15 7"/></svg>',
    file: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 3H6v18h12V7z"/><path d="M14 3v4h4"/></svg>',
    dl: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 4v11M7 10l5 5 5-5M5 20h14"/></svg>',
    x: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>'
  };

  /* ---------- section ---------- */
  var sec = document.createElement('section');
  sec.className = 'panel cm';
  sec.id = 'commentaires';
  sec.setAttribute('aria-labelledby', 'cm-title');
  sec.innerHTML = '<h2 id="cm-title">' + ICON.chat + ' Commentaires <span class="cm-count"></span></h2><div class="cm-in"><p class="cm-load">Chargement…</p></div>';
  var anchor = main.querySelector('.game-nav') || main.querySelector('.footer');
  main.insertBefore(sec, anchor);
  var box = sec.querySelector('.cm-in'), countEl = sec.querySelector('.cm-count');
  var ql = main.querySelector('.quicklinks');
  var qa = null;
  if (ql) { qa = document.createElement('a'); qa.href = '#commentaires'; qa.textContent = 'Commentaires'; ql.appendChild(qa); }

  var S = { d: null, sort: AL.store.get('cm-sort', 'new'), files: [], uploading: false, replyTo: '', editing: '', busy: false, timer: 0 };

  /* ---------- outils ---------- */
  function ago(t) {
    var s = Math.floor(Date.now() / 1000) - t;
    if (s < 60) return 'à l’instant';
    if (s < 3600) return 'il y a ' + Math.floor(s / 60) + ' min';
    if (s < 86400) return 'il y a ' + Math.floor(s / 3600) + ' h';
    return new Date(t * 1000).toLocaleDateString('fr-FR', { day: 'numeric', month: 'short', year: 'numeric' }) + ' à ' + new Date(t * 1000).toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' });
  }
  function linkify(t) { return esc(t).replace(/\bhttps?:\/\/[^\s<]+[^\s<.,;:!?)»"'&]/g, function (u) { return '<a href="' + u + '" target="_blank" rel="noopener noreferrer">' + u + '</a>'; }); }
  var fileUrl = function (id, dl) { return AL.root + 'api/fichier.php?id=' + id + (dl ? '&dl=1' : ''); };
  function msg(t, bad) { var e = box.querySelector('.cm-msg'); if (e) { e.textContent = t || ''; e.classList.toggle('bad', !!bad); } }

  /* ---------- rendu ---------- */
  function files(fs) {
    if (!fs || !fs.length) return '';
    var imgs = fs.filter(function (f) { return f.img; }), other = fs.filter(function (f) { return !f.img; });
    return (imgs.length ? '<div class="cm-imgs">' + imgs.map(function (f) {
      return '<a href="' + fileUrl(f.id) + '" data-zoom="' + f.id + '" data-name="' + esc(f.name) + '"><img src="' + fileUrl(f.id) + '" alt="' + esc(f.name) + '" loading="lazy" decoding="async"' + (f.w ? ' width="' + f.w + '" height="' + f.h + '"' : '') + '></a>';
    }).join('') + '</div>' : '') +
      (other.length ? '<ul class="cm-files">' + other.map(function (f) {
        return '<li><a href="' + fileUrl(f.id, 1) + '" download>' + ICON.file + '<span><b>' + esc(f.name) + '</b><small>' + AL.size(f.size) + ' · ' + esc(f.ext.toUpperCase()) + '</small></span>' + ICON.dl + '</a></li>';
      }).join('') + '</ul>' : '');
  }
  function item(c, replies) {
    var d = S.d, canEdit = c.mine && Date.now() / 1000 - c.at < d.edit_seconds;
    var me = AL.me().name;
    var editing = S.editing === c.id;
    return '<article class="cm-item' + (c.re ? ' reply' : '') + (c.mine ? ' mine' : '') + '" id="c-' + c.id + '" style="--h:' + hue(c.name) + '">' +
      '<i class="cm-av" aria-hidden="true">' + esc(Array.from(c.name)[0] || '?').toUpperCase() + '</i><div class="cm-main">' +
      '<div class="cm-meta"><b>' + esc(c.name) + '</b>' + (c.mine ? '<span class="cm-you">toi</span>' : '') + '<a href="#c-' + c.id + '" class="cm-time"><time datetime="' + new Date(c.at * 1000).toISOString() + '">' + ago(c.at) + '</time></a>' + (c.ed ? '<span class="cm-ed">modifié</span>' : '') + '</div>' +
      (editing ? '<form class="cm-edit" data-id="' + c.id + '"><textarea name="t" rows="3" maxlength="' + d.max + '" aria-label="Modifier le commentaire">' + esc(c.text) + '</textarea><div class="cm-row"><button class="cm-btn">Enregistrer</button><button type="button" class="cm-btn ghost" data-a="cancel">Annuler</button></div></form>'
        : (c.text ? '<div class="cm-text">' + linkify(c.text) + '</div>' : '')) +
      files(c.files) +
      '<div class="cm-acts">' +
        '<button type="button" data-a="like" data-id="' + c.id + '" class="' + (c.liked ? 'on' : '') + '" aria-pressed="' + c.liked + '">👍 Utile' + (c.likes ? ' · ' + c.likes : '') + '</button>' +
        (!c.re && d.on ? '<button type="button" data-a="reply" data-id="' + c.id + '">Répondre</button>' : '') +
        (canEdit && !editing ? '<button type="button" data-a="edit" data-id="' + c.id + '">Modifier</button>' : '') +
        (c.mine ? '<button type="button" data-a="del" data-id="' + c.id + '">Supprimer</button>' : '') +
        (!c.mine && me ? '<button type="button" data-a="report" data-id="' + c.id + '">Signaler</button>' : '') +
      '</div>' +
      (replies ? '<div class="cm-replies">' + replies + '</div>' : '') +
      (S.replyTo === c.id ? composer('reply', c) : '') +
      '</div></article>';
  }
  function composer(kind, parent) {
    var d = S.d, me = AL.me();
    if (!d.on) return kind === 'main' ? '<p class="cm-note">Les commentaires sont fermés par l’organisation.</p>' : '';
    if (me.banned) return '<p class="cm-note">Tu as été exclu par l’organisation jusqu’à ' + new Date(me.banned * 1000).toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' }) + '.</p>';
    if (me.muted) return '<p class="cm-note">Tu es en sourdine jusqu’à ' + new Date(me.muted * 1000).toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' }) + '.</p>';
    if (!me.name) return kind === 'main' ? '<div class="cm-join"><p>Choisis ton pseudo pour commenter et partager des fichiers.</p><button type="button" class="cm-btn" data-a="name">Choisir mon pseudo</button></div>' : '';
    var up = d.uploads && kind === 'main';
    return '<form class="cm-form ' + kind + '"' + (parent ? ' data-re="' + parent.id + '"' : '') + '>' +
      '<textarea name="t" rows="' + (kind === 'main' ? 3 : 2) + '" maxlength="' + d.max + '" placeholder="' + (kind === 'main' ? 'Une astuce, un problème, une config qui marche… (tu peux coller une capture d’écran)' : 'Ta réponse à ' + esc(parent.name) + '…') + '" aria-label="' + (kind === 'main' ? 'Ton commentaire' : 'Ta réponse') + '"></textarea>' +
      (up ? '<div class="cm-drop" tabindex="0" role="button" aria-label="Joindre des fichiers">' + ICON.clip + '<span><b>Joindre des fichiers</b> : glisse-les ici ou clique (' + d.max_files + ' max, ' + AL.size(d.max_size) + ' chacun)</span><input type="file" multiple hidden></div><ul class="cm-up"></ul>' : '') +
      '<div class="cm-row"><span class="cm-who">Pseudo : <b style="--h:' + hue(me.name) + '">' + esc(me.name) + '</b> <button type="button" class="cm-link" data-a="name">Changer</button></span>' +
      (kind === 'reply' ? '<button type="button" class="cm-btn ghost" data-a="cancel">Annuler</button>' : '') +
      '<button class="cm-btn">' + (kind === 'main' ? 'Publier' : 'Répondre') + '</button></div>' +
      (kind === 'main' ? '<p class="cm-msg" role="status"></p>' : '') + '</form>';
  }
  function render() {
    var d = S.d;
    if (!d) return;
    var top = d.list.filter(function (c) { return !c.re; }), kids = {};
    d.list.forEach(function (c) { if (c.re) (kids[c.re] = kids[c.re] || []).push(c); });
    top.sort(S.sort === 'old' ? function (a, b) { return a.at - b.at; } : S.sort === 'top' ? function (a, b) { return (b.likes - a.likes) || (b.at - a.at); } : function (a, b) { return b.at - a.at; });
    var n = d.list.length;
    countEl.textContent = n ? '(' + n + ')' : '';
    if (qa) qa.textContent = 'Commentaires' + (n ? ' (' + n + ')' : '');
    // garde le formulaire principal (texte en cours et fichiers) pendant les rafraîchissements
    var oldForm = box.querySelector('.cm-form.main');
    var keepReply = box.querySelector('.cm-form.reply textarea'), replyText = keepReply ? keepReply.value : '';
    var listHtml = top.map(function (c) { return item(c, (kids[c.id] || []).sort(function (a, b) { return a.at - b.at; }).map(function (r) { return item(r); }).join('')); }).join('');
    var head = '<p class="cm-intro">Astuces, problèmes rencontrés, configurations, sauvegardes, captures… Partage-les avec les autres joueurs de la LAN.' + (d.uploads ? ' Fichiers acceptés : images, archives (zip, 7z, rar), fichiers de config (cfg, ini, txt), sauvegardes, démos, vidéos.' : '') + '</p>';
    if (!oldForm || !box.querySelector('.cm-top')) {
      box.innerHTML = head + '<div class="cm-top">' + composer('main') + '</div>' +
        '<div class="cm-bar"' + (n ? '' : ' hidden') + '><label>Trier : <select class="cm-sort"><option value="new">Plus récents</option><option value="old">Plus anciens</option><option value="top">Plus utiles</option></select></label></div>' +
        '<div class="cm-list"></div>';
      box.querySelector('.cm-sort').value = S.sort;
      renderUploads();
    }
    box.querySelector('.cm-bar').hidden = !n;
    box.querySelector('.cm-list').innerHTML = listHtml || '<p class="cm-empty">Aucun commentaire pour l’instant. Sois le premier à partager une astuce !</p>';
    if (replyText) { var r = box.querySelector('.cm-form.reply textarea'); if (r) r.value = replyText; }
  }
  function refreshComposer() { var t = box.querySelector('.cm-top'); if (t) { t.innerHTML = composer('main'); renderUploads(); } }

  /* ---------- fichiers joints ---------- */
  function renderUploads() {
    var ul = box.querySelector('.cm-up');
    if (!ul) return;
    ul.innerHTML = S.files.map(function (f, i) {
      return '<li class="' + (f.error ? 'bad' : f.done ? 'ok' : '') + '">' + (f.thumb ? '<img src="' + f.thumb + '" alt="">' : ICON.file) + '<span><b>' + esc(f.file.name) + '</b><small>' + (f.error ? esc(f.error) : f.done ? 'Prêt · ' + AL.size(f.file.size) : 'Envoi ' + Math.floor(f.got / f.file.size * 100) + ' % · ' + AL.size(f.file.size)) + '</small>' +
        (!f.done && !f.error ? '<progress max="' + f.file.size + '" value="' + f.got + '"></progress>' : '') + '</span><button type="button" data-a="rmfile" data-i="' + i + '" aria-label="Retirer ' + esc(f.file.name) + '">' + ICON.x + '</button></li>';
    }).join('');
    var btn = box.querySelector('.cm-form.main > .cm-row .cm-btn:last-child');
    if (btn) btn.disabled = S.uploading;
  }
  function addFiles(list) {
    var d = S.d;
    Array.prototype.forEach.call(list, function (file) {
      if (S.files.filter(function (f) { return !f.error; }).length >= d.max_files) { msg(d.max_files + ' fichiers maximum par commentaire.', true); return; }
      var ext = (file.name.split('.').pop() || '').toLowerCase(), f = { file: file, got: 0, id: '', done: false, error: '', thumb: '' };
      if (d.ext.indexOf(ext) < 0) f.error = 'Type non accepté (.' + ext + ')';
      else if (file.size > d.max_size) f.error = 'Trop gros (' + AL.size(d.max_size) + ' max)';
      else if (!file.size) f.error = 'Fichier vide';
      if (!f.error && IMG.test(ext) && file.size < 20e6 && window.URL) f.thumb = URL.createObjectURL(file);
      S.files.push(f);
    });
    renderUploads();
    pump();
  }
  function pump() {
    if (S.uploading) return;
    var f = S.files.filter(function (x) { return !x.done && !x.error && !x.cancel; })[0];
    if (!f) { renderUploads(); return; }
    S.uploading = true; renderUploads();
    var fail = function (e) { f.error = e || 'Envoi impossible'; S.uploading = false; renderUploads(); pump(); };
    AL.api('comments.php', { action: 'upload_start', name: f.file.name, size: f.file.size }).then(function (d) {
      if (!d.ok) return fail(d.error);
      f.id = d.id;
      var chunk = d.chunk || 1048576;
      (function next() {
        if (f.cancel) { S.uploading = false; pump(); return; }
        var fd = new FormData();
        fd.append('action', 'upload_chunk'); fd.append('id', f.id); fd.append('offset', f.got);
        fd.append('part', f.file.slice(f.got, Math.min(f.file.size, f.got + chunk)), 'part');
        AL.api('comments.php', fd).then(function (r) {
          if (!r.ok) return fail(r.error);
          f.got = r.got; f.done = r.done;
          renderUploads();
          if (f.done) { S.uploading = false; pump(); } else next();
        }, function () { fail('Connexion perdue pendant l’envoi'); });
      })();
    }, function () { fail('Serveur de la LAN injoignable'); });
  }

  /* ---------- serveur ---------- */
  function load() {
    clearTimeout(S.timer);
    return AL.api('comments.php', null, { query: { page: PAGE } }).then(function (d) {
      if (d.api !== 'annoeulan-comments') throw new Error('nojson');
      // rien de nouveau : pas de nouveau rendu (une vidéo en lecture ou une saisie en cours ne sont pas interrompues)
      var key = JSON.stringify(d);
      if (key === S.key) return;
      S.d = d;
      if (d.me) AL.setMe({ api: 'annoeulan-pseudo', name: d.me.name, banned: d.me.banned, muted: d.me.muted, reason: d.me.reason });
      if (!S.editing && !box.querySelector('.cm-form.reply textarea:focus') && ![].some.call(box.querySelectorAll('video'), function (v) { return !v.paused; })) { S.key = key; render(); }
    }).catch(function () {}).then(function () { S.timer = setTimeout(function () { if (!document.hidden) load(); else S.timer = 0; }, 30000); });
  }
  function post(p) {
    if (S.busy) return Promise.resolve(false);
    S.busy = true;
    p.page = PAGE;
    return AL.api('comments.php', p).then(function (d) {
      if (d.api === 'annoeulan-comments') { S.d = d; S.key = JSON.stringify(d); }
      if (!d.ok) { msg(d.error || 'Action impossible.', true); if (p.action !== 'post') alert(d.error || 'Action impossible.'); return false; }
      if (d.notice) msg(d.notice);
      return true;
    }, function () { msg('Serveur de la LAN injoignable, réessaie.', true); return false; }).then(function (ok) { S.busy = false; return ok; });
  }

  /* ---------- événements ---------- */
  sec.addEventListener('click', function (e) {
    var b = e.target.closest('[data-a], [data-zoom], .cm-drop');
    if (!b) return;
    if (b.classList.contains('cm-drop')) { if (!e.target.closest('input')) b.querySelector('input').click(); return; }
    if (b.dataset.zoom) { e.preventDefault(); zoom(b.href, b.dataset.name); return; }
    var a = b.dataset.a, id = b.dataset.id;
    if (a === 'name') { AL.askName().then(function (n) { if (n) { refreshComposer(); render(); } }); return; }
    if (a === 'rmfile') {
      var f = S.files[+b.dataset.i];
      if (f) { f.cancel = true; if (f.id) AL.api('comments.php', { action: 'upload_cancel', id: f.id }); if (f.thumb) URL.revokeObjectURL(f.thumb); S.files.splice(+b.dataset.i, 1); renderUploads(); }
      return;
    }
    if (a === 'cancel') { S.replyTo = ''; S.editing = ''; render(); return; }
    if (a === 'reply') { if (!AL.me().name) { AL.ensureName('Pour répondre,').then(function (n) { if (n) { S.replyTo = id; render(); focusReply(); } }); return; } S.replyTo = S.replyTo === id ? '' : id; render(); focusReply(); return; }
    if (a === 'edit') { S.editing = id; render(); var t = sec.querySelector('.cm-edit textarea'); if (t) { t.focus(); t.setSelectionRange(t.value.length, t.value.length); } return; }
    if (a === 'like') { AL.ensureName('Pour noter un commentaire,').then(function (n) { if (n) post({ action: 'like', id: id }).then(render); }); return; }
    if (a === 'del') { if (confirm('Supprimer ce commentaire' + (sec.querySelector('#c-' + id + ' .cm-replies') ? ' et ses réponses' : '') + ' ? Ses fichiers seront aussi supprimés.')) post({ action: 'del', id: id }).then(render); return; }
    if (a === 'report') { var why = prompt('Signaler ce commentaire à l’organisation.\nRaison (facultatif) :', ''); if (why !== null) post({ action: 'report', id: id, why: why }).then(function (ok) { if (ok) alert('Merci, l’organisation a été prévenue.'); }); }
  });
  function focusReply() { var t = sec.querySelector('.cm-form.reply textarea'); if (t) t.focus(); }
  sec.addEventListener('change', function (e) {
    if (e.target.matches('.cm-drop input')) { addFiles(e.target.files); e.target.value = ''; }
    if (e.target.matches('.cm-sort')) { S.sort = e.target.value; AL.store.set('cm-sort', S.sort); render(); }
  });
  sec.addEventListener('keydown', function (e) {
    if (e.target.matches('.cm-drop') && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); e.target.querySelector('input').click(); }
    if (e.key === 'Enter' && (e.ctrlKey || e.metaKey) && e.target.matches('textarea')) { e.preventDefault(); var f = e.target.form; if (f) f.requestSubmit ? f.requestSubmit() : f.dispatchEvent(new Event('submit', { cancelable: true })); }
  });
  ['dragenter', 'dragover'].forEach(function (ev) { sec.addEventListener(ev, function (e) { var z = e.target.closest('.cm-form.main'); if (z && e.dataTransfer && Array.prototype.indexOf.call(e.dataTransfer.types, 'Files') >= 0) { e.preventDefault(); z.classList.add('drag'); } }); });
  ['dragleave', 'drop'].forEach(function (ev) { sec.addEventListener(ev, function (e) { var z = e.target.closest('.cm-form.main'); if (!z) return; if (ev === 'drop' && e.dataTransfer && e.dataTransfer.files.length) { e.preventDefault(); if (S.d.uploads) addFiles(e.dataTransfer.files); } if (ev === 'drop' || !z.contains(e.relatedTarget)) z.classList.remove('drag'); }); });
  sec.addEventListener('paste', function (e) {
    var t = e.target.closest('.cm-form.main');
    if (!t || !S.d.uploads || !e.clipboardData) return;
    var imgs = Array.prototype.filter.call(e.clipboardData.files || [], function (f) { return /^image\//.test(f.type); });
    if (!imgs.length) return;
    e.preventDefault();
    addFiles(imgs.map(function (f, i) { try { return new File([f], 'capture-' + new Date().toISOString().slice(0, 19).replace(/[T:]/g, '-') + (i ? '-' + i : '') + '.' + (f.type.split('/')[1] || 'png').replace('jpeg', 'jpg'), { type: f.type }); } catch (x) { return f; } }));
  });
  sec.addEventListener('submit', function (e) {
    e.preventDefault();
    var f = e.target, txt = (f.t && f.t.value || '').trim();
    if (f.classList.contains('cm-edit')) {
      post({ action: 'edit', id: f.dataset.id, text: txt }).then(function (ok) { if (ok) S.editing = ''; render(); });
      return;
    }
    var main = f.classList.contains('main');
    if (main && S.uploading) { msg('Attends la fin de l’envoi des fichiers.', true); return; }
    var ready = main ? S.files.filter(function (x) { return x.done && x.id; }).map(function (x) { return x.id; }) : [];
    if (!txt && !ready.length) { msg(main ? 'Écris un commentaire ou joins un fichier.' : '', true); return; }
    var btn = f.querySelector('.cm-btn:last-child'); if (btn) btn.disabled = true;
    post({ action: 'post', text: txt, re: f.dataset.re || '', files: ready }).then(function (ok) {
      if (btn) btn.disabled = false;
      if (!ok) { if (!main) alert(box.querySelector('.cm-msg') ? box.querySelector('.cm-msg').textContent : 'Impossible de publier.'); return; }
      if (main) { S.files.forEach(function (x) { if (x.thumb) URL.revokeObjectURL(x.thumb); }); S.files = []; f.t.value = ''; msg('Commentaire publié, merci !'); renderUploads(); }
      else S.replyTo = '';
      render();
    });
  });
  document.addEventListener('visibilitychange', function () { if (!document.hidden && S.d && !S.timer) load(); });
  AL.onMe(function () { if (S.d) { refreshComposer(); render(); } });

  /* ---------- visionneuse d'images ---------- */
  function zoom(src, name) {
    var o = document.createElement('div');
    o.className = 'cm-zoom'; o.setAttribute('role', 'dialog'); o.setAttribute('aria-label', name || 'Image');
    o.innerHTML = '<img src="' + esc(src) + '" alt="' + esc(name || '') + '"><div class="cm-zoom-bar"><span>' + esc(name || '') + '</span><a href="' + esc(src) + '&dl=1" download>Télécharger</a><button type="button" aria-label="Fermer">' + ICON.x + '</button></div>';
    var close = function () { o.remove(); document.removeEventListener('keydown', key, true); };
    var key = function (e) { if (e.key === 'Escape') { e.stopPropagation(); close(); } };
    o.addEventListener('click', function (e) { if (!e.target.closest('a')) close(); });
    document.addEventListener('keydown', key, true);
    document.body.appendChild(o);
    o.querySelector('button').focus();
  }

  /* ---------- démarrage ---------- */
  AL.lan.then(function (ok) {
    if (!ok) {
      box.innerHTML = '<p class="cm-note">Les commentaires et le partage de fichiers sont <b>disponibles pendant la LAN</b>, sur le réseau du serveur. Ouvre cette fiche depuis le site de la LAN (<code>' + esc(AL.lanUrl().replace(/^http:\/\//, '')) + '</code>) pour lire et écrire.</p>';
      return;
    }
    if (location.hash === '#commentaires') sec.scrollIntoView();
    load().then(function () {
      var t = location.hash.indexOf('#c-') === 0 ? document.getElementById(location.hash.slice(1)) : location.hash === '#commentaires' ? sec : null;
      if (t) t.scrollIntoView(t === sec ? { block: 'start' } : { block: 'center' });
    });
  });
})();
