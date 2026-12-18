# NEXO

Atendimento da ITWAN com React 19 e TypeScript em `src/`, Laravel 13 e PHP 8.4 em `backend-laravel/`. O Laravel serve a interface e a API no mesmo domínio. SQL Server armazena os dados. Redis, Horizon e Reverb suportam filas, sessão, cache e eventos em produção.

## Instalação local

Use Node.js 24 com npm, Composer 2, PHP 8.4 com PDO SQLSRV, ODBC Microsoft, mbstring, fileinfo, curl, openssl, sodium, XML e ZIP. Horizon exige PCNTL e POSIX no Linux. O build grava em `backend-laravel/public/nexo-ui/`. Execute na raiz antes de rodar o PHPUnit, que verifica a página inicial.

```sh
npm ci
npm run typecheck
npm run build
cd backend-laravel
composer validate --strict
composer install
```

No Windows nativo, substitua apenas o último comando por `composer install --ignore-platform-req=ext-pcntl --ignore-platform-req=ext-posix`. Use PHP 8.4 no PATH. O Composer cria os diretórios privados de execução. O servidor Node não é necessário.

Para iniciar uma instalação nova, crie `backend-laravel/.env` a partir de `.env.example` da mesma pasta. Configure o acesso ao banco dedicado, APP_URL e Redis. Em desenvolvimento sem Redis, use database para SESSION_DRIVER, CACHE_STORE e QUEUE_CONNECTION. Mantenha os envios externos desligados. Para bases existentes, preserve APP_KEY e faça backup antes de migrar. Execute na pasta Laravel.

```sh
# Apenas em instalação nova sem chave
php artisan key:generate
php artisan migrate
php artisan nexo:channels-backfill
php artisan serve --host=127.0.0.1 --port=8184
```

Verifique [a aplicação](http://127.0.0.1:8184/) e [a saúde do Laravel](http://127.0.0.1:8184/up). Uma base vazia exige provisionamento de usuários e empresas. Não há login ou senha padrão neste repositório.

## Validação

Em `backend-laravel/`, use um SQL Server de desenvolvimento com permissão para criar tabelas no tempdb. Defina DB_HOST, DB_PORT, DB_USERNAME, DB_PASSWORD e, conforme o certificado, DB_TRUST_SERVER_CERTIFICATE no ambiente de testes. Não use produção. Para autenticação integrada do Windows na instância local, estas variáveis valem apenas no terminal atual.

```powershell
$env:DB_HOST = 'localhost'
$env:DB_PORT = 'null'
$env:DB_USERNAME = 'null'
$env:DB_TRUST_SERVER_CERTIFICATE = 'true'
```

```sh
php vendor/bin/pint --test
php vendor/bin/phpunit
```

O PHPUnit usa tempdb, prefixo aleatório e rollback por teste. O CI transfere o build do job Node para o job PHP e inicia SQL Server 2022 temporário com senha gerada por execução. O workflow Docker verifica a imagem, a inicialização, a página inicial e um arquivo JavaScript compilado. Para construir localmente, execute `docker build -t nexo-local .` na raiz.

## Operação

- [Homologação](HOMOLOGACAO.md)
- [Ambientes, Compose e migração](backend-laravel/MIGRACAO.md)
- [Canais e credenciais](backend-laravel/CANAIS.md)

O arquivo `.env.example` da raiz atende ao Compose. As variáveis do aplicativo ficam no exemplo de `backend-laravel/`. Não versione variantes locais desses arquivos.
