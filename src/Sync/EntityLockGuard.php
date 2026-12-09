<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Sync;

use Firmova\LastochkaB24\Storage\Repository\LockRepository;
use Firmova\LastochkaB24\Support\Logger;

/**
 * Держит entity lock живым независимо от длительности операции.
 *
 * Статический TTL перекрывает один самый долгий внешний вызов, но
 * синхронизация сущности — это серия вызовов, включая вложенную
 * синхронизацию связанной компании. Поэтому дополнительно запускается
 * дочерний процесс, который продлевает блокировку каждые ttl/3 секунды.
 * Родитель перед каждой мутацией вызывает checkpoint(): он проверяет
 * владение и, если блокировка потеряна, выбрасывает LockLostException.
 *
 * Дочерний процесс создаётся только при доступных pcntl_fork, posix_kill и
 * pcntl_waitpid. Иначе остаётся синхронный режим: checkpoint() вызывается
 * до и после каждой внешней операции, а TTL рассчитан с запасом.
 */
final class EntityLockGuard
{
    private ?int $childPid = null;
    private bool $lost = false;
    private bool $stopped = false;

    /** @var array<string, bool> */
    private readonly array $capabilities;

    /**
     * @param array<string, bool>|null $capabilities
     *        Переопределение доступности функций (для тестов). Ключи:
     *        pcntl_fork, pcntl_waitpid, posix_kill, posix_getppid.
     */
    public function __construct(
        private readonly LockRepository $locks,
        private readonly string $name,
        private readonly string $owner,
        private readonly int $ttlSeconds,
        private readonly ?Logger $logger = null,
        ?array $capabilities = null
    ) {
        $this->capabilities = $capabilities ?? [];
    }

    public function start(): void
    {
        $this->spawnRenewer();
    }

    /**
     * Проверяет, что блокировка всё ещё принадлежит нам, и продлевает её.
     *
     * @throws LockLostException
     */
    public function checkpoint(): void
    {
        if ($this->lost) {
            throw new LockLostException('Блокировка синхронизации потеряна: ' . $this->name);
        }

        if (!$this->stopped && $this->childExited()) {
            // Продлеватель завершился (например, из-за временной ошибки БД).
            // Пробуем поднять его снова; владение всё равно проверим ниже.
            $this->spawnRenewer();
        }

        if (!$this->locks->renew($this->name, $this->owner, $this->ttlSeconds)) {
            $this->lost = true;

            throw new LockLostException('Блокировка синхронизации потеряна: ' . $this->name);
        }
    }

    public function lost(): bool
    {
        return $this->lost;
    }

    public function childPid(): ?int
    {
        return $this->childPid;
    }

    public function stop(): void
    {
        $this->stopped = true;
        $pid = $this->childPid;

        if ($pid === null) {
            return;
        }

        $this->childPid = null;

        $this->signal($pid, defined('SIGTERM') ? SIGTERM : 15);

        $deadline = microtime(true) + 2.0;

        while (microtime(true) < $deadline) {
            if ($this->reap($pid)) {
                return;
            }

            usleep(20_000);
        }

        $this->signal($pid, defined('SIGKILL') ? SIGKILL : 9);
        $deadline = microtime(true) + 1.0;

        while (microtime(true) < $deadline) {
            if ($this->reap($pid)) {
                return;
            }

            usleep(20_000);
        }
    }

    /**
     * Освобождает только свою блокировку: LockRepository::release()
     * ограничен owner, поэтому блокировка нового владельца не удаляется.
     */
    public function release(): void
    {
        $this->locks->release($this->name, $this->owner);
    }

    public function __destruct()
    {
        $this->stop();
    }

    private function spawnRenewer(): void
    {
        if ($this->stopped
            || !$this->supports('pcntl_fork')
            || !$this->supports('posix_kill')
            || !$this->supports('pcntl_waitpid')
        ) {
            return;
        }

        $parentPid = getmypid();

        if ($parentPid === false) {
            return;
        }

        $pid = pcntl_fork();

        if ($pid === -1) {
            $this->logger?->warning('Не удалось запустить процесс продления entity lock', [
                'lock' => $this->name,
            ]);

            return;
        }

        if ($pid === 0) {
            $this->childLoop($parentPid);
            exit(0);
        }

        $this->childPid = $pid;
    }

    private function childLoop(int $parentPid): void
    {
        $locks = $this->locks->withFreshConnection();
        $interval = max(1, intdiv(max(3, $this->ttlSeconds), 3));
        $maxIterations = (int) ceil(86400 / $interval);

        for ($i = 0; $i < $maxIterations; $i++) {
            usleep($interval * 1_000_000);

            if (!$this->parentAlive($parentPid)) {
                return;
            }

            if (!$locks->renew($this->name, $this->owner, $this->ttlSeconds)) {
                // Владение потеряно: родитель увидит это на checkpoint().
                return;
            }
        }
    }

    private function childExited(): bool
    {
        $pid = $this->childPid;

        if ($pid === null || !$this->supports('pcntl_waitpid')) {
            return false;
        }

        $status = 0;
        $result = @pcntl_waitpid($pid, $status, defined('WNOHANG') ? WNOHANG : 1);

        if ($result === $pid || $result === -1) {
            $this->childPid = null;

            return true;
        }

        return false;
    }

    private function parentAlive(int $parentPid): bool
    {
        if ($this->supports('posix_getppid')) {
            $ppid = @posix_getppid();

            if ($ppid !== false) {
                return $ppid === $parentPid;
            }
        }

        if ($this->supports('posix_kill')) {
            return @posix_kill($parentPid, 0);
        }

        return true;
    }

    private function supports(string $function): bool
    {
        if (array_key_exists($function, $this->capabilities)) {
            return $this->capabilities[$function];
        }

        return function_exists($function);
    }

    private function signal(int $pid, int $signal): void
    {
        if ($this->supports('posix_kill')) {
            @posix_kill($pid, $signal);

            return;
        }

        if (function_exists('exec')) {
            @exec('kill -' . (int) $signal . ' ' . (int) $pid . ' 2>/dev/null');
        }
    }

    private function reap(int $pid): bool
    {
        if (!$this->supports('pcntl_waitpid')) {
            return true;
        }

        $status = 0;
        $result = @pcntl_waitpid($pid, $status, defined('WNOHANG') ? WNOHANG : 1);

        return $result === $pid || $result === -1;
    }
}
