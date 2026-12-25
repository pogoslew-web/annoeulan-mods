<?php
/*
 * Annoeu'LAN — vote et tirage au sort partagés pendant une LAN.
 *
 * À déposer sur le serveur de la LAN, dans le même dossier que index.html / index.php.
 * Aucune base de données : l'état est gardé dans data/vote-state.json
 * (le dossier data/ doit être accessible en écriture par PHP). Fichier : data/vote-state.json.php
 *
 * API (réponses JSON) :
 *   GET  vote.php?action=state&cid=…                     état complet
 *   POST action=join        cid, name                      rejoindre / rester connecté (toutes les 10 s)
 *   POST action=leave       cid                            se déconnecter
 *   POST action=start_vote  cid, games[] (2 à 30 jeux)     lancer un vote
 *   POST action=vote        cid, game                      voter (on peut changer d'avis tant que c'est ouvert)
 *   POST action=close_vote  cid                            clore le vote et désigner le gagnant
 *   POST action=draw        cid, games[]                   tirage au sort partagé parmi les jeux donnés
 *   POST action=reset       cid                            effacer le vote et le dernier tirage
 */

header('Content-Type: application/json; charset=utf-8');
// Panneau d'administration (facultatif) : option « seul l'organisateur lance / clôt les votes »
$AL = is_file(dirname(__DIR__) . '/lib/annoeulan.php');
if ($AL) require_once dirname(__DIR__) . '/lib/annoeulan.php';
header('Cache-Control: no-store');

const ONLINE_SECONDS = 40;      // un joueur est « connecté » s'il a donné signe de vie depuis 40 s
const FORGET_SECONDS = 43200;   // on oublie les joueurs absents depuis 12 h
$dir  = $AL ? al_data_dir() : dirname(__DIR__) . '/data';
$file = $dir . '/vote-state.json.php';   // commence par une ligne PHP « exit » : illisible depuis un navigateur
$guard = "<?php exit; ?>\n";

