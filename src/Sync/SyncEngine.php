<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Sync;

use Firmova\LastochkaB24\Bitrix24\GatewayInterface;
use Firmova\LastochkaB24\Lastochka\ApiException;
use Firmova\LastochkaB24\Lastochka\ClientInterface;
use Firmova\LastochkaB24\Storage\Repository\CursorRepository;
use Firmova\LastochkaB24\Storage\Repository\IdempotencyRepository;
use Firmova\LastochkaB24\Storage\Repository\JobRepository;
use Firmova\LastochkaB24\Storage\Repository\MapRepository;
use Firmova\LastochkaB24\Storage\Repository\SyncLogRepository;
use Firmova\LastochkaB24\Support\Clock;
use Firmova\LastochkaB24\Support\Config;
use Firmova\LastochkaB24\Support\DateWindow;
use Firmova\LastochkaB24\Support\Logger;
use Firmova\LastochkaB24\Support\Uuid;

/**
 * Оркестратор обмена.
 *
 * Важный принцип: события Битрикс24/«Ласточки» не обрабатываются в момент
 * прихода. Они сохраняются и ставятся в очередь, а вся работа с API идёт
 * в воркере. Это даёт быстрый ответ вебхуку, повторы и развязку по времени.
 */
final class SyncEngine
{
    public function __construct(
        private readonly Config $config,
        private readonly GatewayInterface $b24,
        private readonly ClientInterface $lastochka,
        private readonly Mapper $mapper,
        private readonly MapRepository $map,
        private readonly CursorRepository $cursors,
        private readonly JobRepository $jobs,
        private readonly SyncLogRepository $log,
        private readonly ConflictResolver $conflicts,
        private readonly Logger $logger,
        private readonly IdempotencyRepository $idempotency
    ) {
    }

    /**
     * @param array{entity_type: string, entity_id: string, action: string} $event
     */
    public function enqueueB24Event(array $event): bool
    {
        $type = $event['entity_type'];

        if (!$this->enabled($type) || !$this->allowed($type, 'b24')) {
            return false;
        }

        $this->jobs->push('b24.entity.sync', [
            'entity_type' => $type,
            'entity_id' => $event['entity_id'],
            'action' => $event['action'],
            'correlation_id' => Uuid::v4(),
        ]);

        return true;
    }

    /**
     * @param array{entity_type: string, entity_id: string, action: string, version?: ?int} $event
     */
    public function enqueueLastochkaEvent(array $event): bool
    {
        $type = $event['entity_type'];

        if (!$this->enabled($type) || !$this->allowed($type, 'lastochka')) {
            return false;
        }

        $this->jobs->push('lastochka.entity.sync', [
            'entity_type' => $type,
            'entity_id' => $event['entity_id'],
            'action' => $event['action'],
            'version' => $event['version'] ?? null,
            'correlation_id' => Uuid::v4(),
        ]);

        return true;
    }

    /**
     * @param array{entity_type: string, entity_id: string, action: string, payload: array<string, mixed>, version?: ?int} $event
     */
    public function enqueueLastochkaPayload(array $event): bool
    {
        $type = $event['entity_type'];

        if (!$this->enabled($type) || !$this->allowed($type, 'lastochka')) {
            return false;
        }

        $this->jobs->push('lastochka.payload.sync', [
            'entity_type' => $type,
            'entity_id' => $event['entity_id'],
            'action' => $event['action'],
            'version' => $event['version'] ?? null,
            'payload' => $event['payload'],
            'correlation_id' => Uuid::v4(),
        ]);

        return true;
    }

