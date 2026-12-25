<?php
/*
 * Annoeu'LAN — communauté : pseudos, chat, commentaires, fichiers, modération.
 * Chargé par lib/annoeulan.php. Les données du site restent dans data/ (fichiers .json.php illisibles depuis le navigateur).
 *
 * Pseudos : UN registre pour tout le serveur (al_shared_dir(), hors du dossier web), donc un pseudo est unique sur tous
 * les sites et conservé d'une LAN à l'autre. Chaque pseudo est protégé par un code secret (haché).
 * Identité : chaque appareil a un jeton secret aléatoire (localStorage, commun aux sites du serveur) envoyé dans l'en-tête
 * X-AL-Device. Le serveur n'en garde qu'une empreinte (« dev ») : personne ne peut écrire sous le pseudo d'un autre.
 */

const AL_RESERVED = ['orga', 'organisation', 'organisateur', 'admin', 'administrateur', 'administration', 'annoeulan', 'annoeu',
    'systeme', 'serveur', 'server', 'moderateur', 'moderation', 'modo', 'bot', 'annoeubot', 'staff', 'root'];
const AL_CHAT_KEEP = 600;          // messages gardés (tous salons)
const AL_CHAT_HOURS = 24;          // un message disparaît du chat après 24 h : chaque LAN repart d'un chat vide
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
/** « Squelette » d'un pseudo : les sosies visuels comptent pour le même pseudo (B0b = Bob = BOB = Bøb, rn = m, l = 1 = i…). */
function al_pseudo_skeleton($name) {
    $s = al_pseudo_key(strtr((string)$name, ['0' => 'o', '1' => 'l', '|' => 'l', '!' => 'l', '3' => 'e', '4' => 'a', '@' => 'a', '5' => 's', '$' => 's',
        '7' => 't', '8' => 'b', '9' => 'g', '€' => 'e', 'ø' => 'o', 'Ø' => 'o', 'ß' => 'ss', 'æ' => 'ae', 'œ' => 'oe']));
    $s = strtr($s, ['i' => 'l', 'rn' => 'm', 'vv' => 'w', 'cl' => 'd']);
    return (string)preg_replace('/(.)\1+/', '$1', $s);              // lettres répétées : « Booob » = « Bob »
}
/** Vérifie un pseudo : renvoie [pseudo propre, message d'erreur ou '']. */
function al_pseudo_check($name) {
    $n = trim((string)preg_replace('/\s+/u', ' ', strip_tags((string)$name)));
    if (al_len($n) < 2 || al_len($n) > 20) return [$n, 'Le pseudo doit faire entre 2 et 20 caractères.'];
    if (!preg_match('/^[\p{L}\p{N} _.\'-]+$/u', $n)) return [$n, 'Pseudo : lettres, chiffres, espaces et - _ . \' uniquement.'];
    if (preg_match('/[\p{Cyrillic}\p{Greek}]/u', $n) && preg_match('/[A-Za-z]/', $n)) return [$n, 'Pseudo : ne mélange pas les alphabets (lettres qui imitent d’autres lettres).'];
    $k = al_pseudo_key($n);
    if (strlen($k) < 2) return [$n, 'Le pseudo doit contenir au moins 2 lettres ou chiffres.'];
    $sk = al_pseudo_skeleton($n);
    foreach (AL_RESERVED as $r) { $rs = al_pseudo_skeleton($r); if ($sk === $rs || ($r !== 'bot' && strlen($rs) >= 5 && strpos($sk, $rs) === 0)) return [$n, 'Ce pseudo est réservé à l’organisation.']; }
    return [$n, ''];
}
/** Fichier du registre des pseudos (commun aux sites). Créé au premier besoin en réunissant les anciens registres des sites. */
function al_pseudos_path() {
    static $f = null;
    if ($f !== null) return $f;
    $f = al_shared_dir() . '/pseudos.json.php';
    if (!is_file($f) && $f !== AL_DATA . '/pseudos.json.php') {
        $old = array_merge([AL_DATA . '/pseudos.json.php'], glob(dirname(AL_ROOT) . '/*/data/pseudos.json.php') ?: []);
        $merged = al_pseudos_merge(array_values(array_unique(array_filter($old, 'is_file'))));
        $fp = @fopen($f, 'x');                                     // création exclusive : une seule requête fait la migration
        if ($fp) { fwrite($fp, al_encode($merged, false)); fclose($fp); }
    }
    return $f;
}
/** Réunit plusieurs registres : en cas de pseudos semblables, garde le protégé par un code, sinon le plus récent. */
function al_pseudos_merge(array $files) {
    $out = ['users' => [], 'keys' => [], 'sanctions' => [], 'ips' => [], 'fails' => [], 'merged' => time()];
    $owner = [];                                                   // squelette du pseudo => appareil
    $drop = function (&$u) { $u['name'] = ''; $u['key'] = ''; unset($u['pin']); };
    foreach ($files as $file) {
        $p = al_decode((string)@file_get_contents($file));
        foreach ((array)($p['users'] ?? []) as $dev => $u) {
            if (!is_array($u)) continue;
            $dev = (string)$dev;
            if (isset($out['users'][$dev])) {                      // même appareil sur deux sites
                $o = $out['users'][$dev];
                if (($o['name'] ?? '') !== '' && (!empty($o['pin']) || ($o['seen'] ?? 0) >= ($u['seen'] ?? 0) || ($u['name'] ?? '') === '')) continue;
                if (($o['name'] ?? '') !== '') unset($owner[al_pseudo_skeleton($o['name'])]);
            }
            $n = (string)($u['name'] ?? '');
            if ($n !== '') {
                $sk = al_pseudo_skeleton($n);
                if (isset($owner[$sk]) && $owner[$sk] !== $dev) {
                    $o = $out['users'][$owner[$sk]];
                    $better = !empty($u['pin']) !== !empty($o['pin']) ? !empty($u['pin']) : ($u['seen'] ?? 0) > ($o['seen'] ?? 0);
                    if ($better) $drop($out['users'][$owner[$sk]]); else { $drop($u); $n = ''; }
                }
                if ($n !== '') $owner[$sk] = $dev;
            }
            $out['users'][$dev] = $u;
        }
        foreach ((array)($p['sanctions'] ?? []) as $dev => $x) if (is_array($x) && (int)max($x['ban_until'] ?? 0, $x['mute_until'] ?? 0) > (int)max($out['sanctions'][$dev]['ban_until'] ?? 0, $out['sanctions'][$dev]['mute_until'] ?? 0)) $out['sanctions'][$dev] = $x;
        foreach ((array)($p['ips'] ?? []) as $ip => $x) if (is_array($x) && (int)($x['ban_until'] ?? 0) > (int)($out['ips'][$ip]['ban_until'] ?? 0)) $out['ips'][$ip] = $x;
    }
    foreach ($out['users'] as $dev => $u) if (($u['name'] ?? '') !== '') { $out['users'][$dev]['key'] = al_pseudo_key($u['name']); $out['keys'][al_pseudo_key($u['name'])] = $dev; }
    return $out;
}
/**
 * Ancien jeton de l'appareil (avant le jeton commun aux sites) : son pseudo passe sur le jeton actuel.
 * Le navigateur envoie ses anciens jetons dans l'en-tête X-AL-Prev : les posséder prouve que le pseudo est à lui.
 */
