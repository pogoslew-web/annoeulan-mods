<?php
/*
 * Panneau LAN — à ouvrir sur le PC serveur : http://localhost/lan-admin/
 *
 * - liste les sites installés dans le dossier www de WAMP, les désactive / réactive pour les autres PC ;
 * - réserve les pages d'administration de chaque site (admin*.php|html|js|css) au PC serveur ;
 * - site par défaut : http://<IP du serveur>/ ouvre directement le site choisi sur les autres PC ;
 * - appareils connectés (journal d'Apache), message de la page « site désactivé » ;
 * - sauvegarde des données d'un site (zip), réinitialisation du code administrateur d'un site ;
 * - parties ouvertes du programme « Serveurs AnnoeuLan » (dossier serveurs/ du dépôt) ;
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
    $best = (string)(read_json(__DIR__ . '/data/serveurs.json.php')['ip'] ?? '');   // celle que les serveurs de jeux donnent aux joueurs
    // la plus probable d'abord : réseau privé (DHCP ou adresse fixe), puis 169.254.1.10, puis les autres 169.254.x.x
    $rank = function ($ip) {
        if (preg_match('/^(172\.(1[6-9]|2\d|3[01])\.|192\.168\.56\.)/', $ip)) return 1;   // souvent virtuel (Hyper-V, WSL, VirtualBox)
        if (preg_match('/^(10\.|192\.168\.)/', $ip)) return 0;
        return $ip === '169.254.1.10' ? 2 : (strpos($ip, '169.254.') === 0 ? 3 : 4);
    };
    usort($ips, function ($a, $b) use ($rank, $best) { return [$a !== $best, $rank($a), $a] <=> [$b !== $best, $rank($b), $b]; });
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

// une page d'internet ne doit pas pouvoir se faire passer pour ce panneau (nom de domaine pointé sur ce PC)
$host = strtolower((string)preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost')));
if (strpos($host, '.') !== false && !is_local_ip($host, $ips) && !preg_match('/\.(local|lan|home|test|localhost)$/', $host)) {
    http_response_code(421);
    exit('Adresse non reconnue : ouvre http://localhost/lan-admin/');
}

/* ---------- 2. fichiers et état ---------- */
$WWW = dirname(__DIR__);
$DATA = __DIR__ . '/data';
$LOG = $DATA . '/journal.json.php';
$CONF = $DATA . '/config.json.php';
$GAMES = $DATA . '/jeux.json.php';      // lu aussi par les sites (lib/annoeulan.php) pour proposer les téléchargements
$SERV = $DATA . '/serveurs.json.php'; // écrit par le programme « Serveurs AnnoeuLan » : son port et son dossier de téléchargements
$SCAN = $DATA . '/analyse.json.php';    // analyse des disques en cours (reprise à chaque étape)
function scan_json(array $d): void { header('Content-Type: application/json; charset=utf-8'); echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); exit; }

function read_json(string $file): array {
    if (!is_file($file)) return [];
    $fp = @fopen($file, 'rb');
    if (!$fp) return [];
    flock($fp, LOCK_SH);                                     // jamais un fichier à moitié écrit
    $raw = preg_replace('/^<\?php exit; \?>\n/', '', (string)stream_get_contents($fp));
    fclose($fp);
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
    $c = read_json($file) + ['default_site' => '', 'message' => '', 'messages' => [], 'scan_drives' => null, 'scan_folders' => []];
    if (!is_array($c['messages'])) $c['messages'] = [];
    return $c;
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
       . '</FilesMatch>' . $nl
       . '# Pages toujours revalidees : activer / desactiver le site est vu tout de suite' . $nl
       . '<IfModule mod_headers.c>' . $nl
       . '  <FilesMatch "\.(html|php)$">' . $nl
       . '    Header set Cache-Control "no-cache"' . $nl
       . '  </FilesMatch>' . $nl
       . '</IfModule>' . $nl;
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
    $nl = "\r\n";
    $b = MARK_START . ' (gere automatiquement par http://localhost/' . PANEL . '/ : ne pas modifier)' . $nl
        . '# Adresse inconnue : page claire avec les liens vers les sites' . $nl
        . 'ErrorDocument 404 /' . PANEL . '/introuvable.html' . $nl;
    if ($site !== '') $b .= '# Site par defaut : http://<adresse du serveur>/ ouvre /' . $site . '/ sur les autres PC' . $nl
        . '<If "%{REQUEST_URI} =~ m#^/(index\.php)?$# && ' . not_local_cond($ips) . '">' . $nl
        . '  RedirectMatch 302 ^/(index\.php)?$ /' . rawurlencode($site) . '/' . $nl
        . '</If>' . $nl;
    return $b . MARK_END . $nl;
}
function current_root_site(string $www): string {
    $f = "$www/.htaccess";
    [$block] = split_htaccess(is_file($f) ? (string)@file_get_contents($f) : '');
    return preg_match('#RedirectMatch 302 \S+ /([^/\s]+)/#', $block, $m) ? rawurldecode($m[1]) : '';
}
/* pages affichées aux joueurs : « site désactivé » (message général ou propre au site, rechargement automatique)
 * et « adresse introuvable » (liens vers les sites en ligne). Régénérées seulement si leur contenu change. */
function player_page(string $title, string $path, string $icon, string $body, string $script = ''): string {
    return '<!DOCTYPE html>' . "\n" . '<html lang="fr"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">' . "\n"
        . '<title>' . h($title) . ' — Annoeu\'LAN</title>' . "\n<style>\n"
        . ':root{--bg:#0b0e14;--card:#12161f;--line:#232a37;--text:#e6e9ef;--muted:#8b93a5;--accent:#7aa2ff;--soft:rgba(122,162,255,.14);color-scheme:dark}' . "\n"
        . '@media (prefers-color-scheme:light){:root{--bg:#f6f7f9;--card:#fff;--line:#e2e6ec;--text:#111827;--muted:#566072;--accent:#3b63f6;--soft:rgba(59,99,246,.1);color-scheme:light}}' . "\n"
        . '*{box-sizing:border-box}body{margin:0;min-height:100vh;display:grid;place-items:center;padding:24px;background:var(--bg);color:var(--text);font:15px/1.6 "Segoe UI",system-ui,-apple-system,Roboto,Arial,sans-serif}' . "\n"
        . '.c{max-width:480px;width:100%;background:var(--card);border:1px solid var(--line);border-radius:12px;padding:30px 28px;text-align:center}' . "\n"
        . '.path{font:12px "Cascadia Code",Consolas,monospace;color:var(--muted);margin-bottom:14px}' . "\n"
        . '.ic{width:46px;height:46px;margin:0 auto 14px;border-radius:12px;display:grid;place-items:center;background:var(--soft);color:var(--accent)}' . "\n"
        . 'h1{font-size:22px;margin:0 0 8px;letter-spacing:-.02em}p{margin:0 0 6px;color:var(--muted)}' . "\n"
        . '.msg{margin:16px 0 0;padding:12px 14px;border-radius:8px;border:1px solid var(--line);color:var(--text);font-weight:600;text-align:left;white-space:pre-line}.msg:empty{display:none}' . "\n"
        . '.links{display:grid;gap:8px;margin-top:18px}.links a{display:block;padding:11px 14px;border-radius:9px;border:1px solid var(--line);color:var(--text);text-decoration:none;font-weight:600;text-align:left}.links a:hover{border-color:var(--accent);color:var(--accent)}.links a small{display:block;color:var(--muted);font-weight:400;font-size:12.5px}' . "\n"
        . 'button{margin-top:18px;padding:10px 18px;border-radius:8px;border:1px solid var(--line);background:transparent;color:var(--text);font:600 14px inherit;cursor:pointer}button:hover{border-color:var(--accent);color:var(--accent)}' . "\n"
        . '.wait{margin-top:14px;font-size:13px;color:var(--muted)}' . "\n</style></head><body>\n"
        . '<div class="c">' . "\n  " . '<div class="path">' . h($path) . '</div>' . "\n  " . '<div class="ic">' . $icon . '</div>' . "\n" . $body . "\n</div>\n" . $script . "</body></html>\n";
}
function disabled_page(string $msg, array $perSite): string {
    $msgs = [];
    foreach ($perSite as $site => $m) if (trim((string)$m) !== '') $msgs[(string)$site] = (string)$m;
    $body = '  <h1>Site momentanément désactivé</h1>' . "\n"
        . '  <p>L’organisateur a mis ce site en pause.</p>' . "\n"
        . '  <p>Il sera de nouveau disponible dès qu’il sera réactivé : cette page se rechargera toute seule.</p>' . "\n"
        . '  <p class="msg" id="msg">' . h($msg) . '</p>' . "\n"
        . '  <button type="button" onclick="location.reload()">Réessayer maintenant</button>' . "\n"
        . '  <p class="wait" id="wait" aria-live="polite"></p>';
    $js = "<script>\n(function(){\n"
        . "  var M=" . json_encode($msgs, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ";\n"
        . "  var site=decodeURIComponent((location.pathname.split('/')[1]||''));\n"
        . "  if(M[site]) document.getElementById('msg').textContent=M[site];\n"
        . "  var w=document.getElementById('wait'),n=0;\n"
        . "  // vérifie toutes les 10 s si le site est revenu, puis recharge la page\n"
        . "  function check(){fetch(location.href,{method:'HEAD',cache:'no-store'}).then(function(r){if(r.status!==403){w.textContent='Le site est de retour, chargement…';location.reload();}else{n++;w.textContent='Vérification automatique toutes les 10 secondes…';}}).catch(function(){});}\n"
        . "  setInterval(function(){if(!document.hidden)check();},10000);\n"
        . "})();\n</script>\n";
    return player_page('Site désactivé', '~/lan/site-desactive', '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><line x1="8" y1="12" x2="16" y2="12"/></svg>', $body, $js);
}
/** Panneau des serveurs de jeux : parties ouvertes, demandées au programme sur ce PC. */
function game_panel(string $file): array {
    $port = (int)(read_json($file)['port'] ?? 0);
    if ($port < 1024 || $port > 65535) return ['port' => 0, 'on' => false, 'servers' => []];
    $ctx = stream_context_create(['http' => ['timeout' => 1.5, 'header' => "Host: localhost:$port\r\n"]]);
    $d = null; $hds = [];
    $fp = @fopen("http://127.0.0.1:$port/api/public", 'rb', false, $ctx);
    if ($fp) {
        $hds = (array)(stream_get_meta_data($fp)['wrapper_data'] ?? []);
        $d = json_decode((string)stream_get_contents($fp, 1048576), true);
        fclose($fp);
    }
    // avant 2.1.0, le programme refusait de s'afficher dans ce panneau (et ne donnait pas sa version)
    $ver = '';
    foreach ($hds as $hd) if (stripos($hd, 'X-AnnoeuLan-Version:') === 0) $ver = trim(substr($hd, 20));
    return ['port' => $port, 'on' => is_array($d), 'nets' => is_array($d['nets'] ?? null) ? array_values(array_filter($d['nets'], function ($n) { return is_array($n) && in_array($n['kind'] ?? '', ['cable', 'wifi'], true); })) : null, 'net' => (string)($d['net'] ?? ''), 'netWarning' => (string)($d['netWarning'] ?? ''), 'old' => is_array($d) && $ver === '', 'servers' => is_array($d['servers'] ?? null) ? $d['servers'] : []];
}
/** Choix de la connexion ouverte aux joueurs : '' les deux, 'cable' ou 'wifi'. '' si tout va bien, sinon l'erreur. */
function set_net(string $file, string $net): string {
    $port = (int)(read_json($file)['port'] ?? 0);
    if ($port < 1024 || $port > 65535) return 'Les serveurs de jeux ne sont pas installés : relance installer-wamp.bat.';
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'timeout' => 8, 'ignore_errors' => true, 'content' => json_encode(['net' => $net]),
        'header' => "Host: localhost:$port\r\nX-AnnoeuLan: 1\r\nContent-Type: application/json\r\n"]]);
    $d = json_decode((string)@file_get_contents("http://127.0.0.1:$port/api/local/net", false, $ctx, 0, 65536), true);
    if (!is_array($d)) return 'Les serveurs de jeux ne sont pas lancés : double-clique sur « Panneau LAN » sur le Bureau, puis recommence.';
    return (string)($d['error'] ?? '');
}
function closed_page(): string {
    return player_page('Connexion désactivée', '~/lan/connexion', '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 8.8a15 15 0 0 1 20 0M5 12.9a10 10 0 0 1 14 0M8.5 16.4a5 5 0 0 1 7 0M12 20h.01M3 3l18 18"/></svg>',
        '  <h1>Connexion désactivée</h1>' . "\n" . '  <p>L’organisateur a désactivé cette connexion pour l’instant. Essaie l’autre : le câble du switch ou le Wi-Fi.</p>' . "\n" . '  <p>Tu es déjà sur la bonne ? Ouvre l’adresse en chiffres donnée par l’organisateur, pas le nom du PC.</p>' . "\n"
        . '  <button type="button" onclick="location.reload()">Réessayer</button>', "<script>setInterval(function(){if(!document.hidden)fetch(location.href,{method:'HEAD',cache:'no-store'}).then(function(r){if(r.status!==403)location.reload()}).catch(function(){})},10000)</script>\n");
}
const NET_NAMES = ['cable' => 'Câble', 'wifi' => 'Wi-Fi'];
function game_panel_html(array $p): string {
    if (!$p['port']) return '<p class="muted">Les serveurs de jeux ne sont pas installés : relance installer-wamp.bat.</p>';
    if (!$p['on']) return '<p class="muted">Les serveurs de jeux ne sont pas lancés : double-clique sur « Panneau LAN » sur le Bureau.</p>';
    if (!$p['servers']) return '<p class="muted">Aucune partie ouverte.</p>';
    $o = '<div class="devs">';
    foreach ($p['servers'] as $s) {
        $o .= '<div class="dev"><span class="dot"></span><div class="devwho"><b>' . h($s['name'] ?? '') . '</b><code>' . h(($s['ip'] ?? '') . (!empty($s['play']) ? '/teeworlds' : (!empty($s['port']) ? ':' . $s['port'] : ''))) . '</code></div>'
            . '<span class="tag">' . h($s['gameName'] ?? '') . '</span>' . (!empty($s['known']) ? '<span class="muted">' . (int)($s['players'] ?? 0) . (!empty($s['max']) ? ' / ' . (int)$s['max'] : '') . ' joueurs</span>' : '') . '</div>';
    }
    return $o . '</div>';
}
function notfound_page(array $links, int $port = 0): string {
    $l = '';
    foreach ($links as $site => $title) $l .= '<a href="/' . h(rawurlencode((string)$site)) . '/">' . h($title !== '' ? $title : $site) . '<small>/' . h($site) . '/</small></a>';
    $body = '  <h1>Page introuvable</h1>' . "\n"
        . '  <p>Cette adresse n’existe pas sur le serveur de la LAN. Vérifie l’orthographe, ou choisis un site :</p>' . "\n"
        . '  <div class="links">' . ($l !== '' ? $l : '<p>Aucun site n’est ouvert pour le moment.</p>') . ($port ? '<a id="jeux" href="/">Serveurs de jeux<small>parties ouvertes</small></a>' : '') . '</div>';
    return player_page('Page introuvable', '~/lan/404', '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3M8.5 11h5"/></svg>', $body, $port ? "<script>document.getElementById('jeux').href='http://'+location.hostname+':$port/'</script>\n" : '');
}
function sync_file(string $f, string $content): bool {
    if ((string)@file_get_contents($f) === $content) return true;
    return @file_put_contents($f, $content, LOCK_EX) !== false;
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
/** Registre des pseudos commun aux sites (voir al_shared_dir() dans lib/annoeulan.php des sites), '' s'il n'existe pas encore. */
function pseudos_file(string $www): string {
    foreach ([dirname($www) . '/annoeulan-donnees/pseudos.json.php', $www . '/lan-admin/data/commun/pseudos.json.php'] as $f) if (is_file($f)) return $f;
    return '';
}
/** Joueurs dans les parties des serveurs de jeux : [[server, game, players[]], …] (programme « Serveurs AnnoeuLan »). */
function game_players(string $serv): array {
    $port = (int)(read_json($serv)['port'] ?? 0);
    if ($port < 1024 || $port > 65535) return [];
    $ctx = stream_context_create(['http' => ['timeout' => 1.5, 'header' => "Host: localhost:$port\r\n"]]);
    $d = json_decode((string)@file_get_contents("http://127.0.0.1:$port/api/local/playing", false, $ctx, 0, 262144), true);
    return is_array($d) && !isset($d['error']) ? $d : [];
}
function name_key(string $n): string { return preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower(trim($n))); }
/** Pseudo(s), téléchargement en cours ou en attente, dernier jeu téléchargé et partie en cours, par adresse IP
 *  (données des sites en lecture seule, et programme des serveurs de jeux). */
