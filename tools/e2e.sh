#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/.."

PORT="${MOCK_PORT:-8099}"
BASE="http://127.0.0.1:${PORT}"

php -S "127.0.0.1:${PORT}" tools/mock-lastochka.php >var/mock-lastochka.log 2>&1 &
PID=$!

cleanup() {
  kill "${PID}" 2>/dev/null || true
}
trap cleanup EXIT

for _ in $(seq 1 30); do
  if curl -sf "${BASE}/health" >/dev/null 2>&1; then
    break
  fi
  sleep 0.2
done

curl -sf -X POST "${BASE}/_reset" >/dev/null

LASTOCHKA_BASE_URL="${BASE}" \
LASTOCHKA_DRIVER=http \
LASTOCHKA_AUTH_TYPE=none \
php tools/e2e.php
