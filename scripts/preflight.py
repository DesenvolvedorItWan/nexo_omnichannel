"""Read-only check of the effective Compose configuration for the first deployment."""
import base64
import binascii
import ipaddress
import json
from pathlib import Path
import subprocess
import sys
from urllib.parse import urlsplit

ROOT = Path(__file__).resolve().parents[1]


def check(services):
    errors = set()
    password = services["redis"]["environment"]["REDISCLI_AUTH"]
    for service in ("web", "scheduler", "horizon", "reverb"):
        env = services[service]["environment"]
        for key in ("APP_KEY", "DB_HOST", "DB_DATABASE", "DB_USERNAME", "DB_PASSWORD",
                    "REVERB_APP_ID", "REVERB_APP_KEY", "REVERB_APP_SECRET", "NEXO_TRUSTED_PROXIES"):
            if not (env.get(key) or "").strip():
                errors.add(key)
        for key, expected in {
            "APP_ENV": "production", "APP_DEBUG": "false", "DB_CONNECTION": "sqlsrv",
            "DB_ENCRYPT": "yes", "DB_TRUST_SERVER_CERTIFICATE": "false",
            "NEXO_ALLOW_DISPATCH": "false", "NEXO_ALLOW_CAMPAIGNS": "false",
            "NEXO_HSM_TEST": "false", "NEXO_HSM_ADMIN": "false",
        }.items():
            if env.get(key) != expected:
                errors.add(key)
        if not password or password != env.get("REDIS_PASSWORD"):
            errors.add("NEXO_REDIS_PASSWORD")
        try:
            key = env.get("APP_KEY") or ""
            raw = base64.b64decode(key[7:], validate=True) if key.startswith("base64:") else key.encode()
            if len(raw) != 32:
                errors.add("APP_KEY")
        except (ValueError, binascii.Error):
            errors.add("APP_KEY")
        for proxy in (env.get("NEXO_TRUSTED_PROXIES") or "").split(","):
            try:
                if ipaddress.ip_network(proxy.strip(), strict=False).prefixlen == 0:
                    errors.add("NEXO_TRUSTED_PROXIES")
            except ValueError:
                errors.add("NEXO_TRUSTED_PROXIES")
        url = env.get("APP_URL") or ""
        origin = urlsplit(url)
        if (origin.scheme != "https" or not origin.hostname or origin.hostname.endswith(".invalid")
                or origin.username is not None or url != "https://" + origin.netloc
                or url != env.get("NEXO_PUBLIC_URL")):
            errors.add("APP_URL / NEXO_PUBLIC_URL")
        allowed = (env.get("REVERB_ALLOWED_ORIGINS") or "").split(",")
        if origin.hostname not in allowed or "*" in allowed:
            errors.add("REVERB_ALLOWED_ORIGINS")
        if env.get("NEXO_WS_URL") != "wss://" + origin.netloc:
            errors.add("NEXO_WS_URL")
    for name, spec in services.items():
        for port in spec.get("ports", []):
            if name not in ("web", "reverb") or port.get("host_ip") != "127.0.0.1":
                errors.add("ports." + name)
    return sorted(errors)


def main():
    file = ROOT / "backend-laravel/.env.production"
    if not file.is_file():
        sys.exit("Falta backend-laravel/.env.production. Use o exemplo privado do servidor.")
    try:
        result = subprocess.run(
            ["docker", "compose", "--env-file", str(file), "-f", "compose.yaml", "config", "--format", "json"],
            cwd=ROOT, capture_output=True, timeout=30, check=True,
        )
        errors = check(json.loads(result.stdout)["services"])
    except (OSError, subprocess.SubprocessError, ValueError, KeyError, TypeError):
        sys.exit("Falha ao validar Compose. Verifique Docker, arquivo de ambiente e senha do Redis.")
    if errors:
        sys.exit("Corrija os campos antes de iniciar — " + ", ".join(errors))
    print("Configuração inicial válida. Conectividade e credenciais ainda exigem homologação.")


if __name__ == "__main__":
    main()
