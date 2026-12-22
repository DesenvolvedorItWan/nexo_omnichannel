$ErrorActionPreference='Stop'
$file=Join-Path $PSScriptRoot 'backend-laravel/.env.production'
if (!(Test-Path -LiteralPath $file -PathType Leaf)) { throw 'Falta backend-laravel/.env.production. Preencha uma cópia de .env.production.example no servidor.' }
docker compose --env-file $file -f (Join-Path $PSScriptRoot 'compose.yaml') @args
exit $LASTEXITCODE
