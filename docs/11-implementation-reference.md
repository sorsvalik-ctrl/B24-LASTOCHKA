# Полная документация по реализации

> Состояние на 09.12.2026. Документ описывает только то, что реально
> реализовано в коде `lastochka-b24-integration`. Планы и открытые вопросы —
> в отдельных документах, ссылки в конце.

## 0. Кратко

Сервис-посредник между облачным Битрикс24 и платформой «Ласточка».

| Параметр | Значение |
|---|---|
| Язык | PHP 8.2+ |
| Фреймворк | нет |
| Зависимости | PDO, cURL, mbstring, json |
| БД | SQLite или MySQL 8.0+ |
| Вход | HTTP-вебхуки, CLI, cron |
| Выход | REST API Битрикс24 и «Ласточки» |
| Тесты | 65 автотестов + e2e |

### 0.1. Бизнес-схема

| Сущность | Мастер-система | Направление по умолчанию | Создание |
|---|---|---|---|
| Отправка (`shipment`) | «Ласточка» | `lastochka_to_b24` | только «Ласточка» |
| Клиент/компания (`counterparty`) | зависит от поля | `both` | обе системы |
| Контакт (`contact`) | зависит от поля | `both` | обе системы |
| Платёж (`payment`) | — | `off` | не реализовано |

Сделки Битрикс24 — проекция отправок. Модуль создаёт и обновляет сделки по
событиям из «Ласточки», а не наоборот.

### 0.2. Что реализовано

- приём событий Битрикс24 через исходящий вебхук;
- приём событий «Ласточки» через входящий вебхук;
- проверка подлинности обоих видов вебхуков;
- нормализация событий и дедупликация;
- очередь задач с повторами, backoff и dead-letter;
- lease-lock с восстановлением зависших задач;
- общий межпроцессный rate limiter для Битрикс24;
- локальный кеш идемпотентных ответов;
- двусторонняя синхронизация компаний и контактов;
- синхронизация отправок из «Ласточки» в сделки B24;
- payload-first: запись в B24 без дополнительного `GET` к «Ласточке»;
- защита от эха и повторной записи через хеши;
- версионирование событий «Ласточки» (`event_id`, `version`);
- поиск существующих сущностей по карте ID и fallback-полям;
- разрешение конфликтов по стратегии и владельцам полей;
- pull-синхронизация как страховка от потерянных вебхуков;
- журнал синхронизации и healthcheck;
- миграции SQLite/MySQL;
- CLI для эксплуатации;
- Docker и скрипт установки.

### 0.3. Что не реализовано

- запись платежей в «Ласточку»;
- массовое чтение платежей из B24;
- распространение удалений;
- строгая бизнес-валидация полей;
- классификация ошибок на постоянные и временные;
- метрики и трассировка (только логи и healthcheck);
- файлы и вложения.

---

## 1. Архитектура

### 1.1. Схема

```
┌──────────────────┐   исходящий вебхук    ┌─────────────────────────┐
│   Битрикс24      │ ────────────────────► │  POST /webhook/b24      │
│   (облако)       │ ◄──────────────────── │                         │
└──────────────────┘   REST API (входящий)  │   events / jobs         │
                                            │   entity_map / cursors  │
┌──────────────────┐   события + HMAC      │   sync_log              │
│   «Ласточка»     │ ────────────────────► │  POST /webhook/lastochka│
│                  │ ◄──────────────────── │                         │
└──────────────────┘   REST API + подпись   └───────────┬─────────────┘
                                                        │
                                              ┌─────────▼─────────┐
                                              │  Worker / cron    │
                                              │  SyncEngine       │
                                              └───────────────────┘
```

### 1.2. Компоненты

| Слой | Классы | Ответственность |
|---|---|---|
| Точка входа HTTP | `public/index.php` | маршрутизация запросов |
| Точка входа CLI | `bin/console.php` | команды эксплуатации |
| Точка входа cron | `bin/cron.php` | запуск воркера |
| Контейнер | `src/App.php` | сборка зависимостей |
| HTTP-контроллеры | `src/Http/*` | вебхуки, health, ответы |
| Клиент B24 | `src/Bitrix24/*` | REST, вебхуки, сущности, UF-поля |
| Клиент «Ласточки» | `src/Lastochka/*` | REST, подпись, события, mock |
| Синхронизация | `src/Sync/*` | каноническая модель, маппинг, движок |
| Очередь | `src/Queue/Worker.php` | обработка задач |
| Хранилище | `src/Storage/*` | PDO, миграции, репозитории |
| Поддержка | `src/Support/*` | конфиг, лог, HTTP, время, UUID |

### 1.3. Точки входа

| Метод | Путь | Назначение |
|---|---|---|
| `POST` | `/webhook/b24` | события Битрикс24 |
| `POST` | `/webhook/lastochka` | события «Ласточки» |
| `GET` | `/health` | состояние сервиса |
| `GET` | `/` | информация о сервисе и список endpoint'ов |

Других публичных HTTP-методов нет.

---

## 2. Потоки данных

### 2.1. Битрикс24 → «Ласточка»

Используется для компаний и контактов. Для отправок по умолчанию отключён.

1. B24 отправляет событие на `POST /webhook/b24`.
2. Контроллер проверяет `auth.application_token`, при необходимости домен и
   `member_id`.
