$ErrorActionPreference = 'Stop'
if (-not (Get-Command php.exe -ErrorAction SilentlyContinue)) {
    throw 'Instala PHP 8.3 CLI y agrega php.exe al PATH.'
}
& php.exe (Join-Path $PSScriptRoot 'scripts\setup.php') install @args
exit $LASTEXITCODE
