<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Sync;

use Firmova\LastochkaB24\Bitrix24\GatewayInterface;
use Firmova\LastochkaB24\Lastochka\ApiException;
use Firmova\LastochkaB24\Lastochka\ClientInterface;
use Firmova\LastochkaB24\Storage\Repository\MapRepository;
use Firmova\LastochkaB24\Support\Logger;

/**
 * Диагностика расхождений ID между Битрикс24 и «Ласточкой».
 * Только чтение: ничего не исправляет автоматически.
 */
final class Reconciler
{
    public function __construct(
        private readonly MapRepository $maps,
        private readonly GatewayInterface $b24,
        private readonly ClientInterface $lastochka,
        private readonly Mapper $mapper,
        private readonly Logger $logger
    ) {
    }

    /**
     * @return array{checked: int, issues: list<array<string, mixed>>}
     */
    public function report(int $limit = 100): array
    {
        $issues = [];
        $checked = 0;

        foreach ($this->maps->all($limit) as $map) {
            $checked++;
            $type = (string) $map['entity_type'];
            $b24Id = $map['b24_id'] !== null ? (string) $map['b24_id'] : null;
            $lastochkaId = $map['lastochka_id'] !== null ? (string) $map['lastochka_id'] : null;

            if ($b24Id === null || $lastochkaId === null) {
                $issues[] = [
                    'entity_type' => $type,
                    'b24_id' => $b24Id,
                    'lastochka_id' => $lastochkaId,
                    'issue' => 'incomplete_map',
                ];

                continue;
            }

            $b24 = null;

            try {
                $b24 = $this->b24->fetch($type, $b24Id);
            } catch (\Throwable $e) {
                $issues[] = [
                    'entity_type' => $type,
                    'b24_id' => $b24Id,
                    'lastochka_id' => $lastochkaId,
                    'issue' => 'b24_error',
                    'error' => $e::class,
                ];
            }

            if ($b24 === null) {
                $issues[] = [
                    'entity_type' => $type,
                    'b24_id' => $b24Id,
                    'lastochka_id' => $lastochkaId,
                    'issue' => 'missing_in_b24',
                ];

                continue;
            }

            try {
                $resource = $this->mapper->resource($type, 'lastochka');
                $lastochka = $this->lastochka->get($resource, $lastochkaId);
            } catch (ApiException $e) {
                $issues[] = [
                    'entity_type' => $type,
                    'b24_id' => $b24Id,
                    'lastochka_id' => $lastochkaId,
                    'issue' => $e->isNotFound() ? 'missing_in_lastochka' : 'lastochka_error',
                    'error' => $e->errorCode,
                ];

                continue;
            }

            $b24Canonical = $this->mapper->toCanonical($type, $b24, 'b24');
            $lastochkaCanonical = $this->mapper->toCanonical($type, $lastochka, 'lastochka');

            // Проверяем стабильные маркеры, а не полное равенство: поля
            // могут обновляться в одной системе между синхронизациями.
            if (isset($b24Canonical['lastochkaId'])
                && (string) $b24Canonical['lastochkaId'] !== ''
                && (string) $b24Canonical['lastochkaId'] !== $lastochkaId
            ) {
                $issues[] = [
                    'entity_type' => $type,
                    'b24_id' => $b24Id,
                    'lastochka_id' => $lastochkaId,
                    'issue' => 'id_mismatch',
                    'b24_lastochka_id' => (string) $b24Canonical['lastochkaId'],
                ];
            }

            if (isset($lastochkaCanonical['b24Id'])
                && (string) $lastochkaCanonical['b24Id'] !== ''
                && (string) $lastochkaCanonical['b24Id'] !== $b24Id
            ) {
                $issues[] = [
                    'entity_type' => $type,
                    'b24_id' => $b24Id,
                    'lastochka_id' => $lastochkaId,
                    'issue' => 'id_mismatch',
                    'lastochka_b24_id' => (string) $lastochkaCanonical['b24Id'],
                ];
            }
        }

        $this->logger->info('Reconciliation завершён', [
            'checked' => $checked,
            'issues' => count($issues),
        ]);

        return ['checked' => $checked, 'issues' => $issues];
    }
}
