# Развёртывание на сервере заказчика

## 0. Что нужно от заказчика

- SSH-доступ и права на `/opt/lastochka-b24`.
- ОС (Ubuntu 22.04/24.04, Debian 12, AlmaLinux 9).
- Домен и HTTPS-сертификат.
- Исходящий доступ к `https://firmova.bitrix24.by` и API «Ласточки».
- Входящий HTTPS на `/webhook/b24` и `/webhook/lastochka`.
- Контакт ответственного за сервер.

## 1. Собрать архив локально

```bash
cd lastochka-b24-integration
mkdir -p dist
tar --exclude='./.env' --exclude='./var' --exclude='./dist' --exclude='./.git' \
  -czf dist/firmova-lastochka-b24.tar.gz .
shasum -a 256 dist/firmova-lastochka-b24.tar.gz
```

В архив **не попадают** `.env` и локальная БД.

## 2. Загрузить на сервер

```bash
scp dist/firmova-lastochka-b24.tar.gz <user>@<server>:/tmp/
```

Или через `rsync`:

```bash
rsync -av --exclude='.env' --exclude='var' --exclude='dist' ./ \
  <user>@<server>:/opt/lastochka-b24/
```

## 3. Распаковать

```bash
ssh <user>@<server>
sudo mkdir -p /opt/lastochka-b24
sudo tar -xzf /tmp/firmova-lastochka-b24.tar.gz -C /opt/lastochka-b24
cd /opt/lastochka-b24
```

## 4. Установить окружение

```bash
sudo DOMAIN=<домен> PHP_VERSION=8.3 ./deploy/install.sh
```

Скрипт:

- ставит nginx, PHP-FPM, расширения, SQLite/MySQL-клиент;
- создаёт `var/logs`, выставляет права: каталоги `750`, файлы `640`;
- создаёт `.env` из шаблона, если его нет;
- применяет миграции;
- настраивает nginx и cron.

Если PHP 8.3 нет в репозитории (например, Ubuntu 22.04), добавьте PPA
`ondrej/php` или укажите `PHP_VERSION=8.2`.

## 5. Заполнить `.env`

```bash
sudo nano /opt/lastochka-b24/.env
sudo chown www-data:www-data /opt/lastochka-b24/.env
sudo chmod 600 /opt/lastochka-b24/.env
```

Обязательно:

```dotenv
APP_ENV=production
APP_TIMEZONE=Europe/Moscow
HEALTH_TOKEN=<случайная-строка>

DB_DSN=sqlite:/opt/lastochka-b24/var/data.sqlite

B24_PORTAL=https://firmova.bitrix24.by
B24_INBOUND_WEBHOOK=https://firmova.bitrix24.by/rest/1/<token>/
B24_OUTGOING_TOKEN=<токен-исходящего-вебхука>
B24_DOMAIN=firmova.bitrix24.by
B24_DEAL_CATEGORY_ID=2

LASTOCHKA_BASE_URL=https://api.lastochka...
LASTOCHKA_AUTH_TYPE=bearer
LASTOCHKA_TOKEN=<токен>
LASTOCHKA_WEBHOOK_SECRET=<секрет-подписи>

SYNC_ENTITIES=counterparty,contact,shipment
SYNC_DIR_SHIPMENT=lastochka_to_b24
SYNC_CREATE_SHIPMENT=lastochka
```

## 6. Применить миграции и проверить

```bash
cd /opt/lastochka-b24
sudo runuser -u www-data -- php bin/console.php migrate
sudo runuser -u www-data -- php bin/console.php status
sudo runuser -u www-data -- php bin/console.php b24:ping
sudo runuser -u www-data -- php bin/console.php lastochka:ping
```

## 7. nginx и HTTPS

Есть два варианта.

### Вариант А: приложение в Docker (используется на lastochka.tw1.su)

Контейнерный nginx слушает `127.0.0.1:8081`, host-nginx — только reverse
proxy. Конфиг: `deploy/nginx-lastochka.tw1.su.conf`.

