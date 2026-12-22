"""Run from backend-laravel with PHP 8.4 and websockets installed."""
import json
import os
import secrets
import socket
import subprocess
import time
from websockets.sync.client import connect

with socket.socket() as sock:
    sock.bind(('127.0.0.1', 0))
    port = sock.getsockname()[1]
key = secrets.token_hex(12)
env = dict(os.environ, APP_ENV='testing', CACHE_STORE='array', QUEUE_CONNECTION='sync',
           NEXO_ALLOW_DISPATCH='false', NEXO_ALLOW_CAMPAIGNS='false',
           REVERB_SCALING_ENABLED='false', REVERB_APP_ID='lab', REVERB_APP_KEY=key,
           REVERB_APP_SECRET=secrets.token_hex(32), REVERB_ALLOWED_ORIGINS='lab.invalid')
server = subprocess.Popen(['php','artisan','reverb:start','--host=127.0.0.1',f'--port={port}'],env=env)
try:
    for _ in range(40):
        if server.poll() is not None:
            raise RuntimeError('Reverb failed to start')
        try:
            ws=connect(f'ws://127.0.0.1:{port}/app/{key}?protocol=7',origin='https://lab.invalid',open_timeout=3,proxy=None)
            break
        except OSError:
            time.sleep(.15)
    else:
        raise RuntimeError('Reverb unavailable')
    with ws:
        assert json.loads(ws.recv(timeout=4))['event']=='pusher:connection_established'
        ws.send(json.dumps({'event':'pusher:ping','data':{}}))
        assert json.loads(ws.recv(timeout=4))['event']=='pusher:pong'
        print('Reverb handshake + ping/pong OK')
finally:
    server.terminate()
    server.wait(timeout=10)
