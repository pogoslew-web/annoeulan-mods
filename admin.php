<?php
/*
 * Annoeu'LAN — panneau d'administration.
 * Accessible uniquement depuis le PC serveur lui-même (http://localhost/...), protégé par un code.
 * Le code est choisi à la première ouverture ; pour le réinitialiser, supprimer data/admin.json.php sur le serveur.
 */
require __DIR__ . '/lib/annoeulan.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

const MAX_FAILS = 5;
const LOCK_SECONDS = 300;
const IDLE_SECONDS = 7200;

function h($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function self_url($q = []) { return 'admin.php' . ($q ? '?' . http_build_query($q) : ''); }
function redirect($q, $msg = '', $type = 'ok') {
    if ($msg !== '') $_SESSION['flash'] = [$type, $msg];
    header('Location: ' . self_url($q));
    exit;
}
function post($k, $d = '') { return $_POST[$k] ?? $d; }
function fr_date($ts) { return date('d/m/Y H:i', (int)$ts); }

/* ---------- 1. PC serveur uniquement ---------- */
$ip = al_client_ip();
if (!al_is_server_local($ip)) {
    http_response_code(403);
    page_shell('Accès refusé', '<div class="card narrow center"><h1>Accès refusé</h1><p>Le panneau d’administration n’est accessible que <strong>sur le PC serveur</strong>, à l’adresse <code>http://localhost/…/admin.php</code>.</p><p class="muted">Adresse détectée : ' . h($ip) . '</p><a class="btn ghost" href="index.html">Retour au site</a></div>');
    exit;
}

try { al_data_dir(); al_read('admin'); } catch (Throwable $e) {}
if (!is_dir(AL_DATA) || !is_writable(AL_DATA)) {
    page_shell('Installation', '<div class="card narrow"><h1>Dossier data/ non accessible</h1><p>PHP doit pouvoir créer et écrire dans le dossier <code>data/</code> à côté de <code>admin.php</code>.</p><p class="muted">Sous Linux : <code>mkdir data && chown www-data data</code> (adapter l’utilisateur du serveur web).</p></div>');
    exit;
}

al_session();
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
$csrf = $_SESSION['csrf'];
$auth = al_read('admin');
$hasCode = !empty($auth['hash']);
$logged = !empty($_SESSION['admin']) && ($_SESSION['seen'] ?? 0) > time() - IDLE_SECONDS;
if ($logged) $_SESSION['seen'] = time(); elseif (!empty($_SESSION['admin'])) { unset($_SESSION['admin']); $_SESSION['flash'] = ['warn', 'Session expirée : saisis à nouveau le code.']; }

$action = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string)post('action') : '';
if ($action !== '' && !hash_equals($csrf, (string)post('csrf'))) redirect([], 'Formulaire expiré, recommence.', 'err');

function lock_state($auth, $ip) {
    $f = $auth['fails'][$ip] ?? ['n' => 0, 'until' => 0];
    return $f;
}

