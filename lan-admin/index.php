<?php
/*
 * Panneau LAN — à ouvrir sur le PC serveur : http://localhost/lan-admin/
 *
 * - liste les sites installés dans le dossier www de WAMP, les désactive / réactive pour les autres PC ;
 * - réserve les pages d'administration de chaque site (admin*.php|html|js|css) au PC serveur ;
 * - site par défaut : http://<IP du serveur>/ ouvre directement le site choisi sur les autres PC ;
 * - appareils connectés (journal d'Apache), message de la page « site désactivé » ;
 * - sauvegarde des données d'un site (zip), réinitialisation du code administrateur d'un site ;
 * - informations du serveur (adresses à donner aux joueurs, PHP, Apache, disque).
 *
 * Tout passe par un bloc « lan-admin » en tête des fichiers .htaccess : Apache le relit à chaque requête,
 * aucun redémarrage n'est nécessaire. Aucun accès internet n'est utilisé.
 */
declare(strict_types=1);

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

const PANEL = 'lan-admin';
const MARK_START = '# >>> lan-admin';
const MARK_END = '# <<< lan-admin';
const IGNORE = ['lan-admin', 'wamplangues', 'wampthemes', 'cgi-bin'];
const ACTIVE_MINUTES = 10;

function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

/* ---------- 1. PC serveur uniquement ---------- */
function own_ips(): array {
    $l = [];
    foreach (['SERVER_ADDR', 'LOCAL_ADDR'] as $k) if (!empty($_SERVER[$k])) $l[] = $_SERVER[$k];
    $hn = @gethostname();
    if ($hn) { $r = @gethostbynamel($hn); if (is_array($r)) $l = array_merge($l, $r); }
    $out = [];
    foreach ($l as $ip) {
        if (strpos($ip, '::ffff:') === 0) $ip = substr($ip, 7);
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && strpos($ip, '127.') !== 0) $out[$ip] = true;
    }
    $ips = array_keys($out);
    // l'adresse fixe conseillée pour la LAN sans box d'abord
    usort($ips, function ($a, $b) { return [$a !== '169.254.1.10', $a] <=> [$b !== '169.254.1.10', $b]; });
    return $ips;
}
function norm_ip(string $ip): string { return strpos($ip, '::ffff:') === 0 ? substr($ip, 7) : $ip; }
function is_local_ip(string $ip, array $own): bool {
    $ip = norm_ip($ip);
    return $ip === '::1' || strpos($ip, '127.') === 0 || in_array($ip, $own, true);
}
$ips = own_ips();
if (!is_local_ip($_SERVER['REMOTE_ADDR'] ?? '', $ips)) {
    http_response_code(403);
    readfile(__DIR__ . '/admin-local.html');
    exit;
}

/* ---------- 2. fichiers et état ---------- */
$WWW = dirname(__DIR__);
$DATA = __DIR__ . '/data';
$LOG = $DATA . '/journal.json.php';
$CONF = $DATA . '/config.json.php';
$GAMES = $DATA . '/jeux.json.php';      // lu aussi par les sites (lib/annoeulan.php) pour proposer les téléchargements

function read_json(string $file): array {
    if (!is_file($file)) return [];
    $raw = preg_replace('/^<\?php exit; \?>\n/', '', (string)@file_get_contents($file));
    $d = json_decode((string)$raw, true);
    return is_array($d) ? $d : [];
}
function write_json(string $file, array $d): bool {
    if (!is_dir(dirname($file))) @mkdir(dirname($file), 0775, true);
    $ht = dirname($file) . '/.htaccess';
    if (!is_file($ht)) @file_put_contents($ht, "Require all denied\r\n");
    return @file_put_contents($file, "<?php exit; ?>\n" . json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT), LOCK_EX) !== false;
}
function journal(string $file, ?string $line = null): array {
    $l = read_json($file);
    if ($line !== null) {
        array_unshift($l, ['t' => time(), 'm' => $line]);
        $l = array_slice($l, 0, 50);
        write_json($file, $l);
    }
    return $l;
}
function config(string $file): array {
    return read_json($file) + ['default_site' => '', 'message' => '', 'scan_drives' => null, 'scan_folders' => []];
}

function list_sites(string $www): array {
    $sites = [];
    foreach (@scandir($www) ?: [] as $d) {
        if ($d === '' || $d[0] === '.' || in_array(strtolower($d), IGNORE, true)) continue;
        $p = $www . DIRECTORY_SEPARATOR . $d;
        if (!is_dir($p)) continue;
        if (!is_file("$p/index.html") && !is_file("$p/index.php") && !is_file("$p/index.htm")) continue;
        $sites[] = $d;
    }
    natcasesort($sites);
    return array_values($sites);
}
function site_title(string $dir): string {
    foreach (['index.html', 'index.htm', 'index.php'] as $f) {
        if (!is_file("$dir/$f")) continue;
        $s = (string)@file_get_contents("$dir/$f", false, null, 0, 20000);
        if (preg_match('#<title>(.*?)</title>#is', $s, $m)) return trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES, 'UTF-8'));
    }
    return '';
}
function split_htaccess(string $txt): array {
    $s = strpos($txt, MARK_START); $e = strpos($txt, MARK_END);
    if ($s === false || $e === false || $e < $s) return ['', $txt];
    $eol = strpos($txt, "\n", $e); $end = $eol === false ? strlen($txt) : $eol + 1;
    return [substr($txt, $s, $end - $s), substr($txt, 0, $s) . substr($txt, $end)];
}
function not_local_cond(array $ips): string {
    $c = "! -R '127.0.0.0/8' && ! -R '::1/128'";
    foreach ($ips as $ip) $c .= " && ! -R '" . $ip . "/32'";
    return $c;
}
function build_block(bool $disabled, array $ips): string {
    $nl = "\r\n";
    $b = MARK_START . ' (gere automatiquement par http://localhost/' . PANEL . '/ : ne pas modifier)' . $nl
       . '# Administration : uniquement sur le PC serveur' . $nl
       . '<FilesMatch "^admin.*\.(php|html|js|css)$">' . $nl
       . '  Require local' . $nl
       . '  ErrorDocument 403 /' . PANEL . '/admin-local.html' . $nl
       . '</FilesMatch>' . $nl;
    if ($disabled) {
        $b .= '# Site DESACTIVE : seul le PC serveur y accede' . $nl
            . '<If "' . not_local_cond($ips) . '">' . $nl
            . '  Require all denied' . $nl
            . '  ErrorDocument 403 /' . PANEL . '/desactive.html' . $nl
            . '</If>' . $nl;
    }
    return $b . MARK_END . $nl;
}
function site_state(string $dir): array {
    $f = "$dir/.htaccess";
    $txt = is_file($f) ? (string)@file_get_contents($f) : '';
    [$block] = split_htaccess($txt);
    return ['block' => $block, 'disabled' => $block !== '' && strpos($block, '<If ') !== false];
}
function put_block(string $f, string $block, string $default = ''): bool {
    $txt = is_file($f) ? (string)@file_get_contents($f) : '';
    if ($txt !== '' && !is_file("$f.avant-lan-admin") && strpos($txt, MARK_START) === false) @copy($f, "$f.avant-lan-admin");
    [, $rest] = split_htaccess($txt);
    if (trim($rest) === '') $rest = $default;
    $new = $block . ltrim($rest, "\r\n");
    if ($new === $txt) return true;
    if ($new === '') return !is_file($f) || @unlink($f);
    return @file_put_contents($f, $new, LOCK_EX) !== false;
}
function write_state(string $dir, bool $disabled, array $ips): bool {
    return put_block("$dir/.htaccess", build_block($disabled, $ips), "Require all granted\r\n");
}
/* site par défaut : http://<IP>/ redirige les autres PC (ce PC garde la page d'accueil de WAMP) */
function root_block(string $site, array $ips): string {
    if ($site === '') return '';
    $nl = "\r\n";
    return MARK_START . ' (gere automatiquement par http://localhost/' . PANEL . '/ : ne pas modifier)' . $nl
        . '# Site par defaut : http://<adresse du serveur>/ ouvre /' . $site . '/ sur les autres PC' . $nl
        . '<If "%{REQUEST_URI} =~ m#^/(index\.php)?$# && ' . not_local_cond($ips) . '">' . $nl
        . '  RedirectMatch 302 ^/(index\.php)?$ /' . rawurlencode($site) . '/' . $nl
        . '</If>' . $nl
        . MARK_END . $nl;
}
function current_root_site(string $www): string {
    $f = "$www/.htaccess";
    [$block] = split_htaccess(is_file($f) ? (string)@file_get_contents($f) : '');
    return preg_match('#RedirectMatch 302 \S+ /([^/\s]+)/#', $block, $m) ? rawurldecode($m[1]) : '';
}
/* page affichée aux joueurs quand un site est désactivé (message personnalisable) */
function disabled_page(string $msg): string {
    $tpl = (string)@file_get_contents(__DIR__ . '/desactive.html');
    $inner = $msg !== '' ? '<p class="msg">' . nl2br(h($msg)) . '</p>' : '';
    return (string)preg_replace('#<!--msg-->.*?<!--/msg-->#s', '<!--msg-->' . $inner . '<!--/msg-->', $tpl, 1);
}
function sync_disabled_page(string $msg): void {
    $f = __DIR__ . '/desactive.html';
    $cur = (string)@file_get_contents($f);
    if (strpos($cur, '<!--msg-->') === false) return;
    $new = disabled_page($msg);
    if ($new !== $cur) @file_put_contents($f, $new, LOCK_EX);
}

