<?php
/*
 * Annoeu'LAN — fonctions partagées par admin.php, site.php et vote.php.
 * Compatible PHP 7.4 et plus. Aucune base de données : fichiers JSON dans data/.
 */

if (!ini_get('date.timezone')) date_default_timezone_set('Europe/Paris');
define('AL_ROOT', dirname(__DIR__));
define('AL_DATA', AL_ROOT . '/data');

/* ---------- stockage JSON avec verrou ---------- */

function al_data_dir() {
    if (!is_dir(AL_DATA)) @mkdir(AL_DATA, 0775, true);
    // data/ ne doit jamais être lisible depuis le navigateur (Apache)
    $ht = AL_DATA . '/.htaccess';
    if (is_dir(AL_DATA) && !file_exists($ht)) @file_put_contents($ht, "Require all denied\nDeny from all\n");
    $idx = AL_DATA . '/index.html';
    if (is_dir(AL_DATA) && !file_exists($idx)) @file_put_contents($idx, '');
    return AL_DATA;
}

/** Lit un fichier JSON de data/ (tableau vide s'il n'existe pas). */
// Les fichiers sont des .json.php qui commencent par une ligne PHP « exit » (voir AL_GUARD) :
// même si le serveur web ne protège pas data/, les ouvrir dans un navigateur n'affiche rien.
define('AL_GUARD', "<?php exit; ?>\n");
function al_file($name) {
    if ($name === 'pseudos' && function_exists('al_pseudos_path')) return al_pseudos_path();
    return al_data_dir() . '/' . $name . '.json.php';
}
/**
 * Dossier des données communes à tous les sites du serveur (registre des pseudos).
 * Il est HORS du dossier web (C:\wamp64\annoeulan-donnees) : jamais servi par Apache, et conservé d'une LAN à l'autre,
 * lors des mises à jour et même si un site est supprimé puis réinstallé. Repli : lan-admin/data/commun, puis data/ du site.
 */
function al_shared_dir() {
    static $dir = null;
    if ($dir !== null) return $dir;
    foreach (array_merge([dirname(dirname(AL_ROOT)) . '/annoeulan-donnees'], is_dir(dirname(AL_ROOT) . '/lan-admin') ? [dirname(AL_ROOT) . '/lan-admin/data/commun'] : []) as $d) {
        if ((is_dir($d) || @mkdir($d, 0775, true)) && is_writable($d)) {
            if (!file_exists("$d/.htaccess")) @file_put_contents("$d/.htaccess", "Require all denied\nDeny from all\n");
            if (!file_exists("$d/LISEZ-MOI.txt")) @file_put_contents("$d/LISEZ-MOI.txt", "Annoeu'LAN : registre des pseudos (et de leurs codes secrets chiffrés), commun à tous les sites du serveur.\r\nNe pas supprimer : les joueurs retrouvent leur pseudo d'une LAN à l'autre grâce à ce dossier.\r\nÀ sauvegarder avec le reste (panneau du serveur > Sites > Sauvegarder les données).\r\n");
            return $dir = $d;
        }
    }
    return $dir = al_data_dir();
}
function al_decode($raw) {
    if (strpos((string)$raw, AL_GUARD) === 0) $raw = substr($raw, strlen(AL_GUARD));
    $d = json_decode($raw ?: '', true);
    return is_array($d) ? $d : [];
}
function al_encode($d, $pretty = true) {
    return AL_GUARD . json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | ($pretty ? JSON_PRETTY_PRINT : 0));
}

function al_read($name) {
    $f = al_file($name);
    if (!is_file($f)) return [];
    $fp = @fopen($f, 'r');
    if (!$fp) return [];
    flock($fp, LOCK_SH);
    $raw = stream_get_contents($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return al_decode($raw);
}

/** Modifie un fichier JSON de data/ sous verrou exclusif : $fn reçoit le tableau par référence. */
function al_update($name, callable $fn) {
    $f = al_file($name);
    $fp = @fopen($f, 'c+');
    if (!$fp) throw new RuntimeException('Impossible d’écrire dans data/' . $name . '.json.php (droits du dossier data/ ?)');
    flock($fp, LOCK_EX);
    $raw = (string)stream_get_contents($fp);
    $d = al_decode($raw);
    $result = $fn($d);
    $out = al_encode($d, false);                            // compact : fichiers plus petits, lus plus vite
    if ($result === false || $out === $raw) {               // refus ou rien de changé : aucune écriture disque
        flock($fp, LOCK_UN);
        fclose($fp);
        return $result;
    }
    if (strlen($out) <= strlen(AL_GUARD)) {                 // encodage impossible : on ne touche pas au fichier
        flock($fp, LOCK_UN);
        fclose($fp);
        throw new RuntimeException('Données impossibles à enregistrer (data/' . $name . ')');
    }
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, $out);
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return $result;
}

