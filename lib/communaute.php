<?php
/*
 * Annoeu'LAN — communauté : pseudos (un par appareil et par site), chat, commentaires, fichiers, modération.
 * Chargé par lib/annoeulan.php. Les données restent dans data/ (fichiers .json.php illisibles depuis le navigateur).
 *
 * Identité : chaque appareil a un jeton secret aléatoire (localStorage, propre à CE site) envoyé dans l'en-tête
 * X-AL-Device. Le serveur n'en garde qu'une empreinte (« dev ») : personne ne peut écrire sous le pseudo d'un autre.
 */

const AL_RESERVED = ['orga', 'organisation', 'organisateur', 'admin', 'administrateur', 'administration', 'annoeulan', 'annoeu',
    'systeme', 'serveur', 'server', 'moderateur', 'moderation', 'modo', 'bot', 'annoeubot', 'staff', 'root'];
const AL_CHAT_KEEP = 600;          // messages gardés (tous salons)
const AL_CHAT_MAX = 500;           // caractères par message
const AL_EDIT_SECONDS = 900;       // modification / suppression de son message pendant 15 min
const AL_UPLOAD_MAX = 104857600;   // 100 Mo par fichier
const AL_UPLOAD_TOTAL = 5368709120;// 5 Go pour tous les fichiers déposés
const AL_UPLOAD_CHUNK = 1048576;   // envoi par morceaux de 1 Mo (compatible avec les réglages PHP par défaut de WAMP)
const AL_UPLOAD_EXT = [
    'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp',
    'zip' => 'application/zip', '7z' => 'application/x-7z-compressed', 'rar' => 'application/vnd.rar',
    'txt' => 'text/plain', 'cfg' => 'text/plain', 'ini' => 'text/plain', 'log' => 'text/plain', 'json' => 'text/plain', 'xml' => 'text/plain',
    'pdf' => 'application/pdf', 'mp4' => 'video/mp4', 'webm' => 'video/webm',
    'sav' => 'application/octet-stream', 'dem' => 'application/octet-stream', 'rep' => 'application/octet-stream',
    'pk3' => 'application/octet-stream', 'wad' => 'application/octet-stream', 'map' => 'application/octet-stream', 'bsp' => 'application/octet-stream',
];

/* ---------- identité et pseudos ---------- */

