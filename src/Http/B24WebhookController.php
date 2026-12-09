<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Http;

use Firmova\LastochkaB24\Bitrix24\EventNormalizer;
use Firmova\LastochkaB24\Bitrix24\WebhookVerificationException;
use Firmova\LastochkaB24\Bitrix24\WebhookVerifier;
use Firmova\LastochkaB24\Storage\Repository\EventRepository;
use Firmova\LastochkaB24\Sync\SyncEngine;
use Firmova\LastochkaB24\Support\Logger;
use Firmova\LastochkaB24\Support\RequestBody;
use Firmova\LastochkaB24\Support\RequestBodyTooLargeException;

final class B24WebhookController
{
    public function __construct(
        private readonly WebhookVerifier $verifier,
        private readonly EventNormalizer $normalizer,
        private readonly EventRepository $events,
        private readonly SyncEngine $engine,
        private readonly Logger $logger,
        private readonly int $maxBodyBytes = 1048576,
        private readonly array $allowedIps = []
    ) {
    }

    public function handle(): void
    {
        if (!$this->isIpAllowed()) {
            $this->logger->warning('Отклонён вебхук Битрикс24: IP не в allowlist', [
                'ip' => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
            ]);
            JsonResponse::send(403, ['status' => 'forbidden', 'reason' => 'ip_not_allowed']);

            return;
        }

        try {
            $raw = RequestBody::read($this->maxBodyBytes);
        } catch (RequestBodyTooLargeException $e) {
            $this->logger->warning('Отклонён вебхук Битрикс24: тело слишком большое', ['error' => $e->getMessage()]);
            JsonResponse::send(413, ['status' => 'payload_too_large']);

            return;
        }

        $payload = $this->parse($raw);

        try {
            $this->verifier->verify($payload);
        } catch (WebhookVerificationException $e) {
            $this->logger->warning('Отклонён вебхук Битрикс24', ['reason' => $e->getMessage()]);
            JsonResponse::send(403, ['status' => 'forbidden', 'reason' => $e->getMessage()]);

            return;
        }

        $event = $this->normalizer->normalize($payload);

        if ($event === null) {
            JsonResponse::send(200, ['status' => 'ignored', 'reason' => 'unknown_event']);

            return;
        }

        if ($event['entity_id'] === null || $event['entity_id'] === '') {
            JsonResponse::send(200, ['status' => 'ignored', 'reason' => 'no_entity_id']);

            return;
        }

        $ts = $payload['ts'] ?? null;
        $eventKey = implode(':', [
            'b24',
            $event['event'],
            $event['entity_type'],
            $event['entity_id'],
            is_scalar($ts) ? (string) $ts : hash('sha256', $raw),
        ]);

        $eventId = $this->events->store(
            'b24',
            $eventKey,
            $event['event'],
            $event['entity_type'],
            $event['entity_id'],
            $payload
        );

        if ($eventId === null) {
            JsonResponse::send(200, ['status' => 'duplicate']);

            return;
        }

        $enqueued = $this->engine->enqueueB24Event([
            'entity_type' => $event['entity_type'],
            'entity_id' => $event['entity_id'],
            'action' => $event['action'],
        ]);

        if ($enqueued) {
            $this->events->markProcessed($eventId);
        } else {
            $this->events->markSkipped($eventId, 'direction_off');
        }

        JsonResponse::send(200, [
            'status' => $enqueued ? 'accepted' : 'ignored',
            'entity_type' => $event['entity_type'],
            'entity_id' => $event['entity_id'],
            'action' => $event['action'],
        ]);
    }

    private function isIpAllowed(): bool
    {
        if ($this->allowedIps === []) {
            return true;
        }

        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');

        return $ip !== '' && in_array($ip, $this->allowedIps, true);
    }

    /**
     * @return array<string, mixed>
     */
    private function parse(string $raw): array
    {
        $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? ''));

        if (str_contains($contentType, 'application/json')) {
            $decoded = json_decode($raw, true);

            return is_array($decoded) ? $decoded : [];
        }

        if ($raw !== '') {
            $parsed = [];
            parse_str($raw, $parsed);

            if ($parsed !== []) {
                return $parsed;
            }
        }

        return $_POST;
    }
}
