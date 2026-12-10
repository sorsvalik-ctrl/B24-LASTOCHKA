# Контракт данных и маппинг

Согласованный список данных:

- **Отправка** → сделка Битрикс24 / `shipment` в «Ласточке».
- **Клиент (Компания)** → компания Битрикс24 / `counterparty` в «Ласточке».
- **Клиент (Контакт)** → контакт Битрикс24 / `contact` в «Ласточке».

Каноническая модель — внутренний стабильный формат. Обмен:

```
Битрикс24 ──► toCanonical('b24') ──► Canonical ──► fromCanonical('lastochka') ──► Ласточка
Ласточка  ──► toCanonical('lastochka') ──► Canonical ──► fromCanonical('b24') ──► Битрикс24
```

## 1. Отправка (`shipment`)

| Поле | Тип | Обяз. | Описание | Битрикс24 | Ласточка |
|---|---|---|---|---|---|
| `shipmentId` | string | | ID отправки | `UF_CRM_SHIPMENT_ID` | `shipment_id` |
| `number` | string | | № отправки | `UF_CRM_SHIPMENT_NUMBER` | `number` |
| `clientB24Id` | string | | ID клиента (компании) в B24 | `COMPANY_ID` | `client_external_id` |
| `clientLastochkaId` | string | | ID клиента в «Ласточке» | `UF_CRM_LASTOCHKA_CLIENT_ID` | `client_id` |
| `batchNumber` | string | | № партии (строка, ведущие нули сохраняются) | `UF_CRM_BATCH_NUMBER` | `batch_number` |
| `carrierId` | string | | ID ТК (строка или код справочника) | `UF_CRM_CARRIER_ID` | `carrier_id` |
| `route` | string | | Маршрут | `UF_CRM_ROUTE` | `route` |
| `weightKg` | float | | Вес, кг | `UF_CRM_WEIGHT_KG` | `weight_kg` |
| `amount` | float | | Сумма | `OPPORTUNITY` | `amount` |
| `currency` | string | | Валюта (ISO 4217) | `CURRENCY_ID` | `currency` |
| `status` | string | | Статус отправки = стадия сделки | `STAGE_ID` | `status` |
| `relatedShipmentId` | string | | ID завершённой отправки для возврата | `UF_CRM_RELATED_SHIPMENT_ID` | `related_shipment_id` |
| `b24Id` | string | | ID сделки | `ID` | `external_id` |
| `lastochkaId` | string | | ID отправки в «Ласточке» | `UF_CRM_LASTOCHKA_SHIPMENT_ID` | `id` |
| `createdAt` | string | | UTC ISO-8601 | `DATE_CREATE` | `created_at` |
| `updatedAt` | string | | UTC ISO-8601 | `DATE_MODIFY` | `updated_at` |
| `deleted` | bool | | Признак удаления | — | `deleted` |
| `raw` | array | | Исходный объект | — | — |

> `shipmentId` — бизнес-ID отправки. `b24Id` и `lastochkaId` — системные ID.
> Если в «Ласточке» ID отправки совпадает с системным `id`, в маппинге
> `shipmentId` можно указать `id`.

## 2. Клиент (Компания) (`counterparty`)

| Поле | Тип | Обяз. | Описание | Битрикс24 | Ласточка |
|---|---|---|---|---|---|
| `name` | string | да | Название | `TITLE` | `name` |
| `clientStatus` | string | | Статус клиента | `UF_CRM_CLIENT_STATUS` | `status` |
| `inn` | string | | ИНН | `UF_CRM_INN` | `inn` |
| `kpp` | string | | КПП | `UF_CRM_KPP` | `kpp` |
| `contract` | string | | Договор | `UF_CRM_CONTRACT` | `contract` |
| `address` | string | | Адрес | `UF_CRM_ADDRESS` | `address` |
| `b24Id` | string | | ID компании | `ID` | `external_id` |
| `lastochkaId` | string | | ID клиента | `UF_CRM_LASTOCHKA_ID` | `id` |
| `createdAt` | string | | UTC ISO-8601 | `DATE_CREATE` | `created_at` |
| `updatedAt` | string | | UTC ISO-8601 | `DATE_MODIFY` | `updated_at` |
| `deleted` | bool | | Признак удаления | — | `deleted` |
| `raw` | array | | Исходный объект | — | — |

