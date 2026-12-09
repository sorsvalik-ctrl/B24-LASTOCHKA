<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Lastochka;

final class ApiException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status = 0,
        public readonly string $errorCode = '',
        public readonly string $body = ''
    ) {
        parent::__construct($message, $status);
    }

    public function isNotFound(): bool
    {
        return $this->status === 404 || $this->errorCode === 'NOT_FOUND';
    }

    public function isRetryable(): bool
    {
        return $this->status === 0 || $this->status === 408 || $this->status === 429 || $this->status >= 500;
    }
}
