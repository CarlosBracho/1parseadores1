@echo off
chcp 65001 >nul
cd /d "%~dp0"
echo Sella 2027 - login local y scraper
echo.
set "NODE=%ProgramFiles%\nodejs\node.exe"
if not exist "%NODE%" set "NODE=node"
"%NODE%" sella_local_login.js %*
echo.
pause
