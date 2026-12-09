<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Support;

/**
 * HTTP-клиент на cURL с повторами, уважением Retry-After и опциональной
 * подписью исходящих запросов. Используется и для Битрикс24, и для «Ласточки».
 */
final class HttpClient
{
    public function __construct(
        private readonly Logger $logger,
        private readonly int $defaultTimeout = 20,
        private readonly int $defaultRetries = 3
    ) {
    }

    /**
     * @param array{
     *   headers?: array<string, string>,
     *   json?: mixed,
     *   body?: string,
     *   query?: array<string, scalar|null>,
     *   timeout?: int,
     *   retries?: int,
     *   idempotency_key?: string,
     *   signer?: callable(string, string, string, array<string, string>): array<string, string>,
     *   basic_auth?: array{0: string, 1: string}
     * } $options
     */
    public function request(string $method, string $url, array $options = []): HttpResponse
    {
        $method = strtoupper($method);
        $timeout = $options['timeout'] ?? $this->defaultTimeout;
        $retries = $options['retries'] ?? $this->defaultRetries;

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

        if (!empty($options['idempotency_key'])) {
            $headers['Idempotency-Key'] = (string) $options['idempotency_key'];
        }

        foreach (($options['headers'] ?? []) as $name => $value) {
            $headers[$name] = $value;
        }

        $baseHeaders = $headers;

        $attempt = 0;
        $lastError = null;

        while ($attempt <= $retries) {
            $attempt++;

            $attemptHeaders = $baseHeaders;

            if (!empty($options['signer'])) {
                /** @var array<string, string> $attemptHeaders */
                $attemptHeaders = ($options['signer'])($method, $url, $body, $attemptHeaders);
            }

            [$status, $responseHeaders, $responseBody, $curlError] = $this->send(
                $method,
                $url,
                $body,
                $attemptHeaders,
                $timeout,
                $options['basic_auth'] ?? null
            );

            if ($curlError !== null) {
                $lastError = new HttpException("cURL: {$curlError}", 0, '', [], null);
                $this->logger->warning('HTTP-запрос завершился ошибкой cURL', [
                    'method' => $method,
                    'url' => $url,
                    'attempt' => $attempt,
                    'error' => $curlError,
                ]);

                if ($attempt > $retries) {
                    throw $lastError;
                }

                $this->sleepBackoff($attempt);

                continue;
            }

            $response = new HttpResponse($status, $responseHeaders, $responseBody);

            if ($response->isSuccess()) {
                return $response;
            }

            $lastError = new HttpException(
                "HTTP {$status} при запросе {$method} {$url}",
                $status,
                $responseBody,
                $responseHeaders
            );

            if (!$lastError->isRetryable() || $attempt > $retries) {
                throw $lastError;
            }

            $retryAfter = $response->header('retry-after');
            $delay = $retryAfter !== null && ctype_digit($retryAfter)
                ? min(60, (int) $retryAfter)
                : $this->backoffSeconds($attempt);

            $this->logger->warning('Повтор HTTP-запроса после ошибки', [
                'method' => $method,
                'url' => $url,
                'status' => $status,
                'attempt' => $attempt,
                'delay' => $delay,
            ]);

            usleep($delay * 1_000_000);
        }

        throw $lastError ?? new HttpException('HTTP-запрос не выполнен');
    }

    /**
     * @param array<string, string> $headers
     * @param array{0: string, 1: string}|null $basicAuth
     * @return array{0: int, 1: array<string, string>, 2: string, 3: string|null}
     */
    private function send(
        string $method,
        string $url,
        string $body,
        array $headers,
        int $timeout,
        ?array $basicAuth
    ): array {
        $handle = curl_init($url);
        if ($handle === false) {
            return [0, [], '', 'Не удалось инициализировать cURL'];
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
            CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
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
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);

        if ($responseBody === false) {
            return [0, [], '', $curlError !== '' ? $curlError : 'Неизвестная ошибка cURL'];
        }

        return [$status, $responseHeaders, (string) $responseBody, null];
    }

    private function sleepBackoff(int $attempt): void
    {
        usleep($this->backoffSeconds($attempt) * 1_000_000);
    }

    private function backoffSeconds(int $attempt): int
    {
        $base = min(30, 2 ** max(0, $attempt - 1));
        $jitter = random_int(0, 500) / 1000;

        return (int) ceil($base + $jitter);
    }
}
