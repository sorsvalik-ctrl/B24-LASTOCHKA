<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Sync;

/**
 * Двусторонний маппинг «Битрикс24 ⇄ каноническая модель ⇄ Ласточка».
 *
 * Вся предметная специфика (имена полей, enum'ы, форматы дат) живёт в
 * config/mapping.php. Код синхронизации от неё не зависит.
 */
final class Mapper
{
    /** @param array<string, mixed> $mapping */
    public function __construct(
        private readonly array $mapping,
        private readonly Transformer $transformer = new Transformer()
    ) {
    }

    /**
     * @param array<string, mixed> $source
     * @return array<string, mixed>
     */
    public function toCanonical(string $entityType, array $source, string $system): array
    {
        $config = $this->systemConfig($entityType, $system);
        $canonical = [];

        foreach (($config['fields'] ?? []) as $name => $spec) {
            if (!is_array($spec)) {
                continue;
            }

            $path = $spec[$system] ?? null;
            if (!is_string($path) || $path === '') {
                continue;
            }

            $value = self::get($source, $path);
            $value = $this->transformer->apply($value, $spec['transform'] ?? null, $system, 'read');

            $default = $this->pickSystemValue($spec['default'] ?? null, $system);
            if (($value === null || $value === '') && $default !== null) {
                $value = $default;
            }

            if ($value !== null) {
                $canonical[$name] = $value;
            }
        }

        $canonical['raw'] = $source;

        $idField = $config['id_field'] ?? null;
        $idKey = $system === 'b24' ? 'b24Id' : 'lastochkaId';

        if (is_string($idField) && !isset($canonical[$idKey])) {
            $id = self::get($source, $idField);
            if ($id !== null && $id !== '') {
                $canonical[$idKey] = (string) $id;
            }
        }

        return Schema::filter($entityType, $canonical);
    }

    /**
     * @param array<string, mixed> $canonical
     * @return array<string, mixed>
     */
    public function fromCanonical(string $entityType, array $canonical, string $system): array
    {
        $config = $this->systemConfig($entityType, $system);
        $result = [];

        foreach (($config['fields'] ?? []) as $name => $spec) {
            if (!is_array($spec)) {
                continue;
            }

            $write = $spec['write'] ?? true;
            if (is_array($write)) {
                $write = $write[$system] ?? true;
            }

            if ($write === false) {
                continue;
            }

            $path = $spec[$system] ?? null;
            if (!is_string($path) || $path === '') {
                continue;
            }

            $value = $canonical[$name] ?? null;
            $value = $this->transformer->apply($value, $spec['transform'] ?? null, $system, 'write');

            if ($value === null && !($spec['write_null'] ?? false)) {
                continue;
            }

            self::set($result, $path, $value);
        }

        return $result;
    }

    public function resource(string $entityType, string $system = 'lastochka'): string
    {
        $config = $this->systemConfig($entityType, $system);

        return (string) ($config['resource'] ?? $entityType);
    }

    public function idField(string $entityType, string $system): ?string
    {
        $config = $this->systemConfig($entityType, $system);
        $field = $config['id_field'] ?? null;

        return is_string($field) ? $field : null;
    }

    /**
     * Обратный поиск: имя поля в системе → поле канонической модели.
     */
    public function canonicalFieldFor(string $entityType, string $system, string $fieldName): ?string
    {
        $config = $this->systemConfig($entityType, $system);

        foreach (($config['fields'] ?? []) as $canonical => $spec) {
            if (is_array($spec) && ($spec[$system] ?? null) === $fieldName) {
                return (string) $canonical;
            }
        }

        return null;
    }

    /**
     * Поля, которые нужно запросить у Битрикс24 в crm.*.list.
     *
     * Для pull достаточно ID и DATE_MODIFY: полная карточка всё равно
     * запрашивается отдельно через crm.*.get. Это уменьшает риск ошибок
     * на нестандартных UF-полях и снижает объём ответа.
     *
     * @return list<string>
     */
    public function b24SelectFields(string $entityType): array
    {
        return ['ID', 'DATE_MODIFY'];
    }

    /**
     * @return array<string, mixed>
     */
    public function matchConfig(string $entityType): array
    {
        $match = $this->mapping[$entityType]['match'] ?? [];

        return is_array($match) ? $match : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function systemConfig(string $entityType, string $system): array
    {
        $config = $this->mapping[$entityType][$system] ?? null;

        if (!is_array($config)) {
            throw new \InvalidArgumentException(
                "В маппинге отсутствует конфигурация {$entityType}.{$system}"
            );
        }

        return $config;
    }

    private function pickSystemValue(mixed $value, string $system): mixed
    {
        if (is_array($value) && !array_is_list($value) && (isset($value['b24']) || isset($value['lastochka']))) {
            return $value[$system] ?? null;
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function get(array $data, string $path): mixed
    {
        if (array_key_exists($path, $data)) {
            return $data[$path];
        }

        $current = $data;

        foreach (explode('.', $path) as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return null;
            }

            $current = $current[$segment];
        }

        return $current;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function set(array &$data, string $path, mixed $value): void
    {
        if (!str_contains($path, '.')) {
            $data[$path] = $value;

            return;
        }

        $segments = explode('.', $path);
        $current = &$data;

        foreach ($segments as $index => $segment) {
            if ($index === count($segments) - 1) {
                $current[$segment] = $value;

                return;
            }

            if (!isset($current[$segment]) || !is_array($current[$segment])) {
                $current[$segment] = [];
            }

            $current = &$current[$segment];
        }
    }
}