function al_adopt_previous() {
    $dev = al_dev_id();
    $raw = (string)($_SERVER['HTTP_X_AL_PREV'] ?? '');
    if ($dev === '' || $raw === '') return;
    $prev = [];
    foreach (array_slice(explode(',', $raw), 0, 6) as $t) { $t = strtolower(trim($t)); if (preg_match('/^[a-f0-9]{32}$/', $t) && ($d = al_dev_id($t)) !== $dev) $prev[] = $d; }
    if (!$prev) return;
    $p = al_pseudos();
    if (($p['users'][$dev]['name'] ?? '') !== '') return;
    $from = '';
    foreach ($prev as $d) if (($p['users'][$d]['name'] ?? '') !== '' && (!$from || ($p['users'][$d]['seen'] ?? 0) > ($p['users'][$from]['seen'] ?? 0))) $from = $d;
    if ($from === '') return;
    al_update('pseudos', function (&$p) use ($dev, $from) {
        if (($p['users'][$dev]['name'] ?? '') !== '' || ($p['users'][$from]['name'] ?? '') === '') return false;
        $p['users'][$dev] = $p['users'][$from] + ['changes' => []];
        unset($p['users'][$from]);
        $p['keys'][$p['users'][$dev]['key'] ?? al_pseudo_key($p['users'][$dev]['name'])] = $dev;
        al_note_move($p, $from, $dev);
        if (!empty($p['sanctions'][$from])) { $p['sanctions'][$dev] = $p['sanctions'][$from]; unset($p['sanctions'][$from]); }
    });
    al_me(true);
}
function al_pseudos() { return al_read('pseudos') + ['users' => [], 'keys' => [], 'sanctions' => [], 'ips' => [], 'fails' => []]; }

