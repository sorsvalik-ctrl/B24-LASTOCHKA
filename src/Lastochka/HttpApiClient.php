<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Lastochka;

use Firmova\LastochkaB24\Support\HttpClient;
use Firmova\LastochkaB24\Support\HttpException;
use Firmova\LastochkaB24\Support\Logger;

/**
 * HTTP-клиент REST API «Ласточки».
 *
 * Клиент намеренно не знает бизнес-полей: он умеет работать с произвольными
 * ресурсами (counterparties, shipments, ...), а соответствие путей и полей
 * задаётся конфигурацией и маппингом. Когда появится официальная спецификация,
 * достаточно поправить config/lastochka.php и маппинг — код синхронизации
 * менять не нужно.
 */
final class HttpApiClient implements ClientInterface
{
    /** @param array<string, mixed> $options */
    public function __construct(
        private readonly string $baseUrl,
        private readonly array $options,
        private readonly HttpClient $http,
        private readonly Logger $logger
    ) {
    }

    public function ping(): bool
    {
        $healthPath = (string) ($this->options['health_path'] ?? '');

        try {
            if ($healthPath !== '') {
                $this->request('GET', $healthPath);

                return true;
            }

            $this->list('counterparty', ['limit' => 1]);

            return true;
        } catch (\Throwable $e) {
            $this->logger->warning('Проверка связи с «Ласточкой» не удалась', ['error' => $e->getMessage()]);

            return false;
        }
    }

    public function list(string $resource, array $query = []): array
    {
        $decoded = $this->request('GET', $this->path($resource), null, $query);

        return [
            'items' => $this->extractList($decoded),
            'next' => $this->extractNext($decoded),
        ];
    }

    public function get(string $resource, string $id): array
    {
        $decoded = $this->request('GET', $this->path($resource), $id);

        return $this->extractEntity($decoded);
    }

    public function create(string $resource, array $data, ?string $idempotencyKey = null): array
    {
        $decoded = $this->request('POST', $this->path($resource), null, [], $data, $idempotencyKey);

        return $this->extractEntity($decoded);
    }

    public function update(string $resource, string $id, array $data, ?string $idempotencyKey = null): array
    {
        $decoded = $this->request('PATCH', $this->path($resource), $id, [], $data, $idempotencyKey);

        return $this->extractEntity($decoded);
    }

    public function delete(string $resource, string $id): void
    {
        $this->request('DELETE', $this->path($resource), $id);
    }

    public function changes(string $resource, ?string $cursor = null, int $limit = 100): array
    {
        $changesPath = (string) ($this->options['changes_path'] ?? '');

        if ($changesPath !== '') {
            $map = $this->options['changes_resource_map'] ?? [];
            $resourceName = is_array($map) && isset($map[$resource])
                ? (string) $map[$resource]
                : (string) ($this->options['resource_aliases'][$resource] ?? $resource);

            $decoded = $this->request('GET', $changesPath, null, [
                'resource' => $resourceName,
                'cursor' => $cursor,
                'limit' => $limit,
            ]);

            return [
                'items' => $this->extractList($decoded),
                'next' => $this->extractNext($decoded) ?? $cursor,
            ];
        }

        // Fallback: API без отдельного журнала изменений — фильтр по updated_since.
        $query = ['limit' => $limit];
        if ($cursor !== null && $cursor !== '') {
            $query['updated_since'] = $cursor;
        }

        return $this->list($resource, $query);
    }

