<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Admin;

use Firmova\LastochkaB24\Bitrix24\RestClient;

/**
 * Сверка маппинга с реальными полями Битрикс24.
 *
 * Ошибка в имени UF-поля не даёт явной ошибки при синхронизации: Битрикс24
 * просто не возвращает значение, и поле молча остаётся пустым. Поэтому
 * перед правкой маппинга полезно увидеть, какие поля существуют на портале.
 *
 * Проверка только читает: crm.<entity>.fields через тот же RestClient,
 * что и синхронизация (с общим rate limiter).
 */
final class FieldChecker
{
    public function __construct(
        /** @var callable(string): array<string, mixed> */
        private readonly \Closure $portalFieldsLoader,
        private readonly MappingInspector $mapping,
        /** @var callable(string, array<string, mixed>): void */
        private readonly \Closure $logger
    ) {
    }

    public static function fromRest(RestClient $rest, MappingInspector $mapping, \Closure $logger): self
    {
        return new self(
            static function (string $entity) use ($rest): array {
                $fields = $rest->result("crm.{$entity}.fields", []);

                return is_array($fields) ? $fields : [];
            },
            $mapping,
            $logger
        );
    }

    /**
     * Результат проверки одной сущности.
     *
     * @return array{
     *   ok: bool,
     *   entity: string,
     *   b24_entity: string,
     *   error: ?string,
     *   fields: list<array{canonical: string, field: string, status: string}>,
     *   missing: int,
     *   unknown: int,
     *   total: int
     * }
     */
    public function check(string $entityType): array
    {
        $summary = $this->mapping->summary($entityType);
        $b24Entity = (string) ($summary['b24_entity'] ?? '');

        if ($b24Entity === '') {
            return [
                'ok' => false,
                'entity' => $entityType,
                'b24_entity' => '',
                'error' => 'У сущности не задана связь с Библиотекой24',
                'fields' => [],
                'missing' => 0,
                'unknown' => 0,
                'total' => 0,
            ];
        }

        try {
            $portalFields = ($this->portalFieldsLoader)($b24Entity);
        } catch (\Throwable $e) {
            // Для сущностей без crm.<entity>.fields (например, payment —
            // это не «счета CRM») Битрикс24 вернёт 404. Это не сбой модуля,
            // поэтому ошибка показывается как ограничение проверки.
            $message = $this->explain($b24Entity, $e->getMessage());

            ($this->logger)('Не удалось получить поля Битрикс24', [
                'entity' => $entityType,
                'b24_entity' => $b24Entity,
                'error' => $e->getMessage(),
            ]);

            return [
                'ok' => false,
                'entity' => $entityType,
                'b24_entity' => $b24Entity,
                'error' => $message,
                'fields' => [],
                'missing' => 0,
                'unknown' => 0,
                'total' => 0,
            ];
        }

        $rows = [];
        $missing = 0;
        $unknown = 0;

        foreach ($this->mapping->fields($entityType) as $field) {
            $names = $field['b24'];

            if ($names === '') {
                // Поле приходит только из «Ласточки» — проверять в B24 нечего.
                $rows[] = ['canonical' => $field['canonical'], 'field' => '—', 'status' => 'no-b24'];
                continue;
            }

            foreach (explode(' | ', $names) as $name) {
                $name = trim($name);

                if ($name === '') {
                    continue;
                }

                $status = $this->statusFor($name, $portalFields);

                if ($status === 'missing') {
                    $missing++;
                }

                if ($status === 'unknown') {
                    $unknown++;
                }

                $rows[] = ['canonical' => $field['canonical'], 'field' => $name, 'status' => $status];
            }
        }

        return [
            'ok' => true,
            'entity' => $entityType,
            'b24_entity' => $b24Entity,
            'error' => null,
            'fields' => $rows,
            'missing' => $missing,
            'unknown' => $unknown,
            'total' => count($rows),
        ];
    }

    /**
     * Все сущности сразу: один запрос crm.<entity>.fields на каждую.
     *
     * @return list<array<string, mixed>>
     */
    public function checkAll(): array
    {
        $results = [];

        foreach ($this->mapping->entities() as $entityType) {
            $results[] = $this->check($entityType);
        }

        return $results;
    }

    /**
     * Человеческое объяснение ошибки REST.
     */
    private function explain(string $b24Entity, string $error): string
    {
        if (str_contains($error, '404')) {
            return 'У сущности «' . $b24Entity . '» нет метода crm.' . $b24Entity . '.fields. '
                . 'Проверить поля автоматически нельзя — сверьте вручную в настройках сущности Битрикс24.';
        }

        if (stripos($error, 'invalid_credentials') !== false || stripos($error, '401') !== false) {
            return 'Входящий вебхук Битрикс24 отклонён. Проверьте B24_INBOUND_WEBHOOK в .env.';
        }

        return $error;
    }

    /**
     * Системные поля (ID, TITLE, STAGE_ID...) существуют всегда, проверяем
     * только UF-поля: именно их создаёт администратор портала.
     *
     * @param array<string, array<string, mixed>> $portalFields
     */
    private function statusFor(string $name, array $portalFields): string
    {
        if (isset($portalFields[$name])) {
            return 'ok';
        }

        // Поля сделки на портале хранятся с префиксом C2_ для воронки 2
        // (UF_CRM_2_...). Обе формы считаем допустимыми.
        if (preg_match('/^UF_CRM_(\d+)_(.+)$/', $name, $m) === 1) {
            $plain = 'UF_CRM_' . $m[2];

            return isset($portalFields[$plain]) ? 'ok' : 'missing';
        }

        if (str_starts_with($name, 'UF_CRM_') || str_starts_with($name, 'UF_')) {
            return 'missing';
        }

        // Не UF-поле из ответа не пришло: вероятно, обращение к сущности
        // с другим namespace (например, свойство, а не поле карточки).
        return 'unknown';
    }
}
