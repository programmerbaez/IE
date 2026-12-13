@echo off
setlocal DisableDelayedExpansion
where php >nul 2>&1 || (
    echo No se encuentra PHP en PATH. 1>&2
    exit /b 1
)
php "%~dp0scripts\server.php" start
exit /b %errorlevel%
