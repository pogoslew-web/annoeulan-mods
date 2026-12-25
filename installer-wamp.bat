@echo off
rem Annoeu'LAN - installe ce qui est dans ce dossier (site, ou panneau et serveurs de jeux) dans WampServer (copie, acces reseau, pare-feu, redemarrage d'Apache).
cd /d "%~dp0"
net session >nul 2>&1
if errorlevel 1 (
  echo Demande des droits administrateur...
  set "ANNOEU_BAT=%~f0"
  powershell -NoProfile -Command "Start-Process -FilePath $env:ANNOEU_BAT -Verb RunAs"
  exit /b
)
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0installer-wamp.ps1"