> ИНН и КПП в Битрикс24 храним **строками**, иначе теряются ведущие нули.
> В «Ласточке» поле может быть числом — тогда в маппинге ставится `int`.

## 3. Клиент (Контакт) (`contact`)

| Поле | Тип | Обяз. | Описание | Битрикс24 | Ласточка |
|---|---|---|---|---|---|
| `lastName` | string | | Фамилия | `LAST_NAME` | `last_name` |
| `firstName` | string | | Имя | `NAME` | `first_name` |
| `middleName` | string | | Отчество | `SECOND_NAME` | `middle_name` |
| `position` | string | | Должность | `POST` | `position` |
| `phone` | string | | Телефон, `+375`/`+7` | `PHONE` | `phone` |
| `email` | string | | Email | `EMAIL` | `email` |
| `companyB24Id` | string | | ID связанной компании B24 | `COMPANY_ID` | `company_external_id` |
| `companyLastochkaId` | string | | ID компании в «Ласточке» | `UF_CRM_LASTOCHKA_COMPANY_ID` | `company_id` |
| `b24Id` | string | | ID контакта | `ID` | `external_id` |
| `lastochkaId` | string | | ID контакта в «Ласточке» | `UF_CRM_LASTOCHKA_ID` | `id` |
| `createdAt` | string | | UTC ISO-8601 | `DATE_CREATE` | `created_at` |
| `updatedAt` | string | | UTC ISO-8601 | `DATE_MODIFY` | `updated_at` |
| `deleted` | bool | | Признак удаления | — | `deleted` |
| `raw` | array | | Исходный объект | — | — |

## 4. Маппинг

Всё описано в `config/mapping.php`:

```php
EntityType::SHIPMENT => [
    'b24' => ['entity' => 'deal', 'id_field' => 'ID', 'fields' => $shipmentFields],
    'lastochka' => ['resource' => 'shipment', 'id_field' => 'id', 'fields' => $shipmentFields],
    'match' => [
        'b24' => ['ID'],
        'lastochka' => ['external_id', 'shipment_id', 'number'],
    ],
],
```

Поле:

```php
'weightKg' => [
    'b24' => 'UF_CRM_WEIGHT_KG',
    'lastochka' => 'weight_kg',
    'transform' => 'money',
],
```

- `b24` / `lastochka` — имя поля в системе;
- `transform` — преобразование;
- `write` — можно ли писать поле (`false` для ID и служебных дат);
- `resource` — имя ресурса в API «Ласточки»;
- `match` — поля для первичного сопоставления, если карты ID ещё нет.

### Преобразования

| Тип | Чтение | Запись |
|---|---|---|
| `trim` | обрезает пробелы | обрезает пробелы |
| `lower` / `upper` | регистр | регистр |
| `digits` | только цифры | только цифры |
| `phone` | приводит к `+375`/`+7` | то же |
| `money` | float, 2 знака | float, 2 знака |
| `bool` | `1/Y/true` → bool | bool |
| `datetime` | UTC ISO-8601 | в часовой пояс из `timezone` |
| `multi` | первое значение из массива B24 | упаковывает скаляр в `[['VALUE'=>..., 'VALUE_TYPE'=>'WORK']]` |
| `enum` | значение → каноническое | каноническое → значение |

### Телефон

`phone` приводит номер к виду `+375XXXXXXXXX` или `+7XXXXXXXXXX`:

- `+375 (29) 123-45-67` → `+375291234567`;
- `8 (999) 123-45-67` → `+79991234567`;
- `+7 999 123-45-67` → `+79991234567`.

Если номер не соответствует формату, он сохраняется как есть (только цифры
и ведущий `+`). Валидацию можно ужесточить в `Transformer::phone`.

## 5. Идентификаторы и сопоставление

1. **Карта `entity_map`** — главный источник:
   `(entity_type, b24_id, lastochka_id)`.
2. **`external_id` в «Ласточке»** — ID Битрикс24. Нужен для восстановления
   связи, если локальная БД потеряна.
3. **`UF_CRM_LASTOCHKA_*` в Битрикс24** — ID «Ласточки».

При отсутствии карты:

1. Прямая загрузка по `b24Id` / `lastochkaId`.
2. Поиск по `external_id`.
3. Поиск по `match`-полям:
   - компания — ИНН;
   - контакт — email/телефон;
   - отправка — `external_id`, `shipment_id`, `number`.

> Требование к «Ласточке»: хранить `external_id` и не менять его.

