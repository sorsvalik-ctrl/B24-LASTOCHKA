<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Bitrix24;

final class RestException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $errorCode = '',
        public readonly string $description = '',
        public readonly int $httpStatus = 0
    ) {
        parent::__construct($message, $httpStatus);
    }

    public function isNotFound(): bool
    {
        return in_array($this->errorCode, ['NOT_FOUND', 'ERROR_NOT_FOUND', 'CRM_ENTITY_NOT_FOUND'], true);
    }

    public function isAccessDenied(): bool
    {
        return in_array($this->errorCode, ['ACCESS_DENIED', 'INVALID_CREDENTIALS', 'NO_AUTH_FOUND'], true);
    }
}
