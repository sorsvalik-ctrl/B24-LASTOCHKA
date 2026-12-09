<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Support;

/**
 * HTTP-клиент на cURL с повторами, уважением Retry-After и опциональной
 * подписью исходящих запросов. Используется и для Битрикс24, и для «Ласточки».
 *
 * Политика повторов зависит от операции:
 *  - GET/HEAD/OPTIONS можно повторять всегда;
 *  - PUT/DELETE идемпотентны по HTTP;
 *  - POST/PATCH повторяются только при подтверждённой поддержке
 *    Idempotency-Key или если вызывающий код явно разрешил это.
 *
 * Бюджет повторов (`max_retry_seconds`) — это жёсткий дедлайн, а не
 * «номинальное» значение. Задержка перед повтором не может выйти за
 * оставшийся бюджет: если Retry-After больше бюджета, повтор не выполняется,
 * а вызывающий код получает последнюю ошибку. Поэтому фактическая верхняя
 * граница одного запроса — `timeout + max_retry_seconds`
 * (см. RetryBudget::httpMaxSeconds()).
 */
final class HttpClient
{
    /** @var callable(float): void */
    private $sleeper;

    /** @var callable(): float */
    private $clock;

    public function __construct(
        private readonly Logger $logger,
        private readonly int $defaultTimeout = 20,
        private readonly int $defaultRetries = 3,
        private readonly int $defaultConnectTimeout = 10,
        private readonly int $defaultMaxRetrySeconds = 60,
        private readonly int $defaultMaxRetryAfterSeconds = 60,
        ?callable $sleeper = null,
        ?callable $clock = null
    ) {
        $this->sleeper = $sleeper ?? static function (float $seconds): void {
            if ($seconds > 0) {
                usleep((int) round($seconds * 1_000_000));
            }
        };
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    /**
     * @param array{
     *   headers?: array<string, string>,
     *   json?: mixed,
     *   body?: string,
     *   query?: array<string, scalar|null>,
     *   timeout?: int,
     *   connect_timeout?: int,
     *   retries?: int,
     *   retry_mode?: 'auto'|'safe'|'idempotent'|'none',
     *   idempotency_supported?: bool,
     *   retry_rate_limited_mutations?: bool,
     *   max_retry_seconds?: int,
     *   retry_after_max_seconds?: int,
     *   idempotency_key?: string,
     *   signer?: callable(string, string, string, array<string, string>): array<string, string>,
     *   basic_auth?: array{0: string, 1: string}
     * } $options
     */
    public function request(string $method, string $url, array $options = []): HttpResponse
    {
        $method = strtoupper($method);
        $timeout = max(1, (int) ($options['timeout'] ?? $this->defaultTimeout));
        $connectTimeout = max(0, (int) ($options['connect_timeout'] ?? min($this->defaultConnectTimeout, $timeout)));
        $retries = max(0, (int) ($options['retries'] ?? $this->defaultRetries));
        $maxRetrySeconds = max(1, (int) ($options['max_retry_seconds'] ?? $this->defaultMaxRetrySeconds));
        $maxRetryAfter = max(1, (int) ($options['retry_after_max_seconds'] ?? $this->defaultMaxRetryAfterSeconds));
        $retryMode = (string) ($options['retry_mode'] ?? 'auto');
        $idempotencySupported = (bool) ($options['idempotency_supported'] ?? false);
        $idempotencyKey = isset($options['idempotency_key']) ? (string) $options['idempotency_key'] : '';
        $retryRateLimitedMutations = (bool) ($options['retry_rate_limited_mutations'] ?? false);
        $canRetry = $this->canRetry($method, $retryMode, $idempotencySupported, $idempotencyKey);
        $mutating = in_array($method, ['POST', 'PATCH', 'PUT'], true);

        if (!empty($options['query'])) {
            $query = http_build_query($options['query'], '', '&', PHP_QUERY_RFC3986);
            if ($query !== '') {
                $url .= (str_contains($url, '?') ? '&' : '?') . $query;
            }
        }

        $body = $options['body'] ?? '';
        $headers = [
            'Accept' => 'application/json',
            'User-Agent' => 'Firmova-LastochkaB24/1.0 (+php)',
        ];

        if (array_key_exists('json', $options)) {
            $body = json_encode($options['json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $headers['Content-Type'] = 'application/json';
        }

        if ($idempotencyKey !== '') {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }

        foreach (($options['headers'] ?? []) as $name => $value) {
            $headers[$name] = $value;
        }

        $baseHeaders = $headers;
        $attempt = 0;
        $startedAt = $this->now();
        $deadline = $startedAt + $maxRetrySeconds;
        $lastError = null;

        while (true) {
            // Первая попытка разрешена всегда: нужен хотя бы один ответ.
            // Повтор не начинается после дедлайна.
            if ($attempt > 0 && $this->now() >= $deadline) {
                throw $lastError ?? new HttpException('Бюджет повторов HTTP исчерпан');
            }

            $attempt++;
            $attemptHeaders = $baseHeaders;

            if (!empty($options['signer'])) {
                /** @var array<string, string> $attemptHeaders */
                $attemptHeaders = ($options['signer'])($method, $url, $body, $attemptHeaders);
            }

            [$status, $responseHeaders, $responseBody, $curlError, $curlErrno] = $this->send(
                $method,
                $url,
                $body,
                $attemptHeaders,
                $timeout,
                $connectTimeout,
                $options['basic_auth'] ?? null
            );

            if ($curlError !== null) {
                $ambiguous = $mutating && $this->isAmbiguousCurlError($curlErrno);
                $lastError = new HttpException(
                    "cURL: {$curlError}",
                    0,
                    '',
                    [],
                    null,
                    $ambiguous
                );

                $this->logger->warning('HTTP-запрос завершился ошибкой cURL', [
                    'method' => $method,
                    'url' => $url,
                    'attempt' => $attempt,
                    'error' => $curlError,
                    'ambiguous' => $ambiguous,
                ]);

                if (!$canRetry || $attempt > $retries) {
                    throw $lastError;
                }

                $this->sleepWithinBudget($this->backoffSeconds($attempt), $deadline, $lastError);

                continue;
            }

            $response = new HttpResponse($status, $responseHeaders, $responseBody);

            if ($response->isSuccess()) {
                return $response;
            }

            $ambiguous = $mutating && ($status >= 500 || $status === 408);
            $lastError = new HttpException(
                "HTTP {$status} при запросе {$method} {$url}",
                $status,
                $responseBody,
                $responseHeaders,
                null,
                $ambiguous
            );

            // 429/425 обычно означают, что сервер не выполнил операцию, но
            // это не универсальная гарантия для конкретного API. Мутацию
            // (POST/PATCH) повторяем только при подтверждённой идемпотентности
            // или явном разрешении вызывающего кода.
            $retryAllowed = $canRetry;

            if (!$retryAllowed
                && ($status === 429 || $status === 425)
                && $retryMode !== 'none'
            ) {
                $retryAllowed = $this->canRetryRateLimitedMutation(
                    $method,
                    $idempotencySupported,
                    $idempotencyKey,
                    $retryRateLimitedMutations
                );
            }

            if (!$lastError->isRetryable() || !$retryAllowed || $attempt > $retries) {
                throw $lastError;
            }

            $delay = $this->retryDelay($response, $attempt, $maxRetryAfter);

            $this->logger->warning('Повтор HTTP-запроса после ошибки', [
                'method' => $method,
                'url' => $url,
                'status' => $status,
                'attempt' => $attempt,
                'delay' => $delay,
            ]);

            $this->sleepWithinBudget($delay, $deadline, $lastError);
        }
    }

    /**
     * Верхняя граница одного запроса с учётом повторов. Дублирует формулу
     * RetryBudget::httpMaxSeconds(), чтобы вызывающий код мог рассчитать
     * TTL, не зная деталей реализации.
     */
    public function maxRequestSeconds(int $timeoutSeconds, int $maxRetrySeconds): int
    {
        return RetryBudget::httpMaxSeconds($timeoutSeconds, $maxRetrySeconds);
    }

    private function canRetry(string $method, string $retryMode, bool $idempotencySupported, string $idempotencyKey): bool
    {
        $safe = in_array($method, ['GET', 'HEAD', 'OPTIONS'], true);
        $idempotent = $safe || in_array($method, ['PUT', 'DELETE'], true);

        return match ($retryMode) {
            'none' => false,
            'safe' => $safe,
            'idempotent' => $idempotent,
            default => $idempotent
                || (in_array($method, ['POST', 'PATCH'], true)
                    && $idempotencySupported
                    && $idempotencyKey !== ''),
        };
    }

    /**
     * Повтор мутации после 429/425. Без Idempotency-Key (или явной гарантии
     * API) нельзя утверждать, что операция не была выполнена.
     */
    private function canRetryRateLimitedMutation(
        string $method,
        bool $idempotencySupported,
        string $idempotencyKey,
        bool $explicitlyAllowed
    ): bool {
        if (!in_array($method, ['POST', 'PATCH'], true)) {
            return false;
        }

        return $explicitlyAllowed || ($idempotencySupported && $idempotencyKey !== '');
    }

    private function isAmbiguousCurlError(int $errno): bool
    {
        // Таймаут, пустой ответ, обрыв при отправке/получении: запрос мог
        // быть доставлен и выполнен.
        return in_array($errno, [
            28, // CURLE_OPERATION_TIMEDOUT
            52, // CURLE_GOT_NOTHING
            55, // CURLE_SEND_ERROR
            56, // CURLE_RECV_ERROR
        ], true);
    }

    /**
     * Спит только внутри бюджета. Если задержка (например, длинный
     * Retry-After) не помещается в остаток, повтор не выполняется: лучше
     * вернуть ошибку, чем держать entity lock дольше согласованного TTL.
     */
    private function sleepWithinBudget(float $delay, float $deadline, HttpException $lastError): void
    {
        $remaining = $deadline - $this->now();

        if ($remaining <= 0 || $delay >= $remaining) {
            throw $lastError;
        }

        $this->sleep($delay);
    }

    private function retryDelay(HttpResponse $response, int $attempt, int $maxRetryAfter): float
    {
        $retryAfter = $response->header('retry-after');

        if ($retryAfter !== null && $retryAfter !== '') {
            $retryAfter = trim($retryAfter);

            if (ctype_digit($retryAfter)) {
                return (float) min($maxRetryAfter, max(1, (int) $retryAfter));
            }

            $timestamp = strtotime($retryAfter);

            if ($timestamp !== false) {
                return (float) min($maxRetryAfter, max(1, $timestamp - (int) floor($this->now())));
            }
        }

        return $this->backoffSeconds($attempt);
    }

    /**
     * @param array<string, string> $headers
     * @param array{0: string, 1: string}|null $basicAuth
     * @return array{0: int, 1: array<string, string>, 2: string, 3: string|null, 4: int}
     */
    private function send(
        string $method,
        string $url,
        string $body,
        array $headers,
        int $timeout,
        int $connectTimeout,
        ?array $basicAuth
    ): array {
        $handle = curl_init($url);
        if ($handle === false) {
            return [0, [], '', 'Не удалось инициализировать cURL', 0];
        }

        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }

        $responseHeaders = [];

        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => $connectTimeout,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$responseHeaders): int {
                $length = strlen($line);
                $trimmed = trim($line);
                if ($trimmed === '' || str_starts_with($trimmed, 'HTTP/')) {
                    return $length;
                }

                $pos = strpos($trimmed, ':');
                if ($pos !== false) {
                    $name = strtolower(trim(substr($trimmed, 0, $pos)));
                    $value = trim(substr($trimmed, $pos + 1));
                    $responseHeaders[$name] = $value;
                }

                return $length;
            },
        ]);

        if ($body !== '') {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }

        if ($basicAuth !== null) {
            curl_setopt($handle, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
            curl_setopt($handle, CURLOPT_USERPWD, $basicAuth[0] . ':' . $basicAuth[1]);
        }

        $responseBody = curl_exec($handle);
        $curlError = curl_error($handle);
        $curlErrno = curl_errno($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);

        if ($responseBody === false) {
            return [0, [], '', $curlError !== '' ? $curlError : 'Неизвестная ошибка cURL', $curlErrno];
        }

        return [$status, $responseHeaders, (string) $responseBody, null, 0];
    }

    private function sleep(float $seconds): void
    {
        if ($seconds <= 0) {
            return;
        }

        ($this->sleeper)($seconds);
    }

    private function now(): float
    {
        return ($this->clock)();
    }

    private function backoffSeconds(int $attempt): float
    {
        $base = min(30, 2 ** max(0, $attempt - 1));
        $jitter = random_int(0, 500) / 1000;

        return (float) min(30.5, $base + $jitter);
    }
}
