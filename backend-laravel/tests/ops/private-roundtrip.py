"""Synthetic flow files only. Run from the project with Python and PHP CLI."""
import base64
import os
from pathlib import Path
import secrets
import shutil
import subprocess
import tempfile
import time

BACKEND = Path(__file__).resolve().parents[2]
PROBE = r"""
use App\Services\Flows\Advanced;
use App\Services\Nexo;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->loadEnvironmentFrom('.p25-no-env');
if ($app->configurationIsCached()) exit(10);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (!$app->environment('testing') || config('nexo.dispatch') || config('nexo.campaigns')) exit(11);
Http::preventStrayRequests();
config(['database.connections'=>[], 'filesystems.disks.local.root'=>$argv[2]]);
$disk = Storage::disk('local');
$bytes = str_repeat('isolated NEXO attachment',4096);
$key = hash('sha256',$bytes);
$alpha = Advanced::path(new Nexo('alpha'),$key);
$beta = Advanced::path(new Nexo('beta'),$key);
if ($disk->exists($beta)) exit(12);
if ($argv[1]==='write') {
    if ($disk->exists($alpha) || !$disk->put($alpha,Crypt::encryptString($bytes))) exit(13);
} else {
    $cipher = $disk->get($alpha);
    if (!$cipher || str_contains($cipher,'isolated NEXO attachment')) exit(14);
    try {
        $plain = Crypt::decryptString($cipher);
    } catch (Illuminate\Contracts\Encryption\DecryptException $e) {
        exit($argv[1]==='reject' ? 0 : 15);
    }
    if ($argv[1]==='reject' || hash('sha256',$plain)!==$key) exit(16);
}
"""

def key():
    return "base64:" + base64.b64encode(secrets.token_bytes(32)).decode()

def probe(action, root, secret):
    env = dict(os.environ, APP_ENV="testing", APP_KEY=secret, APP_PREVIOUS_KEYS="",
               NEXO_ALLOW_CAMPAIGNS="false", NEXO_ALLOW_DISPATCH="false",
               LOG_CHANNEL="null", SESSION_DRIVER="array", QUEUE_CONNECTION="sync",
               CACHE_STORE="array", BROADCAST_CONNECTION="null")
    subprocess.run(["php", "-r", PROBE, action, str(root)], cwd=BACKEND,
                   env=env, check=True, timeout=60)

with tempfile.TemporaryDirectory(prefix="nexo-private-") as tmp:
    base = Path(tmp)
    private, snapshot, restored = [base / p for p in ("private", "snapshot", "restored")]
    secret = key()
    probe("write", private, secret)
    probe("read", private, secret)
    shutil.copytree(private, snapshot)
    start = time.monotonic()
    shutil.copytree(snapshot, restored)
    probe("read", restored, secret)
    elapsed = (time.monotonic() - start)*1000
    probe("reject", restored, key())
    print(f"PASS private flow file: separate processes, scope, hash, wrong key, restore+read {elapsed:.0f} ms")