3. Событие нормализуется в `entity_type` + `action` + `entity_id`.
4. Событие сохраняется в `events` с уникальным `event_key`.
5. В очередь ставится задача `b24.entity.sync`.
6. Воркер забирает задачу и через `SyncEngine::syncFromB24()`:
   - читает сущность через `crm.*.get`;
   - проверяет область синхронизации (`CATEGORY_ID` для сделок);
   - переводит в каноническую модель;
   - подтягивает связи;
   - проверяет обязательные поля и типы;
   - ищет существующую запись в «Ласточке»;
   - разрешает конфликты;
   - делает `POST` или `PATCH`;
   - сохраняет карту ID, хеши и запись в `sync_log`.

### 2.2. «Ласточка» → Битрикс24

Основной поток для отправок.

1. «Ласточка» отправляет событие на `POST /webhook/lastochka`.
2. Контроллер проверяет HMAC-подпись и временное окно.
3. Событие нормализуется: `event`, `entity_type`, `action`, `entity_id`,
   `event_id`, `version`.
4. Событие сохраняется в `events` с ключом дедупликации.
5. В очередь ставится задача:
   - `lastochka.payload.sync` — если в событии есть полный объект;
   - `lastochka.entity.sync` — если пришёл только ID.
6. Воркер вызывает `SyncEngine::syncFromLastochkaPayload()` или
   `syncFromLastochka()`.
7. Движок:
   - проверяет версию события;
   - переводит payload в каноническую модель;
   - подтягивает клиента/компанию, если нужно;
   - проверяет обязательные поля и типы;
   - ищет существующую сделку/компанию/контакт в B24;
   - обновляет или создаёт;
   - сохраняет карту ID, хеши, версию и `sync_log`.

### 2.3. Pull-синхронизация

Страховка на случай потерянных вебхуков.

| Направление | Метод | Курсор |
|---|---|---|
| B24 → модуль | `crm.*.list` с `>DATE_MODIFY` | `b24:<entity>` |
| «Ласточка» → модуль | `GET /changes` или list с `updated_since` | `lastochka:<entity>` |

Особенности:

- перекрытие `SYNC_PULL_OVERLAP_SECONDS` (по умолчанию 120 секунд);
- начальный период `SYNC_INITIAL_LOOKBACK_DAYS` (по умолчанию 7 дней);
- пачки по `SYNC_BATCH_SIZE` (по умолчанию 50);
- pull только ставит задачи в очередь, обработка идёт в воркере;
- повторная обработка безопасна за счёт хешей и карты ID.

---

## 3. HTTP-интерфейс

### 3.1. `POST /webhook/b24`

Принимает JSON или `application/x-www-form-urlencoded`.

Проверка:

- `auth.application_token` обязателен и сравнивается с
  `B24_OUTGOING_TOKEN`;
- если задан `B24_DOMAIN`, домен должен совпасть;
- если задан `B24_MEMBER_ID`, `member_id` должен совпасть.

Поддерживаемые события:

| Событие B24 | Сущность | Действие |
|---|---|---|
| `ONCRMCOMPANYADD` | `counterparty` | `add` |
| `ONCRMCOMPANYUPDATE` | `counterparty` | `update` |
| `ONCRMCOMPANYDELETE` | `counterparty` | `delete` |
| `ONCRMCONTACTADD` | `contact` | `add` |
| `ONCRMCONTACTUPDATE` | `contact` | `update` |
| `ONCRMCONTACTDELETE` | `contact` | `delete` |
| `ONCRMDEALADD` | `shipment` | `add` |
| `ONCRMDEALUPDATE` | `shipment` | `update` |
| `ONCRMDEALDELETE` | `shipment` | `delete` |
| `ONCRMPAYMENT*` | `payment` | add/update/delete |
| `ONCRMINVOICE*` | `payment` | add/update/delete |
| `ONCRMDYNAMICITEM*` | `shipment` | add/update/delete |

Ответы:

| Код | Тело | Когда |
|---|---|---|
| `200` | `{"status":"accepted"}` | событие принято в очередь |
| `200` | `{"status":"duplicate"}` | событие уже было |
| `200` | `{"status":"ignored","reason":"..."}` | неизвестное событие, нет ID, направление off |
| `403` | `{"status":"forbidden"}` | неверный токен/домен/member_id, IP не в allowlist |
| `413` | `{"status":"payload_too_large"}` | тело больше `HTTP_MAX_BODY_BYTES` |

Ключ дедупликации B24:

```
b24:<event>:<entity_type>:<entity_id>:<ts>
```

Если `ts` нет — используется SHA-256 от сырого тела.

### 3.2. `POST /webhook/lastochka`

Единственный endpoint для всех событий «Ласточки». Разделять на
`/created` и `/updated` не нужно.

Проверка:

- заголовок `X-Lastochka-Signature`;
- заголовок `X-Lastochka-Timestamp`;
- HMAC-SHA256 от строки `timestamp.body`;
- допуск по времени `LASTOCHKA_WEBHOOK_TOLERANCE` (по умолчанию 300 секунд);
- сравнение через `hash_equals`.

Формат события:

```json
{
  "event_id": "evt_123",
  "event": "shipment.updated",
  "occurred_at": "2026-12-09T12:00:00Z",
  "version": 42,
  "data": {
    "id": "LO-SHP-1",
    "shipment_id": "SH-201",
    "number": "201/12",
    "client_id": "LO-COU-1",
    "client_external_id": "101",
    "status": "В Пути"
  }
}
```

Поддерживаемые варианты нормализации:

- `event`: `shipment.updated`, `shipment.created`, `shipment.deleted`;
- `type`: альтернатива `event`;
- `resource` / `entity` / `object` + `action`;
- ID: `id`, `object_id`, `data.id`, `payload.id`, `record.id`;
- полный объект: `data`, `payload`, `object`, `record`, `item`;
- `event_id`: `event_id`, `eventId`, `event_uuid`, `eventUuid`,
  `delivery_id`, `deliveryId`, `message_id`, `messageId`;
