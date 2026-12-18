#!/usr/bin/env bash
# Импорт свежего архива на сервер lastochka.tw1.su (72.56.34.189).
#
#   bash deploy/import-archive.sh
#
# Что делает:
#   1) загружает архив и .env.example в /tmp на сервере;
#   2) сохраняет текущий .env сервера;
#   3) распаковывает код в /opt/lastochka-b24;
#   4) возвращает .env и права;
#   5) ПРОВЕРЯЕТ, что в .env появился блок ADMIN_* (не запуская ничего);
#   6) поднимает контейнеры без пересборки (чтобы не упираться в лимиты Docker Hub);
#   7) применяет миграции внутри контейнера;
#   8) проверяет health, /admin в контейнере и публично.
#
# Ничего в .env не меняет и не заполняет: только показывает, чего не хватает.
#
# Переменные:
#   DEPLOY_HOST=root@72.56.34.189
#   DEPLOY_APP_DIR=/opt/lastochka-b24
#   DEPLOY_DOMAIN=lastochka.tw1.su
set -euo pipefail

cd "$(dirname "$0")/.."

HOST="${DEPLOY_HOST:-root@72.56.34.189}"
APP_DIR="${DEPLOY_APP_DIR:-/opt/lastochka-b24}"
DOMAIN="${DEPLOY_DOMAIN:-lastochka.tw1.su}"
ARCHIVE="dist/firmova-lastochka-b24-admin-panel.tar.gz"
REMOTE_ARCHIVE="/tmp/firmova-lastochka-b24-admin-panel.tar.gz"

if [ ! -f "$ARCHIVE" ]; then
  echo "Нет $ARCHIVE. Соберите: bash deploy/build-archive.sh" >&2
  exit 1
fi

echo "== 1/8 Проверка связи с ${HOST} =="
ssh -o ConnectTimeout=10 "$HOST" 'echo OK'

echo "== 2/8 Загрузка архива =="
scp "$ARCHIVE" "${HOST}:${REMOTE_ARCHIVE}"

echo "== 3/8 Сохранение .env и распаковка =="
ssh "$HOST" "
  set -e
  test -f ${APP_DIR}/.env || { echo 'Нет ${APP_DIR}/.env — сначала заполните окружение'; exit 1; }
  cp ${APP_DIR}/.env /tmp/lastochka.env.backup
  sudo mkdir -p ${APP_DIR}
  sudo tar -xzf ${REMOTE_ARCHIVE} -C ${APP_DIR}
  cp /tmp/lastochka.env.backup ${APP_DIR}/.env
  echo '   код обновлён, .env сохранён'
"

echo "== 4/8 Права var/ (www-data в контейнере = uid 82) =="
ssh "$HOST" "
  set -e
  sudo mkdir -p ${APP_DIR}/var/logs
  sudo chown -R 82:82 ${APP_DIR}/var
  sudo chmod -R 750 ${APP_DIR}/var
  ls -ld ${APP_DIR}/var ${APP_DIR}/var/logs
"

echo "== 5/8 Проверка переменных ADMIN_* в .env (только чтение) =="
ssh "$HOST" "
  set -e
  if grep -q '^ADMIN_USERS=.\+' ${APP_DIR}/.env; then
    echo '   ADMIN_USERS задан'
  else
    echo '   !!! ADMIN_USERS пуст — панель будет отвечать 404 (это безопасный дефолт)'
    echo '       Хеш:  php bin/console.php admin:hash   (или в контейнере)'
  fi
  grep -q '^ADMIN_SECRET=.\+' ${APP_DIR}/.env && echo '   ADMIN_SECRET задан' || echo '   ADMIN_SECRET пуст (ключ будет выведен из ADMIN_USERS)'
"

echo "== 6/8 Перезапуск контейнеров (без пересборки) =="
ssh "$HOST" "
  set -e
  cd ${APP_DIR}
  sudo docker compose down --remove-orphans || true
  sudo docker compose up -d --no-build
  sleep 2
  sudo docker compose ps
"

echo "== 7/8 Миграции =="
ssh "$HOST" "
  set -e
  cd ${APP_DIR}
  sudo docker compose exec -T app php bin/console.php migrate
"

echo "== 8/8 Проверка =="
ssh "$HOST" "
  set +e
  echo -n '   контейнер :8081/health -> '; curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8081/health
  echo -n '   контейнер :8081/admin/ -> '; curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8081/admin/
  echo -n '   публично  /health      -> '; curl -s -o /dev/null -w '%{http_code}\n' https://${DOMAIN}/health
  echo -n '   публично  /admin/      -> '; curl -s -o /dev/null -w '%{http_code}\n' https://${DOMAIN}/admin/
"

cat <<'EOT'

Готово.

Ожидаемые коды:
  :8081/health   = 200
  :8081/admin/   = 302 на /admin/login  (или 404, если ADMIN_USERS пуст)
  /health        = 200
  /admin/        = 302/200 через host-nginx; 403 значит, что на сервере
                   ещё старый конфиг nginx — нужен location /admin/
                   (см. deploy/nginx-lastochka.tw1.su.conf).
EOT
