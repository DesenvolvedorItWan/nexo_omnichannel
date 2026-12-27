#!/usr/bin/env bash
# Only freshclam needs egress. No application config, customer data or provider tokens.
set -euo pipefail
unset DOCKER_CONTEXT
export DOCKER_HOST=unix:///var/run/docker.sock
volume=nexo-signatures-$(openssl rand -hex 8)
docker volume create "$volume" >/dev/null
trap 'docker volume rm "$volume" >/dev/null' EXIT
docker run --rm --no-healthcheck -v "$volume:/var/lib/clamav" nexo:p0 freshclam --stdout
docker run --rm --no-healthcheck --network none -u www-data -v "$volume:/var/lib/clamav:ro" nexo:p0 sh -ec '
  clamscan --version
  printf "nexo-clean-synthetic-attachment" | nexo-scan --max-filesize=100M --max-scansize=200M --alert-exceeds-max=yes --no-summary -
'