- `version`: `version`, `revision`, `seq`, `sequence`.

Ключ дедупликации «Ласточки»:

1. `lastochka:event:<event_id>`;
2. `lastochka:version:<entity_type>:<entity_id>:<version>`;
3. `lastochka:payload:<sha256(payload без timestamp/ts/occurred_at/event_id)>`.

Ответы:

| Код | Тело | Когда |
|---|---|---|
| `200` | `{"status":"accepted"}` | событие принято |
| `200` | `{"status":"duplicate"}` | событие уже было |
| `200` | `{"status":"ignored","reason":"unknown_event"}` | неизвестный тип |
| `200` | `{"status":"ignored","reason":"no_entity_id"}` | нет ID сущности |
| `400` | `{"status":"bad_request"}` | невалидный JSON |
| `403` | `{"status":"forbidden"}` | неверная подпись или IP не в allowlist |
| `413` | `{"status":"payload_too_large"}` | тело больше `HTTP_MAX_BODY_BYTES` |

### 3.3. `GET /health`

Авторизация:

- если `HEALTH_TOKEN` пуст — доступ открыт;
- иначе нужен `?token=...` или заголовок `X-Health-Token`.

Ответ `200`:

```json
{
  "status": "ok",
  "time": "2026-12-09T12:00:00Z",
  "app": {"name": "lastochka-b24", "env": "production"},
  "database": {"ok": true, "driver": "sqlite", "error": null},
  "queue": {"pending": 0, "running": 0, "done": 10, "dead": 0},
  "events": {"new": 0, "processed": 10, "skipped": 0, "failed": 0},
  "maps": {"counterparty": 2, "shipment": 5},
  "cursors": {"b24:shipment": "..."},
  "last_sync": []
}
```

Если БД недоступна — `503` и `status: degraded`.

### 3.4. `GET /`

Возвращает имя сервиса, статус и список доступных endpoint'ов.

---

## 4. Обработка событий и очередь

### 4.1. Жизненный цикл события

```
webhook → events (new) → job (pending) → worker (running) → done/dead
```

Статусы события:

| Статус | Значение |
|---|---|
| `new` | событие сохранено |
| `processed` | событие принято в очередь |
| `skipped` | событие проигнорировано (например, направление off) |
| `failed` | зарезервировано, но сейчас не используется |

Важно: `processed` означает «поставлено в очередь», а не «синхронизация
успешно завершена». Результат синхронизации — в `sync_log` и статусе задачи.

### 4.2. Типы задач

| `job_type` | Payload | Назначение |
|---|---|---|
| `b24.entity.sync` | `entity_type`, `entity_id`, `action` | синхронизация из B24 |
| `lastochka.entity.sync` | `entity_type`, `entity_id`, `action`, `version` | синхронизация из «Ласточки» по ID |
| `lastochka.payload.sync` | `entity_type`, `entity_id`, `action`, `version`, `payload` | синхронизация из «Ласточки» по полному объекту |
| `b24.pull` | `entity_type`, `since`, `limit` | массовая догрузка из B24 |
| `lastochka.pull` | `entity_type`, `cursor`, `limit` | массовая догрузка из «Ласточки» |
| `maintenance.cleanup` | — | очистка завершённых задач и idempotency |

`maintenance.cleanup` реализован, но по умолчанию ничем не планируется.
Для очистки задач используйте `queue:purge`.

### 4.3. Воркер и lease-lock

- `reserve()` атомарно переводит задачу из `pending` в `running`;
- вместе со статусом ставятся `locked_by`, `locked_at`, `locked_until`,
  `heartbeat_at`;
- `complete()` ставит `done` и снимает `locked_until`;
- `complete()`/`fail()` проверяют `locked_by`; старый воркер не может
  завершить перехваченную задачу;
- `fail()` увеличивает попытку и либо откладывает задачу, либо ставит `dead`;
- backoff: `30 * 2^(attempt-1)` секунд + случайные 0–15 секунд, максимум 3600;
- по умолчанию `max_attempts = 8`;
- lease по умолчанию 900 секунд (`QUEUE_LEASE_SECONDS`);
- `reclaimExpired()` возвращает в `pending` задачи с истёкшим lease;
- если попытки исчерпаны, зависшая задача уходит в `dead`;
- `queue:recover` запускает восстановление вручную;
- `queue:retry <id>` и `queue:retry --all` возвращают задачи в работу.

### 4.4. Идемпотентность

- Для исходящих `POST`/`PATCH` в «Ласточку» вычисляется
  `Idempotency-Key = sha256(direction:type:id:hash)`;
- ключ передаётся в заголовке `Idempotency-Key`;
- ответ сохраняется в таблице `idempotency`;
- при повторе с тем же ключом модуль использует сохранённый ответ и не
  вызывает API повторно;
- запись очищается по `SYNC_RETENTION_DAYS` через `maintenance.cleanup`.

---

## 5. Синхронизация

### 5.1. Сущности

| Канонический тип | B24 | «Ласточка» |
|---|---|---|
| `counterparty` | компания `crm.company` | `counterparty` |
| `contact` | контакт `crm.contact` | `contact` |
| `shipment` | сделка `crm.deal` | `shipment` |
| `payment` | счёт/платёж | `payment` |

`order` — устаревший алиас `shipment`.

### 5.2. Каноническая модель

