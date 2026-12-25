<?php
/*
 * Annoeu'LAN — chat superposé pour Windows.
 *   GET superposer.php          « Chat AnnoeuLAN.exe » : programme Windows (chat-superpose/), auquel est ajoutée une
 *                               fiche avec l'adresse de CE site et l'identifiant de l'appareil (en-tête X-AL-Device,
 *                               envoyé par le bouton du chat) : le programme reprend le même pseudo que le navigateur.
 *   GET superposer.php?bat=1    ancien lanceur (.bat) : chat.html dans une fenêtre Edge / Chrome au premier plan.
 *
 * Ancien lanceur Windows du chat superposé (fichier .bat généré pour CE site).
 * Ouvre chat.html dans une petite fenêtre Edge ou Chrome (mode application) puis la place TOUJOURS AU PREMIER PLAN,
 * au-dessus du jeu (le jeu doit être en mode « fenêtré sans bordure »). Fonctionne sans Internet.
 */
require dirname(__DIR__) . '/lib/annoeulan.php';
if (!al_is_lan_ip(al_client_ip())) { http_response_code(403); exit('Disponible uniquement sur le réseau de la LAN.'); }

$host = preg_replace('/[^A-Za-z0-9.:\[\]-]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost')) ?: 'localhost';
$base = str_replace('\\', '/', dirname(dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/api/superposer.php'))));
$base = preg_match('#^/[A-Za-z0-9._~/-]*$#', $base) ? rtrim($base, '/') : '';
$url = 'http://' . $host . $base . '/chat.html';

/* ---------- programme Windows (par défaut) ---------- */
$exe = AL_ROOT . '/chat-superpose/chat-annoeulan.exe';
if (empty($_GET['bat']) && is_file($exe)) {
    $dev = al_dev_token();                                   // jeton de l'appareil (32 caractères hexadécimaux) ou ''
    // adresses de secours si le DHCP donne plus tard une autre adresse au serveur : nom du PC, ses autres adresses
    $port = preg_match('/:\d+$/', $host, $pm) ? $pm[0] : '';
    $alt = [];
    $pcName = strtolower((string)preg_replace('/[^A-Za-z0-9-]/', '', (string)@gethostname()));
    if ($pcName !== '') $alt[] = 'http://' . $pcName . $port . $base . '/';
    foreach (al_server_ips() as $ip) $alt[] = 'http://' . $ip . $port . $base . '/';
    $alt = array_values(array_diff(array_unique($alt), ['http://' . $host . $base . '/']));
    $fiche = "\n#ANNOEULAN-CHAT#" . base64_encode(json_encode(['url' => 'http://' . $host . $base . '/', 'dev' => $dev, 'alt' => array_slice($alt, 0, 8)], JSON_UNESCAPED_SLASHES)) . '#FIN#';
    $size = filesize($exe);
    @set_time_limit(0);
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/vnd.microsoft.portable-executable');
    header('Content-Disposition: attachment; filename="Chat AnnoeuLAN.exe"');
    header('Content-Length: ' . ($size + strlen($fiche)));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    readfile($exe);
    echo $fiche;
    exit;
}

$ps = <<<'PS'
$ErrorActionPreference = 'SilentlyContinue'
$url = '__URL__'
# DHCP : si l'adresse du serveur a changé depuis le téléchargement, essai par le nom du PC serveur
$autre = '__URL2__'
if ($autre) { try { Invoke-WebRequest -UseBasicParsing -TimeoutSec 3 -Uri $url | Out-Null } catch { try { Invoke-WebRequest -UseBasicParsing -TimeoutSec 4 -Uri $autre | Out-Null; $url = $autre } catch {} } }
$cands = @("${env:ProgramFiles(x86)}\Microsoft\Edge\Application\msedge.exe", "$env:ProgramFiles\Microsoft\Edge\Application\msedge.exe",
  "$env:ProgramFiles\Google\Chrome\Application\chrome.exe", "${env:ProgramFiles(x86)}\Google\Chrome\Application\chrome.exe", "$env:LOCALAPPDATA\Google\Chrome\Application\chrome.exe")
$exe = $cands | Where-Object { $_ -and (Test-Path $_) } | Select-Object -First 1
if (-not $exe) { Start-Process $url; Write-Host 'Edge ou Chrome introuvable : le chat est ouvert dans le navigateur par defaut (sans premier plan).'; Start-Sleep 6; exit }
$profil = Join-Path $env:LOCALAPPDATA 'AnnoeuLAN-chat'
Add-Type -AssemblyName System.Windows.Forms
$wa = [System.Windows.Forms.Screen]::PrimaryScreen.WorkingArea
$x = $wa.Right - 400; $y = $wa.Top + 40
Start-Process $exe -ArgumentList "--app=$url", "--user-data-dir=`"$profil`"", '--window-size=380,620', "--window-position=$x,$y", '--no-first-run', '--no-default-browser-check'
Add-Type @"
using System; using System.Runtime.InteropServices;
public static class AlTop { [DllImport("user32.dll")] public static extern bool SetWindowPos(IntPtr h, IntPtr a, int x, int y, int cx, int cy, uint f); }
"@
$hwnd = [IntPtr]::Zero
for ($i = 0; $i -lt 60 -and $hwnd -eq [IntPtr]::Zero; $i++) {
  Start-Sleep -Milliseconds 500
  $p = Get-Process msedge, chrome | Where-Object { $_.MainWindowTitle -like '*Chat de la LAN*' } | Select-Object -First 1
  if ($p) { $hwnd = $p.MainWindowHandle }
}
if ($hwnd -ne [IntPtr]::Zero) { [AlTop]::SetWindowPos($hwnd, [IntPtr](-1), 0, 0, 0, 0, 3) | Out-Null; Write-Host 'Chat place au premier plan.' }
else { Write-Host 'Fenetre du chat non trouvee : elle est ouverte mais pas forcee au premier plan.'; Start-Sleep 6 }
PS;
$pcName = strtolower((string)preg_replace('/[^A-Za-z0-9-]/', '', (string)@gethostname()));
$url2 = $pcName !== '' && filter_var(preg_replace('/:\d+$/', '', $host), FILTER_VALIDATE_IP) ? 'http://' . $pcName . (preg_match('/:\d+$/', $host, $pm) ? $pm[0] : '') . $base . '/chat.html' : '';
$ps = str_replace(['__URL__', '__URL2__'], [str_replace("'", "''", $url), str_replace("'", "''", $url2)], $ps);
$enc = base64_encode(function_exists('mb_convert_encoding') ? mb_convert_encoding($ps, 'UTF-16LE', 'UTF-8') : iconv('UTF-8', 'UTF-16LE', $ps));
$bat = "@echo off\r\n"
    . "rem Annoeu'LAN - chat de la LAN toujours au premier plan (au-dessus du jeu en mode fenetre sans bordure).\r\n"
    . "rem Adresse : $url\r\n"
    . "title Chat de la LAN\r\n"
    . "echo Ouverture du chat de la LAN au premier plan...\r\n"
    . "powershell -NoProfile -ExecutionPolicy Bypass -EncodedCommand $enc\r\n";
$name = 'chat-' . (preg_replace('/[^a-z0-9-]/', '', strtolower(basename($base ?: 'lan'))) ?: 'lan') . '.bat';
header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="' . $name . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
echo $bat;
