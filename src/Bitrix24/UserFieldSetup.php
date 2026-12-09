<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Bitrix24;

/**
 * Идемпотентное создание пользовательских полей Битрикс24.
 *
 * По умолчанию только показывает план. Создание — с флагом --apply.
 */
final class UserFieldSetup
{
    /** @var array<string, array<string, array{type: string, label: string}>> */
    private const FIELDS = [
        'company' => [
            'UF_CRM_LASTOCHKA_ID' => ['type' => 'string', 'label' => 'ID в «Ласточке»'],
            'UF_CRM_CLIENT_STATUS' => ['type' => 'string', 'label' => 'Статус клиента'],
            'UF_CRM_INN' => ['type' => 'string', 'label' => 'ИНН'],
            'UF_CRM_KPP' => ['type' => 'string', 'label' => 'КПП'],
            'UF_CRM_CONTRACT' => ['type' => 'string', 'label' => 'Договор'],
            'UF_CRM_ADDRESS' => ['type' => 'string', 'label' => 'Адрес'],
        ],
        'contact' => [
            'UF_CRM_LASTOCHKA_ID' => ['type' => 'string', 'label' => 'ID в «Ласточке»'],
            'UF_CRM_LASTOCHKA_COMPANY_ID' => ['type' => 'string', 'label' => 'ID компании в «Ласточке»'],
        ],
        'deal' => [
            'UF_CRM_LASTOCHKA_SHIPMENT_ID' => ['type' => 'string', 'label' => 'ID отправки в «Ласточке»'],
            'UF_CRM_LASTOCHKA_CLIENT_ID' => ['type' => 'string', 'label' => 'ID клиента в «Ласточке»'],
            'UF_CRM_SHIPMENT_ID' => ['type' => 'string', 'label' => 'ID отправки'],
            'UF_CRM_SHIPMENT_NUMBER' => ['type' => 'string', 'label' => '№ отправки'],
            'UF_CRM_BATCH_NUMBER' => ['type' => 'string', 'label' => '№ партии'],
            'UF_CRM_CARRIER_ID' => ['type' => 'string', 'label' => 'ID ТК'],
            'UF_CRM_ROUTE' => ['type' => 'string', 'label' => 'Маршрут'],
            'UF_CRM_WEIGHT_KG' => ['type' => 'double', 'label' => 'Вес, кг'],
            'UF_CRM_RELATED_SHIPMENT_ID' => ['type' => 'string', 'label' => 'Связанная отправка (возврат)'],
        ],
    ];

    public function __construct(private readonly RestClient $rest)
    {
    }

    /**
     * @return array{apply: bool, created: list<string>, skipped: list<string>, errors: list<string>}
     */
    public function setup(bool $apply = false): array
    {
        $result = ['apply' => $apply, 'created' => [], 'skipped' => [], 'errors' => []];
        $sort = 100;

        foreach (self::FIELDS as $entity => $fields) {
            $existing = $this->existingFields($entity);

            foreach ($fields as $fieldName => $definition) {
                if (isset($existing[$fieldName])) {
                    $result['skipped'][] = "{$entity}.{$fieldName}";
                    continue;
                }

                if (!$apply) {
                    $result['created'][] = "{$entity}.{$fieldName}";
                    continue;
                }

                try {
                    $this->rest->call("crm.{$entity}.userfield.add", [
                        'fields' => [
                            'FIELD_NAME' => $fieldName,
                            'USER_TYPE_ID' => $definition['type'],
                            'XML_ID' => $fieldName,
                            'SORT' => $sort,
                            'MULTIPLE' => 'N',
                            'MANDATORY' => 'N',
                            'SHOW_FILTER' => 'Y',
                            'SHOW_IN_LIST' => 'Y',
                            'EDIT_IN_LIST' => 'Y',
                            'IS_SEARCHABLE' => 'Y',
                            'SETTINGS' => $definition['type'] === 'double'
                                ? ['PRECISION' => 2]
                                : ['DEFAULT_VALUE' => ''],
                            'EDIT_FORM_LABEL' => ['ru' => $definition['label'], 'en' => $definition['label']],
                            'LIST_COLUMN_LABEL' => ['ru' => $definition['label'], 'en' => $definition['label']],
                            'LIST_FILTER_LABEL' => ['ru' => $definition['label'], 'en' => $definition['label']],
                        ],
                    ]);

                    $result['created'][] = "{$entity}.{$fieldName}";
                    $sort += 10;
                } catch (\Throwable $e) {
                    $result['errors'][] = "{$entity}.{$fieldName}: {$e->getMessage()}";
                }
            }
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function existingFields(string $entity): array
    {
        $fields = $this->rest->result("crm.{$entity}.fields", []);

        return is_array($fields) ? $fields : [];
    }
}
