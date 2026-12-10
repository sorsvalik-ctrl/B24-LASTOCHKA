<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Bitrix24;

use Firmova\LastochkaB24\Support\HttpClient;
use Firmova\LastochkaB24\Support\HttpException;
use Firmova\LastochkaB24\Support\HttpResponse;
use Firmova\LastochkaB24\Support\Logger;
use Firmova\LastochkaB24\Support\RateLimiter;
use Firmova\LastochkaB24\Support\RateLimitTimeoutException;
use Firmova\LastochkaB24\Support\RetryBudget;

/**
 * Клиент REST API Битрикс24 через входящий вебхук.
 *
 * Облачный Битрикс24 ограничивает частоту запросов (ориентир — 2 запроса/сек
 * на пользователя), поэтому между вызовами выдерживается пауза, а массовые
 * операции выполняются через batch.
 *
 * Битрикс24 умеет возвращать лимит как HTTP 429 (обрабатывает HttpClient) и
 * как HTTP 200 с `error: QUERY_LIMIT_EXCEEDED` в теле. Второй случай требует
 * внешнего цикла повторов. Этот цикл имеет собственный жёсткий бюджет:
 * задержка не может выйти за оставшееся время, а вложенный HttpClient
 * получает только остаток бюджета. Поэтому один `call()` ограничен
 * `max_retry_seconds + timeout` (см. RetryBudget::restCallMaxSeconds()).
 */
final class RestClient
{
    private float $lastCallAt = 0.0;

    /** @var callable(float): void */
    private $sleeper;

    /** @var callable(): float */
    private $clock;

    public function __construct(
        private readonly string $baseUrl,
        private readonly HttpClient $http,
        private readonly Logger $logger,
        private readonly float $minIntervalSeconds = 0.55,
        private readonly ?RateLimiter $rateLimiter = null,
        private readonly int $timeoutSeconds = 30,
        private readonly int $maxRetrySeconds = 60,
        private readonly int $maxAttempts = 3,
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
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function call(string $method, array $params = []): array
    {
        $maxAttempts = max(1, $this->maxAttempts);
        $budget = max(1, $this->maxRetrySeconds);
        $deadline = $this->now() + $budget;
        $url = rtrim($this->baseUrl, '/') . '/' . ltrim($method, '/') . '.json';
        $lastError = null;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            if ($attempt > 1 && $this->now() >= $deadline) {
                break;
            }

            try {
                // Ожидание limiter ограничено тем же абсолютным deadline.
                $this->throttle($deadline);

                // После ожидания повторно проверяем бюджет: limiter мог
                // вернуться ровно на дедлайне. Запрос в этом случае не шлём.
                if ($this->now() >= $deadline) {
                    throw new RateLimitTimeoutException(
                        'Общий retry budget исчерпан во время ожидания rate limiter'
                    );
                }

                $remaining = max(1, (int) ceil($deadline - $this->now()));

                $response = $this->http->request('POST', $url, [
                    'json' => $params === [] ? new \stdClass() : $params,
                    'timeout' => max(1, $this->timeoutSeconds),
                    // REST Битрикс24 всегда POST, поэтому тип операции
                    // определяется именем метода, а не HTTP-глаголом.
                    'retry_mode' => $this->isReadOnlyMethod($method) ? 'safe' : 'none',
                    // Вложенные повторы не должны выходить за общий бюджет.
                    'max_retry_seconds' => $remaining,
                ]);
            } catch (RateLimitTimeoutException $e) {
                // Не маскируем под сетевую ошибку: HTTP-запрос не отправлялся.
                throw new RestException(
                    "Битрикс24: исчерпан бюджет ожидания перед вызовом {$method}",
                    'RETRY_BUDGET_EXHAUSTED',
                    $e->getMessage()
                );
            } catch (HttpException $e) {
                $this->logger->error('Ошибка HTTP при вызове метода Битрикс24', [
                    'method' => $method,
                    'status' => $e->status,
                    'body' => mb_substr(\Firmova\LastochkaB24\Support\PiiMasker::maskString($e->body), 0, 500),
                ]);

                throw new RestException(
                    "HTTP-ошибка при вызове {$method}: {$e->getMessage()}",
                    'HTTP_ERROR',
                    $e->body,
                    $e->status,
                    $e->isAmbiguous()
                );
            }

            $data = $response->json();

            if ($data === null) {
                throw new RestException("Битрикс24 вернул не-JSON ответ на метод {$method}", 'BAD_RESPONSE');
            }

            if (isset($data['error'])) {
                $error = (string) $data['error'];
                $description = (string) ($data['error_description'] ?? '');
                $lastError = new RestException(
                    "Битрикс24: {$error}" . ($description !== '' ? " — {$description}" : ''),
                    $error,
                    $description,
                    $response->status
                );

                if ($this->isRateLimitError($error) && $attempt < $maxAttempts) {
                    $delay = $this->rateLimitDelay($response, $attempt);
                    $remaining = $deadline - $this->now();

                    // Длинный Retry-After не должен «съедать» бюджет и
                    // удерживать entity lock дольше согласованного TTL.
                    if ($remaining <= 0 || $delay >= $remaining) {
                        throw $lastError;
                    }

                    $this->logger->warning('Битрикс24: превышен лимит запросов, пауза', [
                        'method' => $method,
                        'error' => $error,
                        'attempt' => $attempt,
                        'delay' => $delay,
                    ]);

                    $this->sleep($delay);

                    continue;
                }

                $this->logger->warning('Битрикс24 вернул ошибку', [
                    'method' => $method,
                    'error' => $error,
                    'description' => $description,
                ]);

                throw $lastError;
            }

            return $data;
        }

        throw $lastError ?? new RestException(
            "Битрикс24: превышен лимит запросов на метод {$method}",
            'QUERY_LIMIT_EXCEEDED'
        );
    }

