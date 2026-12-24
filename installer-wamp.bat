@echo off
rem Annoeu'LAN - installe les sites (celui-ci et l autre s il est dans le meme dossier) et le panneau dans WampServer (copie, acces reseau, pare-feu, redemarrage d'Apache).
cd /d "%~dp0"
net session >nul 2>&1
if errorlevel 1 (
  echo Demande des droits administrateur...
  set "ANNOEU_BAT=%~f0"
  powershell -NoProfile -Command "Start-Process -FilePath $env:ANNOEU_BAT -Verb RunAs"
  exit /b
)
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0installer-wamp.ps1"
