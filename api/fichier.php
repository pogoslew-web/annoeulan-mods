<?php
/*
 * Annoeu'LAN — fichier joint à un commentaire (réseau local uniquement).
 *   GET ?id=<id>        affiche (images, vidéos, texte) ou télécharge le fichier
 *   GET ?id=<id>&dl=1   force le téléchargement
 * Seuls les fichiers rattachés à un commentaire publié sont servis ; jamais exécutés (en-têtes nosniff + sandbox).
 */
require dirname(__DIR__) . '/lib/annoeulan.php';

$ip = al_client_ip();
if (!al_is_lan_ip($ip)) { http_response_code(403); exit('Disponible uniquement sur le réseau de la LAN.'); }
$fid = (string)($_GET['id'] ?? '');
if (!preg_match('/^[a-f0-9]{20}$/', $fid)) { http_response_code(400); exit('Lien invalide.'); }
$f = al_uploads()[$fid] ?? null;
$path = al_upload_path($fid);
if (!$f || empty($f['done']) || (empty($f['cid']) && !al_is_server_local($ip)) || !is_file($path)) { http_response_code(404); exit('Fichier introuvable ou supprimé.'); }

$mime = $f['mime'] ?? (AL_UPLOAD_EXT[$f['ext']] ?? 'application/octet-stream');
$inline = empty($_GET['dl']) && (!empty($f['img']) || in_array($f['ext'], ['mp4', 'webm', 'txt', 'cfg', 'ini', 'log'], true));
if (strpos($mime, 'text/') === 0) $mime .= '; charset=utf-8';
$etag = '"' . $fid . '"';
if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) { http_response_code(304); exit; }
header('ETag: ' . $etag);
al_send_file($path, $f['name'], $mime, $inline);
