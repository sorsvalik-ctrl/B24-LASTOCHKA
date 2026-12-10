# Runbook: развёртывание и эксплуатация

## 1. Требования

- Linux (Ubuntu 22.04/24.04, Debian 12, AlmaLinux 9).
- PHP 8.2+:
  - `curl`, `json`, `mbstring`, `pdo`, `pdo_sqlite` или `pdo_mysql`, `openssl`.
- Nginx или Apache с HTTPS.
- Cron.
- SQLite (по умолчанию) или MySQL 8.
- Исходящий доступ к:
  - `https://<portal>.bitrix24.ru`;
  - API «Ласточки».

Проверка:

```bash
php -v
php -m | grep -E 'curl|pdo|mbstring|json|openssl'
```

## 1.1. Сервер заказчика

Сервис размещается на сервере заказчика.

**На стороне заказчика:**

- [x] домен;
- [x] HTTPS-сертификат;
- [ ] SSH/доступ и способ передачи файлов;
- [ ] ОС и версия (Ubuntu 22.04/24.04, Debian 12, AlmaLinux 9);
- [ ] исходящий доступ к `<portal>.bitrix24.ru` и API «Ласточки»;
- [ ] контакт ответственного за сервер;
- [ ] при необходимости — входящий HTTPS на `/webhook/b24` и `/webhook/lastochka`.

**На нашей стороне:**

- PHP 8.2+ и расширения (`curl`, `pdo`, `mbstring`, `json`, `openssl`);
- nginx/Apache и PHP-FPM;
- MySQL 8 или SQLite;
- cron/systemd;
- мониторинг и healthcheck;
- бэкапы;
- деплой и обновления.

Если сервер заказчика за NAT/файрволом, нужен входящий HTTPS на
`/webhook/b24` и `/webhook/lastochka` либо согласованный reverse-proxy.

## 2. Развёртывание

### 2.1. Код

```bash
sudo mkdir -p /opt/lastochka-b24
sudo chown "$USER":"$USER" /opt/lastochka-b24
# скопировать файлы проекта
cd /opt/lastochka-b24
cp .env.example .env
```

### 2.2. `.env`

Заполнить:

```dotenv
APP_ENV=production
APP_TIMEZONE=Europe/Moscow
HEALTH_TOKEN=<случайная-строка>

DB_DSN=sqlite:/opt/lastochka-b24/var/data.sqlite
# или MySQL:
# DB_DSN=mysql:host=127.0.0.1;port=3306;dbname=lastochka_b24;charset=utf8mb4
# DB_USERNAME=lastochka
# DB_PASSWORD=<пароль>

B24_PORTAL=https://<portal>.bitrix24.ru
B24_INBOUND_WEBHOOK=https://<portal>.bitrix24.ru/rest/<user_id>/<token>/
B24_OUTGOING_TOKEN=<секрет>
B24_DOMAIN=<portal>.bitrix24.ru
B24_DEAL_CATEGORY_ID=

LASTOCHKA_BASE_URL=https://api.lastochka...
LASTOCHKA_AUTH_TYPE=bearer
LASTOCHKA_TOKEN=<токен>
LASTOCHKA_WEBHOOK_SECRET=<секрет-подписи>

SYNC_ENTITIES=counterparty,contact,shipment
SYNC_DIR_COUNTERPARTY=both
SYNC_DIR_CONTACT=both
SYNC_DIR_SHIPMENT=lastochka_to_b24
SYNC_CREATE_SHIPMENT=lastochka
SYNC_DIR_PAYMENT=off
```

Права:

```bash
chmod 600 .env
umask 027
chown -R www-data:www-data /opt/lastochka-b24/var
find /opt/lastochka-b24/var -type d -exec chmod 750 {} +
find /opt/lastochka-b24/var -type f -exec chmod 640 {} +
```

`chmod -R ug+rwX var` не использовать: он оставляет доступ для остальных
пользователей. Каталоги — `0750`, файлы БД/логов — `0640`. Владелец не
меняется автоматически. Если PHP-FPM, CLI и Worker работают под разными
пользователями, они должны входить в одну группу:

```bash
# пример: сервисный пользователь lastochka и общая группа lastochka
sudo usermod -aG lastochka <cli-user>
sudo chown -R lastochka:lastochka /opt/lastochka-b24/var
```

Существующие файлы с более широкими правами исправляются теми же
командами `find ... -exec chmod`. Секреты и содержимое БД в диагностику не
выводятся.

