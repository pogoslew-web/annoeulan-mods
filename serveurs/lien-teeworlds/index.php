<?php
/* Teeworlds dans le navigateur : http://<PC serveur>/teeworlds amène les joueurs à la partie en cours.
 * Les parties sont celles que le Panneau LAN a lancées (son adresse publique, sur ce PC). Rien n'est enregistré. */
ini_set('display_errors', '0');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'self'; base-uri 'none'; form-action 'none'");

function tw_h($t) { return htmlspecialchars((string)$t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

/** L'adresse que le joueur a tapée si c'est une IP ou localhost, sinon celle donnée par le panneau. */
function tw_host($ip) {
    $h = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    $h = preg_replace('/:\d+$/', '', $h);
    if ($h === 'localhost' || filter_var($h, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return $h;
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? $ip : 'localhost';
}

/** Les parties ouvertes, ou null si le Panneau LAN est fermé. */
function tw_parties() {
    $t = (string)@file_get_contents(dirname(__DIR__) . '/lan-admin/data/serveurs.json.php');
    $c = json_decode((string)preg_replace('/^<\?php.*?\?>\s*/s', '', $t), true);
    $port = (int)($c['port'] ?? 8090);
    if ($port < 1024 || $port > 65535) return null;
    $ctx = stream_context_create(['http' => ['timeout' => 2, 'header' => "Host: localhost:$port\r\n"]]);
    $d = json_decode((string)@file_get_contents("http://127.0.0.1:$port/api/public", false, $ctx, 0, 1048576), true);
    if (!is_array($d) || !is_array($d['servers'] ?? null)) return null;
    $l = [];
    foreach ($d['servers'] as $s) {
        $p = (int)($s['port'] ?? 0);
        if (($s['game'] ?? '') !== 'teeworldsweb' || !empty($s['host']) || ($s['state'] ?? '') !== 'running' || $p < 1024 || $p > 65535) continue;
        $l[] = ['port' => $p, 'ip' => (string)($s['ip'] ?? ''), 'name' => (string)($s['name'] ?? 'Teeworlds'), 'mode' => (string)($s['mode'] ?? ''), 'players' => (int)($s['players'] ?? 0), 'max' => (int)($s['max'] ?? 0)];
    }
    return $l;
}

$l = tw_parties();
$url = function ($p) { return 'http://' . tw_host($p['ip']) . ':' . $p['port'] . '/'; };
if ($l && count($l) === 1) { header('Location: ' . $url($l[0]), true, 302); exit; }
if (!$l) http_response_code(503);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta http-equiv="refresh" content="<?= $l ? 30 : 8 ?>">
<title>Teeworlds</title>
<link rel="icon" href="data:,">
<style>
body{margin:0;min-height:100vh;display:grid;place-items:center;padding:20px;box-sizing:border-box;background:linear-gradient(#5b8fd6,#a9cdf0);color:#fff;font:17px/1.5 "Segoe UI",system-ui,sans-serif}
main{width:100%;max-width:460px;box-sizing:border-box;padding:28px;border-radius:16px;background:#16243fee;text-align:center}
h1{margin:0 0 10px;font-size:26px}p{margin:0;color:#d5e0f3}
a{display:block;margin-top:12px;padding:14px 16px;border-radius:10px;background:#f2a62b;color:#20160a;font-weight:700;text-decoration:none;overflow-wrap:anywhere}
a:hover,a:focus-visible{background:#ffbe52}a small{display:block;font-weight:500}
</style>
</head>
<body>
<main>
<h1>Teeworlds</h1>
<?php if ($l): ?>
<p>Choisis ta partie :</p>
<?php foreach ($l as $p): ?>
<a href="<?= tw_h($url($p)) ?>"><?= tw_h($p['name']) ?><small><?= tw_h(($p['mode'] !== '' ? $p['mode'] . ', ' : '') . $p['players'] . ' / ' . $p['max'] . ' joueurs') ?></small></a>
<?php endforeach; ?>
<?php elseif ($l === null): ?>
<p>Le Panneau LAN n'est pas ouvert sur le PC serveur. Cette page se recharge toute seule.</p>
<?php else: ?>
<p>Pas encore de partie. Dès que l'organisateur en lance une, cette page t'y amène toute seule.</p>
<?php endif; ?>
</main>
</body>
</html>