/* ---------- appareils connectés : journal d'accès d'Apache (WAMP : logs/access.log) ---------- */
function access_log_file(string $www): string {
    $cands = [dirname($www) . '/logs/access.log', dirname($www) . '/logs/access_log'];
    foreach ($cands as $c) if (is_file($c) && is_readable($c)) return $c;
    return '';
}
function connected_devices(string $file, array $own): array {
    if ($file === '') return [];
    $fp = @fopen($file, 'rb');
    if (!$fp) return [];
    $size = (int)@filesize($file);
    $len = min($size, 1048576);
    if ($len <= 0) { fclose($fp); return []; }
    if ($size > $len) fseek($fp, $size - $len);
    $chunk = (string)fread($fp, $len);
    fclose($fp);
    $since = time() - ACTIVE_MINUTES * 60;
    $dev = [];
    foreach (explode("\n", $chunk) as $line) {
        if (!preg_match('#^(\S+) \S+ \S+ \[([^\]]+)\] "(?:GET|POST|HEAD) (\S+)#', $line, $m)) continue;
        $ip = norm_ip($m[1]);
        if (is_local_ip($ip, $own)) continue;
        $dt = DateTime::createFromFormat('d/M/Y:H:i:s O', $m[2]);
        if (!$dt || $dt->getTimestamp() < $since) continue;
        $site = '';
        if (preg_match('#^/([^/?]+)/#', $m[3], $s)) $site = rawurldecode($s[1]);
        $d = $dev[$ip] ?? ['ip' => $ip, 'n' => 0, 'last' => 0, 'site' => ''];
        $d['n']++;
        if ($dt->getTimestamp() >= $d['last']) { $d['last'] = $dt->getTimestamp(); if ($site !== '' && $site !== PANEL) $d['site'] = $site; }
        $dev[$ip] = $d;
    }
    uasort($dev, function ($a, $b) { return $b['last'] <=> $a['last']; });
    return array_values($dev);
}
function ago(int $t): string {
    $d = max(0, time() - $t);
    if ($d < 60) return 'à l’instant';
    return 'il y a ' . floor($d / 60) . ' min';
}
function devices_html(array $dev, string $logFile): string {
    if ($logFile === '') return '<p class="muted">Journal d’Apache introuvable (<code>wamp64\logs\access.log</code>) : liste indisponible.</p>';
    if (!$dev) return '<p class="muted">Aucun autre appareil n’a ouvert un site depuis ' . ACTIVE_MINUTES . ' minutes.</p>';
    $o = '<div class="devs">';
    foreach ($dev as $d) {
        $o .= '<div class="dev"><span class="dot"></span><code>' . h($d['ip']) . '</code><span class="muted">' . h(ago($d['last'])) . '</span>'
            . ($d['site'] !== '' ? '<span class="tag">' . h($d['site']) . '</span>' : '') . '<span class="muted small">' . (int)$d['n'] . ' requête' . ($d['n'] > 1 ? 's' : '') . '</span></div>';
    }
    return $o . '</div>';
}

/* ---------- sauvegarde des données d'un site ---------- */
function zip_dir_stream(string $dir, string $name): bool {
    if (!class_exists('ZipArchive') || !is_dir($dir)) return false;
    $tmp = tempnam(sys_get_temp_dir(), 'lan');
    $z = new ZipArchive();
    if ($z->open($tmp, ZipArchive::OVERWRITE) !== true) return false;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) { if ($f->isFile()) $z->addFile($f->getPathname(), ltrim(str_replace('\\', '/', substr($f->getPathname(), strlen($dir))), '/')); }
    $z->close();
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . filesize($tmp));
    readfile($tmp);
    @unlink($tmp);
    return true;
}
function dir_size(string $dir): int {
    if (!is_dir($dir)) return 0;
    $n = 0;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) if ($f->isFile()) $n += $f->getSize();
    return $n;
}
function human(float $b): string {
    foreach (['o', 'Ko', 'Mo', 'Go', 'To'] as $u) { if ($b < 1024 || $u === 'To') return ($u === 'o' ? (string)(int)$b : number_format($b, 1, ',', ' ')) . ' ' . $u; $b /= 1024; }
    return '';
}

/* ---------- jeux sur les disques : catalogue des sites + analyse ---------- */
const GAME_ARCHIVES = ['zip', 'rar', '7z', 'iso', 'tar', 'gz', 'tgz', 'bz2', 'xz', 'cab'];
const GAME_INSTALLERS = ['exe', 'msi'];
const SKIP_DIRS = ['windows', 'program files', 'program files (x86)', 'programdata', '$recycle.bin', 'system volume information',
    'recovery', 'perflogs', 'msocache', 'appdata', '$windows.~bt', '$windows.~ws', 'windows.old', '$sysreset', '$winreagent',
    'documents and settings', 'config.msi', 'node_modules', '.git', 'wamp64', 'wamp', 'proc', 'sys', 'dev', 'run'];
const STOP_WORDS = ['the', 'of', 'a', 'an', 'de', 'du', 'des', 'le', 'la', 'les', 'et', 'and', 'pilote', 'edition'];