/* ---------- réseau local ---------- */

function al_client_ip() {
    return $_SERVER['REMOTE_ADDR'] ?? '';
}

/** Vrai si la requête vient du PC serveur lui-même (localhost ou une de ses propres adresses). */
function al_is_server_local($ip) {
    if ($ip === '') return false;
    if (strpos($ip, '::ffff:') === 0) $ip = substr($ip, 7);
    if ($ip === '::1' || strpos($ip, '127.') === 0) return true;
    $own = [];
    if (!empty($_SERVER['SERVER_ADDR'])) $own[] = $_SERVER['SERVER_ADDR'];
    if (!empty($_SERVER['LOCAL_ADDR'])) $own[] = $_SERVER['LOCAL_ADDR'];
    $hn = @gethostname();
    if ($hn) { $l = @gethostbynamel($hn); if (is_array($l)) $own = array_merge($own, $l); }
    foreach ($own as $o) { if (strpos($o, '::ffff:') === 0) $o = substr($o, 7); if ($o === $ip) return true; }
    return false;
}

/** Vrai si l'adresse appartient à un réseau privé (LAN) ou à la machine elle-même. */
function al_is_lan_ip($ip) {
    if ($ip === '') return false;
    if (strpos($ip, '::ffff:') === 0) $ip = substr($ip, 7);           // IPv4 vue en IPv6
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        $n = ip2long($ip);
        $ranges = [['10.0.0.0', 8], ['172.16.0.0', 12], ['192.168.0.0', 16], ['127.0.0.0', 8], ['169.254.0.0', 16]];
        foreach ($ranges as $r) {
            $mask = -1 << (32 - $r[1]);
            if (($n & $mask) === (ip2long($r[0]) & $mask)) return true;
        }
        return false;
    }
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        $ip = strtolower($ip);
        return $ip === '::1' || strpos($ip, 'fe80:') === 0 || preg_match('/^f[cd][0-9a-f]{2}:/', $ip) === 1;
    }
    return false;
}

/* ---------- adresse du serveur (DHCP : elle peut changer d'une LAN à l'autre, donc détectée à chaque fois) ---------- */

/**
 * Rang d'une adresse IPv4 de ce PC (la plus probable pour les joueurs d'abord) : 0 réseau privé donné par le DHCP
 * (ou adresse fixe), 1 réseaux souvent virtuels (172.16-31.x.x de Hyper-V / WSL, 192.168.56.x de VirtualBox),
 * 2 169.254.1.10, 3 autre 169.254.x.x (pas de DHCP), 4 autre.
 */
function al_ip_rank($ip) {
    if (preg_match('/^(172\.(1[6-9]|2\d|3[01])\.|192\.168\.56\.)/', $ip)) return 1;
    if (preg_match('/^(10\.|192\.168\.)/', $ip)) return 0;
    if ($ip === '169.254.1.10') return 2;
    if (strpos($ip, '169.254.') === 0) return 3;
    return 4;
}

/** Adresses IPv4 de ce PC sur le réseau, la plus probable d'abord : celle par laquelle la requête arrive, puis par rang. */
function al_server_ips() {
    static $ips = null;
    if ($ips !== null) return $ips;
    $l = [];
    foreach (['SERVER_ADDR', 'LOCAL_ADDR'] as $k) if (!empty($_SERVER[$k])) $l[] = (string)$_SERVER[$k];
    $hn = @gethostname();
    if ($hn) { $r = @gethostbynamel($hn); if (is_array($r)) $l = array_merge($l, $r); }
    // vues par le Panneau LAN : l'adresse qu'il donne aux joueurs passe devant (câble ou Wi-Fi, selon le réglage)
    $best = (string)(al_decode((string)@file_get_contents(dirname(AL_ROOT) . '/lan-admin/data/serveurs.json.php'))['ip'] ?? '');
    $seen = [];
    foreach ($l as $i => $ip) {
        if (strpos($ip, '::ffff:') === 0) $ip = substr($ip, 7);
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || strpos($ip, '127.') === 0 || $ip === '0.0.0.0' || isset($seen[$ip])) continue;
        $seen[$ip] = [$ip === $best ? ($i < 2 ? 0 : 1) : ($i < 2 ? 0 : 2), al_ip_rank($ip), $ip];   // adresse de la requête en tête
    }
    uasort($seen, function ($a, $b) { return $a <=> $b; });
    return $ips = array_keys($seen);
}

/** L'adresse de ce PC par laquelle le visiteur arrive (câble ou Wi-Fi) ; '' depuis le PC serveur. */
function al_via() {
    $ip = (string)($_SERVER['SERVER_ADDR'] ?? $_SERVER['LOCAL_ADDR'] ?? '');
    if (strpos($ip, '::ffff:') === 0) $ip = substr($ip, 7);
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && strpos($ip, '127.') !== 0 ? $ip : '';
}