function out($data, $code = 200) {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
function clean_id($v) {
    $v = (string)$v;
    return preg_match('/^[A-Za-z0-9_-]{6,64}$/', $v) ? $v : null;
}
function clean_game($v) {
    $v = (string)$v;
    return preg_match('/^[a-z0-9][a-z0-9._-]{0,120}$/', $v) ? $v : null;
}
function clean_name($v) {
    $v = trim(preg_replace('/\s+/u', ' ', strip_tags((string)$v)));
    return function_exists('mb_substr') ? mb_substr($v, 0, 24) : (preg_match('/^.{0,24}/us', $v, $m) ? $m[0] : '');
}
function games_param() {
    $g = $_POST['games'] ?? [];
    if (!is_array($g)) $g = explode(',', (string)$g);
    $g = array_values(array_unique(array_filter(array_map('clean_game', $g))));
    return array_slice($g, 0, 60);
}

if (!is_dir($dir) && !@mkdir($dir, 0775, true)) out(['ok' => false, 'error' => 'Dossier data/ impossible à créer'], 500);
$fp = @fopen($file, 'c+');
if (!$fp) out(['ok' => false, 'error' => 'Fichier data/vote-state.json.php non accessible en écriture'], 500);
flock($fp, LOCK_EX);
$raw   = stream_get_contents($fp);
if (strpos((string)$raw, $guard) === 0) $raw = substr($raw, strlen($guard));
$state = json_decode($raw ?: '', true);
if (!is_array($state)) $state = [];
$state += ['players' => [], 'session' => null, 'draw' => null, 'rev' => 0];

$now    = time();
$action = $_POST['action'] ?? $_GET['action'] ?? 'state';
$cid    = clean_id($_POST['cid'] ?? $_GET['cid'] ?? '');
// Pseudo du site (api/pseudo.php) : l'identifiant et le nom viennent du serveur, pas du navigateur
$me = ($AL && function_exists('al_me')) ? al_me() : null;
// En LAN, l'identifiant vient TOUJOURS du serveur (appareil reconnu) : un « cid » envoyé par le navigateur est ignoré,
// sinon il suffirait d'en changer pour voter plusieurs fois.
if ($AL) $cid = ($me && $me['dev'] !== '') ? $me['dev'] : null;
if ($AL && !al_is_lan_ip(al_client_ip())) out(['ok' => false, 'error' => 'Disponible uniquement sur le réseau de la LAN'], 403);
if ($me && $me['banned'] && $action !== 'state') out(['ok' => false, 'error' => al_write_block(false)], 403);
$changed = false;
$touched = false;                 // seulement « vu à » mis à jour : écrit sans réveiller les autres appareils

foreach ($state['players'] as $id => $p) {
    if ($now - ($p['seen'] ?? 0) > FORGET_SECONDS) { unset($state['players'][$id]); $changed = true; }
}
$name_of = function ($id) use (&$state) { return $state['players'][$id]['name'] ?? 'Quelqu’un'; };

if ($action !== 'state' && !$cid) out(['ok' => false, 'error' => $AL ? 'Appareil non reconnu : recharge la page.' : 'Identifiant manquant'], 400);
$admin_only = $AL && !empty(al_site()['settings']['vote_admin_only']);
$is_admin = $AL && al_is_admin();
if ($admin_only && !$is_admin && in_array($action, ['start_vote', 'close_vote', 'reset', 'draw'], true)) {
    flock($fp, LOCK_UN); fclose($fp);
    out(['ok' => false, 'error' => 'Réservé à l’organisateur : connecte-toi au panneau d’administration sur cet appareil.'], 403);
}

// voter, lancer, clore ou tirer au sort : pseudo protégé obligatoire (l'organisateur connecté au panneau peut toujours)
if ($AL && $me && in_array($action, ['vote', 'start_vote', 'close_vote', 'draw', 'reset'], true) && !$is_admin) {
    $blk = al_write_block();
    if ($blk !== '') { flock($fp, LOCK_UN); fclose($fp); out(['ok' => false, 'error' => $blk, 'need_pseudo' => true], 403); }
}

switch ($action) {
    case 'state':
        // signe de vie : écrit au plus toutes les 15 s (« connecté » = vu depuis 40 s), sans changer la révision
        if ($cid && isset($state['players'][$cid]) && $now - (int)$state['players'][$cid]['seen'] >= 15) { $state['players'][$cid]['seen'] = $now; $touched = true; }
        break;

    case 'join':
        // en LAN : uniquement le pseudo réservé et protégé de l'appareil (jamais un nom envoyé par le navigateur)
        if ($me) { $blk = al_write_block(); if ($blk !== '') out(['ok' => false, 'error' => $blk, 'need_pseudo' => true], 403); $name = $me['name']; }
        else $name = clean_name($_POST['name'] ?? '');
        if ($name === '') out(['ok' => false, 'error' => 'Choisis un pseudo'], 400);
        $old = $state['players'][$cid] ?? null;
        if ($old && $old['name'] === $name && $now - (int)$old['seen'] < 15) break;          // déjà à jour : aucune écriture
        $state['players'][$cid] = ['name' => $name, 'seen' => $now];
        if ($old && $old['name'] === $name && $now - (int)$old['seen'] <= ONLINE_SECONDS) $touched = true; else $changed = true;
        break;

    case 'leave':
        unset($state['players'][$cid]);
        $changed = true;
        break;

    case 'start_vote':
        $games = games_param();
        if (count($games) < 2) out(['ok' => false, 'error' => 'Choisis au moins 2 jeux'], 400);
        $state['session'] = ['id' => bin2hex(random_bytes(4)), 'status' => 'open', 'games' => array_slice($games, 0, 30),
                             'votes' => (object)[], 'by' => $name_of($cid), 'at' => $now, 'winner' => null, 'tie' => false];
        $changed = true;
        break;

    case 'vote':
        $s = &$state['session'];
        $game = clean_game($_POST['game'] ?? '');
        if (!$s || $s['status'] !== 'open') out(['ok' => false, 'error' => 'Aucun vote en cours'], 409);
        if (!$game || !in_array($game, $s['games'], true)) out(['ok' => false, 'error' => 'Jeu inconnu'], 400);
        $votes = (array)$s['votes'];
        $votes[$cid] = $game;
        $s['votes'] = (object)$votes;
        unset($s);
        $changed = true;
        break;

    case 'close_vote':
        $s = &$state['session'];
        if (!$s || $s['status'] !== 'open') out(['ok' => false, 'error' => 'Aucun vote en cours'], 409);
        $count = array_count_values(array_values((array)$s['votes']));
        if ($count) {
            $max  = max($count);
            $best = array_keys(array_filter($count, function ($n) use ($max) { return $n === $max; }));
            $s['winner'] = $best[random_int(0, count($best) - 1)];
            $s['tie'] = count($best) > 1;
        } else {
            $s['winner'] = $s['games'][random_int(0, count($s['games']) - 1)];
            $s['tie'] = true;
        }
        $s['status'] = 'closed';
        $s['closed_by'] = $name_of($cid);
        $s['closed_at'] = $now;
        unset($s);
        $changed = true;
        break;

    case 'draw':
        $games = games_param();
        if (!$games) out(['ok' => false, 'error' => 'Aucun jeu à tirer'], 400);
        $state['draw'] = ['id' => bin2hex(random_bytes(4)), 'game' => $games[random_int(0, count($games) - 1)],
                          'pool' => count($games), 'by' => $name_of($cid), 'at' => $now];
        $changed = true;
        break;

    case 'reset':
        $state['session'] = null;
        $state['draw'] = null;
        $changed = true;
        break;

    default:
        out(['ok' => false, 'error' => 'Action inconnue'], 400);
}

if ($changed || $touched) {
    if ($changed) $state['rev']++;
    $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json !== false) {                                    // ne jamais vider le fichier si l'encodage échoue
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, $guard . $json);
        fflush($fp);
    }
}
flock($fp, LOCK_UN);
fclose($fp);

// Réponse : on ne renvoie pas les identifiants des autres joueurs
$online = [];
foreach ($state['players'] as $id => $p) {
    if ($now - $p['seen'] <= ONLINE_SECONDS) $online[] = ['name' => $p['name'], 'me' => $id === $cid];
}
usort($online, function ($a, $b) { return strcasecmp($a['name'], $b['name']); });

$session = $state['session'];
if ($session) {
    $votes = (array)$session['votes'];
    $tally = array_fill_keys($session['games'], 0);
    foreach ($votes as $g) if (isset($tally[$g])) $tally[$g]++;
    $session['tally'] = $tally;
    $session['voters'] = count($votes);
    $session['my_vote'] = $cid && isset($votes[$cid]) ? $votes[$cid] : null;
    unset($session['votes']);
}

out(['ok' => true, 'api' => 'annoeulan-vote', 'version' => 1, 'rev' => $state['rev'], 'now' => $now, 'admin_only' => $admin_only, 'is_admin' => $is_admin,
     'online' => $online, 'session' => $session, 'draw' => $state['draw']]);