Поля и правила — в `docs/02-data-contract.md`. Кратко:

- все даты — UTC ISO-8601;
- деньги — `float` с двумя знаками;
- валюта — ISO 4217;
- ИНН/КПП/номер партии — строки;
- `b24Id` и `lastochkaId` — системные ID;
- `raw` — исходный объект.

### 5.3. Маппинг и трансформации

Маппинг задаётся в `config/mapping.php`. Поддерживаемые трансформации:

| Тип | Назначение |
|---|---|
| `trim` | обрезка пробелов |
| `lower` / `upper` | регистр |
| `digits` | только цифры |
| `phone` | нормализация телефона |
| `money` | округление до 2 знаков |
| `bool` | приведение к bool |
| `datetime` / `date` | даты и часовые пояса |
| `multi` | мультиполя B24 (`PHONE`, `EMAIL`) |
| `enum` | статусы и справочники |
| `first` | первое значение массива |
| `json` | JSON-сериализация |

Неизвестные поля отбрасываются через `Schema::filter()`.

### 5.4. Поиск существующей сущности

Порядок в `SyncEngine`:

1. **Карта ID** — `entity_map.findByLastochka()` или `findByB24()`.
2. **Прямое чтение** — `crm.*.get` или `GET /resource/{id}` по ID из карты
   или payload.
3. **Fallback-поиск** — `findInB24()` или `findInLastochka()`.

Fallback-поля:

| Сущность | Поиск в B24 | Поиск в «Ласточке» |
|---|---|---|
| `shipment` | `ID` (фактически `b24Id`/`external_id`) | `external_id`, `shipment_id`, `number` |
| `counterparty` | `UF_CRM_INN` | `inn` |
| `contact` | `EMAIL`, `PHONE` | `email`, `phone` |
| `payment` | `ID` | `external_id` |

Ограничение: для сделки fallback в B24 не ищет по
`UF_CRM_LASTOCHKA_SHIPMENT_ID`, `UF_CRM_SHIPMENT_ID` и
`UF_CRM_SHIPMENT_NUMBER`. Если карта ID потеряна и в payload нет
`external_id`, возможен дубль сделки.

`findByFields()` возвращает первую найденную запись (`ORDER BY ID DESC`) и
не проверяет, что совпадение единственное.

### 5.5. Создание и обновление

- Найдена существующая запись → `update`/`PATCH`.
- Не найдена → `create`/`POST`, если политика `create_from` разрешает.
- Если создание запрещено → `skipped` с причиной `create_not_allowed`.
- Событие `update` без существующей цели **не пропускается**: для
  master-системы «Ласточка» оно создаёт проекцию.

### 5.6. Связанные сущности

Перед записью `ensureLinkedEntities()` может сначала синхронизировать
связанную компанию:

- отправка → клиент (`client_id`);
- контакт → компания (`company_id`);
- платёж → отправка.

`enrichLinks()` заполняет недостающие ID из `entity_map`.

Ошибка синхронизации связанной компании логируется, но не блокирует
основную сущность.

### 5.7. Область синхронизации

Если задан `B24_DEAL_CATEGORY_ID`, модуль:

- фильтрует `crm.deal.list` по `CATEGORY_ID`;
- проверяет `CATEGORY_ID` у найденной сделки;
- не обновляет сделки из других воронок (`out_of_scope`).

### 5.8. Конфликты

Стратегии:

- `newest_wins` — по `updatedAt`;
- `source_wins` — побеждает источник события;
- `target_wins` — побеждает приёмник.

Владельцы полей имеют приоритет над стратегией. Текущая конфигурация:

| Сущность | Поле | Владелец |
|---|---|---|
| `counterparty` | `inn`, `kpp` | `b24` |
| `shipment` | все поля | `lastochka` |

Для отправок включён режим `lastochka_to_b24`: «Ласточка» — master, сделка
в Битрикс24 является проекцией. B24 не является источником изменений
отправки.

### 5.9. Защита от эха

- `entity_map.b24_hash` — хеш канонических данных B24;
- `entity_map.lastochka_hash` — хеш отправленных данных;
- если хеш совпадает, синхронизация пропускается (`no_changes`);
- это защищает от повторов и эхо-событий после записи.

### 5.10. Версии и порядок событий

- `event_id` — стабильный ID доставки, используется для дедупликации;
- `version` — необязательная монотонная версия сущности;
- последняя применённая версия хранится в `entity_map.lastochka_version`;
- событие с `version <= lastochka_version` пропускается (`stale_event`);
- если `version` нет, порядок проверяется по `timestamp` события:
  последнее применённое время хранится в `entity_map.lastochka_event_at`;
- событие со строго более старым `timestamp` пропускается (`stale_event`);
- при одинаковом `timestamp` и отличающихся данных состояние не
  перезаписывается (`ambiguous_event_order`);
- для полного снимка с `timestamp` поля без явного владельца разрешаются по
  правилу `source_wins`; владельцы полей сохраняют приоритет.

Подробнее — [docs/13-full-snapshot.md](13-full-snapshot.md).

### 5.11. Валидация

Перед записью в B24:

- `Schema::validate()` проверяет обязательные поля и типы;
- `normalizeRequired()` подставляет название компании, если его нет;
- `ensureB24Fields()` добавляет `TITLE` и `CURRENCY_ID`.

Проверяется:

- обязательные поля (сейчас только `name` у компании);
- типы `string`, `float`, `bool`, `array`.

Не проверяется:

- ИНН/КПП, телефон, email, валюта, суммы, даты;
- допустимость статуса;
- дубли по ИНН;
- согласованность полей.