/** Une adresse IP/teeworlds/… notée plus tôt, avec l'IP que ce visiteur peut joindre. */
function al_reach($addr) {
    $via = al_via();
    return $via !== '' && preg_match('#^([0-9.]+)(/teeworlds/.*)$#', (string)$addr, $m) && filter_var($m[1], FILTER_VALIDATE_IP) ? $via . $m[2] : (string)$addr;
}

/** Dossier du site dans l'adresse (« /annoeulan-mods »), '' à la racine. */
function al_site_base() {
    $root = str_replace('\\', '/', (string)realpath(AL_ROOT));
    $doc = str_replace('\\', '/', (string)realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? '')));
    if ($doc !== '' && $root !== '' && stripos($root, rtrim($doc, '/') . '/') === 0) $b = substr($root, strlen(rtrim($doc, '/')));
    else {
        $b = str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/')));
        if (basename($b) === 'api') $b = dirname($b);
    }
    $b = rtrim(str_replace('\\', '/', $b), '/');
    return preg_match('#^(/[A-Za-z0-9._~-]+)*$#', $b) ? $b : '';
}

/**
 * Adresse du site à donner aux joueurs, sans « http:// » (ex. 192.168.1.10/annoeulan-mods), détectée à chaque requête :
 * celle que le joueur utilise déjà, ou, depuis le PC serveur (localhost), l'adresse de ce PC sur la LAN.
 * $setting : adresse saisie dans l'administration ; ignorée si c'est une adresse IP que ce PC n'a plus (DHCP).
 */
function al_server_addr($setting = '') {
    $setting = trim((string)$setting);
    if ($setting !== '') {
        $h = preg_replace('#^https?://#i', '', $setting);
        $h = preg_replace('#[:/].*$#', '', $h);
        // le visiteur arrive par l'autre connexion : l'adresse saisie ne marcherait pas chez lui
        if (!filter_var($h, FILTER_VALIDATE_IP) || (in_array($h, al_server_ips(), true) && (al_via() === '' || al_via() === $h))) return $setting;
    }
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    $host = preg_match('/^[a-z0-9.-]+(:\d{1,5})?$/', $host) ? $host : '';
    $name = preg_replace('/:\d+$/', '', $host);
    if ($host === '' || $name === 'localhost' || strpos($name, '127.') === 0) {
        $port = preg_match('/:(\d+)$/', $host, $m) && $m[1] !== '80' ? ':' . $m[1] : '';
        $ips = al_server_ips();
        $host = ($ips ? $ips[0] : ($name ?: 'localhost')) . $port;
    }
    return $host . al_site_base();
}

/* ---------- utilitaires ---------- */

function al_id($len = 8) { return bin2hex(random_bytes((int)ceil($len / 2))); }

/* ---------- Programme « Serveurs AnnoeuLan » (serveurs de jeux, sur ce PC) ---------- */
/** Son port, écrit par le programme quand il se relie au panneau lan-admin ; 0 s'il n'est pas relié. */
function al_serveurs_port() {
    $conf = al_decode((string)@file_get_contents(dirname(AL_ROOT) . '/lan-admin/data/serveurs.json.php'));
    $p = (int)($conf['port'] ?? 0);
    return $p >= 1024 && $p <= 65535 ? $p : 0;
}
/** Appel à son API depuis ce PC (pas de code : le programme reconnaît le PC serveur).
 *  Renvoie ['ok' => bool, 'data' => réponse, 'error' => texte]. */
function al_serveurs_api($path, $payload = null, $timeout = 8) {
    $port = al_serveurs_port();
    if (!$port) return ['ok' => false, 'data' => null, 'error' => 'Le programme des serveurs de jeux n’est pas relié : ouvre le Panneau LAN.'];
    $http = ['timeout' => $timeout, 'ignore_errors' => true, 'header' => "Host: localhost:$port\r\nX-AnnoeuLan: 1\r\n"];
    if ($payload !== null) { $http['method'] = 'POST'; $http['header'] .= "Content-Type: application/json\r\n"; $http['content'] = json_encode($payload, JSON_UNESCAPED_UNICODE); }
    $raw = @file_get_contents("http://127.0.0.1:$port" . $path, false, stream_context_create(['http' => $http]), 0, 1048576);
    if ($raw === false) return ['ok' => false, 'data' => null, 'error' => 'Le programme des serveurs de jeux ne répond pas : ouvre le Panneau LAN.'];
    $d = json_decode($raw, true);
    if (is_array($d) && isset($d['error'])) return ['ok' => false, 'data' => $d, 'error' => (string)$d['error']];
    return ['ok' => true, 'data' => $d, 'error' => ''];
}
/** Parties de Teeworlds web ouvertes sur ce PC, quel que soit le programme qui les a lancées (Teeworlds Web, Panneau LAN) :
 *  leur page répond sur les ports 8304 à 8310. Tous les ports sont essayés en même temps, 0,4 s au plus. */
