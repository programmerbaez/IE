@echo off
setlocal DisableDelayedExpansion
where php.exe >nul 2>&1 || (
    echo Instala PHP 8.3 CLI y agrega php.exe al PATH. 1>&2
    exit /b 1
)
php.exe "%~dp0scripts\setup.php" install %*
exit /b %errorlevel%
