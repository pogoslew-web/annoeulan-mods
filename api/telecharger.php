<?php
/*
 * Annoeu'LAN — téléchargement d'un jeu présent sur le PC serveur (réseau de la LAN uniquement).
 *   GET telecharger.php?jeu=ID          envoie le fichier (reprise possible : en-tête Range)
 *   GET telecharger.php?jeu=ID&info=1   JSON : le jeu est-il disponible ? (taille, nom du fichier)
 *   GET telecharger.php?jeu=ID&file=1&t=TICKET   JSON : file d'attente (réglage « Téléchargements en même temps »)
 *       {go: true, t} : c'est ton tour, télécharge avec &t=TICKET dans la minute ; {go: false, pos: 2} : 2e de la file
 * Les fichiers sont repérés par le panneau du serveur (http://localhost/lan-admin/ > Jeux sur les disques) :
 * seul un fichier de cette liste peut être envoyé.
 */
require dirname(__DIR__) . '/lib/annoeulan.php';

if (!al_is_lan_ip(al_client_ip())) al_json(['ok' => false, 'error' => 'Téléchargement disponible uniquement sur le réseau de la LAN.'], 403);

$id = (string)($_GET['jeu'] ?? '');
if (!preg_match('/^[a-z0-9][a-z0-9._-]{0,120}$/', $id)) al_json(['ok' => false, 'error' => 'Jeu inconnu.'], 400);
$f = al_game_file($id);

if (isset($_GET['info'])) {
    al_json(['ok' => true, 'api' => 'annoeulan-jeux', 'found' => (bool)$f, 'size' => $f ? $f['size'] : 0, 'name' => $f ? $f['name'] : '']);
}

if (!$f) {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Jeu absent du serveur</title>'
        . '<body style="font:16px system-ui,sans-serif;background:#0b0e14;color:#e6e9ef;display:grid;place-items:center;min-height:90vh;text-align:center;padding:20px">'
        . '<div><h1 style="font-size:22px">Ce jeu n’est pas sur le serveur</h1><p style="color:#8b93a5">Demande à l’organisateur de l’ajouter.</p>'
        . '<p><a style="color:#7aa2ff" href="javascript:history.back()">← Retour</a></p></div>';
    exit;
}

if (isset($_GET['file'])) {
    $tk = preg_replace('/[^a-f0-9]/', '', (string)($_GET['t'] ?? ''));
    al_json(['ok' => true] + al_dl_ticket($tk, al_client_ip(), $id));
}

/* une place dans la file : sinon le switch sature quand tout le monde télécharge en même temps */
$tk = preg_replace('/[^a-f0-9]/', '', (string)($_GET['t'] ?? ''));
$place = al_dl_start($tk, al_client_ip());
for ($w = 0; !$place && $tk !== '' && $w < 15; $w++) { sleep(1); $place = al_dl_take(al_dl_slots()); }   // place donnée, prise de justesse par un autre
if (!$place) {
    http_response_code(503);
    header('Retry-After: 20');
    header('Content-Type: text/plain; charset=utf-8');
    exit('Trop de téléchargements en cours sur la LAN. Retourne sur le site et clique sur Télécharger : tu passes dans la file d’attente et ton tour viendra tout seul.');
}

/* envoi du fichier, par morceaux, avec reprise (Range) */
@set_time_limit(0);
@ignore_user_abort(false);
if (function_exists('apache_setenv')) @apache_setenv('no-gzip', '1');
@ini_set('zlib.output_compression', '0');
while (ob_get_level()) ob_end_clean();

$size = (int)$f['size'];
$start = 0; $end = $size - 1;
if (isset($_SERVER['HTTP_RANGE']) && preg_match('/^bytes=(\d*)-(\d*)$/', trim($_SERVER['HTTP_RANGE']), $m) && ($m[1] !== '' || $m[2] !== '')) {
    if ($m[1] === '') { $start = max(0, $size - (int)$m[2]); }
    else { $start = (int)$m[1]; if ($m[2] !== '') $end = min($end, (int)$m[2]); }
    if ($start > $end || $start >= $size) { http_response_code(416); header("Content-Range: bytes */$size"); exit; }
    http_response_code(206);
    header("Content-Range: bytes $start-$end/$size");
}
$name = $f['name'];
$ascii = preg_replace('/[^A-Za-z0-9._ ()\[\]-]/', '_', $name);
header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name));
header('Accept-Ranges: bytes');
header('Content-Length: ' . ($end - $start + 1));
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

if ($start === 0) {
    try { al_update('downloads', function (&$d) use ($id) { $d[$id] = (int)($d[$id] ?? 0) + 1; }); } catch (Throwable $e) {}
}
// dernier jeu téléchargé par appareil (panneau du serveur : liste des appareils connectés)
try {
    $ip = al_client_ip();
    $log = al_read('downloads-log');
    if (($log[$ip]['game'] ?? '') !== $id || ($log[$ip]['at'] ?? 0) < time() - 60) {
        al_update('downloads-log', function (&$d) use ($ip, $id) {
            $d[$ip] = ['game' => $id, 'at' => time()];
            if (count($d) > 300) { uasort($d, function ($a, $b) { return $b['at'] <=> $a['at']; }); $d = array_slice($d, 0, 300, true); }
        });
    }
} catch (Throwable $e) {}

$fp = @fopen($f['path'], 'rb');
if (!$fp) exit;
if ($start) fseek($fp, $start);
$left = $end - $start + 1;
while ($left > 0 && !feof($fp)) {
    $chunk = fread($fp, (int)min(1048576, $left));
    if ($chunk === false || $chunk === '') break;
    echo $chunk;
    flush();
    $left -= strlen($chunk);
    if (connection_aborted()) break;
}
fclose($fp);
