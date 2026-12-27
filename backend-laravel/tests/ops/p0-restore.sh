#!/usr/bin/env bash
# Synthetic, local Docker only. No bind mounts or production environment files.
set -euo pipefail
endpoint="${DOCKER_HOST:-$(docker context inspect --format '{{.Endpoints.docker.Host}}')}"
[[ "$endpoint" == unix://* ]] || exit 2
lab="nexo-$(openssl rand -hex 12)"
volumes=()
cleanup() {
  docker rm -fv "$lab-sql" >/dev/null 2>&1 || true
  for vol in "${volumes[@]}"; do docker volume rm "$vol" >/dev/null; done
}
trap cleanup EXIT
for suffix in files redis backup restored recovered; do
  v="$lab-$suffix"
  docker volume create "$v" >/dev/null
  volumes+=("$v")
done
# An inert, custom hash database exercises the CLI without downloading signatures.
docker run --rm --network none --no-healthcheck nexo:p0 sh -ec '
  marker=nexo-synthetic-test-content-for-p0-2026
  printf "%s" "$marker" >/tmp/marker
  printf "%s:%s:Test.Nexo\n" "$(md5sum /tmp/marker | cut -d" " -f1)" "$(wc -c </tmp/marker)" >/tmp/lab.hdb
  printf test >/var/lib/clamav/daily.cld
  scan() { nexo-scan -d /tmp/lab.hdb --max-filesize=100M --max-scansize=200M --alert-exceeds-max=yes --no-summary -; }
  printf "nexo-clean-synthetic-attachment" | scan
  rc=0
  scan </tmp/marker || rc=$?
  test "$rc" = 1
  touch -d "5 days ago" /var/lib/clamav/daily.cld
  rc=0
  scan </tmp/marker || rc=$?
  test "$rc" = 2'
export APP_KEY="base64:$(openssl rand -base64 32)"
run_app() {
  docker run --rm --network none --no-healthcheck -u www-data \
    -v "$lab-$1:/var/www/html/storage/app/private" -e APP_KEY -e APP_ENV=testing \
    -e NEXO_ALLOW_DISPATCH=false -e NEXO_ALLOW_CAMPAIGNS=false \
    -e CACHE_STORE=array -e SESSION_DRIVER=array -e QUEUE_CONNECTION=sync \
    nexo:p0 php -r 'require "vendor/autoload.php";
      $app=require "bootstrap/app.php";
      $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
      $disk=Illuminate\Support\Facades\Storage::disk("local");
      $name="flows/synthetic/probe";
      if ($argv[1]==="write") {
          if (!$disk->put($name, Illuminate\Support\Facades\Crypt::encryptString("p0-test"))) exit(1);
      } elseif (Illuminate\Support\Facades\Crypt::decryptString($disk->get($name))!=="p0-test") exit(1);' "$2"
}
run_redis() {
  docker run --rm --network none -v "$lab-$1:/data" redis:7.4-alpine sh -ec '
    redis-server --appendonly yes --appendfsync always --daemonize yes
    for i in $(seq 1 30); do if redis-cli ping | grep -q PONG; then break; fi; sleep 1; done
    if [ "$1" = write ]; then redis-cli SET p0:barrier synthetic | grep -q OK; fi
    redis-cli GET p0:barrier | grep -qx synthetic
    redis-cli shutdown save' sh "$2"
}
# A common barrier after all producers stop. No host ports, existing instances or inherited credentials.
export MSSQL_SA_PASSWORD="$(openssl rand -hex 24)X!2a"
docker run -d --network none --name "$lab-sql" -e ACCEPT_EULA=Y -e MSSQL_PID=Developer \
  -e MSSQL_SA_PASSWORD mcr.microsoft.com/mssql/server:2022-latest >/dev/null
sql() {
  docker exec "$lab-sql" sh -ec '
    export SQLCMDPASSWORD="$MSSQL_SA_PASSWORD"
    exec /opt/mssql-tools18/bin/sqlcmd -l 3 -C -S tcp:127.0.0.1,1433 -U sa -b -Q "$1"' sh "$1"
}
for i in $(seq 1 60); do if sql "SELECT 1" >/dev/null 2>&1; then break; fi; sleep 2; done
sql "CREATE DATABASE LabOnly"
sql "CREATE TABLE LabOnly.dbo.CheckpointP0 (marker varchar(40) primary key);
     INSERT LabOnly.dbo.CheckpointP0 VALUES ('synthetic')"
run_app files write
run_app files read
run_redis redis write
docker run --rm --network none -v "$lab-files:/files:ro" -v "$lab-redis:/cache:ro" -v "$lab-backup:/backup" redis:7.4-alpine sh -ec '
  cd / && tar cf /backup/state.tar files cache && cd backup && sha256sum state.tar > state.sha'
sql "BACKUP DATABASE LabOnly TO DISK='/var/opt/mssql/data/p0.bak' WITH CHECKSUM, COPY_ONLY"
start=$(date +%s%3N)
sql "RESTORE VERIFYONLY FROM DISK='/var/opt/mssql/data/p0.bak' WITH CHECKSUM;
     RESTORE DATABASE LabRestored FROM DISK='/var/opt/mssql/data/p0.bak'
     WITH MOVE 'LabOnly' TO '/var/opt/mssql/data/LabRestored.mdf',
          MOVE 'LabOnly_log' TO '/var/opt/mssql/data/LabRestored_log.ldf';
     DBCC CHECKDB(LabRestored) WITH NO_INFOMSGS, ALL_ERRORMSGS"
sql "IF NOT EXISTS (SELECT 1 FROM LabRestored.dbo.CheckpointP0 WHERE marker='synthetic')
         THROW 51001, 'Recovery marker missing', 1"
docker run --rm --network none -v "$lab-restored:/files" -v "$lab-recovered:/cache" -v "$lab-backup:/backup:ro" redis:7.4-alpine sh -ec '
  cd /backup && sha256sum -c state.sha && cd / && tar xpf /backup/state.tar'
run_redis recovered read
run_app restored read
echo "SQL + Redis AOF + encrypted file restored in $(($(date +%s%3N)-start)) ms (quiescent synthetic checkpoint, no traffic or worker restart)"
