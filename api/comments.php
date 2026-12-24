<?php
/*
 * Annoeu'LAN — commentaires des fiches de jeux, avec fichiers joints (réseau local uniquement).
 *
 *   GET  ?page=<fiche>                         commentaires de la fiche (avec réponses et fichiers)
 *   POST action=upload_start  name, size       prépare l'envoi d'un fichier → id
 *   POST action=upload_chunk  id, offset, part envoie un morceau (1 Mo) ; le dernier termine le fichier
 *   POST action=upload_cancel id               abandonne un envoi
 *   POST action=post   page, text, re, files[] publie un commentaire (ou une réponse)
 *   POST action=edit   page, id, text          modifie son commentaire (15 min)
 *   POST action=del    page, id                supprime son commentaire
 *   POST action=like   page, id                « utile » (ajoute / retire)
 *   POST action=report page, id, why           signale à l'organisation
 *
 * Les fichiers sont rangés dans data/uploads/ (illisible directement) et servis par api/fichier.php.
 */
require dirname(__DIR__) . '/lib/annoeulan.php';

if (!al_is_lan_ip(al_client_ip())) al_json(['ok' => false, 'error' => 'Les commentaires ne sont disponibles que sur le réseau de la LAN.'], 403);

const CM_MAX = 2000;           // caractères par commentaire
const CM_FILES = 5;            // fichiers par commentaire
const CM_GAP = 10;             // secondes entre deux commentaires
const CM_DEV_FILES_HOUR = 20;  // fichiers par appareil et par heure

function cm_settings() { return al_read('comments-settings') + ['on' => true, 'uploads' => true]; }
function cm_page() {
    $p = al_page_id($_REQUEST['page'] ?? '');
    if ($p === '' || !is_file(AL_ROOT . '/fiches/' . $p . '.html')) al_json(['ok' => false, 'error' => 'Page inconnue.'], 404);
    return $p;
}
function cm_state($page, $extra = []) {
    $me = al_me();
    $c = al_read('comments-' . $page);
    $up = al_uploads();
    $set = cm_settings();
    $list = [];
    foreach ((array)($c['list'] ?? []) as $m) {
        $files = [];
        foreach ((array)($m['files'] ?? []) as $fid) if (isset($up[$fid])) $files[] = al_file_public($fid, $up[$fid]);
        $likes = (array)($m['likes'] ?? []);
        $list[] = ['id' => $m['id'], 're' => $m['re'] ?? '', 'name' => $m['name'], 'text' => $m['text'], 'at' => $m['at'], 'ed' => (int)($m['ed'] ?? 0),
            'org' => !empty($m['org']), 'mine' => $me['dev'] !== '' && $m['dev'] === $me['dev'], 'files' => $files,
            'likes' => count($likes), 'liked' => in_array($me['dev'], $likes, true)];
    }
    return array_merge(['ok' => true, 'api' => 'annoeulan-comments', 'page' => $page, 'on' => (bool)$set['on'], 'uploads' => (bool)$set['uploads'],
        'list' => $list, 'max' => CM_MAX, 'max_files' => CM_FILES, 'max_size' => AL_UPLOAD_MAX, 'chunk' => AL_UPLOAD_CHUNK,
        'ext' => array_keys(AL_UPLOAD_EXT), 'edit_seconds' => AL_EDIT_SECONDS,
        'me' => ['name' => $me['name'], 'muted' => $me['muted'], 'banned' => $me['banned'], 'reason' => $me['reason']]], $extra);
}
function cm_fail($msg, $code = 409, $page = '') { al_json($page !== '' ? cm_state($page, ['ok' => false, 'error' => $msg]) : ['ok' => false, 'error' => $msg], $code); }

if ($_SERVER['REQUEST_METHOD'] !== 'POST') al_json(cm_state(cm_page()));

$action = (string)($_POST['action'] ?? '');
$me = al_me();
$set = cm_settings();
$block = al_write_block();
if ($block !== '') cm_fail($block, 403);
if (!$set['on'] && $action !== 'del') cm_fail('Les commentaires sont fermés par l’organisation.', 403);
$dev = $me['dev'];