    /**
     * @return array{status: string, action?: string, lastochka_id?: string, reason?: string}
     */
    public function syncFromB24(string $type, string $id, ?string $correlationId = null): array
    {
        $correlationId ??= Uuid::v4();

        if (!$this->enabled($type) || !$this->allowed($type, 'b24')) {
            return $this->skip($type, $id, null, 'b24_to_lastochka', 'direction_off', $correlationId);
        }

        $raw = $this->b24->fetch($type, $id);

        if ($raw === null) {
            $this->log->add($correlationId, 'b24_to_lastochka', $type, $id, null, 'fetch', 'skipped', 'Сущность не найдена в Битрикс24');

            return ['status' => 'skipped', 'reason' => 'b24_not_found'];
        }

        if (!$this->b24->matchesScope($type, $raw)) {
            $this->log->add($correlationId, 'b24_to_lastochka', $type, $id, null, 'scope', 'skipped', 'Сущность вне области синхронизации');

            return ['status' => 'skipped', 'reason' => 'out_of_scope'];
        }

        $canonical = $this->mapper->toCanonical($type, $raw, 'b24');
        $canonical = $this->enrichLinks($type, $canonical, 'b24');
        $canonical = $this->ensureLinkedEntities($type, $canonical, 'b24', $correlationId);
        $canonical = $this->normalizeRequired($type, $canonical);
        $this->assertValid($type, $canonical);

        $hash = Schema::hash($type, $canonical);
        $map = $this->map->findByB24($type, $id);

        if ($map !== null && ($map['b24_hash'] ?? null) === $hash) {
            $this->log->add($correlationId, 'b24_to_lastochka', $type, $id, $map['lastochka_id'] ?? null, 'compare', 'skipped', 'Нет изменений (эхо или повтор)');

            return ['status' => 'skipped', 'reason' => 'no_changes'];
        }

        $resource = $this->mapper->resource($type, 'lastochka');
        $lastochkaId = $map['lastochka_id'] ?? ($canonical['lastochkaId'] ?? null);
        $existingRaw = null;

        if (is_string($lastochkaId) && $lastochkaId !== '') {
            try {
                $existingRaw = $this->lastochka->get($resource, $lastochkaId);
            } catch (ApiException $e) {
                if (!$e->isNotFound()) {
                    throw $e;
                }

                $lastochkaId = null;
            }
        }

        if ($lastochkaId === null || $lastochkaId === '') {
            $found = $this->findInLastochka($type, $canonical);

            if ($found !== null) {
                $lastochkaId = (string) ($found['id'] ?? '');
                $existingRaw = $found;
            }
        }

        if ($existingRaw === null && !$this->canCreate($type, 'b24')) {
            $this->log->add($correlationId, 'b24_to_lastochka', $type, $id, null, 'create', 'skipped', 'Создание из Битрикс24 запрещено политикой');

            return ['status' => 'skipped', 'reason' => 'create_not_allowed'];
        }

        if ($existingRaw !== null && $lastochkaId !== null && $lastochkaId !== '') {
            $existing = $this->mapper->toCanonical($type, $existingRaw, 'lastochka');
            $existing = $this->enrichLinks($type, $existing, 'lastochka');
            $merged = $this->conflicts->resolve($type, $canonical, $existing, 'b24');
            $payload = $this->mapper->fromCanonical($type, $merged, 'lastochka');
            $idempotencyKey = $this->idempotencyKey('b24_to_lastochka', $type, $id, $hash);
            $cached = $this->idempotency->get($idempotencyKey);

            if ($cached !== null) {
                $result = $cached;
                $this->logger->info('Использован сохранённый ответ идемпотентности', [
                    'entity_type' => $type,
                    'b24_id' => $id,
                    'lastochka_id' => $lastochkaId,
                    'operation' => 'update',
                ]);
            } else {
                $result = $this->lastochka->update($resource, $lastochkaId, $payload, $idempotencyKey);
                $this->idempotency->put($idempotencyKey, $result);
            }

            $lastochkaId = (string) ($result['id'] ?? $lastochkaId);
            $action = 'updated';
        } else {
            $merged = $canonical;
            $payload = $this->mapper->fromCanonical($type, $canonical, 'lastochka');
            $idempotencyKey = $this->idempotencyKey('b24_to_lastochka', $type, $id, $hash);
            $cached = $this->idempotency->get($idempotencyKey);

            if ($cached !== null) {
                $result = $cached;
                $this->logger->info('Использован сохранённый ответ идемпотентности', [
                    'entity_type' => $type,
                    'b24_id' => $id,
                    'operation' => 'create',
                ]);
            } else {
                $result = $this->lastochka->create($resource, $payload, $idempotencyKey);
                $this->idempotency->put($idempotencyKey, $result);
            }

            $lastochkaId = (string) ($result['id'] ?? '');
            $action = 'created';
        }

        if ($lastochkaId === '') {
            throw new SyncException("«Ласточка» не вернула ID при сохранении {$type} (B24 ID {$id})");
        }

        $sentHash = Schema::hash($type, $merged);

        $this->map->upsert($type, $id, $lastochkaId, $hash, $sentHash, 'b24_to_lastochka');
        $this->log->add($correlationId, 'b24_to_lastochka', $type, $id, $lastochkaId, $action, 'ok');

        $this->logger->info('Сущность синхронизирована из Битрикс24 в «Ласточку»', [
            'entity_type' => $type,
            'b24_id' => $id,
            'lastochka_id' => $lastochkaId,
            'action' => $action,
        ]);

        return ['status' => 'ok', 'action' => $action, 'lastochka_id' => $lastochkaId];
    }