function device_info(string $www, array $sites, array $cat, string $serv = ''): array {
    $info = [];
    $shared = pseudos_file($www);
    foreach ($sites as $k => $site) {
        $p = $shared !== '' ? ($k === 0 ? read_json($shared) : []) : read_json("$www/$site/data/pseudos.json.php");
        foreach ((array)($p['users'] ?? []) as $u) {
            $ip = (string)($u['ip'] ?? ''); $n = (string)($u['name'] ?? '');
            if ($ip === '' || $n === '' || ($u['seen'] ?? 0) < time() - 86400) continue;
            $info[$ip]['names'][$n] = max($info[$ip]['names'][$n] ?? 0, (int)$u['seen']);
        }
        foreach (read_json("$www/$site/data/downloads-log.json.php") as $ip => $d) {
            if (!is_array($d) || ($info[$ip]['dl']['at'] ?? 0) >= ($d['at'] ?? 0)) continue;
            $info[$ip]['dl'] = ['game' => $cat[$d['game']]['name'] ?? (string)$d['game'], 'at' => (int)$d['at']];
        }
    }
    $now = time();
    foreach ($sites as $site) {
        // téléchargements en cours (mis à jour toutes les 3 s par telecharger.php)
        foreach (read_json("$www/$site/data/dl-live.json.php") as $e) {
            if (!is_array($e) || ($e['at'] ?? 0) < $now - 15 || empty($e['ip'])) continue;
            $info[$e['ip']]['live'][] = ['game' => $cat[$e['jeu']]['name'] ?? (string)$e['jeu'], 'pct' => $e['size'] > 0 ? min(100, (int)floor($e['pos'] * 100 / $e['size'])) : 0, 'speed' => (int)$e['speed'],
                'left' => $e['speed'] > 0 ? (int)(($e['size'] - $e['pos']) / $e['speed']) : 0];
        }
        // file d'attente (rang parmi ceux qui attendent)
        $q = array_filter(read_json("$www/$site/data/dl-file.json.php"), function ($e) use ($now) { return is_array($e) && empty($e['go']) && ($e['seen'] ?? 0) >= $now - 20; });
        uasort($q, function ($a, $b) { return $a['since'] <=> $b['since']; });
        $k = 0;
        foreach ($q as $e) { $k++; $info[$e['ip']]['wait'][] = ['game' => $cat[$e['jeu']]['name'] ?? (string)$e['jeu'], 'pos' => $k]; }
    }
    foreach ($info as &$i) if (!empty($i['names'])) { arsort($i['names']); $i['names'] = array_keys($i['names']); }
    unset($i);
    // partie en cours : pseudo du site = nom dans le jeu (même écriture, sans les accents de casse ni la ponctuation)
    if ($serv !== '' && $info) {
        $who = [];
        foreach (game_players($serv) as $g) foreach ((array)($g['players'] ?? []) as $p) $who[name_key((string)$p)][] = ['game' => (string)($g['game'] ?? ''), 'server' => (string)($g['server'] ?? '')];
        if ($who) foreach ($info as &$i) foreach ((array)($i['names'] ?? []) as $n) if (isset($who[name_key($n)])) { $i['play'] = $who[name_key($n)][0]; break; }
        unset($i);
    }
    return $info;
}
function devices_html(array $dev, string $logFile, array $info = []): string {
    // un appareil qui télécharge ou attend son tour est listé même sans requête récente (un long envoi n'apparaît dans le journal qu'à la fin)
    $known = array_column($dev, 'ip');
    foreach ($info as $ip => $i) if ((!empty($i['live']) || !empty($i['wait'])) && !in_array($ip, $known, true)) $dev[] = ['ip' => $ip, 'n' => 0, 'last' => time(), 'site' => ''];
    $nl = 0; $nw = 0; $np = 0;
    foreach ($dev as $d) { $i = $info[$d['ip']] ?? []; $nl += count($i['live'] ?? []); $nw += count($i['wait'] ?? []); $np += !empty($i['play']); }
    $sum = $dev ? '<p class="muted small devsum"><b>' . $nl . '</b> téléchargement' . ($nl > 1 ? 's' : '') . ' en cours · <b>' . $nw . '</b> en attente · <b>' . $np . '</b> en partie</p>' : '';
    if ($logFile === '' && $dev) $logFile = '-';
    if ($logFile === '') return '<p class="muted">Journal d’Apache introuvable (<code>wamp64\logs\access.log</code>) : liste indisponible.</p>';
    if (!$dev) return '<p class="muted">Aucun autre appareil n’a ouvert un site depuis ' . ACTIVE_MINUTES . ' minutes.</p>';
    $o = $sum . '<div class="devs">';
    foreach ($dev as $d) {
        $i = $info[$d['ip']] ?? [];
        $o .= '<div class="dev"><span class="dot"></span><div class="devwho">' . (!empty($i['names']) ? '<b>' . h(implode(' / ', array_slice($i['names'], 0, 3))) . '</b>' : '<b class="muted">sans pseudo</b>') . '<code>' . h($d['ip']) . '</code></div>'
            . '<span class="muted">' . h(ago($d['last'])) . '</span>'
            . ($d['site'] !== '' ? '<span class="tag">' . h($d['site']) . '</span>' : '')
            . (!empty($i['play']) ? '<span class="tag play" title="' . h($i['play']['server']) . '">🎮 ' . h($i['play']['game']) . '</span>' : '')
            . implode('', array_map(function ($l) { return '<span class="tag dl live" title="Téléchargement en cours">⬇ ' . h($l['game']) . ' · ' . $l['pct'] . ' %' . ($l['speed'] > 0 ? ' · ' . round($l['speed'] / 1048576) . ' Mo/s' : '') . ($l['left'] > 0 ? ' · ' . ($l['left'] < 60 ? '< 1 min' : round($l['left'] / 60) . ' min') : '') . '<i style="width:' . $l['pct'] . '%"></i></span>'; }, $i['live'] ?? []))
            . implode('', array_map(function ($w) { return '<span class="tag wait" title="En file d’attente">⏳ ' . h($w['game']) . ' · ' . ($w['pos'] === 1 ? '1er' : $w['pos'] . 'e') . ' de la file</span>'; }, $i['wait'] ?? []))
            . (!empty($i['dl']) && empty($i['live']) ? '<span class="tag dl" title="Dernier téléchargement">⬇ ' . h($i['dl']['game']) . ' · ' . h(ago_long($i['dl']['at'])) . '</span>' : '')
            . ($d['n'] ? '<span class="muted small">' . (int)$d['n'] . ' requête' . ($d['n'] > 1 ? 's' : '') . '</span>' : '') . '</div>';
    }
    return $o . '</div>';
}
function ago_long(int $t): string { $d = max(0, time() - $t); return $d < 3600 ? ago($t) : ($d < 86400 ? 'il y a ' . floor($d / 3600) . ' h' : date('d/m H:i', $t)); }