try {
    switch ($action) {
        /* ----- envoi de fichier par morceaux ----- */
        case 'upload_start':
            if (!$set['uploads']) cm_fail('Le dépôt de fichiers est désactivé par l’organisation.', 403);
            $name = al_clean_text(basename(str_replace('\\', '/', (string)($_POST['name'] ?? ''))), 120);
            $size = (int)($_POST['size'] ?? 0);
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if ($name === '' || !isset(AL_UPLOAD_EXT[$ext])) cm_fail('Type de fichier non accepté. Acceptés : ' . implode(', ', array_keys(AL_UPLOAD_EXT)) . '.', 415);
            if ($size <= 0) cm_fail('Fichier vide.', 400);
            if ($size > AL_UPLOAD_MAX) cm_fail('Fichier trop gros : ' . round(AL_UPLOAD_MAX / 1048576) . ' Mo maximum.', 413);
            al_uploads_gc();
            $fid = al_id(20);
            $err = al_update('uploads', function (&$u) use ($fid, $name, $ext, $size, $dev) {
                if (al_uploads_total($u) + $size > AL_UPLOAD_TOTAL) return 'L’espace réservé aux fichiers est plein : préviens l’organisation.';
                $recent = 0;
                foreach ($u as $f) if (($f['dev'] ?? '') === $dev && ($f['at'] ?? 0) > time() - 3600) $recent++;
                if ($recent >= CM_DEV_FILES_HOUR) return 'Tu as envoyé beaucoup de fichiers : réessaie dans une heure.';
                $u[$fid] = ['name' => $name, 'ext' => $ext, 'size' => $size, 'got' => 0, 'dev' => $dev, 'at' => time(), 'cid' => '', 'done' => false];
                return '';
            });
            if ($err !== '') cm_fail($err, 409);
            al_json(['ok' => true, 'id' => $fid, 'chunk' => AL_UPLOAD_CHUNK]);

        case 'upload_chunk':
            $fid = preg_replace('/[^a-f0-9]/', '', (string)($_POST['id'] ?? ''));
            $offset = (int)($_POST['offset'] ?? -1);
            $f = al_uploads()[$fid] ?? null;
            if (!$f || $f['dev'] !== $dev || $f['done']) cm_fail('Envoi introuvable : recommence.', 404);
            if (!isset($_FILES['part']) || $_FILES['part']['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($_FILES['part']['tmp_name'])) cm_fail('Morceau de fichier non reçu : réessaie.', 400);
            $len = (int)$_FILES['part']['size'];
            if ($offset !== (int)$f['got'] || $len <= 0 || $len > AL_UPLOAD_CHUNK || $offset + $len > $f['size']) cm_fail('Morceau inattendu : recommence l’envoi.', 409);
            $part = al_upload_path($fid) . '.part';
            $in = fopen($_FILES['part']['tmp_name'], 'rb'); $out = fopen($part, $offset ? 'ab' : 'wb');
            if (!$in || !$out) cm_fail('Écriture impossible dans data/uploads/.', 500);
            stream_copy_to_stream($in, $out); fclose($in); fclose($out);
            clearstatcache(true, $part);
            $got = (int)filesize($part);
            if ($got !== $offset + $len) { @unlink($part); cm_fail('Envoi interrompu : recommence.', 409); }
            $done = $got === (int)$f['size'];
            $meta = [];
            if ($done) {
                $fin = al_upload_path($fid);
                if (in_array($f['ext'], ['png', 'jpg', 'jpeg', 'gif', 'webp'], true)) {
                    $info = @getimagesize($part);
                    $ok = $info && in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true);
                    if (!$ok) { @unlink($part); al_update('uploads', function (&$u) use ($fid) { unset($u[$fid]); }); cm_fail('Ce fichier n’est pas une image valide.', 415); }
                    $meta = ['img' => true, 'w' => (int)$info[0], 'h' => (int)$info[1], 'mime' => image_type_to_mime_type($info[2])];
                }
                @unlink($fin); rename($part, $fin);
            }
            al_update('uploads', function (&$u) use ($fid, $got, $done, $meta) { if (isset($u[$fid])) { $u[$fid]['got'] = $got; $u[$fid]['done'] = $done; $u[$fid] += $meta; } });
            al_json(['ok' => true, 'id' => $fid, 'got' => $got, 'done' => $done]);

        case 'upload_cancel':
            $fid = preg_replace('/[^a-f0-9]/', '', (string)($_POST['id'] ?? ''));
            al_update('uploads', function (&$u) use ($fid, $dev) {
                if (isset($u[$fid]) && $u[$fid]['dev'] === $dev && empty($u[$fid]['cid'])) { @unlink(al_upload_path($fid)); @unlink(al_upload_path($fid) . '.part'); unset($u[$fid]); }
            });
            al_json(['ok' => true]);

        /* ----- commentaires ----- */
        case 'post':
            $page = cm_page();
            $text = al_filter_words(al_clean_text($_POST['text'] ?? '', CM_MAX, true));
            $files = array_values(array_unique(array_filter(array_map(function ($x) { return preg_replace('/[^a-f0-9]/', '', (string)$x); }, (array)($_POST['files'] ?? [])))));
            if (count($files) > CM_FILES) cm_fail(CM_FILES . ' fichiers maximum par commentaire.', 400, $page);
            if ($text === '' && !$files) cm_fail('Écris un commentaire ou joins un fichier.', 400, $page);
            $re = preg_replace('/[^a-f0-9]/', '', (string)($_POST['re'] ?? ''));
            $cid = al_id(12);
            $up = al_uploads();
            foreach ($files as $fid) if (empty($up[$fid]) || $up[$fid]['dev'] !== $dev || !$up[$fid]['done'] || !empty($up[$fid]['cid'])) cm_fail('Un fichier joint n’est pas prêt : attends la fin de l’envoi.', 409, $page);
            $err = al_update('comments-' . $page, function (&$c) use ($cid, $re, $text, $files, $dev, $me) {
                $c += ['list' => [], 'rate' => []];
                if (time() - (int)($c['rate'][$dev] ?? 0) < CM_GAP) return 'Doucement : attends quelques secondes avant de recommenter.';
                if ($re !== '') {
                    $parent = null;
                    foreach ($c['list'] as $m) if ($m['id'] === $re) $parent = $m;
                    if (!$parent) return 'Le commentaire auquel tu réponds a été supprimé.';
                    if (!empty($parent['re'])) $re = $parent['re'];          // une seule profondeur de réponses
                }
                if (count($c['list']) >= 2000) return 'Trop de commentaires sur cette fiche.';
                $c['rate'][$dev] = time();
                foreach ($c['rate'] as $k => $t) if ($t < time() - 3600) unset($c['rate'][$k]);
                $c['list'][] = ['id' => $cid, 're' => $re, 'name' => $me['name'], 'dev' => $dev, 'text' => $text, 'at' => time(), 'files' => $files, 'likes' => []];
                return '';
            });
            if ($err !== '') cm_fail($err, 409, $page);
            if ($files) al_update('uploads', function (&$u) use ($files, $cid, $page) { foreach ($files as $fid) if (isset($u[$fid])) { $u[$fid]['cid'] = $cid; $u[$fid]['page'] = $page; } });
            al_comments_index_refresh($page);
            al_json(cm_state($page));

        case 'edit':
        case 'del':
        case 'like':
            $page = cm_page();
            $id = preg_replace('/[^a-f0-9]/', '', (string)($_POST['id'] ?? ''));
            $text = $action === 'edit' ? al_filter_words(al_clean_text($_POST['text'] ?? '', CM_MAX, true)) : '';
            $own = null;
            $err = al_update('comments-' . $page, function (&$c) use ($id, $dev, $action, $text, &$own) {
                foreach ((array)($c['list'] ?? []) as $i => $m) {
                    if ($m['id'] !== $id) continue;
                    if ($action === 'like') {
                        $l = (array)($m['likes'] ?? []);
                        $k = array_search($dev, $l, true);
                        if ($k === false) $l[] = $dev; else array_splice($l, $k, 1);
                        $c['list'][$i]['likes'] = array_values($l);
                        return '';
                    }
                    if ($m['dev'] !== $dev) return 'Ce n’est pas ton commentaire.';
                    if ($action === 'del') { $own = $m; return ''; }
                    if (time() - $m['at'] > AL_EDIT_SECONDS) return 'Trop tard : un commentaire se modifie pendant 15 minutes.';
                    if ($text === '' && empty($m['files'])) return 'Commentaire vide.';
                    $c['list'][$i]['text'] = $text; $c['list'][$i]['ed'] = time();
                    return '';
                }
                return 'Commentaire introuvable.';
            });
            if ($err !== '') cm_fail($err, 409, $page);
            if ($action === 'del' && $own) al_comment_delete($page, $id);
            elseif ($action === 'edit') al_comments_index_refresh($page);
            al_json(cm_state($page));

        case 'report':
            $page = cm_page();
            $id = preg_replace('/[^a-f0-9]/', '', (string)($_POST['id'] ?? ''));
            $why = al_clean_text($_POST['why'] ?? '', 200);
            $target = null;
            foreach ((array)(al_read('comments-' . $page)['list'] ?? []) as $m) if ($m['id'] === $id) $target = $m;
            if (!$target) cm_fail('Commentaire introuvable.', 404, $page);
            al_update('reports', function (&$r) use ($page, $id, $why, $target, $dev, $me) {
                $r += ['list' => []];
                foreach ($r['list'] as $x) if ($x['page'] === $page && $x['id'] === $id && $x['by'] === $dev) return;
                $r['list'][] = ['page' => $page, 'id' => $id, 'name' => $target['name'], 'dev' => $target['dev'], 'text' => al_cut($target['text'], 300),
                    'why' => $why, 'by' => $dev, 'by_name' => $me['name'], 'at' => time()];
                $r['list'] = array_slice($r['list'], -300);
            });
            al_json(cm_state($page, ['notice' => 'Merci, l’organisation a été prévenue.']));

        default:
            al_json(['ok' => false, 'error' => 'Action inconnue.'], 400);
    }
} catch (RuntimeException $e) {
    al_json(['ok' => false, 'error' => $e->getMessage()], 500);
}