function al_dev_token() {
    $t = (string)($_SERVER['HTTP_X_AL_DEVICE'] ?? ($_POST['dev'] ?? ''));
    return preg_match('/^[a-f0-9]{32}$/', $t) ? $t : '';
}
function al_dev_id($token = null) {
    $token = $token === null ? al_dev_token() : $token;
    return $token === '' ? '' : substr(hash('sha256', 'al-dev|' . $token), 0, 20);
}
/** Clé d'unicité d'un pseudo : « Mômo », « momo » et « MOMO » sont le même pseudo. */
function al_pseudo_key($name) {
    $s = al_lower((string)$name);
    $s = strtr($s, ['à' => 'a', 'â' => 'a', 'ä' => 'a', 'á' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'î' => 'i', 'ï' => 'i', 'í' => 'i',
        'ô' => 'o', 'ö' => 'o', 'ó' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ú' => 'u', 'ç' => 'c', 'ñ' => 'n', 'ÿ' => 'y']);
    return (string)preg_replace('/[^a-z0-9]+/', '', $s);
}
/** Vérifie un pseudo : renvoie [pseudo propre, message d'erreur ou '']. */
function al_pseudo_check($name) {
    $n = trim((string)preg_replace('/\s+/u', ' ', strip_tags((string)$name)));
    if (al_len($n) < 2 || al_len($n) > 20) return [$n, 'Le pseudo doit faire entre 2 et 20 caractères.'];
    if (!preg_match('/^[\p{L}\p{N} _.\'-]+$/u', $n)) return [$n, 'Pseudo : lettres, chiffres, espaces et - _ . \' uniquement.'];
    $k = al_pseudo_key($n);
    if (strlen($k) < 2) return [$n, 'Le pseudo doit contenir au moins 2 lettres ou chiffres.'];
    foreach (AL_RESERVED as $r) if ($k === $r || ($r !== 'bot' && strpos($k, $r) === 0 && strlen($r) >= 5)) return [$n, 'Ce pseudo est réservé à l’organisation.'];
    return [$n, ''];
}
function al_pseudos() { return al_read('pseudos') + ['users' => [], 'keys' => [], 'sanctions' => [], 'ips' => []]; }

/** Appareil courant : dev, pseudo, sanctions. */
function al_me($fresh = false) {
    static $me = null;
    if ($me !== null && !$fresh) return $me;
    $dev = al_dev_id();
    $p = al_pseudos();
    $u = $dev !== '' ? ($p['users'][$dev] ?? null) : null;
    $s = $dev !== '' ? ($p['sanctions'][$dev] ?? []) : [];
    $ip = al_client_ip();
    $ipBan = (int)($p['ips'][$ip]['ban_until'] ?? 0);
    $now = time();
    $me = ['dev' => $dev, 'name' => $u['name'] ?? '', 'key' => $u['key'] ?? '',
        'muted' => max(0, (int)($s['mute_until'] ?? 0) - $now) > 0 ? (int)$s['mute_until'] : 0,
        'banned' => max((int)($s['ban_until'] ?? 0), $ipBan) > $now ? max((int)($s['ban_until'] ?? 0), $ipBan) : 0,
        'reason' => (string)($s['reason'] ?? ''), 'seen' => (int)($u['seen'] ?? 0)];
    return $me;
}
/** Note la dernière visite de l'appareil (au plus une écriture par minute). */
function al_touch_me() {
    $me = al_me();
    if ($me['dev'] === '' || $me['name'] === '' || time() - $me['seen'] < 60) return;
    $dev = $me['dev']; $ip = al_client_ip();
    try { al_update('pseudos', function (&$p) use ($dev, $ip) { if (isset($p['users'][$dev])) { $p['users'][$dev]['seen'] = time(); $p['users'][$dev]['ip'] = $ip; } }); } catch (Throwable $e) {}
}
/** Message d'erreur si l'appareil ne peut pas écrire (exclu, en sourdine, sans pseudo), sinon ''. */
function al_write_block($needName = true) {
    $me = al_me();
    if ($me['dev'] === '') return 'Appareil non reconnu : recharge la page.';
    if ($me['banned']) return 'Tu as été exclu par l’organisation jusqu’à ' . date('H:i', $me['banned']) . ($me['reason'] !== '' ? ' (' . $me['reason'] . ')' : '') . '.';
    if ($me['muted']) return 'Tu es en sourdine jusqu’à ' . date('H:i', $me['muted']) . '.';
    if ($needName && $me['name'] === '') return 'Choisis d’abord ton pseudo.';
    return '';
}
/** Réserve (ou change) le pseudo de l'appareil courant. Renvoie [pseudo, erreur]. */
function al_claim($name) {
    [$n, $err] = al_pseudo_check($name);
    if ($err !== '') return [$n, $err];
    $dev = al_dev_id();
    if ($dev === '') return [$n, 'Appareil non reconnu : recharge la page.'];
    if (al_me()['banned']) return [$n, al_write_block(false)];
    $k = al_pseudo_key($n); $ip = al_client_ip();
    $r = al_update('pseudos', function (&$p) use ($dev, $n, $k, $ip) {
        $p += ['users' => [], 'keys' => [], 'sanctions' => [], 'ips' => []];
        $owner = $p['keys'][$k] ?? '';
        if ($owner !== '' && $owner !== $dev) {
            $o = $p['users'][$owner] ?? null;
            if ($o && ($o['seen'] ?? 0) > time() - 30 * 86400) return 'Ce pseudo est déjà pris par un autre appareil.';
            unset($p['users'][$owner]);                       // pseudo abandonné depuis 30 jours : libéré
        }
        $u = $p['users'][$dev] ?? ['at' => time(), 'changes' => []];
        if (($u['name'] ?? '') === $n) return '';
        $u['changes'] = array_values(array_filter((array)($u['changes'] ?? []), function ($t) { return $t > time() - 3600; }));
        if (count($u['changes']) >= 5) return 'Tu as changé de pseudo trop souvent : réessaie dans une heure.';
        if (!empty($u['key']) && ($p['keys'][$u['key']] ?? '') === $dev) unset($p['keys'][$u['key']]);
        $u['changes'][] = time();
        $u['name'] = $n; $u['key'] = $k; $u['seen'] = time(); $u['ip'] = $ip;
        $p['users'][$dev] = $u; $p['keys'][$k] = $dev;
        return '';
    });
    al_me(true);
    return [$n, $r];
}
/** Pseudo (à jour) d'un appareil, pour afficher le nom actuel partout. */
function al_name_of($dev) { return (string)(al_pseudos()['users'][$dev]['name'] ?? ''); }

/* ---------- texte : nettoyage et filtre de mots ---------- */

function al_clean_text($t, $max, $multiline = false) {
    $t = str_replace("\r", '', (string)$t);
    $t = (string)preg_replace('/[\x00-\x08\x0B-\x1F\x7F\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $t);
    $t = $multiline ? (string)preg_replace("/\n{3,}/", "\n\n", $t) : str_replace("\n", ' ', $t);
    $t = trim((string)preg_replace('/[ \t]+/u', ' ', $t));
    return al_cut($t, $max);
}
function al_filter_words($t) {
    $words = (array)(al_chat_data()['filter'] ?? []);
    foreach ($words as $w) {
        $w = trim((string)$w); if ($w === '') continue;
        $t = (string)preg_replace('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/iu', str_repeat('*', max(3, al_len($w))), $t);
    }
    return $t;
}

/* ---------- chat ---------- */

function al_chat_defaults(&$d) {
    $d += ['seq' => 0, 'rev' => 0, 'on' => true, 'slow' => 0, 'filter' => [], 'pinned' => 0, 'messages' => [], 'rate' => [],
        'channels' => [
            ['id' => 'general', 'name' => 'Général', 'desc' => 'Discussion de toute la LAN', 'org' => false],
            ['id' => 'joueurs', 'name' => 'Cherche joueurs', 'desc' => 'Monter une partie, trouver une équipe', 'org' => false],
            ['id' => 'annonces', 'name' => 'Annonces', 'desc' => 'Messages de l’organisation', 'org' => true],
        ]];
    // messages de l'ancien chat (avant les salons) : rangés dans « Général »
    foreach ($d['messages'] as &$m) {
        if (!isset($m['ch'])) { $m['ch'] = 'general'; $m['dev'] = !empty($m['org']) ? 'org' : (string)($m['by'] ?? ''); unset($m['by']); }
        $m['id'] = (int)$m['id']; $m['text'] = (string)($m['text'] ?? '');
    }
    unset($m, $d['presence'], $d['blocked']);
}
function al_chat_data($reset = false) {
    static $c = null;
    if ($reset) { $c = null; return []; }
    if ($c === null) { $c = al_read('chat'); al_chat_defaults($c); }
    return $c;
}
function al_chat_rev_file() { return al_data_dir() . '/chat.rev'; }
function al_chat_rev() { return (int)@file_get_contents(al_chat_rev_file()); }
/** Modifie le chat sous verrou ; augmente la révision que surveillent les clients. */
function al_chat_update(callable $fn) {
    $rev = 0;
    $r = al_update('chat', function (&$d) use ($fn, &$rev) {
        al_chat_defaults($d);
        $res = $fn($d);
        if ($res !== false) { $d['rev']++; }
        $rev = $d['rev'];
        return $res;
    });
    al_chat_data(true);                                     // la réponse renvoyée ensuite relit le chat à jour
    if ($r !== false) @file_put_contents(al_chat_rev_file(), (string)$rev, LOCK_EX);
    return $r;
}
function al_chat_channel($d, $id) { foreach ($d['channels'] as $c) if ($c['id'] === $id) return $c; return null; }
/** Message tel qu'envoyé aux joueurs (sans identifiants d'appareil). */
function al_chat_public($m, $dev) {
    $rx = [];
    foreach ((array)($m['rx'] ?? []) as $e => $who) $rx[] = ['e' => $e, 'n' => count($who), 'me' => isset($who[$dev]), 'who' => array_values(array_slice($who, 0, 12))];
    $o = ['id' => $m['id'], 'ch' => $m['ch'], 'name' => $m['name'], 'text' => $m['text'], 'at' => $m['at'], 'ed' => (int)($m['ed'] ?? 0),
        'org' => !empty($m['org']), 'sys' => !empty($m['sys']), 'mine' => $dev !== '' && ($m['dev'] ?? '') === $dev, 'rx' => $rx];
    if (!empty($m['re'])) $o['re'] = $m['re'];
    if (!empty($m['inv'])) {
        $j = (array)($m['inv']['joined'] ?? []);
        $o['inv'] = ['game' => $m['inv']['game'], 'title' => $m['inv']['title'], 'max' => (int)$m['inv']['max'], 'joined' => array_values($j), 'in' => isset($j[$dev])];
    }
    return $o;
}
function al_presence_data($set = null) {
    static $x = null;
    if ($set !== null) $x = $set;
    elseif ($x === null) $x = al_read('chat-presence');
    return $x;
}
function al_presence_update($dev, $name, $ch, $typing) {
    $now = time();
    $cur = al_presence_data();
    $p = $cur['p'][$dev] ?? null;
    $typ = $typing ? $now : (int)($p['t'] ?? 0);
    if ($p && $p['n'] === $name && $p['c'] === $ch && $now - $p['a'] < 15 && (!$typing || $now - (int)$p['t'] < 3)) return (int)($cur['rev'] ?? 0);
    $rev = 0;
    al_update('chat-presence', function (&$x) use ($dev, $name, $ch, $now, $typ, &$rev) {
        $x += ['rev' => 0, 'p' => []];
        $x['p'][$dev] = ['n' => $name, 'c' => $ch, 'a' => $now, 't' => $typ];
        foreach ($x['p'] as $k => $v) if ($now - $v['a'] > 600) unset($x['p'][$k]);
        $x['rev']++; $rev = $x['rev'];
        al_presence_data($x);
    });
    return $rev;
}
function al_presence_list() {
    $x = al_presence_data();
    $now = time(); $on = []; $typing = [];
    foreach ((array)($x['p'] ?? []) as $dev => $v) {
        if ($now - $v['a'] > 40 || $v['n'] === '') continue;
        $on[al_pseudo_key($v['n'])] = $v['n'];
        if ($now - (int)$v['t'] <= 5) $typing[] = ['n' => $v['n'], 'c' => $v['c']];
    }
    natcasesort($on);
    return ['rev' => (int)($x['rev'] ?? 0), 'online' => array_values($on), 'typing' => $typing];
}
/** Message de l'organisation (panneau LAN ou administration du site). */
function al_chat_org($text, $ch = 'annonces') {
    $text = al_clean_text($text, AL_CHAT_MAX, true);
    if ($text === '') return false;
    return al_chat_update(function (&$d) use ($text, $ch) {
        if (!al_chat_channel($d, $ch)) $ch = 'general';
        $d['seq']++;
        $d['messages'][] = ['id' => $d['seq'], 'ch' => $ch, 'name' => 'Organisation', 'dev' => 'org', 'text' => $text, 'at' => time(), 'org' => true];
        $d['messages'] = array_slice($d['messages'], -AL_CHAT_KEEP);
    });
}

/* ---------- fichiers : envoi d'un fichier avec reprise (Range) ---------- */

function al_send_file($path, $name, $mime, $inline) {
    $size = (int)@filesize($path);
    @set_time_limit(0);
    if (function_exists('apache_setenv')) @apache_setenv('no-gzip', '1');
    @ini_set('zlib.output_compression', '0');
    while (ob_get_level()) ob_end_clean();
    $start = 0; $end = $size - 1;
    if (isset($_SERVER['HTTP_RANGE']) && preg_match('/^bytes=(\d*)-(\d*)$/', trim($_SERVER['HTTP_RANGE']), $m) && ($m[1] !== '' || $m[2] !== '')) {
        if ($m[1] === '') $start = max(0, $size - (int)$m[2]);
        else { $start = (int)$m[1]; if ($m[2] !== '') $end = min($end, (int)$m[2]); }
        if ($start > $end || $start >= $size) { http_response_code(416); header("Content-Range: bytes */$size"); exit; }
        http_response_code(206);
        header("Content-Range: bytes $start-$end/$size");
    }
    $ascii = preg_replace('/[^A-Za-z0-9._ ()\[\]-]/', '_', $name);
    header('Content-Type: ' . $mime);
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name));
    header('Accept-Ranges: bytes');
    header('Content-Length: ' . max(0, $end - $start + 1));
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; img-src 'self'; media-src 'self'; style-src 'unsafe-inline'; sandbox");
    header('Cache-Control: private, max-age=86400');
    $fp = @fopen($path, 'rb');
    if (!$fp) exit;
    if ($start) fseek($fp, $start);
    $left = $end - $start + 1;
    while ($left > 0 && !feof($fp)) {
        $chunk = fread($fp, (int)min(1048576, $left));
        if ($chunk === false || $chunk === '') break;
        echo $chunk; flush();
        $left -= strlen($chunk);
        if (connection_aborted()) break;
    }
    fclose($fp);
    exit;
}

/* ---------- commentaires et fichiers déposés ---------- */

function al_page_id($p) { $p = (string)$p; return preg_match('/^[a-z0-9][a-z0-9._-]{0,120}$/', $p) ? $p : ''; }
function al_upload_dir() {
    $d = al_data_dir() . '/uploads';
    if (!is_dir($d)) @mkdir($d, 0775, true);
    if (!is_file("$d/.htaccess")) @file_put_contents("$d/.htaccess", "Require all denied\n");
    return $d;
}
function al_upload_path($fid) { return al_upload_dir() . '/' . $fid . '.bin'; }
function al_uploads() { return al_read('uploads'); }
/** Supprime les envois jamais rattachés à un commentaire (plus de 2 h). */
function al_uploads_gc() {
    al_update('uploads', function (&$u) {
        foreach ($u as $fid => $f) {
            if (empty($f['cid']) && ($f['at'] ?? 0) < time() - 7200) { @unlink(al_upload_path($fid)); @unlink(al_upload_path($fid) . '.part'); unset($u[$fid]); }
        }
    });
}
function al_uploads_total($u) { $n = 0; foreach ($u as $f) $n += (int)($f['size'] ?? 0); return $n; }
function al_file_public($fid, $f) {
    return ['id' => $fid, 'name' => $f['name'], 'size' => (int)$f['size'], 'ext' => $f['ext'], 'img' => !empty($f['img']), 'w' => (int)($f['w'] ?? 0), 'h' => (int)($f['h'] ?? 0)];
}
/** Supprime un commentaire (et ses réponses) avec leurs fichiers. */
function al_comment_delete($page, $cid) {
    $gone = [];
    al_update('comments-' . $page, function (&$c) use ($cid, &$gone) {
        $c += ['list' => []];
        foreach ($c['list'] as $i => $m) if ($m['id'] === $cid || ($m['re'] ?? '') === $cid) { $gone = array_merge($gone, (array)($m['files'] ?? [])); unset($c['list'][$i]); }
        $c['list'] = array_values($c['list']);
    });
    if ($gone) al_update('uploads', function (&$u) use ($gone) { foreach ($gone as $fid) { @unlink(al_upload_path($fid)); unset($u[$fid]); } });
    al_comments_index_refresh($page);
}
/** Index des commentaires récents (modération) et compteur par page. */
function al_comments_index_refresh($page) {
    $c = al_read('comments-' . $page);
    $list = (array)($c['list'] ?? []);
    al_update('comments-index', function (&$x) use ($page, $list) {
        $x += ['count' => [], 'recent' => []];
        $x['count'][$page] = count($list);
        if (!$x['count'][$page]) unset($x['count'][$page]);
        $x['recent'] = array_values(array_filter($x['recent'], function ($r) use ($page) { return $r['page'] !== $page; }));
        foreach (array_slice($list, -40) as $m) $x['recent'][] = ['page' => $page, 'id' => $m['id'], 'name' => $m['name'], 'dev' => $m['dev'], 'text' => al_cut($m['text'], 200), 'at' => $m['at'], 'files' => count((array)($m['files'] ?? []))];
        usort($x['recent'], function ($a, $b) { return $b['at'] <=> $a['at']; });
        $x['recent'] = array_slice($x['recent'], 0, 200);
    });
}

/* ---------- modération ---------- */

function al_sanction($dev, $type, $minutes, $reason = '') {
    $until = $minutes > 0 ? time() + $minutes * 60 : 0;
    al_update('pseudos', function (&$p) use ($dev, $type, $until, $reason) {
        $p += ['users' => [], 'keys' => [], 'sanctions' => [], 'ips' => []];
        $s = $p['sanctions'][$dev] ?? [];
        $s[$type === 'ban' ? 'ban_until' : 'mute_until'] = $until;
        if ($reason !== '') $s['reason'] = $reason;
        if ($type === 'ban') {                                    // l'exclusion vaut aussi pour l'adresse IP (nouvel onglet, nouveau jeton…)
            $ip = $p['users'][$dev]['ip'] ?? '';
            if ($ip !== '' && !al_is_server_local($ip)) { if ($until) $p['ips'][$ip] = ['ban_until' => $until]; else unset($p['ips'][$ip]); }
        }
        if (!(int)($s['ban_until'] ?? 0) && !(int)($s['mute_until'] ?? 0)) unset($p['sanctions'][$dev]); else $p['sanctions'][$dev] = $s;
    });
}
