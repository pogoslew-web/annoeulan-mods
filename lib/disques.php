<?php
/* Annoeu'LAN — recherche des jeux sur les disques de ce PC.
 * Le même fichier est dans lan-admin/disques.php et dans lib/disques.php du site : le panneau et le site marchent ainsi l'un
 * sans l'autre. Après une modification, copier l'un sur l'autre (archives.sh refuse deux fichiers différents). */

function read_json(string $file): array {
    if (!is_file($file)) return [];
    $fp = @fopen($file, 'rb');
    if (!$fp) return [];
    flock($fp, LOCK_SH);                                     // jamais un fichier à moitié écrit
    $raw = preg_replace('/^<\?php exit; \?>\n/', '', (string)stream_get_contents($fp));
    fclose($fp);
    $d = json_decode((string)$raw, true);
    return is_array($d) ? $d : [];
}
function write_json(string $file, array $d): bool {
    if (!is_dir(dirname($file))) @mkdir(dirname($file), 0775, true);
    $ht = dirname($file) . '/.htaccess';
    if (!is_file($ht)) @file_put_contents($ht, "Require all denied\r\n");
    return @file_put_contents($file, "<?php exit; ?>\n" . json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT), LOCK_EX) !== false;
}

/* ---------- jeux sur les disques : catalogue des sites + analyse ---------- */
const GAME_ARCHIVES = ['zip', 'rar', '7z', 'iso', 'tar', 'gz', 'tgz', 'bz2', 'xz', 'cab'];
const GAME_INSTALLERS = ['exe', 'msi'];
const SKIP_DIRS = ['windows', 'program files', 'program files (x86)', 'programdata', '$recycle.bin', 'system volume information',
    'recovery', 'perflogs', 'msocache', 'appdata', '$windows.~bt', '$windows.~ws', 'windows.old', '$sysreset', '$winreagent',
    'documents and settings', 'config.msi', 'node_modules', '.git', 'wamp64', 'wamp', 'proc', 'sys', 'dev', 'run'];
const STOP_WORDS = ['the', 'of', 'a', 'an', 'de', 'du', 'des', 'le', 'la', 'les', 'et', 'and', 'pilote', 'edition'];