- `/webhook/` и `/health` → `proxy_pass http://127.0.0.1:8081`;
- `/admin/` → тоже в контейнер, но с `auth_basic` (второй слой защиты);
- `/api/doc/` → статика с хоста;
- `/` → тоже в контейнер;
- `location ~ \.php$` на хосте не нужен.

Документация публикуется отдельно, потому что лежит вне контейнера:

```bash
rsync -av public/api/doc/ <user>@<server>:/tmp/api-doc/
ssh <user>@<server> '
  sudo mkdir -p /opt/lastochka-b24/public/api/doc &&
  sudo cp /tmp/api-doc/index.html /tmp/api-doc/openapi.yaml \
    /opt/lastochka-b24/public/api/doc/ &&
  sudo chown -R root:root /opt/lastochka-b24/public/api/doc &&
  sudo find /opt/lastochka-b24/public/api/doc -type d -exec chmod 755 {} \; &&
  sudo find /opt/lastochka-b24/public/api/doc -type f -exec chmod 644 {} \;
'
```

Проверка:

```bash
curl -I https://<домен>/api/doc/
curl -I https://<домен>/api/doc/openapi.yaml
```

### Вариант Б: PHP-FPM на хосте

Конфиг: `deploy/nginx.conf.example`.

Корень сайта — `/opt/lastochka-b24/public`. Внутренние каталоги (`src`,
`config`, `var`) не должны быть доступны из веба.

HTTPS:

```bash
sudo certbot --nginx -d <домен>
```

## 8. Cron

```cron
* * * * *   www-data cd /opt/lastochka-b24 && php bin/cron.php >> var/logs/cron.log 2>&1
*/5 * * * * www-data cd /opt/lastochka-b24 && php bin/console.php sync:pull all >> var/logs/pull.log 2>&1
0 3 * * *   www-data cd /opt/lastochka-b24 && php bin/console.php queue:purge --days=14 >> var/logs/purge.log 2>&1
```

## 9. Вебхуки

### Битрикс24

- Входящий: `https://firmova.bitrix24.by/rest/1/<token>/` — уже в `.env`.
- Исходящий: `https://<домен>/webhook/b24`
  - события: add/update/delete по контактам, компаниям, сделкам;
  - токен — в `B24_OUTGOING_TOKEN`.

### «Ласточка»

- URL: `https://<домен>/webhook/lastochka`
- секрет — в `LASTOCHKA_WEBHOOK_SECRET`.

## 10. Проверка

```bash
curl -s "https://<домен>/health?token=<HEALTH_TOKEN>"
```

Ожидаемо:

- `status: ok`;
- `queue.dead = 0`;
- `queue.pending` не растёт.

Проверка события:

```bash
sudo runuser -u www-data -- php bin/console.php events:list
sudo runuser -u www-data -- php bin/console.php queue:work --once
sudo runuser -u www-data -- php bin/console.php log:list
```

## 11. Обновление

```bash
cd /opt/lastochka-b24
sudo runuser -u www-data -- php bin/console.php status
sudo tar -xzf /tmp/firmova-lastochka-b24.tar.gz -C /opt/lastochka-b24
sudo runuser -u www-data -- php bin/console.php migrate
sudo systemctl reload php8.3-fpm
```

`.env` и `var/` при распаковке не перезаписываются, если архив собран
с исключениями.

## 12. Бэкапы

SQLite:

```bash
sqlite3 /opt/lastochka-b24/var/data.sqlite \
  ".backup '/opt/lastochka-b24/var/backup/data-$(date +%F).sqlite'"
```

MySQL:

```bash
mysqldump --single-transaction lastochka_b24 | gzip > /backup/lastochka-b24-$(date +%F).sql.gz
```

Хранить минимум 14 дней, проверять восстановление раз в месяц.

## 13. Безопасность

- `.env` — `600`, не в git.
- `public/` — единственный веб-корень.
- HTTPS обязателен.
- `HEALTH_TOKEN` задан.
- Токены B24 и «Ласточки» не в логах.
- После настройки пересоздать вебхук, который был в переписке.
- Сервисный пользователь B24 — отдельный, не личный админ.
