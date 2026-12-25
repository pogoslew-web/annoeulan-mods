<#
  Annoeu'LAN — installation dans WampServer (lancé par installer-wamp.bat, en administrateur).
  Le même script sert aux deux archives, et n'installe que ce qui est à côté de lui :
    Site-AnnoeuLan-Mods : le site.   Panneau-LAN : le panneau (lan-admin) et le programme des serveurs de jeux.
  Aucune n'a besoin de l'autre. Aucun autre site de www n'est touché. Aucun accès internet n'est utilisé.
  1. copie le site dans www\<dossier> (les données de data\ déjà présentes sont conservées)
  2. ouvre Apache aux autres appareils du réseau (Require local -> Require all granted, avec sauvegarde)
  3. autorise le port 80 dans le pare-feu Windows (réseaux privés)
  4. vérifie la configuration, redémarre Apache et teste le site
  5. installe le panneau du serveur dans www\lan-admin (activer / désactiver les sites, admin réservée au PC serveur)
  6. installe « Serveurs AnnoeuLan » à côté de www (jamais dans www), avec un raccourci sur le Bureau
#>
param(
  [string]$Wamp = '',
  [string]$Dossier = '',      # par défaut : celui indiqué dans le fichier VERSION du site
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

# WampServer, ou qu'il soit : son service Windows d'abord, puis chaque disque (a la racine ou dans un dossier)
function Trouver-Wamp {
  try {
    foreach ($s in @(Get-CimInstance Win32_Service -Filter "Name LIKE 'wampapache%'" -ErrorAction Stop)) {
      if ("$($s.PathName)" -match '^"?(.+?)\\bin\\apache\\') { $d = $Matches[1]; if (Test-Path -LiteralPath (Join-Path $d 'www')) { return $d } }
    }
  } catch {}
  $disques = @(Get-PSDrive -PSProvider FileSystem -ErrorAction SilentlyContinue | Where-Object { $_.Name.Length -eq 1 -and -not $_.DisplayRoot } | Sort-Object Name | ForEach-Object { $_.Root })
  foreach ($r in $disques) { foreach ($n in 'wamp64', 'wamp') { $d = Join-Path $r $n; if (Test-Path -LiteralPath (Join-Path $d 'www')) { return $d } } }
  foreach ($r in $disques) {
    foreach ($x in @(Get-ChildItem -LiteralPath $r -Directory -ErrorAction SilentlyContinue)) {
      foreach ($n in 'wamp64', 'wamp') { $d = Join-Path $x.FullName $n; if (Test-Path -LiteralPath (Join-Path $d 'www') -ErrorAction SilentlyContinue) { return $d } }
    }
  }
  return ''
}

Write-Host ''
Write-Host '  ======================================================' -ForegroundColor Magenta
Write-Host "    Annoeu'LAN - installation sur le PC serveur" -ForegroundColor Magenta
Write-Host '  ======================================================' -ForegroundColor Magenta

try {
  # ---------- 1. WampServer ----------
  Etape 'Recherche de WampServer'
  $aSite = Test-Path -LiteralPath (Join-Path $Site 'api\chat.php')
  $aPanneau = Test-Path -LiteralPath (Join-Path $Site 'lan-admin\index.php')
  $aServeurs = Test-Path -LiteralPath (Join-Path $Site 'serveurs\Serveurs AnnoeuLan.exe')
  if (-not ($aSite -or $aPanneau -or $aServeurs)) { throw 'Rien a installer ici : decompresse toute l''archive (clic droit > Extraire tout), puis relance installer-wamp.bat.' }
  if (-not $Wamp -and -not $Simulation) { $Wamp = Trouver-Wamp }
  $aWamp = $Wamp -and (Test-Path -LiteralPath (Join-Path $Wamp 'www'))
  if ($aWamp) { Ok "WampServer trouve : $Wamp" }
  else {
    Alerte 'WampServer est introuvable sur les disques de ce PC.'
    if (-not $aServeurs) {
      Info "Installe WampServer sur ce PC (son programme d'installation peut venir d'une cle USB),"
      Info "lance-le une fois (icone verte), puis relance installer-wamp.bat."
      Fin 1
    }
    Info 'Les serveurs de jeux n''en ont pas besoin : ils sont installes sans lui.'
    Info 'La gestion des sites (lan-admin) s''ajoutera si tu installes WampServer puis relances ce fichier.'
    $Wamp = ''; $aSite = $false; $aPanneau = $false
  }
  $www = if ($aWamp) { Join-Path $Wamp 'www' } else { '' }

  # ---------- 2. site a installer ----------
  function Lire-Version($dir) {
    $v = @{ dossier = ''; version = '?'; date = '' }
    $f = Join-Path $dir 'VERSION'
    if (Test-Path -LiteralPath $f) {
      foreach ($l in [IO.File]::ReadAllLines($f)) { if ($l -match '^\s*(\w+)\s*=\s*(.*?)\s*$') { $v[$Matches[1]] = $Matches[2] } }
    }
    return $v
  }
  $vSite = Lire-Version $Site
  $sources = @(); if ($aSite) { $sources = @([pscustomobject]@{ Src = $Site; Dossier = $(if ($Dossier) { $Dossier } elseif ($vSite.dossier) { $vSite.dossier } else { Split-Path -Leaf $Site }); V = $vSite }) }
  # anciens fichiers deplaces (css/, js/, api/) ou retires : supprimes de l'installation, les donnees restent
  $obsoletes = @('admin.js', 'chat.php', 'site.php', 'vote.php', 'telecharger.php', 'content.js', 'chat.js', 'dl.js', 'vote.js', 'mobile-nav.js', 'theme-dev.js',
    'content.css', 'chat.css', 'vote.css', 'mobile-nav.css', 'admin.css', 'theme-dev.css', 'admin-dev.css')
  $installes = @()
  foreach ($s in $sources) {
    $dest = Join-Path $www $s.Dossier
    $avant = Lire-Version $dest
    Etape "Copie de $($s.Dossier) $($s.V.version) dans $dest"
    $exclusDossiers = @('.git', 'data', 'php', 'lan-admin', 'serveurs', 'chat-superpose\source')   # chat-superpose\source : code du programme, pas utile au site
    # etat gere par le panneau lan-admin (site desactive, admin protegee) : conserve pendant la mise a jour
    $htDest = Join-Path $dest '.htaccess'
    $blocLanAdmin = ''
    if (Test-Path $htDest) {
      $old = [IO.File]::ReadAllText($htDest)
      $m = [regex]::Match($old, '(?s)# >>> lan-admin.*?# <<< lan-admin\r?\n?')
      if ($m.Success) { $blocLanAdmin = $m.Value }
    }
    $exclusFichiers = @('*.bat', '*.sh', '*.ps1', 'serveur-lan.php', '.gitattributes')
    if ($Simulation) {
      New-Item -ItemType Directory -Force -Path $dest | Out-Null
      Get-ChildItem -LiteralPath $s.Src -Force | Where-Object {
        $n = $_.Name
        ($exclusDossiers -notcontains $n) -and -not ($exclusFichiers | Where-Object { $n -like $_ })
      } | ForEach-Object { Copy-Item -LiteralPath $_.FullName -Destination $dest -Recurse -Force }
    } else {
      $rc = @($s.Src, $dest, '/E', '/R:1', '/W:1', '/NFL', '/NDL', '/NJH', '/NJS', '/NP', '/XD') + ($exclusDossiers | ForEach-Object { Join-Path $s.Src $_ }) + @('/XF') + $exclusFichiers
      & robocopy @rc | Out-Null
      if ($LASTEXITCODE -ge 8) { throw "La copie de $($s.Dossier) a echoue (robocopy, code $LASTEXITCODE)." }
    }
    if (-not (Test-Path (Join-Path $dest 'index.html')) -or -not (Test-Path (Join-Path $dest 'api\chat.php'))) { throw "La copie de $($s.Dossier) est incomplete." }
    New-Item -ItemType Directory -Force -Path (Join-Path $dest 'data') | Out-Null
    $retires = 0
    foreach ($vieux in $obsoletes) { $v = Join-Path $dest $vieux; if (Test-Path -LiteralPath $v) { Remove-Item -LiteralPath $v -Force; $retires++ } }
    if ($retires) { Info "$retires ancien(s) fichier(s) de l'ancienne organisation retire(s) (ranges dans css\, js\ et api\)." }
    if ($blocLanAdmin -and (Test-Path $htDest)) {
      $neuf = [IO.File]::ReadAllText($htDest)
      if ($neuf -notmatch '# >>> lan-admin') { [IO.File]::WriteAllText($htDest, $blocLanAdmin + $neuf) }
      Info 'Reglages du panneau lan-admin conserves (site active/desactive, admin protegee).'
    }
    Ok "$($s.Dossier) copie (les donnees deja presentes dans data\ sont conservees)."
    $installes += [pscustomobject]@{ Nom = $s.Dossier; Avant = $avant.version; Apres = $s.V.version; Date = $s.V.date }
  }

  # ---------- 2b. panneau du serveur ----------
  $srcPanel = if ($aPanneau) { Join-Path $Site 'lan-admin' } else { '' }
  $avantPanel = if ($aPanneau) { (Lire-Version (Join-Path $www 'lan-admin')).version } else { '' }
  # jamais de retour en arriere : un panneau deja installe plus recent (venant de l autre depot) est garde tel quel
  $plusRecent = $false
  if ($srcPanel -and $avantPanel) { try { $plusRecent = [version]$avantPanel -gt [version](Lire-Version $srcPanel).version } catch {} }
  if ($plusRecent) {
    Etape 'Panneau du serveur (www\lan-admin)'
    Ok "Panneau deja installe en version $avantPanel, plus recente que celle fournie ici ($((Lire-Version $srcPanel).version)) : il est garde tel quel."
    $installes += [pscustomobject]@{ Nom = 'lan-admin (panneau)'; Avant = $avantPanel; Apres = $avantPanel; Date = (Lire-Version (Join-Path $www 'lan-admin')).date }
    $srcPanel = ''
  }
  if ($srcPanel -and (Test-Path -LiteralPath $srcPanel)) {
    Etape 'Panneau du serveur (www\lan-admin)'
    $destPanel = Join-Path $www 'lan-admin'
    if ($Simulation) {
      New-Item -ItemType Directory -Force -Path $destPanel | Out-Null
      Get-ChildItem -LiteralPath $srcPanel -Force | Where-Object { $_.Name -ne 'data' } | ForEach-Object { Copy-Item -LiteralPath $_.FullName -Destination $destPanel -Recurse -Force }
    } else {
      & robocopy $srcPanel $destPanel /E /R:1 /W:1 /NFL /NDL /NJH /NJS /NP /XD (Join-Path $srcPanel 'data') | Out-Null
      if ($LASTEXITCODE -ge 8) { throw "La copie du panneau a echoue (robocopy, code $LASTEXITCODE)." }
    }
    $dataPanel = Join-Path $destPanel 'data'
    New-Item -ItemType Directory -Force -Path $dataPanel | Out-Null
    $htData = Join-Path $dataPanel '.htaccess'
    if (-not (Test-Path $htData)) { [IO.File]::WriteAllText($htData, "Require all denied`r`n") }
    Ok 'Panneau installe : http://localhost/lan-admin/ (uniquement sur ce PC).'
    $installes += [pscustomobject]@{ Nom = 'lan-admin (panneau)'; Avant = $avantPanel; Apres = (Lire-Version $srcPanel).version; Date = (Lire-Version $srcPanel).date }
    if (-not $Simulation) {
      try {
        $bureau = [Environment]::GetFolderPath('Desktop')
        # avec les serveurs de jeux (annoeulan-mods), le raccourci « Panneau LAN.lnk » les lance et ouvre ce panneau : on le garde
        if ($bureau -and -not (Test-Path -LiteralPath (Join-Path $bureau 'Panneau LAN.lnk'))) {
          [IO.File]::WriteAllText((Join-Path $bureau 'Panneau LAN.url'), "[InternetShortcut]`r`nURL=http://localhost/lan-admin/`r`n")
          Ok 'Raccourci « Panneau LAN » ajoute sur le Bureau.'
        }
      } catch { Info 'Raccourci du Bureau non cree.' }
    }
  }

  # ---------- 2c. serveurs de jeux : a cote de www, pour que ses reglages ne soient jamais servis par Apache ----------
  $exeNom = 'Serveurs AnnoeuLan.exe'
  $srcServ = Join-Path $Site 'serveurs'
  # deja installe quelque part : on met a jour au meme endroit (reglages et jeux telecharges gardes)
  $seul = Join-Path $(if ($env:SystemDrive) { $env:SystemDrive + '\' } else { [IO.Path]::GetTempPath() }) 'serveurs-annoeulan'
  $destServ = if ($aWamp) { Join-Path $Wamp 'serveurs-annoeulan' } else { $seul }
  if ($aWamp -and -not (Test-Path -LiteralPath (Join-Path $destServ $exeNom)) -and (Test-Path -LiteralPath (Join-Path $seul $exeNom)) -and -not $Simulation) { $destServ = $seul }
  $exeServ = Join-Path $destServ $exeNom
  $relancer = $false
  if ($aServeurs) {
    Etape "Serveurs de jeux ($destServ)"
    New-Item -ItemType Directory -Force -Path $destServ | Out-Null
    $avantServ = Lire-Version $destServ; $neufServ = Lire-Version $srcServ
    $ancien = "$exeServ.ancien"
    if (Test-Path -LiteralPath $ancien) { Remove-Item -LiteralPath $ancien -Force -ErrorAction SilentlyContinue }
    $change = -not (Test-Path -LiteralPath $exeServ) -or ((Get-FileHash -LiteralPath $exeServ).Hash -ne (Get-FileHash -LiteralPath (Join-Path $srcServ $exeNom)).Hash)
    $relancer = $false
    if ($change) {
      # programme ouvert : Windows accepte de le renommer, pas de l'ecraser
      if (Test-Path -LiteralPath $exeServ) { Move-Item -LiteralPath $exeServ -Destination $ancien -Force }
      try { Copy-Item -LiteralPath (Join-Path $srcServ $exeNom) -Destination $exeServ }
      catch { if (Test-Path -LiteralPath $ancien) { Move-Item -LiteralPath $ancien -Destination $exeServ -Force }; throw }
      Remove-Item -LiteralPath $ancien -Force -ErrorAction SilentlyContinue
      $relancer = Test-Path -LiteralPath $ancien
    }
    foreach ($f in 'LISEZ-MOI.txt', 'AJOUTER-UN-JEU.txt', 'LICENCES.txt', 'VERSION') { Copy-Item -LiteralPath (Join-Path $srcServ $f) -Destination $destServ -Force }
    # restes du module separe d'avant 2.10.0
    foreach ($vieux in (Join-Path $destServ 'teeworlds-web\Teeworlds-Web.exe'), (Join-Path $destServ 'jeux\teeworldsweb.json')) { Remove-Item -LiteralPath $vieux -Force -ErrorAction SilentlyContinue }
    Ok 'Programme installe. Ses reglages (donnees) et les jeux (telechargements) sont conserves.'
    if (-not $Simulation) {
      # sans cette regle, les autres PC verraient le site mais pas les parties (Teeworlds : ports 8304 a 8310)
      $p = Start-Process -FilePath $exeServ -ArgumentList '-pare-feu' -WorkingDirectory $destServ -PassThru
      if (-not $p.WaitForExit(20000)) { Alerte 'Pare-feu : a terminer dans Panneau LAN > Serveurs de jeux > Reglages > Autoriser dans le pare-feu.' }
      elseif ($p.ExitCode -eq 0) { Ok 'Parties autorisees dans le pare-feu, en cable et en Wi-Fi (jamais internet).' }
      else { Alerte 'Pare-feu : clique sur « Autoriser dans le pare-feu » dans les reglages des serveurs de jeux.' }
    }
    if ($relancer) { Alerte 'Le programme est ouvert : quitte-le (icone pres de l''horloge) puis relance-le pour utiliser la nouvelle version.' }
    if (-not $Simulation) {
      try {
        $bureau = [Environment]::GetFolderPath('Desktop')
        # un seul raccourci : il lance les serveurs de jeux en arriere-plan et ouvre le Panneau LAN (tout y est)
        $l = (New-Object -ComObject WScript.Shell).CreateShortcut((Join-Path $bureau 'Panneau LAN.lnk'))
        $l.TargetPath = $exeServ; $l.WorkingDirectory = $destServ; $l.IconLocation = "$exeServ,0"; $l.Description = 'Panneau LAN : sites, jeux, serveurs de jeux, joueurs'; $l.Save()
        foreach ($vieux in 'Serveurs de jeux.lnk', 'Panneau LAN.url') { Remove-Item -LiteralPath (Join-Path $bureau $vieux) -Force -ErrorAction SilentlyContinue }
        Ok 'Raccourci « Panneau LAN » sur le Bureau : il lance les serveurs de jeux et ouvre le panneau.'
      } catch { Info "Raccourci du Bureau non cree : ouvre $exeServ" }
    }
    $installes += [pscustomobject]@{ Nom = 'serveurs de jeux'; Avant = $avantServ.version; Apres = $neufServ.version; Date = $neufServ.date }
  }

  if ($aWamp) {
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

  # ---------- vitesse : compression, cache du navigateur, cache PHP ----------
  # Modules Apache utilises par le .htaccess du site (compression des pages et scripts, duree de cache).
  # Sans eux le site marche aussi, en plus lent : chaque ligne n'est activee que si elle est commentee.
  Etape 'Vitesse : compression, cache du navigateur et cache PHP'
  $httpdConfs = @()
  if (Test-Path $apacheDir) {
    $httpdConfs = Get-ChildItem -LiteralPath $apacheDir -Directory | ForEach-Object { [IO.Path]::Combine($_.FullName, 'conf', 'httpd.conf') } | Where-Object { Test-Path $_ }
  }
  foreach ($c in $httpdConfs) {
    $txt = [IO.File]::ReadAllText($c)
    $neuf = $txt
    foreach ($mod in @('deflate', 'filter', 'headers')) {
      $neuf = [regex]::Replace($neuf, '(?m)^[ \t]*#[ \t]*(LoadModule[ \t]+' + $mod + '_module[ \t]+modules/mod_' + $mod + '\.so)', '$1')
    }
    if ($neuf -ne $txt) {
      $bak = "$c.avant-annoeulan"
      if (-not (Test-Path $bak)) { Copy-Item -LiteralPath $c -Destination $bak }
      [IO.File]::WriteAllText($c, $neuf)
      $modifs += $c
      Ok "Compression et cache actives : $c"
    } else { Ok "Compression et cache deja actifs : $c" }
  }
  # OPcache : PHP garde ses fichiers compiles en memoire au lieu de les relire a chaque requete.
  # Les mises a jour restent visibles (verification des fichiers toutes les 2 s, reglage par defaut).
  $phpDir = [IO.Path]::Combine($Wamp, 'bin', 'php')
  $inis = @()
  if (Test-Path $phpDir) { $inis += Get-ChildItem -LiteralPath $phpDir -Directory | ForEach-Object { Join-Path $_.FullName 'phpForApache.ini' } | Where-Object { Test-Path $_ } }
  if (Test-Path $apacheDir) { $inis += Get-ChildItem -LiteralPath $apacheDir -Directory | ForEach-Object { [IO.Path]::Combine($_.FullName, 'bin', 'php.ini') } | Where-Object { Test-Path $_ } }
  foreach ($ini in ($inis | Select-Object -Unique)) {
    try {
      $txt = [IO.File]::ReadAllText($ini)
      $neuf = $txt
      $m = [regex]::Match($neuf, '(?m)^[ \t]*;[ \t]*(zend_extension[ \t]*=[ \t]*"?([^"\r\n]*opcache[^"\r\n]*)"?)[ \t]*(?=\r?$)')
      $dejaCharge = [regex]::IsMatch($neuf, '(?m)^[ \t]*zend_extension[ \t]*=[^\r\n]*opcache')
      if ($m.Success -and -not $dejaCharge) {
        $dll = $m.Groups[2].Value.Trim()
        # chemin complet absent du disque : ligne laissee commentee (sinon avertissement au demarrage de PHP)
        if (-not ($dll -match '[\\/]') -or (Test-Path -LiteralPath $dll)) { $neuf = $neuf.Remove($m.Index, $m.Length).Insert($m.Index, $m.Groups[1].Value); $dejaCharge = $true }
      }
      if ($dejaCharge) {
        if ([regex]::IsMatch($neuf, '(?m)^[ \t]*;?[ \t]*opcache\.enable[ \t]*=')) { $neuf = [regex]::Replace($neuf, '(?m)^[ \t]*;?[ \t]*opcache\.enable[ \t]*=[^\r\n]*', 'opcache.enable=1') }
        else { $neuf = $neuf.TrimEnd() + "`r`n`r`n[opcache]`r`nopcache.enable=1`r`n" }
      }
      if ($neuf -ne $txt) {
        $bak = "$ini.avant-annoeulan"
        if (-not (Test-Path $bak)) { Copy-Item -LiteralPath $ini -Destination $bak }
        [IO.File]::WriteAllText($ini, $neuf)
        Ok "Cache PHP (OPcache) active : $ini"
      } elseif ($dejaCharge) { Ok "Cache PHP (OPcache) deja actif : $ini" }
      else { Info "OPcache introuvable dans $ini : PHP fonctionne sans (un peu plus lent)." }
    } catch { Info "Cache PHP non modifie ($ini) : $($_.Exception.Message)" }
  }

  # verification de la configuration Apache avant redemarrage
  $httpd = Get-ChildItem -LiteralPath $apacheDir -Recurse -Filter httpd.exe -ErrorAction SilentlyContinue | Sort-Object FullName -Descending | Select-Object -First 1
  if ($httpd -and -not $Simulation) {
    # httpd -t ecrit « Syntax OK » sur la sortie d'erreur : avec ErrorActionPreference=Stop, Windows PowerShell
    # en ferait une erreur. On lit donc ses deux sorties sans interrompre l'installation.
    $eap = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
    try { $test = (& $httpd.FullName -t 2>&1 | ForEach-Object { "$_" }) -join "`n"; $code = $LASTEXITCODE } finally { $ErrorActionPreference = $eap }
    if ($code -ne 0 -and $test -notmatch 'Syntax OK') {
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
    netsh advfirewall firewall add rule name="$nom" dir=in action=allow protocol=TCP localport=80 profile=any remoteip=localsubnet | Out-Null
    Ok 'Port 80 autorise pour les appareils du cable et du Wi-Fi (jamais internet).'
    # Windows a pu creer une regle « bloquer » pour Apache (fenetre du pare-feu fermee sans autoriser) : elle passerait avant la notre
    try {
      foreach ($exe in @(Get-ChildItem -LiteralPath $apacheDir -Recurse -Filter httpd.exe -ErrorAction SilentlyContinue)) {
        $bloc = @(Get-NetFirewallApplicationFilter -Program $exe.FullName -ErrorAction SilentlyContinue | Get-NetFirewallRule | Where-Object { $_.Action -eq 'Block' -and $_.Direction -eq 'Inbound' })
        if ($bloc.Count) { $bloc | Remove-NetFirewallRule; Ok 'Une regle de Windows bloquait Apache : retiree.' }
      }
    } catch { Info 'Regles de blocage non verifiees.' }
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

  }   # fin de la partie WampServer

  # ---------- 6. test et adresses ----------
  Etape 'Verification'
  $aPanneauLa = $aWamp -and (Test-Path -LiteralPath (Join-Path $www 'lan-admin\index.php'))
  $local = if ($sources.Count) { "http://localhost/$($sources[0].Dossier)/" } else { '' }
  if (-not $Simulation -and $aWamp) {
    foreach ($s in $sources) {
      $u = "http://localhost/$($s.Dossier)/"
      try {
        $rep = Invoke-WebRequest -UseBasicParsing -TimeoutSec 10 -Uri ($u + 'api/chat.php')
        if ($rep.Content -match 'annoeulan-chat') { Ok "$($s.Dossier) : le chat, les commentaires, le vote et l'administration repondent." } else { Alerte "$($s.Dossier) : api/chat.php ne repond pas comme prevu : PHP est-il actif dans WAMP ?" }
      } catch { Alerte "Le site ne repond pas sur $u : verifie que l'icone WAMP est verte." }
    }
    # premiere ouverture du panneau : il protege tout de suite les pages admin de TOUS les sites du serveur
    if ($aPanneauLa) { try {
      $pan = Invoke-WebRequest -UseBasicParsing -TimeoutSec 10 -Uri 'http://localhost/lan-admin/'
      if ($pan.Content -match 'Sites du serveur') { Ok 'Panneau du serveur actif : pages admin de tous les sites reservees a ce PC.' }
    } catch { Alerte 'Le panneau http://localhost/lan-admin/ ne repond pas.' } }
    # sans le panneau, le site cherche lui-meme les jeux a telecharger sur les disques (2 minutes au plus ici, la page d'administration finit)
    if ($sources.Count -and -not $aPanneauLa) {
      Etape 'Recherche des jeux sur les disques'
      try {
        $u = $local + 'api/analyse.php'; $t = @{ 'X-AnnoeuLan' = '1' }
        $e = Invoke-WebRequest -UseBasicParsing -TimeoutSec 20 -Uri $u -Method Post -Headers $t -Body @{ a = 'lancer' } | ForEach-Object { $_.Content | ConvertFrom-Json }
        $fin = (Get-Date).AddMinutes(2)
        while ($e.ok -and -not $e.done -and (Get-Date) -lt $fin) { $e = Invoke-WebRequest -UseBasicParsing -TimeoutSec 60 -Uri $u -Method Post -Headers $t -Body @{ a = 'etape' } | ForEach-Object { $_.Content | ConvertFrom-Json }; if ($e.busy) { Start-Sleep -Milliseconds 700 } }
        if ($e.done) { Ok "$($e.found) jeux et utilitaires trouves sur $($e.total)." } else { Info 'La recherche continuera a l''ouverture de la page d''administration.' }
      } catch { Info 'Recherche a lancer depuis l''administration du site, page Jeux.' }
    }
  }
  $ips = @(); $wifi = @()
  try {
    # adresses des cartes Wi-Fi (type 71 pour Windows)
    $sansFil = @(Get-NetAdapter -ErrorAction SilentlyContinue | Where-Object { $_.InterfaceType -eq 71 } | ForEach-Object { $_.InterfaceIndex })
    # adresse la plus probable d'abord : carte avec passerelle, puis reseau prive donne par le DHCP (ou adresse fixe),
    # puis 169.254.x.x (pas de DHCP : 169.254.1.10 d'abord), les cartes virtuelles (VirtualBox, Hyper-V, VPN…) ne sont pas proposees
    $gw = @(Get-NetIPConfiguration -ErrorAction Stop | Where-Object { $_.IPv4DefaultGateway } | ForEach-Object { $_.IPv4Address.IPAddress })
    $virt = 'virtual|vethernet|vmware|hyper-v|docker|wsl|hamachi|tailscale|zerotier|vpn|bluetooth|loopback'
    $l = @(Get-NetIPAddress -AddressFamily IPv4 -ErrorAction Stop | Where-Object { $_.IPAddress -notmatch '^127\.' })
    $wifi = @($l | Where-Object { $sansFil -contains $_.InterfaceIndex -or $_.InterfaceAlias -match 'wi-?fi|sans fil|wlan' } | ForEach-Object { $_.IPAddress })
    $ips = @($l | Where-Object { $_.InterfaceAlias -notmatch $virt } | Sort-Object @{ Expression = {
        $a = $_.IPAddress
        $r = if ($gw -contains $a) { 0 } elseif ($a -match '^(10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)') { 1 } elseif ($a -eq '169.254.1.10') { 2 } elseif ($a -match '^169\.254\.') { 3 } else { 4 }
        $r } }, @{ Expression = { $_.IPAddress } } | ForEach-Object { $_.IPAddress } | Select-Object -Unique)
  } catch {
    $ips = @([Net.Dns]::GetHostAddresses([Net.Dns]::GetHostName()) | Where-Object { $_.AddressFamily -eq 'InterNetwork' -and $_.ToString() -notmatch '^127\.' } | ForEach-Object { $_.ToString() })
  }
  Write-Host ''
  Write-Host '  ======================================================' -ForegroundColor Green
  Write-Host '    Versions installees :' -ForegroundColor Green
  foreach ($i in $installes) {
    $de = if ($i.Avant -and $i.Avant -ne '?' -and $i.Avant -ne $i.Apres) { " (avant : $($i.Avant))" } elseif ($i.Avant -eq $i.Apres) { ' (deja a jour)' } else { ' (nouvelle installation)' }
    Write-Host ("      {0,-22} {1}{2}" -f $i.Nom, $i.Apres, $de) -ForegroundColor White
  }
  Write-Host '  ------------------------------------------------------' -ForegroundColor Green
  Write-Host '    C''est pret ! Adresses a donner aux joueurs :' -ForegroundColor Green
  foreach ($ip in $ips) {
    if ($ips.Count -gt 1 -or $wifi.Count) { Write-Host $(if ($wifi -contains $ip) { '    Par le Wi-Fi :' } else { '    Par le cable :' }) -ForegroundColor DarkGray }
    foreach ($s in $sources) { Write-Host "      http://$ip/$($s.Dossier)/" -ForegroundColor White }
    if ($aServeurs -and -not $sources.Count) { Write-Host "      http://${ip}:8090/  (parties en cours)" -ForegroundColor White }
    if ($aWamp -and (Test-Path -LiteralPath (Join-Path $www 'teeworlds\index.php'))) { Write-Host "      http://$ip/teeworlds  (Teeworlds, dans le navigateur)" -ForegroundColor White }
  }
  if ($ips.Count -gt 1 -and $aServeurs) { Write-Host '    Couper le Wi-Fi ou le cable : Panneau LAN > Acces des joueurs' -ForegroundColor DarkGray }
  $nomPc = ($env:COMPUTERNAME -replace '[^A-Za-z0-9-]', '').ToLower()
  if ($nomPc -and $sources.Count) {
    Write-Host '    Ou par le nom du PC (marche meme si le DHCP change l''adresse) :' -ForegroundColor DarkGray
    foreach ($s in $sources) { Write-Host "      http://$nomPc/$($s.Dossier)/" -ForegroundColor White }
  }
  foreach ($s in $sources) { Write-Host "    Administration de $($s.Dossier) (sur CE PC uniquement) : http://localhost/$($s.Dossier)/admin.php" -ForegroundColor Green }
  if ($aPanneauLa) { Write-Host "    Panneau du serveur (sur CE PC uniquement) : http://localhost/lan-admin/" -ForegroundColor Green }
  if ($aServeurs) { Write-Host "    Serveurs de jeux : dans le Panneau LAN (raccourci « Panneau LAN » du Bureau, ou $exeServ)" -ForegroundColor Green }
  if ($sources.Count) { Write-Host "    Adresse affichee sur les sites : detectee toute seule (rien a saisir, meme si le DHCP la change)" -ForegroundColor Green }
  Write-Host '  ======================================================' -ForegroundColor Green
  if (-not $Simulation) {
    if ($local) { Start-Process $local }
    elseif ($relancer) { }
    else { Start-Process 'explorer.exe' -ArgumentList "`"$exeServ`"" }   # par l'explorateur : lance sans les droits administrateur
  }
  Fin 0
}
catch {
  Write-Host ''
  Write-Host "   ERREUR : $($_.Exception.Message)" -ForegroundColor Red
  Fin 1
}
