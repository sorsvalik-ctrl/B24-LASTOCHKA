<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Support;

class HttpException extends \RuntimeException
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        string $message,
        public readonly int $status = 0,
        public readonly string $body = '',
        public readonly array $headers = [],
        ?\Throwable $previous = null,
        public readonly bool $ambiguous = false
    ) {
        parent::__construct($message, $status, $previous);
    }

    public function isAmbiguous(): bool
    {
        return $this->ambiguous;
    }

    public function isClientError(): bool
    {
        return $this->status >= 400 && $this->status < 500;
    }

    public function isRetryable(): bool
    {
        return $this->status === 0 || $this->status === 408 || $this->status === 425
            || $this->status === 429 || $this->status >= 500;
    }
}