function slug_id(string $s): string {
    $s = strtolower(strtr($s, ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'à' => 'a', 'â' => 'a', 'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ù' => 'u', 'û' => 'u', 'ç' => 'c', 'É' => 'e']));
    return trim((string)preg_replace('/[^a-z0-9]+/', '-', $s), '-');
}
/** Mots d'un nom de jeu ou de fichier : « Age.of.Empires.II.HD » -> age of empires 2 hd */
function name_tokens(string $s): array {
    $s = html_entity_decode($s, ENT_QUOTES, 'UTF-8');
    $s = (string)preg_replace('/([a-z])([A-Z])/', '$1 $2', $s);
    $s = slug_id($s);
    $s = (string)preg_replace('/([a-z])([0-9])|([0-9])([a-z])/', '$1$3-$2$4', $s);
    $s = (string)preg_replace('/([a-z])([0-9])|([0-9])([a-z])/', '$1$3-$2$4', $s);
    $roman = ['ii' => '2', 'iii' => '3', 'iv' => '4', 'vi' => '6', 'vii' => '7', 'viii' => '8', 'ix' => '9'];
    $out = [];
    foreach (explode('-', $s) as $t) if ($t !== '') $out[] = $roman[$t] ?? $t;
    return $out;
}
/** Jeux et utilitaires proposés par les sites (cartes de index.html). */
function games_catalog(string $www, array $sites): array {
    $cat = [];
    foreach ($sites as $site) {
        $html = (string)@file_get_contents("$www/$site/index.html");
        if ($html === '') continue;
        $cards = preg_split('/<div class="game-card[ "]/', $html); array_shift($cards);
        foreach ($cards as $c) {
            if (!preg_match('/class="[^"]*btn-download/', $c)) continue;
            preg_match('/data-name="([^"]*)"/', $c, $dn);
            preg_match('/<h2[^>]*>(.*?)<\/h2>/s', $c, $h2);
            $name = trim(html_entity_decode(strip_tags($h2[1] ?? ($dn[1] ?? '')), ENT_QUOTES, 'UTF-8'));
            if ($name === '') continue;
            $expect = '';
            if (preg_match('/href="fiches\/([a-z0-9._-]+)\.html"/', $c, $m)) {
                $id = $m[1]; $kind = 'jeu';
                $fiche = (string)@file_get_contents("$www/$site/fiches/$id.html");
                if (preg_match('/récupérer <code>([^<]+)<\/code>/u', $fiche, $e)) $expect = html_entity_decode($e[1], ENT_QUOTES, 'UTF-8');
            } else { $id = 'util-' . slug_id(html_entity_decode($dn[1] ?? $name, ENT_QUOTES, 'UTF-8')); $kind = 'utilitaire'; }
            $size = preg_match('/data-size="(\d+)"/', $c, $sz) ? (int)$sz[1] : 0;
            $main = preg_split('/\s*[:–]\s*|\s+-\s+/u', $name)[0];
            $req = array_values(array_diff(name_tokens($main), STOP_WORDS)) ?: name_tokens($name);
            if ($kind !== 'jeu') { $w = array_values(array_filter($req, function ($t) { return !ctype_digit($t); })); if ($w) $req = $w; }   // « Winrar 5.30 » : la version est facultative
            if (isset($cat[$id])) { $cat[$id]['sites'][] = $site; continue; }
            $cat[$id] = ['id' => $id, 'name' => $name, 'kind' => $kind, 'size' => $size, 'expect' => $expect, 'req' => array_values(array_unique($req)), 'sites' => [$site]];
        }
    }
    uasort($cat, function ($a, $b) { return [$a['kind'] !== 'jeu', strtolower($a['name'])] <=> [$b['kind'] !== 'jeu', strtolower($b['name'])]; });
    return $cat;
}
function list_drives(): array {
    if (DIRECTORY_SEPARATOR !== '\\') return [];
    $d = [];
    foreach (range('C', 'Z') as $l) if (@is_dir("$l:\\")) $d[] = $l;
    return $d;
}
/** Disques et dossiers à parcourir. $partage : dossier de téléchargements du panneau des serveurs, s'il y en a un. */
function scan_roots(array $conf, string $partage = ''): array {
    $roots = [];
    $drives = list_drives();
    $sel = is_array($conf['scan_drives'] ?? null) ? $conf['scan_drives'] : $drives;
    foreach ($drives as $l) if (in_array($l, $sel, true)) $roots[] = "$l:\\";
    if ($partage !== '' && @is_dir($partage)) $roots[] = $partage;
    foreach ((array)($conf['scan_folders'] ?? []) as $f) if ($f !== '' && @is_dir($f)) $roots[] = $f;
    return array_values(array_unique($roots));
}
/** Catalogue mis en cache (data/catalogue.json.php) : relu seulement si un index.html ou une fiche d'un site change. */
function games_catalog_cached(string $www, array $sites, string $dataDir): array {
    $sig = [];
    foreach ($sites as $site) {
        $sig[] = $site . ':' . (int)@filemtime("$www/$site/index.html");
        $m = 0; $n = 0;
        foreach (glob("$www/$site/fiches/*.html") ?: [] as $f) { $n++; $t = (int)@filemtime($f); if ($t > $m) $m = $t; }
        $sig[] = "$n:$m";
    }
    $sig = md5(implode('|', $sig));
    $f = "$dataDir/catalogue.json.php";
    $c = read_json($f);
    if (($c['sig'] ?? '') === $sig && is_array($c['cat'] ?? null)) return $c['cat'];
    $cat = games_catalog($www, $sites);
    write_json($f, ['sig' => $sig, 'at' => time(), 'cat' => $cat]);
    return $cat;
}

/* Analyse des disques par étapes : chaque appel travaille ~1 s puis rend la main (page fluide, aucune coupure de PHP).
 * L'état (dossiers restant à parcourir, meilleurs fichiers trouvés) est gardé dans data/analyse.json.php. */
