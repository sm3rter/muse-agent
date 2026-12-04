@echo off
setlocal EnableExtensions EnableDelayedExpansion
cd /d "%~dp0app"

set "PORT=8080"
set "EXT_ID=jnakhhjmpmoohbjgfccbccfoifnmbdjd"
set "STORE=https://chromewebstore.google.com/detail/muse-from-meta/%EXT_ID%"

set "CHROME="
if exist "%ProgramFiles%\Google\Chrome\Application\chrome.exe" set "CHROME=%ProgramFiles%\Google\Chrome\Application\chrome.exe"
if not defined CHROME if exist "%LOCALAPPDATA%\Google\Chrome\Application\chrome.exe" set "CHROME=%LOCALAPPDATA%\Google\Chrome\Application\chrome.exe"
if not defined CHROME if exist "%ProgramFiles(x86)%\Google\Chrome\Application\chrome.exe" set "CHROME=%ProgramFiles(x86)%\Google\Chrome\Application\chrome.exe"

if /i "%~1"=="openbrowser" goto :openbrowser
if /i "%~1"=="network" goto :netcmd

title Muse Agent
for /f %%a in ('echo prompt $E^| cmd') do set "ESC=%%a"
set "RST=%ESC%[0m"
set "DIM=%ESC%[90m"
set "OK=%ESC%[32m"
set "BAD=%ESC%[31m"
set "HI=%ESC%[97m"
set "WARN=%ESC%[33m"

cls
echo.
echo   %HI%Muse Agent%RST%
echo   %DIM%Local file manager and shell for Muse%RST%
echo.

fltmc >nul 2>nul
if not errorlevel 1 call :warn "admin" "running as administrator, commands get admin rights, use a limited Windows account"

set "TRIED="
set "ZIPFLAG=0"
set "PROCFLAG=0"
set "EXTFLAG=0"
call :getdocs
if /i "%~1"=="recheck" del "%DEPS%" >nul 2>nul
call :loaddeps
if defined DEP_OK goto :fastphp
:findphp
set "PHPEXE="
set "PHPX="
if exist "%~dp0app\php\php.exe" set "PHPEXE=%~dp0app\php\php.exe"
if not defined PHPEXE for /f "delims=" %%P in ('where php 2^>nul') do if not defined PHPEXE set "PHPEXE=%%P"
if not defined PHPEXE goto :needphp
"%PHPEXE%" -r "exit(PHP_VERSION_ID>=80000?0:1);" >nul 2>nul
if errorlevel 1 goto :needphp
"%PHPEXE%" -r "exit(class_exists('ZipArchive')?0:1);" >nul 2>nul
if not errorlevel 1 goto :phpgood
"%PHPEXE%" -d extension=zip -r "exit(class_exists('ZipArchive')?0:1);" >nul 2>nul
if errorlevel 1 goto :needphp
set "PHPX=-d extension=zip"
set "ZIPFLAG=1"
goto :phpgood

:needphp
if not defined TRIED (
  set "TRIED=1"
  call :warn "php" "PHP 8 with the zip extension was not found, downloading it"
  powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0app\setup.ps1" php
  if errorlevel 1 goto :setupfail
  goto :findphp
)
if "%TRIED%"=="1" (
  set "TRIED=2"
  call :warn "runtime" "PHP does not start, installing the Microsoft Visual C++ runtime, approve the Windows prompt"
  powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0app\setup.ps1" vcredist
  if errorlevel 1 goto :setupfail
  goto :findphp
)
goto :setupfail

:setupfail
echo.
call :bad "setup" "could not prepare PHP automatically"
echo.
echo   %DIM%Check the internet connection and run this file again.%RST%
echo   %DIM%Manual option: download PHP 8 (x64, Non Thread Safe) from https://windows.php.net/download%RST%
echo   %DIM%and unzip it into the app\php folder, then enable extension=zip in app\php\php.ini%RST%
echo.
pause
exit /b 1

:phpgood
call :ok "php" "ready"
call :ok "zip" "ready"