Техническую проверку полей и справочников выполняет уже Битрикс24 при
`crm.*.add/update`.

### 5.12. Удаление

- события `delete` фиксируются в `events`;
- синхронизация удаления не выполняется;
- движок возвращает `delete_not_supported`;
- физическое удаление сделок/компаний/контактов не выполняется.

### 5.13. Результаты синхронизации

| Статус | Значение |
|---|---|
| `ok` | создано или обновлено |
| `skipped` | пропущено по политике, версии, области или отсутствию цели |

Частые причины `skipped`:

| Причина | Значение |
|---|---|
| `direction_off` | направление отключено |
| `create_not_allowed` | создание запрещено политикой |
| `no_changes` | хеш не изменился |
| `stale_event` | версия события устарела |
| `out_of_scope` | сделка вне выбранной воронки |
| `b24_not_found` | сущность не найдена в B24 |
| `lastochka_not_found` | сущность не найдена в «Ласточке» |
| `delete_not_supported` | удаление не поддерживается |
| `payment_write_not_supported` | запись платежей не поддерживается |

---

## 6. Хранилище

### 6.1. Таблицы

| Таблица | Назначение |
|---|---|
| `events` | входящие события и их статусы |
| `jobs` | очередь задач |
| `entity_map` | соответствие ID и хеши |
| `cursors` | курсоры pull-синхронизации |
| `idempotency` | сохранённые ответы для повторных запросов |
| `rate_limits` | общий rate limiter для B24 |
| `sync_log` | журнал операций синхронизации |
| `schema_migrations` | применённые миграции |

### 6.2. `events`

| Колонка | Назначение |
|---|---|
| `source` | `b24` или `lastochka` |
| `event_key` | уникальный ключ дедупликации |
| `event_type` | имя события |
| `entity_type` | тип сущности |
| `entity_id` | ID сущности |
| `payload` | исходный JSON |
| `status` | `new` / `processed` / `skipped` / `failed` |
| `received_at` | время приёма |
| `processed_at` | время обработки |
| `error` | причина ошибки/пропуска |

### 6.3. `jobs`

| Колонка | Назначение |
|---|---|
| `queue` | имя очереди |
| `job_type` | тип задачи |
| `payload` | JSON задачи |
| `status` | `pending` / `running` / `done` / `dead` |
| `attempts` | число попыток |
| `max_attempts` | максимум попыток |
| `available_at` | когда задачу можно брать |
| `reserved_at` | когда взята |
| `locked_by` | ID воркера |
| `locked_at` | когда взята блокировка |
| `locked_until` | до какого времени действует lease |
| `heartbeat_at` | последний heartbeat |
| `finished_at` | когда завершена |
| `last_error` | последняя ошибка |

### 6.4. `entity_map`

| Колонка | Назначение |
|---|---|
| `entity_type` | тип сущности |
| `b24_id` | ID в B24 |
| `lastochka_id` | ID в «Ласточке» |
| `b24_hash` | хеш данных B24 |
| `lastochka_hash` | хеш данных «Ласточки» |
| `last_direction` | направление последней записи |
| `lastochka_version` | последняя применённая версия |
| `last_synced_at` | время последней синхронизации |

Уникальные ключи:

- `(entity_type, b24_id)`;
- `(entity_type, lastochka_id)`.

### 6.5. `rate_limits`

| Колонка | Назначение |
|---|---|
| `name` | имя лимита (`b24`) |
| `next_at_ms` | следующий разрешённый слот, epoch ms |
| `updated_at` | время обновления |

### 6.6. Миграции

| Файл | Содержание |
|---|---|
| `001_init.sql` | основные таблицы и индексы |
| `002_lastochka_version.sql` | колонка `lastochka_version` |
| `003_queue_lease.sql` | lease-поля в `jobs` |
| `004_rate_limits.sql` | таблица `rate_limits` |

Для SQLite и MySQL — отдельные каталоги.

SQLite дополнительно включает:

- `journal_mode = WAL`;
- `busy_timeout = 5000`;
- `foreign_keys = ON`;
- `synchronous = NORMAL`.

### 6.7. Очистка

- `queue:purge --days=14` удаляет `done` и `dead` задачи старше 14 дней;
- `maintenance.cleanup` умеет чистить `idempotency`, но не запланирован;
- `events` и `sync_log` автоматически не чистятся.

---

## 7. Конфигурация

Секреты берутся только из окружения или `.env`. Переменные окружения имеют
приоритет над файлом.

### 7.1. Приложение

| Переменная | По умолчанию | Назначение |
|---|---|---|
| `APP_ENV` | `production` | окружение |
| `APP_DEBUG` | `false` | debug-режим |
| `APP_TIMEZONE` | `Europe/Moscow` | часовой пояс |
| `HEALTH_TOKEN` | пусто | токен для `/health` |
| `HTTP_MAX_BODY_BYTES` | `1048576` | максимальный размер тела вебхука |
| `QUEUE_LEASE_SECONDS` | `900` | lease-блокировка задачи |
| `LOG_LEVEL` | `info` | уровень логов |
| `LOG_FILE` | `var/logs/app.log` | файл логов |

### 7.2. База данных

| Переменная | По умолчанию | Назначение |
|---|---|---|
| `DB_DSN` | `sqlite:var/data.sqlite` | DSN |
| `DB_USERNAME` | — | пользователь MySQL |
| `DB_PASSWORD` | — | пароль MySQL |

### 7.3. Битрикс24