    /**
     * @return array{status: string, action?: string, b24_id?: string, reason?: string}
     */
    public function syncFromLastochka(string $type, string $id, ?string $correlationId = null, ?string $action = null, ?int $version = null): array
    {
        $correlationId ??= Uuid::v4();

        if (!$this->enabled($type) || !$this->allowed($type, 'lastochka')) {
            return $this->skip($type, null, $id, 'lastochka_to_b24', 'direction_off', $correlationId);
        }

        if ($type === EntityType::PAYMENT) {
            return $this->skip($type, null, $id, 'lastochka_to_b24', 'payment_write_not_supported', $correlationId);
        }

        if ($action === 'delete') {
            return $this->skip($type, null, $id, 'lastochka_to_b24', 'delete_not_supported', $correlationId);
        }

        $resource = $this->mapper->resource($type, 'lastochka');

        try {
            $raw = $this->lastochka->get($resource, $id);
        } catch (ApiException $e) {
            if ($e->isNotFound()) {
                $this->log->add($correlationId, 'lastochka_to_b24', $type, null, $id, 'fetch', 'skipped', 'Сущность не найдена в «Ласточке»');

                return ['status' => 'skipped', 'reason' => 'lastochka_not_found'];
            }

            throw $e;
        }

        $canonical = $this->mapper->toCanonical($type, $raw, 'lastochka');

        return $this->syncLastochkaCanonical($type, $id, $canonical, $correlationId, $action, $version);
    }

    /**
     * Синхронизация по полному объекту из вебхука — без GET к API «Ласточки».
     *
     * @param array<string, mixed> $payload
     * @return array{status: string, action?: string, b24_id?: string, reason?: string}
     */
    public function syncFromLastochkaPayload(string $type, array $payload, ?string $correlationId = null, ?string $action = null, ?int $version = null): array
    {
        $correlationId ??= Uuid::v4();

        if (!$this->enabled($type) || !$this->allowed($type, 'lastochka')) {
            return $this->skip($type, null, null, 'lastochka_to_b24', 'direction_off', $correlationId);
        }

        if ($type === EntityType::PAYMENT) {
            return $this->skip($type, null, null, 'lastochka_to_b24', 'payment_write_not_supported', $correlationId);
        }

        if ($action === 'delete') {
            return $this->skip($type, null, null, 'lastochka_to_b24', 'delete_not_supported', $correlationId);
        }

        $canonical = $this->mapper->toCanonical($type, $payload, 'lastochka');
        $id = (string) ($canonical['lastochkaId'] ?? ($payload['id'] ?? ''));

        if ($id === '') {
            throw new SyncException("В payload «Ласточки» нет ID для {$type}");
        }

        return $this->syncLastochkaCanonical($type, $id, $canonical, $correlationId, $action, $version);
    }

