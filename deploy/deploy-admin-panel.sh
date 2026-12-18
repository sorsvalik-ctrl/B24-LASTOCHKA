#!/usr/bin/env bash
# Выкладка панели администратора на lastochka.tw1.su (72.56.34.189).
# Запускать С ЛОКАЛЬНОЙ МАШИНЫ, из каталога lastochka-b24-integration.
#
#   bash deploy/deploy-admin-panel.sh
#
# Скрипт:
#   1) загружает архив и прикладывает к нему .env сервера без изменений;
#   2) распаковывает код;
#   3) применяет миграции (добавляет 007_admin);
#   4) проверяет health и /admin.
#
# Переменные можно переопределить:
#   DEPLOY_HOST=root@72.56.34.189 DEPLOY_APP_DIR=/opt/lastochka-b24 bash ...
set -euo pipefail

HOST="${DEPLOY_HOST:-root@72.56.34.189}"
APP_DIR="${DEPLOY_APP_DIR:-/opt/lastochka-b24}"
ARCHIVE="dist/firmova-lastochka-b24-admin-panel.tar.gz"
REMOTE_ARCHIVE="/tmp/firmova-lastochka-b24-admin-panel.tar.gz"
DOMAIN="${DEPLOY_DOMAIN:-lastochka.tw1.su}"

if [ ! -f "$ARCHIVE" ]; then
  echo "Нет $ARCHIVE. Соберите: bash deploy/build-archive.sh" >&2
  exit 1
fi

echo "== 1/5 Загрузка архива на ${HOST} =="
scp "$ARCHIVE" "${HOST}:${REMOTE_ARCHIVE}"

echo "== 2/5 Распаковка и сохранение .env =="
ssh "$HOST" "
  set -e
  test -f ${APP_DIR}/.env || { echo 'Нет ${APP_DIR}/.env — сначала заполните окружение'; exit 1; }
  cp ${APP_DIR}/.env /tmp/lastochka.env.backup
  sudo mkdir -p ${APP_DIR}
  sudo tar -xzf ${REMOTE_ARCHIVE} -C ${APP_DIR}
  cp /tmp/lastochka.env.backup ${APP_DIR}/.env
  sudo chown www-data:www-data ${APP_DIR}/.env
  sudo chmod 600 ${APP_DIR}/.env
  echo '   код обновлён, .env сохранён'
"

echo "== 3/5 Миграции =="
ssh "$HOST" "
  set -e
  cd ${APP_DIR}
  CONTAINER_UID=\$(sudo docker run --rm php:8.3-fpm-alpine id -u www-data 2>/dev/null || echo 82)
  sudo mkdir -p ${APP_DIR}/var/logs
  sudo chown -R \"\${CONTAINER_UID}:\${CONTAINER_UID}\" ${APP_DIR}/var
  sudo chmod -R 750 ${APP_DIR}/var
  sudo docker compose run --rm app php bin/console.php migrate || \
    sudo runuser -u www-data -- php bin/console.php migrate
"

echo "== 4/5 Перезапуск контейнеров =="
ssh "$HOST" "
  set -e
  cd ${APP_DIR}
  # bind-mount перекрывает каталог var/logs из образа, поэтому создаём
  # его на хосте и отдаём www-data контейнера (uid 82 в php:*-fpm-alpine).
  CONTAINER_UID=\$(sudo docker run --rm php:8.3-fpm-alpine id -u www-data 2>/dev/null || echo 82)
  sudo mkdir -p ${APP_DIR}/var/logs
  sudo chown -R \"\${CONTAINER_UID}:\${CONTAINER_UID}\" ${APP_DIR}/var
  sudo chmod -R 750 ${APP_DIR}/var
  sudo docker compose down
  sudo docker compose up -d --build
  sleep 3
  sudo docker compose ps
"

echo "== 5/5 Проверка =="
ssh "$HOST" "
  curl -s -o /dev/null -w 'health: %{http_code}\n' https://${DOMAIN}/health
  curl -s -o /dev/null -w 'admin:  %{http_code}\n' https://${DOMAIN}/admin
"
echo
echo "Осталось заполнить .env (если ещё не заполнено):"
echo "  ADMIN_USERS=<login>:<hash>:admin"
echo "  ADMIN_SECRET=<длинная случайная строка>"
echo "  Хеш:  ADMIN_PASSWORD='пароль' php bin/console.php admin:hash"
