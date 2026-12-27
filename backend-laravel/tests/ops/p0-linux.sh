#!/usr/bin/env bash
# Run from an isolated Linux checkout, never from the production Compose stack.
set -euo pipefail
cd "$(dirname "$0")/../../.."
unset DOCKER_CONTEXT
export DOCKER_HOST=unix:///var/run/docker.sock
[[ -S /var/run/docker.sock && ! -e .env && ! -e backend-laravel/.env ]] || exit 2
export NEXO_ALLOW_DISPATCH=false NEXO_ALLOW_CAMPAIGNS=false
umask 077
out=$(mktemp -d "$HOME/nexo-results.XXXXXXXX")
echo "$out"
git rev-parse HEAD > "$out/revision"
docker build -t nexo:p0 . >"$out/build.log" 2>&1
for image in redis:7.4-alpine mcr.microsoft.com/mssql/server:2022-latest nginx:alpine; do
  docker image inspect "$image" >/dev/null 2>&1 || docker pull "$image"
done
docker image inspect --format '{{.Id}}' nexo:p0 redis:7.4-alpine mcr.microsoft.com/mssql/server:2022-latest nginx:alpine > "$out/images"
cd backend-laravel
rc=0
for task in tls health restore 100 500 1400 kill deploy deadlock webhook panel panel-warm backup; do
  if (( $# )) && [[ " $* " != *" $task "* ]]; then continue; fi
  echo "$task" >> "$out/selected"
  if [[ "$task" == tls || "$task" == health || "$task" == restore ]]; then
    cmd=(bash "tests/ops/p0-$task.sh")
  elif [[ "$task" =~ ^(deadlock|webhook|panel|panel-warm|backup)$ ]]; then
    cmd=(bash tests/ops/p0-sql.sh "$task")
  else
    cmd=(python3 -c 'import json,runpy,sys
row=runpy.run_path("tests/ops/p25-run.py")["run"](sys.argv[1])
print(json.dumps(row))
sys.exit(int(row["status"]!="PASS" or row.get("cleanup") is False))' "$task")
  fi
  if "${cmd[@]}" >"$out/$task.log" 2>&1; then
    echo "$task PASS" | tee -a "$out/status"
  else
    echo "$task FAIL or BLOCKED" | tee -a "$out/status"
    rc=1
  fi
done
test -s "$out/selected"
exit "$rc"