| Переменная | По умолчанию | Назначение |
|---|---|---|
| `B24_PORTAL` | — | адрес портала |
| `B24_INBOUND_WEBHOOK` | — | входящий вебхук |
| `B24_OUTGOING_TOKEN` | — | `application_token` |
| `B24_OUTGOING_TOKEN_PREVIOUS` | — | предыдущий токен при ротации |
| `B24_DOMAIN` | — | ожидаемый домен |
| `B24_MEMBER_ID` | — | ожидаемый `member_id` |
| `B24_ALLOWED_IPS` | пусто | allowlist IP через запятую |
| `B24_DEAL_CATEGORY_ID` | — | воронка отправок |
| `B24_MIN_INTERVAL_MS` | `550` | пауза между запросами |
| `B24_TIMEOUT` | `30` | таймаут одного HTTP-запроса |

### 7.4. «Ласточка»

| Переменная | По умолчанию | Назначение |
|---|---|---|
| `LASTOCHKA_DRIVER` | `http` | `http` или `mock` |
| `LASTOCHKA_BASE_URL` | — | базовый URL |
| `LASTOCHKA_HEALTH_PATH` | `/health` | healthcheck |
| `LASTOCHKA_CHANGES_PATH` | пусто | журнал изменений |
| `LASTOCHKA_TIMEOUT` | `20` | таймаут |
| `LASTOCHKA_RETRIES` | `3` | повторы |
| `LASTOCHKA_AUTH_TYPE` | `bearer` | `bearer` / `api_key` / `basic` / `none` |
| `LASTOCHKA_TOKEN` | — | токен |
| `LASTOCHKA_AUTH_HEADER` | `X-API-Key` | заголовок API-ключа |
| `LASTOCHKA_USERNAME` | — | basic |
| `LASTOCHKA_PASSWORD` | — | basic |
| `LASTOCHKA_SIGN_SECRET` | — | секрет подписи исходящих |
| `LASTOCHKA_SIGN_HEADER` | `X-Lastochka-Signature` | заголовок подписи |
| `LASTOCHKA_SIGN_TIMESTAMP_HEADER` | `X-Lastochka-Timestamp` | заголовок времени |
| `LASTOCHKA_WEBHOOK_MODE` | `payload` | `payload` или `id` |
| `LASTOCHKA_WEBHOOK_SECRET` | — | секрет входящих событий |
| `LASTOCHKA_WEBHOOK_SECRET_PREVIOUS` | — | предыдущий секрет при ротации |
| `LASTOCHKA_ALLOWED_IPS` | пусто | allowlist IP через запятую |
| `LASTOCHKA_WEBHOOK_SIGNATURE_HEADER` | `X-Lastochka-Signature` | заголовок подписи |
| `LASTOCHKA_WEBHOOK_TIMESTAMP_HEADER` | `X-Lastochka-Timestamp` | заголовок времени |
| `LASTOCHKA_WEBHOOK_TOLERANCE` | `300` | окно времени, сек |
| `LASTOCHKA_PATH_COUNTERPARTY` | `/counterparties` | путь |
| `LASTOCHKA_PATH_CONTACT` | `/contacts` | путь |
| `LASTOCHKA_PATH_SHIPMENT` | `/shipments` | путь |
| `LASTOCHKA_PATH_PAYMENT` | `/payments` | путь |

### 7.5. Синхронизация

| Переменная | По умолчанию | Назначение |
|---|---|---|
| `SYNC_ENTITIES` | `counterparty,contact,shipment` | включённые сущности |
| `SYNC_DIR_COUNTERPARTY` | `both` | направление |
| `SYNC_DIR_CONTACT` | `both` | направление |
| `SYNC_DIR_SHIPMENT` | `lastochka_to_b24` | направление |
| `SYNC_DIR_PAYMENT` | `off` | направление |
| `SYNC_CREATE_SHIPMENT` | `lastochka` | кто создаёт отправки |
| `SYNC_PULL_OVERLAP_SECONDS` | `120` | перекрытие pull |
| `SYNC_INITIAL_LOOKBACK_DAYS` | `7` | начальная глубина |
| `SYNC_BATCH_SIZE` | `50` | размер пачки |
| `SYNC_RETENTION_DAYS` | `14` | хранение задач |
| `SYNC_DEFAULT_CURRENCY` | `RUB` | валюта по умолчанию |

### 7.6. Файлы конфигурации

| Файл | Назначение |
|---|---|
| `config/config.php` | основная конфигурация |
| `config/mapping.php` | маппинг полей |
| `config/stages.php` | статусы и стадии сделок |

---

## 8. CLI и cron

### 8.1. Команды

| Команда | Назначение |
|---|---|
| `php bin/console.php migrate` | применить миграции |
| `php bin/console.php status` | состояние сервиса |
| `php bin/console.php b24:ping` | проверить B24 |
| `php bin/console.php b24:setup-fields` | план UF-полей |
| `php bin/console.php b24:setup-fields --apply` | создать UF-поля |
| `php bin/console.php b24:stages` | воронки и стадии |
| `php bin/console.php lastochka:ping` | проверить «Ласточку» |
| `php bin/console.php queue:work` | обрабатывать очередь |
| `php bin/console.php queue:work --once` | один проход |
| `php bin/console.php queue:list --status=dead` | список задач |
| `php bin/console.php queue:retry <id>` | повторить задачу |
| `php bin/console.php queue:retry --all` | повторить все dead |
| `php bin/console.php queue:recover` | вернуть задачи с истёкшим lease |
| `php bin/console.php queue:purge --days=14` | очистить завершённые |
| `php bin/console.php sync:pull all` | догрузить изменения |
| `php bin/console.php sync:pull b24 shipment` | только B24 |
| `php bin/console.php sync:entity b24 shipment 201` | одна сущность |
| `php bin/console.php map:list` | карта ID |
| `php bin/console.php events:list` | последние события |
| `php bin/console.php log:list` | журнал синхронизации |

