<?php
/*
 * Panneau LAN — à ouvrir sur le PC serveur : http://localhost/lan-admin/
 *
 * - liste les sites installés dans le dossier www de WAMP ;
 * - désactive / réactive un site pour les autres PC du réseau (le PC serveur le voit toujours) ;
 * - réserve les pages d'administration de chaque site (admin*.php|html|js|css) au PC serveur.
 *
 * Tout passe par un bloc « lan-admin » ajouté en tête du fichier .htaccess de chaque site :
 * Apache le relit à chaque requête, aucun redémarrage n'est nécessaire.
 * Aucun accès internet n'est utilisé.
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
    return array_keys($out);
}
function is_local_request(): bool {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    if (strpos($ip, '::ffff:') === 0) $ip = substr($ip, 7);
    if ($ip === '::1' || strpos($ip, '127.') === 0) return true;
    return in_array($ip, own_ips(), true);
}
if (!is_local_request()) {
    http_response_code(403);
    readfile(__DIR__ . '/admin-local.html');
    exit;
}

/* ---------- 2. sites ---------- */
$WWW = dirname(__DIR__);
$DATA = __DIR__ . '/data';
$LOG = $DATA . '/journal.json.php';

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
function is_disabled_block(string $block): bool { return strpos($block, '<If ') !== false; }
function build_block(bool $disabled, array $ips): string {
    $nl = "\r\n";
    $b = MARK_START . ' (gere automatiquement par http://localhost/' . PANEL . '/ : ne pas modifier)' . $nl
       . '# Administration : uniquement sur le PC serveur' . $nl
       . '<FilesMatch "^admin.*\.(php|html|js|css)$">' . $nl
       . '  Require local' . $nl
       . '  ErrorDocument 403 /' . PANEL . '/admin-local.html' . $nl
       . '</FilesMatch>' . $nl;
    if ($disabled) {
        $cond = "! -R '127.0.0.0/8' && ! -R '::1/128'";
        foreach ($ips as $ip) $cond .= " && ! -R '" . $ip . "/32'";
        $b .= '# Site DESACTIVE : seul le PC serveur y accede' . $nl
            . '<If "' . $cond . '">' . $nl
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
    return ['block' => $block, 'disabled' => $block !== '' && is_disabled_block($block), 'protected' => $block !== '' || preg_match('#FilesMatch "\^admin#', $txt)];
}
function write_state(string $dir, bool $disabled, array $ips): bool {
    $f = "$dir/.htaccess";
    $txt = is_file($f) ? (string)@file_get_contents($f) : '';
    if ($txt !== '' && !is_file("$f.avant-lan-admin") && strpos($txt, MARK_START) === false) @copy($f, "$f.avant-lan-admin");
    [, $rest] = split_htaccess($txt);
    if (trim($rest) === '') $rest = "Require all granted\r\n";
    $new = build_block($disabled, $ips) . ltrim($rest, "\r\n");
    if ($new === $txt) return true;
    return @file_put_contents($f, $new, LOCK_EX) !== false;
}
function journal(string $file, ?string $line = null): array {
    $l = [];
    if (is_file($file)) { $raw = (string)@file_get_contents($file); $raw = preg_replace('/^<\?php exit; \?>\n/', '', $raw); $l = json_decode($raw, true) ?: []; }
    if ($line !== null) {
        array_unshift($l, ['t' => time(), 'm' => $line]);
        $l = array_slice($l, 0, 30);
        if (!is_dir(dirname($file))) @mkdir(dirname($file), 0775, true);
        @file_put_contents($file, "<?php exit; ?>\n" . json_encode($l, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
    }
    return $l;
}

$ips = own_ips();
$sites = list_sites($WWW);
$errors = [];

/* remise à niveau à chaque ouverture : protection admin partout, état conservé, IP du serveur à jour */
foreach ($sites as $s) {
    $st = site_state("$WWW/$s");
    $want = build_block($st['disabled'], $ips);
    if ($st['block'] !== $want && !write_state("$WWW/$s", $st['disabled'], $ips)) $errors[] = "Impossible d’écrire $s/.htaccess (droits du dossier ?).";
}

/* ---------- 3. actions (POST + jeton anti-rejeu) ---------- */
session_name('lanadmin');
session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Strict']);
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
$flash = $_SESSION['flash'] ?? null; unset($_SESSION['flash']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        $_SESSION['flash'] = ['err', 'Formulaire expiré : recommence.'];
    } else {
        $act = (string)($_POST['act'] ?? '');
        $target = (string)($_POST['site'] ?? '');
        $todo = [];
        if ($act === 'all-off' || $act === 'all-on') { foreach ($sites as $s) $todo[$s] = $act === 'all-off'; }
        elseif (($act === 'off' || $act === 'on') && in_array($target, $sites, true)) $todo[$target] = $act === 'off';
        $ok = []; $ko = [];
        foreach ($todo as $s => $off) { if (write_state("$WWW/$s", $off, $ips)) $ok[] = $s; else $ko[] = $s; }
        if ($ok) {
            $verb = count($todo) > 1 ? ($act === 'all-off' ? 'Tous les sites désactivés' : 'Tous les sites réactivés')
                                     : (reset($todo) ? 'Site désactivé : ' : 'Site réactivé : ') . $ok[0];
            journal($LOG, $verb);
            $_SESSION['flash'] = ['ok', $verb . '.'];
        }
        if ($ko) $_SESSION['flash'] = ['err', 'Échec pour : ' . implode(', ', $ko) . ' (droits d’écriture sur .htaccess ?).'];
    }
    header('Location: ./');
    exit;
}

$log = journal($LOG);
$lanIp = $ips[0] ?? '';
$active = 0; foreach ($sites as $s) if (!site_state("$WWW/$s")['disabled']) $active++;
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
.top{position:sticky;top:0;z-index:5;display:flex;align-items:center;gap:12px;padding:12px 24px;background:color-mix(in srgb,var(--bg) 88%,transparent);backdrop-filter:blur(10px);border-bottom:1px solid var(--line)}
.logo{width:30px;height:30px;border-radius:8px;background:var(--accent);color:var(--ink);display:grid;place-items:center}
.brand{font:700 15px var(--mono)}.brand span{color:var(--accent)}
.pill{padding:2px 8px;border:1px solid var(--line2);border-radius:999px;font:600 11px var(--mono);color:var(--muted)}
.sp{flex:1}
.ip{display:inline-flex;align-items:center;gap:7px;padding:5px 10px;border:1px solid var(--line2);border-radius:999px;background:var(--card);font:12px var(--mono)}
.ip:before{content:"";width:7px;height:7px;border-radius:50%;background:var(--ok)}
.tbtn{width:34px;height:34px;border:1px solid var(--line2);border-radius:8px;background:var(--card);color:var(--muted);cursor:pointer;display:grid;place-items:center}
.wrap{max-width:1000px;margin:0 auto;padding:34px 24px 60px}
.path{font:12px var(--mono);color:var(--faint);margin-bottom:8px}
h1{margin:0;font-size:clamp(26px,3vw,32px);letter-spacing:-.025em}
.sub{font:13px var(--mono);color:var(--muted);margin:8px 0 26px}.sub:before{content:"// ";color:var(--accent)}
.note{display:flex;gap:12px;padding:14px 16px;margin-bottom:22px;border:1px solid color-mix(in srgb,var(--accent) 25%,transparent);border-left:3px solid var(--accent);border-radius:8px;background:color-mix(in srgb,var(--accent) 6%,transparent);color:var(--muted);font-size:14px}
.note b{color:var(--text)}
.flash{padding:12px 16px;border-radius:8px;margin-bottom:18px;border:1px solid;font-weight:600}
.flash.ok{color:var(--ok);border-color:color-mix(in srgb,var(--ok) 40%,transparent);background:color-mix(in srgb,var(--ok) 8%,transparent)}
.flash.err{color:var(--err);border-color:color-mix(in srgb,var(--err) 40%,transparent);background:color-mix(in srgb,var(--err) 8%,transparent)}
.bar{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:14px}
.bar .count{font:13px var(--mono);color:var(--muted);flex:1}.bar .count b{color:var(--text)}
.list{display:grid;gap:12px}
.site{display:grid;grid-template-columns:auto minmax(0,1fr) auto;gap:16px;align-items:center;padding:16px 18px;background:var(--card);border:1px solid var(--line);border-radius:10px;transition:border-color .15s}
.site:hover{border-color:var(--line2)}
.site.off{background:var(--card2)}
.dot{width:10px;height:10px;border-radius:50%;background:var(--ok);box-shadow:0 0 0 4px color-mix(in srgb,var(--ok) 15%,transparent)}
.site.off .dot{background:var(--faint);box-shadow:none}
.name{font-weight:650;font-size:16px}.name small{font:12px var(--mono);color:var(--muted);margin-left:8px;font-weight:400}
.meta{display:flex;gap:8px;flex-wrap:wrap;margin-top:6px;font:12px var(--mono);color:var(--muted)}
.meta a{color:var(--accent);text-decoration:none}.meta a:hover{text-decoration:underline}
.tag{padding:1px 7px;border-radius:6px;border:1px solid var(--line2)}
.tag.on{color:var(--ok);border-color:color-mix(in srgb,var(--ok) 40%,transparent)}
.tag.off{color:var(--warn);border-color:color-mix(in srgb,var(--warn) 45%,transparent)}
.btn{display:inline-flex;align-items:center;gap:7px;min-height:38px;padding:8px 16px;border-radius:8px;border:1px solid var(--accent);background:var(--accent);color:var(--ink);font:600 14px var(--sans);cursor:pointer;white-space:nowrap}
.btn:hover{filter:brightness(1.08)}
.btn.ghost{background:transparent;border-color:var(--line2);color:var(--text)}
.btn.ghost:hover{background:var(--card2);filter:none}
.btn.warn{background:transparent;border-color:color-mix(in srgb,var(--warn) 55%,transparent);color:var(--warn)}
.btn.warn:hover{background:color-mix(in srgb,var(--warn) 10%,transparent);filter:none}
form{margin:0}
.empty{padding:40px;text-align:center;border:1px dashed var(--line2);border-radius:10px;color:var(--muted)}
h2{font-size:15px;margin:34px 0 10px}
.log{border:1px solid var(--line);border-radius:10px;background:var(--card);overflow:hidden}
.log div{display:flex;gap:14px;padding:9px 14px;border-top:1px solid var(--line);font-size:13.5px}.log div:first-child{border-top:0}
.log time{font:12px var(--mono);color:var(--muted);white-space:nowrap}
@media(max-width:640px){.site{grid-template-columns:auto 1fr}.site form{grid-column:1/-1}.site .btn{width:100%;justify-content:center}.top{padding:10px 14px}.ip{display:none}}
</style>
<script>try{if(localStorage.getItem('annoeulan-theme')==='light')document.documentElement.setAttribute('data-theme','light')}catch(e){}</script>
</head><body>
<div class="top">
  <div class="logo"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="6" rx="1.5"/><rect x="3" y="14" width="18" height="6" rx="1.5"/><line x1="7" y1="7" x2="7.01" y2="7"/><line x1="7" y1="17" x2="7.01" y2="17"/></svg></div>
  <div class="brand">lan<span>-admin</span></div><span class="pill">PC serveur</span>
  <div class="sp"></div>
  <?php if ($lanIp): ?><span class="ip"><?= h($lanIp) ?></span><?php endif; ?>
  <button class="tbtn" type="button" title="Mode clair / sombre" onclick="var d=document.documentElement,l=d.getAttribute('data-theme')!=='light';if(l)d.setAttribute('data-theme','light');else d.removeAttribute('data-theme');try{localStorage.setItem('annoeulan-theme',l?'light':'dark')}catch(e){}">
    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></svg>
  </button>
</div>
<div class="wrap">
  <div class="path">~/wamp64/www</div>
  <h1>Sites du serveur</h1>
  <p class="sub"><?= count($sites) ?> site<?= count($sites) > 1 ? 's' : '' ?> · <?= $active ?> actif<?= $active > 1 ? 's' : '' ?></p>

  <div class="note"><div>
    <b>Désactiver</b> un site le coupe pour les autres PC de la LAN : ils voient une page « site désactivé ». Ce PC le voit toujours.
    Les <b>pages d’administration</b> de chaque site ne s’ouvrent que sur ce PC (<code>http://localhost/…</code>). Ce panneau aussi.
  </div></div>

  <?php foreach ($errors as $e): ?><div class="flash err"><?= h($e) ?></div><?php endforeach; ?>
  <?php if ($flash): ?><div class="flash <?= h($flash[0]) ?>"><?= h($flash[1]) ?></div><?php endif; ?>

  <?php if (!$sites): ?>
    <div class="empty">Aucun site trouvé dans <code><?= h($WWW) ?></code>.</div>
  <?php else: ?>
  <div class="bar">
    <span class="count"><b><?= $active ?></b> / <?= count($sites) ?> accessibles aux joueurs</span>
    <form method="post"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><button class="btn warn" name="act" value="all-off">Tout désactiver</button></form>
    <form method="post"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><button class="btn ghost" name="act" value="all-on">Tout réactiver</button></form>
  </div>
  <div class="list">
  <?php foreach ($sites as $s): $st = site_state("$WWW/$s"); $t = site_title("$WWW/$s"); $off = $st['disabled']; ?>
    <div class="site<?= $off ? ' off' : '' ?>">
      <span class="dot" aria-hidden="true"></span>
      <div style="min-width:0">
        <div class="name"><?= h($s) ?><?php if ($t): ?><small><?= h($t) ?></small><?php endif; ?></div>
        <div class="meta">
          <span class="tag <?= $off ? 'off' : 'on' ?>"><?= $off ? 'désactivé' : 'en ligne' ?></span>
          <span class="tag" title="admin*.php / admin*.html réservés à ce PC">admin : PC serveur</span>
          <a href="/<?= rawurlencode($s) ?>/" target="_blank">ouvrir ↗</a>
          <?php if ($lanIp): ?><span>http://<?= h($lanIp) ?>/<?= h($s) ?>/</span><?php endif; ?>
        </div>
      </div>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="site" value="<?= h($s) ?>">
        <?php if ($off): ?><button class="btn" name="act" value="on">Réactiver</button>
        <?php else: ?><button class="btn ghost" name="act" value="off">Désactiver</button><?php endif; ?>
      </form>
    </div>
  <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <?php if ($log): ?>
  <h2>Historique</h2>
  <div class="log"><?php foreach (array_slice($log, 0, 10) as $l): ?><div><time><?= h(date('d/m H:i', (int)$l['t'])) ?></time><span><?= h($l['m']) ?></span></div><?php endforeach; ?></div>
  <?php endif; ?>
</div>
</body></html>