function slug_id(string $s): string {
    $s = strtolower(strtr($s, ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'à' => 'a', 'â' => 'a', 'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ù' => 'u', 'û' => 'u', 'ç' => 'c', 'É' => 'e']));
    return trim((string)preg_replace('/[^a-z0-9]+/', '-', $s), '-');
}
/** Mots d'un nom de jeu ou de fichier : « Age.of.Empires.II.HD » -> age of empires 2 hd */
function name_tokens(string $s): array {
    $s = html_entity_decode($s, ENT_QUOTES, 'UTF-8');
    $s = (string)preg_replace('/([a-z])([A-Z])/', '$1 $2', $s);
    $s = slug_id($s);
    $s = (string)preg_replace('/([a-z])([0-9])|([0-9])([a-z])/', '$1$3-$2$4', $s);
    $s = (string)preg_replace('/([a-z])([0-9])|([0-9])([a-z])/', '$1$3-$2$4', $s);
    $roman = ['ii' => '2', 'iii' => '3', 'iv' => '4', 'vi' => '6', 'vii' => '7', 'viii' => '8', 'ix' => '9'];
    $out = [];
    foreach (explode('-', $s) as $t) if ($t !== '') $out[] = $roman[$t] ?? $t;
    return $out;
}
/** Jeux et utilitaires proposés par les sites (cartes de index.html). */
function games_catalog(string $www, array $sites): array {
    $cat = [];
    foreach ($sites as $site) {
        $html = (string)@file_get_contents("$www/$site/index.html");
        if ($html === '') continue;
        $cards = preg_split('/<div class="game-card[ "]/', $html); array_shift($cards);
        foreach ($cards as $c) {
            if (!preg_match('/class="[^"]*btn-download/', $c)) continue;
            preg_match('/data-name="([^"]*)"/', $c, $dn);
            preg_match('/<h2[^>]*>(.*?)<\/h2>/s', $c, $h2);
            $name = trim(html_entity_decode(strip_tags($h2[1] ?? ($dn[1] ?? '')), ENT_QUOTES, 'UTF-8'));
            if ($name === '') continue;
            $expect = '';
            if (preg_match('/href="fiches\/([a-z0-9._-]+)\.html"/', $c, $m)) {
                $id = $m[1]; $kind = 'jeu';
                $fiche = (string)@file_get_contents("$www/$site/fiches/$id.html");
                if (preg_match('/récupérer <code>([^<]+)<\/code>/u', $fiche, $e)) $expect = html_entity_decode($e[1], ENT_QUOTES, 'UTF-8');
            } else { $id = 'util-' . slug_id(html_entity_decode($dn[1] ?? $name, ENT_QUOTES, 'UTF-8')); $kind = 'utilitaire'; }
            $size = preg_match('/data-size="(\d+)"/', $c, $sz) ? (int)$sz[1] : 0;
            $main = preg_split('/\s*[:–]\s*|\s+-\s+/u', $name)[0];
            $req = array_values(array_diff(name_tokens($main), STOP_WORDS)) ?: name_tokens($name);
            if ($kind !== 'jeu') { $w = array_values(array_filter($req, function ($t) { return !ctype_digit($t); })); if ($w) $req = $w; }   // « Winrar 5.30 » : la version est facultative
            if (isset($cat[$id])) { $cat[$id]['sites'][] = $site; continue; }
            $cat[$id] = ['id' => $id, 'name' => $name, 'kind' => $kind, 'size' => $size, 'expect' => $expect, 'req' => array_values(array_unique($req)), 'sites' => [$site]];
        }
    }
    uasort($cat, function ($a, $b) { return [$a['kind'] !== 'jeu', strtolower($a['name'])] <=> [$b['kind'] !== 'jeu', strtolower($b['name'])]; });
    return $cat;
}
function list_drives(): array {
    if (DIRECTORY_SEPARATOR !== '\\') return [];
    $d = [];
    foreach (range('C', 'Z') as $l) if (@is_dir("$l:\\")) $d[] = $l;
    return $d;
}
function scan_roots(array $conf): array {
    $roots = [];
    $drives = list_drives();
    $sel = is_array($conf['scan_drives'] ?? null) ? $conf['scan_drives'] : $drives;
    foreach ($drives as $l) if (in_array($l, $sel, true)) $roots[] = "$l:\\";
    foreach ((array)($conf['scan_folders'] ?? []) as $f) if ($f !== '' && @is_dir($f)) $roots[] = $f;
    return array_values(array_unique($roots));
}
/** Parcourt les dossiers et associe à chaque jeu son archive (nom attendu, taille exacte ou nom du jeu). */
function scan_games(array $roots, array $cat, int $maxDepth = 7, int $maxSeconds = 600): array {
    $t0 = microtime(true); $visited = 0; $cands = [];
    $bySize = []; $byExpect = [];
    foreach ($cat as $g) { if ($g['size'] > 0) $bySize[$g['size']][] = $g['id']; if ($g['expect'] !== '') $byExpect[strtolower($g['expect'])][] = $g['id']; }
    $stack = [];
    foreach ($roots as $r) $stack[] = [rtrim($r, '/\\'), 0];
    while ($stack) {
        if (microtime(true) - $t0 > $maxSeconds) break;
        [$dir, $depth] = array_pop($stack);
        $h = @opendir($dir === '' || substr($dir, -1) === ':' ? $dir . DIRECTORY_SEPARATOR : $dir);
        if (!$h) continue;
        $parent = name_tokens(basename(str_replace('\\', '/', $dir)));
        while (($e = readdir($h)) !== false) {
            if ($e === '.' || $e === '..') continue;
            $visited++;
            $p = $dir . DIRECTORY_SEPARATOR . $e;
            $dot = strrpos($e, '.');
            $ext = $dot === false ? '' : strtolower(substr($e, $dot + 1));
            $isArch = in_array($ext, GAME_ARCHIVES, true); $isInst = in_array($ext, GAME_INSTALLERS, true);
            if (!$isArch && !$isInst) {
                if ($depth < $maxDepth && $e[0] !== '.' && $e[0] !== '$' && !in_array(strtolower($e), SKIP_DIRS, true) && @is_dir($p) && !@is_link($p)) $stack[] = [$p, $depth + 1];
                continue;
            }
            if (preg_match('/\.part0*[2-9]\d*\.rar$|\.part\d*[1-9]\d+\.rar$/i', $e)) continue;    // suites d'archives en plusieurs parties
            $base = $dot === false ? $e : substr($e, 0, $dot);
            $hits = [];
            foreach ($byExpect[strtolower($e)] ?? [] as $id) $hits[$id] = 100;
            $size = null;
            if ($isArch) {
                $size = @filesize($p);
                if ($size !== false && $size > 0) foreach ($bySize[$size] ?? [] as $id) $hits[$id] = max($hits[$id] ?? 0, 90);
            }
            $ft = name_tokens($base); $all = array_merge($ft, $parent);
            $best = 0; $tok = [];
            foreach ($cat as $g) {
                if (!$g['req']) continue;
                if ($isInst && $g['kind'] === 'jeu' && !preg_match('/setup|install|repack/i', $e) && !isset($hits[$g['id']])) continue;
                $inName = !array_diff($g['req'], $ft); $inAll = $inName || !array_diff($g['req'], $all);
                if (!$inAll) continue;
                $n = count($g['req']);
                if ($n > $best) { $best = $n; $tok = []; }
                if ($n === $best) $tok[$g['id']] = ($inName ? 50 : 35) + min(20, 4 * $n) - ($isInst ? 5 : 0);
            }
            foreach ($tok as $id => $sc) $hits[$id] = max($hits[$id] ?? 0, $sc);
            if (!$hits) continue;
            if ($size === null) $size = @filesize($p);
            if (!$size || $size < 20480) continue;
            foreach ($hits as $id => $sc) {
                $want = $cat[$id]['size'];
                $close = $want > 0 ? 10 - min(10, (int)(abs($size - $want) / max(1, $want) * 20)) : 0;
                $cands[$id][] = ['path' => $p, 'size' => $size, 'score' => $sc + $close, 'how' => $sc >= 100 ? 'nom attendu' : ($sc >= 90 ? 'taille exacte' : 'nom du jeu')];
            }
        }
        closedir($h);
    }
    $found = [];
    foreach ($cands as $id => $l) {
        usort($l, function ($a, $b) { return $b['score'] <=> $a['score']; });
        $found[$id] = ['path' => $l[0]['path'], 'size' => $l[0]['size'], 'how' => $l[0]['how'], 'manual' => false];
    }
    return ['games' => $found, 'visited' => $visited, 'duration' => round(microtime(true) - $t0, 1), 'complete' => !$stack];
}

