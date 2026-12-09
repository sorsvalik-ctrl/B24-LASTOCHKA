<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Support;

/**
 * Расчёт фактического (а не номинального) верхнего предела длительности
 * внешних HTTP-вызовов и TTL блокировки сущности.
 *
 * HttpClient тратит бюджет повторов строго: каждая задержка (Retry-After,
 * backoff+jitter) не может выйти за оставшийся `max_retry_seconds`, а новая
 * попытка не начинается после дедлайна. Поэтому фактический максимум одного
 * запроса = `timeout + max_retry_seconds` (connect timeout входит в timeout
 * cURL). RestClient добавляет внешний цикл повторов вокруг HttpClient:
 * его бюджет общий, поэтому максимум = `timeout + max_retry_seconds` плюс
 * межпроцессный throttle перед попытками.
 *
 * TTL блокировки должен перекрывать самый долгий одиночный вызов, а также
 * запас на вложенную синхронизацию связанной сущности. Независимое продление
 * (EntityLockGuard) дополнительно удерживает блокировку на время серии
 * вызовов.
 */
final class RetryBudget
{
    /** Сколько одиночных внешних вызовов закладывается в статический TTL. */
    public const LOCK_TTL_CALLS = 4;

    /** Запас на доставку ответа, обработку, renew и планировщик. */
    public const LOCK_TTL_MARGIN_SECONDS = 30;

    /**
     * Верхняя граница одного запроса HttpClient с учётом повторов.
     * Бюджет проверяется до начала каждой следующей попытки и до сна,
     * поэтому попытка может начаться за мгновение до дедлайна и длиться
     * ещё `timeout` секунд.
     */
    public static function httpMaxSeconds(int $timeoutSeconds, int $maxRetrySeconds): int
    {
        return max(1, $timeoutSeconds) + max(0, $maxRetrySeconds);
    }

    /**
     * Верхняя граница одного вызова RestClient: общий бюджет повторов плюс
     * один timeout и throttle перед каждой из внешних попыток.
     */
    public static function restCallMaxSeconds(
        int $timeoutSeconds,
        int $maxRetrySeconds,
        int $maxAttempts,
        int $minIntervalMs
    ): int {
        $attempts = max(1, $maxAttempts);
        $throttle = (int) ceil(max(0, $minIntervalMs) / 1000) * $attempts;

        return self::httpMaxSeconds($timeoutSeconds, $maxRetrySeconds) + $throttle;
    }

    /**
     * Нижняя граница TTL entity lock для текущей конфигурации.
     */
    public static function lockTtlSeconds(Config $config): int
    {
        $httpTimeout = max(1, (int) $config->get('http.timeout', 20));
        $httpBudget = max(1, (int) $config->get('http.max_retry_seconds', 60));
        $lastochkaTimeout = max(1, (int) $config->get('lastochka.timeout', $httpTimeout));
        $b24Timeout = max(1, (int) $config->get('b24.timeout', $httpTimeout));
        $b24Budget = max($httpBudget, (int) $config->get('b24.max_retry_seconds', $httpBudget));
        $b24MinIntervalMs = max(0, (int) $config->get('b24.min_interval_ms', 550));
        $b24Attempts = max(1, (int) $config->get('b24.max_attempts', 3));

        $b24Call = self::restCallMaxSeconds($b24Timeout, $b24Budget, $b24Attempts, $b24MinIntervalMs);
        $lastochkaCall = self::httpMaxSeconds($lastochkaTimeout, $httpBudget);
        $singleCall = max($b24Call, $lastochkaCall);

        // Серия вызовов и вложенная синхронизация связанной сущности
        // покрываются независимым продлением, но статический минимум должен
        // выдерживать несколько вызовов даже без pcntl.
        $safeMinimum = $singleCall * self::LOCK_TTL_CALLS + self::LOCK_TTL_MARGIN_SECONDS;

        return max(60, (int) $config->get('sync.lock_ttl_seconds', 600), $safeMinimum);
    }
}
