<?php
/*
 * Annoeu'LAN — pseudo de l'appareil, unique sur tout le serveur (registre commun aux sites, conservé d'une LAN à l'autre),
 * partagé par le chat, le vote, les tournois et les commentaires.
 *   GET                              pseudo actuel, protégé ou non, sanctions éventuelles
 *   POST action=claim name, code     choisir ou changer de pseudo (code secret obligatoire pour un premier pseudo)
 *        + recover=1                  récupérer sur cet appareil un pseudo protégé, avec son code secret
 *   POST action=code  old, new       ajouter ou changer le code secret du pseudo
 * Chaque pseudo est protégé par un code secret (gardé haché) : personne ne peut le prendre ni l'utiliser sans lui,
 * et son propriétaire peut le récupérer sur un autre appareil ou un autre navigateur.
 */
require dirname(__DIR__) . '/lib/annoeulan.php';
if (!al_is_lan_ip(al_client_ip())) al_json(['ok' => false, 'error' => 'Disponible uniquement sur le réseau de la LAN.'], 403);
header('Cache-Control: no-store');

function pseudo_out($extra = []) {
    $me = al_me(true);
    return array_merge(['ok' => true, 'api' => 'annoeulan-pseudo', 'name' => $me['name'], 'protected' => $me['protected'],
        'banned' => $me['banned'], 'muted' => $me['muted'], 'reason' => $me['reason']], $extra);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { try { al_adopt_previous(); } catch (Throwable $e) {} al_touch_me(); al_json(pseudo_out()); }

$action = (string)($_POST['action'] ?? '');
try {
    if ($action === 'claim') {
        [$n, $err, $info] = al_claim($_POST['name'] ?? '', (string)($_POST['code'] ?? ''), ($_POST['recover'] ?? '') === '1');
        if ($err !== '') al_json(pseudo_out(['ok' => false, 'error' => $err]), 409);
        al_json(pseudo_out($info !== '' ? ['notice' => $info] : []));
    }
    if ($action === 'code') {
        $err = al_set_code((string)($_POST['old'] ?? ''), (string)($_POST['new'] ?? ''));
        if ($err !== '') al_json(pseudo_out(['ok' => false, 'error' => $err]), 409);
        al_json(pseudo_out(['notice' => 'Code secret enregistré.']));
    }
} catch (RuntimeException $e) {
    al_json(['ok' => false, 'error' => $e->getMessage()], 500);
}
al_json(['ok' => false, 'error' => 'Action inconnue.'], 400);