/* ---------- sauvegarde des données d'un site ---------- */
function zip_dir_stream(string $dir, string $name, string $extra = ''): bool {
    if (!class_exists('ZipArchive') || !is_dir($dir)) return false;
    $tmp = tempnam(sys_get_temp_dir(), 'lan');
    $z = new ZipArchive();
    if ($z->open($tmp, ZipArchive::OVERWRITE) !== true) return false;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) { if ($f->isFile()) $z->addFile($f->getPathname(), ltrim(str_replace('\\', '/', substr($f->getPathname(), strlen($dir))), '/')); }
    if ($extra !== '' && is_file($extra)) $z->addFile($extra, 'registre-commun/' . basename($extra));   // pseudos de tout le serveur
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
/** Vérifications de l'état du serveur : [ok, intitulé, conseil si problème]. */
function health_checks($WWW, $sites, $ips, $free, $gFound) {
    $c = [];
    $lan = array_filter($ips, function ($ip) { return strpos($ip, '169.254.') === 0 || preg_match('/^(10|192\.168|172\.(1[6-9]|2\d|3[01]))\./', $ip); });
    $c[] = [(bool)$lan, 'Adresse sur le réseau (câble ou Wi-Fi)' . ($lan ? ' : ' . implode(', ', $lan) : ''), 'Aucune adresse : branche le câble du switch, ou connecte ce PC au Wi-Fi de la box.'];
    $dhcp = array_filter($lan, function ($ip) { return strpos($ip, '169.254.') !== 0; });
    $c[] = [!$lan || (bool)$dhcp, 'Adresse du réseau DHCP' . ($dhcp ? ' : ' . implode(', ', $dhcp) : ''), 'Seulement des adresses 169.254.x.x : ce PC n’a pas reçu d’adresse du serveur DHCP. Vérifie que le DHCP est lancé, ou donne à ce PC une adresse fixe dans le réseau du DHCP (hors de la plage distribuée).'];
    $c[] = [$free === false || $free > 5e9, 'Espace libre sur le disque' . ($free !== false ? ' : ' . human((float)$free) : ''), 'Moins de 5 Go libres : les fichiers partagés dans les commentaires risquent de manquer de place.'];
    $c[] = [class_exists('ZipArchive'), 'Extension PHP zip (sauvegardes)', 'Active « zip » dans WAMP : clic gauche sur l’icône > PHP > Extensions PHP > zip.'];
    $c[] = [function_exists('password_hash'), 'Chiffrement des codes (pseudos, admin)', 'Version de PHP trop ancienne.'];
    $pf = pseudos_file($WWW);
    $np = 0; $npin = 0;
    if ($pf !== '') foreach ((array)(read_json($pf)['users'] ?? []) as $u) if (($u['name'] ?? '') !== '') { $np++; if (!empty($u['pin'])) $npin++; }
    $c[] = [$pf !== '', 'Registre des pseudos conservé sur le serveur' . ($pf !== '' ? ' : ' . $np . ' pseudo' . ($np > 1 ? 's' : '') . ', ' . $npin . ' protégé' . ($npin > 1 ? 's' : '') . ' par un code (' . $pf . ')' : ''),
        'Il sera créé à la première visite d’un joueur. S’il n’apparaît pas, vérifie que le dossier ' . dirname($WWW) . DIRECTORY_SEPARATOR . 'annoeulan-donnees peut être créé.'];
    $ht = (string)@file_get_contents($WWW . '/.htaccess');
    $c[] = [strpos($ht, '# >>> lan-admin') !== false, 'Règles d’accès Apache installées', 'Clique sur « Réactiver » d’un site (ou relance l’installateur) pour réécrire les règles.'];
    foreach ($sites as $s) {
        $d = "$WWW/$s/data";
        if (!is_dir("$WWW/$s/api")) continue;
        $ok = (is_dir($d) || @mkdir($d, 0775, true)) && is_writable($d);
        $c[] = [$ok, 'Dossier des données de « ' . $s . ' » modifiable', 'Le site ne peut pas enregistrer (chat, votes, pseudos) : vérifie les droits du dossier ' . $d . '.'];
    }
    $n = count($gFound);
    $c[] = [$n > 0, 'Jeux trouvés sur les disques' . ($n ? ' : ' . $n : ''), 'Lance « Analyser les disques » dans l’onglet Jeux.'];
    return $c;
}
/* ---------- page Performances : journaux d'erreurs d'Apache et de PHP ---------- */
function log_files(string $www): array {
    $l = dirname($www) . '/logs';
    $pick = function (array $c) { foreach ($c as $f) if ($f !== '' && is_file($f) && is_readable($f)) return $f; return ''; };
    $php = (string)ini_get('error_log');
    return ['apache' => $pick([$l . '/apache_error.log', $l . '/error.log', $l . '/error_log']),
            'php' => $pick([$php !== '' && $php !== 'syslog' ? $php : '', $l . '/php_error.log'])];
}
function log_tail(string $file, int $bytes = 196608): array {
    $fp = @fopen($file, 'rb');
    if (!$fp) return [];
    $size = (int)@filesize($file);
    if ($size > $bytes) { fseek($fp, $size - $bytes); fgets($fp); }   // ligne coupée au début : ignorée
    $raw = (string)stream_get_contents($fp, $bytes);
    fclose($fp);
    return preg_split('/\r?\n/', $raw) ?: [];
}
function log_entries(string $src, string $file): array {
    $out = []; $last = -1;
    foreach (log_tail($file) as $line) {
        if (trim($line) === '') continue;
        $e = null;
        if ($src === 'apache' && preg_match('/^\[\w{3} (\w{3}) (\d+) ([\d:]+)(?:\.\d+)? (\d{4})\] \[([\w-]*):(\w+)\](?: \[pid [^\]]*\])?(?: \[client ([^\]]+)\])? ?(.*)$/', $line, $m)) {
            $lv = in_array($m[6], ['emerg', 'alert', 'crit', 'error'], true) ? 'error' : ($m[6] === 'warn' ? 'warn' : 'info');
            $msg = $m[8]; $kind = '';
            if (preg_match('/^AH0(1630|1797)/', $msg)) { $lv = 'info'; $kind = 'Accès bloqué (protection normale)'; }
            elseif (stripos($msg, 'not found or unable to stat') !== false || preg_match('/^AH00128/', $msg)) { $lv = 'info'; $kind = 'Page introuvable'; }
            $client = preg_replace('/:\d+$/', '', (string)$m[7]);
            $e = ['t' => (int)strtotime("$m[1] $m[2] $m[4] $m[3]"), 'lv' => $lv, 'src' => 'apache', 'msg' => $msg, 'kind' => $kind, 'who' => $client];
        } elseif ($src === 'php' && preg_match('/^\[(\d{1,2}-\w{3}-\d{4} [\d:]+)(?: ([^\]]+))?\] (?:PHP )?([A-Za-z ]+?):\s+(.*)$/', $line, $m)) {
            $t = $m[3];
            $lv = preg_match('/fatal|parse|error/i', $t) && !preg_match('/^warning/i', $t) ? 'error' : (preg_match('/warning/i', $t) ? 'warn' : 'info');
            try { $ts = (new DateTime($m[1], new DateTimeZone($m[2] !== '' && in_array($m[2], DateTimeZone::listIdentifiers(), true) ? $m[2] : 'UTC')))->getTimestamp(); } catch (Throwable $x) { $ts = (int)strtotime($m[1]); }
            $e = ['t' => $ts, 'lv' => $lv, 'src' => 'php', 'msg' => $m[4], 'kind' => $t, 'who' => ''];
        }
        if ($e) { $out[] = $e; $last = count($out) - 1; }
        elseif ($last >= 0 && strlen($out[$last]['msg']) < 2000) $out[$last]['msg'] .= "\n" . rtrim($line);   // suite d'une erreur (pile d'appels)
    }
    return array_slice($out, -300);
}
/* mesures en direct : lues dans le programme des serveurs de jeux (il mesure le PC toutes les 2 s) */
function engine_perf(string $file): ?array {
    $port = (int)(read_json($file)['port'] ?? 0);
    if ($port < 1024 || $port > 65535) return null;
    $ctx = stream_context_create(['http' => ['timeout' => 2, 'header' => "Host: localhost:$port\r\n"]]);
    $d = json_decode((string)@file_get_contents("http://127.0.0.1:$port/api/local/perf", false, $ctx, 0, 1048576), true);
    return is_array($d) && isset($d['host']) ? $d : null;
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
    $f = (string)(read_json(__DIR__ . '/data/serveurs.json.php')['partage'] ?? '');       // dossier de téléchargements du panneau des serveurs
    if ($f !== '' && @is_dir($f)) $roots[] = $f;
    foreach ((array)($conf['scan_folders'] ?? []) as $f) if ($f !== '' && @is_dir($f)) $roots[] = $f;
    return array_values(array_unique($roots));
}
/** Catalogue mis en cache (data/catalogue.json.php) : relu seulement si un index.html ou une fiche d'un site change. */
function games_catalog_cached(string $www, array $sites, string $dataDir): array {
    $sig = [];
    foreach ($sites as $site) {
        $sig[] = $site . ':' . (int)@filemtime("$www/$site/index.html");
        $m = 0; $n = 0;
        foreach (glob("$www/$site/fiches/*.html") ?: [] as $f) { $n++; $t = (int)@filemtime($f); if ($t > $m) $m = $t; }
        $sig[] = "$n:$m";
    }
    $sig = md5(implode('|', $sig));
    $f = "$dataDir/catalogue.json.php";
    $c = read_json($f);
    if (($c['sig'] ?? '') === $sig && is_array($c['cat'] ?? null)) return $c['cat'];
    $cat = games_catalog($www, $sites);
    write_json($f, ['sig' => $sig, 'at' => time(), 'cat' => $cat]);
    return $cat;
}

/* Analyse des disques par étapes : chaque appel travaille ~1 s puis rend la main (page fluide, aucune coupure de PHP).
 * L'état (dossiers restant à parcourir, meilleurs fichiers trouvés) est gardé dans data/analyse.json.php. */
