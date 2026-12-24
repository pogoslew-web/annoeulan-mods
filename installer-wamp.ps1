<#
  Annoeu'LAN — installation du site dans WampServer (lancé par installer-wamp.bat, en administrateur).
  1. copie le site dans www\annoeulan-mods (les données de data\ déjà présentes sont conservées)
  2. ouvre Apache aux autres appareils du réseau (Require local -> Require all granted, avec sauvegarde)
  3. autorise le port 80 dans le pare-feu Windows (réseaux privés)
  4. vérifie la configuration, redémarre Apache et teste le site
#>
param(
  [string]$Wamp = '',
  [string]$Dossier = 'annoeulan-mods',
  [switch]$SansPause,
  [switch]$Simulation        # tests : pas de pare-feu, de services ni de robocopy
)
$ErrorActionPreference = 'Stop'
$Site = Split-Path -Parent $MyInvocation.MyCommand.Path

function Etape($t) { Write-Host ''; Write-Host "== $t" -ForegroundColor Cyan }
function Ok($t) { Write-Host "   OK  $t" -ForegroundColor Green }
function Info($t) { Write-Host "       $t" }
function Alerte($t) { Write-Host "   !!  $t" -ForegroundColor Yellow }
function Fin($code) {
  Write-Host ''
  if (-not $SansPause) { Read-Host 'Appuie sur Entree pour fermer' | Out-Null }
  exit $code
}

Write-Host ''
Write-Host '  ======================================================' -ForegroundColor Magenta
Write-Host "    Annoeu'LAN - installation dans WampServer" -ForegroundColor Magenta
Write-Host '  ======================================================' -ForegroundColor Magenta