### 8.2. Cron

Рекомендуемое расписание:

```cron
* * * * *   php bin/cron.php >> var/logs/cron.log 2>&1
*/5 * * * * php bin/console.php sync:pull all >> var/logs/pull.log 2>&1
0 3 * * *   php bin/console.php queue:purge --days=14 >> var/logs/purge.log 2>&1
```

`bin/cron.php` делает один проход воркера с лимитом 200 задач.

---

## 9. Безопасность

### 9.1. Входящий вебхук B24

- обязательный `application_token`;
- поддержка предыдущего токена при ротации;
- опциональная проверка домена и `member_id`;
- опциональный allowlist IP (`B24_ALLOWED_IPS`);
- сравнение через `hash_equals`;
- лимит размера тела;
- при ошибке — `403` или `413`.

### 9.2. Входящий вебхук «Ласточки»

- HMAC-SHA256 от `timestamp.body`;
- поддержка предыдущего секрета при ротации;
- обязательные заголовки подписи и времени;
- окно времени (по умолчанию 300 секунд);
- опциональный allowlist IP (`LASTOCHKA_ALLOWED_IPS`);
- сравнение через `hash_equals`;
- лимит размера тела;
- при ошибке — `403` или `413`.

### 9.3. Исходящие запросы

- HTTPS с проверкой сертификата;
- таймауты;
- повторы с backoff и `Retry-After`;
- общий межпроцессный rate limiter;
- обработка `QUERY_LIMIT_EXCEEDED`;
- опциональная HMAC-подпись запросов к «Ласточке»;
- `Idempotency-Key` для `POST`/`PATCH`.

### 9.4. Health и логи

- `/health` можно закрыть `HEALTH_TOKEN`;
- логи структурированные JSON;
- секреты, токены, подписи и URL вебхуков вырезаются;
- телефоны и email маскируются;
- длинные значения обрезаются.

### 9.5. Рекомендации

- `.env` — права `600`, не в git;
- `public/` — единственный веб-корень;
- отдельный сервисный пользователь B24;
- минимальные права входящего вебхука;
- HTTPS обязателен;
- allowlist IP настраивать на nginx или через `*_ALLOWED_IPS`;
- токены и секреты ротировать через `*_PREVIOUS`.

---

## 10. Надёжность и эксплуатация

### 10.1. Повторы и lease

- HTTP-клиент повторяет `408`, `425`, `429`, `5xx` и сетевые ошибки;
- уважает `Retry-After`;
- `QUERY_LIMIT_EXCEEDED` обрабатывается отдельно;
- воркер повторяет задачи с экспоненциальным backoff;
- после `max_attempts` задача уходит в `dead`;
- задачи с истёкшим lease автоматически возвращаются в `pending`;
- если попытки исчерпаны — в `dead`.

### 10.2. Dead-letter и восстановление

```bash
php bin/console.php queue:list --status=dead
php bin/console.php queue:retry <id>
php bin/console.php queue:retry --all
php bin/console.php queue:recover
```

### 10.3. Pull

Если вебхук потерялся:

```bash
php bin/console.php sync:pull all
```

Или по расписанию раз в 5 минут.

### 10.4. Healthcheck

```bash
curl -s "https://<домен>/health?token=<HEALTH_TOKEN>"
```

Смотреть:

- `status`;
- `database.ok`;
- `queue.dead`;
- рост `queue.pending`;
- `last_sync`.

### 10.5. Логи

- `var/logs/app.log` — приложение;
- `var/logs/cron.log` — cron;
- `var/logs/pull.log` — pull;
- `var/logs/purge.log` — очистка.

### 10.6. Бэкапы

SQLite:

```bash
sqlite3 var/data.sqlite ".backup 'var/backup/data-$(date +%F).sqlite'"
```

MySQL:

```bash
mysqldump --single-transaction lastochka_b24 | gzip > backup-$(date +%F).sql.gz
```

---

## 11. Тесты

Запуск:

```bash
php tests/run.php
./tools/e2e.sh
```

Сейчас: **65 тестов**, все проходят.

Покрытие:

- каноническая схема: фильтрация, валидация, хеши;
- маппинг B24 → canonical → Lastochka и обратно;
- мультиполя B24;
- даты и часовые пояса;
- подпись HMAC и окно времени;
- `application_token`;
- предыдущие токены/секреты при ротации;
- очередь: reserve, lease, восстановление, complete, retry, dead;
- fencing: старый воркер не завершает перехваченную задачу;
- общий rate limiter для двух экземпляров;
- идемпотентный кеш ответов;
- маскирование телефонов и email в логах;
- лимит размера тела запроса;
- дедупликация по `event_key`;
- `event_id` и `version`;
- отбрасывание запоздавших событий;
- синхронизация компаний в обе стороны;
- защита от эха;
- событие `update` без существующей сделки создаёт проекцию;
- связи отправки и контакта с компанией;
- payload-first без `GET`;
- повторный `add` обновляет, а не дублирует;
- pull из B24 и «Ласточки»;
- end-to-end работа воркера.

E2E:

- поднимает mock API «Ласточки»;
- создаёт компанию и отправку через HTTP;
- проверяет данные.