/* ---------- 3. remise à niveau à chaque ouverture ---------- */
$sites = list_sites($WWW);
$conf = config($CONF);
$errors = [];
foreach ($sites as $s) {
    $st = site_state("$WWW/$s");
    if ($st['block'] !== build_block($st['disabled'], $ips) && !write_state("$WWW/$s", $st['disabled'], $ips)) $errors[] = "Impossible d’écrire $s/.htaccess (droits du dossier ?).";
}
if ($conf['default_site'] !== '' && !in_array($conf['default_site'], $sites, true)) { $conf['default_site'] = ''; write_json($CONF, $conf); }
$rootSite = current_root_site($WWW);
$wantRoot = root_block($conf['default_site'], $ips);
[$curRoot] = split_htaccess(is_file("$WWW/.htaccess") ? (string)@file_get_contents("$WWW/.htaccess") : '');
if ($curRoot !== $wantRoot && !put_block("$WWW/.htaccess", $wantRoot)) $errors[] = 'Impossible d’écrire www/.htaccess (site par défaut).';
sync_disabled_page($conf['message']);
$logFile = access_log_file($WWW);

/* liste des appareils rafraîchie en direct */
if (($_GET['part'] ?? '') === 'devices') {
    $dev = connected_devices($logFile, $ips);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['n' => count($dev), 'html' => devices_html($dev, $logFile)], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ---------- 4. actions (POST + jeton anti-rejeu) ---------- */
session_name('lanadmin');
session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Strict', 'cookie_path' => '/' . PANEL . '/', 'use_strict_mode' => true]);
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
$flash = $_SESSION['flash'] ?? null; unset($_SESSION['flash']);
$say = function (string $type, string $msg) { $_SESSION['flash'] = [$type, $msg]; };

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = (string)($_POST['act'] ?? '');
    $target = (string)($_POST['site'] ?? '');
    $known = in_array($target, $sites, true);
    if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        $say('err', 'Formulaire expiré : recommence.');
    } elseif ($act === 'all-off' || $act === 'all-on' || $act === 'off' || $act === 'on') {
        $todo = [];
        if ($act === 'all-off' || $act === 'all-on') { foreach ($sites as $s) $todo[$s] = $act === 'all-off'; }
        elseif ($known) $todo[$target] = $act === 'off';
        $ok = []; $ko = [];
        foreach ($todo as $s => $off) { if (write_state("$WWW/$s", $off, $ips)) $ok[] = $s; else $ko[] = $s; }
        if ($ok) {
            $verb = count($todo) > 1 ? ($act === 'all-off' ? 'Tous les sites désactivés' : 'Tous les sites réactivés')
                                     : (reset($todo) ? 'Site désactivé : ' : 'Site réactivé : ') . $ok[0];
            journal($LOG, $verb);
            $say('ok', $verb . '.');
        }
        if ($ko) $say('err', 'Échec pour : ' . implode(', ', $ko) . ' (droits d’écriture sur .htaccess ?).');
    } elseif ($act === 'default') {
        $site = $known ? $target : '';
        $conf['default_site'] = $site;
        if (write_json($CONF, $conf) && put_block("$WWW/.htaccess", root_block($site, $ips))) {
            $m = $site === '' ? 'Site par défaut retiré' : 'Site par défaut : ' . $site;
            journal($LOG, $m); $say('ok', $m . '.');
        } else $say('err', 'Impossible d’enregistrer le site par défaut (droits sur www/.htaccess ?).');
    } elseif ($act === 'message') {
        $msg = trim(str_replace("\r", '', (string)($_POST['message'] ?? '')));
        $msg = function_exists('mb_substr') ? mb_substr($msg, 0, 300) : substr($msg, 0, 300);
        $conf['message'] = $msg;
        write_json($CONF, $conf);
        sync_disabled_page($msg);
        journal($LOG, $msg === '' ? 'Message de la page « site désactivé » retiré' : 'Message de la page « site désactivé » modifié');
        $say('ok', 'Message enregistré.');
    } elseif ($act === 'backup' && $known) {
        $name = preg_replace('/[^A-Za-z0-9._-]/', '_', $target) . '-donnees-' . date('Y-m-d-His') . '.zip';
        journal($LOG, 'Sauvegarde des données : ' . $target);
        session_write_close();
        if (zip_dir_stream("$WWW/$target/data", $name)) exit;
        $say('err', 'Sauvegarde impossible (extension PHP zip absente ou dossier data vide).');
    } elseif ($act === 'scan') {
        $drives = list_drives();
        $conf['scan_drives'] = array_values(array_intersect($drives, array_map('strval', (array)($_POST['drives'] ?? []))));
        $folders = [];
        foreach (preg_split('/\r?\n/', (string)($_POST['folders'] ?? '')) as $f) {
            $f = trim($f, " \t\"'"); if ($f === '') continue;
            if (@is_dir($f)) $folders[] = $f; else $say('err', 'Dossier introuvable : ' . $f);
        }
        $conf['scan_folders'] = array_values(array_unique($folders));
        write_json($CONF, $conf);
        $roots = scan_roots($conf);
        if (!$roots) { $say('err', 'Choisis au moins un disque ou un dossier à analyser.'); }
        else {
            session_write_close(); @set_time_limit(900); @ignore_user_abort(true);
            $cat = games_catalog($WWW, $sites);
            $old = read_json($GAMES)['games'] ?? [];
            $r = scan_games($roots, $cat);
            foreach ($old as $id => $e) {                       // les choix faits à la main sont gardés
                if (!empty($e['ignored'])) $r['games'][$id] = ['ignored' => true];
                elseif (!empty($e['manual']) && @is_file((string)$e['path'])) $r['games'][$id] = $e;
            }
            write_json($GAMES, ['scanned' => time(), 'roots' => $roots, 'duration' => $r['duration'], 'visited' => $r['visited'], 'complete' => $r['complete'], 'games' => $r['games']]);
            $n = count(array_filter($r['games'], function ($e) { return !empty($e['path']); }));
            journal($LOG, "Analyse des disques : $n / " . count($cat) . ' jeux et utilitaires trouvés (' . $r['duration'] . ' s)');
            session_start();
            $say('ok', "Analyse terminée : $n / " . count($cat) . ' trouvés en ' . $r['duration'] . ' s' . ($r['complete'] ? '.' : ' (arrêtée : trop longue, ajoute plutôt les dossiers des jeux).'));
        }
    } elseif ($act === 'assoc' || $act === 'unassoc') {
        $id = (string)($_POST['game'] ?? '');
        $cat = games_catalog($WWW, $sites);
        $idx = read_json($GAMES); $idx += ['games' => []];
        if (!isset($cat[$id])) $say('err', 'Jeu inconnu.');
        elseif ($act === 'unassoc') {
            $idx['games'][$id] = ['ignored' => true];
            write_json($GAMES, $idx); journal($LOG, 'Jeu retiré des téléchargements : ' . $cat[$id]['name']);
            $say('ok', $cat[$id]['name'] . ' n’est plus proposé au téléchargement.');
        } else {
            $path = trim((string)($_POST['path'] ?? ''), " \t\"'");
            if ($path === '' || !@is_file($path)) $say('err', 'Fichier introuvable : ' . $path);
            else {
                $idx['games'][$id] = ['path' => $path, 'size' => @filesize($path), 'how' => 'choisi à la main', 'manual' => true];
                write_json($GAMES, $idx); journal($LOG, 'Fichier associé à ' . $cat[$id]['name']);
                $say('ok', 'Fichier associé à ' . $cat[$id]['name'] . '.');
            }
        }
    } elseif ($act === 'reset-code' && $known) {
        $f = "$WWW/$target/data/admin.json.php";
        if (is_file($f) && @rename($f, "$f.ancien-" . date('YmdHis'))) {
            journal($LOG, 'Code administrateur réinitialisé : ' . $target);
            $say('ok', 'Code administrateur de ' . $target . ' réinitialisé : ouvre son admin.php pour en choisir un nouveau.');
        } else $say('err', 'Réinitialisation impossible pour ' . $target . '.');
    }
    header('Location: ./');
    exit;
}

