<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Sync;

use Firmova\LastochkaB24\Bitrix24\GatewayInterface;
use Firmova\LastochkaB24\Bitrix24\RestException;
use Firmova\LastochkaB24\Lastochka\ApiException;
use Firmova\LastochkaB24\Lastochka\ClientInterface;
use Firmova\LastochkaB24\Storage\Repository\CursorRepository;
use Firmova\LastochkaB24\Storage\Repository\IdempotencyRepository;
use Firmova\LastochkaB24\Storage\Repository\JobRepository;
use Firmova\LastochkaB24\Storage\Repository\LockRepository;
use Firmova\LastochkaB24\Storage\Repository\MapRepository;
use Firmova\LastochkaB24\Storage\Repository\SyncLogRepository;
use Firmova\LastochkaB24\Support\Clock;
use Firmova\LastochkaB24\Support\CompositeCursor;
use Firmova\LastochkaB24\Support\Config;
use Firmova\LastochkaB24\Support\DateWindow;
use Firmova\LastochkaB24\Support\Logger;
use Firmova\LastochkaB24\Support\RetryBudget;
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
        private readonly IdempotencyRepository $idempotency,
        private readonly ?\Firmova\LastochkaB24\Storage\Repository\LockRepository $locks = null,
        private readonly ?\Firmova\LastochkaB24\Storage\Repository\ConflictLogRepository $conflictLog = null
    ) {
    }

    /**
     * Сериализует синхронизацию одной сущности между процессами.
     *
     * Колбэк получает функцию продления/проверки владения. Её нужно вызывать
     * до и после каждой длительной внешней операции. Дополнительно
     * EntityLockGuard независимо продлевает блокировку, поэтому серия
     * вызовов и вложенная синхронизация связанной сущности не приводят к
     * истечению TTL.
     *
     * @template T
     * @param callable(callable(): bool): T $callback
     * @return T
     */
    private function withEntityLock(string $name, callable $callback): mixed
    {
        if ($this->locks === null) {
            return $callback(static fn (): bool => true);
        }

        $owner = (gethostname() ?: 'host') . ':' . getmypid() . ':' . bin2hex(random_bytes(4));
        $ttl = RetryBudget::lockTtlSeconds($this->config);

        if (!$this->locks->acquire($name, $owner, $ttl)) {
            throw new SyncException('Сущность уже синхронизируется другим процессом: ' . $name);
        }

        $guard = new EntityLockGuard($this->locks, $name, $owner, $ttl, $this->logger);
        $guard->start();

        $touch = static function () use ($guard): bool {
            $guard->checkpoint();

            return true;
        };

        try {
            $result = $callback($touch);

            // Перед возвратом убеждаемся, что блокировка всё ещё наша.
            // release() ограничен owner, поэтому чужую блокировку не удалит.
            $touch();

            return $result;
        } finally {
            $guard->stop();
            $guard->release();
        }
    }

    /**
     * @param callable(): bool|null $touch
     */
    private function renewLock(?callable $touch): void
    {
        if ($touch !== null && !$touch()) {
            throw new LockLostException('Блокировка синхронизации потеряна');
        }
    }

    /**
     * Каноническое имя блокировки: B24 ID, если он известен, иначе Lastochka
     * ID. Для события «Ласточки» B24 ID берётся из карты ID или external_id,
     * поэтому встречные синхронизации одной сущности используют одну запись
     * sync_locks.
     */
    private function entityLockName(string $type, ?string $b24Id, ?string $lastochkaId): string
    {
        $b24Id = $b24Id !== null && $b24Id !== '' ? $b24Id : null;
        $lastochkaId = $lastochkaId !== null && $lastochkaId !== '' ? $lastochkaId : null;

        if ($lastochkaId !== null) {
            // Карта ID — авторитетный источник связи. Если payload содержит
            // устаревший external_id, встречная синхронизация всё равно
            // должна взять ту же блокировку.
            $map = $this->map->findByLastochka($type, $lastochkaId);

            if ($map !== null && !empty($map['b24_id'])) {
                $b24Id = (string) $map['b24_id'];
            }
        }

        return LockRepository::entityName($type, $b24Id, $lastochkaId);
    }

    /**
     * Возвращает описание задачи для события Битрикс24 или null, если
     * направление выключено. Используется контроллером для атомарной
     * записи события и задачи в одной транзакции.
     *
     * @param array{entity_type: string, entity_id: string, action: string} $event
     * @return array{type: string, payload: array<string, mixed>}|null
     */
    public function planB24Event(array $event): ?array
    {
        $type = $event['entity_type'];

        if (!$this->enabled($type) || !$this->allowed($type, 'b24')) {
            return null;
        }

        return [
            'type' => 'b24.entity.sync',
            'payload' => [
                'entity_type' => $type,
                'entity_id' => $event['entity_id'],
                'action' => $event['action'],
                'correlation_id' => Uuid::v4(),
            ],
        ];
    }

    /**
     * @param array{entity_type: string, entity_id: string, action: string, version?: ?int, event_at?: ?string} $event
     * @return array{type: string, payload: array<string, mixed>}|null
     */
    public function planLastochkaEvent(array $event): ?array
    {
        $type = $event['entity_type'];

        if (!$this->enabled($type) || !$this->allowed($type, 'lastochka')) {
            return null;
        }

        return [
            'type' => 'lastochka.entity.sync',
            'payload' => [
                'entity_type' => $type,
                'entity_id' => $event['entity_id'],
                'action' => $event['action'],
                'version' => $event['version'] ?? null,
                'event_at' => $event['event_at'] ?? null,
                'correlation_id' => Uuid::v4(),
            ],
        ];
    }

    /**
     * @param array{entity_type: string, entity_id: string, action: string, payload: array<string, mixed>, version?: ?int, event_at?: ?string} $event
     * @return array{type: string, payload: array<string, mixed>}|null
     */
    public function planLastochkaPayload(array $event): ?array
    {
        $type = $event['entity_type'];

        if (!$this->enabled($type) || !$this->allowed($type, 'lastochka')) {
            return null;
        }

        return [
            'type' => 'lastochka.payload.sync',
            'payload' => [
                'entity_type' => $type,
                'entity_id' => $event['entity_id'],
                'action' => $event['action'],
                'version' => $event['version'] ?? null,
                'event_at' => $event['event_at'] ?? null,
                'payload' => $event['payload'],
                'correlation_id' => Uuid::v4(),
            ],
        ];
    }

    /**
     * @param array{entity_type: string, entity_id: string, action: string} $event
     */
    public function enqueueB24Event(array $event, ?string $dedupeKey = null, ?int $eventId = null): bool
    {
        $spec = $this->planB24Event($event);

        if ($spec === null) {
            return false;
        }

        if ($dedupeKey !== null) {
            $this->jobs->pushUnique($spec['type'], $spec['payload'], $dedupeKey, null, 8, 'default', $eventId);
        } else {
            $this->jobs->push($spec['type'], $spec['payload'], null, 8, 'default', null, $eventId);
        }

        return true;
    }

    /**
     * @param array{entity_type: string, entity_id: string, action: string, version?: ?int, event_at?: ?string} $event
     */
    public function enqueueLastochkaEvent(array $event, ?string $dedupeKey = null, ?int $eventId = null): bool
    {
        $spec = $this->planLastochkaEvent($event);

        if ($spec === null) {
            return false;
        }

        if ($dedupeKey !== null) {
            $this->jobs->pushUnique($spec['type'], $spec['payload'], $dedupeKey, null, 8, 'default', $eventId);
        } else {
            $this->jobs->push($spec['type'], $spec['payload'], null, 8, 'default', null, $eventId);
        }

        return true;
    }

    /**
     * @param array{entity_type: string, entity_id: string, action: string, payload: array<string, mixed>, version?: ?int, event_at?: ?string} $event
     */
    public function enqueueLastochkaPayload(array $event, ?string $dedupeKey = null, ?int $eventId = null): bool
    {
        $spec = $this->planLastochkaPayload($event);

        if ($spec === null) {
            return false;
        }

        if ($dedupeKey !== null) {
            $this->jobs->pushUnique($spec['type'], $spec['payload'], $dedupeKey, null, 8, 'default', $eventId);
        } else {
            $this->jobs->push($spec['type'], $spec['payload'], null, 8, 'default', null, $eventId);
        }

        return true;
    }

    /**
     * @return array{status: string, action?: string, lastochka_id?: string, reason?: string}
     */
    public function syncFromB24(string $type, string $id, ?string $correlationId = null): array
    {
        return $this->withEntityLock(
            $this->entityLockName($type, $id, null),
            fn (callable $touch): array => $this->doSyncFromB24($type, $id, $correlationId, $touch)
        );
    }

    /**
     * @return array{status: string, action?: string, lastochka_id?: string, reason?: string}
     */
    private function doSyncFromB24(string $type, string $id, ?string $correlationId = null, ?callable $touch = null): array
    {
        $correlationId ??= Uuid::v4();
        $this->renewLock($touch);

        if (!$this->enabled($type) || !$this->allowed($type, 'b24')) {
            return $this->skip($type, $id, null, 'b24_to_lastochka', 'direction_off', $correlationId);
        }

        $raw = $this->b24->fetch($type, $id);
        $this->renewLock($touch);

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
        $canonical = $this->ensureLinkedEntities($type, $canonical, 'b24', $correlationId, $touch);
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
            $this->renewLock($touch);

            try {
                $existingRaw = $this->lastochka->get($resource, $lastochkaId);
            } catch (ApiException $e) {
                if (!$e->isNotFound()) {
                    throw $e;
                }

                $lastochkaId = null;
            }

            $this->renewLock($touch);
        }

        if ($lastochkaId === null || $lastochkaId === '') {
            $this->renewLock($touch);
            $found = $this->findInLastochka($type, $canonical, $touch);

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
            $resolution = $this->conflicts->resolveWithReport($type, $canonical, $existing, 'b24');
            $merged = $resolution['data'];
            $this->logConflicts($correlationId, $type, $id, $lastochkaId, $resolution['conflicts'], 'b24');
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
                $this->renewLock($touch);
                $result = $this->lastochka->update($resource, $lastochkaId, $payload, $idempotencyKey);
                $this->renewLock($touch);
                $this->safeIdempotencyPut($idempotencyKey, $result);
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
                try {
                    $this->renewLock($touch);
                    $result = $this->lastochka->create($resource, $payload, $idempotencyKey);
                    $this->renewLock($touch);
                    $this->safeIdempotencyPut($idempotencyKey, $result);
                } catch (ApiException $e) {
                    if (!$e->isAmbiguous()) {
                        throw $e;
                    }

                    // Сервер мог создать сущность, но ответ потерян.
                    // Пытаемся найти её по стабильному внешнему ID, а не
                    // создавать повторно вслепую.
                    $this->logger->warning('Неоднозначный результат CREATE в «Ласточке», запускаем reconciliation', [
                        'entity_type' => $type,
                        'b24_id' => $id,
                    ]);

                    $found = $this->findInLastochka($type, $canonical, $touch);

                    if ($found === null) {
                        throw new AmbiguousCreateException(
                            "Неоднозначный результат создания {$type} в «Ласточке» (B24 ID {$id}); "
                            . 'сущность не найдена по external_id — требуется ручная проверка'
                        );
                    }

                    $result = $found;
                }
            }

            $lastochkaId = (string) ($result['id'] ?? '');
            $action = 'created';
        }

        if ($lastochkaId === '') {
            throw new SyncException("«Ласточка» не вернула ID при сохранении {$type} (B24 ID {$id})");
        }

        $sentHash = Schema::hash($type, $merged);

        $this->renewLock($touch);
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
    public function syncFromLastochka(string $type, string $id, ?string $correlationId = null, ?string $action = null, ?int $version = null, ?string $eventAt = null): array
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

        // GET безопасен и не требует блокировки. Он выполняется до её захвата,
        // чтобы по external_id определить канонический B24 ID и взять ту же
        // блокировку, что и встречная синхронизация B24 → «Ласточка».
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
        $b24Hint = isset($canonical['b24Id']) ? (string) $canonical['b24Id'] : null;

        return $this->withEntityLock(
            $this->entityLockName($type, $b24Hint, $id),
            fn (callable $touch): array => $this->syncLastochkaCanonical(
                $type,
                $id,
                $canonical,
                $correlationId,
                $action,
                $version,
                $eventAt,
                $touch
            )
        );
    }

    /**
     * Синхронизация по полному объекту из вебхука — без GET к API «Ласточки».
     *
     * @param array<string, mixed> $payload
     * @return array{status: string, action?: string, b24_id?: string, reason?: string}
     */
    public function syncFromLastochkaPayload(string $type, array $payload, ?string $correlationId = null, ?string $action = null, ?int $version = null, ?string $eventAt = null): array
    {
        // Для выключенного направления/платежей/удалений не нужно ни читать
        // payload в каноническую модель, ни брать блокировку.
        if (!$this->enabled($type)
            || !$this->allowed($type, 'lastochka')
            || $type === EntityType::PAYMENT
            || $action === 'delete'
        ) {
            return $this->doSyncFromLastochkaPayload($type, $payload, $correlationId, $action, $version, $eventAt);
        }

        $id = $payload['id'] ?? ($payload['data']['id'] ?? null);

        if (!is_string($id) && !is_int($id)) {
            return $this->doSyncFromLastochkaPayload($type, $payload, $correlationId, $action, $version, $eventAt);
        }

        $canonical = $this->mapper->toCanonical($type, $payload, 'lastochka');
        $b24Hint = isset($canonical['b24Id']) ? (string) $canonical['b24Id'] : null;

        return $this->withEntityLock(
            $this->entityLockName($type, $b24Hint, (string) $id),
            fn (callable $touch): array => $this->doSyncFromLastochkaPayload(
                $type,
                $payload,
                $correlationId,
                $action,
                $version,
                $eventAt,
                $touch
            )
        );
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{status: string, action?: string, b24_id?: string, reason?: string}
     */
    private function doSyncFromLastochkaPayload(string $type, array $payload, ?string $correlationId = null, ?string $action = null, ?int $version = null, ?string $eventAt = null, ?callable $touch = null): array
    {
        $correlationId ??= Uuid::v4();
        $this->renewLock($touch);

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

        return $this->syncLastochkaCanonical($type, $id, $canonical, $correlationId, $action, $version, $eventAt, $touch);
    }

    /**
     * @param array<string, mixed> $canonical
     * @return array{status: string, action?: string, b24_id?: string, reason?: string}
     */
    private function syncLastochkaCanonical(
        string $type,
        string $id,
        array $canonical,
        string $correlationId,
        ?string $action = null,
        ?int $version = null,
        ?string $eventAt = null,
        ?callable $touch = null
    ): array {
        $this->renewLock($touch);

        $eventAt = Clock::toUtcMicro($eventAt);

        if ($eventAt !== null) {
            // В контракте полного снимка нет updated_at: временем изменения
            // сущности считается timestamp события. Оно же используется
            // ConflictResolver для newest_wins.
            $canonical['updatedAt'] = $eventAt;
        }

        $canonical = $this->enrichLinks($type, $canonical, 'lastochka');
        $canonical = $this->ensureLinkedEntities($type, $canonical, 'lastochka', $correlationId, $touch);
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

        // Защита от запоздавшего полного снимка. Строго более старый
        // timestamp не применяется. Равный timestamp при отличающихся
        // данных считается неоднозначным: не перезаписываем актуальное
        // состояние, пока «Ласточка» не подтвердит порядок событий.
        if ($eventAt !== null && $map !== null && !empty($map['lastochka_event_at'])) {
            $incomingAt = $this->eventTimestamp($eventAt);
            $storedAt = $this->eventTimestamp((string) $map['lastochka_event_at']);

            if ($incomingAt !== null && $storedAt !== null) {
                if ($incomingAt < $storedAt) {
                    $this->log->add($correlationId, 'lastochka_to_b24', $type, $map['b24_id'] ?? null, $id, 'compare', 'skipped', 'Устаревшее событие по timestamp');

                    return ['status' => 'skipped', 'reason' => 'stale_event'];
                }

                if ($incomingAt == $storedAt && ($map['lastochka_hash'] ?? null) !== $hash) {
                    $this->log->add($correlationId, 'lastochka_to_b24', $type, $map['b24_id'] ?? null, $id, 'compare', 'skipped', 'Неоднозначный порядок событий: одинаковый timestamp');

                    return ['status' => 'skipped', 'reason' => 'ambiguous_event_order'];
                }
            }
        }

        if ($map !== null && ($map['lastochka_hash'] ?? null) === $hash) {
            if ($version !== null) {
                $this->map->saveLastochkaVersion((int) $map['id'], $version);
            }

            if ($eventAt !== null) {
                $this->map->saveLastochkaEventAt((int) $map['id'], $eventAt);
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
            $this->renewLock($touch);
            $existingRaw = $this->b24->fetch($type, $b24Id);
            $this->renewLock($touch);
        }

        if ($existingRaw === null) {
            $this->renewLock($touch);
            $found = $this->findInB24($type, $canonical, $touch);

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
            return $this->updateB24FromLastochka($type, $b24Id, $existingRaw, $canonical, $id, $correlationId, $hash, $version, $eventAt, $touch);
        }

        if (!$this->canCreate($type, 'lastochka')) {
            $this->log->add($correlationId, 'lastochka_to_b24', $type, null, $id, 'create', 'skipped', 'Создание из «Ласточки» запрещено политикой');

            return ['status' => 'skipped', 'reason' => 'create_not_allowed'];
        }

        return $this->createB24FromLastochka($type, $canonical, $id, $correlationId, $hash, $version, $eventAt, $touch);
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
        ?int $version = null,
        ?string $eventAt = null,
        ?callable $touch = null
    ): array {
        $existing = $this->mapper->toCanonical($type, $existingRaw, 'b24');
        $existing = $this->enrichLinks($type, $existing, 'b24');

        // Полный снимок из «Ласточки» описывает текущее состояние целиком,
        // поэтому для полей без явного владельца побеждает источник.
        // Порядок событий «Ласточки» уже проверен по event timestamp выше.
        // Для исторических событий без timestamp сохраняется настроенная
        // стратегия (обычно newest_wins).
        $strategyOverride = $eventAt !== null ? 'source_wins' : null;
        $resolution = $this->conflicts->resolveWithReport(
            $type,
            $canonical,
            $existing,
            'lastochka',
            $strategyOverride
        );
        $merged = $resolution['data'];
        $this->logConflicts($correlationId, $type, $b24Id, $lastochkaId, $resolution['conflicts'], 'lastochka');
        $fields = $this->mapper->fromCanonical($type, $merged, 'b24');

        $this->renewLock($touch);
        $this->b24->update($type, $b24Id, $fields);

        $sentHash = Schema::hash($type, $merged);

        $this->renewLock($touch);
        $this->map->upsert($type, $b24Id, $lastochkaId, $sentHash, $hash, 'lastochka_to_b24', $version, $eventAt);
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
        ?int $version = null,
        ?string $eventAt = null,
        ?callable $touch = null
    ): array {
        $fields = $this->mapper->fromCanonical($type, $canonical, 'b24');
        $fields = $this->ensureB24Fields($type, $fields, $canonical);

        try {
            $this->renewLock($touch);
            $b24Id = $this->b24->create($type, $fields);
        } catch (RestException $e) {
            if (!$e->isAmbiguous()) {
                throw $e;
            }

            $this->logger->warning('Неоднозначный результат CREATE в Битрикс24, запускаем reconciliation', [
                'entity_type' => $type,
                'lastochka_id' => $lastochkaId,
            ]);

            $this->renewLock($touch);
            $found = $this->findInB24($type, $canonical, $touch);

            if ($found === null) {
                throw new AmbiguousCreateException(
                    "Неоднозначный результат создания {$type} в Битрикс24 (Lastochka ID {$lastochkaId}); "
                    . 'сущность не найдена по стабильному идентификатору — требуется ручная проверка'
                );
            }

            $b24Id = (string) ($found['ID'] ?? $found['id'] ?? '');
        }

        if ($b24Id === '') {
            $this->renewLock($touch);
            $found = $this->findInB24($type, $canonical, $touch);

            if ($found === null) {
                throw new AmbiguousCreateException(
                    "Битрикс24 не вернул ID при создании {$type} (Lastochka ID {$lastochkaId})"
                );
            }

            $b24Id = (string) ($found['ID'] ?? $found['id'] ?? '');
        }

        $sentHash = Schema::hash($type, $canonical);

        $this->renewLock($touch);
        $this->map->upsert($type, $b24Id, $lastochkaId, $sentHash, $hash, 'lastochka_to_b24', $version, $eventAt);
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
        try {
            return $this->withEntityLock(
                'pull:b24:' . $type,
                fn (callable $touch): int => $this->doPullB24($type, $since, $limit, $touch)
            );
        } catch (SyncException $e) {
            if ($this->isLockBusy($e)) {
                $this->logger->warning('Pull уже выполняется другим процессом', ['entity_type' => $type, 'source' => 'b24']);

                return 0;
            }

            throw $e;
        }
    }

    private function doPullB24(string $type, ?string $since = null, ?int $limit = null, ?callable $touch = null): int
    {
        $this->renewLock($touch);

        if (!$this->enabled($type) || !$this->allowed($type, 'b24')) {
            return 0;
        }

        if ($type === EntityType::PAYMENT) {
            $this->logger->warning('Массовое чтение платежей из Битрикс24 пока не поддерживается');

            return 0;
        }

        $cursorName = 'b24:' . $type;
        $cursor = CompositeCursor::parse($since ?? $this->cursors->get($cursorName));
        $cursorDate = $cursor['date'] ?? DateWindow::initialSince((int) $this->config->get('sync.initial_lookback_days', 7));
        $cursorId = $cursor['id'];
        $limit ??= (int) $this->config->get('sync.batch_size', 50);

        // Одинаковые DATE_MODIFY разбираются по ID, поэтому перекрытие
        // окна не требуется. Это также не даёт «застрять» на странице,
        // целиком состоящей из уже обработанных записей.
        $effectiveSince = $cursorDate;
        $afterId = $cursorId;

        $this->renewLock($touch);
        $items = $this->b24->listChanged(
            $type,
            $effectiveSince,
            $this->mapper->b24SelectFields($type),
            $limit,
            $afterId
        );
        $this->renewLock($touch);

        $maxDate = $cursorDate;
        $maxId = $cursorId;
        $count = 0;

        foreach ($items as $item) {
            $this->renewLock($touch);
            $id = $item['ID'] ?? $item['id'] ?? null;

            if ($id === null || $id === '') {
                continue;
            }

            $id = (string) $id;
            $date = isset($item['DATE_MODIFY']) ? (string) $item['DATE_MODIFY'] : $cursorDate;

            // Если окно перекрытия шире курсора, пропускаем уже обработанное.
            if ($cursorId !== null && $cursorId !== ''
                && CompositeCursor::compare($date, $id, $cursorDate, $cursorId) <= 0
            ) {
                continue;
            }

            $dedupeKey = 'pull:b24:' . $type . ':' . $id . ':' . hash(
                'sha256',
                json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: ''
            );

            $this->jobs->pushUnique(
                'b24.entity.sync',
                [
                    'entity_type' => $type,
                    'entity_id' => $id,
                    'action' => 'pull',
                    'correlation_id' => Uuid::v4(),
                ],
                $dedupeKey
            );

            if (CompositeCursor::compare($date, $id, $maxDate, $maxId) > 0) {
                $maxDate = $date;
                $maxId = $id;
            }

            $count++;
        }

        if ($count > 0) {
            $this->cursors->set($cursorName, CompositeCursor::encode($maxDate, $maxId));
        }

        return $count;
    }

    public function pullLastochka(string $type, ?string $cursor = null, ?int $limit = null): int
    {
        try {
            return $this->withEntityLock(
                'pull:lastochka:' . $type,
                fn (callable $touch): int => $this->doPullLastochka($type, $cursor, $limit, $touch)
            );
        } catch (SyncException $e) {
            if ($this->isLockBusy($e)) {
                $this->logger->warning('Pull уже выполняется другим процессом', ['entity_type' => $type, 'source' => 'lastochka']);

                return 0;
            }

            throw $e;
        }
    }

    private function doPullLastochka(string $type, ?string $cursor = null, ?int $limit = null, ?callable $touch = null): int
    {
        $this->renewLock($touch);

        if (!$this->enabled($type) || !$this->allowed($type, 'lastochka')) {
            return 0;
        }

        $cursorName = 'lastochka:' . $type;
        $cursor ??= $this->cursors->get($cursorName);
        $limit ??= (int) $this->config->get('sync.batch_size', 100);

        $resource = $this->mapper->resource($type, 'lastochka');
        $this->renewLock($touch);
        $result = $this->lastochka->changes($resource, $cursor, $limit);
        $this->renewLock($touch);
        $count = 0;
        $maxUpdatedAt = $cursor;

        foreach ($result['items'] as $item) {
            $this->renewLock($touch);
            $id = $item['id'] ?? null;

            if ($id === null || $id === '') {
                continue;
            }

            $updatedAt = isset($item['updated_at']) ? (string) $item['updated_at'] : '';
            $version = isset($item['version']) && is_numeric($item['version']) ? (string) $item['version'] : '';
            $dedupeKey = 'pull:lastochka:' . $type . ':' . (string) $id . ':' . $updatedAt . ':' . $version;

            $this->jobs->pushUnique(
                'lastochka.entity.sync',
                [
                    'entity_type' => $type,
                    'entity_id' => (string) $id,
                    'action' => 'pull',
                    'event_at' => $updatedAt !== '' ? $updatedAt : null,
                    'correlation_id' => Uuid::v4(),
                ],
                $dedupeKey
            );

            $maxUpdatedAt = DateWindow::max($maxUpdatedAt, $updatedAt !== '' ? $updatedAt : null) ?? $maxUpdatedAt;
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
    private function ensureLinkedEntities(
        string $type,
        array $canonical,
        string $source,
        string $correlationId,
        ?callable $touch = null
    ): array {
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

        if ($link === null || empty($canonical[$link['field']])) {
            return $canonical;
        }

        if (!empty($canonical[$link['target']])) {
            return $canonical;
        }

        $strict = (bool) $this->config->get('sync.require_linked_company', true);
        $failure = null;

        try {
            $this->renewLock($touch);

            if ($source === 'b24') {
                $this->syncFromB24(EntityType::COUNTERPARTY, (string) $canonical[$link['field']], $correlationId);
            } else {
                $this->syncFromLastochka(EntityType::COUNTERPARTY, (string) $canonical[$link['field']], $correlationId);
            }

            $this->renewLock($touch);
        } catch (LockLostException $e) {
            // Потеря родительской блокировки — не «второстепенная» ошибка
            // связанной сущности: продолжать мутации нельзя.
            throw $e;
        } catch (\Throwable $e) {
            $failure = $e;

            $this->logger->warning('Не удалось предварительно синхронизировать связанную компанию', [
                'entity_type' => $type,
                'source' => $source,
                'company_ref' => $canonical[$link['field']],
                'error' => $e->getMessage(),
            ]);

            if (!$strict) {
                return $canonical;
            }
        }

        $canonical = $this->enrichLinks($type, $canonical, $source);

        if (!empty($canonical[$link['target']])) {
            return $canonical;
        }

        if ($strict) {
            throw new LinkedCompanyMissingException(
                sprintf(
                    'Связанная компания не найдена для %s (%s=%s); создание отложено',
                    $type,
                    $link['field'],
                    (string) $canonical[$link['field']]
                ),
                0,
                $failure
            );
        }

        return $canonical;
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
    private function findInLastochka(string $type, array $canonical, ?callable $touch = null): ?array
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
                $this->renewLock($touch);
                $result = $this->lastochka->list($resource, $query + ['limit' => 5]);
                $this->renewLock($touch);
            } catch (LockLostException $e) {
                throw $e;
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
    private function findInB24(string $type, array $canonical, ?callable $touch = null): ?array
    {
        if (!empty($canonical['b24Id'])) {
            $this->renewLock($touch);
            $found = $this->b24->fetch($type, (string) $canonical['b24Id']);
            $this->renewLock($touch);

            if ($found !== null) {
                return $found;
            }
        }

        $match = $this->mapper->matchConfig($type);
        $fields = is_array($match['b24'] ?? null) ? $match['b24'] : [];
        $criteria = [];

        // Стабильный маркер «эта сущность создана из Ласточки» позволяет
        // найти её после потерянного ответа на CREATE.
        if (!empty($canonical['lastochkaId'])) {
            $marker = match ($type) {
                EntityType::SHIPMENT => 'UF_CRM_LASTOCHKA_SHIPMENT_ID',
                EntityType::COUNTERPARTY, EntityType::CONTACT => 'UF_CRM_LASTOCHKA_ID',
                EntityType::PAYMENT => 'UF_CRM_LASTOCHKA_PAYMENT_ID',
                default => null,
            };

            if ($marker !== null) {
                $criteria[$marker] = (string) $canonical['lastochkaId'];
            }
        }

        if ($type === EntityType::SHIPMENT && !empty($canonical['shipmentId'])) {
            $criteria['UF_CRM_SHIPMENT_ID'] = (string) $canonical['shipmentId'];
        }

        foreach ($fields as $field) {
            $canonicalField = $this->mapper->canonicalFieldFor($type, 'b24', (string) $field);

            if ($canonicalField !== null && !empty($canonical[$canonicalField])) {
                $criteria[(string) $field] = (string) $canonical[$canonicalField];
            }
        }

        if ($criteria === []) {
            return null;
        }

        $this->renewLock($touch);
        $found = $this->b24->findByFields($type, $criteria);
        $this->renewLock($touch);

        if ($found !== null) {
            return $found;
        }

        // Если API не умеет AND по всем полям или часть полей пустая,
        // пробуем стабильные маркеры по отдельности.
        foreach ($criteria as $field => $value) {
            $this->renewLock($touch);
            $found = $this->b24->findByFields($type, [$field => $value]);
            $this->renewLock($touch);

            if ($found !== null) {
                return $found;
            }
        }

        return null;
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

    private function eventTimestamp(?string $value): ?\DateTimeImmutable
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        try {
            return new \DateTimeImmutable($value);
        } catch (\Throwable) {
            return null;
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

    /**
     * @param list<array{field: string, incoming: mixed, existing: mixed, winner: string, reason: string}> $conflicts
     */
    private function logConflicts(
        string $correlationId,
        string $type,
        ?string $b24Id,
        ?string $lastochkaId,
        array $conflicts,
        string $source
    ): void {
        if ($conflicts === []) {
            return;
        }

        foreach ($conflicts as $conflict) {
            $this->logger->info('Конфликт поля при синхронизации', [
                'entity_type' => $type,
                'b24_id' => $b24Id,
                'lastochka_id' => $lastochkaId,
                'field' => $conflict['field'],
                'winner' => $conflict['winner'],
                'reason' => $conflict['reason'],
            ]);

            $this->conflictLog?->add(
                $correlationId,
                $type,
                $b24Id,
                $lastochkaId,
                $conflict['field'],
                $conflict['incoming'],
                $conflict['existing'],
                $conflict['winner'],
                $conflict['reason'],
                $source
            );
        }
    }

    private function isLockBusy(SyncException $e): bool
    {
        return str_contains($e->getMessage(), 'уже синхронизируется');
    }

    private function idempotencyKey(string $direction, string $type, string $id, string $hash): string
    {
        return hash('sha256', implode(':', [$direction, $type, $id, $hash]));
    }

    /**
     * Сохранение ответа идемпотентности не должно «валидить» уже успешную
     * внешнюю операцию. Если запись не удалась, повторная обработка всё
     * равно восстановит связь через карту ID / reconciliation.
     *
     * @param array<string, mixed> $response
     */
    private function safeIdempotencyPut(string $key, array $response): void
    {
        try {
            $this->idempotency->put($key, $response);
        } catch (\Throwable $e) {
            $this->logger->warning('Не удалось сохранить ответ идемпотентности', [
                'error' => $e->getMessage(),
            ]);
        }
    }
}