/**
 * Le message/commentaire/fichier écrit par l'appareil $owner est-il à moi ? Oui si c'est mon appareil, ou un ancien
 * appareil dont le pseudo est passé sur le mien (ancien jeton repris, ou pseudo récupéré avec son code) : le joueur garde
 * la main sur ce qu'il a écrit avant, sur tous les sites.
 */
function al_owns($owner) {
    static $moved = null;
    $dev = al_dev_id(); $owner = (string)$owner;
    if ($dev === '' || $owner === '' || $owner === 'org') return false;
    if ($owner === $dev) return true;
    if ($moved === null) $moved = (array)(al_pseudos()['moved'] ?? []);
    for ($i = 0; $i < 12 && isset($moved[$owner]); $i++) { $owner = (string)$moved[$owner]['to']; if ($owner === $dev) return true; }
    return false;
}
/** Note qu'un pseudo est passé d'un appareil à un autre (dans le registre, à l'intérieur d'un al_update). */
function al_note_move(&$p, $from, $to) {
    if ($from === '' || $to === '' || $from === $to) return;
    $p['moved'] = (array)($p['moved'] ?? []);
    unset($p['moved'][$to]);                                       // l'appareil d'arrivée redevient le propriétaire final
    $p['moved'][$from] = ['to' => $to, 'at' => time()];
    if (count($p['moved']) > 5000) $p['moved'] = array_slice($p['moved'], -5000, null, true);
}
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
    $me = ['dev' => $dev, 'name' => $u['name'] ?? '', 'key' => $u['key'] ?? '', 'protected' => !empty($u['pin']),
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
    if ($needName && !$me['protected']) return 'Protège d’abord ton pseudo avec un code secret (bouton « Protéger » ou fenêtre « Ton pseudo »).';
    return '';
}
/** Code secret d'un pseudo : 4 à 32 caractères. */
function al_code_check($code) {
    $c = (string)$code;
    if (strlen($c) < 4 || strlen($c) > 64 || al_len($c) > 32) return 'Le code secret doit faire entre 4 et 32 caractères.';
    return '';
}
/** Trop d'essais de code (par pseudo et par adresse) : bloque 15 minutes après 5 échecs. */
function al_code_locked(&$p, $sk, $ip) {
    $now = time(); $n = 0;
    foreach (['k:' . $sk, 'ip:' . $ip] as $f) {
        $p['fails'][$f] = array_values(array_filter((array)($p['fails'][$f] ?? []), function ($t) use ($now) { return $t > $now - 900; }));
        if (!$p['fails'][$f]) unset($p['fails'][$f]); else $n = max($n, count($p['fails'][$f]));
    }
    return $n >= 5;
}
/**
 * Réserve, change ou récupère le pseudo de l'appareil courant. Renvoie [pseudo, erreur, info].
 * - pseudo libre : il est réservé et protégé par le code secret choisi (obligatoire) ;
 * - pseudo pris par un autre appareil : il n'est rendu qu'avec son code secret (et ses sanctions le suivent) ;
 * - les pseudos qui se ressemblent (B0b / Bob) comptent pour le même pseudo.
 */
