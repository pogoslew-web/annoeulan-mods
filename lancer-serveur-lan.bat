@echo off
setlocal EnableDelayedExpansion
chcp 65001 >nul
title Annoeu'LAN - serveur de la LAN
cd /d "%~dp0"

rem ---- PHP : dossier "php" a cote de ce fichier, sinon PHP installe sur le PC ----
set "PHP=php"
if exist "%~dp0php\php.exe" set "PHP=%~dp0php\php.exe"
"%PHP%" -v >nul 2>nul
if errorlevel 1 (
  echo.
  echo  PHP est introuvable.
  echo  1. Telecharge PHP pour Windows ^(version "x64 Non Thread Safe", fichier .zip^) :
  echo     https://windows.php.net/download/
  echo  2. Decompresse-le dans un dossier nomme "php" a cote de ce fichier :
  echo     %~dp0php\php.exe
  echo  3. Relance ce fichier.
  echo.
  pause
  exit /b 1
)

rem ---- port 80 si libre (adresse sans :port), sinon 8080 ----
set "PORT=80"
netstat -ano | findstr /R /C:"[:.]80 .*LISTENING" >nul && set "PORT=8080"
set "SUFFIX="
if not "%PORT%"=="80" set "SUFFIX=:%PORT%"

echo.
echo  ==========================================================
echo    Annoeu'LAN - serveur de la LAN demarre
echo  ==========================================================
echo.
echo  Les joueurs ouvrent dans leur navigateur (PC ou telephone,
echo  connectes au meme reseau / Wi-Fi) :
echo.
for /f "tokens=2 delims=:" %%a in ('ipconfig ^| findstr /C:"IPv4"') do (
  set "IP=%%a"
  set "IP=!IP: =!"
  echo      http://!IP!!SUFFIX!/
)
echo  Ou par le nom du PC (marche meme si le DHCP change l'adresse) :
echo      http://%COMPUTERNAME%!SUFFIX!/
echo.
echo  Administration : la meme adresse + /admin.php
echo.
echo  Si Windows demande l'autorisation du pare-feu pour PHP,
echo  coche "Reseaux prives" puis "Autoriser".
echo  Laisse cette fenetre ouverte pendant toute la LAN.
echo  Pour arreter le serveur : ferme la fenetre ^(ou Ctrl+C^).
echo  ==========================================================
echo.
"%PHP%" -S 0.0.0.0:%PORT% -t "%~dp0." "%~dp0serveur-lan.php"
echo.
echo  Le serveur s'est arrete.
pause