"%PHPEXE%" %PHPX% -r "exit(function_exists('proc_open')?0:1);" >nul 2>nul
if errorlevel 1 (
  set "PHPX=%PHPX% -d disable_functions="
  set "PROCFLAG=1"
)
"%PHPEXE%" %PHPX% -r "exit(function_exists('proc_open')?0:1);" >nul 2>nul
if errorlevel 1 (
  call :warn "shell" "proc_open is not available, terminal will not work"
) else (
  call :ok "shell" "ready"
)
call :savedeps
goto :afterdeps

:fastphp
set "PHPEXE="
set "PHPX="
if exist "%~dp0app\php\php.exe" set "PHPEXE=%~dp0app\php\php.exe"
if not defined PHPEXE for /f "delims=" %%P in ('where php 2^>nul') do if not defined PHPEXE set "PHPEXE=%%P"
if not defined PHPEXE (
  set "ZIPFLAG=0"
  set "PROCFLAG=0"
  set "EXTFLAG=0"
  goto :findphp
)
if "%ZIPFLAG%"=="1" set "PHPX=-d extension=zip"
if "%PROCFLAG%"=="1" set "PHPX=%PHPX% -d disable_functions="
call :ok "dependencies" "checked on first run"

:afterdeps
if not exist "logs" mkdir "logs"
call :shortcut
if /i "%~1"=="reset" del "config.txt" >nul 2>nul
if exist "config.txt" goto :haveroot

:askroot
echo.
echo   %HI%Controlled folder%RST%
echo   %DIM%Muse and the terminal can only work inside this folder.%RST%
echo   %DIM%Paste the full path and press Enter.%RST%
echo.
set "ROOT="
set /p "ROOT=  Path: "
if not defined ROOT goto :askroot
set "ROOT=!ROOT:"=!"
if "!ROOT:~-1!"=="\" if not "!ROOT:~1!"==":\" set "ROOT=!ROOT:~0,-1!"
if not exist "!ROOT!\" (
  call :bad "folder" "not found, try again"
  goto :askroot
)
for %%I in ("!ROOT!") do set "ROOT=%%~fI"
>"config.txt" echo(!ROOT!

:haveroot
set "ROOT="
set /p "ROOT="<"config.txt"
if not defined ROOT (
  del "config.txt" >nul 2>nul
  goto :askroot
)
if not exist "!ROOT!\" (
  call :bad "folder" "!ROOT! no longer exists"
  del "config.txt" >nul 2>nul
  goto :askroot
)
call :ok "folder" "!ROOT!"

if "%EXTFLAG%"=="1" goto :extdone
call :checkext
if defined FOUND (
  call :ok "muse extension" "installed"
  set "EXTFLAG=1"
  call :savedeps
  goto :extdone
)
call :warn "muse extension" "not detected"
echo   %DIM%Install it from this link, Ctrl+Click to open it:%RST%
echo.
echo   %STORE%
echo.
if exist "logs\extension.opened" goto :extdone
echo 1>"logs\extension.opened"
echo   %HI%Install the extension, then press Enter here to continue.%RST%
set "WAIT="
set /p "WAIT="
call :checkext
if defined FOUND (
  call :ok "muse extension" "installed"
  set "EXTFLAG=1"
  call :savedeps
) else (
  call :warn "muse extension" "still not detected, continuing anyway"
)
:extdone

netstat -ano | findstr /r /c:":%PORT% .*LISTENING" >nul
if not errorlevel 1 (
  call :bad "port %PORT%" "already in use, close the other Muse Agent window"
  echo.
  pause
  exit /b 1
)

set "MUSE_ROOT=!ROOT!"
set "MUSE_PORT=%PORT%"
if exist "network.on" (call :warn "network" "on, commands may download from the internet") else (call :ok "network" "off, run.bat network on to allow downloads")
call :ok "address" "http://localhost:%PORT%"
echo.
echo   %DIM%Close this window to stop the server.%RST%
echo   %DIM%To change the controlled folder run: run.bat reset%RST%
echo.

