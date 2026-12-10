#!/usr/bin/env bash
set -euo pipefail

# Установка окружения на Ubuntu/Debian.
# Запускать от root после того, как код уже лежит в /opt/lastochka-b24.
#
# Пример:
#   sudo DOMAIN=integration.example.ru PHP_VERSION=8.3 ./deploy/install.sh

APP_DIR="${APP_DIR:-/opt/lastochka-b24}"
DOMAIN="${DOMAIN:-integration.example.ru}"
PHP_VERSION="${PHP_VERSION:-8.3}"
PHP_SOCK="/run/php/php${PHP_VERSION}-fpm.sock"
WEB_USER="${WEB_USER:-www-data}"

if [ "$(id -u)" -ne 0 ]; then
  echo "Запустите от root: sudo DOMAIN=... ./deploy/install.sh" >&2
  exit 1
fi

if [ ! -f "${APP_DIR}/bin/console.php" ]; then
  echo "Код не найден в ${APP_DIR}. Сначала загрузите архив и распакуйте его." >&2
  exit 1
fi

echo "== Установка пакетов =="
apt-get update
apt-get install -y \
  nginx \
  sqlite3 \
  "php${PHP_VERSION}-fpm" \
  "php${PHP_VERSION}-cli" \
  "php${PHP_VERSION}-curl" \
  "php${PHP_VERSION}-mbstring" \
  "php${PHP_VERSION}-sqlite3"

# MySQL-расширение нужно только при DB_DSN=mysql:...
apt-get install -y "php${PHP_VERSION}-mysql" || true

systemctl enable --now "php${PHP_VERSION}-fpm" || true
systemctl enable --now nginx || true

echo "== Права =="
umask 027
mkdir -p "${APP_DIR}/var/logs"
chown -R "${WEB_USER}:${WEB_USER}" "${APP_DIR}/var"
find "${APP_DIR}/var" -type d -exec chmod 750 {} +
find "${APP_DIR}/var" -type f -exec chmod 640 {} +

if [ ! -f "${APP_DIR}/.env" ]; then
  cp "${APP_DIR}/deploy/env.production.example" "${APP_DIR}/.env"
  chown "${WEB_USER}:${WEB_USER}" "${APP_DIR}/.env"
  chmod 600 "${APP_DIR}/.env"
  echo "Создан ${APP_DIR}/.env — заполните секреты и повторите запуск."
  exit 0
fi

chown "${WEB_USER}:${WEB_USER}" "${APP_DIR}/.env"
chmod 600 "${APP_DIR}/.env"

echo "== Миграции =="
cd "${APP_DIR}"
runuser -u "${WEB_USER}" -- php bin/console.php migrate
runuser -u "${WEB_USER}" -- php bin/console.php status
chown -R "${WEB_USER}:${WEB_USER}" "${APP_DIR}/var"
find "${APP_DIR}/var" -type d -exec chmod 750 {} +
find "${APP_DIR}/var" -type f -exec chmod 640 {} +

echo "== nginx =="
sed "s/integration.example.ru/${DOMAIN}/g; s#php8.3-fpm.sock#php${PHP_VERSION}-fpm.sock#g" \
  "${APP_DIR}/deploy/nginx.conf.example" > "/etc/nginx/sites-available/lastochka-b24"
ln -sf /etc/nginx/sites-available/lastochka-b24 /etc/nginx/sites-enabled/lastochka-b24
nginx -t
systemctl reload nginx

echo "== cron =="
cp "${APP_DIR}/deploy/crontab.example" /etc/cron.d/lastochka-b24
chmod 644 /etc/cron.d/lastochka-b24

echo "== Готово =="
echo "Проверьте:"
echo "  runuser -u ${WEB_USER} -- php ${APP_DIR}/bin/console.php b24:ping"
echo "  runuser -u ${WEB_USER} -- php ${APP_DIR}/bin/console.php lastochka:ping"
echo "  curl -s https://${DOMAIN}/health?token=<HEALTH_TOKEN>"
