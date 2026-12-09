<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Bitrix24;

/**
 * Обёртка над CRM-методами Битрикс24.
 *
 * Соответствие сущностей:
 *   counterparty → компания (crm.company)
 *   contact      → контакт (crm.contact)
 *   shipment     → сделка (crm.deal)
 *   payment      → платёж (пока только чтение, см. README)
 */
final class EntityGateway implements GatewayInterface
{
    /** @var array<string, array{get: string, list: string, add: string, update: string, delete: string}> */
    private const METHODS = [
        'counterparty' => [
            'get' => 'crm.company.get',
            'list' => 'crm.company.list',
            'add' => 'crm.company.add',
            'update' => 'crm.company.update',
            'delete' => 'crm.company.delete',
        ],
        'contact' => [
            'get' => 'crm.contact.get',
            'list' => 'crm.contact.list',
            'add' => 'crm.contact.add',
            'update' => 'crm.contact.update',
            'delete' => 'crm.contact.delete',
        ],
        'shipment' => [
            'get' => 'crm.deal.get',
            'list' => 'crm.deal.list',
            'add' => 'crm.deal.add',
            'update' => 'crm.deal.update',
            'delete' => 'crm.deal.delete',
        ],
        // Обратная совместимость со старым именем сущности.
        'order' => [
            'get' => 'crm.deal.get',
            'list' => 'crm.deal.list',
            'add' => 'crm.deal.add',
            'update' => 'crm.deal.update',
            'delete' => 'crm.deal.delete',
        ],
    ];

    public function __construct(
        private readonly RestClient $rest,
        private readonly ?int $dealCategoryId = null
    ) {
    }

    public function fetch(string $entityType, string $id): ?array
    {
        $methods = $this->methods($entityType);

        try {
            $response = $this->rest->call($methods['get'], ['ID' => $id]);
        } catch (RestException $e) {
            if ($e->isNotFound()) {
                return null;
            }

            throw $e;
        }

        $result = $response['result'] ?? null;

        return is_array($result) ? $result : null;
    }

    public function create(string $entityType, array $fields): string
    {
        $methods = $this->methods($entityType);

        if ($this->isShipment($entityType) && $this->dealCategoryId !== null && !isset($fields['CATEGORY_ID'])) {
            $fields['CATEGORY_ID'] = $this->dealCategoryId;
        }
        $response = $this->rest->call($methods['add'], ['fields' => $fields]);
        $id = $response['result'] ?? null;

        if ($id === null) {
            // Ответ без ID может означать, что сущность создана, но ответ
            // повреждён. Считаем результат неоднозначным.
            throw new RestException("Битрикс24 не вернул ID при создании {$entityType}", 'EMPTY_RESULT', '', 0, true);
        }

        return (string) $id;
    }

    public function update(string $entityType, string $id, array $fields): void
    {
        $methods = $this->methods($entityType);
        $this->rest->call($methods['update'], ['ID' => $id, 'fields' => $fields]);
    }

    public function delete(string $entityType, string $id): void
    {
        $methods = $this->methods($entityType);
        $this->rest->call($methods['delete'], ['ID' => $id]);
    }

    public function listChanged(
        string $entityType,
        string $since,
        array $select = [],
        int $limit = 50,
        ?string $afterId = null
    ): array {
        $methods = $this->methods($entityType);

        if ($select === []) {
            $select = ['ID', 'DATE_MODIFY'];
        }

        if (!in_array('ID', $select, true)) {
            $select[] = 'ID';
        }

        if (!in_array('DATE_MODIFY', $select, true)) {
            $select[] = 'DATE_MODIFY';
        }

        $all = [];
        $start = 0;
        // >= вместо >: записи с DATE_MODIFY == since нужно дочитать по ID,
        // иначе страница с одинаковыми метками может потеряться.
        $filter = ['>=DATE_MODIFY' => $since];

        if ($this->isShipment($entityType) && $this->dealCategoryId !== null) {
            $filter['CATEGORY_ID'] = $this->dealCategoryId;
        }

        while (count($all) < $limit) {
            $response = $this->rest->call($methods['list'], [
                'filter' => $filter,
                'select' => array_values(array_unique($select)),
                // Стабильный порядок: дата, затем ID.
                'order' => ['DATE_MODIFY' => 'ASC', 'ID' => 'ASC'],
                'start' => $start,
            ]);

            $items = $response['result'] ?? [];

            if (!is_array($items) || $items === []) {
                break;
            }

            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }

                $date = isset($item['DATE_MODIFY']) ? (string) $item['DATE_MODIFY'] : '';
                $id = isset($item['ID']) ? (string) $item['ID'] : '';

                // Пропускаем уже обработанную границу (date, id).
                if ($afterId !== null && $date !== '' && $id !== '') {
                    $cmp = \Firmova\LastochkaB24\Support\CompositeCursor::compare(
                        $date,
                        $id,
                        $since,
                        $afterId
                    );

                    if ($cmp <= 0) {
                        continue;
                    }
                }

                $all[] = $item;

                if (count($all) >= $limit) {
                    break;
                }
            }

            $next = $response['next'] ?? null;

            if ($next === null || (int) $next <= $start) {
                break;
            }

            $start = (int) $next;
        }

        return array_slice($all, 0, $limit);
    }

    public function findByFields(string $entityType, array $criteria): ?array
    {
        $methods = $this->methods($entityType);
        $filter = [];

        foreach ($criteria as $field => $value) {
            if ($value !== null && $value !== '') {
                $filter[$field] = $value;
            }
        }

        if ($filter === []) {
            return null;
        }

        if ($this->isShipment($entityType) && $this->dealCategoryId !== null) {
            $filter['CATEGORY_ID'] = $this->dealCategoryId;
        }

        $response = $this->rest->call($methods['list'], [
            'filter' => $filter,
            'select' => ['ID'],
            'order' => ['ID' => 'DESC'],
            'start' => 0,
        ]);

        $items = $response['result'] ?? [];

        if (!is_array($items) || $items === []) {
            return null;
        }

        $first = $items[0] ?? null;

        return is_array($first) ? $first : null;
    }

    public function ping(): bool
    {
        return $this->rest->ping();
    }

    public function matchesScope(string $entityType, array $entity): bool
    {
        if (!$this->isShipment($entityType) || $this->dealCategoryId === null) {
            return true;
        }

        if (!array_key_exists('CATEGORY_ID', $entity)) {
            return true;
        }

        return (string) $entity['CATEGORY_ID'] === (string) $this->dealCategoryId;
    }

    private function isShipment(string $entityType): bool
    {
        return $entityType === 'shipment' || $entityType === 'order';
    }

    /**
     * @return array{get: string, list: string, add: string, update: string, delete: string}
     */
    private function methods(string $entityType): array
    {
        if (!isset(self::METHODS[$entityType])) {
            throw new UnsupportedEntityException(
                "Сущность '{$entityType}' не поддерживается на стороне Битрикс24. "
                . 'Доступны: ' . implode(', ', array_keys(self::METHODS))
            );
        }

        return self::METHODS[$entityType];
    }
}