    /**
     * @param array<string, mixed> $canonical
     * @return array{status: string, action?: string, b24_id?: string, reason?: string}
     */
    private function syncLastochkaCanonical(string $type, string $id, array $canonical, string $correlationId, ?string $action = null, ?int $version = null): array
    {
        $canonical = $this->enrichLinks($type, $canonical, 'lastochka');
        $canonical = $this->ensureLinkedEntities($type, $canonical, 'lastochka', $correlationId);
        $canonical = $this->normalizeRequired($type, $canonical);
        $this->assertValid($type, $canonical);

        $hash = Schema::hash($type, $canonical);
        $map = $this->map->findByLastochka($type, $id);

        if (
            $version !== null
            && $map !== null
            && isset($map['lastochka_version'])
            && $map['lastochka_version'] !== null
            && $version <= (int) $map['lastochka_version']
        ) {
            $this->log->add($correlationId, 'lastochka_to_b24', $type, $map['b24_id'] ?? null, $id, 'compare', 'skipped', 'Устаревшая версия события');

            return ['status' => 'skipped', 'reason' => 'stale_event'];
        }

        if ($map !== null && ($map['lastochka_hash'] ?? null) === $hash) {
            if ($version !== null) {
                $this->map->saveLastochkaVersion((int) $map['id'], $version);
            }

            $this->log->add($correlationId, 'lastochka_to_b24', $type, $map['b24_id'] ?? null, $id, 'compare', 'skipped', 'Нет изменений (эхо или повтор)');

            return ['status' => 'skipped', 'reason' => 'no_changes'];
        }

        $payloadB24Id = isset($canonical['b24Id']) ? (string) $canonical['b24Id'] : null;
        $b24Id = $map['b24_id'] ?? $payloadB24Id;
        $existingRaw = null;

        if (
            $map !== null
            && $payloadB24Id !== null
            && $payloadB24Id !== ''
            && (string) $map['b24_id'] !== $payloadB24Id
        ) {
            $this->logger->warning('B24 ID в payload не совпадает с картой ID', [
                'entity_type' => $type,
                'lastochka_id' => $id,
                'map_b24_id' => $map['b24_id'],
                'payload_b24_id' => $payloadB24Id,
            ]);
        }

        if (is_string($b24Id) && $b24Id !== '') {
            $existingRaw = $this->b24->fetch($type, $b24Id);
        }

        if ($existingRaw === null) {
            $found = $this->findInB24($type, $canonical);

            if ($found !== null) {
                $b24Id = (string) ($found['ID'] ?? $found['id'] ?? '');
                $existingRaw = $found;
            }
        }

        if ($existingRaw !== null && !$this->b24->matchesScope($type, $existingRaw)) {
            $this->log->add($correlationId, 'lastochka_to_b24', $type, $b24Id, $id, 'scope', 'skipped', 'Сущность вне области синхронизации');

            return ['status' => 'skipped', 'reason' => 'out_of_scope'];
        }

        if ($existingRaw !== null && $b24Id !== null && $b24Id !== '') {
            return $this->updateB24FromLastochka($type, $b24Id, $existingRaw, $canonical, $id, $correlationId, $hash, $version);
        }

        if (!$this->canCreate($type, 'lastochka')) {
            $this->log->add($correlationId, 'lastochka_to_b24', $type, null, $id, 'create', 'skipped', 'Создание из «Ласточки» запрещено политикой');

            return ['status' => 'skipped', 'reason' => 'create_not_allowed'];
        }

        return $this->createB24FromLastochka($type, $canonical, $id, $correlationId, $hash, $version);
    }

    /**
     * @param array<string, mixed> $existingRaw
     * @param array<string, mixed> $canonical
     * @return array{status: string, action: string, b24_id: string}
     */
    private function updateB24FromLastochka(
        string $type,
        string $b24Id,
        array $existingRaw,
        array $canonical,
        string $lastochkaId,
        string $correlationId,
        string $hash,
        ?int $version = null
    ): array {
        $existing = $this->mapper->toCanonical($type, $existingRaw, 'b24');
        $existing = $this->enrichLinks($type, $existing, 'b24');
        $merged = $this->conflicts->resolve($type, $canonical, $existing, 'lastochka');
        $fields = $this->mapper->fromCanonical($type, $merged, 'b24');

        $this->b24->update($type, $b24Id, $fields);

        $sentHash = Schema::hash($type, $merged);

        $this->map->upsert($type, $b24Id, $lastochkaId, $sentHash, $hash, 'lastochka_to_b24', $version);
        $this->log->add($correlationId, 'lastochka_to_b24', $type, $b24Id, $lastochkaId, 'updated', 'ok');

        $this->logger->info('Сущность обновлена в Битрикс24 из «Ласточки»', [
            'entity_type' => $type,
            'b24_id' => $b24Id,
            'lastochka_id' => $lastochkaId,
        ]);

        return ['status' => 'ok', 'action' => 'updated', 'b24_id' => $b24Id];
    }

