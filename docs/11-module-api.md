# API модуля интеграции

Модуль — event-driven сервис. Публичного CRUD API для создания отправок нет:
он принимает события от Битрикс24 и «Ласточки», ставит их в очередь и
синхронизирует данные.

Base URL:

```
https://lastochka.tw1.su
```

## 1. Эндпоинты

| Метод | Путь | Назначение |
|---|---|---|
| `POST` | `/webhook/lastochka` | события из «Ласточки» |
| `POST` | `/webhook/b24` | события из Битрикс24 (исходящий вебхук) |
| `GET` | `/health` | состояние очереди и синхронизации |
| `GET` | `/` | информация о сервисе |

## 2. POST /webhook/lastochka

Основной канал передачи данных из «Ласточки» в Битрикс24.

### Заголовки

| Заголовок | Обяз. | Описание |
|---|---|---|
| `Content-Type` | да | `application/json` |
| `X-Lastochka-Timestamp` | да | Unix-время в секундах |
| `X-Lastochka-Signature` | да | HMAC-SHA256 в hex |

### Подпись

```
signature = HMAC-SHA256(secret, timestamp + "." + raw_body)
```

- `secret` — `LASTOCHKA_WEBHOOK_SECRET`;
- `timestamp` — значение заголовка `X-Lastochka-Timestamp`;
- `raw_body` — тело запроса байт-в-байт;
- окно валидности — 300 секунд.

### Формат события

```json
{
  "id": "evt_123",
  "event": "shipment.updated",
  "resource": "shipment",
  "action": "update",
  "data": {
    "id": "LO-SHP-1",
    "shipment_id": "SH-201",
    "number": "201/12",
    "client_id": "LO-COU-1",
    "client_external_id": "101",
    "batch_number": "0012",
    "carrier_id": "TK-7",
    "route": "Минск → Москва",
    "weight_kg": 1250.5,
    "amount": 3200.5,
    "currency": "BYN",
    "status": "В Пути",
    "related_shipment_id": null
  },
  "timestamp": "2026-12-11T10:00:00Z"
}
```

Полный объект можно передавать в `data`, `payload`, `object`, `record` или
`item`. Если передан только `id`, модуль попробует получить объект через API
«Ласточки» (fallback).

### Поля отправки

| Поле | Тип | Обяз. | Описание |
|---|---|---|---|
| `id` | string | да | ID отправки в «Ласточке» |
| `shipment_id` | string | нет | Бизнес-ID отправки |
| `number` | string | нет | № отправки |
| `client_id` | string | нет | ID клиента в «Ласточке» |
| `client_external_id` | string | нет | ID клиента в Битрикс24 |
| `batch_number` | string | нет | № партии, ведущие нули сохраняются |
| `carrier_id` | string | нет | ID ТК |
| `route` | string | нет | Маршрут |
| `weight_kg` | number | нет | Вес, кг |
| `amount` | number | нет | Сумма |
| `currency` | string | нет | ISO 4217, например `BYN` |
| `status` | string | нет | `Новый`, `В Пути`, `Завершен` |
| `related_shipment_id` | string\|null | нет | Связанная отправка (возврат) |
| `external_id` | string | нет | ID сделки в Битрикс24 |
| `created_at` | string | нет | ISO 8601 |
| `updated_at` | string | нет | ISO 8601 |
| `deleted` | boolean | нет | Признак удаления |

### Поля компании

```json
{
  "id": "LO-COU-1",
  "external_id": "101",
  "name": "ООО «Ромашка»",
  "status": "active",
  "inn": "7701234567",
  "kpp": "770101001",
  "contract": "Д-2026/15",
  "address": "г. Минск, ул. Тестовая, д. 1",
  "created_at": "2026-12-01T10:00:00+03:00",
  "updated_at": "2026-12-01T10:00:00+03:00"
}
```

| Поле | Тип | Обяз. | Описание |
|---|---|---|---|
| `id` | string | да | ID компании в «Ласточке» |
| `external_id` | string | нет | ID компании в Битрикс24 |
| `name` | string | да | Название |
| `status` | string | нет | Статус клиента |
| `inn` | string | нет | ИНН, только цифры |
| `kpp` | string | нет | КПП, только цифры |
| `contract` | string | нет | Договор |
| `address` | string | нет | Адрес |

### Поля контакта

```json
{
  "id": "LO-CON-1",
  "external_id": "301",
  "last_name": "Иванов",
  "first_name": "Иван",
  "middle_name": "Иванович",
  "position": "Логист",
  "phone": "+375291234567",
  "email": "ivanov@example.by",
  "company_id": "LO-COU-1",
  "company_external_id": "101"
}
```