### 2.3. База

```bash
php bin/console.php migrate
php bin/console.php status
```

### 2.4. Nginx

```nginx
server {
    listen 443 ssl http2;
    server_name integration.example.ru;

    ssl_certificate     /etc/letsencrypt/live/integration.example.ru/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/integration.example.ru/privkey.pem;

    root /opt/lastochka-b24/public;
    index index.php;

    client_max_body_size 10m;

    location / {
        try_files $uri /index.php$is_args$args;
    }

    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
        fastcgi_read_timeout 30s;
    }

    location ~ /\.(env|git) {
        deny all;
    }
}
```

> Корень сайта — именно `public/`. Внутренние каталоги (`src`, `var`, `config`)
> не должны быть доступны из веба.

### 2.5. PHP-FPM

Обычный пул достаточен. Для вебхуков важны:

```ini
request_terminate_timeout = 30s
```

Вебхук отвечает быстро (запись в БД + постановка задачи), тяжёлая работа — в
воркере.

### 2.6. Cron

```cron
* * * * *   www-data umask 027; cd /opt/lastochka-b24 && php bin/cron.php >> var/logs/cron.log 2>&1
*/5 * * * * www-data umask 027; cd /opt/lastochka-b24 && php bin/console.php sync:pull all >> var/logs/pull.log 2>&1
0 3 * * *   www-data umask 027; cd /opt/lastochka-b24 && php bin/console.php queue:purge --days=14 >> var/logs/purge.log 2>&1
```

Если очередь большая, запускайте несколько воркеров:

```cron
* * * * * cd /opt/lastochka-b24 && php bin/console.php queue:work --once --limit=500
```

Либо держите постоянный процесс через systemd:

```ini
[Unit]
Description=Lastochka B24 worker
After=network.target

[Service]
Type=simple
User=www-data
WorkingDirectory=/opt/lastochka-b24
ExecStart=/usr/bin/php bin/console.php queue:work --sleep=5 --limit=200
Restart=always
RestartSec=5
Environment=APP_ENV=production

[Install]
WantedBy=multi-user.target
```

## 3. Мониторинг

### 3.1. Healthcheck

```bash
# Публичный liveness: без деталей.
curl -s "https://integration.example.ru/health" | jq

# Подробная диагностика: только с заголовком, не в query string.
curl -s -H "X-Health-Token: $HEALTH_TOKEN" \
  "https://integration.example.ru/health/detailed" | jq

# Метрики без раскрытия наружу.
php bin/console.php monitor
```

Проверяйте:

- `status = ok`;
- `database.ok = true`;
- `queue.pending` не растёт бесконечно;
- `queue.dead`/`dlq` не увеличивается;
- `events.without_jobs = 0`;
- `last_sync`/`last_successful_sync` обновляются.

Рекомендуемый алерт:

- `queue.dead > 0` — предупреждение;
- `queue.pending > 1000` дольше 15 минут — критично;
- `database.ok = false` — критично;
- нет записей в `sync_log` более 30 минут при активном обмене — предупреждение.

### 3.2. Логи

- `var/logs/app.log` — JSON-строки, секреты вырезаны.
- `var/logs/cron.log` — результаты cron.
- `var/logs/pull.log` — результаты pull.

Ротация:

```nginx
/opt/lastochka-b24/var/logs/*.log {
    daily
    rotate 14
    compress
    missingok
    notifempty
    copytruncate
}
```

### 3.3. Метрики

Минимальный набор:

- количество событий по статусам;
- размер очереди (`pending`, `running`, `dead`);
- количество успешных/неуспешных синхронизаций;
- задержка от события до записи (по `events.received_at` и `sync_log.created_at`);
- количество `429` от B24 и «Ласточки».

## 4. Обслуживание

### 4.1. Повтор dead-задач

```bash
php bin/console.php queue:list --status=dead --limit=20
php bin/console.php queue:retry <id>
# или все:
php bin/console.php queue:retry --all
# восстановить задачи с истёкшим lease:
php bin/console.php queue:recover
```

Перед повтором проверьте причину: неверный маппинг, обязательное поле,
недоступность API.

### 4.2. Принудительная синхронизация

```bash
php bin/console.php sync:entity b24 shipment 201
php bin/console.php sync:entity lastochka shipment LO-SHP-1
```

### 4.3. Перечитать изменения

