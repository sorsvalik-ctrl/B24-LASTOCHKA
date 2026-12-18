<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Storage\Repository;

use Firmova\LastochkaB24\Storage\Database;
use Firmova\LastochkaB24\Support\Clock;

/**
 * Маппинг полей и карты статусов в БД.
 *
 * Репозиторий умеет две вещи:
 *  - собрать массив в том же формате, что отдаёт config/mapping.php,
 *    чтобы Mapper и остальной код ничего не знали о БД;
 *  - записать такой массив обратно (импорт из файла).
 *
 * Пустые таблицы — нормальное состояние до импорта: загрузка тогда
 * отдаёт пустой массив, и вызывающий код берёт файл.
 */
final class MappingRepository
{
    private const KINDS = ['b24', 'lastochka', 'lastochka_write'];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Есть ли в БД сохранённый маппинг.
     */
    public function isPopulated(): bool
    {
        $row = $this->db->fetch('SELECT COUNT(*) AS cnt FROM mapping_entities');

        return (int) ($row['cnt'] ?? 0) > 0;
    }

    /**
     * Маппинг в формате config/mapping.php.
     *
     * @return array<string, mixed>
     */
    public function load(): array
    {
        $entities = $this->db->fetchAll('SELECT * FROM mapping_entities ORDER BY entity_type');

        if ($entities === []) {
            return [];
        }

        $fields = $this->loadFields();
        $mapping = [];

        foreach ($entities as $entity) {
            $type = (string) $entity['entity_type'];
            $entityFields = $fields[$type] ?? [];

            $mapping[$type] = [
                'b24' => [
                    'entity' => (string) $entity['b24_entity'],
                    'id_field' => (string) $entity['b24_id_field'],
                    'fields' => $entityFields,
                ],
                'lastochka' => [
                    'resource' => (string) $entity['lastochka_resource'],
                    'id_field' => (string) $entity['lastochka_id_field'],
                    'fields' => $entityFields,
                ],
                'match' => [
                    'b24' => $this->decodeList((string) $entity['match_b24']),
                    'lastochka' => $this->decodeList((string) $entity['match_lastochka']),
                ],
            ];
        }

        // Статусы подставляются ровно одному полю — владельцу карты.
        // При загрузке карты ещё нет, поэтому ищем по маркеру enum.
        [$ownerEntity, $statusField] = $this->enumField($mapping) ?? [null, null];

        if ($ownerEntity !== null && $statusField !== null) {
            $stages = $this->loadStages();

            // В mapping.php обе секции (b24 и lastochka) используют один
            // и тот же массив полей, поэтому карта нужна в обеих.
            $enumTransform = [
                'type' => 'enum',
                'map' => ['b24' => $stages['b24'], 'lastochka' => $stages['lastochka']],
                // Обратная карта: канонический статус -> значение системы.
                'write_map' => [
                    'b24' => array_flip($stages['b24']),
                    'lastochka' => $stages['lastochka_write'],
                ],
            ];

            foreach (['b24', 'lastochka'] as $system) {
                if (isset($mapping[$ownerEntity][$system]['fields'][$statusField])) {
                    $mapping[$ownerEntity][$system]['fields'][$statusField]['transform'] = $enumTransform;
                }
            }
        }

        return $mapping;
    }

    /**
     * Карта статусов в формате config/stages.php.
     *
     * @return array{b24: array<string, string>, lastochka: array<string, string>, lastochka_write: array<string, string>}
     */
    public function loadStages(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT kind, source, canonical FROM mapping_statuses ORDER BY kind, position, source'
        );
        $result = ['b24' => [], 'lastochka' => [], 'lastochka_write' => []];

        foreach ($rows as $row) {
            $kind = (string) $row['kind'];

            if (in_array($kind, self::KINDS, true)) {
                $result[$kind][(string) $row['source']] = (string) $row['canonical'];
            }
        }

