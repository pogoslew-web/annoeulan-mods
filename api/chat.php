<?php
/*
 * Annoeu'LAN — chat de la LAN (réseau local uniquement).
 *
 *   GET  ?ch=general&rev=N&prev=P&typing=0|1     état du salon ; réponse minuscule si rien n'a changé (rev / prev identiques)
 *   POST action=send    ch, text, re (id du message auquel on répond)
 *   POST action=edit    id, text          (son propre message, 15 min)
 *   POST action=del     id                (son propre message, 15 min)
 *   POST action=react   id, e             (réaction : ajoute / retire)
 *   POST action=invite  game, note, max   (« Qui joue ? » : invitation à une partie)
 *   POST action=join    id                (rejoindre / quitter une invitation)
 *
 * Le pseudo vient du serveur (api/pseudo.php), jamais du navigateur : impossible d'écrire au nom d'un autre.
 * Modération : panneau du serveur (http://localhost/lan-admin/) ou administration du site.
 */
require dirname(__DIR__) . '/lib/annoeulan.php';

const CHAT_WINDOW = 150;                 // messages renvoyés par salon
const CHAT_GAP = 1.0;                    // secondes minimum entre deux messages
const CHAT_BURST = 8;                    // messages maximum en 20 s
const CHAT_REACTIONS = ['👍', '😂', '🔥', '❤️', '😮', '😢', '🎮', '👀', '💀', '🏆'];

if (!al_is_lan_ip(al_client_ip())) al_json(['ok' => false, 'error' => 'Le chat n’est disponible que sur le réseau de la LAN.'], 403);
header('X-Content-Type-Options: nosniff');

$me = al_me();
$ch = preg_replace('/[^a-z0-9_-]/', '', (string)($_REQUEST['ch'] ?? 'general')) ?: 'general';

function chat_state($ch, $extra = []) {
    $me = al_me();
    $d = al_chat_data();
    if (!al_chat_channel($d, $ch)) $ch = 'general';
    $msgs = []; $last = [];
    foreach ($d['messages'] as $m) {
        $last[$m['ch']] = $m['id'];
        if ($m['ch'] === $ch) $msgs[] = $m;
    }
    $msgs = array_slice($msgs, -CHAT_WINDOW);
    $pinned = null;
    if ($d['pinned']) foreach ($d['messages'] as $m) if ($m['id'] === (int)$d['pinned']) $pinned = al_chat_public($m, $me['dev']);
    $chans = [];
    foreach ($d['channels'] as $c) $chans[] = ['id' => $c['id'], 'name' => $c['name'], 'desc' => $c['desc'] ?? '', 'org' => !empty($c['org']), 'last' => (int)($last[$c['id']] ?? 0)];
    return array_merge([
        'ok' => true, 'api' => 'annoeulan-chat', 'rev' => (int)$d['rev'], 'ch' => $ch, 'on' => (bool)$d['on'], 'slow' => (int)$d['slow'],
        'channels' => $chans, 'pinned' => $pinned, 'reactions' => CHAT_REACTIONS, 'edit_seconds' => AL_EDIT_SECONDS, 'max' => AL_CHAT_MAX,
        'messages' => array_map(function ($m) use ($me) { return al_chat_public($m, $me['dev']); }, $msgs),
        'me' => ['name' => $me['name'], 'muted' => $me['muted'], 'banned' => $me['banned'], 'reason' => $me['reason']],
        'presence' => al_presence_list(),
    ], $extra);
}

/* ---------- liste des jeux (formulaire « Qui joue ? ») ---------- */
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && !empty($_GET['games'])) {
    $files = al_available_files(); $web = al_web_games(); $games = [];
    foreach (al_catalog() as $g) $games[] = ['id' => $g['id'], 'name' => $g['name'], 'here' => isset($files[$g['id']]) || !empty($web[$g['id']])];
    usort($games, function ($a, $b) { return [!$a['here'], al_lower($a['name'])] <=> [!$b['here'], al_lower($b['name'])]; });
    al_json(['ok' => true, 'api' => 'annoeulan-chat-games', 'games' => $games]);
}

