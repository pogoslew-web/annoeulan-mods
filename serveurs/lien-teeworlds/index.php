<?php
/* Teeworlds dans le navigateur : http://<PC serveur>/teeworlds amène les joueurs à la partie en cours.
 * Les parties (teeworldsweb) sont celles que le Panneau LAN a lancées. Le pseudo est demandé une seule fois : c'est
 * celui du site (js/core.js le note dans ce navigateur, clé al:pseudo), sinon celui choisi ici.
 *   ?partie=8304   cette partie-là      #pseudo=Nom   nouveau pseudo, changé sur la page du jeu */
ini_set('display_errors', '0');
$nonce = base64_encode(random_bytes(12));
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; script-src 'nonce-$nonce'; frame-ancestors 'self'; base-uri 'none'; form-action 'none'");

function tw_h($t) { return htmlspecialchars((string)$t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

/** L'adresse que le joueur a tapée si c'est une IP ou localhost, sinon celle donnée par le panneau. */
function tw_host($ip) {
    $h = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    $h = preg_replace('/:\d+$/', '', $h);
    if ($h === 'localhost' || filter_var($h, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return $h;
    // par le nom du PC : l'adresse de la connexion par laquelle le joueur arrive (câble ou Wi-Fi)
    $via = (string)preg_replace('/^::ffff:/', '', (string)($_SERVER['SERVER_ADDR'] ?? ''));
    if (filter_var($via, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && strpos($via, '127.') !== 0) return $via;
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
        $l[] = ['port' => $p, 'ip' => (string)($s['ip'] ?? ''), 'name' => (string)($s['name'] ?? 'Teeworlds'), 'mode' => (string)($s['mode'] ?? ''), 'map' => (string)($s['mapName'] ?? $s['map'] ?? ''), 'players' => (int)($s['players'] ?? 0), 'max' => (int)($s['max'] ?? 0)];
    }
    return $l;
}

$l = tw_parties();
$url = function ($p) { return 'http://' . tw_host($p['ip']) . ':' . $p['port'] . '/'; };
$go = '';                                       // une seule partie, ou celle demandée : on y va sans rien choisir
foreach ($l ?: [] as $p) if (count($l) === 1 || (string)$p['port'] === (string)($_GET['partie'] ?? '')) $go = $url($p);
if (!$l) http_response_code(503);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?php if (!$l): ?><meta http-equiv="refresh" content="8">
<?php endif; ?>
<title>Teeworlds</title>
<link rel="icon" href="data:,">
<style>
*{box-sizing:border-box}[hidden]{display:none!important}
body{margin:0;min-height:100vh;display:flex;padding:16px;background:linear-gradient(#3b7fd1,#86b3e0 70%,#a9c8e6) fixed;color:#fff;font:17px/1.45 "Segoe UI",system-ui,sans-serif}
main{margin:auto;width:100%;max-width:460px;padding:26px;border-radius:14px;background:#1c2f52f2}
h1{margin:0 0 8px;font-size:26px}p{margin:0 0 14px;color:#d5e0f3}label{display:block;margin-bottom:6px;font-weight:600}
input{width:100%;font:inherit;padding:11px 12px;border-radius:8px;border:2px solid #3d5a8f;background:#0f1b33;color:#fff}
.b{display:block;width:100%;margin-top:12px;padding:13px 16px;border:0;border-radius:8px;background:#ffcb21;color:#1c2436;font:inherit;font-weight:700;text-align:center;text-decoration:none;overflow-wrap:anywhere;cursor:pointer}
.b:hover{background:#ffd95a}.b:focus-visible,input:focus-visible{outline:3px solid #fff;outline-offset:2px}.b small{display:block;font-weight:500}
</style>
</head>
<body>
<main id="p" data-go="<?= tw_h($go) ?>">
<h1>Teeworlds</h1>
<?php if ($l): ?>
<form id="f">
<label for="n">Ton pseudo</label>
<input id="n" maxlength="15" autocomplete="nickname" spellcheck="false" required>
<?php if ($go !== ''): ?>
<button class="b">Jouer</button>
<?php else: ?>
<p style="margin:16px 0 0">Choisis ta partie :</p>
<?php foreach ($l as $p): ?>
<a class="b" href="<?= tw_h($url($p)) ?>"><?= tw_h($p['name']) ?><small><?= tw_h(implode(', ', array_filter([$p['mode'], $p['map'], $p['players'] . ' / ' . $p['max'] . ' joueurs'], 'strlen'))) ?></small></a>
<?php endforeach; ?>
<?php endif; ?>
</form>
<?php elseif ($l === null): ?>
<p>Le Panneau LAN n'est pas ouvert sur le PC serveur. Cette page se recharge toute seule.</p>
<?php else: ?>
<p>Pas encore de partie. Dès que l'organisateur en lance une, cette page t'y amène toute seule.</p>
<?php endif; ?>
</main>
<script nonce="<?= $nonce ?>">
(function () {
  'use strict';
  var KEY = 'al:pseudo', go = document.getElementById('p').dataset.go, f = document.getElementById('f'), nom = '';
  function lire() { try { return localStorage.getItem(KEY) || ''; } catch (e) { return ''; } }
  function garder(n) { try { localStorage.setItem(KEY, n); } catch (e) {} }
  var neuf = new URLSearchParams(location.hash.slice(1)).get('pseudo');
  if (neuf) { garder(neuf.trim()); history.replaceState(null, '', location.pathname + location.search); }
  nom = (neuf || lire()).trim();
  function aller(u, n) { location.replace(u + '#pseudo=' + encodeURIComponent(n)); }
  if (!f) return;
  var i = document.getElementById('n');
  i.value = nom;
  if (go && nom) { f.hidden = true; return aller(go, nom); }
  if (!nom) i.focus();
  function pret() { var n = i.value.trim(); if (!n) { i.focus(); return ''; } garder(n); return n; }
  f.addEventListener('submit', function (e) { e.preventDefault(); var n = pret(); if (n && go) aller(go, n); });
  f.addEventListener('click', function (e) { var a = e.target.closest('a'); if (!a) return; e.preventDefault(); var n = pret(); if (n) aller(a.href, n); });
  window.addEventListener('pageshow', function (e) { if (e.persisted) location.reload(); });
})();
</script>
</body>
</html>
