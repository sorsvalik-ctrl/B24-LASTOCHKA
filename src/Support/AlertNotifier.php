<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Support;

/**
 * Уведомление о попадании задачи в DLQ.
 *
 * Всегда пишет ошибку в лог. Если задан ALERT_WEBHOOK_URL, дополнительно
 * отправляет JSON на внешний webhook (Slack/Teams/собственный алерт-сервис).
 * Ошибка отправки не влияет на обработку очереди.
 */
final class AlertNotifier
{
    public function __construct(
        private readonly Logger $logger,
        private readonly ?HttpClient $http = null,
        private readonly string $webhookUrl = '',
        private readonly int $timeout = 10
    ) {
    }

    /**
     * @param array<string, mixed> $context
     */
    public function dlq(string $reason, array $context = []): void
    {
        $this->logger->error('DLQ: ' . $reason, $context);

        if ($this->webhookUrl === '' || $this->http === null) {
            return;
        }

        $safeContext = PiiMasker::mask($context);

        try {
            $this->http->request('POST', $this->webhookUrl, [
                'json' => [
                    'event' => 'lastochka.dlq',
                    'text' => 'DLQ: ' . $reason,
                    'reason' => $reason,
                    'context' => $safeContext,
                    'timestamp' => Clock::now(),
                ],
                'timeout' => max(1, $this->timeout),
                'retries' => 0,
                'retry_mode' => 'none',
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning('Не удалось отправить DLQ-уведомление', [
                'reason' => $reason,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
