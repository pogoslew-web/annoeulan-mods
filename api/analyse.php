<?php
/*
 * Annoeu'LAN — recherche des jeux sur les disques du PC serveur, quand le Panneau LAN n'est pas installé.
 *   GET   analyse.php                 état : { panneau, en_cours, at, found, total, disques, dossiers }
 *   POST  analyse.php  a=lancer       parcourt tous les disques (dossiers[] : dossiers en plus, un par ligne)
 *   POST  analyse.php  a=etape        avance d'environ 1 s ; à rappeler jusqu'à done
 * PC serveur uniquement, avec l'en-tête X-AnnoeuLan : une page d'un autre site ne peut pas l'envoyer.
 */
require dirname(__DIR__) . '/lib/annoeulan.php';
require dirname(__DIR__) . '/lib/disques.php';

if (!al_is_server_local(al_client_ip())) al_json(['ok' => false, 'error' => 'Sur le PC serveur uniquement.'], 403);
if (al_has_panel()) al_json(['ok' => true, 'api' => 'annoeulan-analyse', 'panneau' => true, 'done' => true, 'error' => '']);

$www = dirname(AL_ROOT); $site = basename(AL_ROOT); $data = al_data_dir();
$fScan = al_file('analyse'); $fConf = al_file('analyse-reglages'); $fJeux = al_file('jeux');
$cat = games_catalog_cached($www, [$site], $data);
$conf = read_json($fConf);
$found = function ($games) { return count(array_filter((array)$games, function ($e) { return !empty($e['path']); })); };

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $j = read_json($fJeux);
    al_json(['ok' => true, 'api' => 'annoeulan-analyse', 'panneau' => false, 'en_cours' => is_file($fScan), 'at' => (int)($j['scanned'] ?? 0),
        'found' => $found($j['games'] ?? []), 'total' => count($cat), 'disques' => list_drives(), 'dossiers' => array_values((array)($conf['scan_folders'] ?? []))]);
}
if (($_SERVER['HTTP_X_ANNOEULAN'] ?? '') !== '1') al_json(['ok' => false, 'error' => 'Demande refusée.'], 403);
$a = (string)($_POST['a'] ?? '');

// verrou : l'installateur et la page d'administration ne peuvent pas avancer la même analyse en même temps
$lk = @fopen($data . '/analyse.lock', 'c');
if ($lk && !flock($lk, LOCK_EX | LOCK_NB)) al_json(['ok' => true, 'busy' => true, 'done' => false]);

if ($a === 'lancer') {
    $bad = [];
    if (isset($_POST['dossiers'])) {
        $l = [];
        foreach (preg_split('/\r?\n/', (string)$_POST['dossiers']) as $f) {
            $f = trim($f, " \t\"'"); if ($f === '') continue;
            if (@is_dir($f)) $l[] = $f; else $bad[] = $f;
        }
        $conf['scan_folders'] = array_slice(array_values(array_unique($l)), 0, 30);
        write_json($fConf, $conf);
    }
    $roots = scan_roots($conf);
    if (!$roots) al_json(['ok' => false, 'error' => 'Aucun disque à parcourir. Indique le dossier des jeux.']);
    write_json($fScan, scan_new($roots));
    al_json(['ok' => true, 'done' => false, 'warn' => $bad ? 'Dossier introuvable : ' . implode(', ', $bad) : '']);
}
if ($a !== 'etape') al_json(['ok' => false, 'error' => 'Demande inconnue.'], 400);

$st = read_json($fScan);
if (!isset($st['stack'])) al_json(['ok' => true, 'done' => true, 'found' => $found(read_json($fJeux)['games'] ?? []), 'total' => count($cat), 'dirs' => 0]);
@set_time_limit(60);
if (!$st['done']) scan_step($st, $cat, 1.0);
$out = ['ok' => true, 'done' => $st['done'], 'found' => count($st['best']), 'total' => count($cat), 'dirs' => $st['dirs'], 'left' => count($st['stack']), 'cur' => $st['cur']];
if ($st['done']) {
    $r = scan_finish($st, $fJeux, true);
    @unlink($fScan);
    $out['found'] = $found($r['games']);
    al_log('Recherche des jeux sur les disques : ' . $out['found'] . ' / ' . $out['total'] . ' trouvés (' . $r['duration'] . ' s)');
} else write_json($fScan, $st);
al_json($out);