    /**
     * @param array<string, mixed> $canonical
     * @return array{status: string, action: string, b24_id: string}
     */
    private function createB24FromLastochka(
        string $type,
        array $canonical,
        string $lastochkaId,
        string $correlationId,
        string $hash,
        ?int $version = null
    ): array {
        $fields = $this->mapper->fromCanonical($type, $canonical, 'b24');
        $fields = $this->ensureB24Fields($type, $fields, $canonical);

        $b24Id = $this->b24->create($type, $fields);

        if ($b24Id === '') {
            throw new SyncException("Битрикс24 не вернул ID при создании {$type} (Lastochka ID {$lastochkaId})");
        }

        $sentHash = Schema::hash($type, $canonical);

        $this->map->upsert($type, $b24Id, $lastochkaId, $sentHash, $hash, 'lastochka_to_b24', $version);
        $this->log->add($correlationId, 'lastochka_to_b24', $type, $b24Id, $lastochkaId, 'created', 'ok');

        $this->logger->info('Сущность создана в Битрикс24 из «Ласточки»', [
            'entity_type' => $type,
            'b24_id' => $b24Id,
            'lastochka_id' => $lastochkaId,
        ]);

        return ['status' => 'ok', 'action' => 'created', 'b24_id' => $b24Id];
    }

    public function pullB24(string $type, ?string $since = null, ?int $limit = null): int
    {
        if (!$this->enabled($type) || !$this->allowed($type, 'b24')) {
            return 0;
        }

        if ($type === EntityType::PAYMENT) {
            $this->logger->warning('Массовое чтение платежей из Битрикс24 пока не поддерживается');

            return 0;
        }

        $cursorName = 'b24:' . $type;
        $cursor = $since ?? $this->cursors->get($cursorName);

        if ($cursor === null || $cursor === '') {
            $cursor = DateWindow::initialSince((int) $this->config->get('sync.initial_lookback_days', 7));
        }

        $overlap = (int) $this->config->get('sync.pull_overlap_seconds', 120);
        $effectiveSince = DateWindow::subtractSeconds($cursor, $overlap);
        $limit ??= (int) $this->config->get('sync.batch_size', 50);

        $items = $this->b24->listChanged($type, $effectiveSince, $this->mapper->b24SelectFields($type), $limit);
        $maxDate = $cursor;
        $count = 0;

        foreach ($items as $item) {
            $id = $item['ID'] ?? $item['id'] ?? null;

            if ($id === null || $id === '') {
                continue;
            }

            $this->jobs->push('b24.entity.sync', [
                'entity_type' => $type,
                'entity_id' => (string) $id,
                'action' => 'pull',
                'correlation_id' => Uuid::v4(),
            ]);

            $maxDate = DateWindow::max($maxDate, isset($item['DATE_MODIFY']) ? (string) $item['DATE_MODIFY'] : null) ?? $maxDate;
            $count++;
        }

        if ($count > 0) {
            $this->cursors->set($cursorName, $maxDate);
        }

        return $count;
    }

    public function pullLastochka(string $type, ?string $cursor = null, ?int $limit = null): int
    {
        if (!$this->enabled($type) || !$this->allowed($type, 'lastochka')) {
            return 0;
        }

        $cursorName = 'lastochka:' . $type;
        $cursor ??= $this->cursors->get($cursorName);
        $limit ??= (int) $this->config->get('sync.batch_size', 100);

        $resource = $this->mapper->resource($type, 'lastochka');
        $result = $this->lastochka->changes($resource, $cursor, $limit);
        $count = 0;
        $maxUpdatedAt = $cursor;

        foreach ($result['items'] as $item) {
            $id = $item['id'] ?? null;

            if ($id === null || $id === '') {
                continue;
            }

            $this->jobs->push('lastochka.entity.sync', [
                'entity_type' => $type,
                'entity_id' => (string) $id,
                'action' => 'pull',
                'correlation_id' => Uuid::v4(),
            ]);

            $maxUpdatedAt = DateWindow::max($maxUpdatedAt, isset($item['updated_at']) ? (string) $item['updated_at'] : null) ?? $maxUpdatedAt;
            $count++;
        }

        $next = $result['next'] ?? null;

        if (is_string($next) && $next !== '' && $next !== $cursor) {
            $this->cursors->set($cursorName, $next);
        } elseif ($count > 0 && $maxUpdatedAt !== null) {
            $this->cursors->set($cursorName, $maxUpdatedAt);
        }

        return $count;
    }

    public function enabled(string $type): bool
    {
        $entities = $this->config->get('sync.entities', []);

        return is_array($entities) && in_array($type, $entities, true);
    }