---

## 12. Развёртывание

### 12.1. Требования

- PHP 8.2+;
- расширения `curl`, `pdo`, `pdo_sqlite` или `pdo_mysql`, `mbstring`, `json`;
- SQLite или MySQL 8.0+;
- HTTPS-домен;
- исходящий доступ к B24 и API «Ласточки».

### 12.2. Установка

```bash
cp .env.example .env
# заполнить секреты
php bin/console.php migrate
php bin/console.php status
php bin/console.php b24:ping
php bin/console.php lastochka:ping
```

### 12.3. Docker

`Dockerfile` — `php:8.3-fpm-alpine` с `pdo`, `pdo_sqlite`, `curl`,
`mbstring`. `docker-compose.yml` и `docker/crontab` — для локального запуска.

### 12.4. nginx

Корень — `public/`. Внутренние каталоги (`src`, `config`, `var`) не должны
быть доступны из веба.

### 12.5. Обновление

```bash
php bin/console.php status
tar -xzf dist/firmova-lastochka-b24.tar.gz -C /opt/lastochka-b24
php bin/console.php migrate
systemctl reload php8.3-fpm
```

### 12.6. Архив

```bash
tar --exclude='./.env' --exclude='./var' --exclude='./dist' --exclude='./.git' \
  -czf dist/firmova-lastochka-b24.tar.gz .
```

---

## 13. Ограничения и известные пробелы

1. **Платежи.** Запись в «Ласточку» не поддерживается, массовое чтение из B24
   не реализовано.
2. **Удаления.** События `delete` фиксируются, но не распространяются.
3. **Поиск сделки.** Fallback в B24 ищет только по `ID`/`external_id`, а не
   по `UF_CRM_LASTOCHKA_SHIPMENT_ID`, `UF_CRM_SHIPMENT_ID`,
   `UF_CRM_SHIPMENT_NUMBER`. При потере карты ID возможен дубль.
4. **Поиск клиента.** Fallback — только ИНН (компания) или email/phone
   (контакт). `UF_CRM_LASTOCHKA_ID` не используется.
5. **Дубли.** `findByFields()` не проверяет множественные совпадения.
6. **Валидация.** Проверяются только обязательные поля и типы; нет проверки
   ИНН, телефона, email, валюты, сумм и статусов.
7. **Ошибки.** Все исключения воркера, кроме `QUERY_LIMIT_EXCEEDED`,
   ретраятся одинаково; постоянные ошибки не отделены от временных.
8. **Очистка.** `maintenance.cleanup` не запланирован; `events` и `sync_log`
   автоматически не чистятся.
9. **Метрики.** Нет Prometheus/OpenTelemetry, только логи и healthcheck.
10. **Файлы.** Вложения не поддерживаются.

---

## 14. Карта файлов

| Путь | Назначение |
|---|---|
| `public/index.php` | HTTP-маршрутизация |
| `bin/console.php` | CLI |
| `bin/cron.php` | cron-воркер |
| `src/App.php` | контейнер зависимостей |
| `src/Http/B24WebhookController.php` | вебхук B24 |
| `src/Http/LastochkaWebhookController.php` | вебхук «Ласточки» |
| `src/Http/HealthController.php` | healthcheck |
| `src/Bitrix24/RestClient.php` | REST B24 |
| `src/Bitrix24/EntityGateway.php` | CRM-сущности B24 |
| `src/Bitrix24/UserFieldSetup.php` | UF-поля |
| `src/Bitrix24/WebhookVerifier.php` | проверка вебхука B24 |
| `src/Bitrix24/EventNormalizer.php` | нормализация событий B24 |
| `src/Lastochka/HttpApiClient.php` | REST «Ласточки» |
| `src/Lastochka/Signature.php` | HMAC |
| `src/Lastochka/WebhookVerifier.php` | проверка вебхука «Ласточки» |
| `src/Lastochka/EventNormalizer.php` | нормализация событий «Ласточки» |
| `src/Sync/SyncEngine.php` | оркестратор синхронизации |
| `src/Sync/Mapper.php` | маппинг |
| `src/Sync/Transformer.php` | преобразования |
| `src/Sync/Schema.php` | каноническая схема |
| `src/Sync/ConflictResolver.php` | конфликты |
| `src/Queue/Worker.php` | воркер и lease |
| `src/Support/RateLimiter.php` | общий rate limiter |
| `src/Support/RequestBody.php` | лимит тела запроса |
| `src/Storage/Repository/*` | репозитории |
| `config/config.php` | конфигурация |
| `config/mapping.php` | маппинг полей |
| `config/stages.php` | статусы |
| `migrations/sqlite/*` | миграции SQLite |
| `migrations/mysql/*` | миграции MySQL |
| `tests/*` | автотесты |
| `tools/*` | mock и e2e |

---

## 15. Связанные документы

1. [Архитектура и потоки данных](01-architecture.md)
2. [Контракт данных и маппинг](02-data-contract.md)
3. [Требования к API «Ласточки»](03-lastochka-api-requirements.md)
4. [Настройка Битрикс24](04-bitrix24-setup.md)
5. [Runbook](05-runbook.md)
6. [Тест-план](06-test-plan.md)
7. [Оценка и план](07-estimate-and-plan.md)
8. [Старт проекта](00-kickoff.md)
9. [Анкета маппинга](08-mapping-questionnaire.md)
10. [Сделки как основная сущность](09-deal-centric.md)
11. [Открытые вопросы](10-open-questions.md)
12. [Шаблон OpenAPI](lastochka-api-template.yaml)