function al_tw_parties() {
    $wait = []; $buf = []; $sent = []; $l = [];
    for ($p = 8304; $p <= 8310; $p++) {
        $s = @stream_socket_client("tcp://127.0.0.1:$p", $e, $m, 0.4, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
        if ($s) { stream_set_blocking($s, false); $wait[$p] = $s; $buf[$p] = ''; }
    }
    $end = microtime(true) + 0.4;
    while ($wait && ($left = $end - microtime(true)) > 0) {
        $r = array_intersect_key($wait, $sent); $w = array_diff_key($wait, $sent); $x = null;
        if (!@stream_select($r, $w, $x, 0, (int)($left * 1e6))) break;
        foreach ($w as $p => $s) {
            if (@fwrite($s, "GET /partie.json HTTP/1.0\r\nHost: localhost:$p\r\n\r\n")) $sent[$p] = true;
            else { fclose($s); unset($wait[$p]); }
        }
        foreach ($r as $p => $s) {
            $t = @fread($s, 8192);
            if ($t !== false && $t !== '' && strlen($buf[$p]) < 16384) { $buf[$p] .= $t; continue; }
            fclose($s); unset($wait[$p]);
        }
    }
    foreach ($buf as $p => $t) {
        if (!preg_match('#^HTTP/1\.[01] 200 #', $t)) continue;
        $d = json_decode((string)substr((string)strstr($t, "\r\n\r\n"), 4), true);
        if (is_array($d) && (int)($d['port'] ?? 0) === $p) $l[$p] = $d;
    }
    return $l;
}
/** Nom (tag) du serveur d'un match : « tournoi-<id>-<tour>-<match> » ; sans tour ni match : tous ceux du tournoi. */
function al_match_tag($tid, $r = null, $i = null) {
    $t = 'tournoi-' . substr(preg_replace('/[^a-z0-9]/', '', strtolower((string)$tid)), 0, 24) . '-';
    return $r === null ? $t : $t . (int)$r . '-' . (int)$i;
}

function al_text($v, $max = 200) {
    $v = trim(preg_replace('/[ \t]+/u', ' ', str_replace("\r", '', strip_tags((string)$v))));
    return al_cut($v, $max);
}

/** Coupe une chaîne UTF-8 sans casser de caractère (avec ou sans l'extension mbstring). */
function al_cut($v, $max) {
    $v = (string)$v;
    if (function_exists('mb_substr')) return mb_substr($v, 0, $max);
    return preg_match('/^.{0,' . (int)$max . '}/us', $v, $m) ? $m[0] : '';
}
function al_len($v) { return function_exists('mb_strlen') ? mb_strlen((string)$v) : (int)preg_match_all('/./us', (string)$v); }

function al_name($v) { return al_text(preg_replace('/\s+/u', ' ', (string)$v), 24); }

function al_lower($v) { return function_exists('mb_strtolower') ? mb_strtolower($v) : strtolower($v); }

function al_json($data, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/* ---------- session administrateur (partagée avec vote.php) ---------- */

/** Nom et chemin du cookie de session propres à CE site : deux sites sur le même serveur
 *  (ex. www/annoeulan et www/annoeulan-mods) ne partagent jamais leur connexion administrateur. */
function al_session_name() { return 'annoeulan_admin_' . substr(md5(AL_ROOT), 0, 8); }
function al_cookie_path() {
    $dir = str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/')));
    $dir = rtrim($dir, '/') . '/';
    return preg_match('#^/[A-Za-z0-9._~%/-]*$#', $dir) ? $dir : '/';
}

function al_session() {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    session_name(al_session_name());
    session_set_cookie_params(['lifetime' => 0, 'path' => al_cookie_path(), 'httponly' => true, 'samesite' => 'Strict']);
    ini_set('session.use_strict_mode', '1');
    @session_start();
    // la session doit appartenir à ce dossier : refuse une session créée par un autre site du serveur
    if (($_SESSION['root'] ?? AL_ROOT) !== AL_ROOT) { $_SESSION = []; session_regenerate_id(true); }
    $_SESSION['root'] = AL_ROOT;
}

/** Vrai si la requête vient d'un administrateur connecté, sur le PC serveur (sans ouvrir de session inutilement). */
function al_is_admin() {
    if (empty($_COOKIE[al_session_name()])) return false;
    al_session();
    $ok = !empty($_SESSION['admin']) && ($_SESSION['seen'] ?? 0) > time() - 7200 && al_is_server_local(al_client_ip());
    session_write_close();
    return $ok;
}

/* ---------- catalogue lu dans index.html ---------- */

/** Jeux du site (accueil) : id (nom de la fiche), nom, catégorie, état d'origine. Mis en cache. */
function al_catalog() {
    $src = AL_ROOT . '/index.html';
    if (!is_file($src)) return [];
    $cache = al_file('catalog-cache');
    if (is_file($cache) && filemtime($cache) >= filemtime($src)) {
        $c = al_decode((string)@file_get_contents($cache));
        if ($c) return $c;
    }
    $html = (string)file_get_contents($src);
    $out = [];
    foreach (['view-games' => 'lan', 'view-solo-games' => 'solo'] as $view => $cat) {
        $start = strpos($html, 'id="' . $view . '"');
        if ($start === false) continue;
        $end = strpos($html, '<section id=', $start + 10);
        $part = substr($html, $start, $end === false ? null : $end - $start);
        $cards = preg_split('/<div class="game-card[ "]/', $part);
        array_shift($cards);
        foreach ($cards as $card) {
            if (!preg_match('/href="fiches\/([a-z0-9._-]+)\.html"/', $card, $m)) continue;
            preg_match('/<h2[^>]*>(.*?)<\/h2>/s', $card, $t);
            $state = 'dispo';
            if (strpos($card, 'sb-upcoming') !== false || strpos($card, 'Bientôt disponible') !== false) $state = 'soon';
            if (strpos($card, '> Indisponible') !== false || strpos($card, ']Indisponible') !== false || preg_match('/<\/svg>\s*Indisponible/', $card)) $state = 'off';
            if (strpos($card, 'sb-bug') !== false) $state = 'bug';
            if (strpos($card, 'missing-badge') !== false) $state = 'missing';
            $out[$m[1]] = ['id' => $m[1], 'name' => html_entity_decode(trim(strip_tags($t[1] ?? $m[1])), ENT_QUOTES, 'UTF-8'), 'cat' => $cat, 'state' => $state];
        }
    }
    @file_put_contents($cache, al_encode($out, false));
    return $out;
}

/** Actualités et règles présentes dans index.html (pour les importer dans le panneau). */
function al_static_content() {
    // résultat mis en cache tant que index.html ne change pas (évite d'analyser 300 Ko à chaque rafraîchissement)
    static $mem = null;
    if ($mem !== null) return $mem;
    $src = AL_ROOT . '/index.html';
    $cache = al_file('static-cache');
    if (is_file($cache) && is_file($src) && filemtime($cache) >= filemtime($src)) {
        $c = al_decode((string)@file_get_contents($cache));
        if (isset($c['news'], $c['rules'], $c['suggestions'])) return $mem = $c;
    }
    $html = (string)@file_get_contents($src);
    $news = [];
    if (preg_match_all('/<div class="news-item">\s*<span class="news-date">(.*?)<\/span>\s*<div class="news-body"><strong>(.*?)<\/strong><p>(.*?)<\/p>/s', $html, $m, PREG_SET_ORDER)) {
        foreach ($m as $n) {
            $d = DateTime::createFromFormat('d/m/Y', trim($n[1]));
            $news[] = ['id' => al_id(), 'date' => $d ? $d->format('Y-m-d') : date('Y-m-d'),
                'title' => html_entity_decode($n[2], ENT_QUOTES, 'UTF-8'),
                'text' => str_replace('\n', "\n", html_entity_decode($n[3], ENT_QUOTES, 'UTF-8')), 'pinned' => false];
        }
    }
    $rules = [];
    if (preg_match_all('/<div class="rule-item">.*?<strong>(.*?)<\/strong><p>(.*?)<\/p>/s', $html, $m, PREG_SET_ORDER)) {
        foreach ($m as $r) $rules[] = ['id' => al_id(), 'title' => html_entity_decode($r[1], ENT_QUOTES, 'UTF-8'), 'text' => html_entity_decode($r[2], ENT_QUOTES, 'UTF-8')];
    }
    $sugg = [];
    if (preg_match_all('/<div class="sugg-item" data-sid="([^"]+)">.*?sugg-item-name">(.*?)<\/div>.*?sugg-item-meta">(.*?)<\/div>.*?sugg-count">(\d+)/s', $html, $m, PREG_SET_ORDER)) {
        foreach ($m as $g) {
            $at = preg_match('/^s_(\d{9,11})_/', $g[1], $t) ? (int)$t[1] : time();
            $sugg[] = ['id' => preg_replace('/[^a-z0-9_]/', '', $g[1]), 'jeu' => html_entity_decode(trim($g[2]), ENT_QUOTES, 'UTF-8'),
                'pseudo' => html_entity_decode(trim(preg_replace('/^proposé par\s*/u', '', $g[3])), ENT_QUOTES, 'UTF-8'),
                'votes' => (int)$g[4], 'at' => $at, 'status' => '', 'voters' => []];
        }
    }
    $mem = ['news' => $news, 'rules' => $rules, 'suggestions' => $sugg];
    @file_put_contents($cache, al_encode($mem, false));
    return $mem;
}

/** Suggestions de jeux : celles du site d'origine tant que rien n'a été modifié. */
function al_suggestions($d) {
    return is_array($d['suggestions'] ?? null) ? $d['suggestions'] : al_static_content()['suggestions'];
}
function al_voter() { return substr(hash('sha256', 'annoeulan|' . al_client_ip()), 0, 16); }

/* ---------- contenu géré par le panneau ---------- */

function al_site_defaults() {
    return [
        'announcement' => ['on' => false, 'text' => '', 'level' => 'info'],
        'news' => null,          // null = garder les actualités d'origine du site
        'rules' => null,         // null = garder les règles d'origine du site
        'games' => (object)[],   // id => ['status' => dispo|soon|off|bug|hidden, 'note' => '']
        'tournaments' => [],
        'lans' => [],            // sessions passées (onglet « Nos LAN »), ajoutées par « Clôturer la LAN » dans l'admin
        'suggestions' => null,   // null = garder les suggestions d'origine du site
        'settings' => ['server_ip' => '', 'vote_admin_only' => false, 'next_lan' => '', 'lan_name' => '', 'dl_slots' => 3],
    ];
}

function al_site() {
    $d = al_read('site');
    $def = al_site_defaults();
    foreach ($def as $k => $v) if (!array_key_exists($k, $d)) $d[$k] = $v;
    $d['settings'] = array_merge($def['settings'], (array)$d['settings']);
    $d['announcement'] = array_merge($def['announcement'], (array)$d['announcement']);
    return $d;
}

function al_site_update(callable $fn) {
    return al_update('site', function (&$d) use ($fn) {
        $def = al_site_defaults();
        foreach ($def as $k => $v) if (!array_key_exists($k, $d)) $d[$k] = $v;
        $d['settings'] = array_merge($def['settings'], (array)$d['settings']);
        $d['announcement'] = array_merge($def['announcement'], (array)$d['announcement']);
        if (is_array($d['games']) && !$d['games']) $d['games'] = (object)[];
        $r = $fn($d);
        if (is_array($d['games']) && !$d['games']) $d['games'] = (object)[];
        return $r;
    });
}

function al_log($msg) {
    al_update('admin-log', function (&$d) use ($msg) {
        array_unshift($d, ['at' => time(), 'ip' => al_client_ip(), 'msg' => $msg]);
        $d = array_slice($d, 0, 300);
    });
}

/* ---------- jeux présents sur le serveur (détectés par le panneau www/lan-admin, sinon par le site : api/analyse.php) ---------- */

/** Le Panneau LAN est installé à côté du site : c'est lui qui cherche les jeux. Sinon le site le fait seul. */
function al_has_panel() { return is_file(dirname(AL_ROOT) . '/lan-admin/index.php'); }
/** Liste des jeux trouvés : celle du panneau, sinon celle du site. */
function al_files_src() {
    $f = dirname(AL_ROOT) . '/lan-admin/data/jeux.json.php';
    return al_has_panel() && is_file($f) ? $f : al_file('jeux');
}
/** id du jeu => chemin du fichier. */
function al_files_index() {
    static $idx = null;
    if ($idx !== null) return $idx;
    $f = al_files_src();
    $d = is_file($f) ? al_decode((string)@file_get_contents($f)) : [];
    return $idx = (is_array($d['games'] ?? null) ? $d['games'] : []);
}

/** Fichier téléchargeable d'un jeu, seulement s'il est toujours présent sur le disque. */
/* ---------- File d'attente des téléchargements de jeux ----------
 * Une « place » = un verrou sur data/dl-places/N.lock, tenu pendant tout l'envoi (rendu tout seul si le
 * téléchargement s'arrête). Sans place libre, le joueur prend un ticket et attend son tour (dl-file). */
function al_dl_slots() { return max(0, min(20, (int)(al_site()['settings']['dl_slots'] ?? 3))); }
/** Prend une place libre ; renvoie le verrou à garder ouvert, ou null. */
function al_dl_take($n) {
    $dir = al_data_dir() . '/dl-places';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    for ($k = 0; $k < $n; $k++) {
        $fp = @fopen("$dir/$k.lock", 'c');
        if ($fp && flock($fp, LOCK_EX | LOCK_NB)) return $fp;
        if ($fp) fclose($fp);
    }
    return null;
}
/** Nombre de places prises (sur les $n premières). */
function al_dl_busy($n) {
    $busy = 0; $dir = al_data_dir() . '/dl-places';
    for ($k = 0; $k < $n; $k++) {
        $fp = @fopen("$dir/$k.lock", 'c');
        if (!$fp) continue;
        if (flock($fp, LOCK_EX | LOCK_NB)) flock($fp, LOCK_UN); else $busy++;
        fclose($fp);
    }
    return $busy;
}
/** File d'attente nettoyée : un ticket sans nouvelles depuis 20 s est parti ; une place donnée et pas prise en 60 s est rendue. */
function al_dl_clean(array &$q) {
    $now = time();
    foreach ($q as $t => $e) if (!is_array($e) || (empty($e['go']) && $e['seen'] < $now - 20) || (!empty($e['go']) && $e['go'] < $now - 60)) unset($q[$t]);
}
/** Vitesse habituelle d'un téléchargement sur cette LAN (octets/s) : médiane des derniers ; 0 = pas encore mesurée. */
function al_dl_speed() {
    $l = (array)(al_read('dl-speed')['last'] ?? []);
    if (!$l) return 0;
    sort($l);
    return (int)$l[intdiv(count($l), 2)];
}
function al_dl_state() {
    $n = al_dl_slots(); $q = al_read('dl-file'); al_dl_clean($q);
    return ['slots' => $n, 'busy' => $n ? al_dl_busy($n) : 0, 'waiting' => count(array_filter($q, function ($e) { return empty($e['go']); }))];
}
/** Le joueur demande son tour : ['go' => bool, 'pos' => rang dans la file (1 = le prochain), 't' => ticket]. */
function al_dl_ticket($t, $ip, $jeu) {
    $n = al_dl_slots();
    if (!$n) return ['go' => true, 'pos' => 0, 't' => ''];
    $busy = al_dl_busy($n);
    return al_update('dl-file', function (&$q) use ($t, $ip, $jeu, $n, $busy) {
        al_dl_clean($q);
        if ($t === '' || !isset($q[$t]) || $q[$t]['ip'] !== $ip) {
            $mine = array_filter($q, function ($e) use ($ip) { return $e['ip'] === $ip; });
            if (count($mine) >= 3) return ['go' => false, 'pos' => -1, 't' => '', 'error' => 'Trois téléchargements en attente au plus par appareil.'];
            $t = al_id(16); $q[$t] = ['ip' => $ip, 'jeu' => $jeu, 'since' => microtime(true), 'seen' => time(), 'go' => 0];
        }
        $q[$t]['seen'] = time();
        if (!empty($q[$t]['go'])) return ['go' => true, 'pos' => 0, 't' => $t];
        $reserved = count(array_filter($q, function ($e) { return !empty($e['go']); }));
        $wait = array_filter($q, function ($e) { return empty($e['go']); });
        uasort($wait, function ($a, $b) { return $a['since'] <=> $b['since']; });
        $pos = array_search($t, array_keys($wait), true) + 1;
        if ($pos <= $n - $busy - $reserved) { $q[$t]['go'] = time(); return ['go' => true, 'pos' => 0, 't' => $t]; }
        return ['go' => false, 'pos' => $pos, 't' => $t, 'busy' => $busy, 'slots' => $n];
    });
}
/** Au début de l'envoi : la place réservée au ticket (ou une place libre non réservée) ; null = pas de place. */
function al_dl_start($t, $ip) {
    $n = al_dl_slots();
    if (!$n) return true;
    $ok = al_update('dl-file', function (&$q) use ($t, $ip, $n) {
        al_dl_clean($q);
        if ($t !== '' && isset($q[$t]) && !empty($q[$t]['go']) && $q[$t]['ip'] === $ip) { unset($q[$t]); return true; }
        $reserved = count(array_filter($q, function ($e) { return !empty($e['go']); }));
        return al_dl_busy($n) + $reserved < $n;
    });
    return $ok ? al_dl_take($n) : null;
}

/** Jeux qui se jouent dans le navigateur : jamais proposés au téléchargement, bouton « Jouer » à la place.
 * id de la fiche => true si le jeu est installé sur ce PC. */
function al_web_games() {
    return ['lan-teeworlds-2007' => is_file(dirname(AL_ROOT) . '/teeworlds/index.php')];
}

function al_game_file($id) {
    if (isset(al_web_games()[$id])) return null;
    $e = al_files_index()[$id] ?? null;
    if (!is_array($e) || empty($e['path'])) return null;
    $p = (string)$e['path'];
    if (!@is_file($p) || !@is_readable($p)) return null;
    $size = @filesize($p);
    return ['path' => $p, 'size' => $size === false ? 0 : $size, 'name' => basename(str_replace('\\', '/', $p))];
}

/** Jeux disponibles au téléchargement : id => taille en octets.
 * Gardé 30 s en mémoire (data/cache-dispo) : chaque PC redemande l'état toutes les 8 à 20 s, inutile de réinterroger
 * les disques durs à chaque fois. Refait aussitôt si le panneau du serveur a remis à jour sa liste de jeux. */
function al_available_files($fresh = false) {
    static $mem = null;
    if ($mem !== null && !$fresh) return $mem;
    $src = al_files_src();
    $stamp = is_file($src) ? (int)@filemtime($src) . '-' . (int)@filesize($src) : '';
    if (!$fresh) {
        $c = al_read('cache-dispo');
        if (($c['src'] ?? null) === $stamp && (int)($c['at'] ?? 0) > time() - 30 && is_array($c['files'] ?? null)) return $mem = $c['files'];
    }
    $out = [];
    foreach (array_keys(al_files_index()) as $id) { $f = al_game_file($id); if ($f) $out[$id] = $f['size']; }
    try { al_update('cache-dispo', function (&$d) use ($stamp, $out) { $d = ['at' => time(), 'src' => $stamp, 'files' => $out]; }); } catch (Throwable $e) {}
    return $mem = $out;
}

require_once __DIR__ . '/communaute.php';

/* ---------- Arbre de tournoi (élimination directe) ----------
 * $t['bracket'] = ['at' => horodatage, 'rounds' => [ [ ['a' => pseudo, 'b' => pseudo, 'w' => gagnant, 'bye' => bool], ... ], ... ]]
 * Premier tour : les joueurs tirés au sort ; s'ils ne tombent pas sur une puissance de 2, certains passent directement
 * (« bye », jamais deux absents face à face). Tours suivants : recalculés à partir des gagnants à chaque modification. */
function al_bracket_make(array $names) {
    $names = array_values(array_unique(array_filter(array_map('strval', $names), 'strlen')));
    $n = count($names);
    if ($n < 2) return null;
    shuffle($names);
    $size = 2; while ($size < $n) $size *= 2;
    $byes = $size - $n; $first = [];
    for ($i = 0; $i < $byes; $i++) $first[] = ['a' => $names[$i], 'b' => '', 'w' => $names[$i], 'bye' => true];
    for ($i = $byes; $i < $n; $i += 2) $first[] = ['a' => $names[$i], 'b' => $names[$i + 1], 'w' => '', 'bye' => false];
    shuffle($first);                                                    // les qualifiés d'office sont répartis dans l'arbre
    $rounds = [$first];
    for ($m = count($first) / 2; $m >= 1; $m /= 2) $rounds[] = array_fill(0, (int)$m, ['a' => '', 'b' => '', 'w' => '', 'bye' => false]);
    $b = ['at' => time(), 'rounds' => $rounds];
    al_bracket_settle($b);
    return $b;
}
/** Remonte les gagnants d'un tour au suivant ; efface un résultat devenu impossible (gagnant modifié plus bas). */
/** Score d'un match pour l'affichage : « 2 - 1 », ou '' s'il n'a pas été saisi. */
function al_bracket_score(array $m) {
    return isset($m['sa'], $m['sb']) ? (int)$m['sa'] . ' - ' . (int)$m['sb'] : '';
}
function al_bracket_settle(array &$b) {
    $R = count($b['rounds']);
    for ($r = 1; $r < $R; $r++) {
        foreach ($b['rounds'][$r] as $i => &$m) {
            $a = (string)($b['rounds'][$r - 1][2 * $i]['w'] ?? '');
            $bb = (string)($b['rounds'][$r - 1][2 * $i + 1]['w'] ?? '');
            if ($a !== $m['a'] || $bb !== $m['b']) unset($m['sa'], $m['sb']);      // autres joueurs : l'ancien score ne vaut plus
            $m['a'] = $a; $m['b'] = $bb;
            if ($m['w'] !== '' && ($m['a'] === '' || $m['b'] === '' || ($m['w'] !== $m['a'] && $m['w'] !== $m['b']))) $m['w'] = '';
            if ($m['w'] === '') unset($m['sa'], $m['sb']);
        }
        unset($m);
    }
    return (string)($b['rounds'][$R - 1][0]['w'] ?? '');                // vainqueur de la finale ('' si pas encore jouée)
}
/** Nom du tour, du point de vue du nombre de matchs restants. */
function al_bracket_round_name($r, $R) {
    $left = $R - $r;
    return $left === 1 ? 'Finale' : ($left === 2 ? 'Demi-finales' : ($left === 3 ? 'Quarts de finale' : ($left === 4 ? 'Huitièmes de finale' : 'Tour ' . ($r + 1))));
}