start "" /min cmd /c ""%~f0" openbrowser"
"%PHPEXE%" %PHPX% -d upload_max_filesize=1000G -d post_max_size=0 -d memory_limit=-1 -d max_execution_time=0 -d max_input_time=-1 -d max_file_uploads=1000000 -d max_input_vars=1000000 -d default_socket_timeout=-1 -d display_errors=0 -d log_errors=1 -d error_log="%~dp0app\logs\php-error.log" -d realpath_cache_size=4096k -d realpath_cache_ttl=600 -d output_buffering=0 -d zlib.output_compression=0 -d opcache.enable_cli=1 -S 127.0.0.1:%PORT% server.php 2>nul

echo.
call :warn "server" "stopped"
pause
exit /b 0

:shortcut
if exist "%~dp0Muse Agent.lnk" exit /b 0
powershell -NoProfile -ExecutionPolicy Bypass -Command "$s=(New-Object -ComObject WScript.Shell).CreateShortcut('%~dp0Muse Agent.lnk');$s.TargetPath='%~f0';$s.WorkingDirectory='%~dp0';$s.IconLocation='%~dp0app\ui\muse.ico';$s.Description='Muse Agent';$s.Save()" >nul 2>nul
exit /b 0

:getdocs
set "DOCS="
for /f "tokens=2,*" %%A in ('reg query "HKCU\Software\Microsoft\Windows\CurrentVersion\Explorer\User Shell Folders" /v Personal 2^>nul ^| findstr "REG_"') do set "DOCS=%%B"
if defined DOCS call set "DOCS=%DOCS%"
if not defined DOCS set "DOCS=%USERPROFILE%\Documents"
set "UCFG=%DOCS%\Muse AI Agent\userconfig"
set "DEPS=%UCFG%\deps.cfg"
exit /b 0

:loaddeps
set "DEP_OK="
if not exist "%DEPS%" exit /b 0
for /f "usebackq tokens=1,* delims==" %%A in ("%DEPS%") do (
  if /i "%%A"=="version" if "%%B"=="1" set "DEP_OK=1"
  if /i "%%A"=="zip" if "%%B"=="1" set "ZIPFLAG=1"
  if /i "%%A"=="proc" if "%%B"=="1" set "PROCFLAG=1"
  if /i "%%A"=="ext" if "%%B"=="1" set "EXTFLAG=1"
)
exit /b 0

:savedeps
if not exist "%UCFG%\" mkdir "%UCFG%" >nul 2>nul
(
  echo version=1
  echo zip=%ZIPFLAG%
  echo proc=%PROCFLAG%
  echo ext=%EXTFLAG%
)>"%DEPS%" 2>nul
exit /b 0

:checkext
set "FOUND="
for /d %%P in ("%LOCALAPPDATA%\Google\Chrome\User Data\*") do if exist "%%~P\Extensions\%EXT_ID%" set "FOUND=1"
for /d %%P in ("%LOCALAPPDATA%\Microsoft\Edge\User Data\*") do if exist "%%~P\Extensions\%EXT_ID%" set "FOUND=1"
exit /b 0

:netcmd
if /i "%~2"=="on" (
  >"network.on" echo on
  echo Network access for Muse commands is ON. Run "run.bat network off" to turn it off.
  exit /b 0
)
if /i "%~2"=="off" (
  del "network.on" >nul 2>nul
  echo Network access for Muse commands is OFF.
  exit /b 0
)
echo Usage: run.bat network on ^| run.bat network off
if exist "network.on" (echo Current: on) else (echo Current: off)
exit /b 0

:openbrowser
ping -n 2 127.0.0.1 >nul
if defined CHROME goto :openchrome
start "" "http://localhost:%PORT%"
exit /b 0
:openchrome
start "" "%CHROME%" "http://localhost:%PORT%"
exit /b 0

:ok
echo   %DIM%%~1%RST%  %OK%%~2%RST%
exit /b 0

:warn
echo   %DIM%%~1%RST%  %WARN%%~2%RST%
exit /b 0

:bad
echo   %DIM%%~1%RST%  %BAD%%~2%RST%
exit /b 0
