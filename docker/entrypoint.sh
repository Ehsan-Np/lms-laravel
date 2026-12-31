#!/bin/sh
set -eu
for name in APP_KEY DB_PASSWORD DB_ROOT_PASSWORD REDIS_PASSWORD; do
  file_var="${name}_FILE"
  eval "secret_file=\${$file_var:-}"
  if [ -n "$secret_file" ]; then
    if [ ! -r "$secret_file" ]; then
      echo "Required secret file is unreadable: $secret_file" >&2
      exit 78
    fi
    value=$(cat "$secret_file")
    [ -n "$value" ] || { echo "Required secret file is empty: $secret_file" >&2; exit 78; }
    export "$name=$value"
  fi
done
exec "$@"
