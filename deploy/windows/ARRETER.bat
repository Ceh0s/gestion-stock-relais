@echo off
rem Arrete proprement Gestion Stock Relais (serveur web, planificateur, base de donnees).
setlocal
cd /d "%~dp0"

set "RACINE=%~dp0"
set "MDB=%RACINE%mariadb\bin"
set "CONFIG=%RACINE%config"

echo Arret du serveur web et du planificateur...
rem Seulement les php.exe de ce pack, pas ceux d'autres logiciels.
powershell -NoProfile -Command "$d = '%RACINE%php\'; Get-Process php -ErrorAction SilentlyContinue | Where-Object { $_.Path -like ($d + '*') } | Stop-Process -Force"

echo Arret de la base de donnees...
"%MDB%\mariadb-admin.exe" --defaults-file="%CONFIG%\root.ini" shutdown >nul 2>&1

echo Application arretee.
timeout /t 3 >nul
