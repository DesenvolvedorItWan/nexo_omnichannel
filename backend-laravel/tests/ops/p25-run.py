"""Synthetic only. Each campaign scenario gets an internal network and new containers."""
import datetime
import json
import os
from pathlib import Path
import platform
import secrets
import shutil
import subprocess
import sys
import uuid
import tempfile

OPS = Path(__file__).resolve().parent
BACKEND = OPS.parents[1]
os.chdir(BACKEND)
CASES = ["100", "500", "1400", "kill", "deploy", "deadlock", "webhook", "panel", "backup"]
COMMIT = subprocess.check_output(["git", "rev-parse", "HEAD"], text=True).strip()


def run(case):
    command = "python tests/ops/p25-run.py " + case
    report = dict(scenario=case, utc=datetime.datetime.now(datetime.timezone.utc).isoformat(),
                  owner="Codex", command=command, commit=COMMIT, os=platform.system(), status="BLOQUEADO")
    env = dict(os.environ, P25_COMMIT=COMMIT, P25_CASE=case, P25_LAB="synthetic",
               APP_ENV="testing", APP_KEY=secrets.token_hex(16), NEXO_ALLOW_DISPATCH="false",
               NEXO_ALLOW_CAMPAIGNS="false", LOG_CHANNEL="null")
    lease = None
    clean = []
    try:
        if case in CASES[5:]:
            if os.name != "nt" or not shutil.which("php"):
                return dict(report, reason="Requires Windows PHP 8.4 and local SQL Server Developer/Express")
            # Avoid overlapping local labs after a suspended session. The OS releases
            # the lock if this process exits, even without a clean shutdown.
            import msvcrt
            lease = open(Path(tempfile.gettempdir()) / "nexo-p25-lab.lock", "a+b")
            lease.seek(0)
            try:
                msvcrt.locking(lease.fileno(), msvcrt.LK_NBLCK, 1)
            except OSError:
                return dict(report, reason="Local P25 lab already in use")
            cmd = ["php", "tests/ops/p25.php", case]
        else:
            if not shutil.which("docker"):
                return dict(report, reason="Docker CLI unavailable. No isolated Redis/Horizon execution")
            def docker(*args):
                subprocess.run(["docker", *args], env=env, check=True, stdout=subprocess.DEVNULL,
                               stderr=subprocess.DEVNULL, timeout=600)
            endpoint = os.environ.get("DOCKER_HOST") or subprocess.check_output(
                ["docker","context","inspect","--format","{{.Endpoints.docker.Host}}"], text=True).strip()
            if not endpoint.startswith(("unix://","npipe://")):
                return dict(report, reason="Local Docker engine required")
            docker("info")
            uid = "p25-" + uuid.uuid4().hex[:12]
            image = uid + ":lab"
            docker("build", "-q", "-t", image, "..")
            clean.append(["image", "rm", image])
            docker("network", "create", "--internal", uid)
            clean.append(["network","rm",uid])
            env["MSSQL_SA_PASSWORD"] = env["DB_PASSWORD"] = secrets.token_hex(20) + "X!9a"
            for name, args in [
                ("p25redis", ["redis:7.4-alpine", "redis-server", "--save", "", "--appendonly", "no"]),
                ("p25sql", ["-e","MSSQL_SA_PASSWORD","-e","ACCEPT_EULA=Y","-e","MSSQL_PID=Developer",
                            "mcr.microsoft.com/mssql/server:2022-latest"])]:
                docker("run","--rm","-d","--name",uid+name,"--network",uid,"--network-alias",name,*args)
                clean.append(["rm","-fv",uid+name])
            cmd = ["docker","run","--rm","--name",uid+"app","--network",uid,"--no-healthcheck",
                   "--mount",f"type=bind,src={OPS},dst=/var/www/html/tests/ops,readonly",
                   "--mount",f"type=bind,src={OPS/'p25-artisan.php'},dst=/var/www/html/artisan,readonly"]
            for var in ["APP_ENV","APP_KEY","P25_LAB","P25_COMMIT","P25_CASE","DB_PASSWORD",
                        "NEXO_ALLOW_DISPATCH","NEXO_ALLOW_CAMPAIGNS","DB_CONNECTION=sqlsrv",
                        "DB_HOST=p25sql","DB_DATABASE=NexoP25","DB_USERNAME=sa","DB_TRUST_SERVER_CERTIFICATE=true",
                        "REDIS_HOST=p25redis","REDIS_CLIENT=predis","CACHE_STORE=redis","QUEUE_CONNECTION=redis",
                        "SESSION_DRIVER=array","LOG_CHANNEL=null","BROADCAST_CONNECTION=null"]:
                cmd.extend(["-e",var])
            cmd.extend([image,"php","-d","memory_limit=512M","tests/ops/horizon-smoke.php","p25"])
            clean.append(["rm","-fv",uid+"app"])
        report["status"] = "FAIL"
        proc = subprocess.run(cmd, capture_output=True, text=True, env=env, timeout=1800)
        result = json.loads(proc.stdout.strip().splitlines()[-1])
        if str(result["scenario"]) != case or result["commit"] != COMMIT:
            raise ValueError("Unexpected evidence")
        report.update(result, command=command)
        if proc.returncode and report["status"] == "PASS":
            report["status"] = "FAIL"
    except (OSError, subprocess.SubprocessError, ValueError, KeyError, IndexError) as err:
        report["reason"] = type(err).__name__
    finally:
        if lease is not None:
            lease.close()
        for action in reversed(clean):
            try:
                docker(*action)
            except (OSError, subprocess.SubprocessError):
                if action[0] != "rm" or not action[-1].endswith("app"):
                    report["cleanup"] = False
                    report["status"] = "FAIL"
    return report


if __name__ == "__main__":
    selected = sys.argv[1:] or CASES
    if set(selected)-set(CASES):
        raise SystemExit("Cases: "+" ".join(CASES))
    rows = []
    for name in selected:
        row = run(name)
        rows.append(row)
        print(json.dumps(row, ensure_ascii=True), flush=True)
    complete = set(selected) == set(CASES) and all(row["status"] == "PASS" for row in rows)
    print(json.dumps(dict(decision="REVIEW" if complete else "NO-GO", complete=complete)))
    sys.exit(0 if complete else 1)