    public function allowed(string $type, string $source): bool
    {
        $direction = (string) $this->config->get('sync.direction.' . $type, 'both');

        return match ($direction) {
            'off' => false,
            'b24_to_lastochka' => $source === 'b24',
            'lastochka_to_b24' => $source === 'lastochka',
            default => true,
        };
    }

    public function canCreate(string $type, string $source): bool
    {
        $policy = (string) $this->config->get('sync.create_from.' . $type, 'both');

        return match ($policy) {
            'none' => false,
            'b24' => $source === 'b24',
            'lastochka' => $source === 'lastochka',
            default => true,
        };
    }

    /**
     * Если отправка/контакт ссылается на компанию, которой ещё нет в карте ID,
     * сначала синхронизируем компанию. Это спасает от порядка событий,
     * когда сделка приходит раньше компании.
     *
     * @param array<string, mixed> $canonical
     * @return array<string, mixed>
     */
    private function ensureLinkedEntities(string $type, array $canonical, string $source, string $correlationId): array
    {
        $link = null;

        if ($type === EntityType::SHIPMENT) {
            $link = $source === 'b24'
                ? ['field' => 'clientB24Id', 'target' => 'clientLastochkaId']
                : ['field' => 'clientLastochkaId', 'target' => 'clientB24Id'];
        }

        if ($type === EntityType::CONTACT) {
            $link = $source === 'b24'
                ? ['field' => 'companyB24Id', 'target' => 'companyLastochkaId']
                : ['field' => 'companyLastochkaId', 'target' => 'companyB24Id'];
        }

        if ($link === null || empty($canonical[$link['field']]) || !empty($canonical[$link['target']])) {
            return $canonical;
        }

        try {
            if ($source === 'b24') {
                $this->syncFromB24(EntityType::COUNTERPARTY, (string) $canonical[$link['field']], $correlationId);
            } else {
                $this->syncFromLastochka(EntityType::COUNTERPARTY, (string) $canonical[$link['field']], $correlationId);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Не удалось предварительно синхронизировать связанную компанию', [
                'entity_type' => $type,
                'source' => $source,
                'company_ref' => $canonical[$link['field']],
                'error' => $e->getMessage(),
            ]);

            return $canonical;
        }

