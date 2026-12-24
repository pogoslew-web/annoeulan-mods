<?php
/*
 * Annoeu'LAN — chat de la LAN (serveur de la LAN uniquement, pas en ligne).
 * Stockage : data/chat.json.php (200 derniers messages).
 *
 *   GET  chat.php?since=ID&cid=…&name=…     nouveaux messages depuis ID + joueurs présents
 *   POST action=send   cid, name, text       envoyer un message (300 caractères max)
 *
 * Modération depuis admin.php (onglet Chat) : activer / couper, supprimer, bloquer un appareil, tout effacer,
 * écrire en tant qu'organisation.
 */
require __DIR__ . '/lib/annoeulan.php';

const CHAT_KEEP = 200;        // messages conservés
const CHAT_MAX = 300;         // caractères par message
const CHAT_ONLINE = 30;       // présent si signe de vie depuis 30 s
const CHAT_GAP = 1.2;         // secondes minimum entre deux messages d'un même appareil
const CHAT_BURST = 8;         // au plus 8 messages par minute et par appareil

if (!al_is_lan_ip(al_client_ip())) al_json(['ok' => false, 'error' => 'Le chat n’est disponible que sur le réseau de la LAN.'], 403);

function chat_defaults(&$d) {
    $d += ['seq' => 0, 'rev' => 0, 'on' => true, 'messages' => [], 'presence' => [], 'blocked' => [], 'rate' => []];
}
function chat_cid($v) { $v = (string)$v; return preg_match('/^[A-Za-z0-9_-]{6,64}$/', $v) ? $v : ''; }
function chat_out($d, $since, $extra = []) {
    $now = time();
    $msgs = [];
    foreach ($d['messages'] as $m) if ($m['id'] > $since) $msgs[] = ['id' => $m['id'], 'name' => $m['name'], 'text' => $m['text'], 'at' => $m['at'], 'org' => !empty($m['org'])];
    $online = [];
    foreach ($d['presence'] as $p) if ($now - $p['at'] <= CHAT_ONLINE && $p['name'] !== '') $online[al_lower($p['name'])] = $p['name'];
    natcasesort($online);
    return array_merge(['ok' => true, 'api' => 'annoeulan-chat', 'on' => (bool)$d['on'], 'last' => (int)$d['seq'], 'rev' => (int)$d['rev'],
        'messages' => $msgs, 'online' => array_values($online)], $extra);
}

$me = al_voter();
$cid = chat_cid($_REQUEST['cid'] ?? '');
$name = al_name($_REQUEST['name'] ?? '');
$since = max(0, (int)($_REQUEST['since'] ?? 0));

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $d = al_read('chat');
    chat_defaults($d);
    // présence : on n'écrit sur le disque que si elle a changé ou date de plus de 10 s
    $p = $cid ? ($d['presence'][$cid] ?? null) : null;
    if ($cid && (!$p || $p['name'] !== $name || time() - $p['at'] > 10)) {
        al_update('chat', function (&$x) use ($cid, $name) {
            chat_defaults($x);
            $now = time();
            $x['presence'][$cid] = ['name' => $name, 'at' => $now];
            foreach ($x['presence'] as $k => $v) if ($now - $v['at'] > 3600) unset($x['presence'][$k]);
        });
    }
    al_json(chat_out($d, $since));
}

$action = $_POST['action'] ?? '';
if ($action !== 'send') al_json(['ok' => false, 'error' => 'Action inconnue.'], 400);

$text = trim(preg_replace("/[ \t]+/u", ' ', str_replace(["\r", "\n"], ' ', strip_tags((string)($_POST['text'] ?? '')))));
$text = al_cut($text, CHAT_MAX);
$len = al_len($name);
if ($len < 2) al_json(['ok' => false, 'error' => 'Choisis un pseudo (2 caractères minimum).'], 400);
if ($text === '') al_json(['ok' => false, 'error' => 'Message vide.'], 400);

$err = null;
$d = al_update('chat', function (&$d) use ($me, $cid, $name, $text, &$err) {
    chat_defaults($d);
    $now = microtime(true);
    if (!$d['on']) { $err = 'Le chat est fermé par l’organisation.'; return $d; }
    if (in_array($me, $d['blocked'], true)) { $err = 'Cet appareil ne peut plus écrire dans le chat.'; return $d; }
    $low = al_lower($name);
    if (in_array($low, ['organisation', 'orga', 'admin', 'administrateur', 'annoeu\'lan', 'annoeulan'], true)) { $err = 'Ce pseudo est réservé à l’organisation.'; return $d; }
    $hist = array_values(array_filter((array)($d['rate'][$me] ?? []), function ($t) use ($now) { return $now - $t < 60; }));
    if ($hist && $now - end($hist) < CHAT_GAP) { $err = 'Doucement : attends une seconde entre deux messages.'; return $d; }
    if (count($hist) >= CHAT_BURST) { $err = 'Trop de messages d’affilée : patiente un peu.'; return $d; }
    $hist[] = $now;
    $d['rate'][$me] = $hist;
    foreach ($d['rate'] as $k => $h) if (!$h || $now - end($h) > 120) unset($d['rate'][$k]);
    $d['seq']++;
    $d['messages'][] = ['id' => $d['seq'], 'name' => $name, 'text' => $text, 'at' => time(), 'by' => $me];
    $d['messages'] = array_slice($d['messages'], -CHAT_KEEP);
    if ($cid) $d['presence'][$cid] = ['name' => $name, 'at' => time()];
    return $d;
});
if ($err) al_json(chat_out($d, $since, ['ok' => false, 'error' => $err]), 409);
al_json(chat_out($d, $since));
