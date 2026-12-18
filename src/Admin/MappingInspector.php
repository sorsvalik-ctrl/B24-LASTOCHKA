<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Admin;

use Firmova\LastochkaB24\Sync\EntityType;

/**
 * Чтение config/mapping.php для панели: те же данные, что использует
 * Mapper, но в плоском виде для таблицы. Строго только чтение.
 */
final class MappingInspector
{
    /** @var array<string, mixed> */
    private array $mapping;

    /** @param array<string, mixed> $mapping */
    public function __construct(
        array $mapping,
        private readonly ?\Firmova\LastochkaB24\Storage\Repository\MappingRepository $repository = null
    ) {
        $this->mapping = $mapping;
    }

    /**
     * Действующая карта статусов (из БД, если есть, иначе из файла).
     *
     * @return array{b24: array<string, string>, lastochka: array<string, string>, lastochka_write: array<string, string>}
     */
    public function effectiveStages(): array
    {
        $fromDb = $this->repository?->loadStages() ?? ['b24' => [], 'lastochka' => [], 'lastochka_write' => []];

        if ($fromDb['b24'] !== [] || $fromDb['lastochka'] !== []) {
            return $fromDb;
        }

        /** @var array{b24: array<string, string>, lastochka: array<string, string>, lastochka_write: array<string, string>} $fromFile */
        $fromFile = require APP_ROOT . '/config/stages.php';

        return $fromFile;
    }

    /**
     * Строки карты статусов с ID для форм редактирования.
     *
     * @return list<array<string, mixed>>
     */
    public function statusRows(string $kind): array
    {
        return $this->repository?->statuses($kind) ?? [];
    }

    public function dbPopulated(): bool
    {
        return $this->repository?->isPopulated() ?? false;
    }

    /**
     * @return list<string>
     */
    public function entities(): array
    {
        return EntityType::all();
    }

    /**
     * Поля одной сущности в порядке конфига.
     *
     * @return list<array<string, mixed>>
     */
    public function fields(string $entityType): array
    {
        $config = $this->mapping[$entityType]['b24']['fields'] ?? null;

        if (!is_array($config)) {
            return [];
        }

        $rows = [];

        foreach ($config as $name => $spec) {
            if (!is_array($spec)) {
                continue;
            }

            $transform = $spec['transform'] ?? 'none';
            $write = $spec['write'] ?? true;

            $rows[] = [
                'canonical' => (string) $name,
                'b24' => $this->fieldNames($spec['b24'] ?? null),
                'lastochka' => $this->fieldNames($spec['lastochka'] ?? null),
                'transform' => $this->transformLabel($transform),
                'transform_type' => $this->transformType($transform),
                'enum' => $this->transformType($transform) === 'enum' ? $this->enumMap($transform) : null,
                'write_b24' => $this->writeFlag($write, 'b24'),
                'write_lastochka' => $this->writeFlag($write, 'lastochka'),
                'write_null_b24' => (bool) ($spec['write_null']['b24'] ?? false),
            ];
        }

        return $rows;
    }

    /**
     * Как сущность называется и как ищется соответствие.
     *
     * @return array<string, mixed>
     */
    public function summary(string $entityType): array
    {
        $config = $this->mapping[$entityType] ?? [];

        return [
            'entity_type' => $entityType,
            'b24_entity' => (string) ($config['b24']['entity'] ?? ''),
            'b24_id_field' => (string) ($config['b24']['id_field'] ?? ''),
            'lastochka_resource' => (string) ($config['lastochka']['resource'] ?? ''),
            'lastochka_id_field' => (string) ($config['lastochka']['id_field'] ?? ''),
            'match_b24' => (array) ($config['match']['b24'] ?? []),
            'match_lastochka' => (array) ($config['match']['lastochka'] ?? []),
            'fields' => count($this->fields($entityType)),
        ];
    }

    /**
     * Карта статусов из config/stages.php.
     *
     * @param array<string, mixed> $stages
     * @return array{b24: array<string, string>, lastochka: array<string, string>, lastochka_write: array<string, string>}
     */
    public static function stages(array $stages): array
    {
        return [
            'b24' => (array) ($stages['b24'] ?? []),
            'lastochka' => (array) ($stages['lastochka'] ?? []),
            'lastochka_write' => (array) ($stages['lastochka_write'] ?? []),
        ];
    }

    /**
     * Имя поля в системе может быть строкой или списком синонимов.
     */
    private function fieldNames(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_array($value)) {
            $names = array_filter($value, 'is_string');

            return implode(' | ', $names);
        }

        return '';
    }

    private function transformType(mixed $transform): string
    {
        if (is_array($transform)) {
            return (string) ($transform['type'] ?? 'none');
        }

        return is_string($transform) ? $transform : 'none';
    }

    private function transformLabel(mixed $transform): string
    {
        $type = $this->transformType($transform);

        $labels = [
            'trim' => 'обрезка пробелов',
            'money' => 'сумма',
            'upper' => 'верхний регистр',
            'string' => 'строка',
            'digits' => 'только цифры',
            'phone' => 'телефон',
            'bool' => 'логическое',
            'date' => 'дата',
            'datetime' => 'дата и время',
            'first' => 'первый из списка',
            'multi' => 'список',
            'json' => 'JSON',
            'enum' => 'по карте значений',
            'none' => 'без преобразования',
        ];

        return $labels[$type] ?? $type;
    }

    /**
     * @param mixed $transform
     * @return list<array{b24: string, canonical: string, lastochka: string}>
     */
    private function enumMap(mixed $transform): array
    {
        if (!is_array($transform)) {
            return [];
        }

        $b24ToCanonical = (array) ($transform['map']['b24'] ?? []);
        $lastochkaToCanonical = (array) ($transform['map']['lastochka'] ?? []);
        $rows = [];

        foreach ($b24ToCanonical as $b24 => $canonical) {
            $rows[] = [
                'b24' => (string) $b24,
                'canonical' => (string) $canonical,
                'lastochka' => $this->reverseFind($lastochkaToCanonical, (string) $canonical),
            ];
        }

        // Значения «Ласточки», которых нет в карте B24, тоже покажем.
        $known = array_map(static fn (array $r): string => $r['canonical'], $rows);

        foreach ($lastochkaToCanonical as $lastochka => $canonical) {
            if (!in_array((string) $canonical, $known, true)) {
                $rows[] = [
                    'b24' => '—',
                    'canonical' => (string) $canonical,
                    'lastochka' => (string) $lastochka,
                ];
            }
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $map
     */
    private function reverseFind(array $map, string $canonical): string
    {
        $found = [];

        foreach ($map as $key => $value) {
            if ((string) $value === $canonical) {
                $found[] = (string) $key;
            }
        }

        return $found === [] ? '—' : implode(' / ', $found);
    }

    private function writeFlag(mixed $write, string $system): bool
    {
        if (is_bool($write)) {
            return $write;
        }

        if (is_array($write)) {
            return (bool) ($write[$system] ?? true);
        }

        return true;
    }
}
