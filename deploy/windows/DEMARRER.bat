@echo off
rem Lance Gestion Stock Relais : base de donnees, sauvegardes automatiques et serveur web.
setlocal
title Gestion Stock Relais - NE PAS FERMER CETTE FENETRE
cd /d "%~dp0"

set "RACINE=%~dp0"
set "PHP=%RACINE%php\php.exe"
set "MDB=%RACINE%mariadb\bin"
set "DATA=%RACINE%data"
set "CONFIG=%RACINE%config"
set "APP=%RACINE%app"
set "PORT=8000"

if not exist "%DATA%\" goto pas_installe

rem Deja lance ? On ouvre simplement le navigateur.
powershell -NoProfile -Command "if (Get-NetTCPConnection -LocalPort %PORT% -State Listen -ErrorAction SilentlyContinue) { exit 0 } else { exit 1 }"
if not errorlevel 1 goto deja_lance

rem mariadb-dump / mariadb doivent etre trouves par les sauvegardes (cf. .env).
set "PATH=%MDB%;%RACINE%php;%PATH%"

echo Demarrage de la base de donnees...
"%MDB%\mariadb-admin.exe" --defaults-file="%CONFIG%\laravel.ini" ping >nul 2>&1
if errorlevel 1 start "" /B "%MDB%\mariadbd.exe" --defaults-file="%DATA%\my.ini" --bind-address=127.0.0.1
set /a ESSAIS=0
:attendre_mariadb
"%MDB%\mariadb-admin.exe" --defaults-file="%CONFIG%\laravel.ini" ping >nul 2>&1
if not errorlevel 1 goto mariadb_ok
set /a ESSAIS+=1
if %ESSAIS% geq 30 goto echec_mariadb
timeout /t 1 /nobreak >nul
goto attendre_mariadb
:mariadb_ok

cd /d "%APP%"
rem Regenere les caches (le dossier du pack a pu etre deplace depuis l'installation).
"%PHP%" artisan optimize >nul 2>&1

rem Planificateur Laravel : declenche la sauvegarde automatique de 2h du matin.
start "" /B "%PHP%" artisan schedule:work >"%APP%\storage\logs\planificateur.log" 2>&1

cls
echo ================================================================
echo   GESTION STOCK RELAIS est en marche.
echo.
echo   Sur ce PC :            http://localhost:%PORT%
echo   Depuis les autres postes du reseau, ouvrir dans le navigateur :
powershell -NoProfile -Command "Get-NetIPAddress -AddressFamily IPv4 | Where-Object { $_.IPAddress -notlike '127.*' -and $_.IPAddress -notlike '169.254.*' } | ForEach-Object { '                          http://' + $_.IPAddress + ':%PORT%' }"
echo.
echo   Pour arreter : fermez cette fenetre ou lancez ARRETER.bat
echo ================================================================
echo.

start "" "http://localhost:%PORT%"
"%PHP%" artisan serve --host=0.0.0.0 --port=%PORT% --no-reload
exit /b 0

:pas_installe
echo.
echo L'application n'est pas encore installee.
echo Lancez d'abord INSTALLER.bat (clic droit, Executer en tant qu'administrateur).
echo.
pause
exit /b 1

:deja_lance
echo L'application est deja en marche, ouverture du navigateur...
start "" "http://localhost:%PORT%"
exit /b 0

:echec_mariadb
echo.
echo ERREUR : la base de donnees ne demarre pas.
echo Detail dans le fichier .err du dossier %DATA%
echo.
pause
exit /b 1
