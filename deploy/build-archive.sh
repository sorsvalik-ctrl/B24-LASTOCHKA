#!/usr/bin/env bash
# Сборка архива для scp-выкладки. .env, var/, dist/ и .git в архив не попадают.
set -euo pipefail

cd "$(dirname "$0")/.."

mkdir -p dist
NAME="dist/firmova-lastochka-b24-admin-panel.tar.gz"

tar \
  --exclude='./.env' \
  --exclude='./var' \
  --exclude='./dist' \
  --exclude='./.git' \
  --exclude='./.DS_Store' \
  -czf "$NAME" .

echo "Архив: $NAME"
shasum -a 256 "$NAME"
