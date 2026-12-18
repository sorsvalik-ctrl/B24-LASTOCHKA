<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Admin;

use Firmova\LastochkaB24\Storage\Repository\AdminAuditRepository;
use Firmova\LastochkaB24\Storage\Repository\JobRepository;
use Firmova\LastochkaB24\Storage\Repository\LockRepository;

/**
 * Действия из панели. Тонкая обёртка над существующими методами
 * репозиториев: логика не дублируется, зато каждое действие пишется в
 * аудит с актором и результатом.
 */
final class AdminActions
{
    public function __construct(
        private readonly JobRepository $jobs,
        private readonly LockRepository $locks,
        private readonly AdminAuditRepository $audit
    ) {
    }

    /**
     * Повтор одной задачи. force требуется для неоднозначных CREATE: их
     * автоматический повтор может создать дубль в «Ласточке».
     *
     * @return array{ok: bool, message: string}
     */
    public function retryJob(AdminUser $user, int $id, bool $force, ?string $ip): array
    {
        $job = $this->jobs->find($id);

        if ($job === null) {
            return $this->finish($user, 'job.retry', (string) $id, 'error', 'Задача не найдена', $ip, false);
        }

        try {
            $this->jobs->retry($id, $force);
        } catch (\RuntimeException $e) {
            // Ошибка «неоднозначный CREATE без force» — ожидаемая ситуация,
            // показываем её оператору, а не превращаем в 500.
            return $this->finish($user, 'job.retry', (string) $id, 'blocked', $e->getMessage(), $ip, false);
        }

        return $this->finish($user, 'job.retry', (string) $id, 'ok', 'Задача возвращена в очередь', $ip, true);
    }

    /**
     * Массовый повтор. Без force неоднозначные CREATE пропускаются.
     *
     * @return array{ok: bool, message: string, affected: int}
     */
    public function retryAll(AdminUser $user, bool $force, ?string $ip): array
    {
        if ($force && !$user->canForce()) {
            $refused = $this->refuse($user, 'jobs.retry_all', 'Массовый force-повтор доступен только администратору', $ip);

            return $refused + ['affected' => 0];
        }

        $affected = $this->jobs->retryAllFailed('dead', $force);

        $result = $this->finish(
            $user,
            'jobs.retry_all',
            null,
            'ok',
            'Повторено задач: ' . $affected . ($force ? ' (force)' : ''),
            $ip,
            true
        );

        return $result + ['affected' => $affected];
    }

    /**
     * Немедленно отправить задачу в DLQ. В отличие от kill() воркера,
     * здесь задача может быть в любом статусе, поэтому операции с
     * running-задачами отданы только admin: иначе можно «выдернуть»
     * задачу у активного воркера.
     *
     * @return array{ok: bool, message: string}
     */
    public function killJob(AdminUser $user, int $id, ?string $ip): array
    {
        $job = $this->jobs->find($id);

        if ($job === null) {
            return $this->finish($user, 'job.kill', (string) $id, 'error', 'Задача не найдена', $ip, false);
        }

        if ((string) $job['status'] === 'running' && !$user->canForce()) {
            return $this->finish(
                $user,
                'job.kill',
                (string) $id,
                'blocked',
                'Задача выполняется: отправить её в DLQ может только администратор',
                $ip,
                false
            );
        }

        if ((string) $job['status'] === 'dead') {
            return $this->finish($user, 'job.kill', (string) $id, 'ok', 'Задача уже в DLQ', $ip, true);
        }

        $this->jobs->executeManualKill($id, 'Переведено в DLQ из панели: ' . $user->login);

        return $this->finish($user, 'job.kill', (string) $id, 'ok', 'Задача переведена в DLQ', $ip, true);
    }

    /**
     * Освободить просроченные блокировки сущностей. Активные не трогаем:
     * иначе можно сорвать синхронизацию, которая идёт прямо сейчас.
     *
     * @return array{ok: bool, message: string, purged: int}
     */
    public function releaseExpiredLocks(AdminUser $user, ?string $ip): array
    {
        $purged = $this->locks->purgeExpired();

        $result = $this->finish(
            $user,
            'locks.release_expired',
            null,
            'ok',
            'Удалено просроченных блокировок: ' . $purged,
            $ip,
            true
        );

        return $result + ['purged' => $purged];
    }

    /**
     * @return array{ok: bool, message: string}
     */
    private function finish(
        AdminUser $user,
        string $action,
        ?string $target,
        string $result,
        string $message,
        ?string $ip,
        bool $ok
    ): array {
        $this->audit->add($user->login, $user->role, $action, $target, $result, $message, $ip);

        return ['ok' => $ok, 'message' => $message];
    }

    /**
     * Отказ по правам: действие не выполнялось, фиксируем как blocked.
     *
     * @return array{ok: bool, message: string}
     */
    private function refuse(AdminUser $user, string $action, string $message, ?string $ip): array
    {
        return $this->finish($user, $action, null, 'blocked', $message, $ip, false);
    }
}