/* ---------- lecture (appelée toutes les 2 s quand le chat est ouvert) ---------- */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $prev = 0;
    if ($me['dev'] !== '' && $me['name'] !== '' && !$me['banned']) {
        al_touch_me();
        $prev = al_presence_update($me['dev'], $me['name'], $ch, !empty($_GET['typing']));
    }
    $rev = al_chat_rev();
    if ($rev > 0 && isset($_GET['rev']) && (int)$_GET['rev'] === $rev && empty($_GET['full'])) {
        $out = ['ok' => true, 'api' => 'annoeulan-chat', 'same' => true, 'rev' => $rev];
        $pr = al_presence_list();
        if ((int)($_GET['prev'] ?? -1) !== $pr['rev']) $out['presence'] = $pr;
        al_json($out);
    }
    al_json(chat_state($ch));
}

/* ---------- actions ---------- */
$action = (string)($_POST['action'] ?? '');
$block = al_write_block();
if ($block !== '') al_json(chat_state($ch, ['ok' => false, 'error' => $block]), 403);

$err = '';
$dev = $me['dev']; $name = $me['name'];
$id = (int)($_POST['id'] ?? 0);
try {
    switch ($action) {
        case 'send':
        case 'invite':
            $text = al_filter_words(al_clean_text($_POST[$action === 'send' ? 'text' : 'note'] ?? '', AL_CHAT_MAX, true));
            $inv = null;
            if ($action === 'invite') {
                $game = (string)($_POST['game'] ?? '');
                $cat = al_catalog();
                if (!isset($cat[$game])) { $err = 'Choisis un jeu du catalogue.'; break; }
                $inv = ['game' => $game, 'title' => $cat[$game]['name'], 'max' => max(0, min(64, (int)($_POST['max'] ?? 0))), 'joined' => [$dev => $name]];
                $ch = 'joueurs';
            } elseif ($text === '') { $err = 'Message vide.'; break; }
            $re = (int)($_POST['re'] ?? 0);
            al_chat_update(function (&$d) use ($ch, $text, $inv, $re, $dev, $name, &$err) {
                $c = al_chat_channel($d, $ch);
                if (!$c) { $err = 'Salon introuvable.'; return false; }
                if (!$d['on']) { $err = 'Le chat est fermé par l’organisation.'; return false; }
                if (!empty($c['org'])) { $err = 'Seule l’organisation écrit dans « ' . $c['name'] . ' ».'; return false; }
                $now = microtime(true);
                $hist = array_values(array_filter((array)($d['rate'][$dev] ?? []), function ($t) use ($now) { return $now - $t < 60; }));
                $gap = max(CHAT_GAP, (float)$d['slow']);
                if ($hist && $now - end($hist) < $gap) { $err = $d['slow'] ? 'Mode lent : un message toutes les ' . (int)$d['slow'] . ' s.' : 'Doucement : attends une seconde.'; return false; }
                if (count(array_filter($hist, function ($t) use ($now) { return $now - $t < 20; })) >= CHAT_BURST) { $err = 'Trop de messages d’affilée : patiente un peu.'; return false; }
                $hist[] = $now; $d['rate'][$dev] = array_slice($hist, -20);
                foreach ($d['rate'] as $k => $h) if (!$h || $now - end($h) > 120) unset($d['rate'][$k]);
                $m = ['id' => ++$d['seq'], 'ch' => $ch, 'name' => $name, 'dev' => $dev, 'text' => $text, 'at' => time()];
                if ($re) foreach ($d['messages'] as $o) if ($o['id'] === $re && $o['ch'] === $ch) { $m['re'] = ['id' => $o['id'], 'name' => $o['name'], 't' => al_cut($o['text'] !== '' ? $o['text'] : ($o['inv']['title'] ?? ''), 90)]; }
                if ($inv) $m['inv'] = $inv;
                $d['messages'][] = $m;
                $d['messages'] = array_slice($d['messages'], -AL_CHAT_KEEP);
            });
            break;

        case 'edit':
        case 'del':
            $text = $action === 'edit' ? al_filter_words(al_clean_text($_POST['text'] ?? '', AL_CHAT_MAX, true)) : '';
            if ($action === 'edit' && $text === '') { $err = 'Message vide.'; break; }
            al_chat_update(function (&$d) use ($id, $dev, $action, $text, &$err) {
                foreach ($d['messages'] as $i => &$m) {
                    if ($m['id'] !== $id) continue;
                    if (!al_owns($m['dev'] ?? '')) { $err = 'Ce n’est pas ton message.'; return false; }
                    if (time() - $m['at'] > AL_EDIT_SECONDS) { $err = 'Trop tard : un message se modifie pendant 15 minutes.'; return false; }
                    if ($action === 'del') { array_splice($d['messages'], $i, 1); if ((int)$d['pinned'] === $id) $d['pinned'] = 0; }
                    else { $m['text'] = $text; $m['ed'] = time(); }
                    return true;
                }
                $err = 'Message introuvable.';
                return false;
            });
            break;

        case 'react':
            $e = (string)($_POST['e'] ?? '');
            if (!in_array($e, CHAT_REACTIONS, true)) { $err = 'Réaction inconnue.'; break; }
            al_chat_update(function (&$d) use ($id, $dev, $name, $e, &$err) {
                foreach ($d['messages'] as &$m) {
                    if ($m['id'] !== $id) continue;
                    $rx = (array)($m['rx'] ?? []);
                    $who = (array)($rx[$e] ?? []);
                    if (isset($who[$dev])) unset($who[$dev]); else { if (count($rx) >= 8 && !isset($rx[$e])) { $err = 'Trop de réactions différentes.'; return false; } $who[$dev] = $name; }
                    if ($who) $rx[$e] = $who; else unset($rx[$e]);
                    $m['rx'] = $rx;
                    return true;
                }
                $err = 'Message introuvable.';
                return false;
            });
            break;

        case 'join':
            al_chat_update(function (&$d) use ($id, $dev, $name, &$err) {
                foreach ($d['messages'] as &$m) {
                    if ($m['id'] !== $id || empty($m['inv'])) continue;
                    $j = (array)$m['inv']['joined'];
                    if (isset($j[$dev])) unset($j[$dev]);
                    else { if ($m['inv']['max'] > 0 && count($j) >= $m['inv']['max']) { $err = 'La partie est complète.'; return false; } $j[$dev] = $name; }
                    $m['inv']['joined'] = $j;
                    return true;
                }
                $err = 'Invitation introuvable.';
                return false;
            });
            break;

        case 'report':
            $target = null;
            foreach (al_chat_data()['messages'] as $m) if ($m['id'] === $id) $target = $m;
            if (!$target || !empty($target['org'])) { $err = 'Message introuvable.'; break; }
            $why = al_clean_text($_POST['why'] ?? '', 200);
            al_update('reports', function (&$r) use ($id, $target, $why, $dev, $name) {
                $r += ['list' => []];
                foreach ($r['list'] as $x) if ($x['page'] === 'chat' && (int)$x['id'] === $id && $x['by'] === $dev) return;
                $r['list'][] = ['page' => 'chat', 'id' => $id, 'name' => $target['name'], 'dev' => $target['dev'], 'text' => al_cut($target['text'], 300),
                    'why' => $why, 'by' => $dev, 'by_name' => $name, 'at' => time()];
                $r['list'] = array_slice($r['list'], -300);
            });
            al_json(chat_state($ch, ['notice' => 'Merci, l’organisation a été prévenue.']));

        default:
            al_json(['ok' => false, 'error' => 'Action inconnue.'], 400);
    }
} catch (RuntimeException $e) {
    al_json(['ok' => false, 'error' => $e->getMessage()], 500);
}
if ($err !== '') al_json(chat_state($ch, ['ok' => false, 'error' => $err]), 409);
// relit les données après écriture
al_json(chat_state($ch));
