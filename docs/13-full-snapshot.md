# Приём полных снимков «Ласточки» (company / contact / shipment)

Документ описывает адаптацию интеграции к согласованной модели обмена:
каждое событие `created` / `updated` содержит **полный актуальный снимок**
сущности. Официального API-контракта «Ласточки» пока нет, поэтому раздел
«Открытые вопросы» фиксирует то, что требует подтверждения.

## 1. Входящий конверт

```json
{
  "entity_type": "company",
  "event": "created",
  "event_id": "5d0c7b9e-3a41-5f0e-9c2b-6e1f4a8d7c30",
  "timestamp": "2026-12-10T07:08:00Z",
  "data": {}
}
```

| Поле | Правило |
|---|---|
| `entity_type` | `company`, `contact`, `shipment` |
| `event` | `created`, `updated`, `deleted` |
| `event_id` | непустая строка; используется для дедупликации |
| `timestamp` | ISO 8601 с явным часовым поясом (`Z` или `±hh:mm`) |
| `data` | объект — полный снимок сущности |

`company` во внутренней модели соответствует `counterparty`
(компания Битрикс24). Переименование внутреннего типа не выполнялось.

Некорректный конверт или снимок отклоняется с HTTP `400` и кодом причины:
`invalid_entity_type`, `invalid_event`, `invalid_event_id`,
`invalid_timestamp`, `invalid_data`, `missing_field:<name>`,
`invalid_field_type:<name>`.

Исторические форматы событий без `entity_type` продолжают обрабатываться
как раньше.

## 2. Поля снимков и маппинг

### Компания (`company` → `counterparty`)

| Снимок | Каноническое поле | Битрикс24 | Обязательное |
|---|---|---|---|
| `id` | `lastochkaId` | `UF_CRM_LASTOCHKA_ID` | да |
| `name` | `name` | `TITLE` | да |
| `status` | `clientStatus` | `UF_CRM_CLIENT_STATUS` | нет |
| `inn` | `inn` | `UF_CRM_INN` | нет |
| `kpp` | `kpp` | `UF_CRM_KPP` | нет |
| `contract` | `contract` | `UF_CRM_CONTRACT` | нет |
| `address` | `address` | `UF_CRM_ADDRESS` | нет |

`inn` и `kpp` передаются и хранятся строками, ведущие нули сохраняются.
В текущей конфигурации `inn`/`kpp` остаются полями, которыми владеет
Битрикс24 (`sync.conflict.counterparty.field_owners`). Если «Ласточка»
должна быть источником истины и для них, владельцев нужно убрать.

### Контакт (`contact`)

| Снимок | Каноническое поле | Битрикс24 | Обязательное |
|---|---|---|---|
| `id` | `lastochkaId` | `UF_CRM_LASTOCHKA_ID` | да |
| `last_name` | `lastName` | `LAST_NAME` | да |
| `first_name` | `firstName` | `NAME` | да |
| `middle_name` | `middleName` | `SECOND_NAME` | нет, допускает `null` |
| `position` | `position` | `POST` | нет, допускает `null` |
| `phone` | `phone` | `PHONE` | да |
| `email` | `email` | `EMAIL` | да |
| `company_id` | `companyLastochkaId` | `UF_CRM_LASTOCHKA_COMPANY_ID` | да |

Связь с компанией: `company_id` → `entity_map.lastochka_id` компании →
`COMPANY_ID` в Битрикс24.

### Отправка (`shipment`)

| Снимок | Каноническое поле | Битрикс24 | Обязательное |
|---|---|---|---|
| `id` | `lastochkaId` | `UF_CRM_LASTOCHKA_SHIPMENT_ID` | да |
| `number` | `number` | `UF_CRM_SHIPMENT_NUMBER` | да |
| `client_id` | `clientLastochkaId` | `UF_CRM_LASTOCHKA_CLIENT_ID` | да |
| `batch_number` | `batchNumber` | `UF_CRM_BATCH_NUMBER` | да, integer |
| `transport_company` | `carrierId` | `UF_CRM_CARRIER_ID` | да |
| `route` | `route` | `UF_CRM_ROUTE` | да |
| `weight` | `weightKg` | `UF_CRM_WEIGHT_KG` | да, number |
| `amount` | `amount` | `OPPORTUNITY` | да, number |
| `currency` | `currency` | `CURRENCY_ID` | да |
| `status` | `status` | `STAGE_ID` | да |

Связь с компанией: `client_id` → `entity_map.lastochka_id` компании →
`COMPANY_ID` в Битрикс24.

Для чтения сохранены исторические синонимы `carrier_id` и `weight_kg`.
Запись в «Ласточку» идёт в новые имена `transport_company` и `weight`.

`transport_company` хранится в существующем строковом поле
`UF_CRM_CARRIER_ID` (ID поля не менялся). Если бизнесу нужно разделить
«ID транспортной компании» и «название ТК», потребуется новое поле,
например `UF_CRM_TRANSPORT_COMPANY` (string).

## 3. Полный снимок: `null` и отсутствие поля

Правила реализованы в `Sync\Mapper` и `Sync\ConflictResolver`:

| Ситуация | Поведение |
|---|---|
| Поле присутствует со значением | значение записывается |
| Поле присутствует со значением `null` | поле очищается, если для него задано правило `write_null` |
| Поле отсутствует | существующее значение сохраняется |
| `created` | создаётся новая запись; обязательные поля проверяются |
| `updated` | обновляется существующая запись; отсутствующие необязательные поля не затираются |

Правила очистки (`write_null` + `null_value`):

