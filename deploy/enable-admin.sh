#!/usr/bin/env bash
# Включение панели администратора на сервере.
#
#   bash deploy/enable-admin.sh
#   bash deploy/enable-admin.sh --admin-pass 'мой-пароль' --integration-pass 'другой'
#
# Что делает:
#   1) задаёт пароли для двух пользователей (генерирует, если не переданы):
#        ilya        — role=admin
#        lastochka   — role=integration
#   2) считает password_hash() внутри контейнера (тот же PHP, что в prod);
#   3) аккуратно вписывает ADMIN_USERS и ADMIN_SECRET в .env:
#        - существующие строки ADMIN_* заменяются, остальное не меняется;
#        - сначала .env копируется в /tmp с отметкой времени;
#   4) перезапускает контейнеры и проверяет вход.
#
# Пароли выводятся один раз в конце. Сохраните их в менеджере паролей.
#
# ВНИМАНИЕ: этот скрипт меняет .env и credentials прода.
set -euo pipefail

cd "$(dirname "$0")/.."

HOST="${DEPLOY_HOST:-root@72.56.34.189}"
APP_DIR="${DEPLOY_APP_DIR:-/opt/lastochka-b24}"
DOMAIN="${DEPLOY_DOMAIN:-lastochka.tw1.su}"

ADMIN_LOGIN="${ADMIN_LOGIN:-ilya}"
INTEGRATION_LOGIN="${INTEGRATION_LOGIN:-lastochka}"

ADMIN_PASS=""
INTEGRATION_PASS=""

while [ $# -gt 0 ]; do
  case "$1" in
    --admin-pass) ADMIN_PASS="$2"; shift 2 ;;
    --integration-pass) INTEGRATION_PASS="$2"; shift 2 ;;
    --admin-login) ADMIN_LOGIN="$2"; shift 2 ;;
    --integration-login) INTEGRATION_LOGIN="$2"; shift 2 ;;
    *) echo "Неизвестный аргумент: $1" >&2; exit 1 ;;
  esac
done

random_pass() {
  LC_ALL=C tr -dc 'A-Za-z0-9' < /dev/urandom | head -c 24
}

[ -n "$ADMIN_PASS" ] || ADMIN_PASS="$(random_pass)"
[ -n "$INTEGRATION_PASS" ] || INTEGRATION_PASS="$(random_pass)"

echo "== 1/6 Проверка связи =="
ssh -o ConnectTimeout=10 "$HOST" 'echo OK'

echo "== 2/6 Резервная копия .env =="
ssh "$HOST" "cp ${APP_DIR}/.env /tmp/lastochka.env.\$(date +%Y%m%d-%H%M%S) && ls -1 /tmp/lastochka.env.2* | tail -3"

echo "== 3/6 Хеширование паролей в контейнере =="
# Пароли уходят в контейнер через stdin: не попадают в argv и историю.
hash_in_container() {
  printf '%s' "$1" |
    ssh "$HOST" "cd ${APP_DIR} && sudo docker compose exec -T app php -r '\$p=trim(stream_get_contents(STDIN)); echo password_hash(\$p, PASSWORD_BCRYPT);'"
}

ADMIN_HASH="$(hash_in_container "$ADMIN_PASS")"
INTEGRATION_HASH="$(hash_in_container "$INTEGRATION_PASS")"

if [ "${ADMIN_HASH:0:4}" != '$2y$' ] || [ "${INTEGRATION_HASH:0:4}" != '$2y$' ]; then
  echo "Не удалось получить хеш. Проверьте: cd ${APP_DIR} && docker compose ps" >&2
  exit 1
fi
echo "   хеши получены"

echo "== 4/6 Обновление .env =="
SECRET="$(random_pass)$(random_pass)"
ADMIN_USERS_VALUE="${ADMIN_LOGIN}:${ADMIN_HASH}:admin,${INTEGRATION_LOGIN}:${INTEGRATION_HASH}:integration"

# Файл с новыми значениями создаём локально и копируем — так значения
# не проходят через argv ssh.
TMPL="$(mktemp)"
# Значения оборачиваем в одинарные кавычки: bcrypt-хеш содержит "$2y$12$"
# и без кавычек docker compose подставил бы $12 как пустую переменную,
# ломая хеш. В Python снимаем кавычки при записи файла.
printf "ADMIN_USERS='%s'\n" "$ADMIN_USERS_VALUE" > "$TMPL"
printf "ADMIN_SECRET='%s'\n" "$SECRET" >> "$TMPL"
scp -q "$TMPL" "${HOST}:/tmp/lastochka-admin-values"
rm -f "$TMPL"

ssh "$HOST" "sudo python3 - <<'PY'
import re
path = '/opt/lastochka-b24/.env'
values = {}
for line in open('/tmp/lastochka-admin-values', encoding='utf-8'):
    key, _, val = line.rstrip('\n').partition('=')
    # Снимаем обрамляющие кавычки — в .env они не нужны, а из-за них
    # Compose не подставляет \$2y\$... как переменную.
    values[key] = val.strip().strip(chr(39)).strip(chr(34))

lines = open(path, encoding='utf-8').read().splitlines()
seen = set()
out = []
for line in lines:
    m = re.match(r'^(ADMIN_USERS|ADMIN_SECRET)=', line)
    if m:
        key = m.group(1)
        out.append(key + '=' + values[key])
        seen.add(key)
    else:
        out.append(line)
for key in ('ADMIN_USERS', 'ADMIN_SECRET'):
    if key not in seen:
        out.append(key + '=' + values[key])

open(path, 'w', encoding='utf-8').write('\n'.join(out) + '\n')
print('   .env обновлён')
PY
sudo chown www-data:www-data ${APP_DIR}/.env
sudo chmod 600 ${APP_DIR}/.env
sudo rm -f /tmp/lastochka-admin-values
sudo grep -c '^ADMIN_' ${APP_DIR}/.env | sed 's/^/   строк ADMIN_*: /'"

echo "== 5/6 Перезапуск =="
ssh "$HOST" "cd ${APP_DIR} && sudo docker compose up -d --no-build && sleep 3 && sudo docker compose ps --format '{{.Name}} {{.Status}}'"

echo "== 6/6 Проверка входа =="
COOKIE="$(mktemp)"
HTTP="$(
  curl -s -o /dev/null -w '%{http_code}' -c "$COOKIE" \
    --data-urlencode "login=${ADMIN_LOGIN}" \
    --data-urlencode "password=${ADMIN_PASS}" \
    "https://${DOMAIN}/admin/login"
)"
rm -f "$COOKIE"
echo "   POST /admin/login (${ADMIN_LOGIN}) -> ${HTTP} (ожидаемо 302)"

if [ "$HTTP" != "302" ]; then
  echo "   Вход не удался. Проверьте: sudo docker compose logs --tail=50 app" >&2
  exit 1
fi

cat <<EOT

Готово. Панель включена.

  URL:    https://${DOMAIN}/admin
  admin:  ${ADMIN_LOGIN} / ${ADMIN_PASS}
  spec:   ${INTEGRATION_LOGIN} / ${INTEGRATION_PASS}

Сохраните пароли сейчас: повторно они не показываются.
Сменить позже: bash deploy/enable-admin.sh --admin-pass '...' --integration-pass '...'
EOT
