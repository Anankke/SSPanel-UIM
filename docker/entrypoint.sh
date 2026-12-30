#!/bin/sh
set -eu

if [ -z "${SERVER_NAME:-}" ] && [ -n "${SSPANEL_BASE_URL:-}" ]; then
    SERVER_NAME=${SSPANEL_BASE_URL#*://}
    SERVER_NAME=${SERVER_NAME%%/*}
    export SERVER_NAME
fi

php /app/docker/bootstrap.php

exec "$@"