- компания: `status`, `inn`, `kpp`, `contract`, `address` → `''` в B24;
- контакт: `middle_name`, `position` → `''` в B24;
- обязательные поля (`name`, `last_name`, `first_name`, `phone`, `email`,
  `company_id`, все обязательные поля отправки) при `null` считаются
  отсутствующими и отклоняются.

Для полей-мультизначений (`PHONE`, `EMAIL`) правило очистки не включено:
контракт помечает их как строки, а не `string|null`.

## 4. Идемпотентность и порядок событий

- Дедупликация — по `event_id`: ключ `lastochka:event:<event_id>`.
  Повторная доставка возвращает `duplicate`, вторая задача не создаётся.
- Новое изменение сущности должно иметь новый `event_id`.
- `version` не обязательна и не добавлялась в контракт. Если она передана,
  продолжает работать прежняя проверка `entity_map.lastochka_version`.
- Дополнительно хранится `entity_map.lastochka_event_at` — время последнего
  успешно применённого события.
- Событие со строго более старым `timestamp` пропускается с причиной
  `stale_event`.
- Событие с тем же `timestamp`, но другим содержимым пропускается с причиной
  `ambiguous_event_order`: актуальное состояние не перезаписывается.
- Для полного снимка с `timestamp` поля без явного владельца разрешаются по
  правилу «побеждает источник» (`source_wins`). Это не сравнение часов B24 и
  «Ласточки», а применение полного текущего состояния после проверки порядка
  событий «Ласточки».

Ограничение: без монотонной версии нельзя надёжно различить два разных
события с одинаковым `timestamp`. Безопасный вариант — не перезаписывать
состояние и логировать `ambiguous_event_order`. Рекомендуемое развитие
контракта — необязательное монотонное поле `version`/`sequence`, которое при
наличии имеет приоритет над `timestamp`.

## 5. Удаление

Событие `deleted` принимается, сохраняется в inbox и доходит до worker.
Распространение удаления в Битрикс24 по-прежнему выключено: worker
возвращает `delete_not_supported`, данные в B24 остаются. Это соответствует
текущей архитектуре (удаление не распространяется). Если нужно удаление или
soft-delete, требуется отдельное бизнес-решение и настройка.

## 5.1. Строгий режим связанной компании

По умолчанию включён:

```dotenv
SYNC_REQUIRE_LINKED_COMPANY=true
```

Поведение:

- `shipment` и `contact` не создаются, если компания из `client_id` /
  `company_id` не найдена и не синхронизирована;
- задача не завершается успешно, а уходит в retry с существующим backoff;
- при появлении компании следующая попытка создаёт сущность уже с
  `COMPANY_ID`;
- после исчерпания попыток задача уходит в DLQ;
- DLQ-событие пишется в лог как `error` с префиксом `DLQ:`;
- при заданном `ALERT_WEBHOOK_URL` отправляется JSON-уведомление
  `lastochka.dlq`.

Текущая политика retry (8 попыток) даёт около 1 часа до DLQ. Точное время
зависит от backoff и момента, когда worker забирает задачу.

Отключение возвращает прежнее best-effort поведение:

```dotenv
SYNC_REQUIRE_LINKED_COMPANY=false
```

Тогда сделка/контакт могут быть созданы без `COMPANY_ID`.

## 6. Пользовательские поля Битрикс24

Новые `UF_CRM_*` для приёма полного снимка **не требуются**. Используются
существующие поля из `config/mapping.php`:

- компании: `UF_CRM_LASTOCHKA_ID`, `UF_CRM_CLIENT_STATUS`, `UF_CRM_INN`,
  `UF_CRM_KPP`, `UF_CRM_CONTRACT`, `UF_CRM_ADDRESS`;
- контакты: `UF_CRM_LASTOCHKA_ID`, `UF_CRM_LASTOCHKA_COMPANY_ID`;
- сделки: `UF_CRM_LASTOCHKA_SHIPMENT_ID`, `UF_CRM_LASTOCHKA_CLIENT_ID`,
  `UF_CRM_SHIPMENT_NUMBER`, `UF_CRM_BATCH_NUMBER`, `UF_CRM_CARRIER_ID`,
  `UF_CRM_ROUTE`, `UF_CRM_WEIGHT_KG`.

`UF_CRM_SHIPMENT_ID` (бизнес-ID отправки) в новом контракте не передаётся и
остаётся пустым; внешний ID хранится в `UF_CRM_LASTOCHKA_SHIPMENT_ID`.

## 7. Открытые вопросы к команде «Ласточки»

1. Полный список статусов отправки. `Принят` подтверждён как канонический
   `new` (стадия `C2:NEW`); `Новый` сохранён как исторический синоним.
   Остальные статусы за пределами `Новый`/`В Пути`/`Завершен` всё ещё
   требуют словаря «Ласточки» → `STAGE_ID`.
2. Должна ли «Ласточка» быть владельцем `inn`/`kpp` компании? Сейчас эти
   поля принадлежат Битрикс24.
3. Могут ли `phone`/`email` приходить как `null`? Если да, нужно правило
   очистки мультиполей.
4. Будет ли передаваться монотонная `version`/`sequence`? Это снимет
   неоднозначность одинаковых `timestamp`.
5. Нужно ли распространять `deleted` в Битрикс24 (удаление или soft-delete)?
6. Нужно ли отдельное поле для названия ТК вместо `UF_CRM_CARRIER_ID`?
7. Является ли `batch_number` строго целым и неотрицательным? Сейчас
   принимается любой `integer`.
8. Обязателен ли `event_id` всегда? Сейчас его наличие можно включить
   настройкой `LASTOCHKA_WEBHOOK_REQUIRE_EVENT_ID`.
