# Анкета маппинга полей

Заполнено по согласованному списку данных. Осталось подтвердить коды UF-полей
в Битрикс24, названия полей в API «Ласточки» и статусы.

Обозначения:

- **Направление**: `→` — из Битрикс24 в «Ласточку», `←` — обратно, `⇄` — оба.
- **Обяз.**: обязательное поле при создании.
- **Преобразование**: `trim`, `digits`, `phone`, `datetime`, `money`, `enum`,
  `multi`.

## 1. Отправка

| Каноническое поле | Битрикс24 | Ласточка | Направление | Обяз. | Преобразование / комментарий |
|---|---|---|---|---|---|
| `shipmentId` | `UF_CRM_SHIPMENT_ID` | `shipment_id` | ⇄ | | string |
| `number` | `UF_CRM_SHIPMENT_NUMBER` | `number` | ⇄ | | string |
| `clientB24Id` | `COMPANY_ID` | `client_external_id` | ⇄ | | string, ID компании B24 |
| `clientLastochkaId` | `UF_CRM_LASTOCHKA_CLIENT_ID` | `client_id` | ⇄ | | string |
| `batchNumber` | `UF_CRM_BATCH_NUMBER` | `batch_number` | ⇄ | | string |
| `carrierId` | `UF_CRM_CARRIER_ID` | `carrier_id` | ⇄ | | string или код справочника |
| `route` | `UF_CRM_ROUTE` | `route` | ⇄ | | trim |
| `weightKg` | `UF_CRM_WEIGHT_KG` | `weight_kg` | ⇄ | | money, кг |
| `amount` | `OPPORTUNITY` | `amount` | ⇄ | | money |
| `currency` | `CURRENCY_ID` | `currency` | ⇄ | | upper, ISO 4217 |
| `status` | `STAGE_ID` | `status` | ⇄ | | стадия сделки; enum при различии кодов |
| `relatedShipmentId` | `UF_CRM_RELATED_SHIPMENT_ID` | `related_shipment_id` | ⇄ | | связь возврата с завершённой отправкой |
| `b24Id` | `ID` | `external_id` | → | | string |
| `lastochkaId` | `UF_CRM_LASTOCHKA_SHIPMENT_ID` | `id` | ← | | string |
| `createdAt` | `DATE_CREATE` | `created_at` | ← | | datetime |
| `updatedAt` | `DATE_MODIFY` | `updated_at` | ← | | datetime |
| `deleted` | — | `deleted` | ← | | bool |

## 2. Клиент (Компания)

| Каноническое поле | Битрикс24 | Ласточка | Направление | Обяз. | Преобразование / комментарий |
|---|---|---|---|---|---|
| `name` | `TITLE` | `name` | ⇄ | да | trim |
| `clientStatus` | `UF_CRM_CLIENT_STATUS` | `status` | ⇄ | | trim или enum |
| `inn` | `UF_CRM_INN` | `inn` | ⇄ | | digits, хранить строкой |
| `kpp` | `UF_CRM_KPP` | `kpp` | ⇄ | | digits, хранить строкой |
| `contract` | `UF_CRM_CONTRACT` | `contract` | ⇄ | | trim |
| `address` | `UF_CRM_ADDRESS` | `address` | ⇄ | | trim |
| `b24Id` | `ID` | `external_id` | → | | string |
| `lastochkaId` | `UF_CRM_LASTOCHKA_ID` | `id` | ← | | string |
| `createdAt` | `DATE_CREATE` | `created_at` | ← | | datetime |
| `updatedAt` | `DATE_MODIFY` | `updated_at` | ← | | datetime |
| `deleted` | — | `deleted` | ← | | bool |

## 3. Клиент (Контакт)

| Каноническое поле | Битрикс24 | Ласточка | Направление | Обяз. | Преобразование / комментарий |
|---|---|---|---|---|---|
| `lastName` | `LAST_NAME` | `last_name` | ⇄ | | trim |
| `firstName` | `NAME` | `first_name` | ⇄ | | trim |
| `middleName` | `SECOND_NAME` | `middle_name` | ⇄ | | trim |
| `position` | `POST` | `position` | ⇄ | | trim |
| `phone` | `PHONE` | `phone` | ⇄ | | multi + phone, `+375`/`+7` |
| `email` | `EMAIL` | `email` | ⇄ | | multi + lower |
| `companyB24Id` | `COMPANY_ID` | `company_external_id` | ⇄ | | string |
| `companyLastochkaId` | `UF_CRM_LASTOCHKA_COMPANY_ID` | `company_id` | ⇄ | | string |
| `b24Id` | `ID` | `external_id` | → | | string |
| `lastochkaId` | `UF_CRM_LASTOCHKA_ID` | `id` | ← | | string |
| `createdAt` | `DATE_CREATE` | `created_at` | ← | | datetime |
| `updatedAt` | `DATE_MODIFY` | `updated_at` | ← | | datetime |

## 4. Статусы

Нужно заполнить соответствие статусов «Ласточки» и этапов/полей Битрикс24.

### Статус отправки

| Статус «Ласточки» | Код | Стадия Битрикс24 (предварительно) | Комментарий |
|---|---|---|---|
| Новый | `new` | `C2:NEW` | |
| В Пути | `in_transit` | `C2:EXECUTING` | |
| Завершен | `completed` | `C2:WON` | |

Возвраты — отдельные отправки, передаются как новые (`new`). Связь с
завершённой отправкой — `relatedShipmentId`.

### Статус клиента

| Статус «Ласточки» | Код | Поле Битрикс24 | Комментарий |
|---|---|---|---|
| Активный | `active` | `active` | |
| Заблокирован | `blocked` | `blocked` | |
| Архивный | `archived` | `archived` | |

## 5. Согласовано

- Отправку создаёт **«Ласточка»**.
- **Одна сделка = одна отправка.**
- **Файлы не нужны** на текущем этапе.
- **№ партии — строка**, ведущие нули сохраняются.

## 6. Вопросы, которые остались

1. **ID ТК** — строка или справочник? Если справочник, нужен список значений.
2. **Валюта** — BYN, RUB или мультивалютность?
3. **Кто владелец стадии сделки** — «Ласточка» или Битрикс24?
4. **Статус клиента** — отдельное UF-поле или стадия/активность?
5. **Телефон** — только `+375`/`+7` или есть другие страны?
6. **ИНН/КПП** — хранить строкой (рекомендуется) или числом?
7. **Стадии сделки** — подтвердить: `C2:NEW`, `C2:EXECUTING`, `C2:WON`.