    /**
     * @param array<string, mixed> $params
     */
    public function result(string $method, array $params = []): mixed
    {
        $response = $this->call($method, $params);

        return $response['result'] ?? null;
    }

    /**
     * Пакетный вызов. Ключи команд — произвольные строки.
     *
     * @param array<string, array{method: string, params?: array<string, mixed>}> $commands
     * @return array<string, array{result?: mixed, error?: array<string, mixed>}>
     */
    public function batch(array $commands): array
    {
        $cmd = [];

        foreach ($commands as $key => $command) {
            $query = http_build_query($command['params'] ?? [], '', '&', PHP_QUERY_RFC3986);
            $cmd[$key] = $command['method'] . ($query !== '' ? '?' . $query : '');
        }

        $response = $this->call('batch', [
            'halt' => 0,
            'cmd' => $cmd,
        ]);

        $payload = $response['result'] ?? [];
        $results = is_array($payload['result'] ?? null) ? $payload['result'] : [];
        $errors = is_array($payload['result_error'] ?? null) ? $payload['result_error'] : [];

        $out = [];

        foreach ($commands as $key => $_) {
            if (array_key_exists($key, $results)) {
                $out[$key] = ['result' => $results[$key]];
            } elseif (array_key_exists($key, $errors)) {
                $out[$key] = ['error' => is_array($errors[$key]) ? $errors[$key] : ['error' => (string) $errors[$key]]];
            } else {
                $out[$key] = ['error' => ['error' => 'EMPTY_BATCH_RESULT']];
            }
        }

        return $out;
    }

    /**
     * Постранично забирает список.
     *
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function listAll(string $method, array $params = [], int $maxPages = 200): array
    {
        $all = [];
        $start = 0;

        for ($page = 0; $page < $maxPages; $page++) {
            $response = $this->call($method, array_merge($params, ['start' => $start]));
            $items = $response['result'] ?? [];

            if (!is_array($items)) {
                break;
            }

            foreach ($items as $item) {
                if (is_array($item)) {
                    $all[] = $item;
                }
            }

            $next = $response['next'] ?? null;

            if ($next === null || (int) $next <= $start) {
                break;
            }

            $start = (int) $next;
        }

        return $all;
    }

    public function ping(): bool
    {
        try {
            $this->call('profile');

            return true;
        } catch (\Throwable $e) {
            $this->logger->warning('Проверка связи с Битрикс24 не удалась', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Верхняя граница одного вызова с учётом внешних повторов.
     */
    public function maxCallSeconds(): int
    {
        return RetryBudget::restCallMaxSeconds(
            $this->timeoutSeconds,
            $this->maxRetrySeconds,
            $this->maxAttempts,
            (int) round($this->minIntervalSeconds * 1000)
        );
    }

    private function isReadOnlyMethod(string $method): bool
    {
        $method = strtolower($method);

        return $method === 'profile'
            || str_ends_with($method, '.get')
            || str_ends_with($method, '.list')
            || str_ends_with($method, '.fields')
            || str_ends_with($method, '.types');
    }

    private function isRateLimitError(string $error): bool
    {
        $error = strtoupper($error);

        return str_contains($error, 'QUERY_LIMIT')
            || str_contains($error, 'RATE_LIMIT')
            || str_contains($error, 'TOO_MANY');
    }

    private function rateLimitDelay(HttpResponse $response, int $attempt): int
    {
        $retryAfter = $response->header('retry-after');

        if ($retryAfter !== null && trim($retryAfter) !== '') {
            $retryAfter = trim($retryAfter);

            if (ctype_digit($retryAfter)) {
                return min(60, max(1, (int) $retryAfter));
            }

            $timestamp = strtotime($retryAfter);

            if ($timestamp !== false) {
                return min(60, max(1, $timestamp - time()));
            }
        }

        return min(10, max(1, 2 ** ($attempt - 1)));
    }

    private function throttle(?float $deadline = null): void
    {
        if ($this->minIntervalSeconds <= 0) {
            return;
        }

        if ($this->rateLimiter !== null) {
            $this->rateLimiter->acquire(
                'b24',
                (int) round($this->minIntervalSeconds * 1000),
                $deadline
            );

            return;
        }

        $elapsed = $this->now() - $this->lastCallAt;
        $wait = $this->minIntervalSeconds - $elapsed;

        if ($wait > 0) {
            if ($deadline !== null) {
                $remaining = $deadline - $this->now();

                if ($remaining <= 0 || $wait >= $remaining) {
                    throw new RateLimitTimeoutException(
                        'Ожидание throttle не помещается в оставшийся retry budget'
                    );
                }
            }

            $this->sleep($wait);
        }

        $this->lastCallAt = $this->now();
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
}