    /**
     * @param array<string, scalar|null> $query
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private function request(
        string $method,
        string $path,
        ?string $id = null,
        array $query = [],
        ?array $body = null,
        ?string $idempotencyKey = null
    ): array {
        $url = $this->buildUrl($path, $id);
        $headers = $this->authHeaders();
        $options = [
            'headers' => $headers,
            'query' => array_filter($query, static fn ($value): bool => $value !== null && $value !== ''),
            'timeout' => (int) ($this->options['timeout'] ?? 20),
            'retries' => (int) ($this->options['retries'] ?? 3),
            // GET — безопасно; DELETE идемпотентен; PATCH/POST повторяем
            // только при подтверждённой поддержке Idempotency-Key.
            'retry_mode' => match ($method) {
                'GET', 'HEAD' => 'safe',
                'DELETE' => 'idempotent',
                default => 'auto',
            },
            'idempotency_supported' => (bool) ($this->options['idempotency_supported'] ?? false),
            // Явная гарантия API, что 429/425 не выполнили мутацию. По
            // умолчанию false: без Idempotency-Key POST/PATCH не повторяем.
            'retry_rate_limited_mutations' => (bool) ($this->options['retry_rate_limited_mutations'] ?? false),
        ];

        if ($body !== null) {
            $options['json'] = $body;
        }

        if ($idempotencyKey !== null && $idempotencyKey !== '') {
            $options['idempotency_key'] = $idempotencyKey;
        }

        $signature = $this->options['signature'] ?? [];
        $secret = is_array($signature) ? (string) ($signature['secret'] ?? '') : '';

        if ($secret !== '') {
            $signatureHeader = (string) ($signature['header'] ?? 'X-Lastochka-Signature');
            $timestampHeader = (string) ($signature['timestamp_header'] ?? 'X-Lastochka-Timestamp');
            $bodyForSignature = $body !== null
                ? json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
                : '';

            $options['signer'] = static function (string $m, string $u, string $b, array $h) use (
                $secret,
                $signatureHeader,
                $timestampHeader
            ): array {
                return Signature::signRequest(
                    $h,
                    $secret,
                    (string) time(),
                    $b,
                    $signatureHeader,
                    $timestampHeader
                );
            };

            // Подпись должна считаться по тому же телу, что уйдёт в запрос.
            if ($body !== null) {
                $options['body'] = $bodyForSignature;
                $options['headers']['Content-Type'] = 'application/json';
                unset($options['json']);
            }
        }

        try {
            $response = $this->http->request($method, $url, $options);
        } catch (HttpException $e) {
            $decoded = json_decode($e->body, true);
            $code = is_array($decoded) ? (string) ($decoded['error'] ?? $decoded['code'] ?? '') : '';

            $this->logger->error('Ошибка HTTP при обращении к «Ласточке»', [
                'method' => $method,
                'url' => $url,
                'status' => $e->status,
                'body' => mb_substr(\Firmova\LastochkaB24\Support\PiiMasker::maskString($e->body), 0, 500),
                'ambiguous' => $e->isAmbiguous(),
            ]);

            throw new ApiException(
                "«Ласточка»: HTTP {$e->status} {$method} {$url}",
                $e->status,
                $code,
                $e->body,
                $e->isAmbiguous()
            );
        }

        $decoded = $response->json();

        if ($decoded === null) {
            if (trim($response->body) === '') {
                return [];
            }

            throw new ApiException('«Ласточка» вернула не-JSON ответ', $response->status, 'BAD_RESPONSE', $response->body);
        }

        if (isset($decoded['error'])) {
            $error = is_array($decoded['error'])
                ? (string) ($decoded['error']['code'] ?? $decoded['error']['message'] ?? 'ERROR')
                : (string) $decoded['error'];

            throw new ApiException(
                "«Ласточка» вернула ошибку: {$error}",
                $response->status,
                $error,
                $response->body
            );
        }

        return $decoded;
    }

    private function buildUrl(string $path, ?string $id): string
    {
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            $url = $path;
        } else {
            $url = rtrim($this->baseUrl, '/') . '/' . ltrim($path, '/');
        }

        if ($id !== null && $id !== '') {
            $url = rtrim($url, '/') . '/' . rawurlencode($id);
        }

        return $url;
    }

    /**
     * @return array<string, string>
     */
    private function authHeaders(): array
    {
        $auth = $this->options['auth'] ?? [];
        if (!is_array($auth)) {
            return [];
        }

        $type = (string) ($auth['type'] ?? 'none');
        $token = (string) ($auth['token'] ?? '');

        return match ($type) {
            'bearer' => $token !== '' ? ['Authorization' => 'Bearer ' . $token] : [],
            'api_key' => $token !== ''
                ? [(string) ($auth['header'] ?? 'X-API-Key') => $token]
                : [],
            'basic' => $token !== ''
                ? ['Authorization' => 'Basic ' . base64_encode(
                    (string) ($auth['username'] ?? '') . ':' . (string) ($auth['password'] ?? '')
                )]
                : [],
            default => [],
        };
    }

    private function path(string $resource): string
    {
        $paths = $this->options['paths'] ?? [];

        if (is_array($paths) && isset($paths[$resource]) && is_string($paths[$resource])) {
            return $paths[$resource];
        }

        return '/' . ltrim($resource, '/');
    }

    /**
     * @param array<string, mixed> $decoded
     * @return array<string, mixed>
     */
    private function extractEntity(array $decoded): array
    {
        if (isset($decoded['data']) && is_array($decoded['data']) && !array_is_list($decoded['data'])) {
            return $decoded['data'];
        }

        if (isset($decoded['item']) && is_array($decoded['item'])) {
            return $decoded['item'];
        }

        if (isset($decoded['result']) && is_array($decoded['result']) && !array_is_list($decoded['result'])) {
            return $decoded['result'];
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $decoded
     * @return list<array<string, mixed>>
     */
    private function extractList(array $decoded): array
    {
        $candidates = [
            $decoded['items'] ?? null,
            $decoded['data'] ?? null,
            $decoded['results'] ?? null,
            $decoded['result'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_array($candidate) && array_is_list($candidate)) {
                return array_values(array_filter($candidate, 'is_array'));
            }
        }

        if (array_is_list($decoded)) {
            return array_values(array_filter($decoded, 'is_array'));
        }

        return [];
    }

    /**
     * @param array<string, mixed> $decoded
     */
    private function extractNext(array $decoded): ?string
    {
        $candidates = [
            $decoded['next'] ?? null,
            $decoded['next_cursor'] ?? null,
            $decoded['cursor'] ?? null,
            $decoded['meta']['next_cursor'] ?? null,
            $decoded['pagination']['next_cursor'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && $candidate !== '') {
                return $candidate;
            }

            if (is_int($candidate)) {
                return (string) $candidate;
            }
        }

        return null;
    }
}