const SCAN_MAX_DEPTH = 7;
function scan_new(array $roots): array {
    $stack = [];
    foreach (array_reverse($roots) as $r) $stack[] = [rtrim($r, '/\\'), 0];
    return ['roots' => $roots, 'stack' => $stack, 'visited' => 0, 'dirs' => 0, 'best' => [], 'started' => time(), 'elapsed' => 0.0, 'cur' => '', 'done' => false];
}
function scan_step(array &$st, array $cat, float $budget): void {
    $t0 = microtime(true);
    static $idx = null;
    if ($idx === null) {
        $idx = ['size' => [], 'expect' => []];
        foreach ($cat as $g) { if ($g['size'] > 0) $idx['size'][$g['size']][] = $g['id']; if ($g['expect'] !== '') $idx['expect'][strtolower($g['expect'])][] = $g['id']; }
    }
    while ($st['stack'] && microtime(true) - $t0 < $budget) {
        [$dir, $depth] = array_pop($st['stack']);
        $st['cur'] = $dir; $st['dirs']++;
        $h = @opendir($dir === '' || substr($dir, -1) === ':' ? $dir . DIRECTORY_SEPARATOR : $dir);
        if (!$h) continue;
        $parent = name_tokens(basename(str_replace('\\', '/', $dir)));
        while (($e = readdir($h)) !== false) {
            if ($e === '.' || $e === '..') continue;
            $st['visited']++;
            $p = $dir . DIRECTORY_SEPARATOR . $e;
            $dot = strrpos($e, '.');
            $ext = $dot === false ? '' : strtolower(substr($e, $dot + 1));
            $isArch = in_array($ext, GAME_ARCHIVES, true); $isInst = in_array($ext, GAME_INSTALLERS, true);
            if (!$isArch && !$isInst) {
                if ($depth < SCAN_MAX_DEPTH && $e[0] !== '.' && $e[0] !== '$' && !in_array(strtolower($e), SKIP_DIRS, true) && @is_dir($p) && !@is_link($p)) $st['stack'][] = [$p, $depth + 1];
                continue;
            }
            if (preg_match('/\.part0*[2-9]\d*\.rar$|\.part\d*[1-9]\d+\.rar$/i', $e)) continue;    // suites d'archives en plusieurs parties
            $base = $dot === false ? $e : substr($e, 0, $dot);
            $hits = [];
            foreach ($idx['expect'][strtolower($e)] ?? [] as $id) $hits[$id] = 100;
            $size = null;
            if ($isArch) {
                $size = @filesize($p);
                if ($size !== false && $size > 0) foreach ($idx['size'][$size] ?? [] as $id) $hits[$id] = max($hits[$id] ?? 0, 90);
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
                $score = $sc + $close;
                if (!isset($st['best'][$id]) || $score > $st['best'][$id]['score'])
                    $st['best'][$id] = ['path' => $p, 'size' => $size, 'score' => $score, 'how' => $sc >= 100 ? 'nom attendu' : ($sc >= 90 ? 'taille exacte' : 'nom du jeu')];
            }
        }
        closedir($h);
    }
    $st['elapsed'] += microtime(true) - $t0;
    if (!$st['stack']) { $st['done'] = true; $st['cur'] = ''; }
}
/** Fin d'analyse : enregistre l'index lu par les sites, en gardant les choix faits à la main. */
function scan_finish(array $st, string $gamesFile, bool $complete): array {
    $old = read_json($gamesFile)['games'] ?? [];
    $games = [];
    foreach ($st['best'] as $id => $b) $games[$id] = ['path' => $b['path'], 'size' => $b['size'], 'how' => $b['how'], 'manual' => false];
    foreach ($old as $id => $e) {
        if (!empty($e['ignored'])) $games[$id] = ['ignored' => true];
        elseif (!empty($e['manual']) && @is_file((string)$e['path'])) $games[$id] = $e;
    }
    $r = ['scanned' => time(), 'roots' => $st['roots'], 'duration' => round($st['elapsed'], 1), 'visited' => $st['visited'], 'complete' => $complete, 'games' => $games];
    write_json($gamesFile, $r);
    return $r;
}
/** Analyse complète en une fois (sans JavaScript). */
function scan_games(array $roots, array $cat, int $maxSeconds = 600): array {
    $st = scan_new($roots);
    $t = microtime(true);
    while (!$st['done'] && microtime(true) - $t < $maxSeconds) scan_step($st, $cat, 5.0);
    return $st;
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
$links = [];
foreach ($sites as $s) if (!site_state("$WWW/$s")['disabled']) $links[$s] = site_title("$WWW/$s");
if ($conf['default_site'] !== '' && isset($links[$conf['default_site']])) $links = [$conf['default_site'] => $links[$conf['default_site']]] + $links;
if (!sync_file(__DIR__ . '/desactive.html', disabled_page($conf['message'], array_intersect_key($conf['messages'], array_flip($sites))))) $errors[] = 'Impossible d’écrire lan-admin/desactive.html.';
sync_file(__DIR__ . '/connexion.html', closed_page());
sync_file(__DIR__ . '/introuvable.html', notfound_page($links, (int)(read_json($SERV)['port'] ?? 0)));
// clé du panneau : autorise la modération des sites (api/moderation.php) depuis cette page uniquement
$KEYF = $DATA . '/cle.json.php';
$KEY = (string)(read_json($KEYF)['key'] ?? '');
if (!preg_match('/^[a-f0-9]{64}$/', $KEY)) { $KEY = bin2hex(random_bytes(32)); write_json($KEYF, ['key' => $KEY]); }
$logFile = access_log_file($WWW);

if (($_GET['part'] ?? '') === 'serveurs') {
    header('Content-Type: application/json; charset=utf-8');
    $gp = game_panel($SERV);
    echo json_encode(['html' => game_panel_html($gp), 'on' => $gp['on'], 'old' => !empty($gp['old'])], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
/* page Performances */
if (($_GET['part'] ?? '') === 'perf') {
    header('Content-Type: application/json; charset=utf-8');
    $d = engine_perf($SERV);
    $free = @disk_free_space($WWW); $total = @disk_total_space($WWW);
    echo json_encode(['on' => $d !== null, 'perf' => $d, 'gp' => !$d ? game_panel($SERV)['on'] : true,
        'disk' => ['path' => $WWW, 'free' => $free === false ? null : $free, 'total' => $total === false ? null : $total],
        'php' => PHP_VERSION, 'mem' => memory_get_usage(true)], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
if (($_GET['part'] ?? '') === 'logs') {
    header('Content-Type: application/json; charset=utf-8');
    $files = log_files($WWW); $all = [];
    foreach ($files as $src => $f) if ($f !== '') $all = array_merge($all, log_entries($src, $f));
    usort($all, function ($a, $b) { return $b['t'] <=> $a['t']; });
    echo json_encode(['entries' => array_slice($all, 0, 400), 'files' => $files], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
    exit;
}
/* liste des appareils rafraîchie en direct */
if (($_GET['part'] ?? '') === 'devices') {
    $dev = connected_devices($logFile, $ips);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['n' => count($dev), 'html' => devices_html($dev, $logFile, device_info($WWW, $sites, games_catalog_cached($WWW, $sites, $DATA), $SERV))], JSON_UNESCAPED_UNICODE);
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
        if (strpos($act, 'scan-') === 0) scan_json(['ok' => false, 'error' => 'Page expirée : recharge le panneau.']);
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
    } elseif ($act === 'net') {
        $net = (string)($_POST['net'] ?? '');
        $e = in_array($net, ['', 'cable', 'wifi'], true) ? set_net($SERV, $net) : 'Connexion inconnue.';
        if ($e === '') { $m = $net === '' ? 'Câble et Wi-Fi ouverts aux joueurs' : NET_NAMES[$net] . ' seulement pour les joueurs'; journal($LOG, $m); $say('ok', $m . '.'); }
        else $say('err', $e);
    } elseif ($act === 'message') {
        $cut = function ($m) { $m = trim(str_replace("\r", '', (string)$m)); return function_exists('mb_substr') ? mb_substr($m, 0, 300) : substr($m, 0, 300); };
        $conf['message'] = $cut($_POST['message'] ?? '');
        $per = [];
        foreach ((array)($_POST['messages'] ?? []) as $site => $m) if (in_array((string)$site, $sites, true) && $cut($m) !== '') $per[(string)$site] = $cut($m);
        $conf['messages'] = $per;
        write_json($CONF, $conf);
        sync_file(__DIR__ . '/desactive.html', disabled_page($conf['message'], $per));
        journal($LOG, 'Messages de la page « site désactivé » modifiés');
        $say('ok', 'Messages enregistrés.');
    } elseif ($act === 'backup' && $known) {
        $name = preg_replace('/[^A-Za-z0-9._-]/', '_', $target) . '-donnees-' . date('Y-m-d-His') . '.zip';
        journal($LOG, 'Sauvegarde des données : ' . $target);
        session_write_close();
        if (zip_dir_stream("$WWW/$target/data", $name, pseudos_file($WWW))) exit;
        session_start();
        $say('err', 'Sauvegarde impossible (extension PHP zip absente ou dossier data vide).');
    } elseif ($act === 'scan' || $act === 'scan-start') {
        $drives = list_drives();
        $conf['scan_drives'] = array_values(array_intersect($drives, array_map('strval', (array)($_POST['drives'] ?? []))));
        $folders = []; $bad = [];
        foreach (preg_split('/\r?\n/', (string)($_POST['folders'] ?? '')) as $f) {
            $f = trim($f, " \t\"'"); if ($f === '') continue;
            if (@is_dir($f)) $folders[] = $f; else $bad[] = $f;
        }
        $conf['scan_folders'] = array_values(array_unique($folders));
        write_json($CONF, $conf);
        $roots = scan_roots($conf);
        $warn = $bad ? 'Dossier introuvable : ' . implode(', ', $bad) : '';
        if (!$roots) {
            if ($act === 'scan-start') scan_json(['ok' => false, 'error' => 'Choisis au moins un disque ou un dossier à analyser.' . ($warn ? ' ' . $warn : '')]);
            $say('err', 'Choisis au moins un disque ou un dossier à analyser.');
        } elseif ($act === 'scan-start') {
            write_json($SCAN, scan_new($roots));
            journal($LOG, 'Analyse des disques lancée : ' . implode(', ', $roots));
            scan_json(['ok' => true, 'warn' => $warn]);
        } else {                                              // sans JavaScript : tout en une fois
            session_write_close(); @set_time_limit(900); @ignore_user_abort(true);
            $cat = games_catalog_cached($WWW, $sites, $DATA);
            $st = scan_games($roots, $cat);
            $r = scan_finish($st, $GAMES, $st['done']);
            $n = count(array_filter($r['games'], function ($e) { return !empty($e['path']); }));
            journal($LOG, "Analyse des disques : $n / " . count($cat) . ' jeux et utilitaires trouvés (' . $r['duration'] . ' s)');
            session_start();
            if ($warn) $say('err', $warn);
            else $say('ok', "Analyse terminée : $n / " . count($cat) . ' trouvés en ' . $r['duration'] . ' s' . ($st['done'] ? '.' : ' (arrêtée : trop longue, ajoute plutôt les dossiers des jeux).'));
        }
    } elseif ($act === 'scan-step' || $act === 'scan-stop') {
        // une étape d'environ 1 s ; verrou : deux onglets ne peuvent pas avancer la même analyse en même temps
        $lk = @fopen($SCAN . '.lock', 'c');
        if ($lk && !flock($lk, LOCK_EX | LOCK_NB)) scan_json(['ok' => true, 'busy' => true]);
        $st = read_json($SCAN);
        if (!$st || !isset($st['stack'])) scan_json(['ok' => false, 'error' => 'Aucune analyse en cours.']);
        $cat = games_catalog_cached($WWW, $sites, $DATA);
        if ($act === 'scan-step' && !$st['done']) { @set_time_limit(60); scan_step($st, $cat, 1.0); }
        $out = ['ok' => true, 'done' => $st['done'] || $act === 'scan-stop', 'visited' => $st['visited'], 'dirs' => $st['dirs'], 'left' => count($st['stack']),
            'found' => count($st['best']), 'total' => count($cat), 'cur' => $st['cur'], 'elapsed' => round($st['elapsed'], 1)];
        if ($out['done']) {
            $r = scan_finish($st, $GAMES, $st['done']);
            @unlink($SCAN);
            $n = count(array_filter($r['games'], function ($e) { return !empty($e['path']); }));
            journal($LOG, ($st['done'] ? 'Analyse des disques terminée' : 'Analyse des disques arrêtée') . " : $n / " . count($cat) . ' trouvés (' . $r['duration'] . ' s)');
            $say('ok', ($st['done'] ? 'Analyse terminée' : 'Analyse arrêtée') . " : $n / " . count($cat) . ' jeux et utilitaires trouvés en ' . $r['duration'] . ' s.');
            $out['found'] = $n;
        } else write_json($SCAN, $st);
        scan_json($out);
    } elseif ($act === 'assoc' || $act === 'unassoc') {
        $id = (string)($_POST['game'] ?? '');
        $cat = games_catalog_cached($WWW, $sites, $DATA);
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
$cat = games_catalog_cached($WWW, $sites, $DATA);
$scanRunning = is_file($SCAN);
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
$gp = game_panel($SERV);   // programme des serveurs de jeux : lancé ou non, son port, les parties ouvertes
$sp = (int)$gp['port'];
?><!DOCTYPE html>
<html lang="fr"><head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="theme-color" content="#0b0e14">
<title>Panneau LAN — sites du serveur</title>
<style>
:root{--bg:#0b0e14;--bg2:#10141c;--card:rgba(19,24,34,.74);--card2:#1a202c;--line:rgba(255,255,255,.08);--line2:rgba(255,255,255,.14);--text:#e6e9ef;--muted:#8b93a5;--faint:#5d6576;
--accent:#7aa2ff;--accent2:#a78bfa;--ink:#0b1020;--ok:#4ade80;--warn:#fbbf24;--err:#f87171;
--sans:"Segoe UI","Helvetica Neue",Arial,sans-serif;--mono:Consolas,"Courier New",monospace;--display:Consolas,"Courier New",monospace;color-scheme:dark}
/* même thème que les sites : fond nuit, néon bleu et violet, verre dépoli, lignes de balayage */
*{box-sizing:border-box}
body{margin:0;min-height:100vh;color:var(--text);font:15px/1.55 var(--sans);-webkit-font-smoothing:antialiased;
background:radial-gradient(ellipse 60% 45% at 85% -10%,rgba(167,139,250,.15),transparent 70%),radial-gradient(ellipse 55% 40% at 5% 105%,rgba(122,162,255,.13),transparent 70%),radial-gradient(rgba(255,255,255,.035) 1px,transparent 1px) 0 0/24px 24px,var(--bg);background-attachment:fixed}
body:before{content:"";position:fixed;inset:0;pointer-events:none;z-index:99;background:repeating-linear-gradient(to bottom,rgba(255,255,255,.022) 0,rgba(255,255,255,.022) 1px,transparent 1px,transparent 3px);mix-blend-mode:overlay}
code{font:12.5px var(--mono)}
.app{display:grid;grid-template-columns:256px minmax(0,1fr);min-height:100vh}
.side{position:sticky;top:0;height:100vh;z-index:30;display:flex;flex-direction:column;gap:6px;padding:22px 16px;background:rgba(11,14,20,.8);backdrop-filter:blur(14px) saturate(1.3);-webkit-backdrop-filter:blur(14px) saturate(1.3);border-right:1px solid rgba(167,139,250,.18);box-shadow:2px 0 40px rgba(0,0,0,.45)}
.brand{display:flex;align-items:center;gap:12px;padding:0 6px 20px;margin-bottom:10px;border-bottom:1px solid var(--line);text-decoration:none;color:var(--text)}
.brand img{width:46px;height:46px;flex:none;filter:drop-shadow(0 0 10px rgba(122,162,255,.35))}
.brand b{display:block;font:700 19px/1.15 var(--display);white-space:nowrap;text-shadow:0 0 10px rgba(122,162,255,.5)}.brand b em{font-style:normal;color:var(--accent2);text-shadow:0 0 10px rgba(167,139,250,.6)}
.brand small{display:block;font:10.5px var(--mono);letter-spacing:1.5px;text-transform:uppercase;color:var(--muted);margin-top:4px}
.tabs{display:flex;flex-direction:column;gap:3px}
.tabs a{display:flex;align-items:center;gap:11px;padding:10px 12px;border-radius:7px;border-left:3px solid transparent;color:var(--muted);text-decoration:none;font-weight:600;font-size:14.5px;transition:background .15s,color .15s}
.tabs a svg{width:18px;height:18px;flex:none}
.tabs a:hover{background:rgba(26,32,44,.6);color:var(--accent)}
.tabs a.on{background:rgba(26,32,44,.85);color:var(--accent);border-left-color:var(--accent2);box-shadow:inset 0 1px 0 rgba(255,255,255,.05)}
.tabs a .n:empty{display:none}.tabs a .n{margin-left:auto;font:700 11px var(--mono);padding:1px 7px;border-radius:9px;background:rgba(122,162,255,.15);color:var(--accent)}
.side-foot{margin-top:auto;padding:13px 14px;border:1px solid var(--line);border-radius:8px;background:rgba(0,0,0,.28);font:12px/1.5 var(--mono);color:var(--muted);display:grid;gap:5px}
.side-foot b{color:var(--text);font-weight:600}.side-foot .st{display:flex;align-items:center;gap:7px}.side-foot .st i{width:8px;height:8px;border-radius:50%;background:var(--faint);flex:none}.side-foot .st.on i{background:var(--ok);box-shadow:0 0 8px var(--ok)}.side-foot .st.off i{background:var(--warn)}
.wrap{min-width:0;width:100%;max-width:1600px;padding:30px max(24px,2.5vw) 70px}
.head{margin-bottom:24px}.path{font:12px var(--mono);color:var(--faint);margin-bottom:6px}
h1{margin:0;font:700 clamp(24px,2.6vw,30px)/1.2 var(--display);text-shadow:0 0 4px rgba(122,162,255,.55),0 0 16px rgba(122,162,255,.35)}
.sub{font:13px var(--mono);color:var(--warn);margin:8px 0 0}
.card,.stat,.site,.log,.dev,.empty{backdrop-filter:blur(10px);-webkit-backdrop-filter:blur(10px)}
.stat b{color:var(--accent)}
.btn{background:linear-gradient(135deg,var(--accent),var(--accent2));border-color:transparent}
[hidden]{display:none!important}
/* page Performances */
.tabs a .n.err{background:rgba(248,113,113,.18);color:var(--err)}
.pf-top{display:flex;align-items:center;gap:14px;flex-wrap:wrap;margin-bottom:14px}
.live{display:inline-flex;align-items:center;gap:7px;font:700 12px var(--mono);letter-spacing:1px;text-transform:uppercase;color:var(--ok)}.live i{width:8px;height:8px;border-radius:50%;background:var(--ok);box-shadow:0 0 8px var(--ok);animation:pfb 2s ease-in-out infinite}
@keyframes pfb{50%{opacity:.35}}
.pf-tiles{display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:14px;margin-bottom:14px}
.pf-tile{padding:16px 18px 10px;margin:0}.pf-l{color:var(--muted);font-size:13px;font-weight:600}.pf-v{font:700 28px/1.2 var(--mono);margin-top:2px}.pf-s{color:var(--muted);font-size:13px;min-height:20px;display:flex;gap:12px;flex-wrap:wrap;align-items:center}
.pf-s .k{display:inline-flex;align-items:center;gap:6px}.pf-s .k i{width:10px;height:2px;border-radius:1px;display:inline-block}
.pf-g{height:6px;border-radius:3px;background:rgba(255,255,255,.07);overflow:hidden;margin:8px 0 2px}.pf-g i{display:block;height:100%;border-radius:3px;background:var(--ok);transition:width .4s}
.pf-g.warn i{background:var(--warn)}.pf-g.err i{background:var(--err)}
.lvl{font:700 11px var(--mono);padding:1px 7px;border-radius:5px;text-transform:uppercase;letter-spacing:.5px}.lvl.ok{color:var(--ok);background:rgba(74,222,128,.12)}.lvl.warn{color:var(--warn);background:rgba(251,191,36,.12)}.lvl.error{color:var(--err);background:rgba(248,113,113,.14)}.lvl.info{color:var(--muted);background:rgba(255,255,255,.06)}
.spark{position:relative;height:56px;margin:6px -4px 0}.spark svg{display:block;width:100%;height:56px;overflow:visible}.spark .tip{position:absolute;top:-6px;transform:translate(-50%,-100%);background:#0b0e14f2;border:1px solid var(--line2);border-radius:6px;padding:4px 8px;font:12px var(--mono);white-space:nowrap;pointer-events:none;z-index:2}
.grid2{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,420px),1fr));gap:14px;margin-bottom:14px}.grid2>.card{margin:0}.grid2 h3{margin:0 0 10px;font-size:15px}
.pf-cores{display:grid;grid-template-columns:repeat(auto-fill,minmax(64px,1fr));gap:8px}.pf-core{font:11px var(--mono);color:var(--muted);text-align:center}.pf-core .b{height:46px;border-radius:5px;background:rgba(255,255,255,.06);position:relative;overflow:hidden;margin-bottom:3px}.pf-core .b i{position:absolute;left:0;right:0;bottom:0;background:var(--accent);opacity:.85;transition:height .4s}
.pf-disk{margin-bottom:12px}.pf-disk .t{display:flex;justify-content:space-between;gap:10px;font-size:14px}.pf-disk .t span{color:var(--muted);font-size:13px}
.pf-tab{width:100%;border-collapse:collapse;font-size:14px}.pf-tab th{text-align:left;color:var(--muted);font-weight:600;font-size:12.5px;padding:4px 6px;border-bottom:1px solid var(--line)}.pf-tab td{padding:6px;border-bottom:1px solid var(--line);font-variant-numeric:tabular-nums}.pf-tab td.n,.pf-tab th.n{text-align:right;white-space:nowrap}.pf-tab td:first-child{overflow-wrap:anywhere}
.pf-filt{gap:10px;flex-wrap:wrap;align-items:center;margin-bottom:12px}.pf-filt .chips{display:flex;gap:6px;flex-wrap:wrap}
.chip{border:1px solid var(--line2);background:rgba(255,255,255,.03);color:var(--muted);border-radius:16px;padding:5px 12px;font:600 13px var(--sans);cursor:pointer}.chip[aria-pressed=true]{border-color:var(--accent);color:var(--accent);background:rgba(122,162,255,.12)}
.pf-logs{padding:0;max-height:620px;overflow:auto}
.lg{display:grid;grid-template-columns:118px 124px minmax(0,1fr);gap:4px 12px;padding:9px 14px;border-bottom:1px solid var(--line);font-size:13.5px}.lg:last-child{border-bottom:0}
.lg time{font:12px var(--mono);color:var(--muted);padding-top:2px}.lg .w{display:flex;flex-direction:column;gap:4px;align-items:flex-start}.lg .src{font:11px var(--mono);color:var(--faint)}
.lg pre{margin:0;font:12.5px/1.5 var(--mono);white-space:pre-wrap;overflow-wrap:anywhere;color:var(--text)}.lg .kind{color:var(--muted);font-size:12.5px;margin-bottom:2px}
.lg.old{opacity:.55}.lg.new{background:rgba(248,113,113,.05)}
@media(max-width:700px){.lg{grid-template-columns:1fr}}
.srv-frame{display:block;width:100%;height:max(620px,calc(100vh - 150px));border:1px solid var(--line);border-radius:10px;background:var(--bg)}
.srv-off{display:flex;gap:18px;align-items:center}.srv-off img{width:64px;height:64px;opacity:.85}.srv-off h3{margin:0 0 4px;font-size:16px}.srv-off p{margin:0;color:var(--muted);font-size:14px}
@media(max-width:900px){.app{grid-template-columns:minmax(0,1fr)}.app>*{min-width:0}.side{height:auto;flex-direction:row;flex-wrap:wrap;align-items:center;gap:8px;padding:10px 12px}.brand{border:0;padding:0 6px 0 0;margin:0}.brand img{width:34px;height:34px}.brand small{display:none}.tabs{flex-direction:row;overflow-x:auto;flex:1 1 100%;min-width:0;scrollbar-width:none}.tabs a{border-left:0;white-space:nowrap;padding:8px 10px}.side-foot{display:none}.srv-frame{height:max(560px,calc(100vh - 210px))}}
.js .pane{display:none}.js .pane.on{display:block}.pane>h2:first-child{margin-top:8px}
.checks{list-style:none;margin:0;padding:0;display:grid;grid-template-columns:repeat(auto-fill,minmax(340px,1fr));gap:8px 18px}
.checks li{display:flex;gap:10px;align-items:flex-start;font-size:14px}.checks b{flex:none;width:22px;height:22px;border-radius:50%;display:grid;place-items:center;font-size:12px}
.checks li.ok b{background:rgba(74,222,128,.15);color:#4ade80}.checks li.ko b{background:rgba(248,113,113,.15);color:#f87171}.checks small{display:block;color:var(--muted);font-size:12.5px}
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
.devs{display:grid;gap:8px}.devsum{margin:0 0 10px}.tag.live{position:relative;overflow:hidden}.tag.live i{position:absolute;left:0;bottom:0;height:2px;background:var(--accent)}.tag.play{color:#86efac;border-color:rgba(134,239,172,.45)}.tag.wait{color:#fde68a;border-color:rgba(253,230,138,.45)}.dev{display:flex;align-items:center;gap:12px;flex-wrap:wrap;padding:10px 12px;border:1px solid var(--line);border-radius:8px;background:var(--card)}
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
.devwho{display:flex;flex-direction:column;min-width:140px}.devwho code{font-size:12px;color:var(--muted)}.tag.dl{color:var(--accent);border-color:rgba(122,162,255,.4)}.tag.warn{color:var(--warn);border-color:rgba(251,191,36,.45)}
.scanprog{margin-top:14px;padding:12px 14px;border:1px solid var(--line2);border-radius:9px;background:var(--card2)}.scanprog code{word-break:break-all}
.quota{height:8px;margin:10px 0;border-radius:6px;background:var(--line);overflow:hidden}.quota i{display:block;height:100%;background:var(--accent);border-radius:6px;transition:width .4s}
.quota.busy i{background:linear-gradient(90deg,var(--accent),#a78bfa,var(--accent));background-size:200% 100%;animation:qb 1.4s linear infinite;min-width:6%}@keyframes qb{to{background-position:-200% 0}}
.mod-tabs{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:12px}.mod-tabs button{padding:7px 14px;border-radius:8px;border:1px solid var(--line2);background:var(--card);color:var(--muted);font:600 13.5px var(--mono);cursor:pointer}.mod-tabs button.on{border-color:var(--accent);color:var(--accent)}
.mod-flash{padding:10px 14px;border-radius:8px;margin:0 0 12px;font-weight:600}.mod-flash.ok{color:var(--ok);background:rgba(74,222,128,.08);border:1px solid rgba(74,222,128,.35)}.mod-flash.err{color:var(--err);background:rgba(248,113,113,.08);border:1px solid rgba(248,113,113,.35)}
.mod-stats{margin-bottom:12px}.stat.alert{border-color:var(--warn)}.stat.alert b{color:var(--warn)}
.mod-card{margin-bottom:12px}.mod-card h3{margin:0 0 10px;font-size:15px}.mod-card h4{margin:12px 0 6px;font-size:13.5px;color:var(--muted)}
.mhead{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:8px}.mhead h3{margin:0;flex:1}.mhead input{width:auto;min-width:180px}
.mod-card input:not([type=checkbox]),.mod-dlg input:not([type=checkbox]){padding:8px 10px;border-radius:8px;border:1px solid var(--line2);background:var(--card2);color:var(--text);font:14px var(--sans)}
.mod-card .grow{flex:1;min-width:140px}
.mtable{display:flex;flex-direction:column}.mscroll{max-height:420px;overflow-y:auto}
.mrow{display:flex;align-items:flex-start;gap:12px;padding:9px 0;border-top:1px solid var(--line)}.mrow:first-child{border-top:0}.mrow.pinned{background:rgba(251,191,36,.06)}
.mmain{flex:1;min-width:0}.mmain p{margin:3px 0 0;font-size:14px;white-space:pre-wrap;overflow-wrap:anywhere}.mmain .dot{display:inline-block;margin-right:6px;vertical-align:1px}
.macts{display:flex;gap:6px;flex-wrap:wrap;justify-content:flex-end;flex:none;max-width:55%}
.mod-dlg{border:1px solid var(--line2);border-radius:12px;background:var(--card);color:var(--text);padding:20px;width:min(440px,92vw)}.mod-dlg::backdrop{background:rgba(0,0,0,.55)}
.mod-dlg h3{margin:0 0 12px}.mod-dlg label{display:flex;flex-direction:column;gap:4px;margin-bottom:10px;font-size:13.5px;color:var(--muted)}.mod-dlg label.chk{flex-direction:row;color:var(--text)}
@media(max-width:640px){.mrow{flex-wrap:wrap}.macts{max-width:none;justify-content:flex-start}}
.assoc{display:flex;gap:8px;flex:0 1 380px}.assoc input{flex:1;min-width:0;padding:7px 10px;border-radius:8px;border:1px solid var(--line2);background:var(--card2);color:var(--text);font:13px var(--mono)}
@media(max-width:640px){.grow{flex-wrap:wrap}.assoc{flex:1 1 100%}}
@media(max-width:760px){.stats{grid-template-columns:repeat(2,minmax(0,1fr))}.grid2{grid-template-columns:1fr}}
@media(max-width:640px){.site{grid-template-columns:auto 1fr}.site .acts{grid-column:1/-1}.site .acts form:first-child{flex:1}.site .acts .btn{width:100%;justify-content:center}.top{padding:10px 14px}.wrap{padding:26px 16px 60px}}
</style>
<link rel="icon" href="logo.svg" type="image/svg+xml">
</head><body>
<div class="app">
<aside class="side">
  <a class="brand" href="#accueil"><img src="logo.svg" alt="" width="46" height="46"><span><b>Annoeu'<em>LAN</em></b><small>Panneau LAN</small></span></a>
  <nav class="tabs" aria-label="Parties du panneau"><a href="#accueil" data-p="accueil"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 11.5 12 4l9 7.5"/><path d="M5 9.7V19a1 1 0 0 0 1 1h4v-6h4v6h4a1 1 0 0 0 1-1V9.7"/></svg><span>Vue d’ensemble</span></a><a href="#sites" data-p="sites"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 9h18M7 6.5h.01M10 6.5h.01"/></svg><span>Sites</span></a><a href="#jeux" data-p="jeux"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12m0 0-4.5-4.5M12 15l4.5-4.5"/><path d="M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2"/></svg><span>Jeux à télécharger</span></a><a href="#serveurs" data-p="serveurs"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="6" rx="1.5"/><rect x="3" y="14" width="18" height="6" rx="1.5"/><path d="M7 7h.01M7 17h.01"/></svg><span>Serveurs de jeux</span></a><a href="#joueurs" data-p="joueurs"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0"/><path d="M16 4.5a3.5 3.5 0 0 1 0 7M18.5 20a6.5 6.5 0 0 0-2.5-5.1"/></svg><span>Joueurs et modération</span><span class="n" id="nav-dev"><?= count($devices) ?: '' ?></span></a><a href="#perf" data-p="perf"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3v18h18"/><path d="m7 15 4-5 3 3 5-7"/></svg><span>Performances</span><span class="n err" id="nav-err"></span></a><a href="#serveur" data-p="serveur"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 12h-4l-3 8L9 4l-3 8H2"/></svg><span>État du serveur</span></a></nav>
  <div class="side-foot">
    <span class="st <?= $gp['on'] ? 'on' : 'off' ?>" id="side-srv"><i></i><span><?= $gp['on'] ? 'Serveurs de jeux actifs' : 'Serveurs de jeux arrêtés' ?></span></span>
    <span class="st on"><i></i><span><?= $active ?>/<?= count($sites) ?> site<?= count($sites) > 1 ? 's' : '' ?> en ligne</span></span>
    <?php if ($lanIp !== ''): ?><span>Adresse : <b><?= h($lanIp) ?></b></span><?php endif; ?>
  </div>
</aside>
<div class="wrap">
  <div class="head">
    <div class="path">~/wamp64/www/lan-admin</div>
    <h1 id="pane-title">Vue d’ensemble</h1>
    <p class="sub" id="pane-sub"></p>
  </div>

  <?php foreach ($errors as $e): ?><div class="flash err"><?= h($e) ?></div><?php endforeach; ?>
  <?php if ($flash): ?><div class="flash <?= h($flash[0]) ?>"><?= h($flash[1]) ?></div><?php endif; ?>

  <section class="pane" id="p-accueil" data-title="Vue d’ensemble" data-sub="<?= count($sites) ?> site<?= count($sites) > 1 ? 's' : '' ?> · <?= $active ?> en ligne · <?= count($devices) ?> appareil<?= count($devices) > 1 ? 's' : '' ?> connecté<?= count($devices) > 1 ? 's' : '' ?>">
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

  <h2>Parties en cours</h2>
  <p class="lead">Serveurs de jeux ouverts en ce moment (mis à jour toutes les 10 s). Pour en créer : <a href="#serveurs" style="color:var(--accent)">Serveurs de jeux</a>.</p>
  <div class="card" id="gsrv"><?= game_panel_html($gp) ?></div>

  <h2 id="acces">Accès des joueurs</h2>
  <p class="lead">Le câble du switch et le Wi-Fi de la box marchent en même temps. Chaque adresse ne marche que sur sa connexion : donne la bonne aux joueurs.</p>
  <?php
    $nets = $gp['nets']; $twp = is_file($WWW . '/teeworlds/index.php'); $shown = $conf['default_site'] !== '' ? [''] : array_slice(array_values(array_diff($sites, ['teeworlds'])), 0, 3);
    $pcName = strtolower((string)preg_replace('/[^A-Za-z0-9-]/', '', (string)@gethostname()));
    $urls = function (string $host) use ($shown, $twp) {
        $o = '';
        foreach ($shown as $s) $o .= '<div class="addr"><code>' . h($u = 'http://' . $host . '/' . ($s !== '' ? $s . '/' : '')) . '</code><button class="btn ghost sm" type="button" data-copy="' . h($u) . '">Copier</button></div>';
        if ($twp) $o .= '<div class="addr"><code>' . h($u = 'http://' . $host . '/teeworlds') . '</code><button class="btn ghost sm" type="button" data-copy="' . h($u) . '">Copier</button></div>';
        return $o;
    };
  ?>
  <?php if ($nets !== null): ?>
  <form method="post" class="card netform" style="margin-bottom:16px"><?= $hidden ?><input type="hidden" name="act" value="net">
    <b>Connexions ouvertes aux joueurs</b>
    <div class="row" style="margin-top:10px">
      <?php foreach (['' => 'Câble et Wi-Fi', 'cable' => 'Câble seulement', 'wifi' => 'Wi-Fi seulement'] as $k => $t): ?><button class="btn<?= $gp['net'] === $k ? '' : ' ghost' ?>" name="net" value="<?= $k ?>" aria-pressed="<?= $gp['net'] === $k ? 'true' : 'false' ?>"><?= $t ?></button><?php endforeach; ?>
    </div>
    <p class="muted small" style="margin:10px 0 0">Effet immédiat sur les sites et sur Teeworlds. Ce PC garde toujours l’accès.</p>
    <?php if ($gp['netWarning'] !== ''): ?><p class="small" role="alert" style="margin:8px 0 0;color:var(--warn)">⚠ <?= h($gp['netWarning']) ?></p><?php endif; ?>
  </form>
  <?php endif; ?>
  <div class="grid2">
    <div class="card">
      <?php if ($nets !== null): ?>
        <?php foreach (NET_NAMES as $k => $t): $l = array_values(array_filter($nets, function ($n) use ($k) { return $n['kind'] === $k; })); ?>
          <p style="margin:<?= $k === 'cable' ? '0' : '16px' ?> 0 6px"><b><?= $t ?></b> <span class="muted small"><?= !$l ? '· pas connecté' : (empty($l[0]['open']) ? '· désactivé' : '· ouvert') ?></span></p>
          <?php foreach ($l as $n) if (!empty($n['open'])) echo $urls((string)$n['ip']); ?>
        <?php endforeach; ?>
      <?php else: ?>
        <?php if (!$ips): ?><p class="muted">Aucune adresse réseau détectée : branche le câble du switch ou connecte ce PC au Wi-Fi.</p><?php endif; ?>
        <?php foreach ($ips as $ip) echo $urls($ip); ?>
      <?php endif; ?>
      <?php if ($pcName !== '' && $ips && $gp['net'] === ''): ?><p class="muted small" style="margin:16px 0 4px">Par le nom du PC (marche souvent, même si l’adresse change) :</p><?= $urls($pcName) ?><?php endif; ?>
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

  </section>
  <section class="pane" id="p-sites" data-title="Sites" data-sub="Ouvrir ou couper chaque site pour les joueurs, le site ouvert par défaut, les sauvegardes.">
  <span id="sites"></span>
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
            <form method="post" onsubmit="return confirm('Réinitialiser le code administrateur de ce site ? Un nouveau code sera demandé à la prochaine ouverture de son admin.php.')"><?= $hidden ?><input type="hidden" name="site" value="<?= h($s) ?>">
              <button class="danger" name="act" value="reset-code">Réinitialiser le code admin<small>en cas d’oubli (l’ancien est gardé en copie)</small></button></form>
            <?php endif; ?>
          </div>
        </details>
      </div>
    </div>
  <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <h2>Page « site désactivé »</h2>
  <p class="lead">Message affiché aux joueurs quand un site est désactivé (facultatif). La page se recharge toute seule dès que le site est réactivé. Un message propre à un site remplace le message général pour ce site.</p>
  <form method="post" class="card"><?= $hidden ?>
    <label for="msg-all"><b>Message général</b></label>
    <textarea id="msg-all" name="message" maxlength="300" style="margin-top:6px" placeholder="Ex. : Pause repas jusqu’à 20 h, le site revient après !"><?= h($conf['message']) ?></textarea>
    <?php foreach ($sites as $s): ?>
      <label for="msg-<?= h(md5($s)) ?>" style="display:block;margin-top:12px"><b><?= h($s) ?></b> <span class="muted small">(facultatif)</span></label>
      <textarea id="msg-<?= h(md5($s)) ?>" name="messages[<?= h($s) ?>]" maxlength="300" style="min-height:50px;margin-top:6px" placeholder="Message général"><?= h($conf['messages'][$s] ?? '') ?></textarea>
    <?php endforeach; ?>
    <div class="row"><button class="btn" name="act" value="message">Enregistrer les messages</button><a class="btn ghost" href="desactive.html" target="_blank">Voir la page ↗</a></div>
  </form>

  </section>
  <section class="pane" id="p-jeux" data-title="Jeux à télécharger" data-sub="Les fichiers de jeux proposés au téléchargement sur le site, trouvés sur les disques de ce PC.">
  <h2 id="jeux">Jeux sur les disques</h2>
  <p class="lead">Le site ne propose « Télécharger » que pour les jeux trouvés ici. L’analyse parcourt les disques choisis et repère l’archive de chaque jeu (nom attendu, taille exacte ou nom du jeu).</p>
  <div class="stats" style="grid-template-columns:repeat(3,minmax(0,1fr))">
    <div class="stat"><b><?= count($gFound) ?>/<?= count($cat) ?></b><span>jeux et utilitaires trouvés</span></div>
    <div class="stat"><b><?= $gidx['scanned'] ? h(date('d/m H:i', (int)$gidx['scanned'])) : '—' ?></b><span>dernière analyse<?= !empty($gidx['duration']) ? ' (' . h($gidx['duration']) . ' s)' : '' ?></span></div>
    <div class="stat"><b><?= count($gidx['roots'] ?? []) ?: '—' ?></b><span>disques / dossiers analysés</span></div>
  </div>
  <?php $scanAuto = !$scanRunning && (empty($gidx['scanned']) || time() - (int)$gidx['scanned'] > 6 * 3600); ?>
  <form method="post" class="card" id="scan-form"<?= $scanAuto ? ' data-auto="1"' : '' ?>><?= $hidden ?>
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
    <div class="row"><button class="btn" name="act" value="scan" id="scan-btn"<?= $scanRunning ? ' hidden' : '' ?>>Analyser les disques</button><span class="muted small">Automatique : l’analyse se relance toute seule à l’ouverture du panneau quand la dernière date de plus de 6 h. Elle se fait en arrière-plan, la page reste utilisable. Les dossiers Windows, Program Files et WAMP sont ignorés.</span></div>
    <div id="scan-prog" class="scanprog"<?= $scanRunning ? ' data-resume="1"' : ' hidden' ?>>
      <div class="row" style="margin-top:0"><b id="scan-title">Analyse en cours…</b><span class="sp"></span><button type="button" class="btn ghost sm" id="scan-stop">Arrêter</button></div>
      <div class="quota busy"><i id="scan-bar"></i></div>
      <div class="muted small" id="scan-info">Préparation…</div>
      <div class="muted small"><code id="scan-cur"></code></div>
    </div>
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

  </section>
  <section class="pane" id="p-serveurs" data-title="Serveurs de jeux" data-sub="Créer, lancer et surveiller les serveurs de jeux. Les jeux présents sur ce PC sont trouvés tout seuls ; les autres sont « Indisponibles ».">
  <?php $sp = (int)(read_json($SERV)['port'] ?? 0); ?>
  <span id="serveurs"></span>
  <div class="card srv-off" id="srv-off"<?= $gp['on'] ? ' hidden' : '' ?>>
    <img src="logo.svg" alt="">
    <div><h3>Les serveurs de jeux ne sont pas lancés</h3>
    <p>Double-clique sur <b>« Panneau LAN »</b> sur le Bureau : le programme des serveurs démarre en arrière-plan (icône près de l’horloge) et cette partie s’affiche toute seule.<?= $sp ? '' : ' S’il n’est pas installé, relance <code>installer-wamp.bat</code>.' ?></p></div>
  </div>
  <div class="card srv-off" id="srv-old"<?= !empty($gp['old']) ? '' : ' hidden' ?>>
    <img src="logo.svg" alt="">
    <div><h3>L’ancienne version des serveurs de jeux est encore ouverte</h3>
    <p>Elle ne peut pas s’afficher ici. Double-clique sur <b>« Panneau LAN »</b> sur le Bureau : la nouvelle version la remplace toute seule, les parties en cours continuent. Sinon : clic droit sur l’icône près de l’horloge, <b>Tout arrêter et quitter</b>, puis « Panneau LAN ».</p></div>
  </div>
  <iframe class="srv-frame" id="srv-frame" title="Serveurs de jeux" data-port="<?= (int)$sp ?>" data-old="<?= !empty($gp['old']) ? 1 : 0 ?>" hidden></iframe>
  </section>
  <section class="pane" id="p-joueurs" data-title="Joueurs et modération" data-sub="Qui est connecté, et modération du chat, des pseudos, des commentaires et des fichiers.">
  <h2 id="appareils">Appareils connectés</h2>
  <p class="lead">Autres appareils qui ont utilisé un site du serveur depuis <?= ACTIVE_MINUTES ?> minutes, avec leur pseudo et leur dernier téléchargement (mis à jour toutes les 15 s). Une page restée ouverte compte comme active : le chat interroge le serveur en continu.</p>
  <div id="devices"><?= devices_html($devices, $logFile, device_info($WWW, $sites, $cat, $SERV)) ?></div>

  <h2 id="moderation">Modération</h2>
  <p class="lead">Chat, pseudos, commentaires et fichiers des joueurs, site par site : sourdine ou exclusion temporaire, renommage, suppression, salons, mode lent, mots filtrés, signalements. Mis à jour toutes les 5 s.</p>
  <?php $modSites = array_values(array_filter($sites, function ($s) use ($WWW) { return is_file("$WWW/$s/api/moderation.php"); })); ?>
  <div id="mod" data-key="<?= h($KEY) ?>" data-sites="<?= h(json_encode($modSites)) ?>"><p class="muted">Chargement…</p></div>

  </section>
  <section class="pane" id="p-perf" data-title="Performances" data-sub="Le PC serveur en direct (mis à jour toutes les 2 s) et les erreurs d’Apache, de PHP et des serveurs de jeux.">
  <div class="card srv-off" id="pf-off" hidden>
    <img src="logo.svg" alt="">
    <div><h3 id="pf-off-t">Mesures en direct indisponibles</h3>
    <p id="pf-off-p">Les mesures du PC viennent du programme des serveurs de jeux : double-clique sur <b>« Panneau LAN »</b> sur le Bureau. Les journaux d’erreurs ci-dessous restent lisibles.</p></div>
  </div>
  <div id="pf-live" hidden>
    <div class="pf-top"><span class="live"><i></i> En direct</span><span id="pf-host" class="muted small"></span></div>
    <div id="pf-alerts"></div>
    <div class="pf-tiles">
      <div class="card pf-tile" id="pt-cpu"><div class="pf-l">Processeur</div><div class="pf-v"></div><div class="pf-s"></div><div class="pf-g"><i></i></div><div class="spark"></div></div>
      <div class="card pf-tile" id="pt-ram"><div class="pf-l">Mémoire</div><div class="pf-v"></div><div class="pf-s"></div><div class="pf-g"><i></i></div><div class="spark"></div></div>
      <div class="card pf-tile" id="pt-net"><div class="pf-l">Réseau</div><div class="pf-v"></div><div class="pf-s"></div><div class="spark"></div></div>
      <div class="card pf-tile" id="pt-io"><div class="pf-l">Disques (lecture / écriture)</div><div class="pf-v"></div><div class="pf-s"></div><div class="spark"></div></div>
    </div>
    <div class="grid2">
      <div class="card"><h3>Cœurs du processeur</h3><div id="pf-cores" class="pf-cores"></div></div>
      <div class="card"><h3>Espace disque</h3><div id="pf-disks"></div></div>
    </div>
    <div class="grid2">
      <div class="card"><h3>Programmes les plus gourmands</h3><p class="muted small">Les programmes du même nom sont additionnés (ex. toutes les fenêtres d’un navigateur).</p><div id="pf-procs"></div></div>
      <div class="card"><h3>Serveurs de jeux</h3><div id="pf-srv"></div></div>
    </div>
  </div>

  <h2 id="journaux">Journaux d’erreurs</h2>
  <p class="lead">Les erreurs les plus récentes d’abord. « Accès bloqué » et « Page introuvable » sont normaux : ce sont les protections du serveur et des adresses tapées de travers.</p>
  <div class="row pf-filt">
    <div class="chips" id="pf-lv"></div>
    <div class="chips" id="pf-src"></div>
    <button type="button" class="btn ghost" id="pf-seen">Tout marquer comme vu</button>
  </div>
  <div class="card pf-logs" id="pf-logs"><p class="muted">Chargement…</p></div>
  <p class="muted small" id="pf-files"></p>
  </section>
  <section class="pane" id="p-serveur" data-title="État du serveur" data-sub="Vérifications automatiques, versions et historique des actions.">
  <h2 id="sante">Vérifications</h2>
  <p class="lead">Vérifications automatiques : tout doit être vert pour une LAN sans souci.</p>
  <div class="card"><ul class="checks">
    <?php foreach (health_checks($WWW, $sites, $ips, $free, $gFound) as $c): ?><li class="<?= $c[0] ? 'ok' : 'ko' ?>"><b><?= $c[0] ? '✓' : '!' ?></b><span><?= h($c[1]) ?><?php if (!$c[0] && $c[2] !== ''): ?><small><?= h($c[2]) ?></small><?php endif; ?></span></li><?php endforeach; ?>
  </ul></div>

  <h2 id="serveur">Serveur</h2>
  <div class="card">
    <dl class="info">
      <?php $ver = function ($d) { $v = []; foreach (@file("$d/VERSION", FILE_IGNORE_NEW_LINES) ?: [] as $l) if (preg_match('/^\s*(\w+)\s*=\s*(.*?)\s*$/', $l, $m)) $v[$m[1]] = $m[2]; return $v; }; $pv = $ver(__DIR__); ?>
      <dt>Versions</dt><dd>panneau <?= h($pv['version'] ?? '?') ?><?php foreach ($sites as $s): $sv = $ver("$WWW/$s"); if ($sv): ?> · <?= h($s) ?> <?= h($sv['version'] ?? '?') ?><?php endif; endforeach; ?></dd>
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
  </section>
</div>
</div>
<script>
/* onglets : une partie à la fois, mémorisée (y compris après un enregistrement) ; les anciens liens #moderation, #appareils… marchent toujours */
(function () {
  var root = document.documentElement; root.classList.add('js');
  var tabs = [].slice.call(document.querySelectorAll('.tabs a'));
  function show(id, scroll) {
    var pane = id && document.getElementById('p-' + id), el = pane ? null : id && document.getElementById(id);
    if (!pane) pane = (el && el.closest('.pane')) || document.getElementById('p-accueil');
    [].forEach.call(document.querySelectorAll('.pane'), function (p) { p.classList.toggle('on', p === pane); });
    var key = pane.id.slice(2);
    tabs.forEach(function (a) { var on = a.dataset.p === key; a.classList.toggle('on', on); if (on) a.setAttribute('aria-current', 'page'); else a.removeAttribute('aria-current'); });
    try { sessionStorage.setItem('lan-admin-tab', key); } catch (e) {}
    document.title = pane.dataset.title + ' — Panneau LAN';
    document.getElementById('pane-title').textContent = pane.dataset.title;
    document.getElementById('pane-sub').textContent = pane.dataset.sub || '';
    if (key === 'serveurs') srvFrame();
    if (key === 'jeux' && window.alScanDone) location.reload();
    if (scroll && el) el.scrollIntoView(); else if (scroll) window.scrollTo(0, 0);
  }
  var start = location.hash.slice(1); try { start = start || sessionStorage.getItem('lan-admin-tab') || ''; } catch (e) {}
  show(start, !!location.hash);
  window.addEventListener('hashchange', function () { show(location.hash.slice(1), true); });
})();
document.addEventListener('click', function (e) {
  var b = e.target.closest('[data-copy]'); if (!b) return;
  var t = b.getAttribute('data-copy'), done = function () { var o = b.textContent; b.textContent = 'Copié ✓'; setTimeout(function () { b.textContent = o; }, 1400); };
  if (navigator.clipboard && window.isSecureContext) navigator.clipboard.writeText(t).then(done, function () {});
  else { var a = document.createElement('textarea'); a.value = t; document.body.appendChild(a); a.select(); try { document.execCommand('copy'); done(); } catch (x) {} a.remove(); }
});
document.addEventListener('click', function (e) { [].forEach.call(document.querySelectorAll('details.more[open]'), function (d) { if (!d.contains(e.target)) d.removeAttribute('open'); }); });
/* analyse des disques par étapes (~1 s chacune) : la page reste fluide */
(function () {
  var sf = document.getElementById('scan-form'); if (!sf || !window.fetch) return;
  var btn = document.getElementById('scan-btn'), box = document.getElementById('scan-prog'), stop = false;
  var $ = function (id) { return document.getElementById(id); };
  function post(act, extra) {
    var b = new FormData(extra || undefined); b.set('act', act); b.set('csrf', sf.querySelector('[name=csrf]').value);
    return fetch('./', { method: 'POST', body: b, cache: 'no-store' }).then(function (r) { return r.json(); });
  }
  function show(d) {
    $('scan-info').textContent = d.found + ' / ' + d.total + ' trouvés · ' + d.dirs + ' dossiers et ' + d.visited + ' fichiers parcourus · ' + d.left + ' dossiers en attente · ' + d.elapsed + ' s';
    $('scan-cur').textContent = d.cur || '';
    $('scan-bar').style.width = Math.min(96, d.found / Math.max(1, d.total) * 100) + '%';
  }
  function step() {
    post(stop ? 'scan-stop' : 'scan-step').then(function (d) {
      if (!d.ok) { $('scan-title').textContent = d.error || 'Erreur'; btn.hidden = false; return; }
      if (d.busy) return setTimeout(step, 700);
      show(d);
      if (d.done) {
        $('scan-bar').style.width = '100%';
        // pas de rechargement surprise si on est ailleurs dans le panneau : il se fera en revenant ici
        if (document.getElementById('p-jeux').classList.contains('on')) { $('scan-title').textContent = 'Terminé : rechargement…'; location.reload(); }
        else { $('scan-title').textContent = 'Terminé.'; window.alScanDone = true; }
        return;
      }
      setTimeout(step, 60);
    }).catch(function () { $('scan-title').textContent = 'Connexion interrompue, nouvelle tentative…'; setTimeout(step, 2000); });
  }
  function start() { box.hidden = false; btn.hidden = true; stop = false; step(); }
  sf.addEventListener('submit', function (e) {
    e.preventDefault();
    btn.disabled = true;
    post('scan-start', sf).then(function (d) {
      btn.disabled = false;
      if (!d.ok) { alert(d.error); return; }
      if (d.warn) alert(d.warn);
      $('scan-title').textContent = 'Analyse en cours…'; start();
    }).catch(function () { btn.disabled = false; sf.submit(); });
  });
  $('scan-stop').addEventListener('click', function () { stop = true; $('scan-title').textContent = 'Arrêt…'; });
  if (box.dataset.resume) start();                     // analyse commencée avant un rechargement : on reprend
  else if (sf.dataset.auto && sf.querySelector('[name="drives[]"]:checked, #folders:not(:placeholder-shown)')) {   // recherche automatique
    post('scan-start', sf).then(function (d) { if (d.ok) { $('scan-title').textContent = 'Recherche automatique en cours…'; start(); } }).catch(function () {});
  }
})();
/* serveurs de jeux : leur page s'affiche ici, sans code à taper (ce panneau n'est ouvert que sur ce PC) */
function srvFrame() {
  var f = document.getElementById('srv-frame'), off = document.getElementById('srv-off'), port = +f.dataset.port;
  if (!port || f.dataset.old === '1') return;
  var url = 'http://' + location.hostname + ':' + port + '/';
  fetch(url + 'api/session', { mode: 'no-cors', cache: 'no-store' }).then(function () {
    off.hidden = true; f.hidden = false;
    if (!f.getAttribute('src')) f.src = url + '?integre=1';
  }, function () { off.hidden = false; f.hidden = true; f.removeAttribute('src'); setTimeout(function () { if (document.getElementById('p-serveurs').classList.contains('on')) srvFrame(); }, 5000); });
}
(function gsrv() {
  var next = function () { setTimeout(gsrv, 10000); };
  if (document.hidden) return next();
  fetch('?part=serveurs', { cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (d) {
    document.getElementById('gsrv').innerHTML = d.html;
    var fr = document.getElementById('srv-frame');
    if (fr.dataset.old === '1' && d.on && !d.old) { fr.dataset.old = '0'; document.getElementById('srv-old').hidden = true; if (document.getElementById('p-serveurs').classList.contains('on')) srvFrame(); }   // nouvelle version lancée entre-temps
    var st = document.getElementById('side-srv'); st.className = 'st ' + (d.on ? 'on' : 'off'); st.lastChild.textContent = d.on ? 'Serveurs de jeux actifs' : 'Serveurs de jeux arrêtés';
  }).catch(function () {}).then(next);
})();
setInterval(function () {
  if (document.hidden) return;
  fetch('?part=devices', { cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (d) {
    document.getElementById('devices').innerHTML = d.html; document.getElementById('dev-n').textContent = d.n; document.getElementById('nav-dev').textContent = d.n || '';
  }).catch(function () {});
}, 15000);
</script>
<script src="perf.js?v=aad012a5"></script>
<script src="moderation.js?v=763e583f"></script>
</body></html>
