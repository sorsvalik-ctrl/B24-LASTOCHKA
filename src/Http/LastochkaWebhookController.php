<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Http;

use Firmova\LastochkaB24\Lastochka\EventNormalizer;
use Firmova\LastochkaB24\Lastochka\WebhookVerificationException;
use Firmova\LastochkaB24\Lastochka\WebhookVerifier;
use Firmova\LastochkaB24\Storage\Repository\EventRepository;
use Firmova\LastochkaB24\Sync\SyncEngine;
use Firmova\LastochkaB24\Support\Logger;
use Firmova\LastochkaB24\Support\RequestBody;
use Firmova\LastochkaB24\Support\RequestBodyTooLargeException;

final class LastochkaWebhookController
{
    public function __construct(
        private readonly WebhookVerifier $verifier,
        private readonly EventNormalizer $normalizer,
        private readonly EventRepository $events,
        private readonly SyncEngine $engine,
        private readonly Logger $logger,
        private readonly bool $payloadMode = true,
        private readonly int $maxBodyBytes = 1048576,
        private readonly array $allowedIps = [],
        private readonly array $allowedContentTypes = ['application/json'],
        private readonly bool $requireEventId = false
    ) {
    }

    public function handle(): void
    {
        if (!$this->isIpAllowed()) {
            $this->logger->warning('Отклонён вебхук «Ласточки»: IP не в allowlist', [
                'ip' => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
            ]);
            JsonResponse::send(403, ['status' => 'forbidden', 'reason' => 'ip_not_allowed']);

            return;
        }

        if (!$this->isContentTypeAllowed()) {
            $this->logger->warning('Отклонён вебхук «Ласточки»: недопустимый Content-Type');
            JsonResponse::send(415, ['status' => 'unsupported_media_type']);

            return;
        }

        try {
            $raw = RequestBody::read($this->maxBodyBytes);
        } catch (RequestBodyTooLargeException $e) {
            $this->logger->warning('Отклонён вебхук «Ласточки»: тело слишком большое', ['error' => $e->getMessage()]);
            JsonResponse::send(413, ['status' => 'payload_too_large']);

            return;
        }

        try {
            $this->verifier->verify($this->headers(), $raw);
        } catch (WebhookVerificationException $e) {
            $this->logger->warning('Отклонён вебхук «Ласточки»', ['reason' => $e->getMessage()]);
            JsonResponse::send(403, ['status' => 'forbidden', 'reason' => $e->getMessage()]);

            return;
        }

        $payload = json_decode($raw, true);

        if (!is_array($payload)) {
            JsonResponse::send(400, ['status' => 'bad_request', 'reason' => 'invalid_json']);

            return;
        }

        $validationError = $this->normalizer->validateEnvelope($payload);

        if ($validationError !== null) {
            $this->logger->warning('Отклонён вебхук «Ласточки»: некорректный конверт события', [
                'reason' => $validationError,
            ]);
            JsonResponse::send(400, ['status' => 'bad_request', 'reason' => $validationError]);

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

        if ($this->requireEventId && ($event['event_id'] === null || $event['event_id'] === '')) {
            JsonResponse::send(400, ['status' => 'bad_request', 'reason' => 'event_id_required']);

            return;
        }

        $eventKey = $this->eventKey($event, $payload);

        $entityPayload = $this->payloadMode ? $this->extractEntityPayload($payload) : null;

        if ($entityPayload !== null) {
            $job = $this->engine->planLastochkaPayload([
                'entity_type' => $event['entity_type'],
                'entity_id' => $event['entity_id'],
                'action' => $event['action'],
                'version' => $event['version'],
                'event_at' => $event['occurred_at'],
                'payload' => $entityPayload,
            ]);
        } else {
            $job = $this->engine->planLastochkaEvent([
                'entity_type' => $event['entity_type'],
                'entity_id' => $event['entity_id'],
                'action' => $event['action'],
                'version' => $event['version'],
                'event_at' => $event['occurred_at'],
            ]);
        }

        $accepted = $this->events->accept(
            'lastochka',
            $eventKey,
            $event['event'],
            $event['entity_type'],
            $event['entity_id'],
            $payload,
            $job
        );

        JsonResponse::send(200, [
            'status' => $accepted['status'],
            'entity_type' => $event['entity_type'],
            'entity_id' => $event['entity_id'],
            'action' => $event['action'],
            'mode' => $entityPayload !== null ? 'payload' : 'id',
        ]);
    }

    public function isContentTypeAllowed(): bool
    {
        $contentType = strtolower(trim((string) ($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '')));

        if ($contentType === '') {
            return true;
        }

        $base = trim(explode(';', $contentType, 2)[0]);

        return in_array($base, $this->allowedContentTypes, true);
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
     * Ключ дедупликации. Предпочитаем стабильный ID события, затем версию,
     * и только в крайнем случае — хеш тела. Время события ненадёжно:
     * при повторе доставки оно может измениться.
     *
     * @param array{event: string, entity_type: string, action: string, entity_id: ?string, occurred_at: string, event_id: ?string, version: ?int} $event
     * @param array<string, mixed> $payload
     */
    private function eventKey(array $event, array $payload): string
    {
        if ($event['event_id'] !== null && $event['event_id'] !== '') {
            return 'lastochka:event:' . $event['event_id'];
        }

        if ($event['version'] !== null) {
            return implode(':', [
                'lastochka',
                'version',
                $event['entity_type'],
                (string) $event['entity_id'],
                (string) $event['version'],
            ]);
        }

        // Время доставки может меняться при повторе, поэтому в хеш его не берём.
        unset($payload['timestamp'], $payload['ts'], $payload['occurred_at'], $payload['event_id'], $payload['eventId']);

        return 'lastochka:payload:' . hash(
            'sha256',
            json_encode($this->canonicalize($payload), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: ''
        );
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private function canonicalize(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        if (!array_is_list($value)) {
            ksort($value);
        }

        foreach ($value as $key => $item) {
            $value[$key] = $this->canonicalize($item);
        }

        return $value;
    }

    /**
     * Пытается найти полный объект в типовых обёртках события.
     * Если его нет — вернёт null, и сработает fallback через GET API.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|null
     */
    private function extractEntityPayload(array $payload): ?array
    {
        $contractEnvelope = array_key_exists('entity_type', $payload);

        foreach (['data', 'payload', 'object', 'record', 'item'] as $key) {
            $candidate = $payload[$key] ?? null;

            if (!is_array($candidate) || array_is_list($candidate)) {
                continue;
            }

            // В согласованном контракте data — полный снимок, даже если
            // необязательных полей нет. Для deleted достаточно id.
            if ($contractEnvelope && isset($candidate['id'])) {
                return $candidate;
            }

            if (count($candidate) > 1) {
                return $candidate;
            }
        }

        // Иногда объект лежит прямо в корне события.
        if (
            isset($payload['id'])
            && (
                isset($payload['number'])
                || isset($payload['shipment_id'])
                || isset($payload['client_id'])
                || isset($payload['name'])
                || isset($payload['last_name'])
            )
        ) {
            return $payload;
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    private function headers(): array
    {
        if (function_exists('getallheaders')) {
            $headers = getallheaders();

            if (is_array($headers)) {
                return array_map('strval', $headers);
            }
        }

        $headers = [];

        foreach ($_SERVER as $key => $value) {
            if (!is_string($value) || !str_starts_with($key, 'HTTP_')) {
                continue;
            }

            $name = str_replace('_', '-', substr($key, 5));
            $headers[$name] = $value;
        }

        return $headers;
    }
}