| Поле | Тип | Обяз. | Описание |
|---|---|---|---|
| `id` | string | да | ID контакта в «Ласточке» |
| `external_id` | string | нет | ID контакта в Битрикс24 |
| `last_name` | string | нет | Фамилия |
| `first_name` | string | нет | Имя |
| `middle_name` | string | нет | Отчество |
| `position` | string | нет | Должность |
| `phone` | string | нет | `+375...` или `+7...` |
| `email` | string | нет | Email |
| `company_id` | string | нет | ID компании в «Ласточке» |
| `company_external_id` | string | нет | ID компании в Битрикс24 |

### Действия

| `action` | Поведение |
|---|---|
| `add` / `created` | создать; если уже есть — обновить |
| `update` / `updated` | обновить только существующую; иначе `update_target_not_found` |
| `delete` / `deleted` | пока `delete_not_supported` |
| не передан | upsert: обновить или создать |

### Ответы

`200 OK` — событие принято:

```json
{
  "status": "accepted",
  "entity_type": "shipment",
  "entity_id": "LO-SHP-1",
  "action": "update",
  "mode": "payload"
}
```

`200 OK` — обмен отключён:

```json
{
  "status": "ignored",
  "entity_type": "shipment",
  "entity_id": "LO-SHP-1",
  "action": "update",
  "mode": "payload"
}
```

`200 OK` — дубликат:

```json
{"status": "duplicate"}
```

`400 Bad Request`:

```json
{"status": "bad_request", "reason": "invalid_json"}
```

`403 Forbidden`:

```json
{"status": "forbidden", "reason": "Неверная или просроченная подпись события «Ласточки»"}
```

`500 Internal Server Error`:

```json
{"status": "error", "message": "internal_error"}
```

`200` означает «принято и поставлено в очередь», а не «уже записано в B24».
Обработка асинхронная.

## 3. POST /webhook/b24

Служебный эндпоинт для исходящего вебхука Битрикс24. Не предназначен для
внешних потребителей.

- Content-Type: `application/x-www-form-urlencoded` или `application/json`.
- Проверка: `auth.application_token` = `B24_OUTGOING_TOKEN`.
- События: `ONCRMCOMPANY*`, `ONCRMCONTACT*`, `ONCRMDEAL*`.
- Ответ: `200 {"status":"accepted"}` или `{"status":"ignored"}`.

## 4. GET /health

Проверка состояния.

Параметры:

- `token` в query, либо заголовок `X-Health-Token`, если задан `HEALTH_TOKEN`.

Пример:

```bash
curl -s "https://lastochka.tw1.su/health?token=<HEALTH_TOKEN>"
```

Ответ `200`:

```json
{
  "status": "ok",
  "time": "2026-12-11T10:00:00Z",
  "app": {"name": "lastochka-b24", "env": "production"},
  "database": {"ok": true, "driver": "sqlite", "error": null},
  "queue": {"pending": 0, "running": 0, "done": 120, "dead": 0},
  "events": {"new": 0, "queued": 0, "processed": 120, "skipped": 3, "failed": 0},
  "maps": {"counterparty": 10, "contact": 15, "shipment": 40},
  "cursors": {"b24:shipment": "2026-12-11T10:00:00+03:00"},
  "last_sync": []
}
```

`503` — база данных недоступна.

## 5. GET /

Информация о сервисе:

```json
{
  "name": "lastochka-b24",
  "status": "ok",
  "endpoints": {
    "POST /webhook/b24": "события Битрикс24",
    "POST /webhook/lastochka": "события «Ласточки»",
    "GET /health": "состояние очереди и синхронизации"
  }
}
```

## 6. Идемпотентность и повторы

- Уникальный ключ события: источник + тип + сущность + ID + timestamp.
- Повторная доставка с тем же ключом → `200 {"status":"duplicate"}`.
- Повторная обработка безопасна: карта ID и хеши не создают дубль.
- При `5xx`/таймауте «Ласточка» может повторить запрос.
- Очередь делает retry с backoff; после исчерпания — dead-letter.

## 7. Ограничения

- Публичного API для чтения/создания сущностей нет.
- `GET` к API «Ласточки» используется только как fallback, если в вебхуке
  пришёл один `id`.
- Файлы не передаются.
- Платёжные сущности по умолчанию отключены (`SYNC_DIR_PAYMENT=off`).
- Пока `SYNC_ENTITIES=none`, события принимаются и пропускаются.

## 8. OpenAPI

Машиночитаемая спецификация:

```
docs/openapi-module.yaml
```
