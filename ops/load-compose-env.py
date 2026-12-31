#!/usr/bin/env python3
"""Expose only validated, non-secret deployment settings from resolved Compose config."""
import json
import shlex
import subprocess
import sys
from pathlib import Path

root = Path(sys.argv[1]).resolve()
manifest = Path(sys.argv[2]).resolve() if len(sys.argv) > 2 else None
command = [
    "docker", "compose", "--env-file", str(root / ".env"),
    "-f", str(root / "docker-compose.yml"),
    "-f", str(root / "docker-compose.production.yml"),
]
if manifest is not None:
    command += ["--env-file", str(manifest)]
command += ["config", "--format", "json"]
result = subprocess.run(command, cwd=root, check=True, text=True, capture_output=True)
config = json.loads(result.stdout)
environment = config.get("services", {}).get("app", {}).get("environment", {}) or {}
secrets = config.get("secrets", {}) or {}
values = {
    "APP_URL": environment.get("APP_URL"),
    "APP_DOMAIN": config.get("services", {}).get("proxy", {}).get("environment", {}).get("APP_DOMAIN"),
    "APP_DEBUG": str(environment.get("APP_DEBUG", "")).lower(),
    "SESSION_SECURE_COOKIE": str(environment.get("SESSION_SECURE_COOKIE", "")).lower(),
    "APP_KEY_FILE": (secrets.get("app_key", {}) or {}).get("file"),
}
for key, value in values.items():
    if value is not None:
        print(f"export {key}={shlex.quote(str(value))}")
