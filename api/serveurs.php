<?php
/*
 * Annoeu'LAN — parties ouvertes sur les serveurs de jeux (programme « Serveurs AnnoeuLan », sur ce PC).
 *   GET   { on, port, servers: [ { name, game, addr, host, players, max, known, password, join, how } ] }
 * La réponse est gardée 5 s dans data/ : quel que soit le nombre de joueurs, le programme n'est interrogé qu'une fois.
 */
require dirname(__DIR__) . '/lib/annoeulan.php';
if (!al_is_lan_ip(al_client_ip())) al_json(['ok' => false, 'error' => 'Disponible uniquement sur le réseau de la LAN.'], 403);

function serveurs_panneau() {
    // port écrit par le programme quand il se relie au panneau lan-admin
    $port = al_serveurs_port();
    $off = ['on' => false, 'port' => 0, 'servers' => []];
    if (!$port) return $off;
    $ctx = stream_context_create(['http' => ['timeout' => 1.5, 'header' => "Host: localhost:$port\r\n"]]);
    $d = json_decode((string)@file_get_contents("http://127.0.0.1:$port/api/public?via=" . rawurlencode(al_via()), false, $ctx, 0, 1048576), true);
    if (!is_array($d) || !is_array($d['servers'] ?? null)) return $off;
    $out = [];
    foreach (array_slice($d['servers'], 0, 60) as $s) {
        if (!is_array($s)) continue;
        $join = (string)($s['join'] ?? '');
        $ip = (string)($s['ip'] ?? '');
        $web = !empty($s['play']);   // Teeworlds web : IP/teeworlds, jamais IP:port
        $out[] = [
            'name' => al_text($s['name'] ?? '', 60), 'game' => al_text($s['gameName'] ?? '', 60),
            'addr' => $ip === '' ? '' : $ip . ($web ? '/teeworlds' : (empty($s['port']) ? '' : ':' . (int)$s['port'])),
            'play' => $web ? (int)$s['port'] : 0,
            'players' => (int)($s['players'] ?? 0), 'max' => (int)($s['max'] ?? 0), 'known' => !empty($s['known']),
            'host' => al_text($s['host'] ?? '', 40), 'password' => !empty($s['password']), 'join' => strpos($join, 'steam://') === 0 ? $join : '', 'how' => al_text($s['joinText'] ?? '', 200),
        ];
    }
    return ['on' => true, 'port' => $port, 'servers' => $out];
}

/** Les parties du Panneau LAN, et celles de Teeworlds Web lancé à part. */
function serveurs_lire() {
    $r = serveurs_panneau();
    if (!is_file(dirname(AL_ROOT) . '/teeworlds/index.php')) return $r;
    $has = array_filter(array_column($r['servers'], 'play'));
    foreach (al_tw_parties() as $p => $d) {
        if (in_array($p, $has, true)) continue;
        $ip = al_via() ?: 'localhost';
        $r['on'] = true;
        foreach ($r['servers'] as $k => $s) if ($s['addr'] !== '' && substr($s['addr'], -5) === ":$p") unset($r['servers'][$k]);   // la même, vue par le panneau sans son lien
        $r['servers'][] = ['name' => al_text($d['name'] ?? 'Teeworlds', 60), 'game' => 'Teeworlds web', 'addr' => $ip . '/teeworlds', 'play' => $p,
            'players' => (int)($d['players'] ?? 0), 'max' => (int)($d['max'] ?? 0), 'known' => true, 'host' => '', 'password' => false, 'join' => '', 'how' => ''];
    }
    $r['servers'] = array_values($r['servers']);
    return $r;
}

$cache = 'serveurs-cache' . (al_via() !== '' ? '-' . str_replace('.', '-', al_via()) : '');   // une adresse par connexion (câble, Wi-Fi)
$r = al_read($cache);
$age = time() - (int)($r['at'] ?? 0);
if ($age < 0 || $age >= 5) try {
    al_update($cache, function (&$d) use (&$r) {
        $age = time() - (int)($d['at'] ?? 0);
        if ($age < 0 || $age >= 5) { $d = serveurs_lire(); $d['at'] = time(); }   // déjà fait par un autre joueur sinon
        $r = $d;
    });
} catch (Throwable $e) { $r = serveurs_lire(); }
al_json(['ok' => true, 'api' => 'annoeulan-serveurs', 'on' => !empty($r['on']), 'port' => (int)($r['port'] ?? 0), 'servers' => array_values((array)($r['servers'] ?? []))]);
