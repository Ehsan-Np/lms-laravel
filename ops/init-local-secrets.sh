#!/usr/bin/env sh
set -eu
umask 077
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"
mkdir -p secrets
chmod 700 secrets
for item in app_key db_password db_root_password redis_password; do
  if [ -e "secrets/$item" ]; then
    echo "Refusing to overwrite existing secrets/$item" >&2
    exit 1
  fi
done
printf 'base64:%s' "$(openssl rand -base64 32 | tr -d '\n')" > secrets/app_key
openssl rand -hex 32 > secrets/db_password
openssl rand -hex 40 > secrets/db_root_password
openssl rand -hex 32 > secrets/redis_password
chmod 600 secrets/*
cat <<'EOF'
Generated local-development secrets in ./secrets (mode 0600). These are not production secrets.
Keep the files backed up separately; replacing APP_KEY makes encrypted credentials/data unreadable.
EOF