```bash
php bin/console.php sync:pull b24 shipment
php bin/console.php sync:pull lastochka shipment
```

Курсоры можно сбросить вручную в таблице `cursors` (осторожно: возможна
повторная обработка, она идемпотентна).

### 4.4. Резервное копирование

SQLite:

```bash
sqlite3 var/data.sqlite ".backup 'var/backup/data-$(date +%F).sqlite'"
```

MySQL:

```bash
mysqldump --single-transaction lastochka_b24 | gzip > /backup/lastochka-b24-$(date +%F).sql.gz
```

Хранить минимум 14 дней. Проверять восстановление раз в месяц.

### 4.5. Обновление

```bash
cd /opt/lastochka-b24
# бэкап
php bin/console.php migrate
php bin/console.php status
# перезапустить воркер/php-fpm при необходимости
```

Миграции идемпотентны: уже применённые версии пропускаются.

## 5. Инциденты

### 5.1. Битрикс24 вернул 401/403

1. Проверить `B24_INBOUND_WEBHOOK` и права пользователя.
2. `php bin/console.php b24:ping`.
3. Если токен отозван — создать новый вебхук, обновить `.env`.
4. Повторить dead-задачи.

### 5.2. «Ласточка» недоступна (5xx/таймаут)

1. Проверить `lastochka:ping`.
2. Очередь продолжит повторы с backoff.
3. Если простой долгий — задачи уйдут в `dead`; после восстановления
   `queue:retry --all`.
4. Проверить, не изменился ли контракт API (новые обязательные поля).

### 5.3. Очередь растёт

1. `php bin/console.php status`.
2. Посмотреть `queue:list --status=dead` и логи.
3. Проверить rate limit B24 (`429`) и «Ласточки».
4. Увеличить число воркеров или `SYNC_BATCH_SIZE`.
5. Временно отключить лишние сущности в `SYNC_ENTITIES`.

### 5.4. Дубли в «Ласточке»

1. Проверить `entity_map` по `b24_id`.
2. Проверить, поддерживает ли «Ласточка» `external_id` и `Idempotency-Key`.
3. Если дубль уже создан — объединить вручную, обновить карту ID.
4. Включить/уточнить `match`-поля.

### 5.5. Данные «откатываются»

1. Проверить `field_owners` в `sync.conflict`.
2. Проверить `sync_log` по сущности: кто и в каком направлении писал.
3. Убедиться, что хеши сохраняются (`entity_map.b24_hash`,
   `lastochka_hash`).
4. Если проблема в часовых поясах — проверить `updatedAt` и `timezone`.

### 5.6. События не приходят

1. Проверить исходящий вебхук в Битрикс24 (URL, события, активность).
2. `curl` на `/webhook/b24` с тестовым payload (в sandbox).
3. Проверить nginx/файрвол/HTTPS.
4. Запустить `sync:pull all` — данные догрузятся.
5. Проверить `events` и `queue`.

## 6. Чек-лист безопасности

- [ ] HTTPS с валидным сертификатом.
- [ ] `.env` с правами `600`, не в git.
- [ ] `var/`: каталоги `750`, файлы `640`; владелец и общая группа настроены.
- [ ] `public/` — единственный веб-корень.
- [ ] `HEALTH_TOKEN` задан; `/health` публичный, `/health/detailed` — только с токеном.
- [ ] `B24_OUTGOING_TOKEN` и `LASTOCHKA_WEBHOOK_SECRET` заданы.
- [ ] `B24_WEBHOOK_REQUIRE_TIMESTAMP=true` (защита от replay).
- [ ] IP allowlist для вебхуков (по возможности). Он не заменяет подпись/токен.
- [ ] Регулярная ротация токенов (`*_PREVIOUS` на время перехода).
- [ ] Логи не содержат секретов и ПДн (проверено тестами).
- [ ] `EVENT_PAYLOAD_MODE` выбран осознанно; `EVENT_RETENTION_DAYS` задан.
- [ ] Бэкапы БД и `.env` (в защищённом месте, доступ ограничен).
- [ ] Ограничение прав сервисного пользователя B24.
- [ ] Мониторинг `dead`/DLQ, `events.without_jobs`, `queue.oldest_pending_age_seconds`.
- [ ] `php bin/console.php events:cleanup --days=30` в cron.
- [ ] `php bin/console.php queue:recover-events` в cron (страховка от потери задач).
