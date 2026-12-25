<?php
/*
 * Annoeu'LAN — données publiques du site, gérées depuis admin.php.
 *   GET  site.php                                    annonce, actualités, règles, état des jeux, tournois, réglages publics
 *   POST action=register   tid, name                 s'inscrire à un tournoi ouvert
 *   POST action=unregister tid, name                 se désinscrire (même pseudo)
 *   POST action=suggest    jeu, name                 proposer un jeu
 *   POST action=sugg_vote  sid                       voter pour une suggestion (ou retirer son vote)
 */
require dirname(__DIR__) . '/lib/annoeulan.php';

function public_site() {
    $s = al_site();
    $tour = [];
    foreach ($s['tournaments'] as $t) {
        if (!empty($t['hidden'])) continue;
        $tour[] = [
            'id' => $t['id'], 'name' => $t['name'], 'game' => $t['game'], 'game_name' => $t['game_name'] ?? '',
            'date' => $t['date'], 'format' => $t['format'], 'description' => $t['description'],
            'max' => (int)$t['max'], 'status' => $t['status'], 'winner' => $t['winner'] ?? '',
            'players' => array_map(function ($p) { return $p['name']; }, $t['players']),
            'bracket' => !empty($t['bracket']['rounds']) ? array_map(function ($col) {
                return array_map(function ($m) { return ['a' => (string)$m['a'], 'b' => (string)$m['b'], 'w' => (string)$m['w'], 'bye' => !empty($m['bye'])]
                    + (!empty($m['srv']) && (string)$m['w'] === '' ? ['srv' => (string)$m['srv']] : [])
                    + (isset($m['sa'], $m['sb']) ? ['sa' => (int)$m['sa'], 'sb' => (int)$m['sb']] : []); }, $col);
            }, $t['bracket']['rounds']) : null,
        ];
    }
    usort($tour, function ($a, $b) {
        $rank = ['open' => 0, 'running' => 1, 'closed' => 2, 'done' => 3];
        return [$rank[$a['status']] ?? 9, $a['date']] <=> [$rank[$b['status']] ?? 9, $b['date']];
    });
    $news = $s['news'];
    if (is_array($news)) {
        usort($news, function ($a, $b) { return [!empty($b['pinned']), $b['date']] <=> [!empty($a['pinned']), $a['date']]; });
    }
    $me = al_voter();
    $sugg = [];
    foreach (al_suggestions($s) as $g) {
        if (($g['status'] ?? '') === 'no') continue;
        $sugg[] = ['id' => $g['id'], 'jeu' => $g['jeu'], 'pseudo' => $g['pseudo'] ?? '', 'votes' => (int)($g['votes'] ?? 0),
                   'at' => (int)($g['at'] ?? 0), 'status' => $g['status'] ?? '', 'voted' => in_array($me, (array)($g['voters'] ?? []), true)];
    }
    return [
        'ok' => true, 'api' => 'annoeulan-site', 'version' => 1, 'suggestions' => $sugg,
        'announcement' => $s['announcement'], 'news' => $news, 'rules' => $s['rules'],
        'games' => (object)$s['games'], 'tournaments' => $tour,
        'lans' => array_map(function ($l) { return ['id' => $l['id'], 'date' => $l['date'], 'title' => $l['title'], 'note' => $l['note'] ?? '', 'players' => array_values((array)$l['players']),
            'tournaments' => array_values((array)($l['tournaments'] ?? [])), 'vote' => $l['vote'] ?? null, 'messages' => (int)($l['messages'] ?? 0)]; }, (array)($s['lans'] ?? [])),
        'settings' => ['server_ip' => al_server_addr($s['settings']['server_ip']),   // détectée (DHCP) 'next_lan' => $s['settings']['next_lan'],
                       'lan_name' => $s['settings']['lan_name'], 'vote_admin_only' => (bool)$s['settings']['vote_admin_only']],
        'admin' => al_is_admin(),
        'local' => al_is_server_local(al_client_ip()),   // PC serveur : affiche le lien « Administration »
        'teeworlds' => is_file(dirname(AL_ROOT) . '/teeworlds/index.php'),   // Teeworlds web installé : bouton du menu
        'files' => (object)al_available_files(),          // jeux trouvés sur les disques du serveur (panneau lan-admin)
        'comments' => (object)(al_read('comments-index')['count'] ?? []),   // nombre de commentaires par fiche
    ];
}

