<?php
/*
 * Annoeu'LAN — modération du site, utilisée par le panneau du serveur (http://localhost/lan-admin/).
 *
 * Accès : uniquement depuis le PC serveur ET avec la clé du panneau (en-tête X-LanAdmin-Key, lue dans
 * www/lan-admin/data/cle.json.php). Une page d'un autre site ne peut pas envoyer cet en-tête : pas de CSRF.
 *
 *   GET                       état : chat, salons, messages, joueurs, sanctions, commentaires, signalements, fichiers
 *   POST action=…             voir le switch ci-dessous
 */
require dirname(__DIR__) . '/lib/annoeulan.php';

header('Cache-Control: no-store');
function mod_key() {
    $f = dirname(AL_ROOT) . '/lan-admin/data/cle.json.php';
    $d = is_file($f) ? al_decode((string)@file_get_contents($f)) : [];
    return (string)($d['key'] ?? '');
}
$key = mod_key();
$given = (string)($_SERVER['HTTP_X_LANADMIN_KEY'] ?? '');
if (!al_is_server_local(al_client_ip()) || strlen($key) < 32 || !hash_equals($key, $given)) al_json(['ok' => false, 'error' => 'Réservé au panneau du serveur.'], 403);

function mod_state() {
    $chat = al_chat_data();
    $p = al_pseudos();
    $now = time();
    $count = [];
    foreach ($chat['messages'] as $m) if (!empty($m['dev'])) $count[$m['dev']] = ($count[$m['dev']] ?? 0) + 1;
    $ci = al_read('comments-index') + ['count' => [], 'recent' => []];
    $ccount = [];
    foreach ($ci['recent'] as $r) $ccount[$r['dev']] = ($ccount[$r['dev']] ?? 0) + 1;
    $users = [];
    foreach ($p['users'] as $dev => $u) {
        $s = $p['sanctions'][$dev] ?? [];
        $ipban = (int)($p['ips'][$u['ip'] ?? '']['ban_until'] ?? 0);
        $users[] = ['dev' => $dev, 'name' => $u['name'], 'ip' => $u['ip'] ?? '', 'seen' => (int)($u['seen'] ?? 0), 'since' => (int)($u['at'] ?? 0),
            'mute' => max(0, (int)($s['mute_until'] ?? 0)) > $now ? (int)$s['mute_until'] : 0,
            'ban' => max((int)($s['ban_until'] ?? 0), $ipban) > $now ? max((int)($s['ban_until'] ?? 0), $ipban) : 0,
            'reason' => $s['reason'] ?? '', 'msgs' => $count[$dev] ?? 0, 'comments' => $ccount[$dev] ?? 0, 'protected' => !empty($u['pin'])];
    }
    usort($users, function ($a, $b) { return $b['seen'] <=> $a['seen']; });
    $msgs = array_slice($chat['messages'], -250);
    $up = al_uploads(); $files = []; $total = 0;
    foreach ($up as $fid => $f) { if (empty($f['cid'])) continue; $total += (int)$f['size']; $files[] = ['id' => $fid, 'name' => $f['name'], 'size' => (int)$f['size'], 'page' => $f['page'] ?? '', 'cid' => $f['cid'], 'img' => !empty($f['img']), 'at' => (int)$f['at'], 'by' => al_name_of($f['dev'])]; }
    usort($files, function ($a, $b) { return $b['at'] <=> $a['at']; });
    // espace disque : les plus gros fichiers, et les envois jamais terminés ou jamais publiés (place perdue)
    $big = $files; usort($big, function ($a, $b) { return $b['size'] <=> $a['size']; });
    $pending = 0; $pendingN = 0;
    foreach ($up as $f) if (empty($f['cid'])) { $pending += (int)($f['got'] ?? $f['size'] ?? 0); $pendingN++; }
    $free = @disk_free_space(al_upload_dir());
    $set = al_read('comments-settings') + ['on' => true, 'uploads' => true];
    return ['ok' => true, 'api' => 'annoeulan-moderation', 'now' => $now, 'rev' => al_chat_rev(),
        'chat' => ['on' => (bool)$chat['on'], 'slow' => (int)$chat['slow'], 'filter' => array_values((array)$chat['filter']), 'pinned' => (int)$chat['pinned'], 'channels' => $chat['channels']],
        'messages' => array_reverse(array_map(function ($m) { unset($m['rx']); return $m; }, $msgs)),
        'users' => $users, 'presence' => al_presence_list()['online'],
        'comments' => ['on' => (bool)$set['on'], 'uploads' => (bool)$set['uploads'], 'recent' => array_slice($ci['recent'], 0, 100), 'pages' => count($ci['count'])],
        'reports' => array_reverse((array)(al_read('reports')['list'] ?? [])),
        'files' => array_slice($files, 0, 100), 'files_big' => array_slice($big, 0, 100), 'files_count' => count($files), 'files_total' => $total, 'files_quota' => AL_UPLOAD_TOTAL,
        'files_pending' => $pending, 'files_pending_n' => $pendingN, 'disk_free' => $free === false ? -1 : (float)$free];
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') al_json(mod_state());

$a = (string)($_POST['action'] ?? '');
$dev = preg_replace('/[^a-f0-9]/', '', (string)($_POST['dev'] ?? ''));
$id = (int)($_POST['id'] ?? 0);
$min = max(0, min(10080, (int)($_POST['minutes'] ?? 0)));
$reason = al_clean_text($_POST['reason'] ?? '', 120);
$msg = '';
$log = function ($t) use (&$msg) { $msg = $t; al_log('[Panneau LAN] ' . $t); };
$userName = function ($dev) { return al_name_of($dev) ?: 'joueur'; };
$purgeChat = function ($dev) { al_chat_update(function (&$d) use ($dev) { $d['messages'] = array_values(array_filter($d['messages'], function ($m) use ($dev) { return ($m['dev'] ?? '') !== $dev; })); }); };

try {
    switch ($a) {
        /* ----- chat ----- */
        case 'chat_on':
            $on = !empty($_POST['on']);
            al_chat_update(function (&$d) use ($on) { $d['on'] = $on; });
            $log($on ? 'Chat ouvert' : 'Chat fermé');
            break;
        case 'chat_slow':
            $s = max(0, min(300, (int)($_POST['seconds'] ?? 0)));
            al_chat_update(function (&$d) use ($s) { $d['slow'] = $s; });
            $log($s ? "Mode lent du chat : $s s" : 'Mode lent du chat désactivé');
            break;
        case 'chat_filter':
            $words = array_values(array_unique(array_filter(array_map(function ($w) { return al_clean_text($w, 40); }, preg_split('/[\n,;]+/', (string)($_POST['words'] ?? ''))))));
            $words = array_slice($words, 0, 200);
            al_chat_update(function (&$d) use ($words) { $d['filter'] = $words; });
            $log('Mots filtrés : ' . count($words));
            break;
        case 'chat_post':
            $ch = preg_replace('/[^a-z0-9_-]/', '', (string)($_POST['ch'] ?? 'annonces'));
            if (al_chat_org($_POST['text'] ?? '', $ch) === false) throw new InvalidArgumentException('Message vide.');
            $log('Message de l’organisation dans le chat');
            break;
        case 'msg_del':
            al_chat_update(function (&$d) use ($id) { $d['messages'] = array_values(array_filter($d['messages'], function ($m) use ($id) { return $m['id'] !== $id; })); if ((int)$d['pinned'] === $id) $d['pinned'] = 0; });
            al_update('reports', function (&$r) use ($id) { $r['list'] = array_values(array_filter((array)($r['list'] ?? []), function ($x) use ($id) { return !($x['page'] === 'chat' && (int)$x['id'] === $id); })); });
            $log('Message du chat supprimé');
            break;
        case 'msg_pin':
            al_chat_update(function (&$d) use ($id) { $d['pinned'] = $id; });
            $log($id ? 'Message épinglé en haut du chat' : 'Message désépinglé');
            break;
        case 'chat_clear':
            $ch = preg_replace('/[^a-z0-9_-]/', '', (string)($_POST['ch'] ?? ''));
            al_chat_update(function (&$d) use ($ch) { $d['messages'] = $ch === '' ? [] : array_values(array_filter($d['messages'], function ($m) use ($ch) { return $m['ch'] !== $ch; })); $d['pinned'] = 0; });
            $log($ch === '' ? 'Chat entièrement effacé' : 'Salon « ' . $ch . ' » effacé');
            break;
        case 'channel_add':
            $name = al_clean_text($_POST['name'] ?? '', 24);
            $desc = al_clean_text($_POST['desc'] ?? '', 80);
            $cid = substr(al_pseudo_key($name), 0, 24);
            if (al_len($name) < 2 || $cid === '') throw new InvalidArgumentException('Nom du salon trop court.');
            $org = !empty($_POST['org']);
            $err = al_chat_update(function (&$d) use ($cid, $name, $desc, $org) {
                if (count($d['channels']) >= 12) return 'Douze salons maximum.';
                foreach ($d['channels'] as $c) if ($c['id'] === $cid) return 'Ce salon existe déjà.';
                $d['channels'][] = ['id' => $cid, 'name' => $name, 'desc' => $desc, 'org' => $org];
                return '';
            });
            if ($err) throw new InvalidArgumentException($err);
            $log('Salon ajouté : ' . $name);
            break;
        case 'channel_del':
            $ch = preg_replace('/[^a-z0-9_-]/', '', (string)($_POST['ch'] ?? ''));
            if ($ch === 'general') throw new InvalidArgumentException('Le salon Général ne peut pas être supprimé.');
            al_chat_update(function (&$d) use ($ch) {
                $d['channels'] = array_values(array_filter($d['channels'], function ($c) use ($ch) { return $c['id'] !== $ch; }));
                $d['messages'] = array_values(array_filter($d['messages'], function ($m) use ($ch) { return $m['ch'] !== $ch; }));
            });
            $log('Salon supprimé : ' . $ch);
            break;

        /* ----- joueurs ----- */
        case 'user_mute':
        case 'user_ban':
            if ($dev === '' || !isset(al_pseudos()['users'][$dev])) throw new InvalidArgumentException('Joueur introuvable.');
            al_sanction($dev, $a === 'user_ban' ? 'ban' : 'mute', $min ?: 15, $reason);
            if ($a === 'user_ban' && !empty($_POST['purge'])) $purgeChat($dev);
            $log(($a === 'user_ban' ? 'Exclusion' : 'Sourdine') . ' de ' . $userName($dev) . ' pour ' . ($min ?: 15) . ' min' . ($reason !== '' ? " ($reason)" : ''));
            break;
        case 'user_pardon':
            al_sanction($dev, 'ban', 0); al_sanction($dev, 'mute', 0);
            $log('Sanctions levées pour ' . $userName($dev));
            break;
        case 'user_rename':
            $old = $userName($dev);
            $new = (string)($_POST['name'] ?? '');
            if ($new === '') {                                         // pseudo retiré : le joueur devra en choisir un autre
                al_update('pseudos', function (&$p) use ($dev) { if (isset($p['users'][$dev])) { unset($p['keys'][$p['users'][$dev]['key']]); $p['users'][$dev]['name'] = ''; $p['users'][$dev]['key'] = ''; } });
                $log('Pseudo « ' . $old . ' » retiré');
                break;
            }
            [$n, $err] = al_pseudo_check($new);
            if ($err) throw new InvalidArgumentException($err);
            $err = al_update('pseudos', function (&$p) use ($dev, $n) {
                if (!isset($p['users'][$dev])) return 'Joueur introuvable.';
                $k = al_pseudo_key($n); $sk = al_pseudo_skeleton($n);
                foreach ($p['users'] as $d => $u) if ($d !== $dev && ($u['name'] ?? '') !== '' && al_pseudo_skeleton($u['name']) === $sk) return 'Ce pseudo (ou un pseudo qui lui ressemble : « ' . $u['name'] . ' ») est déjà pris.';
                unset($p['keys'][$p['users'][$dev]['key']]);
                $p['users'][$dev]['name'] = $n; $p['users'][$dev]['key'] = $k; $p['keys'][$k] = $dev;
                return '';
            });
            if ($err) throw new InvalidArgumentException($err);
            $log('Pseudo « ' . $old . ' » renommé en « ' . $n . ' »');
            break;
        case 'user_code_reset':                                       // code oublié : le joueur en choisira un nouveau
            al_update('pseudos', function (&$p) use ($dev) { if (isset($p['users'][$dev])) unset($p['users'][$dev]['pin']); foreach (array_keys((array)($p['fails'] ?? [])) as $f) if (strpos($f, 'k:') === 0) unset($p['fails'][$f]); });
            $log('Code secret de ' . $userName($dev) . ' réinitialisé');
            break;
        case 'user_purge':
            $purgeChat($dev);
            foreach (array_keys((array)(al_read('comments-index')['count'] ?? [])) as $page) {
                foreach ((array)(al_read('comments-' . $page)['list'] ?? []) as $m) if ($m['dev'] === $dev) al_comment_delete($page, $m['id']);
            }
            $log('Messages et commentaires de ' . $userName($dev) . ' supprimés');
            break;
        case 'user_forget':
            al_update('pseudos', function (&$p) use ($dev) { if (isset($p['users'][$dev])) { unset($p['keys'][$p['users'][$dev]['key']]); unset($p['users'][$dev], $p['sanctions'][$dev]); } });
            $log('Appareil oublié (pseudo libéré)');
            break;

        /* ----- commentaires et fichiers ----- */
        case 'comments_on':
        case 'uploads_on':
            $on = !empty($_POST['on']); $k = $a === 'comments_on' ? 'on' : 'uploads';
            al_update('comments-settings', function (&$s) use ($k, $on) { $s[$k] = $on; });
            $log(($k === 'on' ? 'Commentaires ' : 'Dépôt de fichiers ') . ($on ? 'activé' : 'désactivé'));
            break;
        case 'comment_del':
            $page = al_page_id($_POST['page'] ?? '');
            $cid = preg_replace('/[^a-f0-9]/', '', (string)($_POST['cid'] ?? ''));
            if ($page === '' || $cid === '') throw new InvalidArgumentException('Commentaire introuvable.');
            al_comment_delete($page, $cid);
            al_update('reports', function (&$r) use ($page, $cid) { $r['list'] = array_values(array_filter((array)($r['list'] ?? []), function ($x) use ($page, $cid) { return !($x['page'] === $page && $x['id'] === $cid); })); });
            $log('Commentaire supprimé sur ' . $page);
            break;
        case 'files_clean':
            // envois inachevés ou jamais publiés depuis plus de 10 min (un envoi en cours n'est pas touché),
            // et fichiers restés sur le disque sans être dans la liste
            $n = 0; $freed = 0;
            al_update('uploads', function (&$u) use (&$n, &$freed) {
                foreach ($u as $fid => $f) {
                    if (!empty($f['cid']) || ($f['at'] ?? 0) > time() - 600) continue;
                    foreach ([al_upload_path($fid), al_upload_path($fid) . '.part'] as $x) if (is_file($x)) { $freed += (int)@filesize($x); @unlink($x); }
                    unset($u[$fid]); $n++;
                }
                foreach ((array)glob(al_upload_dir() . '/*.bin*') as $x) {
                    if (!preg_match('/([a-f0-9]{20})\.bin(\.part)?$/', $x, $m) || isset($u[$m[1]]) || @filemtime($x) > time() - 600) continue;
                    $freed += (int)@filesize($x); @unlink($x); $n++;
                }
            });
            $log('Fichiers inachevés nettoyés : ' . $n . ' (' . round($freed / 1048576, 1) . ' Mo libérés)');
            break;
        case 'file_del':
            $fid = preg_replace('/[^a-f0-9]/', '', (string)($_POST['fid'] ?? ''));
            $f = al_uploads()[$fid] ?? null;
            if ($f && !empty($f['page']) && !empty($f['cid'])) al_update('comments-' . $f['page'], function (&$c) use ($fid) { foreach ($c['list'] as &$m) $m['files'] = array_values(array_diff((array)($m['files'] ?? []), [$fid])); });
            al_update('uploads', function (&$u) use ($fid) { @unlink(al_upload_path($fid)); unset($u[$fid]); });
            $log('Fichier supprimé' . ($f ? ' : ' . $f['name'] : ''));
            break;
        case 'report_dismiss':
            $page = al_page_id($_POST['page'] ?? '');
            $cid = (string)($_POST['cid'] ?? '');
            al_update('reports', function (&$r) use ($page, $cid) { $r['list'] = array_values(array_filter((array)($r['list'] ?? []), function ($x) use ($page, $cid) { return !($x['page'] === $page && (string)$x['id'] === $cid); })); });
            $log('Signalement classé');
            break;
        default:
            al_json(['ok' => false, 'error' => 'Action inconnue.'], 400);
    }
} catch (InvalidArgumentException $e) {
    al_json(['ok' => false, 'error' => $e->getMessage()] + mod_state(), 400);
} catch (RuntimeException $e) {
    al_json(['ok' => false, 'error' => $e->getMessage()], 500);
}
al_json(['notice' => $msg] + mod_state());