/* ---------- 5. page ---------- */
$cat = games_catalog($WWW, $sites);
$gidx = read_json($GAMES); $gidx += ['games' => [], 'scanned' => 0];
$drives = list_drives();
$selDrives = is_array($conf['scan_drives']) ? $conf['scan_drives'] : $drives;
$gFound = []; $gMissing = [];
foreach ($cat as $id => $g) {
    $e = $gidx['games'][$id] ?? null;
    if (is_array($e) && !empty($e['path']) && @is_file((string)$e['path'])) $gFound[$id] = $e + ['realsize' => @filesize((string)$e['path'])];
    else $gMissing[$id] = is_array($e) && !empty($e['ignored']) ? 'retiré à la main' : (is_array($e) && !empty($e['path']) ? 'fichier déplacé ou supprimé' : '');
}
$log = journal($LOG);
$lanIp = $ips[0] ?? '';
$active = 0; foreach ($sites as $s) if (!site_state("$WWW/$s")['disabled']) $active++;
$devices = connected_devices($logFile, $ips);
$free = @disk_free_space($WWW); $total = @disk_total_space($WWW);
$csrf = h($_SESSION['csrf']);
$hidden = '<input type="hidden" name="csrf" value="' . $csrf . '">';
?><!DOCTYPE html>
<html lang="fr"><head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="theme-color" content="#0b0e14">
<title>Panneau LAN — sites du serveur</title>
<style>
:root{--bg:#0b0e14;--card:#12161f;--card2:#171c27;--line:#232a37;--line2:#2f3848;--text:#e6e9ef;--muted:#8b93a5;--faint:#5d6576;
--accent:#7aa2ff;--ink:#0b1020;--ok:#4ade80;--warn:#fbbf24;--err:#f87171;
--sans:"Segoe UI Variable","Segoe UI",system-ui,-apple-system,Roboto,Arial,sans-serif;--mono:"Cascadia Code","Cascadia Mono",Consolas,Menlo,monospace;color-scheme:dark}
html[data-theme=light]{--bg:#f6f7f9;--card:#fff;--card2:#f1f3f6;--line:#e2e6ec;--line2:#d3d9e2;--text:#111827;--muted:#566072;--faint:#8a93a3;--accent:#3b63f6;--ink:#fff;--ok:#16a34a;--warn:#b7791f;--err:#dc2626;color-scheme:light}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;color:var(--text);font:15px/1.55 var(--sans);-webkit-font-smoothing:antialiased;
background:radial-gradient(ellipse 70% 40% at 50% -12%,color-mix(in srgb,var(--accent) 10%,transparent),transparent 70%),radial-gradient(color-mix(in srgb,var(--text) 6%,transparent) 1px,transparent 1px) 0 0/24px 24px,var(--bg);background-attachment:fixed}
code{font:12.5px var(--mono)}
.top{position:sticky;top:0;z-index:5;display:flex;align-items:center;gap:12px;padding:12px 24px;background:color-mix(in srgb,var(--bg) 88%,transparent);backdrop-filter:blur(10px);border-bottom:1px solid var(--line)}
.logo{width:30px;height:30px;border-radius:8px;background:var(--accent);color:var(--ink);display:grid;place-items:center}
.brand{font:700 15px var(--mono)}.brand span{color:var(--accent)}
.pill{padding:2px 8px;border:1px solid var(--line2);border-radius:999px;font:600 11px var(--mono);color:var(--muted)}
.sp{flex:1}
.nav{display:flex;gap:4px}.nav a{padding:6px 10px;border-radius:7px;color:var(--muted);text-decoration:none;font-size:13.5px}.nav a:hover{background:var(--card2);color:var(--text)}
.tbtn{width:34px;height:34px;border:1px solid var(--line2);border-radius:8px;background:var(--card);color:var(--muted);cursor:pointer;display:grid;place-items:center}
.wrap{max-width:1040px;margin:0 auto;padding:34px 24px 70px}
.path{font:12px var(--mono);color:var(--faint);margin-bottom:8px}
h1{margin:0;font-size:clamp(26px,3vw,32px);letter-spacing:-.025em}
.sub{font:13px var(--mono);color:var(--muted);margin:8px 0 24px}.sub:before{content:"// ";color:var(--accent)}
.note{padding:14px 16px;margin-bottom:22px;border:1px solid color-mix(in srgb,var(--accent) 25%,transparent);border-left:3px solid var(--accent);border-radius:8px;background:color-mix(in srgb,var(--accent) 6%,transparent);color:var(--muted);font-size:14px}
.note b{color:var(--text)}
.flash{padding:12px 16px;border-radius:8px;margin-bottom:18px;border:1px solid;font-weight:600}
.flash.ok{color:var(--ok);border-color:color-mix(in srgb,var(--ok) 40%,transparent);background:color-mix(in srgb,var(--ok) 8%,transparent)}
.flash.err{color:var(--err);border-color:color-mix(in srgb,var(--err) 40%,transparent);background:color-mix(in srgb,var(--err) 8%,transparent)}
.stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin-bottom:28px}
.stat{padding:14px 16px;background:var(--card);border:1px solid var(--line);border-radius:10px}
.stat b{display:block;font:700 22px var(--mono)}.stat span{font-size:12.5px;color:var(--muted)}
.bar{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:14px}
.bar .count{font:13px var(--mono);color:var(--muted);flex:1}.bar .count b{color:var(--text)}
.list{display:grid;gap:12px}
.site{display:grid;grid-template-columns:auto minmax(0,1fr) auto;gap:16px;align-items:center;padding:16px 18px;background:var(--card);border:1px solid var(--line);border-radius:10px;transition:border-color .15s}
.site:hover{border-color:var(--line2)}
.site.off{background:var(--card2)}
.dot{width:10px;height:10px;border-radius:50%;background:var(--ok);box-shadow:0 0 0 4px color-mix(in srgb,var(--ok) 15%,transparent);flex:none}
.site.off .dot{background:var(--faint);box-shadow:none}
.name{font-weight:650;font-size:16px}.name small{font:12px var(--mono);color:var(--muted);margin-left:8px;font-weight:400}
.meta{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-top:6px;font:12px var(--mono);color:var(--muted)}
.meta a{color:var(--accent);text-decoration:none}.meta a:hover{text-decoration:underline}
.tag{padding:1px 7px;border-radius:6px;border:1px solid var(--line2);font:12px var(--mono)}
.tag.on{color:var(--ok);border-color:color-mix(in srgb,var(--ok) 40%,transparent)}
.tag.off{color:var(--warn);border-color:color-mix(in srgb,var(--warn) 45%,transparent)}
.tag.def{color:var(--accent);border-color:color-mix(in srgb,var(--accent) 45%,transparent)}
.acts{display:flex;gap:8px;align-items:center}
.more{position:relative}.more summary{list-style:none;cursor:pointer;width:38px;height:38px;border:1px solid var(--line2);border-radius:8px;display:grid;place-items:center;color:var(--muted)}
.more summary::-webkit-details-marker{display:none}.more[open] summary{border-color:var(--accent);color:var(--accent)}
.menu{position:absolute;right:0;top:44px;z-index:3;min-width:250px;padding:6px;background:var(--card);border:1px solid var(--line2);border-radius:10px;box-shadow:0 12px 30px rgba(0,0,0,.35)}
.menu button,.menu a{display:block;width:100%;text-align:left;padding:9px 10px;border:0;border-radius:7px;background:none;color:var(--text);font:14px var(--sans);cursor:pointer;text-decoration:none}
.menu button:hover,.menu a:hover{background:var(--card2)}.menu .danger{color:var(--err)}.menu small{display:block;color:var(--muted);font-size:12px}
.btn{display:inline-flex;align-items:center;gap:7px;min-height:38px;padding:8px 16px;border-radius:8px;border:1px solid var(--accent);background:var(--accent);color:var(--ink);font:600 14px var(--sans);cursor:pointer;white-space:nowrap;text-decoration:none}
.btn:hover{filter:brightness(1.08)}
.btn.ghost{background:transparent;border-color:var(--line2);color:var(--text)}
.btn.ghost:hover{background:var(--card2);filter:none}
.btn.warn{background:transparent;border-color:color-mix(in srgb,var(--warn) 55%,transparent);color:var(--warn)}
.btn.warn:hover{background:color-mix(in srgb,var(--warn) 10%,transparent);filter:none}
.btn.sm{min-height:32px;padding:5px 11px;font-size:13px}
form{margin:0}
.empty{padding:40px;text-align:center;border:1px dashed var(--line2);border-radius:10px;color:var(--muted)}
h2{font-size:17px;margin:40px 0 6px;scroll-margin-top:70px}
.lead{color:var(--muted);font-size:14px;margin:0 0 14px}
.card{padding:18px;background:var(--card);border:1px solid var(--line);border-radius:10px}
.grid2{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
.addr{display:flex;align-items:center;gap:10px;flex-wrap:wrap;padding:10px 12px;border:1px solid var(--line);border-radius:8px;background:var(--card2);margin-bottom:8px}
.addr code{font-size:14px;flex:1;word-break:break-all}
select,textarea{width:100%;padding:9px 11px;border-radius:8px;border:1px solid var(--line2);background:var(--card2);color:var(--text);font:14px var(--sans)}
textarea{min-height:84px;resize:vertical}
.row{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-top:10px}
.devs{display:grid;gap:8px}.dev{display:flex;align-items:center;gap:12px;flex-wrap:wrap;padding:10px 12px;border:1px solid var(--line);border-radius:8px;background:var(--card)}
.dev code{font-size:14px;min-width:120px}
.muted{color:var(--muted)}.small{font-size:12.5px}
dl.info{display:grid;grid-template-columns:auto 1fr;gap:6px 18px;margin:0;font-size:14px}dl.info dt{color:var(--muted)}dl.info dd{margin:0;font-family:var(--mono);font-size:13px}
.log{border:1px solid var(--line);border-radius:10px;background:var(--card);overflow:hidden}
.log div{display:flex;gap:14px;padding:9px 14px;border-top:1px solid var(--line);font-size:13.5px}.log div:first-child{border-top:0}
.log time{font:12px var(--mono);color:var(--muted);white-space:nowrap}
.chk{display:inline-flex;align-items:center;gap:7px;padding:8px 12px;border:1px solid var(--line2);border-radius:8px;background:var(--card2);cursor:pointer}
.glist summary{cursor:pointer;list-style:none}.glist summary::-webkit-details-marker{display:none}.glist summary:before{content:"▸ ";color:var(--accent)}.glist[open] summary:before{content:"▾ "}
.grow{display:flex;align-items:center;gap:12px;padding:10px 0;border-top:1px solid var(--line)}.glist summary+.grow{border-top:0;margin-top:8px}
.gname{flex:1;min-width:0}.gname code{word-break:break-all}.dot.off{background:var(--faint);box-shadow:none}
.assoc{display:flex;gap:8px;flex:0 1 380px}.assoc input{flex:1;min-width:0;padding:7px 10px;border-radius:8px;border:1px solid var(--line2);background:var(--card2);color:var(--text);font:13px var(--mono)}
@media(max-width:640px){.grow{flex-wrap:wrap}.assoc{flex:1 1 100%}}
@media(max-width:760px){.stats{grid-template-columns:repeat(2,minmax(0,1fr))}.grid2{grid-template-columns:1fr}.nav{display:none}}
@media(max-width:640px){.site{grid-template-columns:auto 1fr}.site .acts{grid-column:1/-1}.site .acts form:first-child{flex:1}.site .acts .btn{width:100%;justify-content:center}.top{padding:10px 14px}.wrap{padding:26px 16px 60px}}
</style>
<script>try{if(localStorage.getItem('annoeulan-theme')==='light')document.documentElement.setAttribute('data-theme','light')}catch(e){}</script>
</head><body>
<div class="top">
  <div class="logo"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="6" rx="1.5"/><rect x="3" y="14" width="18" height="6" rx="1.5"/><line x1="7" y1="7" x2="7.01" y2="7"/><line x1="7" y1="17" x2="7.01" y2="17"/></svg></div>
  <div class="brand">lan<span>-admin</span></div><span class="pill">PC serveur</span>
  <div class="sp"></div>
  <nav class="nav"><a href="#sites">Sites</a><a href="#jeux">Jeux</a><a href="#acces">Accès joueurs</a><a href="#appareils">Appareils</a><a href="#serveur">Serveur</a></nav>
  <button class="tbtn" type="button" title="Mode clair / sombre" onclick="var d=document.documentElement,l=d.getAttribute('data-theme')!=='light';if(l)d.setAttribute('data-theme','light');else d.removeAttribute('data-theme');try{localStorage.setItem('annoeulan-theme',l?'light':'dark')}catch(e){}">
    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></svg>
  </button>
</div>
<div class="wrap">
  <div class="path">~/wamp64/www</div>
  <h1>Panneau du serveur LAN</h1>
  <p class="sub"><?= count($sites) ?> site<?= count($sites) > 1 ? 's' : '' ?> · <?= $active ?> en ligne · <?= count($devices) ?> appareil<?= count($devices) > 1 ? 's' : '' ?> connecté<?= count($devices) > 1 ? 's' : '' ?></p>

  <?php foreach ($errors as $e): ?><div class="flash err"><?= h($e) ?></div><?php endforeach; ?>
  <?php if ($flash): ?><div class="flash <?= h($flash[0]) ?>"><?= h($flash[1]) ?></div><?php endif; ?>

  <div class="stats">
    <div class="stat"><b><?= $active ?>/<?= count($sites) ?></b><span>sites accessibles aux joueurs</span></div>
    <div class="stat"><b id="dev-n"><?= count($devices) ?></b><span>appareils actifs (<?= ACTIVE_MINUTES ?> min)</span></div>
    <div class="stat"><b><?= $conf['default_site'] !== '' ? h($conf['default_site']) : '—' ?></b><span>site par défaut</span></div>
    <div class="stat"><b><?= $free !== false ? h(human((float)$free)) : '?' ?></b><span>libres sur le disque</span></div>
  </div>

  <div class="note">
    <b>Désactiver</b> un site le coupe pour les autres PC de la LAN : ils voient une page « site désactivé ». Ce PC le voit toujours.
    Les <b>pages d’administration</b> de chaque site ne s’ouvrent que sur ce PC (<code>http://localhost/…</code>), tout comme ce panneau.
  </div>

  <h2 id="sites">Sites</h2>
  <?php if (!$sites): ?>
    <div class="empty">Aucun site trouvé dans <code><?= h($WWW) ?></code>.</div>
  <?php else: ?>
  <div class="bar">
    <span class="count"><b><?= $active ?></b> / <?= count($sites) ?> accessibles aux joueurs</span>
    <form method="post"><?= $hidden ?><button class="btn warn" name="act" value="all-off" onclick="return confirm('Désactiver tous les sites pour les autres PC ?')">Tout désactiver</button></form>
    <form method="post"><?= $hidden ?><button class="btn ghost" name="act" value="all-on">Tout réactiver</button></form>
  </div>
  <div class="list">
  <?php foreach ($sites as $s):
      $dir = "$WWW/$s"; $st = site_state($dir); $t = site_title($dir); $off = $st['disabled'];
      $hasAdmin = is_file("$dir/admin.php"); $hasCode = is_file("$dir/data/admin.json.php"); $hasData = is_dir("$dir/data");
      $su = rawurlencode($s); ?>
    <div class="site<?= $off ? ' off' : '' ?>">
      <span class="dot" aria-hidden="true"></span>
      <div style="min-width:0">
        <div class="name"><?= h($s) ?><?php if ($t): ?><small><?= h($t) ?></small><?php endif; ?></div>
        <div class="meta">
          <span class="tag <?= $off ? 'off' : 'on' ?>"><?= $off ? 'désactivé' : 'en ligne' ?></span>
          <?php if ($conf['default_site'] === $s): ?><span class="tag def">site par défaut</span><?php endif; ?>
          <span class="tag" title="admin*.php / admin*.html réservés à ce PC">admin : PC serveur</span>
          <a href="/<?= $su ?>/" target="_blank">ouvrir ↗</a>
          <?php if ($hasAdmin): ?><a href="/<?= $su ?>/admin.php" target="_blank">administration ↗</a><?php endif; ?>
          <?php if ($hasData): ?><span>données : <?= h(human((float)dir_size("$dir/data"))) ?></span><?php endif; ?>
        </div>
      </div>
      <div class="acts">
        <form method="post"><?= $hidden ?><input type="hidden" name="site" value="<?= h($s) ?>">
          <?php if ($off): ?><button class="btn" name="act" value="on">Réactiver</button>
          <?php else: ?><button class="btn ghost" name="act" value="off">Désactiver</button><?php endif; ?>
        </form>
        <details class="more"><summary title="Plus d’options" aria-label="Plus d’options pour <?= h($s) ?>">⋯</summary>
          <div class="menu">
            <form method="post"><?= $hidden ?><input type="hidden" name="site" value="<?= h($conf['default_site'] === $s ? '' : $s) ?>">
              <button name="act" value="default"><?= $conf['default_site'] === $s ? 'Ne plus ouvrir par défaut' : 'Ouvrir par défaut' ?><small>http://<?= h($lanIp ?: 'adresse') ?>/ → ce site</small></button></form>
            <?php if ($hasData): ?>
            <form method="post"><?= $hidden ?><input type="hidden" name="site" value="<?= h($s) ?>">
              <button name="act" value="backup" <?= class_exists('ZipArchive') ? '' : 'disabled' ?>>Sauvegarder les données (.zip)<small>chat, votes, tournois, réglages<?= class_exists('ZipArchive') ? '' : ' — extension zip absente' ?></small></button></form>
            <?php endif; ?>
            <?php if ($hasCode): ?>
            <form method="post" onsubmit="return confirm('Réinitialiser le code administrateur de <?= h($s) ?> ? Un nouveau code sera demandé à la prochaine ouverture de son admin.php.')"><?= $hidden ?><input type="hidden" name="site" value="<?= h($s) ?>">
              <button class="danger" name="act" value="reset-code">Réinitialiser le code admin<small>en cas d’oubli (l’ancien est gardé en copie)</small></button></form>
            <?php endif; ?>
          </div>
        </details>
      </div>
    </div>
  <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <h2 id="jeux">Jeux sur les disques</h2>
  <p class="lead">Le site ne propose « Télécharger » que pour les jeux trouvés ici. L’analyse parcourt les disques choisis et repère l’archive de chaque jeu (nom attendu, taille exacte ou nom du jeu).</p>
  <div class="stats" style="grid-template-columns:repeat(3,minmax(0,1fr))">
    <div class="stat"><b><?= count($gFound) ?>/<?= count($cat) ?></b><span>jeux et utilitaires trouvés</span></div>
    <div class="stat"><b><?= $gidx['scanned'] ? h(date('d/m H:i', (int)$gidx['scanned'])) : '—' ?></b><span>dernière analyse<?= !empty($gidx['duration']) ? ' (' . h($gidx['duration']) . ' s)' : '' ?></span></div>
    <div class="stat"><b><?= count($gidx['roots'] ?? []) ?: '—' ?></b><span>disques / dossiers analysés</span></div>
  </div>
  <form method="post" class="card" id="scan-form"><?= $hidden ?>
    <?php if ($drives): ?>
      <b>Disques à parcourir</b>
      <div class="row">
        <?php foreach ($drives as $l): $tt = @disk_total_space("$l:\\"); $ff = @disk_free_space("$l:\\"); ?>
          <label class="chk"><input type="checkbox" name="drives[]" value="<?= h($l) ?>"<?= in_array($l, $selDrives, true) ? ' checked' : '' ?>> <b><?= h($l) ?>:</b> <span class="muted small"><?= $tt ? h(human((float)$tt)) . ' (' . h(human((float)$ff)) . ' libres)' : '' ?></span></label>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
    <label for="folders" style="display:block;margin-top:14px"><b>Dossiers en plus</b> <span class="muted small">(facultatif, un par ligne, ex. <code>E:\Jeux LAN</code>)</span></label>
    <textarea id="folders" name="folders" style="min-height:60px;margin-top:6px" placeholder="D:\Jeux"><?= h(implode("\n", (array)$conf['scan_folders'])) ?></textarea>
    <div class="row"><button class="btn" name="act" value="scan" id="scan-btn">Analyser les disques</button><span class="muted small">Peut prendre une à deux minutes. Les dossiers Windows, Program Files et WAMP sont ignorés.</span></div>
  </form>
  <?php if ($cat): ?>
  <details class="card glist" style="margin-top:12px"<?= $gFound ? ' open' : '' ?>><summary><b>Trouvés (<?= count($gFound) ?>)</b> <span class="muted small">— proposés au téléchargement</span></summary>
    <?php if (!$gFound): ?><p class="muted">Aucun pour l’instant : lance une analyse.</p><?php endif; ?>
    <?php foreach ($gFound as $id => $e): $g = $cat[$id]; ?>
      <div class="grow"><span class="dot"></span><div class="gname"><b><?= h($g['name']) ?></b><?php if ($g['kind'] !== 'jeu'): ?> <span class="tag">utilitaire</span><?php endif; ?>
        <div class="muted small"><code><?= h($e['path']) ?></code> · <?= h(human((float)$e['realsize'])) ?> · <?= h($e['how'] ?? '') ?></div></div>
        <form method="post"><?= $hidden ?><input type="hidden" name="game" value="<?= h($id) ?>"><button class="btn ghost sm" name="act" value="unassoc" title="Ne plus proposer ce fichier">Retirer</button></form></div>
    <?php endforeach; ?>
  </details>
  <details class="card glist" style="margin-top:12px"><summary><b>Non trouvés (<?= count($gMissing) ?>)</b> <span class="muted small">— « Absent du serveur » sur le site ; tu peux indiquer le fichier à la main</span></summary>
    <?php foreach ($gMissing as $id => $why): $g = $cat[$id]; ?>
      <div class="grow"><span class="dot off"></span><div class="gname"><b><?= h($g['name']) ?></b><?php if ($g['kind'] !== 'jeu'): ?> <span class="tag">utilitaire</span><?php endif; ?>
        <div class="muted small"><?= $g['expect'] !== '' ? 'fichier attendu : <code>' . h($g['expect']) . '</code>' : '' ?><?= $g['size'] ? ' · ' . h(human((float)$g['size'])) : '' ?><?= $why !== '' ? ' · ' . h($why) : '' ?></div></div>
        <form method="post" class="assoc"><?= $hidden ?><input type="hidden" name="game" value="<?= h($id) ?>"><input name="path" placeholder="Chemin du fichier, ex. D:\Jeux\<?= h($g['expect'] !== '' ? $g['expect'] : $g['name'] . '.zip') ?>" aria-label="Chemin du fichier pour <?= h($g['name']) ?>"><button class="btn ghost sm" name="act" value="assoc">Associer</button></form></div>
    <?php endforeach; ?>
  </details>
  <?php endif; ?>

  <h2 id="acces">Accès des joueurs</h2>
  <p class="lead">Adresses à donner aux joueurs (PC reliés au switch). Avec un site par défaut, l’adresse seule suffit.</p>
  <div class="grid2">
    <div class="card">
      <?php if (!$ips): ?><p class="muted">Aucune adresse réseau détectée : vérifie le câble du switch.</p><?php endif; ?>
      <?php foreach ($ips as $ip): ?>
        <?php foreach ($conf['default_site'] !== '' ? [''] : array_slice($sites, 0, 3) as $s): $u = 'http://' . $ip . '/' . ($s !== '' ? $s . '/' : ''); ?>
        <div class="addr"><code><?= h($u) ?></code><button class="btn ghost sm" type="button" data-copy="<?= h($u) ?>">Copier</button></div>
        <?php endforeach; ?>
      <?php endforeach; ?>
    </div>
    <div class="card">
      <form method="post"><?= $hidden ?>
        <label for="def"><b>Site par défaut</b></label>
        <p class="muted small" style="margin:4px 0 8px">Sur les autres PC, <code>http://<?= h($lanIp ?: 'adresse') ?>/</code> ouvre directement ce site. Ce PC garde la page d’accueil de WAMP.</p>
        <select id="def" name="site"><option value="">— aucun —</option><?php foreach ($sites as $s): ?><option value="<?= h($s) ?>"<?= $conf['default_site'] === $s ? ' selected' : '' ?>><?= h($s) ?></option><?php endforeach; ?></select>
        <div class="row"><button class="btn" name="act" value="default">Enregistrer</button></div>
      </form>
    </div>
  </div>

  <h2>Page « site désactivé »</h2>
  <p class="lead">Message ajouté sur la page que voient les joueurs quand un site est désactivé (facultatif).</p>
  <form method="post" class="card"><?= $hidden ?>
    <textarea name="message" maxlength="300" placeholder="Ex. : Pause repas jusqu’à 20 h, le site revient après !"><?= h($conf['message']) ?></textarea>
    <div class="row"><button class="btn" name="act" value="message">Enregistrer le message</button><a class="btn ghost" href="desactive.html" target="_blank">Voir la page ↗</a></div>
  </form>

  <h2 id="appareils">Appareils connectés</h2>
  <p class="lead">Autres appareils qui ont ouvert un site du serveur depuis <?= ACTIVE_MINUTES ?> minutes (mis à jour toutes les 15 s).</p>
  <div id="devices"><?= devices_html($devices, $logFile) ?></div>

  <h2 id="serveur">Serveur</h2>
  <div class="card">
    <dl class="info">
      <dt>Adresses de ce PC</dt><dd><?= $ips ? h(implode(', ', $ips)) : 'aucune' ?></dd>
      <dt>Dossier des sites</dt><dd><?= h($WWW) ?></dd>
      <dt>Apache</dt><dd><?= h(function_exists('apache_get_version') ? (string)apache_get_version() : ($_SERVER['SERVER_SOFTWARE'] ?? '?')) ?></dd>
      <dt>PHP</dt><dd><?= h(PHP_VERSION) ?> · zip <?= class_exists('ZipArchive') ? 'oui' : 'non' ?></dd>
      <dt>Disque</dt><dd><?= $free !== false && $total ? h(human((float)$free)) . ' libres sur ' . h(human((float)$total)) : '?' ?></dd>
      <dt>Heure du serveur</dt><dd><?= h(date('d/m/Y H:i')) ?></dd>
    </dl>
  </div>

  <?php if ($log): ?>
  <h2>Historique</h2>
  <div class="log"><?php foreach (array_slice($log, 0, 12) as $l): ?><div><time><?= h(date('d/m H:i', (int)$l['t'])) ?></time><span><?= h($l['m']) ?></span></div><?php endforeach; ?></div>
  <?php endif; ?>
</div>
<script>
document.addEventListener('click', function (e) {
  var b = e.target.closest('[data-copy]'); if (!b) return;
  var t = b.getAttribute('data-copy'), done = function () { var o = b.textContent; b.textContent = 'Copié ✓'; setTimeout(function () { b.textContent = o; }, 1400); };
  if (navigator.clipboard && window.isSecureContext) navigator.clipboard.writeText(t).then(done, function () {});
  else { var a = document.createElement('textarea'); a.value = t; document.body.appendChild(a); a.select(); try { document.execCommand('copy'); done(); } catch (x) {} a.remove(); }
});
document.addEventListener('click', function (e) { [].forEach.call(document.querySelectorAll('details.more[open]'), function (d) { if (!d.contains(e.target)) d.removeAttribute('open'); }); });
var sf = document.getElementById('scan-form');
if (sf) sf.addEventListener('submit', function () { var b = document.getElementById('scan-btn'); setTimeout(function () { b.disabled = true; b.textContent = 'Analyse en cours…'; }, 0); });
setInterval(function () {
  if (document.hidden) return;
  fetch('?part=devices', { cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (d) {
    document.getElementById('devices').innerHTML = d.html; document.getElementById('dev-n').textContent = d.n;
  }).catch(function () {});
}, 15000);
</script>
</body></html>