try {
  # ---------- 1. WampServer ----------
  Etape 'Recherche de WampServer'
  if (-not $Wamp) {
    foreach ($d in 'C:\wamp64', 'C:\wamp', 'D:\wamp64', 'D:\wamp', 'E:\wamp64', 'E:\wamp') {
      if (Test-Path (Join-Path $d 'www')) { $Wamp = $d; break }
    }
  }
  if (-not $Wamp -or -not (Test-Path (Join-Path $Wamp 'www'))) {
    Alerte 'WampServer est introuvable (C:\wamp64 ou C:\wamp).'
    Info "Installe-le depuis https://wampserver.aviatechno.net/ (ou sourceforge.net/projects/wampserver),"
    Info "lance-le une fois (icone verte), puis relance installer-wamp.bat."
    Fin 1
  }
  Ok "WampServer trouve : $Wamp"
  $www = Join-Path $Wamp 'www'
  $dest = Join-Path $www $Dossier

  # ---------- 2. copie du site ----------
  Etape "Copie du site dans $dest"
  $exclusDossiers = @('.git', 'data', 'php')
  $exclusFichiers = @('*.bat', '*.sh', '*.ps1', 'serveur-lan.php', '.gitattributes')
  if ($Simulation) {
    New-Item -ItemType Directory -Force -Path $dest | Out-Null
    Get-ChildItem -LiteralPath $Site -Force | Where-Object {
      $n = $_.Name
      ($exclusDossiers -notcontains $n) -and -not ($exclusFichiers | Where-Object { $n -like $_ })
    } | ForEach-Object { Copy-Item -LiteralPath $_.FullName -Destination $dest -Recurse -Force }
  } else {
    $rc = @($Site, $dest, '/E', '/R:1', '/W:1', '/NFL', '/NDL', '/NJH', '/NJS', '/NP', '/XD') + ($exclusDossiers | ForEach-Object { Join-Path $Site $_ }) + @('/XF') + $exclusFichiers
    & robocopy @rc | Out-Null
    if ($LASTEXITCODE -ge 8) { throw "La copie a echoue (robocopy, code $LASTEXITCODE)." }
  }
  if (-not (Test-Path (Join-Path $dest 'index.html')) -or -not (Test-Path (Join-Path $dest 'chat.php'))) { throw 'La copie est incomplete.' }
  New-Item -ItemType Directory -Force -Path (Join-Path $dest 'data') | Out-Null
  Ok 'Site copie (les donnees deja presentes dans data\ sont conservees).'

  # ---------- 3. acces depuis le reseau ----------
  Etape 'Ouverture d''Apache aux autres appareils du reseau'
  $confs = @()
  $apacheDir = [IO.Path]::Combine($Wamp, 'bin', 'apache')
  if (Test-Path $apacheDir) {
    $confs = Get-ChildItem -LiteralPath $apacheDir -Directory | ForEach-Object { [IO.Path]::Combine($_.FullName, 'conf', 'extra', 'httpd-vhosts.conf') } | Where-Object { Test-Path $_ }
  }
  if (-not $confs) { Alerte 'Fichier httpd-vhosts.conf introuvable : rien a modifier.' }
  $modifs = @()
  foreach ($c in $confs) {
    $txt = [IO.File]::ReadAllText($c)
    if ($txt -match 'Require\s+local') {
      $bak = "$c.avant-annoeulan"
      if (-not (Test-Path $bak)) { Copy-Item -LiteralPath $c -Destination $bak }
      [IO.File]::WriteAllText($c, ($txt -replace 'Require\s+local', 'Require all granted'))
      $modifs += $c
      Ok "Acces reseau ouvert : $c (sauvegarde : $(Split-Path -Leaf $bak))"
    } else {
      Ok "Deja ouvert au reseau : $c"
    }
  }

  # verification de la configuration Apache avant redemarrage
  $httpd = Get-ChildItem -LiteralPath $apacheDir -Recurse -Filter httpd.exe -ErrorAction SilentlyContinue | Sort-Object FullName -Descending | Select-Object -First 1
  if ($httpd -and -not $Simulation) {
    $test = & $httpd.FullName -t 2>&1 | Out-String
    if ($LASTEXITCODE -ne 0 -and $test -notmatch 'Syntax OK') {
      foreach ($c in $modifs) { Copy-Item -LiteralPath "$c.avant-annoeulan" -Destination $c -Force }
      throw "Configuration Apache refusee, modifications annulees :`n$test"
    }
    Ok 'Configuration Apache valide.'
  }

  # ---------- 4. pare-feu ----------
  Etape 'Pare-feu Windows'
  if (-not $Simulation) {
    $nom = "Annoeu'LAN - Apache WAMP (port 80)"
    netsh advfirewall firewall delete rule name="$nom" | Out-Null
    netsh advfirewall firewall add rule name="$nom" dir=in action=allow protocol=TCP localport=80 profile=private,domain | Out-Null
    Ok 'Port 80 autorise sur les reseaux prives.'
    try {
      $publics = Get-NetConnectionProfile | Where-Object { $_.NetworkCategory -eq 'Public' }
      foreach ($p in $publics) {
        Alerte "Le reseau « $($p.Name) » est en mode Public : les autres appareils seront bloques."
        $r = Read-Host '       Le passer en reseau Prive (conseille pour la LAN) ? (O/N)'
        if ($r -match '^[oOyY]') { Set-NetConnectionProfile -InterfaceIndex $p.InterfaceIndex -NetworkCategory Private; Ok "« $($p.Name) » est maintenant un reseau Prive." }
      }
    } catch { Info 'Type de reseau non verifie.' }
  }

  # ---------- 5. redemarrage d'Apache ----------
  Etape 'Redemarrage d''Apache'
  if (-not $Simulation) {
    $svc = Get-Service -ErrorAction SilentlyContinue | Where-Object { $_.Name -like 'wampapache*' }
    if ($svc) {
      $svc | ForEach-Object { if ($_.Status -eq 'Running') { Restart-Service -InputObject $_ -Force } else { Start-Service -InputObject $_ } }
      Start-Sleep -Seconds 2
      Ok 'Apache redemarre.'
    } else {
      Alerte 'Service Apache de WAMP introuvable : lance WampServer, puis clic gauche sur l''icone -> Redemarrer les services.'
    }
  }

  # ---------- 6. test et adresses ----------
  Etape 'Verification'
  $local = "http://localhost/$Dossier/"
  if (-not $Simulation) {
    try {
      $rep = Invoke-WebRequest -UseBasicParsing -TimeoutSec 10 -Uri ($local + 'chat.php')
      if ($rep.Content -match 'annoeulan-chat') { Ok 'Le chat, le vote et l''administration repondent.' } else { Alerte 'chat.php ne repond pas comme prevu : PHP est-il actif dans WAMP ?' }
    } catch { Alerte "Le site ne repond pas sur $local : verifie que l'icone WAMP est verte." }
  }
  $ips = @()
  try {
    # d'abord la carte reliee a la box (passerelle par defaut), puis les autres (cartes virtuelles…)
    $gw = @(Get-NetIPConfiguration -ErrorAction Stop | Where-Object { $_.IPv4DefaultGateway } | ForEach-Object { $_.IPv4Address.IPAddress })
    $all = @(Get-NetIPAddress -AddressFamily IPv4 -ErrorAction Stop | Where-Object { $_.IPAddress -notmatch '^(127\.|169\.254\.)' } | Select-Object -ExpandProperty IPAddress)
    $ips = @($gw + ($all | Where-Object { $gw -notcontains $_ }))
  } catch {
    $ips = @([Net.Dns]::GetHostAddresses([Net.Dns]::GetHostName()) | Where-Object { $_.AddressFamily -eq 'InterNetwork' -and $_.ToString() -notmatch '^(127\.|169\.254\.)' } | ForEach-Object { $_.ToString() })
  }
  Write-Host ''
  Write-Host '  ======================================================' -ForegroundColor Green
  Write-Host '    C''est pret ! Adresse a donner aux joueurs :' -ForegroundColor Green
  foreach ($ip in $ips) { Write-Host "      http://$ip/$Dossier/" -ForegroundColor White }
  if ($ips.Count -gt 1) { Write-Host "    (la premiere est celle du reseau de la box, en general la bonne)" -ForegroundColor DarkGray }
  Write-Host "    Administration : la meme adresse + admin.php" -ForegroundColor Green
  if ($ips) { Write-Host "    A saisir dans Administration > Reglages > Adresse du serveur : $($ips[0])/$Dossier" -ForegroundColor Green }
  Write-Host '  ======================================================' -ForegroundColor Green
  if (-not $Simulation) { Start-Process $local }
  Fin 0
}
catch {
  Write-Host ''
  Write-Host "   ERREUR : $($_.Exception.Message)" -ForegroundColor Red
  Fin 1
}
