# Сделки как основная сущность

Данные по отправкам ведутся в **сделках** Битрикс24. В сделке хранятся
параметры отправки, а клиент — это связанная **компания**, контакт — связанный
**контакт**.

```
Сделка (crm.deal) = Отправка
├── COMPANY_ID                      → Компания (клиент)
├── UF_CRM_SHIPMENT_ID              → ID отправки
├── UF_CRM_SHIPMENT_NUMBER          → № отправки
├── UF_CRM_BATCH_NUMBER             → № партии
├── UF_CRM_CARRIER_ID               → ID ТК
├── UF_CRM_ROUTE                    → Маршрут
├── UF_CRM_WEIGHT_KG                → Вес, кг
├── OPPORTUNITY                     → Сумма
├── CURRENCY_ID                     → Валюта
├── STAGE_ID                        → Статус отправки
└── UF_CRM_LASTOCHKA_SHIPMENT_ID    → ID отправки в «Ласточке»
```

## 1. Что синхронизируем

| Сущность | Битрикс24 | «Ласточка» | Направление |
|---|---|---|---|
| Отправка | Сделка (`crm.deal`) | `shipment` | ⇄ |
| Клиент | Компания (`crm.company`) | `counterparty` | ⇄ |
| Контакт | Контакт (`crm.contact`) | `contact` | ⇄ |

Направление по умолчанию — `both`. Для отправок в этой схеме правильная
настройка — только из «Ласточки» в Битрикс24:

```dotenv
SYNC_ENTITIES=counterparty,contact,shipment
SYNC_DIR_COUNTERPARTY=both
SYNC_DIR_CONTACT=both
SYNC_DIR_SHIPMENT=lastochka_to_b24
# Новые отправки создаёт только «Ласточка»
SYNC_CREATE_SHIPMENT=lastochka
```

Рекомендуется вынести отправки в отдельную воронку сделок и указать её
`CATEGORY_ID` в `B24_DEAL_CATEGORY_ID`. Тогда продажи и отправки не будут
смешиваться.

`SYNC_DIR_SHIPMENT=lastochka_to_b24` означает, что сделки в Битрикс24 —
проекция: модуль создаёт и обновляет их по событиям из «Ласточки», а ручные
изменения сделок в B24 обратно в «Ласточку» не уходят. События сделок B24
в этом режиме можно не подписывать или писать только в лог.

Если Битрикс24 не должен менять отправки вообще, поставьте:

```dotenv
SYNC_DIR_SHIPMENT=lastochka_to_b24
```

## 2. Поля отправки

| Поле | Битрикс24 | «Ласточка» |
|---|---|---|
| ID отправки | `UF_CRM_SHIPMENT_ID` | `shipment_id` |
| № отправки | `UF_CRM_SHIPMENT_NUMBER` | `number` |
| ID клиента | `COMPANY_ID` | `client_id` / `client_external_id` |
| № партии | `UF_CRM_BATCH_NUMBER` | `batch_number` |
| ID ТК | `UF_CRM_CARRIER_ID` | `carrier_id` |
| Маршрут | `UF_CRM_ROUTE` | `route` |
| Вес, кг | `UF_CRM_WEIGHT_KG` | `weight_kg` |
| Сумма | `OPPORTUNITY` | `amount` |
| Валюта | `CURRENCY_ID` | `currency` |
| Статус = стадия | `STAGE_ID` | `status` |
| Связанная отправка (возврат) | `UF_CRM_RELATED_SHIPMENT_ID` | `related_shipment_id` |
| ID в «Ласточке» | `UF_CRM_LASTOCHKA_SHIPMENT_ID` | `id` |
| ID сделки B24 | `ID` | `external_id` |

## 3. Поля клиента (компании)

| Поле | Битрикс24 | «Ласточка» |
|---|---|---|
| ID компании | `ID` | `external_id` |
| Название | `TITLE` | `name` |
| Статус клиента | `UF_CRM_CLIENT_STATUS` | `status` |
| ИНН | `UF_CRM_INN` | `inn` |
| КПП | `UF_CRM_KPP` | `kpp` |
| Договор | `UF_CRM_CONTRACT` | `contract` |
| Адрес | `UF_CRM_ADDRESS` | `address` |
| ID в «Ласточке» | `UF_CRM_LASTOCHKA_ID` | `id` |

## 4. Поля контакта

| Поле | Битрикс24 | «Ласточка» |
|---|---|---|
| Фамилия | `LAST_NAME` | `last_name` |
| Имя | `NAME` | `first_name` |
| Отчество | `SECOND_NAME` | `middle_name` |
| Должность | `POST` | `position` |
| Телефон | `PHONE` | `phone` |
| Email | `EMAIL` | `email` |
| ID компании | `COMPANY_ID` | `company_id` / `company_external_id` |
| ID контакта B24 | `ID` | `external_id` |
| ID в «Ласточке» | `UF_CRM_LASTOCHKA_ID` | `id` |

## 5. Статусы отправки

Статус отправки — это стадия сделки. Предварительная карта:

| Статус «Ласточки» | Код | Стадия B24 |
|---|---|---|
| Принят (синоним — `Новый`) | `new` | `C2:NEW` |
| В Пути | `in_transit` | `C2:EXECUTING` |
| Завершен | `completed` | `C2:WON` |

Воронка «Отправки» (`CATEGORY_ID=2`): `C2:NEW`, `C2:EXECUTING`, `C2:WON`.
Список: `php bin/console.php b24:stages`.

## 6. События

Достаточно:

- `ONCRMDEALADD`, `ONCRMDEALUPDATE`, `ONCRMDEALDELETE` — отправки;
- `ONCRMCOMPANYADD`, `ONCRMCOMPANYUPDATE`, `ONCRMCOMPANYDELETE` — клиенты;
- `ONCRMCONTACTADD`, `ONCRMCONTACTUPDATE`, `ONCRMCONTACTDELETE` — контакты.

Если компании/контакты не синхронизируются отдельно — только события сделок.

## 7. Согласовано

- Отправку создаёт **«Ласточка»**; в Битрикс24 создаётся сделка.
- **Одна сделка = одна отправка.**
- **Файлы не нужны** на текущем этапе.
- **№ партии — строка**, ведущие нули сохраняются.
- **Статус отправки — это стадия сделки** (`STAGE_ID`).
- **Возвраты** — отдельные отправки, передаются как новые; связь с завершённой отправкой — `relatedShipmentId`.

## 8. Что осталось уточнить

1. **ID ТК** — строка или справочник?
2. **Валюта** — BYN, RUB или мультивалютность?
3. **Кто владелец стадии сделки** — «Ласточка» (статус отправки) или Битрикс24 (ручное перетаскивание)?
4. **Статус клиента** — UF-поле или активность/стадия?
5. **Телефон** — только `+375`/`+7` или есть другие страны?
6. **Список стадий сделки** — коды и названия, включая префикс воронки.

## 9. Что уже готово

- `shipment` → `crm.deal` (get/list/add/update/delete);
- `counterparty` → `crm.company`;
- `contact` → `crm.contact`;
- события и pull по `DATE_MODIFY`;
- маппинг под указанные поля;
- связь отправки с клиентом и контакта с компанией;
- payload-first: полный объект из вебхука «Ласточки» без GET к API;
- защита от дублей и эха;
- 65 тестов, включая отправку, клиента и контакт.
