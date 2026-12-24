<?php
/*
 * Annoeu'LAN — pseudo de l'appareil (un par site, partagé par le chat, le vote, les tournois et les commentaires).
 *   GET                       pseudo actuel et sanctions éventuelles
 *   POST action=claim name    choisir ou changer de pseudo (unique sur le site)
 */
require dirname(__DIR__) . '/lib/annoeulan.php';
if (!al_is_lan_ip(al_client_ip())) al_json(['ok' => false, 'error' => 'Disponible uniquement sur le réseau de la LAN.'], 403);

function pseudo_out($extra = []) {
    $me = al_me(true);
    return array_merge(['ok' => true, 'api' => 'annoeulan-pseudo', 'name' => $me['name'], 'banned' => $me['banned'], 'muted' => $me['muted'], 'reason' => $me['reason']], $extra);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { al_touch_me(); al_json(pseudo_out()); }
if (($_POST['action'] ?? '') !== 'claim') al_json(['ok' => false, 'error' => 'Action inconnue.'], 400);
try { [$n, $err] = al_claim($_POST['name'] ?? ''); } catch (RuntimeException $e) { al_json(['ok' => false, 'error' => $e->getMessage()], 500); }
if ($err !== '') al_json(pseudo_out(['ok' => false, 'error' => $err]), 409);
al_json(pseudo_out());
