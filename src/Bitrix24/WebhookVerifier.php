<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Bitrix24;

/**
 * Проверка подлинности входящего вебхука Битрикс24.
 *
 * Битрикс24 передаёт в теле события auth[application_token] — секрет,
 * который задаётся при создании исходящего вебхука. Дополнительно можно
 * ограничить домен портала и member_id.
 */
final class WebhookVerifier
{
    public function __construct(
        private readonly string $applicationToken,
        private readonly ?string $expectedDomain = null,
        private readonly ?string $expectedMemberId = null,
        private readonly ?string $previousToken = null,
        private readonly int $toleranceSeconds = 0,
        private readonly bool $requireTimestamp = false
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function verify(array $payload): void
    {
        if ($this->applicationToken === '') {
            throw new WebhookVerificationException('Не настроен application_token исходящего вебхука');
        }

        $auth = $payload['auth'] ?? null;

        if (!is_array($auth)) {
            throw new WebhookVerificationException('В событии отсутствует блок auth');
        }

        $token = (string) ($auth['application_token'] ?? '');

        if ($token === '') {
            throw new WebhookVerificationException('Неверный application_token');
        }

        $valid = hash_equals($this->applicationToken, $token)
            || ($this->previousToken !== null
                && $this->previousToken !== ''
                && hash_equals($this->previousToken, $token));

        if (!$valid) {
            throw new WebhookVerificationException('Неверный application_token');
        }

        if ($this->expectedDomain !== null && $this->expectedDomain !== '') {
            $domain = (string) ($auth['domain'] ?? '');

            // Если домен объявлен обязательным, его отсутствие — отказ,
            // а не пропуск проверки.
            if ($domain === '' || !hash_equals($this->expectedDomain, $domain)) {
                throw new WebhookVerificationException('Событие пришло с неожиданного домена');
            }
        }

        if ($this->expectedMemberId !== null && $this->expectedMemberId !== '') {
            $memberId = (string) ($auth['member_id'] ?? '');

            if ($memberId === '' || !hash_equals($this->expectedMemberId, $memberId)) {
                throw new WebhookVerificationException('Событие пришло из другого портала (member_id)');
            }
        }

        if ($this->requireTimestamp || $this->toleranceSeconds > 0) {
            $ts = $payload['ts'] ?? null;

            if (!is_numeric($ts)) {
                throw new WebhookVerificationException('В событии отсутствует корректный timestamp');
            }

            $skew = abs(time() - (int) $ts);

            if ($skew > max(1, $this->toleranceSeconds)) {
                throw new WebhookVerificationException('Timestamp события вне допустимого окна (replay?)');
            }
        }
    }
}