function al_claim($name, $code = '', $recover = false) {
    [$n, $err] = al_pseudo_check($name);
    if ($err !== '') return [$n, $err, ''];
    $dev = al_dev_id();
    if ($dev === '') return [$n, 'Appareil non reconnu : recharge la page.', ''];
    if (al_me()['banned']) return [$n, al_write_block(false), ''];
    $k = al_pseudo_key($n); $sk = al_pseudo_skeleton($n); $ip = al_client_ip(); $code = (string)$code;
    $info = '';
    $r = al_update('pseudos', function (&$p) use ($dev, $n, $k, $sk, $ip, $code, $recover, &$info) {
        $p += ['users' => [], 'keys' => [], 'sanctions' => [], 'ips' => [], 'fails' => []];
        $now = time();
        $owner = '';
        foreach ($p['users'] as $d => $u) if ($d !== $dev && ($u['name'] ?? '') !== '' && al_pseudo_skeleton($u['name']) === $sk) { $owner = $d; break; }
        $mine = $p['users'][$dev] ?? ['at' => $now, 'changes' => []];
        if ($owner !== '') {
            $o = $p['users'][$owner];
            $abandoned = ($o['seen'] ?? 0) < $now - 30 * 86400 && empty($o['pin']);
            if (!$abandoned) {
                if (empty($o['pin'])) return 'Ce pseudo (ou un pseudo qui lui ressemble : « ' . $o['name'] . ' ») est déjà pris.';
                if ($code === '' || !$recover) return 'Ce pseudo' . (al_pseudo_key($o['name']) !== $k ? ' (il ressemble trop à « ' . $o['name'] . ' »)' : '') . ' est déjà pris et protégé. Si c’est le tien, utilise « Récupérer mon pseudo » avec son code secret.';
                if (al_code_locked($p, $sk, $ip)) return 'Trop d’essais : réessaie dans 15 minutes.';
                if (!password_verify($code, $o['pin'])) { $p['fails']['k:' . $sk][] = $now; $p['fails']['ip:' . $ip][] = $now; return 'Code secret incorrect pour « ' . $o['name'] . ' ».'; }
                // récupération : le pseudo, son code et ses sanctions passent sur cet appareil ; l'ancien appareil le perd
                unset($p['fails']['k:' . $sk]);
                if (!empty($p['sanctions'][$owner])) { $p['sanctions'][$dev] = $p['sanctions'][$owner]; unset($p['sanctions'][$owner]); }
                $mine = ['at' => $o['at'] ?? $now, 'changes' => $mine['changes'] ?? [], 'name' => $o['name'], 'key' => $o['key'] ?? al_pseudo_key($o['name']), 'pin' => $o['pin'], 'seen' => $now, 'ip' => $ip];
                if (($p['users'][$dev]['name'] ?? '') !== '' && isset($p['keys'][$p['users'][$dev]['key'] ?? ''])) unset($p['keys'][$p['users'][$dev]['key']]);
                unset($p['users'][$owner]);
                $p['users'][$dev] = $mine; $p['keys'][$mine['key']] = $dev;
                al_note_move($p, $owner, $dev);
                $info = 'Pseudo récupéré sur cet appareil.';
                return '';
            }
            unset($p['users'][$owner]);                             // abandonné depuis 30 jours et sans code : libéré
        }
        if (($mine['name'] ?? '') === $n) {                          // même pseudo : on peut juste ajouter un code
            if (empty($mine['pin']) && $code !== '') { if (($e = al_code_check($code)) !== '') return $e; $mine['pin'] = password_hash($code, PASSWORD_DEFAULT); $p['users'][$dev] = $mine; $info = 'Pseudo protégé par ton code secret.'; }
            return '';
        }
        if (empty($mine['pin'])) {                                   // nouveau pseudo : code secret obligatoire
            if ($code === '') return 'Choisis un code secret : il protège ton pseudo et permet de le récupérer sur un autre appareil.';
            if (($e = al_code_check($code)) !== '') return $e;
        } elseif ($code !== '' && !password_verify($code, $mine['pin'])) {
            return 'Pour changer de pseudo, entre ton code secret actuel (ou laisse le champ vide).';
        }
        $mine['changes'] = array_values(array_filter((array)($mine['changes'] ?? []), function ($t) use ($now) { return $t > $now - 3600; }));
        if (count($mine['changes']) >= 5) return 'Tu as changé de pseudo trop souvent : réessaie dans une heure.';
        if (!empty($mine['key']) && ($p['keys'][$mine['key']] ?? '') === $dev) unset($p['keys'][$mine['key']]);
        $mine['changes'][] = $now;
        if (empty($mine['pin'])) $mine['pin'] = password_hash($code, PASSWORD_DEFAULT);
        $mine['name'] = $n; $mine['key'] = $k; $mine['seen'] = $now; $mine['ip'] = $ip;
        $p['users'][$dev] = $mine; $p['keys'][$k] = $dev;
        return '';
    });
    al_me(true);
    return [$n, $r, $r === '' ? $info : ''];
}
/** Change le code secret du pseudo de l'appareil (ancien code exigé s'il y en a un). */
function al_set_code($old, $new) {
    if (($e = al_code_check($new)) !== '') return $e;
    $dev = al_dev_id(); $ip = al_client_ip();
    return al_update('pseudos', function (&$p) use ($dev, $ip, $old, $new) {
        $p += ['users' => [], 'fails' => []];
        $u = $p['users'][$dev] ?? null;
        if (!$u || ($u['name'] ?? '') === '') return 'Choisis d’abord ton pseudo.';
        $sk = al_pseudo_skeleton($u['name']);
        if (!empty($u['pin'])) {
            if (al_code_locked($p, $sk, $ip)) return 'Trop d’essais : réessaie dans 15 minutes.';
            if (!password_verify((string)$old, $u['pin'])) { $p['fails']['k:' . $sk][] = time(); $p['fails']['ip:' . $ip][] = time(); return 'Code secret actuel incorrect.'; }
        }
        $p['users'][$dev]['pin'] = password_hash((string)$new, PASSWORD_DEFAULT);
        return '';
    });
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
}
/** Retire les messages de plus de AL_CHAT_HOURS heures (et l'épingle d'un message retiré). Vrai si quelque chose a changé. */
function al_chat_prune(&$d) {
    $limit = time() - AL_CHAT_HOURS * 3600; $n = count($d['messages']);
    if (!$n || (int)($d['messages'][0]['at'] ?? 0) >= $limit) return false;       // messages rangés du plus ancien au plus récent
    $d['messages'] = array_values(array_filter($d['messages'], function ($m) use ($limit) { return (int)($m['at'] ?? 0) >= $limit; }));
    if ($d['pinned'] && !in_array((int)$d['pinned'], array_map(function ($m) { return (int)$m['id']; }, $d['messages']), true)) $d['pinned'] = 0;
    return count($d['messages']) !== $n;
}
function al_chat_data($reset = false) {
    static $c = null;
    if ($reset) { $c = null; return []; }
    if ($c === null) {
        $c = al_read('chat'); al_chat_defaults($c);
        if (al_chat_prune($c)) { al_chat_update(function () { return true; }); $c = al_read('chat'); al_chat_defaults($c); }   // vieux messages : effacés pour de bon, les clients se mettent à jour
    }
    return $c;
}
function al_chat_rev_file() { return al_data_dir() . '/chat.rev'; }
function al_chat_rev() { return (int)@file_get_contents(al_chat_rev_file()); }
/** Modifie le chat sous verrou ; augmente la révision que surveillent les clients. */
function al_chat_update(callable $fn) {
    $rev = 0;
    $r = al_update('chat', function (&$d) use ($fn, &$rev) {
        al_chat_defaults($d);
        al_chat_prune($d);                                     // les vieux messages partent à chaque écriture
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
        'org' => !empty($m['org']), 'sys' => !empty($m['sys']), 'mine' => $dev !== '' && al_owns($m['dev'] ?? ''), 'rx' => $rx];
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