        return $this->enrichLinks($type, $canonical, $source);
    }

    /**
     * @param array<string, mixed> $canonical
     * @return array<string, mixed>
     */
    private function enrichLinks(string $type, array $canonical, string $source): array
    {
        if ($type === EntityType::SHIPMENT) {
            $canonical = $this->link($canonical, EntityType::COUNTERPARTY, 'clientB24Id', 'clientLastochkaId', $source);
        }

        if ($type === EntityType::CONTACT) {
            $canonical = $this->link($canonical, EntityType::COUNTERPARTY, 'companyB24Id', 'companyLastochkaId', $source);
        }

        if ($type === EntityType::PAYMENT) {
            $canonical = $this->link($canonical, EntityType::SHIPMENT, 'shipmentB24Id', 'shipmentLastochkaId', $source);
        }

        return $canonical;
    }

    /**
     * @param array<string, mixed> $canonical
     * @return array<string, mixed>
     */
    private function link(
        array $canonical,
        string $entityType,
        string $b24Key,
        string $lastochkaKey,
        string $source
    ): array {
        if ($source === 'b24') {
            if (!empty($canonical[$b24Key]) && empty($canonical[$lastochkaKey])) {
                $map = $this->map->findByB24($entityType, (string) $canonical[$b24Key]);
                if ($map !== null && !empty($map['lastochka_id'])) {
                    $canonical[$lastochkaKey] = (string) $map['lastochka_id'];
                }
            }
        } else {
            if (!empty($canonical[$lastochkaKey]) && empty($canonical[$b24Key])) {
                $map = $this->map->findByLastochka($entityType, (string) $canonical[$lastochkaKey]);
                if ($map !== null && !empty($map['b24_id'])) {
                    $canonical[$b24Key] = (string) $map['b24_id'];
                }
            }
        }

        return $canonical;
    }

    /**
     * @param array<string, mixed> $canonical
     * @return array<string, mixed>|null
     */
    private function findInLastochka(string $type, array $canonical): ?array
    {
        $resource = $this->mapper->resource($type, 'lastochka');
        $queries = [];

        if (!empty($canonical['b24Id'])) {
            $queries[] = ['external_id' => (string) $canonical['b24Id']];
        }

        $match = $this->mapper->matchConfig($type);
        $fields = is_array($match['lastochka'] ?? null) ? $match['lastochka'] : [];

        foreach ($fields as $field) {
            $canonicalField = $this->mapper->canonicalFieldFor($type, 'lastochka', (string) $field);

            if ($canonicalField !== null && !empty($canonical[$canonicalField])) {
                $queries[] = [(string) $field => (string) $canonical[$canonicalField]];
            }
        }

        foreach ($queries as $query) {
            try {
                $result = $this->lastochka->list($resource, $query + ['limit' => 5]);
            } catch (\Throwable $e) {
                $this->logger->warning('Не удалось выполнить поиск в «Ласточке»', [
                    'entity_type' => $type,
                    'query' => $query,
                    'error' => $e->getMessage(),
                ]);
                continue;
            }

            foreach ($result['items'] as $item) {
                $matches = true;

                foreach ($query as $field => $value) {
                    if ((string) ($item[$field] ?? '') !== (string) $value) {
                        $matches = false;
                        break;
                    }
                }

                if ($matches) {
                    return $item;
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $canonical
     * @return array<string, mixed>|null
     */
    private function findInB24(string $type, array $canonical): ?array
    {
        if (!empty($canonical['b24Id'])) {
            $found = $this->b24->fetch($type, (string) $canonical['b24Id']);

            if ($found !== null) {
                return $found;
            }
        }

        $match = $this->mapper->matchConfig($type);
        $fields = is_array($match['b24'] ?? null) ? $match['b24'] : [];
        $criteria = [];

        foreach ($fields as $field) {
            $canonicalField = $this->mapper->canonicalFieldFor($type, 'b24', (string) $field);

            if ($canonicalField !== null && !empty($canonical[$canonicalField])) {
                $criteria[(string) $field] = (string) $canonical[$canonicalField];
            }
        }

        if ($criteria === []) {
            return null;
        }

        return $this->b24->findByFields($type, $criteria);
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $canonical
     * @return array<string, mixed>
     */
    private function ensureB24Fields(string $type, array $fields, array $canonical): array
    {
        if ($type === EntityType::COUNTERPARTY && empty($fields['TITLE'])) {
            $fields['TITLE'] = (string) ($canonical['name'] ?? $canonical['inn'] ?? 'Без названия');
        }

        if ($type === EntityType::CONTACT && empty($fields['NAME'])) {
            $fields['NAME'] = (string) ($canonical['firstName'] ?? $canonical['lastName'] ?? $canonical['email'] ?? 'Контакт');
        }

        if ($type === EntityType::SHIPMENT) {
            if (empty($fields['TITLE'])) {
                $fields['TITLE'] = (string) (
                    $canonical['route']
                    ?? $canonical['number']
                    ?? $canonical['shipmentId']
                    ?? 'Отправка'
                );
            }

            if (empty($fields['CURRENCY_ID'])) {
                $fields['CURRENCY_ID'] = (string) $this->config->get('sync.default_currency', 'RUB');
            }
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $canonical
     * @return array<string, mixed>
     */
    private function normalizeRequired(string $type, array $canonical): array
    {
        if ($type === EntityType::COUNTERPARTY && empty($canonical['name'])) {
            $canonical['name'] = (string) (
                $canonical['inn']
                ?? 'Без названия'
            );
        }

        return $canonical;
    }

    /**
     * @param array<string, mixed> $canonical
     */
    private function assertValid(string $type, array $canonical): void
    {
        $errors = Schema::validate($type, $canonical);

        if ($errors !== []) {
            throw new SyncException("Некорректные данные {$type}: " . implode('; ', $errors));
        }
    }

    /**
     * @return array{status: string, reason: string}
     */
    private function skip(
        string $type,
        ?string $b24Id,
        ?string $lastochkaId,
        string $direction,
        string $reason,
        string $correlationId
    ): array {
        $this->log->add($correlationId, $direction, $type, $b24Id, $lastochkaId, 'skip', 'skipped', $reason);

        return ['status' => 'skipped', 'reason' => $reason];
    }

    private function idempotencyKey(string $direction, string $type, string $id, string $hash): string
    {
        return hash('sha256', implode(':', [$direction, $type, $id, $hash]));
    }
}
