<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Support;

/**
 * Ожидание rate limiter не помещается в оставшийся общий retry budget.
 * Это не сетевая ошибка: HTTP-запрос ещё не отправлялся.
 */
final class RateLimitTimeoutException extends \RuntimeException
{
}