        return $result;
    }

    /**
     * Записать маппинг целиком. Существующая конфигурация заменяется.
     *
     * @param array<string, mixed> $mapping
     * @param array{b24: array<string, string>, lastochka: array<string, string>, lastochka_write: array<string, string>} $stages
     */
    public function save(array $mapping, array $stages): void
    {
        $now = Clock::now();

        // Поле, которому принадлежит карта статусов, определяем по
        // write_map в самом конфиге: оно уникально и не зависит от имени.
        $statusOwner = $this->statusOwner($mapping);

        $this->db->transaction(function () use ($mapping, $stages, $now, $statusOwner): void {
            $this->db->execute('DELETE FROM mapping_fields');
            $this->db->execute('DELETE FROM mapping_entities');
            $this->db->execute('DELETE FROM mapping_statuses');

            foreach ($mapping as $entityType => $config) {
                $b24 = is_array($config['b24'] ?? null) ? $config['b24'] : [];
                $lastochka = is_array($config['lastochka'] ?? null) ? $config['lastochka'] : [];
                $match = is_array($config['match'] ?? null) ? $config['match'] : [];

                $this->db->insert('mapping_entities', [
                    'entity_type' => (string) $entityType,
                    'b24_entity' => (string) ($b24['entity'] ?? ''),
                    'b24_id_field' => (string) ($b24['id_field'] ?? ''),
                    'lastochka_resource' => (string) ($lastochka['resource'] ?? ''),
                    'lastochka_id_field' => (string) ($lastochka['id_field'] ?? ''),
                    'match_b24' => (string) json_encode(array_values((array) ($match['b24'] ?? [])), JSON_UNESCAPED_UNICODE),
                    'match_lastochka' => (string) json_encode(array_values((array) ($match['lastochka'] ?? [])), JSON_UNESCAPED_UNICODE),
                    'updated_at' => $now,
                ]);

                $fields = is_array($b24['fields'] ?? null) ? $b24['fields'] : [];
                $position = 0;

                foreach ($fields as $canonical => $spec) {
                    if (!is_array($spec)) {
                        continue;
                    }

                    // У владельца карты статусов храним только маркер типа:
                    // сама карта живёт в mapping_statuses и подставляется
                    // при загрузке. Так правка статусов не задевает поля.
                    if ($statusOwner !== null && $statusOwner === [$entityType, (string) $canonical]) {
                        $spec['transform'] = ['type' => 'enum'];
                    }

                    $this->insertField((string) $canonical, (string) $entityType, $spec, $position++, $now);
                }
            }

            foreach (self::KINDS as $kind) {
                $position = 0;

                foreach ((array) ($stages[$kind] ?? []) as $source => $canonical) {
                    $this->db->insert('mapping_statuses', [
                        'kind' => $kind,
                        'source' => (string) $source,
                        'canonical' => (string) $canonical,
                        'position' => $position++,
                        'updated_at' => $now,
                    ]);
                }
            }
        });
    }

    /**
     * Изменить одно поле. Возвращает false, если такого поля нет.
     *
     * @param array<string, mixed> $changes b24, lastochka, transform, write_b24,
     *                                      write_lastochka, write_null_b24, write_null_lastochka
     */
    public function updateField(string $entityType, string $canonical, array $changes): bool
    {
        $row = $this->db->fetch(
            'SELECT id FROM mapping_fields WHERE entity_type = :e AND canonical = :c',
            ['e' => $entityType, 'c' => $canonical]
        );

        if ($row === null) {
            return false;
        }

        $allowed = [
            'b24', 'lastochka', 'transform', 'write_b24', 'write_lastochka',
            'write_null_b24', 'write_null_lastochka', 'null_value_b24', 'null_value_lastochka',
        ];

        $set = [];
        $params = ['id' => (int) $row['id'], 'updated_at' => Clock::now()];

        foreach ($allowed as $column) {
            if (!array_key_exists($column, $changes)) {
                continue;
            }

            $set[] = $column . ' = :' . $column;
            $params[$column] = $changes[$column];
        }

        if ($set === []) {
            return true;
        }

        $set[] = 'updated_at = :updated_at';

        $this->db->execute(
            'UPDATE mapping_fields SET ' . implode(', ', $set) . ' WHERE id = :id',
            $params
        );

        return true;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findField(string $entityType, string $canonical): ?array
    {
        return $this->db->fetch(
            'SELECT * FROM mapping_fields WHERE entity_type = :e AND canonical = :c',
            ['e' => $entityType, 'c' => $canonical]
        );
    }

    /**
     * @param array{kind: string, source: string, canonical: string} $status
     * @return bool true — вставлено, false — уже было
     */
    public function addStatus(array $status): bool
    {
        try {
            $this->db->insert('mapping_statuses', [
                'kind' => $status['kind'],
                'source' => $status['source'],
                'canonical' => $status['canonical'],
                'updated_at' => Clock::now(),
            ]);

            return true;
        } catch (\PDOException $e) {
            if ($this->isDuplicate($e)) {
                return false;
            }

            throw $e;
        }
    }

    public function updateStatus(int $id, string $source, string $canonical): bool
    {
        return $this->db->execute(
            'UPDATE mapping_statuses SET source = :source, canonical = :canonical, updated_at = :at WHERE id = :id',
            ['source' => $source, 'canonical' => $canonical, 'at' => Clock::now(), 'id' => $id]
        )->rowCount() > 0;
    }

    public function deleteStatus(int $id): bool
    {
        return $this->db->execute('DELETE FROM mapping_statuses WHERE id = :id', ['id' => $id])->rowCount() > 0;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function statuses(string $kind): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM mapping_statuses WHERE kind = :kind ORDER BY source',
            ['kind' => $kind]
        );
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function loadFields(): array
    {
        $rows = $this->db->fetchAll('SELECT * FROM mapping_fields ORDER BY entity_type, position, id');
        $result = [];

        foreach ($rows as $row) {
            $spec = [];

            $b24Paths = $this->decodeList((string) ($row['b24'] ?? ''));
            $lastochkaPaths = $this->decodeList((string) ($row['lastochka'] ?? ''));

            if ($b24Paths !== []) {
                $spec['b24'] = $this->pathValue($b24Paths);
            }

            if ($lastochkaPaths !== []) {
                $spec['lastochka'] = $this->pathValue($lastochkaPaths);
            }

            $spec['transform'] = $this->decodeTransform((string) $row['transform']);

            $writeB24 = (int) $row['write_b24'] === 1;
            $writeLastochka = (int) $row['write_lastochka'] === 1;

            if ($writeB24 !== $writeLastochka) {
                $spec['write'] = ['b24' => $writeB24, 'lastochka' => $writeLastochka];
            } elseif (!$writeB24) {
                $spec['write'] = false;
            }

            if ((int) $row['write_null_b24'] === 1 || (int) $row['write_null_lastochka'] === 1) {
                $spec['write_null'] = [
                    'b24' => (int) $row['write_null_b24'] === 1,
                    'lastochka' => (int) $row['write_null_lastochka'] === 1,
                ];
            }

            if ($row['null_value_b24'] !== null || $row['null_value_lastochka'] !== null) {
                $spec['null_value'] = [];

                if ($row['null_value_b24'] !== null) {
                    $spec['null_value']['b24'] = (string) $row['null_value_b24'];
                }

                if ($row['null_value_lastochka'] !== null) {
                    $spec['null_value']['lastochka'] = (string) $row['null_value_lastochka'];
                }
            }

            $result[(string) $row['entity_type']][(string) $row['canonical']] = $spec;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function insertField(string $canonical, string $entityType, array $spec, int $position, string $now): void
    {
        $b24Paths = $this->paths($spec['b24'] ?? null);
        $lastochkaPaths = $this->paths($spec['lastochka'] ?? null);

        $write = $spec['write'] ?? true;
        $writeB24 = is_array($write) ? (bool) ($write['b24'] ?? true) : (bool) $write;
        $writeLastochka = is_array($write) ? (bool) ($write['lastochka'] ?? true) : (bool) $write;

        $writeNull = is_array($spec['write_null'] ?? null) ? $spec['write_null'] : [];
        $nullValue = is_array($spec['null_value'] ?? null) ? $spec['null_value'] : [];

        $this->db->insert('mapping_fields', [
            'entity_type' => $entityType,
            'canonical' => $canonical,
            'b24' => $b24Paths === [] ? null : (string) json_encode($b24Paths, JSON_UNESCAPED_UNICODE),
            'lastochka' => $lastochkaPaths === [] ? null : (string) json_encode($lastochkaPaths, JSON_UNESCAPED_UNICODE),
            'transform' => (string) json_encode($spec['transform'] ?? 'none', JSON_UNESCAPED_UNICODE),
            'write_b24' => $writeB24 ? 1 : 0,
            'write_lastochka' => $writeLastochka ? 1 : 0,
            'write_null_b24' => (bool) ($writeNull['b24'] ?? false) ? 1 : 0,
            'write_null_lastochka' => (bool) ($writeNull['lastochka'] ?? false) ? 1 : 0,
            'null_value_b24' => array_key_exists('b24', $nullValue) ? (string) $nullValue['b24'] : null,
            'null_value_lastochka' => array_key_exists('lastochka', $nullValue) ? (string) $nullValue['lastochka'] : null,
            'position' => $position,
            'updated_at' => $now,
        ]);
    }

    /**
     * Поле в конфиге может быть строкой, списком синонимов или объектом
     * вида ['b24' => 'ID', 'lastochka' => 'external_id'].
     *
     * @return list<string>
     */
    private function paths(mixed $value): array
    {
        if (is_string($value)) {
            return $value === '' ? [] : [$value];
        }

        if (is_array($value)) {
            $paths = [];

            foreach ($value as $item) {
                if (is_string($item) && $item !== '') {
                    $paths[] = $item;
                }
            }

            return $paths;
        }

        return [];
    }

    /**
     * @param list<string> $paths
     */
    private function pathValue(array $paths): mixed
    {
        return count($paths) === 1 ? $paths[0] : $paths;
    }

    /**
     * @return list<string>
     */
    private function decodeList(string $json): array
    {
        $decoded = json_decode($json, true);

        if (!is_array($decoded)) {
            return [];
        }

        return array_values(array_filter($decoded, 'is_string'));
    }

    private function decodeTransform(string $json): mixed
    {
        $decoded = json_decode($json, true);

        return $decoded ?? 'none';
    }

    /**
     * Первое поле с enum-трансформацией: [entityType, canonical].
     * Используется и при импорте (ищем владельца по write_map), и при
     * загрузке (где остался только маркер type=enum).
     *
     * @param array<string, mixed> $mapping
     * @return array{0: string, 1: string}|null
     */
    private function enumField(array $mapping): ?array
    {
        foreach ($mapping as $entityType => $config) {
            foreach (($config['b24']['fields'] ?? []) as $name => $spec) {
                if (is_array($spec) && is_array($spec['transform'] ?? null)
                    && ($spec['transform']['type'] ?? '') === 'enum'
                ) {
                    return [(string) $entityType, (string) $name];
                }
            }
        }

        return null;
    }

    /**
     * Какое поле владеет картой статусов: [entityType, canonical].
     * Признак — enum-трансформация с write_map. У payment.status просто
     * trim, и имя «status» тут не помощник.
     *
     * @param array<string, mixed> $mapping
     * @return array{0: string, 1: string}|null
     */
    private function statusOwner(array $mapping): ?array
    {
        foreach ($mapping as $entityType => $config) {
            foreach (($config['b24']['fields'] ?? []) as $name => $spec) {
                if (is_array($spec) && is_array($spec['transform'] ?? null)
                    && ($spec['transform']['type'] ?? '') === 'enum'
                    && isset($spec['transform']['write_map'])
                ) {
                    return [(string) $entityType, (string) $name];
                }
            }
        }

        return null;
    }

    private function isDuplicate(\PDOException $e): bool
    {
        $message = strtolower($e->getMessage());

        return str_contains($message, 'unique') || str_contains($message, 'duplicate');
    }
}
