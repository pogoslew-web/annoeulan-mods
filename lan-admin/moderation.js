/*
 * Panneau LAN — modération des sites (chat, joueurs, commentaires, fichiers, signalements).
 * Parle à /<site>/api/moderation.php avec la clé du panneau (en-tête X-LanAdmin-Key) : seul ce PC, sur cette page, peut modérer.
 */
(function () {
  'use strict';
  var root = document.getElementById('mod');
  if (!root) return;
  var KEY = root.dataset.key, SITES = JSON.parse(root.dataset.sites || '[]');
  if (!SITES.length) { root.innerHTML = '<p class="muted">Aucun site avec chat ou commentaires (api/moderation.php) dans www.</p>'; return; }
  var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
  var site = sessionStorage.getItem('mod-site');
  if (SITES.indexOf(site) < 0) site = SITES[0];
  var D = null, timer = 0, busy = false, filt = { ch: '', q: '', u: '', fs: 'recent' };
  var size = function (b) { b = +b || 0; return b >= 1073741824 ? (b / 1073741824).toFixed(1).replace('.', ',') + ' Go' : b >= 1048576 ? (b / 1048576).toFixed(1).replace('.', ',') + ' Mo' : Math.max(1, Math.round(b / 1024)) + ' Ko'; };
  var t = function (ts) { var d = new Date(ts * 1000), now = Date.now() / 1000; return (now - ts < 86400 ? '' : ('0' + d.getDate()).slice(-2) + '/' + ('0' + (d.getMonth() + 1)).slice(-2) + ' ') + ('0' + d.getHours()).slice(-2) + ':' + ('0' + d.getMinutes()).slice(-2); };
  var ago = function (ts) { var s = Math.floor(Date.now() / 1000) - ts; return s < 60 ? 'à l’instant' : s < 3600 ? 'il y a ' + Math.floor(s / 60) + ' min' : s < 86400 ? 'il y a ' + Math.floor(s / 3600) + ' h' : t(ts); };
  var url = function () { return '/' + encodeURIComponent(site) + '/api/moderation.php'; };

  function call(params) {
    var init = { headers: { 'X-LanAdmin-Key': KEY }, cache: 'no-store' };
    if (params) { var b = new URLSearchParams(); Object.keys(params).forEach(function (k) { b.append(k, params[k]); }); init.method = 'POST'; init.body = b; }
    return fetch(url() + (params ? '' : '?t=' + Date.now()), init).then(function (r) { return r.json(); });
  }
  function flash(msg, bad) {
    var f = root.querySelector('.mod-flash');
    if (!f) return;
    f.textContent = msg || ''; f.className = 'mod-flash' + (bad ? ' err' : ' ok'); f.hidden = !msg;
    clearTimeout(flash.t); flash.t = setTimeout(function () { f.hidden = true; }, 4000);
  }
  function act(params, confirmMsg) {
    if (confirmMsg && !confirm(confirmMsg)) return;
    if (busy) return;
    busy = true;
    call(params).then(function (d) {
      if (d.api === 'annoeulan-moderation') { D = d; render(); }
      flash(d.ok === false ? d.error : d.notice, d.ok === false);
    }, function () { flash('Le site ne répond pas.', true); }).then(function () { busy = false; });
  }
  function load() {
    clearTimeout(timer);
    call(null).then(function (d) {
      if (d.api !== 'annoeulan-moderation') throw new Error(d.error || 'réponse inattendue');
      var key = JSON.stringify(d);
      if (key === load.key && root.querySelector('.mod-stats')) return;    // rien de nouveau : la page ne bouge pas
      D = d;
      var a = document.activeElement;
      if (!(a && root.contains(a) && /INPUT|TEXTAREA|SELECT/.test(a.tagName)) && !root.querySelector('dialog[open], details.more[open]')) { load.key = key; render(); }
    }).catch(function (e) {
      root.querySelector('.mod-body').innerHTML = '<p class="flash err">Modération indisponible pour « ' + esc(site) + ' » : ' + esc(/JSON|token|Unexpected/i.test(e.message) ? 'le site ne répond pas comme prévu (ancienne version ?)' : e.message) + '. Mets le site à jour avec l’installateur.</p>';
    }).then(function () { timer = setTimeout(function () { if (!document.hidden) load(); else timer = 0; }, 5000); });
  }
  document.addEventListener('visibilitychange', function () { if (!document.hidden && !timer) load(); });

  function sanctionBadge(u) {
    var b = '';
    if (u.ban) b += '<span class="tag off" title="' + esc(u.reason) + '">exclu jusqu’à ' + t(u.ban) + '</span>';
    if (u.mute) b += '<span class="tag warn">sourdine jusqu’à ' + t(u.mute) + '</span>';
    return b;
  }
  function chName(id) { for (var i = 0; i < D.chat.channels.length; i++) if (D.chat.channels[i].id === id) return D.chat.channels[i].name; return id; }
  function render() {
    var d = D, c = d.chat, online = {};
    d.presence.forEach(function (n) { online[n.toLowerCase()] = 1; });
    var reports = d.reports || [], users = d.users || [];
    var h = '<div class="stats mod-stats">' +
      '<div class="stat"><b>' + d.presence.length + '</b><span>sur le chat maintenant</span></div>' +
      '<div class="stat"><b>' + users.length + '</b><span>pseudos enregistrés</span></div>' +
      '<div class="stat' + (reports.length ? ' alert' : '') + '"><b>' + reports.length + '</b><span>signalement' + (reports.length > 1 ? 's' : '') + '</span></div>' +
      '<div class="stat"><b>' + size(d.files_total) + '</b><span>fichiers déposés (sur ' + size(d.files_quota) + ')</span></div></div>';

    /* signalements */
    if (reports.length) {
      h += '<div class="card mod-card"><h3>Signalements</h3>' + reports.map(function (r) {
        var where = r.page === 'chat' ? 'chat' : 'fiche ' + r.page;
        return '<div class="mrow"><div class="mmain"><b>' + esc(r.name) + '</b> <span class="muted small">' + esc(where) + ' · signalé par ' + esc(r.by_name || '?') + ' ' + ago(r.at) + '</span>' +
          '<p>' + esc(r.text || '(fichier)') + '</p>' + (r.why ? '<p class="small"><span class="muted">Raison :</span> ' + esc(r.why) + '</p>' : '') + '</div><div class="macts">' +
          (r.page === 'chat' ? '<button class="btn sm warn" data-a="msg_del" data-id="' + r.id + '">Supprimer le message</button>' : '<button class="btn sm warn" data-a="comment_del" data-page="' + esc(r.page) + '" data-cid="' + esc(r.id) + '">Supprimer le commentaire</button><a class="btn sm ghost" target="_blank" href="/' + encodeURIComponent(site) + '/fiches/' + esc(r.page) + '.html#c-' + esc(r.id) + '">Voir ↗</a>') +
          '<button class="btn sm ghost" data-sanction="' + esc(r.dev) + '" data-name="' + esc(r.name) + '">Sanctionner</button>' +
          '<button class="btn sm ghost" data-a="report_dismiss" data-page="' + esc(r.page) + '" data-cid="' + esc(r.id) + '">Classer</button></div></div>';
      }).join('') + '</div>';
    }

    /* chat : réglages */
    var chOpts = c.channels.map(function (x) { return '<option value="' + esc(x.id) + '"' + (x.id === 'annonces' ? ' selected' : '') + '>' + esc(x.name) + '</option>'; }).join('');
    h += '<div class="grid2"><div class="card mod-card"><h3>Chat</h3>' +
      '<div class="row" style="margin-top:0"><span class="tag ' + (c.on ? 'on' : 'off') + '">' + (c.on ? 'ouvert' : 'fermé') + '</span>' +
      '<button class="btn sm ' + (c.on ? 'ghost' : '') + '" data-a="chat_on" data-on="' + (c.on ? '' : '1') + '">' + (c.on ? 'Fermer le chat' : 'Ouvrir le chat') + '</button>' +
      '<label class="small">Mode lent <select data-set="chat_slow">' + [0, 3, 5, 10, 30, 60, 120].map(function (s) { return '<option value="' + s + '"' + (c.slow === s ? ' selected' : '') + '>' + (s ? s + ' s entre deux messages' : 'désactivé') + '</option>'; }).join('') + '</select></label></div>' +
      '<form data-form="chat_post" class="row"><select name="ch" style="width:auto">' + chOpts + '</select><input name="text" maxlength="500" required placeholder="Message de l’organisation…" class="grow"><button class="btn sm">Envoyer</button></form>' +
      '<form data-form="chat_filter" style="margin-top:12px"><label class="small"><b>Mots filtrés</b> <span class="muted">(remplacés par *** ; un par ligne ou séparés par des virgules)</span></label><textarea name="words" style="min-height:60px;margin-top:4px">' + esc(c.filter.join('\n')) + '</textarea><div class="row"><button class="btn sm ghost">Enregistrer les mots</button></div></form>' +
      '</div><div class="card mod-card"><h3>Salons</h3>' + c.channels.map(function (x) {
        return '<div class="mrow"><div class="mmain"><b># ' + esc(x.name) + '</b>' + (x.org ? ' <span class="tag">orga seulement</span>' : '') + '<div class="muted small">' + esc(x.desc || '') + '</div></div><div class="macts">' +
          '<button class="btn sm ghost" data-a="chat_clear" data-ch="' + esc(x.id) + '" data-confirm="Effacer tous les messages de # ' + esc(x.name) + ' ?">Vider</button>' +
          (x.id !== 'general' ? '<button class="btn sm warn" data-a="channel_del" data-ch="' + esc(x.id) + '" data-confirm="Supprimer le salon # ' + esc(x.name) + ' et ses messages ?">Supprimer</button>' : '') + '</div></div>';
      }).join('') +
      '<form data-form="channel_add" class="row"><input name="name" maxlength="24" required placeholder="Nouveau salon (ex. Tournoi CS)" class="grow"><input name="desc" maxlength="80" placeholder="Description" class="grow"><label class="small"><input type="checkbox" name="org" value="1"> orga seulement</label><button class="btn sm ghost">Ajouter</button></form>' +
      '<div class="row"><button class="btn sm warn" data-a="chat_clear" data-ch="" data-confirm="Effacer TOUS les messages du chat ?">Effacer tout le chat</button></div></div></div>';

    /* joueurs */
    var uq = filt.u.toLowerCase();
    var ul = users.filter(function (u) { return !uq || u.name.toLowerCase().indexOf(uq) >= 0 || u.ip.indexOf(uq) >= 0; });
    h += '<div class="card mod-card"><div class="mhead"><h3>Joueurs (' + users.length + ')</h3><input type="search" data-filter="u" value="' + esc(filt.u) + '" placeholder="Chercher un pseudo ou une IP"></div>' +
      (ul.length ? '<div class="mtable">' + ul.slice(0, 200).map(function (u) {
        return '<div class="mrow"><div class="mmain"><span class="dot' + (online[u.name.toLowerCase()] ? '' : ' off') + '"></span><b>' + (u.name ? esc(u.name) : '<i class="muted">pseudo retiré</i>') + '</b>' + (u.name ? (u.protected ? ' <span title="Pseudo protégé par un code secret">🔒</span>' : ' <span class="muted small" title="Sans code secret">(non protégé)</span>') : '') + ' <code class="small">' + esc(u.ip) + '</code> ' + sanctionBadge(u) +
          '<div class="muted small">vu ' + ago(u.seen) + ' · ' + u.msgs + ' message' + (u.msgs > 1 ? 's' : '') + ' · ' + u.comments + ' commentaire' + (u.comments > 1 ? 's' : '') + '</div></div><div class="macts">' +
          (u.ban || u.mute ? '<button class="btn sm" data-a="user_pardon" data-dev="' + u.dev + '">Lever</button>' : '<button class="btn sm ghost" data-sanction="' + u.dev + '" data-name="' + esc(u.name) + '">Sanctionner</button>') +
          '<details class="more"><summary aria-label="Plus d’actions pour ' + esc(u.name) + '">⋯</summary><div class="menu">' +
          '<button data-rename="' + u.dev + '" data-name="' + esc(u.name) + '">Renommer<small>impose un autre pseudo</small></button>' +
          (u.protected ? '<button data-a="user_code_reset" data-dev="' + u.dev + '" data-confirm="Réinitialiser le code secret de « ' + esc(u.name) + ' » ? Il gardera son pseudo et pourra choisir un nouveau code.">Réinitialiser le code secret<small>code oublié par le joueur</small></button>' : '') +
          '<button data-a="user_rename" data-dev="' + u.dev + '" data-name="" data-confirm="Retirer le pseudo « ' + esc(u.name) + ' » ? Le joueur devra en choisir un autre.">Retirer le pseudo<small>libère le nom</small></button>' +
          '<button data-a="user_purge" data-dev="' + u.dev + '" data-confirm="Supprimer tous les messages et commentaires de ' + esc(u.name) + ' ?">Effacer ses messages et commentaires</button>' +
          '<button class="danger" data-a="user_forget" data-dev="' + u.dev + '" data-confirm="Oublier cet appareil (pseudo libéré, sanctions levées) ?">Oublier l’appareil</button></div></details></div></div>';
      }).join('') + '</div>' : '<p class="muted">Aucun joueur' + (uq ? ' pour cette recherche' : ' n’a encore choisi de pseudo') + '.</p>') + '</div>';

    /* messages */
    var q = filt.q.toLowerCase();
    var ml = d.messages.filter(function (m) { return (!filt.ch || m.ch === filt.ch) && (!q || (m.name + ' ' + m.text).toLowerCase().indexOf(q) >= 0); });
    h += '<div class="card mod-card"><div class="mhead"><h3>Messages du chat (' + d.messages.length + ')</h3><select data-filter="ch" style="width:auto"><option value="">Tous les salons</option>' + c.channels.map(function (x) { return '<option value="' + esc(x.id) + '"' + (filt.ch === x.id ? ' selected' : '') + '>' + esc(x.name) + '</option>'; }).join('') + '</select><input type="search" data-filter="q" value="' + esc(filt.q) + '" placeholder="Chercher"></div>' +
      (ml.length ? '<div class="mtable mscroll">' + ml.slice(0, 150).map(function (m) {
        var pinned = c.pinned === m.id;
        return '<div class="mrow' + (pinned ? ' pinned' : '') + '"><div class="mmain"><span class="tag">' + esc(chName(m.ch)) + '</span> <b>' + esc(m.name) + '</b>' + (m.org ? ' <span class="tag def">orga</span>' : '') + ' <span class="muted small">' + t(m.at) + (m.ed ? ' · modifié' : '') + '</span>' + (pinned ? ' <span class="tag warn">épinglé</span>' : '') +
          '<p>' + esc(m.text || (m.inv ? '🎮 Qui joue ? ' + m.inv.title : '')) + '</p></div><div class="macts">' +
          '<button class="btn sm ghost" data-a="msg_pin" data-id="' + (pinned ? 0 : m.id) + '">' + (pinned ? 'Désépingler' : 'Épingler') + '</button>' +
          '<button class="btn sm ghost" data-a="msg_del" data-id="' + m.id + '">Supprimer</button>' +
          (!m.org && m.dev ? '<button class="btn sm ghost" data-sanction="' + esc(m.dev) + '" data-name="' + esc(m.name) + '">Sanctionner</button>' : '') + '</div></div>';
      }).join('') + '</div>' : '<p class="muted">Aucun message.</p>') + '</div>';

    /* commentaires et fichiers */
    var cm = d.comments;
    h += '<div class="card mod-card"><h3>Commentaires et fichiers</h3><div class="row" style="margin-top:0">' +
      '<span class="tag ' + (cm.on ? 'on' : 'off') + '">commentaires ' + (cm.on ? 'ouverts' : 'fermés') + '</span><button class="btn sm ghost" data-a="comments_on" data-on="' + (cm.on ? '' : '1') + '">' + (cm.on ? 'Fermer' : 'Ouvrir') + '</button>' +
      '<span class="tag ' + (cm.uploads ? 'on' : 'off') + '">dépôt de fichiers ' + (cm.uploads ? 'autorisé' : 'désactivé') + '</span><button class="btn sm ghost" data-a="uploads_on" data-on="' + (cm.uploads ? '' : '1') + '">' + (cm.uploads ? 'Désactiver' : 'Autoriser') + '</button>' +
      '<span class="muted small">' + cm.pages + ' fiche' + (cm.pages > 1 ? 's' : '') + ' commentée' + (cm.pages > 1 ? 's' : '') + '</span></div>' +
      '<div class="quota"><i style="width:' + Math.min(100, d.files_total / d.files_quota * 100).toFixed(1) + '%"></i></div>' +
      '<div class="grid2"><div><h4>Derniers commentaires</h4>' + (cm.recent.length ? '<div class="mtable mscroll">' + cm.recent.map(function (r) {
        return '<div class="mrow"><div class="mmain"><b>' + esc(r.name) + '</b> <span class="muted small">' + ago(r.at) + ' · <a target="_blank" href="/' + encodeURIComponent(site) + '/fiches/' + esc(r.page) + '.html#c-' + esc(r.id) + '">' + esc(r.page) + ' ↗</a>' + (r.files ? ' · ' + r.files + ' fichier' + (r.files > 1 ? 's' : '') : '') + '</span><p>' + esc(r.text) + '</p></div>' +
          '<div class="macts"><button class="btn sm ghost" data-a="comment_del" data-page="' + esc(r.page) + '" data-cid="' + esc(r.id) + '" data-confirm="Supprimer ce commentaire (et ses réponses et fichiers) ?">Supprimer</button></div></div>';
      }).join('') + '</div>' : '<p class="muted">Aucun commentaire.</p>') + '</div>' +
      '<div><h4>Fichiers déposés' + (d.files_count != null ? ' (' + d.files_count + ')' : '') + '</h4>' +
      '<p class="muted small" style="margin:0 0 8px">' + size(d.files_total) + ' utilisés sur ' + size(d.files_quota) + ' réservés' +
        (d.disk_free >= 0 ? ' · ' + size(d.disk_free) + ' libres sur le disque' : '') + '</p>' +
      (d.files_pending_n ? '<div class="row" style="margin:0 0 8px"><span class="small">' + d.files_pending_n + ' envoi' + (d.files_pending_n > 1 ? 's' : '') + ' inachevé' + (d.files_pending_n > 1 ? 's' : '') + ' ou jamais publié' + (d.files_pending_n > 1 ? 's' : '') + ' : ' + size(d.files_pending) + '</span>' +
        '<button class="btn sm ghost" data-a="files_clean" data-confirm="Supprimer les envois inachevés ou jamais publiés (plus de 10 min) ? Les fichiers des commentaires ne sont pas touchés.">Nettoyer</button></div>' : '') +
      (d.files.length && d.files_big ? '<label class="small">Trier <select data-filter="fs" style="width:auto"><option value="recent"' + (filt.fs === 'recent' ? ' selected' : '') + '>les plus récents</option><option value="big"' + (filt.fs === 'big' ? ' selected' : '') + '>les plus gros</option></select></label>' : '') +
      (d.files.length ? '<div class="mtable mscroll">' + (filt.fs === 'big' && d.files_big ? d.files_big : d.files).map(function (f) {
        return '<div class="mrow"><div class="mmain"><a target="_blank" href="/' + encodeURIComponent(site) + '/api/fichier.php?id=' + f.id + (f.img ? '' : '&dl=1') + '"><b>' + esc(f.name) + '</b></a> <span class="muted small">' + size(f.size) + ' · ' + esc(f.by || '?') + ' · ' + esc(f.page) + ' · ' + ago(f.at) + '</span></div>' +
          '<div class="macts"><button class="btn sm ghost" data-a="file_del" data-fid="' + f.id + '" data-confirm="Supprimer le fichier ' + esc(f.name) + ' ?">Supprimer</button></div></div>';
      }).join('') + '</div>' : '<p class="muted">Aucun fichier.</p>') + '</div></div></div>';

    var body = root.querySelector('.mod-body');
    var sc = [].map.call(body.querySelectorAll('.mscroll'), function (x) { return x.scrollTop; });
    body.innerHTML = h;
    [].forEach.call(body.querySelectorAll('.mscroll'), function (x, i) { x.scrollTop = sc[i] || 0; });
  }

  /* ---------- squelette ---------- */
  root.innerHTML = '<div class="mod-tabs">' + SITES.map(function (s) { return '<button type="button" data-site="' + esc(s) + '" class="' + (s === site ? 'on' : '') + '">' + esc(s) + '</button>'; }).join('') + '</div>' +
    '<p class="mod-flash" hidden role="status"></p><div class="mod-body"><p class="muted">Chargement…</p></div>' +
    '<dialog class="mod-dlg"><form method="dialog"><h3>Sanctionner <span></span></h3>' +
    '<label>Sanction<select name="type"><option value="user_mute">Sourdine : ne peut plus écrire (chat, commentaires)</option><option value="user_ban">Exclusion : plus d’écriture, ni vote, ni inscription</option></select></label>' +
    '<label>Durée<select name="minutes"><option value="5">5 minutes</option><option value="15" selected>15 minutes</option><option value="60">1 heure</option><option value="180">3 heures</option><option value="720">12 heures</option><option value="1440">24 heures</option><option value="10080">7 jours</option></select></label>' +
    '<label>Raison (montrée au joueur)<input name="reason" maxlength="120" placeholder="Ex. : spam, insultes"></label>' +
    '<label class="chk"><input type="checkbox" name="purge" value="1"> Supprimer aussi ses messages du chat</label>' +
    '<div class="row"><button class="btn" value="ok">Appliquer</button><button class="btn ghost" value="cancel">Annuler</button></div></form></dialog>';
  var dlg = root.querySelector('.mod-dlg');

  root.addEventListener('click', function (e) {
    var b = e.target.closest('button, [data-site]');
    if (!b || !root.contains(b)) return;
    if (b.dataset.site) { site = b.dataset.site; sessionStorage.setItem('mod-site', site); [].forEach.call(root.querySelectorAll('.mod-tabs button'), function (x) { x.classList.toggle('on', x.dataset.site === site); }); root.querySelector('.mod-body').innerHTML = '<p class="muted">Chargement…</p>'; load(); return; }
    if (b.dataset.sanction) {
      var dev = b.dataset.sanction;
      dlg.querySelector('h3 span').textContent = b.dataset.name || '';
      dlg.querySelector('form').reset();
      dlg.onclose = function () { if (dlg.returnValue === 'ok') { var f = dlg.querySelector('form'); act({ action: f.type.value, dev: dev, minutes: f.minutes.value, reason: f.reason.value, purge: f.purge.checked ? 1 : '' }); } };
      if (dlg.showModal) dlg.showModal(); else if (confirm('Sourdine de 15 minutes pour ' + b.dataset.name + ' ?')) act({ action: 'user_mute', dev: dev, minutes: 15 });
      return;
    }
    if (b.dataset.rename) {
      var n = prompt('Nouveau pseudo pour « ' + b.dataset.name + ' » :', b.dataset.name);
      if (n !== null && n.trim()) act({ action: 'user_rename', dev: b.dataset.rename, name: n.trim() });
      return;
    }
    if (b.dataset.a) {
      var p = { action: b.dataset.a };
      ['id', 'dev', 'ch', 'page', 'cid', 'fid', 'on', 'name'].forEach(function (k) { if (b.dataset[k] !== undefined) p[k] = b.dataset[k]; });
      var det = b.closest('details'); if (det) det.removeAttribute('open');
      act(p, b.dataset.confirm);
    }
  });
  root.addEventListener('submit', function (e) {
    var f = e.target.closest('[data-form]');
    if (!f) return;
    e.preventDefault();
    var p = { action: f.dataset.form };
    [].forEach.call(f.elements, function (x) { if (x.name) p[x.name] = x.type === 'checkbox' ? (x.checked ? 1 : '') : x.value; });
    act(p);
    if (f.dataset.form === 'chat_post' || f.dataset.form === 'channel_add') f.reset();
  });
  root.addEventListener('change', function (e) {
    if (e.target.dataset.set === 'chat_slow') act({ action: 'chat_slow', seconds: e.target.value });
    if (e.target.dataset.filter === 'ch') { filt.ch = e.target.value; render(); }
    if (e.target.dataset.filter === 'fs') { filt.fs = e.target.value; render(); }
  });
  root.addEventListener('input', function (e) {
    var k = e.target.dataset.filter;
    if (k === 'q' || k === 'u') { filt[k] = e.target.value; clearTimeout(root._f); root._f = setTimeout(function () { var pos = e.target.selectionStart; render(); var i = root.querySelector('[data-filter="' + k + '"]'); if (i) { i.focus(); i.setSelectionRange(pos, pos); } }, 200); }
  });
  load();
})();
