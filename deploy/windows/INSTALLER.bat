@echo off
rem Installation unique du pack Gestion Stock Relais.
rem A lancer en administrateur : clic droit > Executer en tant qu'administrateur.
setlocal
title Gestion Stock Relais - Installation
cd /d "%~dp0"

set "RACINE=%~dp0"
set "PHP=%RACINE%php\php.exe"
set "MDB=%RACINE%mariadb\bin"
set "DATA=%RACINE%data"
set "CONFIG=%RACINE%config"
set "APP=%RACINE%app"

net session >nul 2>&1
if errorlevel 1 goto pas_admin

if exist "%DATA%\" goto deja_installe

echo.
echo [1/6] Verification du runtime Microsoft Visual C++...
"%PHP%" -v >nul 2>&1
if not errorlevel 1 goto runtime_ok
echo       Installation du runtime, patientez...
"%RACINE%vc_redist.x64.exe" /install /quiet /norestart
"%PHP%" -v >nul 2>&1
if errorlevel 1 goto echec_runtime
:runtime_ok

echo [2/6] Generation de la configuration et des mots de passe...
mkdir "%CONFIG%" 2>nul
"%PHP%" "%RACINE%outils\preparer-env.php" "%RACINE%outils\env.windows" "%APP%\.env" "%CONFIG%" > "%CONFIG%\root.tmp"
if errorlevel 1 goto echec
set /p ROOTPW=<"%CONFIG%\root.tmp"
del "%CONFIG%\root.tmp"

echo [3/6] Creation de la base de donnees...
"%MDB%\mariadb-install-db.exe" --datadir="%DATA%" --password=%ROOTPW% --port=3307 >"%RACINE%installation.log" 2>&1
if errorlevel 1 goto echec
start "" /B "%MDB%\mariadbd.exe" --defaults-file="%DATA%\my.ini" --bind-address=127.0.0.1
call :attendre_mariadb
if errorlevel 1 goto echec
"%MDB%\mariadb.exe" --defaults-file="%CONFIG%\root.ini" < "%CONFIG%\init.sql" >>"%RACINE%installation.log" 2>&1
if errorlevel 1 goto echec
del "%CONFIG%\init.sql"

echo [4/6] Creation des tables et des comptes de demonstration...
cd /d "%APP%"
"%PHP%" artisan key:generate --force >>"%RACINE%installation.log" 2>&1
if errorlevel 1 goto echec
"%PHP%" artisan migrate --force --seed >>"%RACINE%installation.log" 2>&1
if errorlevel 1 goto echec
cd /d "%RACINE%"

echo [5/6] Ouverture du port 8000 dans le pare-feu (reseaux prives uniquement)...
netsh advfirewall firewall delete rule name="Gestion Stock Relais" >nul 2>&1
netsh advfirewall firewall add rule name="Gestion Stock Relais" dir=in action=allow protocol=TCP localport=8000 profile=private,domain >nul
if errorlevel 1 echo       Attention : la regle de pare-feu n'a pas pu etre creee.

echo [6/6] Arret de la base de donnees...
"%MDB%\mariadb-admin.exe" --defaults-file="%CONFIG%\root.ini" shutdown >nul 2>&1

echo.
echo ============================================================
echo  Installation terminee.
echo  Pour lancer l'application : double-cliquez sur DEMARRER.bat
echo ============================================================
echo.
pause
exit /b 0

rem ---------------------------------------------------------------------------

:attendre_mariadb
rem Attend jusqu'a 30 secondes que MariaDB reponde.
set /a ESSAIS=0
:attendre_boucle
"%MDB%\mariadb-admin.exe" --defaults-file="%CONFIG%\root.ini" ping >nul 2>&1
if not errorlevel 1 exit /b 0
set /a ESSAIS+=1
if %ESSAIS% geq 30 exit /b 1
timeout /t 1 /nobreak >nul
goto attendre_boucle

:pas_admin
echo.
echo Ce programme doit etre lance en administrateur :
echo clic droit sur INSTALLER.bat, puis "Executer en tant qu'administrateur".
echo.
pause
exit /b 1

:deja_installe
echo.
echo L'application est deja installee sur ce PC.
echo Pour la lancer : double-cliquez sur DEMARRER.bat
echo.
pause
exit /b 0

:echec_runtime
echo.
echo ERREUR : le runtime Microsoft Visual C++ n'a pas pu etre installe.
echo Lancez vc_redist.x64.exe a la main, puis relancez INSTALLER.bat.
echo.
pause
exit /b 1

:echec
echo.
echo ERREUR pendant l'installation. Detail dans : %RACINE%installation.log
echo L'installation est annulee, vous pouvez relancer INSTALLER.bat.
cd /d "%RACINE%"
"%MDB%\mariadb-admin.exe" --defaults-file="%CONFIG%\root.ini" shutdown >nul 2>&1
timeout /t 3 /nobreak >nul
rmdir /s /q "%DATA%" 2>nul
rmdir /s /q "%CONFIG%" 2>nul
del "%APP%\.env" 2>nul
echo.
pause
exit /b 1
