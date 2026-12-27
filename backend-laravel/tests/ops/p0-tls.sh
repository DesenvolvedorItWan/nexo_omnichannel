#!/usr/bin/env bash
# Synthetic TLS boundary and WSS test. No published ports or external providers.
set -euo pipefail
unset DOCKER_CONTEXT
export DOCKER_HOST=unix:///var/run/docker.sock
docker image inspect nexo:p0 >/dev/null
docker build -q -t nexo:wss-client - <<'EOF'
FROM python:3.12-alpine
RUN pip install --no-cache-dir websockets==15.0.1
EOF
id=nexo-$(openssl rand -hex 8)
dir=$(mktemp -d)
cleanup(){
  docker rm -fv "$id-edge" "$id-app" "$id-ws" >/dev/null 2>&1 || true
  docker network rm "$id" >/dev/null || true
  python3 -c 'import shutil,sys; shutil.rmtree(sys.argv[1])' "$dir"
}
trap cleanup EXIT
openssl req -x509 -nodes -newkey rsa:2048 -days 1 -subj /CN=lab.invalid \
  -addext 'subjectAltName=DNS:lab.invalid' -keyout "$dir/tls.key" -out "$dir/tls.crt" 2>/dev/null
cat > "$dir/default.conf" <<'EOF'
server {
 resolver 127.0.0.11 valid=2s;
 listen 443 ssl;
 ssl_certificate /cert/tls.crt;
 ssl_certificate_key /cert/tls.key;
 access_log off;
 location /app/ {
  set $reverb ws:8080;
  proxy_pass http://$reverb;
  proxy_http_version 1.1;
  proxy_set_header Upgrade $http_upgrade;
  proxy_set_header Connection "Upgrade";
  proxy_set_header Host lab.invalid;
 }
 location / {
  set $web app:80;
  proxy_pass http://$web;
  proxy_set_header Host lab.invalid;
  proxy_set_header X-Forwarded-Proto https;
  proxy_set_header X-Forwarded-For $remote_addr;
 }
}
EOF
docker network create --internal "$id" >/dev/null
docker create --network "$id" --name "$id-edge" --network-alias lab.invalid \
 -v "$dir:/cert:ro" -v "$dir/default.conf:/etc/nginx/conf.d/default.conf:ro" nginx:alpine >/dev/null
# Reserve the proxy IP before booting Laravel. Resolve upstreams at request time.
docker start "$id-edge" >/dev/null
ip=$(docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' "$id-edge")
export APP_KEY="base64:$(openssl rand -base64 32)" REVERB_APP_SECRET="$(openssl rand -hex 32)"
run(){
 local role=$1
 shift
 docker run -d --network "$id" --name "$id-$role" --network-alias "$role" --no-healthcheck \
  -e APP_KEY -e APP_ENV=production -e APP_URL=https://lab.invalid -e "NEXO_TRUSTED_PROXIES=$ip" \
  -e CACHE_STORE=array -e SESSION_DRIVER=array -e QUEUE_CONNECTION=sync -e LOG_CHANNEL=null \
  -e NEXO_ALLOW_DISPATCH=false -e NEXO_ALLOW_CAMPAIGNS=false -e REVERB_APP_SECRET \
  -e REVERB_APP_ID=lab -e REVERB_APP_KEY=synthetic -e REVERB_ALLOWED_ORIGINS=lab.invalid \
  nexo:p0 "$@" >/dev/null
}
run ws php artisan reverb:start --host=0.0.0.0 --port=8080
run app
sleep 2
docker run --rm -i --network "$id" -v "$dir/tls.crt:/ca.crt:ro" nexo:wss-client python - <<'PY'
import ssl, json, http.client
from websockets.sync.client import connect
from websockets.exceptions import InvalidStatus, ConnectionClosed
ctx = ssl.create_default_context(cafile='/ca.crt')
s = http.client.HTTPSConnection('lab.invalid', context=ctx, timeout=8)
s.request('GET','/')
r = s.getresponse()
assert r.status == 200 and r.getheader('Strict-Transport-Security'), r.status
r.read()
s.request('GET','/up')
assert s.getresponse().status == 404
direct = http.client.HTTPConnection('app', timeout=5)
direct.request('GET','/',headers={'Host':'lab.invalid','X-Forwarded-Proto':'https'})
assert direct.getresponse().status == 403
print('TLS + HSTS, public health hidden, spoof blocked')
def ws(origin):
    return connect('wss://lab.invalid/app/synthetic?protocol=7', origin=origin, ssl=ctx, proxy=None, open_timeout=5)
with ws('https://lab.invalid') as sock:
    assert json.loads(sock.recv(timeout=5))['event']=='pusher:connection_established'
    sock.send('{"event":"pusher:ping","data":{}}')
    assert json.loads(sock.recv(timeout=5))['event']=='pusher:pong'
try:
    with ws('https://other.invalid') as sock:
        assert json.loads(sock.recv(timeout=5))['event']=='pusher:error'
except InvalidStatus as e:
    assert e.response.status_code == 403
except ConnectionClosed:
    pass
print('Reverb WSS ping/pong, foreign origin denied')
PY