const SCAN_MAX_DEPTH = 7;
function scan_new(array $roots): array {
    $stack = [];
    foreach (array_reverse($roots) as $r) $stack[] = [rtrim($r, '/\\'), 0];
    return ['roots' => $roots, 'stack' => $stack, 'visited' => 0, 'dirs' => 0, 'best' => [], 'started' => time(), 'elapsed' => 0.0, 'cur' => '', 'done' => false];
}
function scan_step(array &$st, array $cat, float $budget): void {
    $t0 = microtime(true);
    static $idx = null;
    if ($idx === null) {
        $idx = ['size' => [], 'expect' => []];
        foreach ($cat as $g) { if ($g['size'] > 0) $idx['size'][$g['size']][] = $g['id']; if ($g['expect'] !== '') $idx['expect'][strtolower($g['expect'])][] = $g['id']; }
    }
    while ($st['stack'] && microtime(true) - $t0 < $budget) {
        [$dir, $depth] = array_pop($st['stack']);
        $st['cur'] = $dir; $st['dirs']++;
        $h = @opendir($dir === '' || substr($dir, -1) === ':' ? $dir . DIRECTORY_SEPARATOR : $dir);
        if (!$h) continue;
        $parent = name_tokens(basename(str_replace('\\', '/', $dir)));
        while (($e = readdir($h)) !== false) {
            if ($e === '.' || $e === '..') continue;
            $st['visited']++;
            $p = $dir . DIRECTORY_SEPARATOR . $e;
            $dot = strrpos($e, '.');
            $ext = $dot === false ? '' : strtolower(substr($e, $dot + 1));
            $isArch = in_array($ext, GAME_ARCHIVES, true); $isInst = in_array($ext, GAME_INSTALLERS, true);
            if (!$isArch && !$isInst) {
                if ($depth < SCAN_MAX_DEPTH && $e[0] !== '.' && $e[0] !== '$' && !in_array(strtolower($e), SKIP_DIRS, true) && @is_dir($p) && !@is_link($p)) $st['stack'][] = [$p, $depth + 1];
                continue;
            }
            if (preg_match('/\.part0*[2-9]\d*\.rar$|\.part\d*[1-9]\d+\.rar$/i', $e)) continue;    // suites d'archives en plusieurs parties
            $base = $dot === false ? $e : substr($e, 0, $dot);
            $hits = [];
            foreach ($idx['expect'][strtolower($e)] ?? [] as $id) $hits[$id] = 100;
            $size = null;
            if ($isArch) {
                $size = @filesize($p);
                if ($size !== false && $size > 0) foreach ($idx['size'][$size] ?? [] as $id) $hits[$id] = max($hits[$id] ?? 0, 90);
            }
            $ft = name_tokens($base); $all = array_merge($ft, $parent);
            $best = 0; $tok = [];
            foreach ($cat as $g) {
                if (!$g['req']) continue;
                if ($isInst && $g['kind'] === 'jeu' && !preg_match('/setup|install|repack/i', $e) && !isset($hits[$g['id']])) continue;
                $inName = !array_diff($g['req'], $ft); $inAll = $inName || !array_diff($g['req'], $all);
                if (!$inAll) continue;
                $n = count($g['req']);
                if ($n > $best) { $best = $n; $tok = []; }
                if ($n === $best) $tok[$g['id']] = ($inName ? 50 : 35) + min(20, 4 * $n) - ($isInst ? 5 : 0);
            }
            foreach ($tok as $id => $sc) $hits[$id] = max($hits[$id] ?? 0, $sc);
            if (!$hits) continue;
            if ($size === null) $size = @filesize($p);
            if (!$size || $size < 20480) continue;
            foreach ($hits as $id => $sc) {
                $want = $cat[$id]['size'];
                $close = $want > 0 ? 10 - min(10, (int)(abs($size - $want) / max(1, $want) * 20)) : 0;
                $score = $sc + $close;
                if (!isset($st['best'][$id]) || $score > $st['best'][$id]['score'])
                    $st['best'][$id] = ['path' => $p, 'size' => $size, 'score' => $score, 'how' => $sc >= 100 ? 'nom attendu' : ($sc >= 90 ? 'taille exacte' : 'nom du jeu')];
            }
        }
        closedir($h);
    }
    $st['elapsed'] += microtime(true) - $t0;
    if (!$st['stack']) { $st['done'] = true; $st['cur'] = ''; }
}
/** Fin d'analyse : enregistre l'index lu par les sites, en gardant les choix faits à la main. */
function scan_finish(array $st, string $gamesFile, bool $complete): array {
    $old = read_json($gamesFile)['games'] ?? [];
    $games = [];
    foreach ($st['best'] as $id => $b) $games[$id] = ['path' => $b['path'], 'size' => $b['size'], 'how' => $b['how'], 'manual' => false];
    foreach ($old as $id => $e) {
        if (!empty($e['ignored'])) $games[$id] = ['ignored' => true];
        elseif (!empty($e['manual']) && @is_file((string)$e['path'])) $games[$id] = $e;
    }
    $r = ['scanned' => time(), 'roots' => $st['roots'], 'duration' => round($st['elapsed'], 1), 'visited' => $st['visited'], 'complete' => $complete, 'games' => $games];
    write_json($gamesFile, $r);
    return $r;
}
/** Analyse complète en une fois (sans JavaScript). */
function scan_games(array $roots, array $cat, int $maxSeconds = 600): array {
    $st = scan_new($roots);
    $t = microtime(true);
    while (!$st['done'] && microtime(true) - $t < $maxSeconds) scan_step($st, $cat, 5.0);
    return $st;
}
