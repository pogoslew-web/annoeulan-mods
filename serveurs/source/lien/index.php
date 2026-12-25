<?php
/* tw-lien 2 : Teeworlds dans le navigateur (teeworldsweb). http://<PC serveur>/teeworlds amène les joueurs à la partie en cours.
 * Fichier posé et mis à jour tout seul par « Teeworlds Web » ou par « Serveurs AnnoeuLan ». Il ne dépend d'aucun des deux :
 * il demande à ce PC quelles parties répondent sur les ports de Teeworlds (8304 à 8310).
 * Sans WAMP, le programme sert lui-même la page ci-dessous (lien.go remplace les deux valeurs $nonce et $json).
 * Le pseudo est demandé une seule fois : celui du site (js/core.js, clé al:pseudo de ce navigateur), sinon celui choisi ici.
 *   ?partie=8304   cette partie-là      #pseudo=Nom   nouveau pseudo, changé sur la page du jeu      ?sonde   la page répond */
ini_set('display_errors', '0');
$nonce = bin2hex(random_bytes(12));
header('X-Teeworlds-Lien: 2');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; script-src 'nonce-$nonce'; img-src data:; frame-ancestors 'self'; base-uri 'none'; form-action 'none'");
if (isset($_GET['sonde'])) { http_response_code(204); exit; }

/** L'adresse que le joueur a tapée si c'est une IP ou localhost, sinon (nom du PC) celle de la connexion par laquelle il arrive. */
function tw_host() {
    $h = preg_replace('/:\d+$/', '', strtolower((string)($_SERVER['HTTP_HOST'] ?? '')));
    if ($h === 'localhost' || filter_var($h, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return $h;
    $via = (string)preg_replace('/^::ffff:/', '', (string)($_SERVER['SERVER_ADDR'] ?? ''));
    if (filter_var($via, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && strpos($via, '127.') !== 0) return $via;
    return preg_match('/^[a-z0-9.-]{1,80}$/', $h) ? $h : 'localhost';
}

/** Les parties qui répondent sur ce PC. Tous les ports sont essayés en même temps : 0,4 s au plus. */
function tw_parties() {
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
        if (!is_array($d) || (int)($d['port'] ?? 0) !== $p) continue;
        $l[] = ['port' => $p, 'name' => (string)($d['name'] ?? 'Teeworlds'), 'mode' => (string)($d['mode'] ?? ''), 'map' => (string)($d['map'] ?? ''), 'players' => (int)($d['players'] ?? 0), 'max' => (int)($d['max'] ?? 0)];
    }
    return $l;
}

$json = json_encode(['host' => tw_host(), 'parties' => tw_parties()], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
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
<main>
<h1>Teeworlds</h1>
<p id="vide" hidden>Pas encore de partie. Dès que l'organisateur en lance une, cette page t'y amène toute seule.</p>
<form id="f" hidden>
<label for="n">Ton pseudo</label>
<input id="n" maxlength="15" autocomplete="nickname" spellcheck="false" required>
<button class="b" id="ok" hidden>Jouer</button>
<div id="l" hidden><p style="margin:16px 0 0">Choisis ta partie :</p></div>
</form>
<noscript><p>Active JavaScript dans ce navigateur : le jeu en a besoin.</p></noscript>
</main>
<script type="application/json" id="d"><?= $json ?></script>
<script nonce="<?= $nonce ?>">
(function () {
  'use strict';
  var KEY = 'al:pseudo', $ = function (i) { return document.getElementById(i); }, d = JSON.parse($('d').textContent), l = d.parties || [], f = $('f'), i = $('n');
  function lire() { try { return localStorage.getItem(KEY) || ''; } catch (e) { return ''; } }
  function garder(n) { try { localStorage.setItem(KEY, n); } catch (e) {} }
  var neuf = (new URLSearchParams(location.hash.slice(1)).get('pseudo') || '').trim();
  if (neuf) { garder(neuf); history.replaceState(null, '', location.pathname + location.search); }
  var nom = neuf || lire().trim();
  window.addEventListener('pageshow', function (e) { if (e.persisted) location.reload(); });
  if (!l.length) { $('vide').hidden = false; setTimeout(function () { location.reload(); }, 8000); return; }
  var want = new URLSearchParams(location.search).get('partie');
  var go = l.length === 1 ? l[0] : l.filter(function (p) { return String(p.port) === want; })[0];   // une seule partie, ou celle demandée
  function aller(p, n) { location.replace('http://' + d.host + ':' + p.port + '/#pseudo=' + encodeURIComponent(n)); }
  function pret() { var n = i.value.trim(); if (!n) { i.focus(); return ''; } garder(n); return n; }
  i.value = nom;
  if (go && nom) return aller(go, nom);
  f.hidden = false;
  if (go) $('ok').hidden = false;
  else {
    $('l').hidden = false;
    l.forEach(function (p) {
      var b = document.createElement('button'), s = document.createElement('small');
      b.type = 'button'; b.className = 'b'; b.textContent = p.name;
      s.textContent = [p.mode, p.map, p.max ? p.players + ' / ' + p.max + ' joueurs' : ''].filter(Boolean).join(', ');
      b.appendChild(s); $('l').appendChild(b);
      b.addEventListener('click', function () { var n = pret(); if (n) aller(p, n); });
    });
  }
  f.addEventListener('submit', function (e) { e.preventDefault(); var n = pret(); if (n && go) aller(go, n); });
  if (!nom) i.focus();
})();
</script>
</body>
</html>
