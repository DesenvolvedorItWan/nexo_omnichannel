param([int]$Port=8184, [string]$Php=$env:PHP_BINARY, [switch]$Redis)
$ErrorActionPreference='Stop'
Set-Location $PSScriptRoot
if (!$Php) {
    $Php=(Get-Item "$env:LOCALAPPDATA\Microsoft\WinGet\Packages\PHP.PHP.8.4*\php.exe" -ErrorAction SilentlyContinue | Select-Object -First 1).FullName
    if (!$Php) { $Php=(Get-Command php).Source }
}
if (!(Test-Path -LiteralPath 'public/nexo-ui/index.html')) {throw 'Gere a interface com npm run build na raiz.'}
$dir=Join-Path $env:LOCALAPPDATA 'ITWAN\Nexo\php84'
$driver=Join-Path $dir 'php_pdo_sqlsrv_84_ts_x64.dll'
if ((Test-Path -LiteralPath "$dir\php.ini") -and (Test-Path -LiteralPath $driver) -and !$env:PHPRC) {
    $env:PHPRC=$dir
}
& $Php -r 'exit(PHP_VERSION_ID>=80400 && extension_loaded(''sodium'') && extension_loaded(''pdo_sqlsrv'') ? 0 : 1);'
if ($LASTEXITCODE) {throw 'Configure o PHP 8.4 com sodium e PDO SQLSRV.'}
if (!$Redis) {
    $env:CACHE_STORE='database'
    $env:QUEUE_CONNECTION='database'
    $env:SESSION_DRIVER='database'
}
$env:NEXO_ALLOW_DISPATCH='false'
$env:NEXO_ALLOW_CAMPAIGNS='false'
if ((Select-String -LiteralPath '.env' -Pattern '^NEXO_REALTIME=true$' -Quiet) -and !(Get-NetTCPConnection -State Listen -LocalPort 8185 -ErrorAction SilentlyContinue)) {
    $reverb=Start-Process -FilePath $Php -ArgumentList @('artisan','reverb:start','--host=127.0.0.1','--port=8185') -WorkingDirectory $PSScriptRoot -PassThru -WindowStyle Hidden
}
$env:APP_DEBUG='false'
$env:APP_URL="http://127.0.0.1:$Port"
Write-Host "NEXO local em $env:APP_URL. Envio externo desabilitado."
Set-Location (Join-Path $PSScriptRoot 'public')
try {
    $mediaWorker=Start-Process -FilePath $Php -ArgumentList @('artisan','queue:work','--queue=media','--tries=1','--timeout=45','--sleep=2') -WorkingDirectory $PSScriptRoot -PassThru -WindowStyle Hidden
    & $Php -d upload_max_filesize=100M -d post_max_size=102M -S "127.0.0.1:$Port" ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
} finally {
    if ($mediaWorker -and !$mediaWorker.HasExited) { Stop-Process -InputObject $mediaWorker }
    if ($reverb -and !$reverb.HasExited) { Stop-Process -InputObject $reverb }
}