$action = $_POST['action'] ?? '';
if ($action === '') {
    // lecture répétée par chaque PC : si rien n'a changé depuis sa dernière lecture (même empreinte « h »),
    // réponse minuscule au lieu de tout renvoyer, et la page n'a rien à recalculer
    $pub = public_site();
    $h = substr(md5(json_encode($pub, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)), 0, 16);
    if ((string)($_GET['h'] ?? '') === $h) al_json(['ok' => true, 'api' => 'annoeulan-site', 'same' => true, 'h' => $h]);
    al_json($pub + ['h' => $h]);
}
if (!al_is_lan_ip(al_client_ip())) al_json(['ok' => false, 'error' => 'Disponible uniquement sur le réseau de la LAN.'], 403);
// Pseudo du site (api/pseudo.php) : le nom vient du serveur ; exclu par la modération = lecture seule
$ME = al_me();
if ($ME['banned']) al_json(['ok' => false, 'error' => al_write_block(false)] + public_site(), 403);
// pseudo réservé et protégé obligatoire : plus de nom tapé à la main (personne ne peut s'inscrire au nom d'un autre)
$PSEUDO = $ME['name'];
if (in_array($action, ['suggest', 'register', 'unregister'], true) && ($blk = al_write_block()) !== '') al_json(['ok' => false, 'error' => $blk, 'need_pseudo' => true] + public_site(), 403);

/* ---------- suggestions de jeux ---------- */
if ($action === 'suggest' || $action === 'sugg_vote') {
    $me = al_voter();
    try {
        $err = al_site_update(function (&$d) use ($action, $me) {
            $list = al_suggestions($d);
            if ($action === 'suggest') {
                $jeu = al_text(preg_replace('/\s+/u', ' ', (string)($_POST['jeu'] ?? '')), 80);
                if (al_len($jeu) < 2) return 'Indique le nom du jeu.';
                $key = al_lower(preg_replace('/[^\p{L}\p{N}]+/u', '', $jeu));
                foreach ($list as $g) if (al_lower(preg_replace('/[^\p{L}\p{N}]+/u', '', $g['jeu'])) === $key) return 'Ce jeu est déjà proposé : vote pour lui dans la liste.';
                $mine = count(array_filter($list, function ($g) use ($me) { return ($g['by'] ?? '') === $me && ($g['at'] ?? 0) > time() - 3600; }));
                if ($mine >= 3) return 'Tu as déjà proposé 3 jeux cette heure-ci : laisse la place aux autres !';
                $list[] = ['id' => 's_' . time() . '_' . random_int(100, 999), 'jeu' => $jeu, 'pseudo' => $GLOBALS['PSEUDO'],
                           'votes' => 1, 'at' => time(), 'status' => '', 'voters' => [$me], 'by' => $me];
            } else {
                $sid = preg_replace('/[^a-z0-9_]/', '', (string)($_POST['sid'] ?? ''));
                $found = false;
                foreach ($list as &$g) {
                    if ($g['id'] !== $sid) continue;
                    $found = true;
                    $voters = (array)($g['voters'] ?? []);
                    $i = array_search($me, $voters, true);
                    if ($i === false) { $voters[] = $me; $g['votes'] = (int)$g['votes'] + 1; }
                    else { array_splice($voters, $i, 1); $g['votes'] = max(0, (int)$g['votes'] - 1); }
                    $g['voters'] = array_values($voters);
                }
                unset($g);
                if (!$found) return 'Suggestion introuvable.';
            }
            $d['suggestions'] = $list;
            return '';
        });
    } catch (RuntimeException $e) {
        al_json(['ok' => false, 'error' => $e->getMessage()], 500);
    }
    if ($err !== '') al_json(['ok' => false, 'error' => $err] + public_site(), 409);
    al_json(public_site());
}

$tid = preg_replace('/[^a-f0-9]/', '', (string)($_POST['tid'] ?? ''));
$name = $PSEUDO;
if ($name === '') al_json(['ok' => false, 'error' => 'Indique ton pseudo.'], 400);

try {
    $err = al_site_update(function (&$d) use ($action, $tid, $name) {
        foreach ($d['tournaments'] as &$t) {
            if ($t['id'] !== $tid || !empty($t['hidden'])) continue;
            $idx = null;
            foreach ($t['players'] as $i => $p) if (al_lower($p['name']) === al_lower($name)) $idx = $i;
            if ($action === 'register') {
                if ($t['status'] !== 'open') return 'Les inscriptions sont fermées.';
                if ($idx !== null) return 'Ce pseudo est déjà inscrit.';
                if ((int)$t['max'] > 0 && count($t['players']) >= (int)$t['max']) return 'Le tournoi est complet.';
                $t['players'][] = ['name' => $name, 'at' => time(), 'by' => al_voter()];
                return '';
            }
            if ($action === 'unregister') {
                if ($t['status'] !== 'open') return 'Les inscriptions sont fermées : demande à l’organisateur.';
                if ($idx === null) return 'Ce pseudo n’est pas inscrit.';
                // le nom vient du pseudo protégé de l'appareil (vérifié par le serveur) : seul son propriétaire peut le désinscrire,
                // depuis n'importe quel PC (l'orga le peut aussi depuis le panneau)
                array_splice($t['players'], $idx, 1);
                return '';
            }
            return 'Action inconnue.';
        }
        return 'Tournoi introuvable.';
    });
} catch (RuntimeException $e) {
    al_json(['ok' => false, 'error' => $e->getMessage()], 500);
}
if ($err !== '') al_json(['ok' => false, 'error' => $err] + public_site(), 409);
al_json(public_site());
