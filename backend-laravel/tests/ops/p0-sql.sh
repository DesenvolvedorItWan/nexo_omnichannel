#!/usr/bin/env bash
# Share only the loopback of an offline disposable SQL Developer container.
set -euo pipefail
cd "$(dirname "$0")"
unset DOCKER_CONTEXT
export DOCKER_HOST=unix:///var/run/docker.sock
sql=nexo-sql-$(openssl rand -hex 10)
export MSSQL_SA_PASSWORD="$(openssl rand -hex 24)X!2a" APP_KEY="base64:$(openssl rand -base64 32)"
trap 'docker rm -fv "$sql" >/dev/null' EXIT
docker run -d --network none --name "$sql" -e ACCEPT_EULA=Y -e MSSQL_PID=Developer \
  -e MSSQL_MEMORY_LIMIT_MB=1536 -e MSSQL_SA_PASSWORD mcr.microsoft.com/mssql/server:2022-latest >/dev/null
for i in {1..75}; do
  if docker exec "$sql" sh -ec 'export SQLCMDPASSWORD="$MSSQL_SA_PASSWORD"; /opt/mssql-tools18/bin/sqlcmd -l 3 -C -S tcp:127.0.0.1,1433 -U sa -b -Q "SELECT 1"' >/dev/null 2>&1; then break; fi
  [[ $i != 75 ]] || exit 2
  sleep 2
done
for scenario in "$@"; do
  warm=0
  case "$scenario" in
    panel-warm) scenario=panel; warm=1 ;;
    panel|deadlock|backup|webhook) ;;
    *) exit 2 ;;
  esac
  docker run --rm --network "container:$sql" --no-healthcheck -e APP_ENV=testing -e APP_KEY \
    -e P25_LAB=synthetic -e P25_COMMIT="$(git rev-parse HEAD)" -e P25_AGENTS=20 -e P25_HISTORY=1 -e P25_WARM="$warm" \
    -e NEXO_ALLOW_DISPATCH=false -e NEXO_ALLOW_CAMPAIGNS=false -e MSSQL_SA_PASSWORD \
    --mount "type=bind,src=$PWD/../Fixtures/Channels/whatsapp.json,dst=/var/www/html/tests/Fixtures/Channels/whatsapp.json,readonly" \
    -v "$PWD:/var/www/html/tests/ops:ro" nexo:p0 php tests/ops/p25.php "$scenario"
done
