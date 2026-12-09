<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Lastochka;

final class WebhookVerifier
{
    public function __construct(
        private readonly string $secret,
        private readonly string $signatureHeader = 'X-Lastochka-Signature',
        private readonly string $timestampHeader = 'X-Lastochka-Timestamp',
        private readonly int $toleranceSeconds = 300,
        private readonly ?string $previousSecret = null
    ) {
    }

    /**
     * @param array<string, string> $headers
     */
    public function verify(array $headers, string $body): void
    {
        if ($this->secret === '' && ($this->previousSecret === null || $this->previousSecret === '')) {
            throw new WebhookVerificationException('Не задан секрет для проверки подписи событий «Ласточки»');
        }

        $normalized = [];
        foreach ($headers as $name => $value) {
            $normalized[strtolower($name)] = $value;
        }

        $signature = $normalized[strtolower($this->signatureHeader)] ?? '';
        $timestamp = $normalized[strtolower($this->timestampHeader)] ?? '';

        if ($signature === '') {
            throw new WebhookVerificationException('Отсутствует подпись события «Ласточки»');
        }

        if ($timestamp === '') {
            throw new WebhookVerificationException('Отсутствует timestamp события «Ласточки»');
        }

        $valid = $this->secret !== ''
            && Signature::verify($this->secret, $timestamp, $body, $signature, $this->toleranceSeconds);

        if (!$valid && $this->previousSecret !== null && $this->previousSecret !== '') {
            $valid = Signature::verify($this->previousSecret, $timestamp, $body, $signature, $this->toleranceSeconds);
        }

        if (!$valid) {
            throw new WebhookVerificationException('Неверная или просроченная подпись события «Ласточки»');
        }
    }
}