/* ---------- 2. première ouverture : créer le code ---------- */
if (!$hasCode) {
    if ($action === 'setup') {
        $code = (string)post('code'); $conf = (string)post('confirm');
        if (strlen($code) < 6) redirect([], 'Le code doit faire au moins 6 caractères.', 'err');
        if ($code !== $conf) redirect([], 'Les deux codes ne correspondent pas.', 'err');
        al_update('admin', function (&$d) use ($code) { $d['hash'] = password_hash($code, PASSWORD_DEFAULT); $d['created'] = time(); $d['fails'] = []; });
        session_regenerate_id(true);
        $_SESSION['admin'] = true; $_SESSION['seen'] = time();
        al_log('Code administrateur créé');
        redirect([], 'Code créé. Bienvenue dans le panneau d’administration !');
    }
    page_shell('Créer le code administrateur', flash() . '<form method="post" class="card narrow">
        <h1>Panneau d’administration</h1>
        <p>Première ouverture : choisis le <strong>code administrateur</strong>. Il sera demandé pour accéder au panneau depuis le réseau de la LAN.</p>
        <input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="action" value="setup">
        <label>Code (6 caractères minimum)<input type="password" name="code" minlength="6" required autocomplete="new-password" inputmode="text"></label>
        <label>Confirmer le code<input type="password" name="confirm" minlength="6" required autocomplete="new-password"></label>
        <button class="btn">Créer le code et entrer</button>
        <p class="muted small">Code oublié ? Supprimer le fichier <code>data/admin.json.php</code> sur le serveur permet d’en choisir un nouveau.</p>
    </form>');
    exit;
}

/* ---------- 3. connexion ---------- */
if (!$logged) {
    $lock = lock_state($auth, $ip);
    if ($action === 'login') {
        if ($lock['until'] > time()) redirect([], 'Trop d’essais. Réessaie dans ' . ceil(($lock['until'] - time()) / 60) . ' min.', 'err');
        if (password_verify((string)post('code'), $auth['hash'])) {
            al_update('admin', function (&$d) use ($ip) { unset($d['fails'][$ip]); });
            session_regenerate_id(true);
            $_SESSION['admin'] = true; $_SESSION['seen'] = time();
            al_log('Connexion');
            redirect(['p' => (string)post('p', 'dashboard')]);
        }
        $n = al_update('admin', function (&$d) use ($ip) {
            $f = $d['fails'][$ip] ?? ['n' => 0, 'until' => 0];
            if ($f['until'] && $f['until'] <= time()) $f = ['n' => 0, 'until' => 0];
            $f['n']++;
            if ($f['n'] >= MAX_FAILS) $f['until'] = time() + LOCK_SECONDS;
            $d['fails'][$ip] = $f;
            return $f['n'];
        });
        al_log('Code erroné (' . $n . '/' . MAX_FAILS . ')');
        redirect([], $n >= MAX_FAILS ? 'Trop d’essais : accès bloqué 5 minutes pour cet appareil.' : 'Code incorrect (' . $n . '/' . MAX_FAILS . ').', 'err');
    }
    $locked = $lock['until'] > time();
    page_shell('Connexion', flash() . '<form method="post" class="card narrow">
        <h1>Administration</h1>
        <p>Saisis le code administrateur de la LAN.</p>
        <input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="action" value="login">
        <input type="hidden" name="p" value="' . h($_GET['p'] ?? 'dashboard') . '">
        <label>Code<input type="password" name="code" required autofocus autocomplete="current-password"' . ($locked ? ' disabled' : '') . '></label>
        <button class="btn"' . ($locked ? ' disabled' : '') . '>Entrer</button>
        ' . ($locked ? '<p class="muted small">Accès bloqué jusqu’à ' . date('H:i', $lock['until']) . ' après trop d’essais.</p>' : '') . '
        <a class="link" href="index.html">← Retour au site</a>
    </form>');
    exit;
}

/* ---------- 4. actions (administrateur connecté) ---------- */
$page = preg_replace('/[^a-z]/', '', (string)($_GET['p'] ?? 'dashboard')) ?: 'dashboard';
$catalog = al_catalog();
$STATUS = ['' => 'Comme sur le site', 'dispo' => 'Disponible', 'soon' => 'À venir', 'off' => 'Indisponible', 'bug' => 'Bug signalé', 'hidden' => 'Masqué'];
$TSTATUS = ['open' => 'Inscriptions ouvertes', 'closed' => 'Inscriptions fermées', 'running' => 'En cours', 'done' => 'Terminé'];
$ORIG = ['dispo' => 'Disponible', 'soon' => 'À venir', 'off' => 'Indisponible', 'bug' => 'Bug signalé', 'missing' => 'Fichier manquant'];

if (isset($_GET['chatlog'])) {                                       // chat d'une LAN clôturée, en texte lisible (Bloc-notes)
    $lid = preg_replace('/[^a-z0-9]/', '', (string)$_GET['chatlog']);
    $arch = $lid !== '' && is_file(al_file('chat-archive-' . $lid)) ? al_read('chat-archive-' . $lid) : [];
    if (!$arch) { http_response_code(404); exit('Archive introuvable.'); }
    $out = "\xEF\xBB\xBF" . 'Chat — ' . ($arch['title'] ?? '') . "\r\n" . ($nbm = count((array)$arch['messages'])) . ' message' . ($nbm > 1 ? 's' : '') . "\r\n\r\n";
    foreach ((array)$arch['messages'] as $m)
        $out .= '[' . date('d/m/Y H:i', (int)$m['at']) . '] #' . $m['ch'] . ' ' . $m['name'] . ($m['org'] ? ' (organisation)' : '') . ' : ' . str_replace(["\r\n", "\n"], "\r\n    ", $m['text']) . "\r\n";
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Disposition: attachment; filename="chat-' . date('Y-m-d', (int)($arch['at'] ?? time())) . '-' . $lid . '.txt"');
    header('X-Content-Type-Options: nosniff');
    echo $out;
    exit;
}
if (isset($_GET['export'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="annoeulan-sauvegarde-' . date('Y-m-d-His') . '.json"');
    echo json_encode(['type' => 'annoeulan-backup', 'version' => 1, 'at' => time(), 'site' => al_site()], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT);
    al_log('Sauvegarde exportée');
    exit;
}

/** Vote : même fichier que vote.php */
function vote_update(callable $fn) {
    return al_update('vote-state', function (&$v) use ($fn) {
        $v += ['players' => [], 'session' => null, 'draw' => null, 'rev' => 0];
        $r = $fn($v);
        $v['rev'] = (int)$v['rev'] + 1;
        if (!$v['players']) $v['players'] = (object)[];
        return $r;
    });
}

try {
    switch ($action) {
        case '': break;

        case 'logout':
            al_log('Déconnexion');
            $_SESSION = [];
            session_regenerate_id(true);
            redirect([], 'Déconnecté.');

        /* --- annonce --- */
        case 'announce':
            al_site_update(function (&$d) {
                $d['announcement'] = ['on' => post('on') === '1', 'text' => al_text(post('text'), 400),
                    'level' => in_array(post('level'), ['info', 'warn', 'success'], true) ? post('level') : 'info'];
            });
            al_log('Annonce ' . (post('on') === '1' ? 'affichée' : 'masquée'));
            redirect(['p' => post('back', 'announce')], 'Annonce enregistrée.');

        /* --- suggestions de jeux --- */
        case 'sugg_status':
        case 'sugg_delete':
            $sid = preg_replace('/[^a-z0-9_]/', '', (string)post('id'));
            $st = post('status');
            al_site_update(function (&$d) use ($action, $sid, $st) {
                $list = al_suggestions($d);
                foreach ($list as $i => &$g) {
                    if ($g['id'] !== $sid) continue;
                    if ($action === 'sugg_delete') unset($list[$i]);
                    else $g['status'] = in_array($st, ['', 'ok', 'added', 'no'], true) ? $st : '';
                }
                unset($g);
                $d['suggestions'] = array_values($list);
            });
            al_log($action === 'sugg_delete' ? 'Suggestion supprimée' : 'Suggestion mise à jour');
            redirect(['p' => 'suggestions'], $action === 'sugg_delete' ? 'Suggestion supprimée.' : 'Suggestion mise à jour.');
        case 'sugg_reset_votes':
            al_site_update(function (&$d) { $d['suggestions'] = array_map(function ($g) { $g['votes'] = 0; $g['voters'] = []; return $g; }, al_suggestions($d)); });
            al_log('Votes des suggestions remis à zéro');
            redirect(['p' => 'suggestions'], 'Votes remis à zéro.');

        /* --- actualités --- */
        /* --- chat --- */
        case 'chat_toggle':
            $on = !empty($_POST['on']);
            al_chat_update(function (&$d) use ($on) { $d['on'] = $on; });
            al_log($on ? 'Chat ouvert' : 'Chat fermé');
            redirect(['p' => 'chat'], $on ? 'Chat ouvert.' : 'Chat fermé : plus personne ne peut écrire.');
        case 'chat_post':
            $ch = preg_replace('/[^a-z0-9_-]/', '', (string)($_POST['ch'] ?? 'annonces'));
            if (al_chat_org($_POST['text'] ?? '', $ch) === false) redirect(['p' => 'chat'], 'Message vide.', 'err');
            redirect(['p' => 'chat'], 'Message envoyé dans le chat.');
        case 'chat_delete':
        case 'chat_pin':
            $mid = (int)($_POST['id'] ?? 0);
            if ($action === 'chat_pin') al_chat_update(function (&$d) use ($mid) { $d['pinned'] = $mid; });
            else al_chat_update(function (&$d) use ($mid) { $d['messages'] = array_values(array_filter($d['messages'], function ($m) use ($mid) { return $m['id'] !== $mid; })); if ((int)$d['pinned'] === $mid) $d['pinned'] = 0; });
            al_log($action === 'chat_pin' ? ($mid ? 'Message du chat épinglé' : 'Message désépinglé') : 'Message du chat supprimé');
            redirect(['p' => 'chat'], $action === 'chat_pin' ? ($mid ? 'Message épinglé.' : 'Message désépinglé.') : 'Message supprimé.');
        case 'chat_mute':
            $dev = preg_replace('/[^a-f0-9]/', '', (string)($_POST['dev'] ?? ''));
            if ($dev === '' || $dev === 'org') redirect(['p' => 'chat'], 'Joueur introuvable.', 'err');
            al_sanction($dev, 'mute', max(1, min(1440, (int)($_POST['minutes'] ?? 15))));
            al_log('Joueur mis en sourdine dans le chat');
            redirect(['p' => 'chat'], 'Joueur en sourdine. Pour exclure, renommer ou lever : panneau du serveur, partie Modération.');
        case 'player_code_reset':
        case 'player_unname':
            $dev = preg_replace('/[^a-f0-9]/', '', (string)($_POST['dev'] ?? ''));
            $who = '';
            al_update('pseudos', function (&$p) use ($dev, $action, &$who) {
                if ($dev === '' || !isset($p['users'][$dev])) return false;
                $who = (string)$p['users'][$dev]['name'];
                if ($action === 'player_code_reset') { unset($p['users'][$dev]['pin']); foreach (array_keys((array)($p['fails'] ?? [])) as $f) if (strpos($f, 'k:') === 0) unset($p['fails'][$f]); }
                else { unset($p['keys'][$p['users'][$dev]['key'] ?? '']); $p['users'][$dev]['name'] = ''; $p['users'][$dev]['key'] = ''; unset($p['users'][$dev]['pin']); }
            });
            if ($who === '') redirect(['p' => 'players'], 'Joueur introuvable.', 'err');
            al_log($action === 'player_code_reset' ? 'Code secret de « ' . $who . ' » réinitialisé' : 'Pseudo « ' . $who . ' » retiré');
            redirect(['p' => 'players'], $action === 'player_code_reset' ? 'Code secret de « ' . $who . ' » réinitialisé : il pourra en choisir un nouveau.' : 'Pseudo « ' . $who . ' » retiré : le joueur devra en choisir un autre.');
        case 'chat_clear':
            al_chat_update(function (&$d) { $d['messages'] = []; $d['pinned'] = 0; });
            al_log('Chat effacé');
            redirect(['p' => 'chat'], 'Chat effacé.');

        case 'news_import':
            al_site_update(function (&$d) { if (!is_array($d['news'])) $d['news'] = al_static_content()['news']; });
            al_log('Actualités importées depuis le site');
            redirect(['p' => 'news'], 'Les actualités du site sont maintenant gérées ici.');
        case 'news_save':
            $title = al_text(post('title'), 120);
            if ($title === '') redirect(['p' => 'news'], 'Le titre est obligatoire.', 'err');
            $id = preg_replace('/[^a-f0-9]/', '', (string)post('id'));
            al_site_update(function (&$d) use ($id, $title) {
                if (!is_array($d['news'])) $d['news'] = al_static_content()['news'];
                $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', post('date')) ? post('date') : date('Y-m-d');
                $item = ['id' => $id ?: al_id(), 'date' => $date, 'title' => $title, 'text' => al_text(post('text'), 4000), 'pinned' => post('pinned') === '1'];
                foreach ($d['news'] as &$n) if ($n['id'] === $id) { $n = $item; return; }
                array_unshift($d['news'], $item);
            });
            al_log(($id ? 'Actualité modifiée : ' : 'Actualité ajoutée : ') . $title);
            redirect(['p' => 'news'], $id ? 'Actualité modifiée.' : 'Actualité publiée.');
        case 'news_delete':
            $id = (string)post('id');
            al_site_update(function (&$d) use ($id) { $d['news'] = array_values(array_filter((array)$d['news'], function ($n) use ($id) { return $n['id'] !== $id; })); });
            al_log('Actualité supprimée');
            redirect(['p' => 'news'], 'Actualité supprimée.');
        case 'news_reset':
            al_site_update(function (&$d) { $d['news'] = null; });
            al_log('Actualités : retour à celles du site');
            redirect(['p' => 'news'], 'Le site affiche de nouveau ses actualités d’origine.');

        /* --- règles --- */
        case 'rules_import':
            al_site_update(function (&$d) { if (!is_array($d['rules'])) $d['rules'] = al_static_content()['rules']; });
            al_log('Règles importées depuis le site');
            redirect(['p' => 'rules'], 'Les règles du site sont maintenant gérées ici.');
        case 'rule_save':
            $title = al_text(post('title'), 80);
            if ($title === '') redirect(['p' => 'rules'], 'Le titre est obligatoire.', 'err');
            $id = preg_replace('/[^a-f0-9]/', '', (string)post('id'));
            al_site_update(function (&$d) use ($id, $title) {
                if (!is_array($d['rules'])) $d['rules'] = al_static_content()['rules'];
                $item = ['id' => $id ?: al_id(), 'title' => $title, 'text' => al_text(post('text'), 600)];
                foreach ($d['rules'] as &$r) if ($r['id'] === $id) { $r = $item; return; }
                $d['rules'][] = $item;
            });
            al_log(($id ? 'Règle modifiée : ' : 'Règle ajoutée : ') . $title);
            redirect(['p' => 'rules'], 'Règle enregistrée.');
        case 'rule_delete':
            $id = (string)post('id');
            al_site_update(function (&$d) use ($id) { $d['rules'] = array_values(array_filter((array)$d['rules'], function ($r) use ($id) { return $r['id'] !== $id; })); });
            al_log('Règle supprimée');
            redirect(['p' => 'rules'], 'Règle supprimée.');
        case 'rule_move':
            $id = (string)post('id'); $dir = post('dir') === 'up' ? -1 : 1;
            al_site_update(function (&$d) use ($id, $dir) {
                foreach ($d['rules'] as $i => $r) if ($r['id'] === $id) {
                    $j = $i + $dir;
                    if (isset($d['rules'][$j])) { $t = $d['rules'][$j]; $d['rules'][$j] = $r; $d['rules'][$i] = $t; }
                    return;
                }
            });
            redirect(['p' => 'rules']);
        case 'rules_reset':
            al_site_update(function (&$d) { $d['rules'] = null; });
            al_log('Règles : retour à celles du site');
            redirect(['p' => 'rules'], 'Le site affiche de nouveau ses règles d’origine.');

        /* --- jeux --- */
        case 'games_save':
            $in = (array)post('games', []);
            $changes = al_site_update(function (&$d) use ($in, $catalog, $STATUS) {
                $g = (array)$d['games']; $n = 0;
                foreach ($in as $id => $v) {
                    if (!isset($catalog[$id])) continue;
                    $st = (string)($v['status'] ?? ''); $note = al_text($v['note'] ?? '', 140);
                    if (!array_key_exists($st, $STATUS)) $st = '';
                    $old = $g[$id] ?? ['status' => '', 'note' => ''];
                    if ($st === '' && $note === '') { if (isset($g[$id])) { unset($g[$id]); $n++; } continue; }
                    if ($old['status'] !== $st || $old['note'] !== $note) $n++;
                    $g[$id] = ['status' => $st, 'note' => $note];
                }
                $d['games'] = $g;
                return $n;
            });
            al_log('Jeux : ' . $changes . ' modification(s)');
            redirect(['p' => 'games'], $changes ? $changes . ' jeu(x) mis à jour.' : 'Aucun changement.');

        /* --- tournois --- */
        case 'tour_save':
            $name = al_text(post('name'), 80);
            if ($name === '') redirect(['p' => 'tournaments'], 'Le nom du tournoi est obligatoire.', 'err');
            $id = preg_replace('/[^a-f0-9]/', '', (string)post('id'));
            $newId = al_site_update(function (&$d) use ($id, $name, $catalog, $TSTATUS) {
                $game = (string)post('game');
                $fields = ['name' => $name, 'game' => isset($catalog[$game]) ? $game : '', 'game_name' => isset($catalog[$game]) ? $catalog[$game]['name'] : al_text(post('game_free'), 60),
                    'date' => preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', post('date')) ? post('date') : '',
                    'format' => al_text(post('format'), 80), 'description' => al_text(post('description'), 1500),
                    'max' => max(0, min(512, (int)post('max'))), 'status' => array_key_exists(post('status'), $TSTATUS) ? post('status') : 'open',
                    'hidden' => post('hidden') === '1'];
                foreach ($d['tournaments'] as &$t) if ($t['id'] === $id) { $t = array_merge($t, $fields); return $id; }
                $nid = al_id();
                $d['tournaments'][] = $fields + ['id' => $nid, 'players' => [], 'winner' => '', 'created' => time()];
                return $nid;
            });
            al_log(($id ? 'Tournoi modifié : ' : 'Tournoi créé : ') . $name);
            redirect(['p' => 'tournaments', 'edit' => $newId], $id ? 'Tournoi enregistré.' : 'Tournoi créé.');
        case 'lan_close':                                           // fin de LAN : bilan gardé dans « Nos LAN »
            $prevLans = (array)(al_site()['lans'] ?? []);
            $since = max(time() - 48 * 3600, (int)($prevLans[0]['at'] ?? 0));
            $tids = []; $vids = [];
            foreach ($prevLans as $l) { $tids = array_merge($tids, (array)($l['tids'] ?? [])); if (!empty($l['vote_id'])) $vids[] = $l['vote_id']; }
            $names = [];
            foreach ((array)(al_pseudos()['users'] ?? []) as $u) if (($u['name'] ?? '') !== '' && (int)($u['seen'] ?? 0) >= $since) $names[] = $u['name'];
            natcasesort($names); $names = array_values($names);
            $vs = al_read('vote-state') + ['players' => [], 'session' => null];
            foreach ((array)$vs['players'] as $pl) if ((int)($pl['seen'] ?? 0) >= $since && !in_array($pl['name'], $names, true)) $names[] = $pl['name'];
            $wins = []; $newT = [];
            foreach (al_site()['tournaments'] as $t) {
                if (($t['winner'] ?? '') === '' || in_array($t['id'], $tids, true)) continue;
                $wins[] = ['name' => $t['name'], 'game' => ($t['game_name'] ?? '') ?: ($catalog[$t['game']]['name'] ?? (string)$t['game']), 'winner' => $t['winner'], 'players' => count((array)$t['players'])];
                $newT[] = $t['id'];
            }
            $vote = null; $s = $vs['session'];
            if ($s && ($s['status'] ?? '') === 'closed' && !empty($s['winner']) && !in_array($s['id'] ?? '', $vids, true))
                $vote = ['id' => $s['id'] ?? '', 'game' => $catalog[$s['winner']]['name'] ?? (string)$s['winner'], 'votes' => count((array)($s['votes'] ?? []))];
            $msgs = 0; foreach ((array)(al_chat_data()['messages'] ?? []) as $m) if ((int)($m['at'] ?? 0) >= $since && empty($m['sys'])) $msgs++;
            $title = al_cut(trim((string)post('title')), 80); if ($title === '') $title = 'LAN du ' . date('d/m/Y');
            $lanId = al_id(); $kept = 0;
            if (post('chat_keep') === '1') {                         // le chat de la soirée part dans un fichier texte, puis le chat est vidé
                $cd = al_chat_data(); $chn = [];
                foreach ((array)$cd['channels'] as $c) $chn[$c['id']] = $c['name'];
                $lines = [];
                foreach ((array)$cd['messages'] as $m) if (empty($m['sys']))
                    $lines[] = ['at' => (int)$m['at'], 'ch' => $chn[$m['ch']] ?? $m['ch'], 'name' => (string)$m['name'], 'text' => (string)$m['text'], 'org' => !empty($m['org'])];
                if ($lines) {
                    al_update('chat-archive-' . $lanId, function (&$d) use ($lines, $title) { $d = ['title' => $title, 'at' => time(), 'messages' => $lines]; });
                    $kept = count($lines);
                }
                al_chat_update(function (&$d) { $d['messages'] = []; $d['pinned'] = 0; });
            }
            $entry = ['id' => $lanId, 'chatlog' => $kept, 'at' => time(), 'date' => date('Y-m-d'), 'title' => $title, 'note' => al_cut(trim((string)post('note')), 600),
                'players' => $names, 'tournaments' => $wins, 'vote' => $vote ? ['game' => $vote['game'], 'votes' => $vote['votes']] : null, 'messages' => $msgs,
                'tids' => $newT, 'vote_id' => $vote['id'] ?? ''];
            al_site_update(function (&$d) use ($entry) { $d['lans'] = array_values(array_merge([$entry], (array)($d['lans'] ?? []))); });
            al_log('LAN clôturée : ' . $title);
            redirect(['p' => 'lans'], 'LAN clôturée : « ' . $title . ' » est maintenant dans l’onglet Nos LAN du site (' . count($names) . ' joueur' . (count($names) > 1 ? 's' : '') . ', ' . count($wins) . ' tournoi' . (count($wins) > 1 ? 's' : '') . ').'
                . (post('chat_keep') === '1' ? ($kept ? ' Chat gardé (' . $kept . ' message' . ($kept > 1 ? 's' : '') . ', fichier texte ci-dessous) puis vidé pour la prochaine LAN.' : ' Le chat était vide.') : ''));
        case 'lan_save':
        case 'lan_delete':
            $lid = preg_replace('/[^a-z0-9_]/i', '', (string)post('id'));
            $title = al_cut(trim((string)post('title')), 80); $note = al_cut(trim((string)post('note')), 600);
            $dt = DateTime::createFromFormat('Y-m-d', (string)post('date'));
            $found = al_site_update(function (&$d) use ($lid, $action, $title, $note, $dt) {
                foreach ((array)($d['lans'] ?? []) as $i => $l) {
                    if (($l['id'] ?? '') !== $lid) continue;
                    if ($action === 'lan_delete') array_splice($d['lans'], $i, 1);
                    else { if ($title !== '') $d['lans'][$i]['title'] = $title; $d['lans'][$i]['note'] = $note; if ($dt) $d['lans'][$i]['date'] = $dt->format('Y-m-d'); }
                    return true;
                }
                return false;
            });
            if (!$found) redirect(['p' => 'lans'], 'Session introuvable.', 'err');
            if ($action === 'lan_delete' && $lid !== '') @unlink(al_file('chat-archive-' . $lid));
            al_log($action === 'lan_delete' ? 'Session retirée de Nos LAN' : 'Session de Nos LAN modifiée');
            redirect(['p' => 'lans'], $action === 'lan_delete' ? 'Session retirée de l’onglet Nos LAN.' : 'Session enregistrée.');
        case 'tour_delete':
            $id = (string)post('id');
            al_site_update(function (&$d) use ($id) { $d['tournaments'] = array_values(array_filter($d['tournaments'], function ($t) use ($id) { return $t['id'] !== $id; })); });
            al_log('Tournoi supprimé');
            redirect(['p' => 'tournaments'], 'Tournoi supprimé.');
        case 'tour_tpl':                                             // modèle de serveur utilisé pour les matchs de ce tournoi
            $id = (string)post('id'); $tpl = preg_replace('/[^a-f0-9]/', '', (string)post('tpl'));
            al_site_update(function (&$d) use ($id, $tpl) { foreach ($d['tournaments'] as &$t) if ($t['id'] === $id) $t['tpl'] = $tpl; });
            redirect(['p' => 'tournaments', 'edit' => $id], $tpl ? 'Modèle des matchs enregistré.' : 'Plus de serveur automatique pour ce tournoi.');
        case 'tour_match_srv':                                       // lance le serveur d'un match à partir du modèle choisi
            $id = (string)post('id'); $r = (int)post('r'); $i = (int)post('i');
            $t = null; foreach (al_site()['tournaments'] as $x) if ($x['id'] === $id) $t = $x;
            $m = $t['bracket']['rounds'][$r][$i] ?? null;
            if (!$t || !$m || !empty($m['bye']) || $m['a'] === '' || $m['b'] === '' || $m['w'] !== '') redirect(['p' => 'tournaments', 'edit' => $id], 'Ce match n’est pas prêt à être joué.', 'err');
            if (empty($t['tpl'])) redirect(['p' => 'tournaments', 'edit' => $id], 'Choisis d’abord le modèle de serveur des matchs.', 'err');
            $R = count($t['bracket']['rounds']);
            $res = al_serveurs_api('/api/local/match', ['template' => $t['tpl'], 'tag' => al_match_tag($id, $r, $i),
                'name' => mb_substr($t['name'], 0, 24) . ' · ' . al_bracket_round_name($r, $R) . ' : ' . $m['a'] . ' contre ' . $m['b']]);
            if (!$res['ok']) redirect(['p' => 'tournaments', 'edit' => $id], 'Serveur non lancé : ' . $res['error'], 'err');
            $addr = al_text($res['data']['addr'] ?? '', 60);
            al_site_update(function (&$d) use ($id, $r, $i, $addr) { foreach ($d['tournaments'] as &$t) if ($t['id'] === $id && isset($t['bracket']['rounds'][$r][$i])) $t['bracket']['rounds'][$r][$i]['srv'] = $addr; });
            al_log('Tournoi : serveur du match ' . $m['a'] . ' contre ' . $m['b'] . ' lancé (' . $addr . ')');
            redirect(['p' => 'tournaments', 'edit' => $id], 'Serveur lancé : ' . $m['a'] . ' et ' . $m['b'] . ' le rejoignent à l’adresse ' . $addr . ' (le site l’affiche dans l’arbre).');
        case 'tour_bracket_make':                                    // arbre : tirage au sort des matchs parmi les inscrits
        case 'tour_bracket_reset':
        case 'tour_bracket_win':
        case 'tour_bracket_score':
            $id = (string)post('id');
            $endTag = '';                                            // serveur(s) de match à arrêter : match joué, ou arbre refait
            $res = al_site_update(function (&$d) use ($id, $action, &$endTag) {
                foreach ($d['tournaments'] as &$t) {
                    if ($t['id'] !== $id) continue;
                    if ($action === 'tour_bracket_reset' || $action === 'tour_bracket_make') $endTag = al_match_tag($id);
                    if ($action === 'tour_bracket_reset') { unset($t['bracket']); return ['ok', 'Arbre supprimé : les inscriptions et le vainqueur sont gardés.']; }
                    if ($action === 'tour_bracket_make') {
                        $b = al_bracket_make(array_map(function ($p) { return $p['name']; }, (array)$t['players']));
                        if (!$b) return ['err', 'Il faut au moins 2 inscrits pour générer les matchs.'];
                        $t['bracket'] = $b; $t['winner'] = '';
                        if (in_array($t['status'], ['open', 'closed'], true)) $t['status'] = 'running';
                        $n = count($t['players']);
                        return ['ok', 'Matchs tirés au sort : ' . $n . ' joueurs, ' . count($b['rounds']) . ' tour' . (count($b['rounds']) > 1 ? 's' : '') . '. Le tournoi passe « En cours ».'];
                    }
                    if (empty($t['bracket'])) return ['err', 'Pas encore d’arbre pour ce tournoi.'];
                    $r = (int)post('r'); $i = (int)post('i'); $side = (string)post('w');
                    if (!isset($t['bracket']['rounds'][$r][$i]) || !empty($t['bracket']['rounds'][$r][$i]['bye'])) return ['err', 'Match introuvable.'];
                    $m = &$t['bracket']['rounds'][$r][$i];
                    if ($side !== '' && ($m['a'] === '' || $m['b'] === '')) return ['err', 'Ce match attend encore ses deux joueurs.'];
                    $before = (string)($t['winner'] ?? '');
                    if ($action === 'tour_bracket_score') {
                        // score saisi : le plus haut l'emporte ; deux cases vides = score effacé (le gagnant reste)
                        if ($m['a'] === '' || $m['b'] === '') return ['err', 'Ce match attend encore ses deux joueurs.'];
                        $sa = trim((string)post('sa')); $sb = trim((string)post('sb'));
                        if ($sa === '' && $sb === '') { unset($m['sa'], $m['sb']); unset($m); return ['ok', 'Score effacé.']; }
                        if (!preg_match('/^\d{1,4}$/', $sa) || !preg_match('/^\d{1,4}$/', $sb)) return ['err', 'Score : deux nombres entiers (0 à 9999).'];
                        $sa = (int)$sa; $sb = (int)$sb;
                        if ($sa === $sb && $m['w'] === '') return ['err', 'Égalité : clique d’abord sur le nom du gagnant (prolongation, tirs au but…), puis saisis le score.'];
                        $prevW = $m['w'];
                        if ($sa !== $sb) $m['w'] = $sa > $sb ? $m['a'] : $m['b'];
                        $m['sa'] = $sa; $m['sb'] = $sb;
                        $label = $m['w'] . ' gagne contre ' . ($m['w'] === $m['a'] ? $m['b'] : $m['a']) . ' (' . $sa . ' - ' . $sb . ').';
                        if ($prevW !== '' && $prevW !== $m['w']) $label .= ' Gagnant corrigé d’après le score.';
                    } else {
                        $newW = $side === 'a' ? $m['a'] : ($side === 'b' ? $m['b'] : '');
                        if ($newW !== $m['w']) unset($m['sa'], $m['sb']);          // autre gagnant : le score saisi ne colle plus
                        $m['w'] = $newW;
                        $label = $m['w'] !== '' ? $m['w'] . ' gagne contre ' . ($m['w'] === $m['a'] ? $m['b'] : $m['a']) . '.' : 'Résultat annulé.';
                    }
                    if ($m['w'] !== '' && !empty($m['srv'])) { unset($m['srv']); $endTag = al_match_tag($id, $r, $i); }
                    unset($m);
                    $champ = al_bracket_settle($t['bracket']);
                    if ($champ !== '') { $t['winner'] = $champ; $t['status'] = 'done'; $label .= ' 🏆 ' . $champ . ' remporte le tournoi !'; }
                    elseif ($before !== '' && $t['status'] === 'done') { $t['winner'] = ''; $t['status'] = 'running'; $label .= ' Le vainqueur est retiré en attendant la finale.'; }
                    return ['ok', $label];
                }
                return ['err', 'Tournoi introuvable.'];
            });
            if ($res[0] === 'ok') al_log('Tournoi : ' . $res[1]);
            if ($res[0] === 'ok' && $endTag !== '' && al_serveurs_port()) {
                $e = al_serveurs_api('/api/local/match/end', ['tag' => $endTag], 3);
                if (!empty($e['data']['stopped'])) $res[1] .= ' Serveur du match arrêté.';
            }
            redirect(['p' => 'tournaments', 'edit' => $id], $res[1], $res[0]);
        case 'tour_player_add':
        case 'tour_player_remove':
        case 'tour_winner':
            $id = (string)post('id'); $pname = al_name(post('player'));
            $msg = al_site_update(function (&$d) use ($id, $pname, $action) {
                foreach ($d['tournaments'] as &$t) {
                    if ($t['id'] !== $id) continue;
                    if ($action === 'tour_winner') { $t['winner'] = $pname; if ($pname !== '') $t['status'] = 'done'; return $pname ? 'Vainqueur : ' . $pname . '.' : 'Vainqueur retiré.'; }
                    foreach ($t['players'] as $i => $p) if (al_lower($p['name']) === al_lower($pname)) {
                        if ($action === 'tour_player_remove') { array_splice($t['players'], $i, 1); return $pname . ' retiré.'; }
                        return $pname . ' est déjà inscrit.';
                    }
                    if ($action === 'tour_player_add' && $pname !== '') { $t['players'][] = ['name' => $pname, 'at' => time()]; return $pname . ' inscrit.'; }
                    return 'Rien à faire.';
                }
                return 'Tournoi introuvable.';
            });
            al_log('Tournoi : ' . $msg);
            redirect(['p' => 'tournaments', 'edit' => $id], $msg);

        /* --- vote --- */
        case 'vote_close':
            $w = vote_update(function (&$v) {
                $s = &$v['session'];
                if (!$s || $s['status'] !== 'open') return '';
                $count = array_count_values(array_values((array)$s['votes']));
                if ($count) { $max = max($count); $best = array_keys(array_filter($count, function ($n) use ($max) { return $n === $max; })); }
                else $best = $s['games'];
                $s['winner'] = $best[random_int(0, count($best) - 1)]; $s['tie'] = count($best) > 1;
                $s['status'] = 'closed'; $s['closed_by'] = 'l’organisateur'; $s['closed_at'] = time();
                if (!$s['votes']) $s['votes'] = (object)[];
                return $s['winner'];
            });
            al_log('Vote clos' . ($w ? ' : ' . ($catalog[$w]['name'] ?? $w) : ''));
            redirect(['p' => 'vote'], $w ? 'Vote clos. Jeu choisi : ' . ($catalog[$w]['name'] ?? $w) . '.' : 'Aucun vote en cours.');
        case 'vote_cancel':
            vote_update(function (&$v) { $v['session'] = null; });
            al_log('Vote annulé');
            redirect(['p' => 'vote'], 'Vote annulé.');
        case 'vote_draw_clear':
            vote_update(function (&$v) { $v['draw'] = null; });
            redirect(['p' => 'vote'], 'Dernier tirage effacé.');
        case 'vote_kick':
            $who = (string)post('player');
            vote_update(function (&$v) use ($who) {
                foreach ((array)$v['players'] as $cid => $p) if ($p['name'] === $who) {
                    unset($v['players'][$cid]);
                    if ($v['session'] && isset($v['session']['votes'][$cid])) unset($v['session']['votes'][$cid]);
                }
                if ($v['session'] && !$v['session']['votes']) $v['session']['votes'] = (object)[];
            });
            al_log('Joueur retiré du vote : ' . $who);
            redirect(['p' => 'vote'], $who . ' a été retiré.');
        case 'vote_wipe':
            vote_update(function (&$v) { $v['players'] = (object)[]; $v['session'] = null; $v['draw'] = null; });
            al_log('Vote réinitialisé (joueurs, vote, tirage)');
            redirect(['p' => 'vote'], 'Tout a été remis à zéro.');

        /* --- réglages --- */
        case 'settings':
            al_site_update(function (&$d) {
                $ipv = trim((string)post('server_ip'));
                $d['settings'] = ['server_ip' => preg_match('#^[A-Za-z0-9.:\-/_]{0,100}$#', $ipv) ? $ipv : '',
                    'next_lan' => preg_match('/^\d{4}-\d{2}-\d{2}$/', post('next_lan')) ? post('next_lan') : '',
                    'lan_name' => al_text(post('lan_name'), 80), 'vote_admin_only' => post('vote_admin_only') === '1',
                    'dl_slots' => max(0, min(20, (int)post('dl_slots')))];
            });
            al_log('Réglages modifiés');
            redirect(['p' => 'settings'], 'Réglages enregistrés.');
        case 'code_change':
            if (!password_verify((string)post('old'), $auth['hash'])) redirect(['p' => 'settings'], 'Code actuel incorrect.', 'err');
            if (strlen((string)post('new')) < 6) redirect(['p' => 'settings'], 'Le nouveau code doit faire au moins 6 caractères.', 'err');
            if (post('new') !== post('confirm')) redirect(['p' => 'settings'], 'Les deux nouveaux codes ne correspondent pas.', 'err');
            al_update('admin', function (&$d) { $d['hash'] = password_hash((string)post('new'), PASSWORD_DEFAULT); });
            al_log('Code administrateur modifié');
            redirect(['p' => 'settings'], 'Code modifié.');
        case 'import':
            $f = $_FILES['backup']['tmp_name'] ?? '';
            $j = $f && is_uploaded_file($f) ? json_decode((string)file_get_contents($f), true) : null;
            if (!is_array($j) || ($j['type'] ?? '') !== 'annoeulan-backup' || !is_array($j['site'] ?? null)) redirect(['p' => 'settings'], 'Fichier de sauvegarde invalide.', 'err');
            al_update('site', function (&$d) use ($j) { $d = $j['site']; });
            al_log('Sauvegarde importée');
            redirect(['p' => 'settings'], 'Sauvegarde importée.');
        case 'log_clear':
            al_update('admin-log', function (&$d) { $d = []; });
            al_log('Journal vidé');
            redirect(['p' => 'settings'], 'Journal vidé.');

        default:
            redirect([], 'Action inconnue.', 'err');
    }
} catch (RuntimeException $e) {
    redirect(['p' => $page], $e->getMessage(), 'err');
}

/* ---------- 5. pages ---------- */
$site = al_site();
$vote = al_read('vote-state') + ['players' => [], 'session' => null, 'draw' => null];
$online = [];
foreach ((array)$vote['players'] as $p) if (time() - ($p['seen'] ?? 0) <= 40) $online[] = $p['name'];
sort($online, SORT_NATURAL | SORT_FLAG_CASE);
$gname = function ($id) use ($catalog) { return $catalog[$id]['name'] ?? $id; };
$tok = '<input type="hidden" name="csrf" value="' . h($csrf) . '">';
$form = function ($action, $inner, $attrs = '') use ($tok) { return '<form method="post"' . $attrs . '>' . $tok . '<input type="hidden" name="action" value="' . h($action) . '">' . $inner . '</form>'; };
$confirm = function ($msg) { return ' onsubmit="return confirm(\'' . h(addslashes($msg)) . '\')"'; };

$NAV = ['dashboard' => 'Tableau de bord', 'chat' => 'Chat', 'vote' => 'Vote', 'tournaments' => 'Tournois', 'players' => 'Joueurs',
    'announce' => 'Annonce', 'news' => 'Actualités', 'rules' => 'Règles', 'games' => 'Jeux', 'suggestions' => 'Suggestions', 'lans' => 'Nos LAN', 'settings' => 'Réglages'];
// menu rangé par moment d'utilisation
$GROUPS = ['Pendant la LAN' => ['dashboard', 'chat', 'vote', 'tournaments', 'players'], 'Contenu du site' => ['announce', 'news', 'rules', 'games', 'suggestions', 'lans'], 'Configuration' => ['settings']];
$DESC = [
    'dashboard' => 'Vue d’ensemble : qui est là, ce qui est en cours, et l’annonce rapide.',
    'chat' => 'Allumer ou couper le chat, écrire au nom de l’organisation, supprimer ou épingler des messages.',
    'vote' => 'Joueurs présents, vote en cours et options du tirage au sort.',
    'tournaments' => 'Créer un tournoi, gérer les inscrits et désigner le vainqueur.',
    'players' => 'Pseudos des joueurs, communs à tous les sites du serveur et gardés d’une LAN à l’autre : protection par code secret, dernière visite. Réinitialise un code oublié ou retire un pseudo.',
    'announce' => 'Le bandeau affiché en haut de l’accueil pour tous les joueurs.',
    'news' => 'Les actualités de l’accueil.',
    'rules' => 'Les règles de l’onglet Règles, dans l’ordre d’affichage.',
    'games' => 'Disponibilité de chaque jeu sur le site (badge, bouton Télécharger, jeu à venir).',
    'suggestions' => 'Les jeux proposés par les joueurs, avec leurs votes.',
    'lans' => 'Les LAN passées, affichées dans l’onglet « Nos LAN » du site. « Clôturer la LAN » y ajoute le bilan de la session en un clic.',
    'settings' => 'Réglages du site, code administrateur, sauvegarde et journal.',
];
if (!isset($NAV[$page])) $page = 'dashboard';
$body = '';

switch ($page) {
case 'dashboard':
    $pseudoStat = [0, 0];
    foreach ((array)(al_pseudos()['users'] ?? []) as $u) if (($u['name'] ?? '') !== '') { $pseudoStat[0]++; if (empty($u['pin'])) $pseudoStat[1]++; }
    $sess = $vote['session'];
    $openT = count(array_filter($site['tournaments'], function ($t) { return $t['status'] === 'open' && empty($t['hidden']); }));
    $over = count((array)$site['games']);
    $body .= '<div class="stats">'
        . '<a class="stat" href="' . self_url(['p' => 'vote']) . '"><b>' . count($online) . '</b><span>joueur' . (count($online) > 1 ? 's' : '') . ' connecté' . (count($online) > 1 ? 's' : '') . '</span></a>'
        . '<a class="stat" href="' . self_url(['p' => 'vote']) . '"><b>' . ($sess ? ($sess['status'] === 'open' ? 'En cours' : 'Terminé') : '—') . '</b><span>vote</span></a>'
        . '<a class="stat" href="' . self_url(['p' => 'tournaments']) . '"><b>' . $openT . '</b><span>tournoi' . ($openT > 1 ? 's' : '') . ' ouvert' . ($openT > 1 ? 's' : '') . '</span></a>'
        . '<a class="stat" href="' . self_url(['p' => 'news']) . '"><b>' . (is_array($site['news']) ? count($site['news']) : 'Site') . '</b><span>actualités</span></a>'
        . '<a class="stat" href="' . self_url(['p' => 'games']) . '"><b>' . $over . '</b><span>jeu' . ($over > 1 ? 'x' : '') . ' modifié' . ($over > 1 ? 's' : '') . '</span></a>'
        . '<a class="stat" href="' . self_url(['p' => 'players']) . '"><b>' . $pseudoStat[0] . '</b><span>pseudo' . ($pseudoStat[0] > 1 ? 's' : '') . ($pseudoStat[1] ? ' · <span class="warn-text">' . $pseudoStat[1] . ' sans code</span>' : ' · tous protégés') . '</span></a>'
        . '<a class="stat" href="' . self_url(['p' => 'announce']) . '"><b>' . ($site['announcement']['on'] ? 'Affichée' : 'Masquée') . '</b><span>annonce</span></a>'
        . '</div>';
    $body .= '<div class="grid2"><section class="card"><h2>Annonce rapide</h2>' . $form('announce',
        '<input type="hidden" name="back" value="dashboard"><label>Message affiché en haut du site<textarea name="text" rows="3" maxlength="400" placeholder="Ex. : Pizza à 20 h ! Tournoi Worms à 21 h.">' . h($site['announcement']['text']) . '</textarea></label>'
        . '<div class="row"><select name="level">' . opts(['info' => 'Information', 'warn' => 'Important', 'success' => 'Bonne nouvelle'], $site['announcement']['level']) . '</select>'
        . '<label class="check"><input type="checkbox" name="on" value="1"' . ($site['announcement']['on'] ? ' checked' : '') . '> Afficher</label><button class="btn">Enregistrer</button></div>') . '</section>';
    $body .= '<section class="card"><h2>Joueurs connectés</h2>' . ($online ? '<div class="chips">' . implode('', array_map(function ($n) { return '<span class="chip">' . h($n) . '</span>'; }, $online)) . '</div>' : '<p class="muted">Personne n’est connecté à l’onglet Vote pour l’instant.</p>')
        . ($sess && $sess['status'] === 'open' ? '<p>Vote en cours : ' . count((array)$sess['votes']) . ' vote(s).</p>' . $form('vote_close', '<button class="btn">Clore le vote maintenant</button>') : '') . '</section></div>';
    $body .= '<section class="card"><h2>Fin de la LAN</h2><p class="muted">En fin de soirée, « Clôturer la LAN » ajoute le bilan (joueurs, vainqueurs des tournois, jeu choisi au vote) à l’onglet Nos LAN du site.</p><a class="btn" href="' . self_url(['p' => 'lans']) . '#cloturer">Clôturer la LAN…</a></section>';
    $log = array_slice(al_read('admin-log'), 0, 8);
    $body .= '<section class="card"><h2>Dernières actions</h2>' . log_table($log) . '<a class="link" href="' . self_url(['p' => 'settings']) . '#journal">Tout le journal →</a></section>';
    break;

case 'announce':
    $a = $site['announcement'];
    $body .= '<section class="card"><h2>Annonce sur le site</h2><p class="muted">Un bandeau affiché en haut de l’accueil pour tous les joueurs : horaires, repas, tournoi qui commence…</p>' . $form('announce',
        '<label>Message<textarea name="text" rows="4" maxlength="400">' . h($a['text']) . '</textarea></label>'
        . '<label>Style<select name="level">' . opts(['info' => 'Information (bleu)', 'warn' => 'Important (orange)', 'success' => 'Bonne nouvelle (vert)'], $a['level']) . '</select></label>'
        . '<label class="check"><input type="checkbox" name="on" value="1"' . ($a['on'] ? ' checked' : '') . '> Afficher l’annonce sur le site</label><button class="btn">Enregistrer</button>')
        . ($a['text'] !== '' ? '<h3>Aperçu</h3><div class="announce ' . h($a['level']) . '">' . nl2br(h($a['text'])) . '</div>' : '') . '</section>';
    break;

case 'news':
    $edit = null;
    if (is_array($site['news'])) foreach ($site['news'] as $n) if ($n['id'] === ($_GET['edit'] ?? '')) $edit = $n;
    $e = $edit ?: ['id' => '', 'date' => date('Y-m-d'), 'title' => '', 'text' => '', 'pinned' => false];
    $body .= '<section class="card"><h2>' . ($edit ? 'Modifier l’actualité' : 'Publier une actualité') . '</h2>' . $form('news_save',
        '<input type="hidden" name="id" value="' . h($e['id']) . '"><div class="row"><label>Date<input type="date" name="date" value="' . h($e['date']) . '"></label>'
        . '<label class="grow">Titre<input name="title" maxlength="120" required value="' . h($e['title']) . '"></label></div>'
        . '<label>Texte<textarea name="text" rows="5" maxlength="4000">' . h($e['text']) . '</textarea></label>'
        . '<label class="check"><input type="checkbox" name="pinned" value="1"' . (!empty($e['pinned']) ? ' checked' : '') . '> Épingler en premier</label>'
        . '<div class="row"><button class="btn">' . ($edit ? 'Enregistrer' : 'Publier') . '</button>' . ($edit ? '<a class="btn ghost" href="' . self_url(['p' => 'news']) . '">Annuler</a>' : '') . '</div>') . '</section>';
    $body .= '<section class="card"><h2>Actualités publiées</h2>';
    if (!is_array($site['news'])) {
        $st = al_static_content()['news'];
        $body .= '<p class="muted">Le site affiche ses actualités d’origine (' . count($st) . '). Publier une actualité ou les importer permet de les gérer ici.</p>' . $form('news_import', '<button class="btn ghost">Importer les actualités du site pour les modifier</button>');
    } elseif (!$site['news']) {
        $body .= '<p class="muted">Aucune actualité : la section est vide sur le site.</p>';
    } else {
        foreach ($site['news'] as $n) $body .= '<article class="item"><div><span class="date">' . h(date('d/m/Y', strtotime($n['date']))) . '</span>' . (!empty($n['pinned']) ? ' <span class="pill">Épinglée</span>' : '') . '<h3>' . h($n['title']) . '</h3><p class="clip">' . h($n['text']) . '</p></div><div class="actions">'
            . '<a class="btn ghost small" href="' . self_url(['p' => 'news', 'edit' => $n['id']]) . '">Modifier</a>' . $form('news_delete', '<input type="hidden" name="id" value="' . h($n['id']) . '"><button class="btn danger small">Supprimer</button>', $confirm('Supprimer cette actualité ?')) . '</div></article>';
    }
    if (is_array($site['news'])) $body .= $form('news_reset', '<button class="link">Revenir aux actualités d’origine du site</button>', $confirm('Revenir aux actualités d’origine ? Les actualités gérées ici ne seront plus affichées.'));
    $body .= '</section>';
    break;

case 'rules':
    $edit = null;
    if (is_array($site['rules'])) foreach ($site['rules'] as $r) if ($r['id'] === ($_GET['edit'] ?? '')) $edit = $r;
    $e = $edit ?: ['id' => '', 'title' => '', 'text' => ''];
    $body .= '<section class="card"><h2>' . ($edit ? 'Modifier la règle' : 'Ajouter une règle') . '</h2>' . $form('rule_save',
        '<input type="hidden" name="id" value="' . h($e['id']) . '"><label>Titre<input name="title" maxlength="80" required value="' . h($e['title']) . '"></label>'
        . '<label>Texte<textarea name="text" rows="3" maxlength="600">' . h($e['text']) . '</textarea></label><div class="row"><button class="btn">Enregistrer</button>'
        . ($edit ? '<a class="btn ghost" href="' . self_url(['p' => 'rules']) . '">Annuler</a>' : '') . '</div>') . '</section><section class="card"><h2>Règles affichées</h2>';
    if (!is_array($site['rules'])) {
        $st = al_static_content()['rules'];
        $body .= '<p class="muted">Le site affiche ses règles d’origine (' . count($st) . ').</p>' . $form('rules_import', '<button class="btn ghost">Importer les règles du site pour les modifier</button>');
    } else {
        foreach ($site['rules'] as $i => $r) $body .= '<article class="item"><div><span class="date">' . sprintf('%02d', $i + 1) . '</span><h3>' . h($r['title']) . '</h3><p>' . h($r['text']) . '</p></div><div class="actions">'
            . $form('rule_move', '<input type="hidden" name="id" value="' . h($r['id']) . '"><input type="hidden" name="dir" value="up"><button class="btn ghost small" aria-label="Monter"' . ($i ? '' : ' disabled') . '>↑</button>')
            . $form('rule_move', '<input type="hidden" name="id" value="' . h($r['id']) . '"><input type="hidden" name="dir" value="down"><button class="btn ghost small" aria-label="Descendre"' . ($i < count($site['rules']) - 1 ? '' : ' disabled') . '>↓</button>')
            . '<a class="btn ghost small" href="' . self_url(['p' => 'rules', 'edit' => $r['id']]) . '">Modifier</a>'
            . $form('rule_delete', '<input type="hidden" name="id" value="' . h($r['id']) . '"><button class="btn danger small">Supprimer</button>', $confirm('Supprimer cette règle ?')) . '</div></article>';
        $body .= $form('rules_reset', '<button class="link">Revenir aux règles d’origine du site</button>', $confirm('Revenir aux règles d’origine ?'));
    }
    $body .= '</section>';
    break;

case 'games':
    $g = (array)$site['games'];
    $files = al_available_files(true);   // page Jeux : toujours l'état réel des disques
    $dls = al_read('downloads');
    $fmt = function ($b) { return $b >= 1073741824 ? number_format($b / 1073741824, 1, ',', ' ') . ' Go' : number_format(max(1, $b / 1048576), 0, ',', ' ') . ' Mo'; };
    $body .= '<section class="card"><h2>État des jeux</h2><p class="muted">Change la disponibilité affichée sur le site (badge et bouton de téléchargement), ajoute une note, ou masque un jeu. « Comme sur le site » garde l’état d’origine.</p>'
        . '<p><span class="pill open">' . count(array_intersect_key($files, $catalog)) . ' / ' . count($catalog) . ' jeux trouvés sur les disques du serveur</span> <span class="muted small">Le bouton « Télécharger » n’apparaît que pour les jeux trouvés. ' . (al_has_panel() ? 'Pour relancer la recherche ou associer un fichier : <a href="/lan-admin/#jeux">panneau du serveur, partie Jeux</a>.' : 'La recherche se fait toute seule, sur tous les disques de ce PC.') . '</span></p>'
        . (al_has_panel() ? '' : '<form id="analyse" class="analyse"><p class="an-t muted">' . (is_file(al_file('jeux')) ? 'Dernière recherche : ' . fr_date(filemtime(al_file('jeux'))) . '.' : 'Aucune recherche faite pour l’instant.') . '</p><div class="an-b"><i></i></div>'
            . '<label>Dossiers en plus (facultatif, un par ligne)<textarea rows="2" placeholder="D:\\Jeux">' . h(implode("\n", (array)(al_read('analyse-reglages')['scan_folders'] ?? []))) . '</textarea></label><button class="btn small">Chercher maintenant</button></form>')
        . '<input class="search" type="search" placeholder="Filtrer les jeux…" oninput="var q=this.value.toLowerCase();document.querySelectorAll(\'.game-row\').forEach(function(r){r.hidden=r.dataset.n.indexOf(q)<0})">';
    $rows = '';
    foreach (['lan' => 'Jeux LAN', 'solo' => 'Jeux solo'] as $cat => $label) {
        $rows .= '<h3>' . $label . '</h3>';
        foreach ($catalog as $id => $c) {
            if ($c['cat'] !== $cat) continue;
            $o = $g[$id] ?? ['status' => '', 'note' => ''];
            $rows .= '<div class="game-row' . ($o['status'] !== '' || $o['note'] !== '' ? ' changed' : '') . '" data-n="' . h(al_lower($c['name'])) . '"><div class="gname"><strong>' . h($c['name']) . '</strong><small>Sur le site : ' . h($c['state'] === 'missing' ? 'Disponible' : ($ORIG[$c['state']] ?? $c['state'])) . ' · ' . (isset(al_web_games()[$id]) ? '<span class="ok-text">Se joue dans le navigateur</span>' : (isset($files[$id]) ? '<span class="ok-text">Sur le serveur (' . $fmt($files[$id]) . ')</span>' : '<span class="muted">Absent du serveur</span>')) . ' · ' . (int)($dls[$id] ?? 0) . ' téléchargement' . ((int)($dls[$id] ?? 0) > 1 ? 's' : '') . '</small></div>'
                . '<select name="games[' . h($id) . '][status]" aria-label="État de ' . h($c['name']) . '">' . opts($STATUS, $o['status']) . '</select>'
                . '<input name="games[' . h($id) . '][note]" maxlength="140" placeholder="Note (facultatif)" value="' . h($o['note']) . '" aria-label="Note pour ' . h($c['name']) . '"></div>';
        }
    }
    $body .= $form('games_save', $rows . '<div class="sticky"><button class="btn">Enregistrer les changements</button></div>') . '</section>';
    break;

case 'suggestions':
    $SST = ['' => 'En attente', 'ok' => 'Retenu', 'added' => 'Ajouté au catalogue', 'no' => 'Refusé (masqué)'];
    $list = al_suggestions($site);
    usort($list, function ($a, $b) { return [(int)$b['votes'], $b['at'] ?? 0] <=> [(int)$a['votes'], $a['at'] ?? 0]; });
    $body .= '<section class="card"><h2>Suggestions des joueurs (' . count($list) . ')</h2><p class="muted">Les joueurs proposent des jeux et votent depuis l’accueil du site, sur le réseau de la LAN (un vote par appareil). Indique ici la décision : elle s’affiche à côté de la suggestion. « Refusé » la masque du site.</p>';
    if (!$list) $body .= '<p class="muted">Aucune suggestion.</p>';
    foreach ($list as $g) {
        $body .= '<article class="item"><div><span class="pill' . ($g['status'] === 'added' ? ' done' : ($g['status'] === 'ok' ? ' open' : ($g['status'] === 'no' ? ' closed' : ''))) . '">' . h($SST[$g['status'] ?? ''] ?? '') . '</span><h3>' . h($g['jeu']) . '</h3><p class="muted">'
            . (int)$g['votes'] . ' vote' . ((int)$g['votes'] > 1 ? 's' : '') . ' · proposé par ' . h($g['pseudo'] ?: 'Anonyme') . (!empty($g['at']) ? ' le ' . date('d/m/Y', (int)$g['at']) : '') . '</p></div>'
            . '<div class="actions">' . $form('sugg_status', '<input type="hidden" name="id" value="' . h($g['id']) . '"><div class="row"><select name="status" aria-label="Décision pour ' . h($g['jeu']) . '">' . opts($SST, $g['status'] ?? '') . '</select><button class="btn ghost small">OK</button></div>')
            . $form('sugg_delete', '<input type="hidden" name="id" value="' . h($g['id']) . '"><button class="btn danger small">Supprimer</button>', $confirm('Supprimer cette suggestion ?')) . '</div></article>';
    }
    if ($list) $body .= $form('sugg_reset_votes', '<button class="link">Remettre tous les votes à zéro</button>', $confirm('Remettre tous les votes à zéro ?'));
    $body .= '</section>';
    break;

case 'chat':
    $chat = al_chat_data();
    $here = al_presence_list()['online'];
    $chn = []; foreach ($chat['channels'] as $c) $chn[$c['id']] = $c['name'];
    $opts = ''; foreach ($chn as $k => $v) $opts .= '<option value="' . h($k) . '"' . ($k === 'annonces' ? ' selected' : '') . '>' . h($v) . '</option>';
    $body .= '<section class="card"><h2>Chat de la LAN</h2><p class="muted">Le chat est accessible à tous les joueurs du réseau de la LAN : bouton « Chat » en bas à droite du site, ou page <code>chat.html</code> (fenêtre à superposer au jeu). Il n’existe pas sur le site en ligne. Les messages disparaissent tout seuls après 24 h : chaque LAN repart d’un chat vide (« Clôturer la LAN » le garde avant dans un fichier texte). Modération complète (exclusions, renommage, salons, mots filtrés, mode lent, commentaires, fichiers) : <a href="/lan-admin/#moderation">panneau du serveur</a>.</p><p>'
        . ($chat['on'] ? '<span class="pill open">Ouvert</span>' : '<span class="pill closed">Fermé</span>') . ' ' . count($here) . ' joueur' . (count($here) > 1 ? 's' : '') . ' sur le chat'
        . ($here ? ' : ' . h(implode(', ', $here)) : '') . ($chat['slow'] ? ' · mode lent ' . (int)$chat['slow'] . ' s' : '') . '</p><div class="row">'
        . $form('chat_toggle', '<input type="hidden" name="on" value="' . ($chat['on'] ? '' : '1') . '"><button class="btn ' . ($chat['on'] ? 'ghost' : '') . '">' . ($chat['on'] ? 'Fermer le chat' : 'Ouvrir le chat') . '</button>')
        . ($chat['pinned'] ? $form('chat_pin', '<input type="hidden" name="id" value="0"><button class="btn ghost">Désépingler</button>') : '')
        . ($chat['messages'] ? $form('chat_clear', '<button class="btn danger">Effacer tous les messages</button>', $confirm('Effacer tous les messages du chat ?')) : '') . '</div></section>';
    $body .= '<section class="card"><h2>Écrire en tant qu’organisation</h2>' . $form('chat_post', '<div class="row"><select name="ch" aria-label="Salon">' . $opts . '</select><input class="grow" name="text" maxlength="500" required placeholder="Ex. : Les pizzas sont arrivées !" aria-label="Message"><button class="btn">Envoyer</button></div>') . '</section>';
    $msgs = array_reverse($chat['messages']);
    $body .= '<section class="card"><h2>Derniers messages (' . count($msgs) . ')</h2>';
    if (!$msgs) $body .= '<p class="muted">Aucun message.</p>';
    foreach (array_slice($msgs, 0, 100) as $m) {
        $txt = $m['text'] !== '' ? $m['text'] : (!empty($m['inv']) ? 'Invitation : ' . $m['inv']['title'] : '');
        $body .= '<article class="item"><div><h3>' . h($m['name']) . (!empty($m['org']) ? ' <span class="pill open">Organisation</span>' : '') . ((int)$chat['pinned'] === (int)$m['id'] ? ' <span class="pill">Épinglé</span>' : '') . ' <span class="muted small">' . h($chn[$m['ch']] ?? $m['ch']) . ' · ' . date('d/m H:i', (int)$m['at']) . '</span></h3><p>' . h($txt) . '</p></div><div class="actions">'
            . $form('chat_pin', '<input type="hidden" name="id" value="' . (int)$m['id'] . '"><button class="btn ghost small">Épingler</button>')
            . $form('chat_delete', '<input type="hidden" name="id" value="' . (int)$m['id'] . '"><button class="btn ghost small">Supprimer</button>')
            . (empty($m['org']) && !empty($m['dev']) ? $form('chat_mute', '<input type="hidden" name="dev" value="' . h($m['dev']) . '"><input type="hidden" name="minutes" value="15"><button class="btn danger small">Sourdine 15 min</button>', $confirm('Empêcher ' . $m['name'] . ' d’écrire pendant 15 minutes ?')) : '')
            . '</div></article>';
    }
    $body .= '</section>';
    break;

case 'tournaments':
    $edit = null;
    foreach ($site['tournaments'] as $t) if ($t['id'] === ($_GET['edit'] ?? '')) $edit = $t;
    $e = $edit ?: ['id' => '', 'name' => '', 'game' => '', 'game_name' => '', 'date' => '', 'format' => '', 'description' => '', 'max' => 0, 'status' => 'open', 'hidden' => false, 'players' => [], 'winner' => ''];
    $gopts = ['' => '— Autre jeu (préciser) —'];
    foreach ($catalog as $id => $c) if ($c['cat'] === 'lan') $gopts[$id] = $c['name'];
    // liste triée : en cours, inscriptions ouvertes, fermées, terminés
    $rankT = ['running' => 0, 'open' => 1, 'closed' => 2, 'done' => 3];
    $sorted = $site['tournaments'];
    usort($sorted, function ($a, $b) use ($rankT) { return [$rankT[$a['status']] ?? 9, $a['date'] ?: '9'] <=> [$rankT[$b['status']] ?? 9, $b['date'] ?: '9']; });
    $listHtml = '<section class="card"><h2>Tous les tournois (' . count($sorted) . ')</h2>';
    if (!$sorted) $listHtml .= '<p class="muted">Aucun tournoi. Le site affiche « Aucun tournoi en cours ».</p>';
    foreach ($sorted as $t) $listHtml .= '<article class="item' . ($edit && $t['id'] === $edit['id'] ? ' current' : '') . '"><div><span class="pill ' . h($t['status']) . '">' . h($TSTATUS[$t['status']] ?? $t['status']) . '</span>' . (!empty($t['hidden']) ? ' <span class="pill">Masqué</span>' : '') . '<h3>' . h($t['name']) . '</h3><p class="muted">'
        . h(trim(($t['game_name'] ?: '') . ($t['date'] ? ' · ' . date('d/m H:i', strtotime($t['date'])) : '') . ' · ' . count($t['players']) . ' inscrit(s)' . ($t['winner'] ? ' · 🏆 ' . $t['winner'] : ''), ' ·')) . '</p></div>'
        . '<div class="actions"><a class="btn ghost small" href="' . self_url(['p' => 'tournaments', 'edit' => $t['id']]) . '">Gérer</a></div></article>';
    $listHtml .= '</section>';
    if (!$edit) $body .= $listHtml;
    $body .= '<section class="card"><h2>' . ($edit ? 'Tournoi : ' . h($e['name']) : 'Créer un tournoi') . '</h2>' . $form('tour_save',
        '<input type="hidden" name="id" value="' . h($e['id']) . '"><label>Nom<input name="name" maxlength="80" required value="' . h($e['name']) . '" placeholder="Ex. : Coupe Worms du samedi"></label>'
        . '<div class="row"><label class="grow">Jeu<select name="game">' . opts($gopts, $e['game']) . '</select></label><label class="grow">Autre jeu<input name="game_free" maxlength="60" value="' . h($e['game'] === '' ? $e['game_name'] : '') . '"></label></div>'
        . '<div class="row"><label>Date et heure<input type="datetime-local" name="date" value="' . h($e['date']) . '"></label><label>Places (0 = illimité)<input type="number" name="max" min="0" max="512" value="' . (int)$e['max'] . '"></label>'
        . '<label class="grow">Format<input name="format" maxlength="80" value="' . h($e['format']) . '" placeholder="Ex. : 1v1, élimination directe"></label></div>'
        . '<label>Description / règlement<textarea name="description" rows="4" maxlength="1500">' . h($e['description']) . '</textarea></label>'
        . '<div class="row"><label class="grow">Statut<select name="status">' . opts($TSTATUS, $e['status']) . '</select></label><label class="check"><input type="checkbox" name="hidden" value="1"' . (!empty($e['hidden']) ? ' checked' : '') . '> Masquer sur le site</label></div>'
        . '<div class="row"><button class="btn">' . ($edit ? 'Enregistrer' : 'Créer le tournoi') . '</button>' . ($edit ? '<a class="btn ghost" href="' . self_url(['p' => 'tournaments']) . '">Fermer</a>' : '') . '</div>');
    if ($edit) {
        $body .= '</section><section class="card" id="inscrits"><h2>Inscrits (' . count($e['players']) . ($e['max'] ? ' / ' . (int)$e['max'] : '') . ')</h2>';
        $body .= $e['players'] ? '<div class="chips">' . implode('', array_map(function ($p) use ($form, $e) {
            return '<span class="chip">' . h($p['name']) . $form('tour_player_remove', '<input type="hidden" name="id" value="' . h($e['id']) . '"><input type="hidden" name="player" value="' . h($p['name']) . '"><button class="x" aria-label="Retirer ' . h($p['name']) . '">×</button>', ' class="inline"') . '</span>';
        }, $e['players'])) . '</div>' : '<p class="muted">Aucun inscrit pour l’instant. Les joueurs s’inscrivent depuis l’onglet Tournois du site.</p>';
        $body .= $form('tour_player_add', '<input type="hidden" name="id" value="' . h($e['id']) . '"><div class="row"><input class="grow" name="player" maxlength="24" placeholder="Pseudo à inscrire" required><button class="btn ghost">Inscrire</button></div>');
        // ---- arbre du tournoi ----
        $hid = '<input type="hidden" name="id" value="' . h($e['id']) . '">';
        $body .= '</section><section class="card" id="arbre"><h2>Arbre du tournoi</h2>';
        if (empty($e['bracket'])) {
            $body .= '<p class="muted">Quand les inscriptions sont finies, « Générer les matchs » tire au sort les duels parmi les inscrits (élimination directe). '
                . 'Ensuite, clique sur le gagnant de chaque match : il passe au tour suivant, et le gagnant de la finale devient le vainqueur du tournoi. Le site affiche l’arbre en direct.</p>'
                . (count($e['players']) >= 2 ? $form('tour_bracket_make', $hid . '<button class="btn">Générer les matchs (' . count($e['players']) . ' inscrits)</button>')
                    : '<p class="muted small">Il faut au moins 2 inscrits.</p>');
        } else {
            $rounds = $e['bracket']['rounds']; $R = count($rounds);
            $inB = []; foreach ($rounds[0] as $m) { $inB[] = $m['a']; if ($m['b'] !== '') $inB[] = $m['b']; }
            $inP = array_map(function ($p) { return $p['name']; }, $e['players']);
            $diff = array_merge(array_diff($inP, $inB), array_diff($inB, $inP));
            if ($diff) $body .= '<p class="flash err">Les inscrits ont changé depuis le tirage (' . h(implode(', ', $diff)) . ') : regénère les matchs si ces joueurs doivent jouer.</p>';
            $body .= '<p class="muted small">Clique sur le nom du gagnant de chaque match : il passe au tour suivant. « Annuler » efface un résultat (les tours suivants se recalculent). Le site affiche le même arbre, mis à jour toutes les 8 s.</p>';
            // serveurs des matchs : un modèle du Panneau LAN, puis « Lancer le serveur » sur chaque match prêt
            $tpls = null; $srvErr = '';
            if (al_serveurs_port()) { $x = al_serveurs_api('/api/templates', null, 2); if ($x['ok'] && is_array($x['data'])) $tpls = $x['data']; else $srvErr = $x['error']; }
            else $srvErr = 'Le programme des serveurs de jeux n’est pas relié : ouvre le Panneau LAN.';
            $tplOk = false;
            $body .= '<div class="srv-box"><h3>Serveurs des matchs</h3>';
            if ($tpls === null) $body .= '<p class="muted small">' . h($srvErr) . '</p>';
            elseif (!$tpls) $body .= '<p class="muted small">Aucun modèle de serveur. Dans le Panneau LAN : <b>Serveurs de jeux</b> &gt; un serveur &gt; <b>Réglages</b> &gt; <b>Enregistrer comme modèle</b> (par exemple « Duel 2 joueurs »).</p>';
            else {
                $o = ['' => '— Pas de serveur automatique —'];
                $guess = '';
                foreach ($tpls as $tp) {
                    $o[$tp['id']] = $tp['name'] . ' (' . $tp['game'] . ')';
                    if ($guess === '' && $e['game_name'] !== '' && stripos(preg_replace('/[^a-z0-9]/i', '', $e['game_name']), preg_replace('/[^a-z0-9]/i', '', $tp['game'])) !== false) $guess = $tp['id'];
                }
                $cur = (string)($e['tpl'] ?? '');
                $tplOk = $cur !== '' && isset($o[$cur]);
                $body .= '<p class="muted small">Le serveur d’un match se crée et se lance en un clic (bouton <b>▶ Serveur</b> sur le match), nommé « ' . h(mb_substr($e['name'], 0, 24)) . ' · Demi-finale : A contre B ». Il s’arrête et disparaît quand tu désignes le gagnant.</p>'
                    . $form('tour_tpl', $hid . '<div class="row"><select name="tpl" class="grow" aria-label="Modèle de serveur des matchs">' . opts($o, $tplOk ? $cur : $guess) . '</select><button class="btn ghost">' . ($tplOk ? 'Changer' : 'Utiliser ce modèle') . '</button></div>');
            }
            $body .= '</div>';
            // scores lus sur les serveurs des matchs (fin de partie annoncée par Teeworlds, sinon scores du moment)
            $scores = [];
            if ($tpls !== null) { $x = al_serveurs_api('/api/local/match/results?prefix=' . rawurlencode(al_match_tag($e['id'])), null, 2); if ($x['ok'] && is_array($x['data'])) $scores = $x['data']; }
            $body .= bracket_admin($e, $form, $tplOk, $scores);
            // un match se joue : l'arbre se met à jour tout seul (jamais pendant ou après une saisie non envoyée)
            if (array_filter($rounds, function ($col) { foreach ($col as $m) if (!empty($m['srv']) && $m['w'] === '') return true; return false; }))
                $body .= '<script>(function(){var d=false;document.addEventListener("input",function(){d=true});document.addEventListener("submit",function(){d=true});setInterval(function(){var a=document.activeElement;if(!d&&!document.hidden&&!(a&&/INPUT|SELECT|TEXTAREA/.test(a.tagName))&&!document.querySelector("dialog[open]"))location.reload()},10000)})()</script>';
            $body .= '<div class="row">' . $form('tour_bracket_make', $hid . '<button class="btn ghost small">Refaire le tirage</button>', $confirm('Refaire le tirage au sort ? Tous les résultats de l’arbre seront effacés.'))
                . $form('tour_bracket_reset', $hid . '<button class="btn ghost small danger">Supprimer l’arbre</button>', $confirm('Supprimer l’arbre de ce tournoi ? Les inscriptions sont gardées.')) . '</div>';
        }
        $wopts = ['' => '— Pas encore de vainqueur —'];
        foreach ($e['players'] as $p) $wopts[$p['name']] = $p['name'];
        $body .= '</section><section class="card"><h2>Vainqueur</h2>' . (!empty($e['bracket']) ? '<p class="muted small">Rempli automatiquement par la finale de l’arbre ; tu peux aussi le choisir à la main.</p>' : '') . $form('tour_winner', '<input type="hidden" name="id" value="' . h($e['id']) . '"><div class="row"><select class="grow" name="player">' . opts($wopts, $e['winner']) . '</select><button class="btn ghost">Valider</button></div>');
        $body .= '</section><section class="card danger-zone"><h2>Supprimer le tournoi</h2><p class="muted">Efface le tournoi, ses inscriptions et son arbre. Le bilan d’une LAN déjà clôturée n’est pas touché.</p>' . $form('tour_delete', '<input type="hidden" name="id" value="' . h($e['id']) . '"><button class="btn danger">Supprimer ce tournoi</button>', $confirm('Supprimer définitivement ce tournoi et ses inscriptions ?'));
    }
    $body .= '</section>';
    if ($edit) $body .= $listHtml;
    break;

case 'vote':
    $sess = $vote['session'];
    $body .= '<section class="card"><h2>Joueurs connectés (' . count($online) . ')</h2>';
    $body .= $online ? '<div class="chips">' . implode('', array_map(function ($n) use ($form, $confirm) {
        return '<span class="chip">' . h($n) . $form('vote_kick', '<input type="hidden" name="player" value="' . h($n) . '"><button class="x" aria-label="Retirer ' . h($n) . '">×</button>', ' class="inline"' . $confirm('Retirer ' . $n . ' ?')) . '</span>';
    }, $online)) . '</div>' : '<p class="muted">Personne n’est connecté à l’onglet Vote.</p>';
    $body .= '<p class="muted small">Un joueur est « connecté » tant que l’onglet Vote est ouvert sur son appareil (signe de vie toutes les 10 s).</p></section>';
    $body .= '<section class="card"><h2>Vote</h2>';
    if (!$sess) $body .= '<p class="muted">Aucun vote. Les votes se lancent depuis l’onglet Vote du site.</p>';
    else {
        $count = array_count_values(array_values((array)$sess['votes']));
        $total = array_sum($count);
        $body .= '<p>' . ($sess['status'] === 'open' ? '<span class="pill open">En cours</span>' : '<span class="pill done">Terminé</span>') . ' Lancé par ' . h($sess['by'] ?? '?') . ' — ' . $total . ' vote(s).</p><div class="bars">';
        foreach ($sess['games'] as $gid) {
            $c = $count[$gid] ?? 0; $pct = $total ? round($c * 100 / $total) : 0;
            $body .= '<div class="bar' . (($sess['winner'] ?? '') === $gid ? ' win' : '') . '"><span>' . h($gname($gid)) . '</span><i style="width:' . $pct . '%"></i><b>' . $c . '</b></div>';
        }
        $body .= '</div><div class="row">' . ($sess['status'] === 'open' ? $form('vote_close', '<button class="btn">Clore et désigner le gagnant</button>') : '')
            . $form('vote_cancel', '<button class="btn ghost">' . ($sess['status'] === 'open' ? 'Annuler le vote' : 'Effacer le résultat') . '</button>', $confirm('Effacer ce vote ?')) . '</div>';
    }
    if ($vote['draw']) $body .= '<h3>Dernier tirage</h3><p>' . h($gname($vote['draw']['game'])) . ' <span class="muted">(par ' . h($vote['draw']['by']) . ', ' . date('H:i', $vote['draw']['at']) . ')</span></p>' . $form('vote_draw_clear', '<button class="link">Effacer le tirage</button>');
    $body .= '</section><section class="card"><h2>Options</h2>' . $form('settings',
        hidden_settings($site['settings'], ['vote_admin_only']) . '<label class="check"><input type="checkbox" name="vote_admin_only" value="1"' . ($site['settings']['vote_admin_only'] ? ' checked' : '') . '> Seul l’organisateur (connecté au panneau sur cet appareil) peut lancer, clore ou annuler un vote et faire un tirage</label><button class="btn ghost">Enregistrer</button>')
        . $form('vote_wipe', '<button class="btn danger">Tout remettre à zéro (joueurs, vote, tirage)</button>', $confirm('Remettre à zéro les joueurs, le vote et le tirage ?')) . '</section>';
    break;

case 'lans':
    $lans = (array)($site['lans'] ?? []);
    $since = max(time() - 48 * 3600, (int)($lans[0]['at'] ?? 0));
    $nb = 0; foreach ((array)(al_pseudos()['users'] ?? []) as $u) if (($u['name'] ?? '') !== '' && (int)($u['seen'] ?? 0) >= $since) $nb++;
    $chatNb = 0; foreach ((array)(al_chat_data()['messages'] ?? []) as $m) if (empty($m['sys'])) $chatNb++;
    $tw = count(array_filter($site['tournaments'], function ($t) use ($lans) { $ids = []; foreach ($lans as $l) $ids = array_merge($ids, (array)($l['tids'] ?? [])); return ($t['winner'] ?? '') !== '' && !in_array($t['id'], $ids, true); }));
    $body .= '<section class="card" id="cloturer"><h2>Clôturer la LAN</h2><p class="muted">À faire à la fin de la soirée : le bilan est ajouté à l’onglet « Nos LAN » du site. '
        . 'Pour l’instant : <b>' . $nb . '</b> joueur' . ($nb > 1 ? 's' : '') . ' venu' . ($nb > 1 ? 's' : '') . ' depuis ' . ($lans ? 'la dernière clôture' : '48 h') . ', <b>' . $tw . '</b> tournoi' . ($tw > 1 ? 's' : '') . ' avec un vainqueur, le résultat du dernier vote et le nombre de messages du chat. Seul le chat peut être vidé (case ci-dessous), une fois gardé dans un fichier texte.</p>'
        . $form('lan_close', '<div class="row"><label class="grow">Titre<input name="title" maxlength="80" placeholder="LAN du ' . date('d/m/Y') . '"></label></div>'
        . '<label>Petit mot (facultatif)<textarea name="note" rows="2" maxlength="600" placeholder="Ex. : 18 joueurs, ambiance au top, pizza à 21 h !"></textarea></label>'
        . '<label class="check"><input type="checkbox" name="chat_keep" value="1" checked> Garder le chat de la soirée (' . $chatNb . ' message' . ($chatNb > 1 ? 's' : '') . ') dans un fichier texte, puis vider le chat pour la prochaine LAN</label>'
        . '<button class="btn">Clôturer la LAN</button>', $confirm('Clôturer la LAN et ajouter son bilan à l’onglet Nos LAN ?')) . '</section>';
    $body .= '<section class="card"><h2>LAN passées (' . count($lans) . ')</h2>';
    if (!$lans) $body .= '<p class="muted">Aucune pour l’instant : l’onglet Nos LAN du site affiche son message d’attente.</p>';
    foreach ($lans as $l) {
        $w = implode(' · ', array_map(function ($t) { return '🏆 ' . h($t['name']) . ' : ' . h($t['winner']); }, (array)($l['tournaments'] ?? [])));
        $body .= '<article class="item"><div style="flex:1;min-width:0"><span class="date">' . h(date('d/m/Y', strtotime($l['date']))) . '</span><h3>' . h($l['title']) . '</h3><p class="muted">'
            . count((array)$l['players']) . ' joueur' . (count((array)$l['players']) > 1 ? 's' : '') . ($w !== '' ? ' · ' . $w : '') . (!empty($l['vote']) ? ' · 🗳 ' . h($l['vote']['game']) : '') . ' · ' . (int)($l['messages'] ?? 0) . ' message' . (($l['messages'] ?? 0) > 1 ? 's' : '')
            . (!empty($l['chatlog']) && is_file(al_file('chat-archive-' . $l['id'])) ? ' · <a class="link" href="' . self_url(['chatlog' => $l['id']]) . '">Télécharger le chat (' . (int)$l['chatlog'] . ' message' . ($l['chatlog'] > 1 ? 's' : '') . ', .txt)</a>' : '') . '</p>'
            . '<details><summary class="link">Modifier</summary>' . $form('lan_save', '<input type="hidden" name="id" value="' . h($l['id']) . '"><div class="row"><label class="grow">Titre<input name="title" maxlength="80" value="' . h($l['title']) . '"></label><label>Date<input type="date" name="date" value="' . h($l['date']) . '"></label></div>'
            . '<label>Petit mot<textarea name="note" rows="2" maxlength="600">' . h($l['note'] ?? '') . '</textarea></label><button class="btn ghost">Enregistrer</button>') . '</details></div><div class="actions">'
            . $form('lan_delete', '<input type="hidden" name="id" value="' . h($l['id']) . '"><button class="btn ghost small danger">Retirer</button>', $confirm('Retirer « ' . $l['title'] . ' » de l’onglet Nos LAN ?')) . '</div></article>';
    }
    $body .= '</section>';
    break;

case 'players':
    $p = al_pseudos(); $now = time(); $rows = [];
    $on = array_flip(array_map('mb_strtolower', $online));
    foreach ($p['users'] as $dev => $u) if (($u['name'] ?? '') !== '') $rows[] = $u + ['dev' => $dev];
    usort($rows, function ($a, $b) { return ($b['seen'] ?? 0) <=> ($a['seen'] ?? 0); });
    $prot = count(array_filter($rows, function ($u) { return !empty($u['pin']); }));
    $body .= '<div class="stats"><div class="stat"><b>' . count($rows) . '</b><span>pseudo' . (count($rows) > 1 ? 's' : '') . '</span></div><div class="stat"><b>' . $prot . '</b><span>protégé' . ($prot > 1 ? 's' : '') . ' par un code</span></div><div class="stat"><b>' . (count($rows) - $prot) . '</b><span>sans code</span></div></div>';
    $body .= '<section class="card"><h2>Comment ça marche</h2><p class="muted">Chaque joueur choisit un pseudo et un <b>code secret</b>. Personne d’autre ne peut prendre ce pseudo, ni un pseudo qui lui ressemble (B0b, Bob, BOB…). '
        . 'Sur un autre appareil, le joueur le récupère avec « Récupérer mon pseudo » et son code ; 5 codes faux bloquent 15 minutes. Un pseudo sans code et inutilisé depuis 30 jours est libéré ; un pseudo protégé est gardé pour toujours. Le registre est commun à tous les sites et conservé sur le serveur, hors du dossier web (dossier <code>annoeulan-donnees</code> à côté de <code>www</code>), même si un site est réinstallé. '
        . 'Pour sanctionner (sourdine, exclusion) ou renommer : panneau du serveur, partie Modération.</p></section>';
    $body .= '<section class="card"><h2>Pseudos (' . count($rows) . ')</h2>';
    if (!$rows) $body .= '<p class="muted">Aucun pseudo pour l’instant.</p>';
    else {
        $body .= '<div class="row pl-tools"><input type="search" id="pl-q" placeholder="Rechercher un pseudo ou une adresse…" aria-label="Rechercher un pseudo ou une adresse" class="grow">'
            . '<select id="pl-f" aria-label="Filtrer"><option value="">Tous</option><option value="on">En ligne</option><option value="nocode">Sans code</option><option value="code">Protégés par un code</option></select>'
            . '<select id="pl-s" aria-label="Trier"><option value="seen">Dernière visite (récent)</option><option value="name">Pseudo (A → Z)</option><option value="since">Arrivée (récent)</option></select></div><p class="muted small" id="pl-n" aria-live="polite"></p>';
        $body .= '<div class="table"><table id="pl-t"><thead><tr><th>Pseudo</th><th>Protection</th><th>Dernière visite</th><th>Adresse</th><th></th></tr></thead><tbody>';
        foreach ($rows as $u) {
            $isOn = isset($on[mb_strtolower($u['name'])]);
            $body .= '<tr data-n="' . h(mb_strtolower($u['name'] . ' ' . ($u['ip'] ?? ''))) . '" data-name="' . h(mb_strtolower($u['name'])) . '" data-seen="' . (int)($u['seen'] ?? 0) . '" data-since="' . (int)($u['at'] ?? 0) . '" data-code="' . (!empty($u['pin']) ? 1 : 0) . '" data-on="' . ($isOn ? 1 : 0) . '"><td><b>' . h($u['name']) . '</b>' . (isset($on[mb_strtolower($u['name'])]) ? ' <span class="pill open">en ligne</span>' : '') . '</td>'
                . '<td>' . (!empty($u['pin']) ? '🔒 code secret' : '<span class="muted">sans code</span>') . '</td>'
                . '<td>' . (!empty($u['seen']) ? fr_date((int)$u['seen']) : '—') . '</td><td><code>' . h($u['ip'] ?? '') . '</code></td><td class="actions">'
                . (!empty($u['pin']) ? $form('player_code_reset', '<input type="hidden" name="dev" value="' . h($u['dev']) . '"><button class="btn ghost small">Réinitialiser le code</button>', $confirm('Réinitialiser le code secret de « ' . $u['name'] . ' » ? Il gardera son pseudo et choisira un nouveau code.')) : '')
                . $form('player_unname', '<input type="hidden" name="dev" value="' . h($u['dev']) . '"><button class="btn ghost small danger">Retirer le pseudo</button>', $confirm('Retirer le pseudo « ' . $u['name'] . ' » ? Le joueur devra en choisir un autre.'))
                . '</td></tr>';
        }
        $body .= '</tbody></table></div>';
        // recherche, filtre et tri sans recharger la page (rien ne part sur le réseau)
        $body .= '<script>(function(){var q=document.getElementById("pl-q"),f=document.getElementById("pl-f"),s=document.getElementById("pl-s"),tb=document.querySelector("#pl-t tbody"),n=document.getElementById("pl-n"),rows=[].slice.call(tb.rows);'
            . 'function run(){var t=q.value.trim().toLowerCase(),k=f.value,v=0;rows.sort(function(a,b){var x=s.value;return x==="name"?a.dataset.name.localeCompare(b.dataset.name,"fr"):(+b.dataset[x])-(+a.dataset[x]);});'
            . 'rows.forEach(function(r){var ok=(!t||r.dataset.n.indexOf(t)>=0)&&(!k||(k==="on"&&r.dataset.on==="1")||(k==="code"&&r.dataset.code==="1")||(k==="nocode"&&r.dataset.code==="0"));r.hidden=!ok;if(ok)v++;tb.appendChild(r);});'
            . 'n.textContent=v+" pseudo"+(v>1?"s":"")+" affiché"+(v>1?"s":"")+" sur "+rows.length+".";}'
            . 'q.addEventListener("input",run);f.addEventListener("change",run);s.addEventListener("change",run);run();})();</script>';
    }
    $body .= '</section>';
    break;

case 'settings':
    $s = $site['settings'];
    $body .= '<section class="card"><h2>Réglages du site</h2>' . $form('settings',
        '<label>Nom de la LAN (facultatif)<input name="lan_name" maxlength="80" value="' . h($s['lan_name']) . '" placeholder="Ex. : Annoeu’LAN #12"></label>'
        . '<div class="row"><label class="grow">Date de la prochaine LAN<input type="date" name="next_lan" value="' . h($s['next_lan']) . '"></label>'
        . '<label class="grow">Adresse du serveur affichée<input name="server_ip" maxlength="100" value="' . h($s['server_ip']) . '" placeholder="Automatique : ' . h(al_server_addr()) . '"></label></div>'
        . '<p class="muted small">Laisse vide : l’adresse est détectée toute seule, même si le DHCP en donne une autre au serveur (actuellement <b>' . h(al_server_addr()) . '</b>)'
        . ($s['server_ip'] !== '' && al_server_addr($s['server_ip']) !== $s['server_ip'] ? ' ; l’adresse saisie n’est plus celle de ce PC : elle est ignorée' : '') . '.</p>'
        . '<label>Téléchargements de jeux en même temps<input type="number" name="dl_slots" min="0" max="20" value="' . (int)$s['dl_slots'] . '" style="max-width:120px"></label>'
        . '<p class="muted small">Au-delà, les joueurs attendent leur tour dans une file (« tu es 2e ») et leur téléchargement part tout seul : le switch ne sature pas. 0 : sans limite. '
        . (function () { $q = al_dl_state(); return 'En ce moment : <b>' . $q['busy'] . '</b> en cours, <b>' . $q['waiting'] . '</b> en attente.'; })() . '</p>'
        . '<input type="hidden" name="vote_admin_only" value="' . ($s['vote_admin_only'] ? '1' : '') . '"><button class="btn">Enregistrer</button>') . '</section>';
    $body .= '<section class="card"><h2>Code administrateur</h2>' . $form('code_change',
        '<label>Code actuel<input type="password" name="old" required autocomplete="current-password"></label><div class="row"><label class="grow">Nouveau code<input type="password" name="new" minlength="6" required autocomplete="new-password"></label>'
        . '<label class="grow">Confirmer<input type="password" name="confirm" minlength="6" required autocomplete="new-password"></label></div><button class="btn ghost">Changer le code</button>') . '</section>';
    $body .= '<section class="card"><h2>Sauvegarde</h2><p class="muted">Exporte tout le contenu géré ici (annonce, actualités, tournois, jeux, règles, réglages) dans un fichier, pour le garder ou le restaurer.</p><div class="row"><a class="btn ghost" href="' . self_url(['export' => 1]) . '">Télécharger une sauvegarde</a></div>'
        . $form('import', '<div class="row"><input type="file" name="backup" accept=".json,application/json" required><button class="btn ghost">Restaurer</button></div>', ' enctype="multipart/form-data"' . $confirm('Remplacer le contenu actuel par cette sauvegarde ?')) . '</section>';
    $body .= '<section class="card" id="journal"><h2>Journal</h2>' . log_table(al_read('admin-log')) . $form('log_clear', '<button class="link">Vider le journal</button>', $confirm('Vider le journal ?')) . '</section>';
    break;
}

$nav = '';
foreach ($GROUPS as $g => $keys) {
    $nav .= '<span class="tabs-g">' . h($g) . '</span>';
    foreach ($keys as $k) $nav .= '<a href="' . self_url(['p' => $k]) . '"' . ($k === $page ? ' class="on" aria-current="page"' : '') . '>' . h($NAV[$k]) . '</a>';
}
page_shell($NAV[$page], '<header class="top"><a class="brand" href="' . self_url() . '">ANNOEU<span>\'LAN</span> <em>admin</em></a><div class="top-r"><a class="btn ghost small" href="index.html" target="_blank">Voir le site</a>'
    . $form('logout', '<button class="btn ghost small">Déconnexion</button>') . '</div></header><nav class="tabs">' . $nav . '</nav><main class="wrap"><h1>' . h($NAV[$page]) . '</h1><p class="lead">' . h($DESC[$page]) . '</p>' . flash() . $body . '</main>' . (al_has_panel() ? '' : '<script src="js/admin-analyse.js?v=d762d749"></script>'));

/* ---------- gabarit ---------- */
/** Arbre du tournoi dans l'administration : même rendu que le site (css/bracket.css), un clic sur un joueur le désigne gagnant. */
/** Score proposé pour un match d'après les scores lus sur son serveur : ['sa','sb','final'] ou ['names'] si les pseudos ne collent pas. */
function bracket_guess(array $m, $res) {
    $sc = $res['final'] ?? ($res['live'] ?? null);
    if (!$sc || empty($sc['players'])) return null;
    $norm = function ($n) { return preg_replace('/[^\p{L}\p{N}]+/u', '', al_lower(trim((string)$n))); };
    $find = function ($who) use ($sc, $norm) {
        $w = $norm($who); if ($w === '') return null;
        foreach ($sc['players'] as $p) if ($norm($p['name']) === $w) return $p;
        foreach ($sc['players'] as $p) { $n = $norm($p['name']); if ($n !== '' && (strpos($n, $w) !== false || strpos($w, $n) !== false)) return $p; }
        return null;
    };
    $pa = $find($m['a']); $pb = $find($m['b']);
    $final = isset($res['final']) && $sc === $res['final'];
    if (!$pa || !$pb || $pa === $pb) return ['names' => array_map(function ($p) { return (string)$p['name']; }, $sc['players']), 'final' => $final];
    if (!empty($sc['teams']) && in_array($pa['team'], [0, 1], true) && in_array($pb['team'], [0, 1], true) && $pa['team'] !== $pb['team'])
        return ['sa' => (int)($pa['team'] ? $sc['blue'] : $sc['red']), 'sb' => (int)($pb['team'] ? $sc['blue'] : $sc['red']), 'final' => $final];
    return ['sa' => (int)$pa['score'], 'sb' => (int)$pb['score'], 'final' => $final];
}
function bracket_admin(array $t, callable $form, $srvOn = false, array $scores = []) {
    $rounds = $t['bracket']['rounds']; $R = count($rounds); $M0 = count($rounds[0]);
    $hid = '<input type="hidden" name="id" value="' . h($t['id']) . '">';
    $hue = function ($n) { $x = 0; $n = mb_strtolower($n); foreach (preg_split('//u', $n, -1, PREG_SPLIT_NO_EMPTY) as $c) $x = ($x * 31 + mb_ord($c)) % 360; return $x; };
    $av = function ($n) use ($hue) { return '<i class="tb-av" style="--h:' . $hue($n) . '" aria-hidden="true">' . h(mb_strtoupper(mb_substr($n, 0, 1))) . '</i>'; };
    $num = 0; $nums = []; $next = null; $played = 0; $total = 0;
    foreach ($rounds as $r => $col) foreach ($col as $i => $m) {
        if (!empty($m['bye'])) continue;
        $nums[$r][$i] = ++$num; $total++;
        if ($m['w'] !== '') $played++; elseif ($m['a'] !== '' && $m['b'] !== '' && !$next) $next = [$r, $i];
    }
    $champ = (string)($rounds[$R - 1][0]['w'] ?? '');
    $h = '';
    foreach ($rounds as $r => $col) {
        $span = 2 ** $r; $real = count(array_filter($col, function ($m) { return empty($m['bye']); }));
        $h .= '<div class="tb-rh" style="grid-column:' . ($r + 1) . '">' . h(al_bracket_round_name($r, $R)) . '<small>' . $real . ' match' . ($real > 1 ? 's' : '') . '</small></div>';
        foreach ($col as $i => $m) {
            $bye = !empty($m['bye']);
            $st = $bye ? 'bye' : ($m['w'] !== '' ? 'done' : ($m['a'] !== '' && $m['b'] !== '' ? 'ready' : 'wait'));
            $isNext = $next === [$r, $i];
            $pos = '<input type="hidden" name="r" value="' . $r . '"><input type="hidden" name="i" value="' . $i . '">';
            $head = '<div class="tb-mh"><span>' . ($bye ? 'Exempté' : 'Match ' . $nums[$r][$i]) . '</span>'
                . ($st === 'done' ? $form('tour_bracket_win', $hid . $pos . '<input type="hidden" name="w" value=""><button class="tb-undo" title="Effacer ce résultat">Annuler</button>', ' class="tb-f"')
                    : '<em>' . ($isNext ? 'Prochain match' : ($st === 'ready' ? 'À jouer' : ($st === 'wait' ? 'En attente' : 'Qualifié d’office'))) . '</em>') . '</div>';
            if ($bye) {
                $h .= '<div class="tb-cell ' . ($i % 2 ? 'odd' : 'even') . ($r ? ' in' : '') . ($r === $R - 1 ? ' final' : '') . ' won fed" style="grid-column:' . ($r + 1) . ';grid-row:' . (2 + $i * $span) . ' / span ' . $span . '">'
                    . '<div class="tb-match bye" title="Pas d’adversaire au premier tour : qualifié d’office"><div class="tb-slot win">' . $av((string)$m['a']) . '<span class="tb-n">' . h($m['a']) . '</span><small class="tb-bye">exempté</small></div></div></div>';
                continue;
            }
            $slots = '';
            foreach (['a', 'b'] as $sd) {
                $n = (string)$m[$sd];
                if ($bye && $sd === 'b') { $slots .= '<div class="tb-slot bye"><i class="tb-av" aria-hidden="true">–</i><span class="tb-n">Pas d’adversaire</span></div>'; continue; }
                if ($n === '') { $slots .= '<div class="tb-slot tbd"><i class="tb-av" aria-hidden="true">?</i><span class="tb-n">À déterminer</span></div>'; continue; }
                if ($st === 'ready') { $slots .= $form('tour_bracket_win', $hid . $pos . '<input type="hidden" name="w" value="' . $sd . '"><button class="tb-slot pick" title="' . h($n) . ' gagne ce match">' . $av($n) . '<span class="tb-n">' . h($n) . '</span></button>', ' class="tb-f"'); continue; }
                $cls = $bye ? ' win' : ($m['w'] === '' ? '' : ($m['w'] === $n ? ' win' : ' lose'));
                $sc = isset($m['sa'], $m['sb']) ? (string)(int)$m['s' . $sd] : '';
                $slots .= '<div class="tb-slot' . $cls . '">' . $av($n) . '<span class="tb-n">' . h($n) . '</span>' . ($sc !== '' ? '<b class="tb-res sc">' . $sc . '</b>' : (!$bye && $cls === ' win' ? '<b class="tb-res">V</b>' : ($cls === ' lose' ? '<b class="tb-res">D</b>' : ''))) . '</div>';
            }
            // score (facultatif) : saisi ici, il désigne aussi le gagnant
            if ($st === 'ready' || $st === 'done') {
                $v = function ($k) use ($m) { return isset($m['sa'], $m['sb']) ? (string)(int)$m[$k] : ''; };
                $slots .= $form('tour_bracket_score', $hid . $pos
                    . '<input type="number" name="sa" min="0" max="9999" inputmode="numeric" value="' . $v('sa') . '" aria-label="Score de ' . h($m['a']) . '" placeholder="–">'
                    . '<span aria-hidden="true">-</span>'
                    . '<input type="number" name="sb" min="0" max="9999" inputmode="numeric" value="' . $v('sb') . '" aria-label="Score de ' . h($m['b']) . '" placeholder="–">'
                    . '<button title="' . ($st === 'ready' ? 'Le plus haut score gagne le match' : 'Enregistrer le score (deux cases vides : score effacé)') . '">' . ($st === 'ready' ? 'Valider' : 'Score') . '</button>', ' class="tb-score"');
            }
            // serveur du match : adresse s'il tourne, sinon bouton pour le lancer
            if ($st === 'ready' && !empty($m['srv'])) $slots .= '<div class="tb-srv">Serveur : <b>' . h($m['srv']) . '</b>' . ($srvOn ? $form('tour_match_srv', $hid . $pos . '<button title="Relancer le serveur de ce match" aria-label="Relancer le serveur de ce match">↻</button>', ' class="tb-f"') : '') . '</div>';
            elseif ($st === 'ready' && $srvOn) $slots .= $form('tour_match_srv', $hid . $pos . '<button class="tb-go" title="Créer et lancer le serveur de ce match">▶ Serveur</button>', ' class="tb-f tb-srv"');
            if ($st === 'ready' && !empty($m['srv']) && ($g = bracket_guess($m, $scores[al_match_tag($t['id'], $r, $i)] ?? null))) {
                if (isset($g['names'])) $slots .= '<div class="tb-auto">' . ($g['final'] ? 'Partie finie' : 'En jeu') . ' : ' . h(implode(', ', array_slice($g['names'], 0, 6))) . '<small>Pseudos différents de l’arbre : saisis le score.</small></div>';
                elseif (!$g['final']) $slots .= '<div class="tb-auto">En cours : <b>' . $g['sa'] . ' – ' . $g['sb'] . '</b></div>';
                elseif ($g['sa'] === $g['sb']) $slots .= '<div class="tb-auto fin">Fin : <b>' . $g['sa'] . ' – ' . $g['sb'] . '</b><small>Égalité : clique sur le gagnant.</small></div>';
                else $slots .= $form('tour_bracket_score', $hid . $pos . '<input type="hidden" name="sa" value="' . $g['sa'] . '"><input type="hidden" name="sb" value="' . $g['sb'] . '">'
                    . '<span>Fin de partie : <b>' . $g['sa'] . ' – ' . $g['sb'] . '</b></span><button title="' . h(($g['sa'] > $g['sb'] ? $m['a'] : $m['b']) . ' gagne ce match') . '">Valider</button>', ' class="tb-auto fin"');
            }
            $h .= '<div class="tb-cell ' . ($i % 2 ? 'odd' : 'even') . ($r ? ' in' : '') . ($r === $R - 1 ? ' final' : '') . ($m['w'] !== '' ? ' won' : '') . (($m['a'] !== '' && $m['b'] !== '') || $bye ? ' fed' : '')
                . '" style="grid-column:' . ($r + 1) . ';grid-row:' . (2 + $i * $span) . ' / span ' . $span . '"><div class="tb-match ' . $st . ($isNext ? ' next' : '') . '">' . $head . $slots . '</div></div>';
        }
    }
    $trophy = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 21h8M12 17v4M7 4h10v5a5 5 0 0 1-10 0V4z"/><path d="M17 5h3v2a4 4 0 0 1-4 4M7 5H4v2a4 4 0 0 0 4 4"/></svg>';
    $h .= '<div class="tb-rh" style="grid-column:' . ($R + 1) . '">Vainqueur<small>&nbsp;</small></div><div class="tb-cell champ" style="grid-column:' . ($R + 1) . ';grid-row:2 / span ' . $M0 . '"><div class="tb-champ' . ($champ !== '' ? ' on' : '') . '">' . $trophy
        . ($champ !== '' ? $av($champ) . '<strong>' . h($champ) . '</strong><span>Champion du tournoi</span>' : '<strong>?</strong><span>Finale à venir</span>') . '</div></div>';
    return '<div class="tb tb-admin"><p class="muted small"><b>' . $played . '</b> / ' . $total . ' matchs joués' . ($next ? ' · prochain : <b>' . h($rounds[$next[0]][$next[1]]['a']) . '</b> contre <b>' . h($rounds[$next[0]][$next[1]]['b']) . '</b> (' . h(mb_strtolower(al_bracket_round_name($next[0], $R))) . ')' : '') . '</p>'
        . '<div class="tb-scroll"><div class="tb-grid" style="--cols:' . ($R + 1) . ';--rows:' . $M0 . '">' . $h . '</div></div></div>';
}
function opts($list, $sel) {
    $o = '';
    foreach ($list as $k => $v) $o .= '<option value="' . h($k) . '"' . ((string)$k === (string)$sel ? ' selected' : '') . '>' . h($v) . '</option>';
    return $o;
}
function hidden_settings($s, $except) {
    $o = '';
    foreach ($s as $k => $v) if (!in_array($k, $except, true)) $o .= '<input type="hidden" name="' . h($k) . '" value="' . h(is_bool($v) ? ($v ? '1' : '') : $v) . '">';
    return $o;
}
function log_table($log) {
    if (!$log) return '<p class="muted">Rien pour l’instant.</p>';
    $o = '<div class="log">';
    foreach ($log as $l) $o .= '<div><time>' . fr_date($l['at']) . '</time><span>' . h($l['msg']) . '</span><small>' . h($l['ip']) . '</small></div>';
    return $o . '</div>';
}
function flash() {
    if (empty($_SESSION['flash'])) return '';
    list($t, $m) = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return '<p class="flash ' . h($t) . '" role="status">' . h($m) . '</p>';
}
function page_shell($title, $content) {
    echo '<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover"><meta name="robots" content="noindex">'
        . '<meta name="theme-color" content="#0b0e14"><title>' . h($title) . ' — Administration Annoeu\'LAN</title><link rel="stylesheet" href="css/admin.css?v=005cff35"><link rel="stylesheet" href="css/admin-dev.css?v=29dfae8e"><link rel="stylesheet" href="css/bracket.css?v=c3feabc9"><script src="js/theme-dev.js?v=6e3cf69a"></script></head><body>' . $content . '</body></html>';
}