## 5.1. Версия и порядок событий

Вебхук «Ласточки» может содержать:

- `event_id` — стабильный ID доставки; по нему отбрасываются повторы;
- `version` — монотонная версия сущности.

Последняя успешно применённая версия хранится в
`entity_map.lastochka_version`. Событие с версией меньше или равной уже
применённой пропускается с причиной `stale_event`. Если `version` в событии
нет, порядок проверяется по `timestamp` события (см.
[docs/13-full-snapshot.md](13-full-snapshot.md)). Время последнего
применённого события хранится в `entity_map.lastochka_event_at`. Событие со
строго более старым `timestamp` пропускается; при одинаковом `timestamp` и
разных данных применяется безопасное правило «не перезаписывать»
(`ambiguous_event_order`).

При `SYNC_REQUIRE_LINKED_COMPANY=true` (по умолчанию) `shipment` и `contact`
не создаются, если связанная компания не найдена. Задача уходит в retry, а
после исчерпания попыток — в DLQ. Подробнее — в
[docs/13-full-snapshot.md](13-full-snapshot.md).

`event_id` и `version` не являются бизнес-полями и не пишутся в Битрикс24.

## 6. Даты, время, валюта

- Каноническая модель — UTC, `Y-m-d\TH:i:s\Z`.
- Битрикс24 отдаёт даты с офсетом портала; преобразование — в `Transformer`.
- Для «Ласточки» часовой пояс задаётся в `transform`:
  ```php
  'transform' => ['type' => 'datetime', 'timezone' => 'Europe/Minsk']
  ```
- Валюта — ISO 4217. По умолчанию `BYN` (можно изменить
  `SYNC_DEFAULT_CURRENCY`).
- Суммы и вес — `float` с двумя знаками.

## 7. Статусы

Статус отправки — это стадия сделки. Соответствие задаётся в
`config/stages.php`:

| Статус «Ласточки» | Канонический код | Стадия B24 (предварительно) |
|---|---|---|
| Принят (исторический синоним — `Новый`) | `new` | `C2:NEW` |
| В Пути | `in_transit` | `C2:EXECUTING` |
| Завершен | `completed` | `C2:WON` |

Возвраты — это **отдельные отправки**, которые передаются как новые
(`status = new`). Связь с завершённой отправкой — в `relatedShipmentId`
(поле `UF_CRM_RELATED_SHIPMENT_ID` / `related_shipment_id`).

Воронка «Отправки» (`CATEGORY_ID=2`): `C2:NEW`, `C2:EXECUTING`, `C2:WON`.
Список: `php bin/console.php b24:stages`.

`config/stages.php` содержит три карты:

- `b24` — стадия B24 → канонический статус;
- `lastochka` — статус «Ласточки» → канонический статус;
- `lastochka_write` — канонический статус → значение для записи в «Ласточку».

Если «Ласточка» принимает коды, а не подписи, замените значения в
`lastochka_write` на коды.

## 8. Конфликты: рекомендуемая матрица

| Поле | Владелец | Комментарий |
|---|---|---|
| `counterparty.name`, `inn`, `kpp`, `contract`, `address` | Битрикс24 | Реквизиты ведутся в CRM |
| `contact.*` | Битрикс24 | Контактные данные |
| `shipment.*` | «Ласточка» | Сделка — проекция; B24 не является источником изменений |
| `shipment.status` | «Ласточка» | Стадия сделки; при необходимости enum-маппинг |

Матрица — стартовая; уточняется бизнесом. Для отправок по умолчанию
включён режим `lastochka_to_b24`: все поля принадлежат «Ласточке».

## 9. Удаление и файлы

- Удаление по умолчанию **не распространяется**: событие фиксируется в
  журнале, данные остаются.
- Файлы на текущем этапе не нужны и не синхронизируются.

## 10. Как добавить поле

1. Добавить поле в `Schema::FIELDS`.
2. Добавить строку в `config/mapping.php`.
3. Создать UF-поле в Битрикс24 или заменить код на существующий.
4. Добавить тест в `tests/MapperTest.php`.
5. При необходимости добавить владельца в `sync.conflict`.

## 11. Как добавить сущность

1. Константа в `Sync\EntityType`.
2. Поля в `Sync\Schema`.
3. Методы в `Bitrix24\EntityGateway`.
4. Путь ресурса в `config/config.php`.
5. Маппинг в `config/mapping.php`.
6. Тест.
