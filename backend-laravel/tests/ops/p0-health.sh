#!/usr/bin/env bash
# Independent local observer. No tests here need a customer, a SQL dataset or an exit route.
set -euo pipefail
unset DOCKER_CONTEXT
export DOCKER_HOST=unix:///var/run/docker.sock
id=nexo-$(openssl rand -hex 10)
export APP_KEY="base64:$(openssl rand -base64 32)"
cleanup(){
  docker rm -fv "$id-worker" "$id-clock" "$id-redis" >/dev/null 2>&1 || true
  docker network rm "$id" >/dev/null
}
trap cleanup EXIT
docker network create --internal "$id" >/dev/null
docker run -d --network "$id" --name "$id-redis" --network-alias redis redis:7.4-alpine >/dev/null
run(){
  local role=$1
  shift
  docker run --network "$id" --name "$id-$role" --no-healthcheck -u www-data \
    -e APP_ENV=testing -e APP_KEY -e REDIS_HOST=redis -e REDIS_CLIENT=predis -e LOG_CHANNEL=null \
    -e CACHE_STORE=redis -e QUEUE_CONNECTION=redis -e SESSION_DRIVER=array \
    -e NEXO_ALLOW_DISPATCH=false -e NEXO_ALLOW_CAMPAIGNS=false -d nexo:p0 "$@" >/dev/null
}
run worker php artisan horizon
run clock sh -ec 'php artisan schedule:test --name=nexo:heartbeat --no-interaction && exec sleep 300'
probe(){
  case "$1" in
    worker) timeout 8 docker exec "$id-worker" php artisan horizon:status >/dev/null 2>&1 ;;
    redis) timeout 8 docker exec "$id-redis" redis-cli ping 2>/dev/null | grep -qx PONG ;;
    clock) docker exec "$id-clock" php -r 'exit(@filemtime("storage/framework/scheduler.beat") > time()-150 ? 0 : 1);' ;;
  esac
}
wait_ok(){
  for i in {1..25};do if probe "$1";then echo "OK $1";return;fi;sleep 1;done
  echo "FAIL $1"
  exit 1
}
alarm(){
  if probe "$1";then echo "missed outage $1";exit 1;fi
  echo "ALERT $1"
}
wait_ok redis
wait_ok worker
wait_ok clock
docker exec "$id-clock" touch -d '200 seconds ago' storage/framework/scheduler.beat
alarm clock
docker exec "$id-clock" php artisan schedule:test --name=nexo:heartbeat --no-interaction >/dev/null
wait_ok clock
docker stop -t 15 "$id-worker" >/dev/null
alarm worker
docker stop "$id-redis" >/dev/null
alarm redis
docker start "$id-redis" >/dev/null
wait_ok redis
docker start "$id-worker" >/dev/null
wait_ok worker
