#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
lab=$(mktemp -d)
trap 'rm -f "$lab/compose.yaml" "$lab/scripts/preflight.py" "$lab/backend-laravel/.env.production"; rmdir "$lab/scripts" "$lab/backend-laravel" "$lab"' EXIT
mkdir "$lab/scripts" "$lab/backend-laravel"
cp scripts/preflight.py "$lab/scripts/"
cp compose.yaml "$lab/"
unset NEXO_REDIS_PASSWORD
file="$lab/backend-laravel/.env.production"
check() { python3 "$lab/scripts/preflight.py"; }
if check 2>/dev/null; then exit 1; fi
sed -e 's/nexo.example.invalid/nexo.example.org/g' \
    -e "s|^APP_KEY=.*|APP_KEY=base64:$(openssl rand -base64 32)|" \
    -e 's/^NEXO_TRUSTED_PROXIES=.*/NEXO_TRUSTED_PROXIES=172.20.0.1/' \
    -e 's/^DB_HOST=.*/DB_HOST=sql.invalid/' \
    -e 's/^DB_DATABASE=.*/DB_DATABASE=lab/' \
    -e 's/^DB_USERNAME=.*/DB_USERNAME=lab/' \
    -e 's/^DB_PASSWORD=.*/DB_PASSWORD=synthetic/' \
    -e 's/^NEXO_REDIS_PASSWORD=.*/NEXO_REDIS_PASSWORD=synthetic/' \
    -e 's/^REVERB_APP_KEY=.*/REVERB_APP_KEY=synthetic/' \
    -e 's/^REVERB_APP_SECRET=.*/REVERB_APP_SECRET=synthetic/' \
    backend-laravel/.env.production.example > "$file"
check
sed -i 's/^NEXO_ALLOW_DISPATCH=false/NEXO_ALLOW_DISPATCH=true/;s/^DB_PASSWORD=.*/DB_PASSWORD=/;s|^NEXO_TRUSTED_PROXIES=.*|NEXO_TRUSTED_PROXIES=0.0.0.0/0|' "$file"
if error=$(check 2>&1); then exit 1; fi
for key in DB_PASSWORD NEXO_ALLOW_DISPATCH NEXO_TRUSTED_PROXIES; do
  grep -q "$key" <<< "$error"
done
[[ "$error" != *synthetic* ]]
echo "Preflight OK"
