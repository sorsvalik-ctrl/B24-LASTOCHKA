<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Queue;

use Firmova\LastochkaB24\Storage\Repository\InvalidLeaseTokenException;
use Firmova\LastochkaB24\Storage\Repository\JobRepository;
use Firmova\LastochkaB24\Support\Logger;

/**
 * Продлевает lease выполняющейся задачи.
 *
 * В CLI с pcntl запускается отдельный дочерний процесс, который периодически
 * вызывает heartbeat. Родитель продолжает выполнять задачу. Если pcntl нет,
 * остаётся синхронный режим: heartbeat перед завершением задачи. В обоих
 * случаях complete()/fail() проверяют lease_token, поэтому устаревший воркер
 * не сможет записать результат.
 *
 * Дочерний процесс запускается только если доступны ВСЕ необходимые функции:
 * fork, kill и waitpid. Если pcntl_fork есть, а posix_kill или posix_getppid
 * нет, дочерний процесс не создаётся — иначе Worker мог бы навсегда
 * заблокироваться в waitpid() на процессе, который невозможно завершить.
 */
final class LeaseHeartbeat
{
    private ?int $childPid = null;
    private bool $failed = false;

    /** @var array<string, bool> */
    private readonly array $capabilities;

    /**
     * @param array<string, bool>|null $capabilities
     *        Переопределение доступности функций (для тестов). Ключи:
     *        pcntl_fork, pcntl_waitpid, posix_kill, posix_getppid.
     */
    public function __construct(
        private readonly JobRepository $jobs,
        private readonly int $jobId,
        private readonly string $workerId,
        private readonly string $leaseToken,
        private readonly int $leaseSeconds,
        private readonly int $intervalSeconds,
        private readonly Logger $logger,
        ?array $capabilities = null
    ) {
        if (trim($leaseToken) === '') {
            throw new InvalidLeaseTokenException('LeaseHeartbeat требует непустой lease_token');
        }

        $this->capabilities = $capabilities ?? [];
    }

    public function start(): void
    {
        // Без kill нельзя гарантированно завершить ребёнка, без waitpid —
        // дождаться его без зомби. В такой конфигурации безопаснее остаться
        // в синхронном режиме.
        if (!$this->supports('pcntl_fork')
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
            $this->logger->warning('Не удалось запустить процесс heartbeat', [
                'job_id' => $this->jobId,
                'worker_id' => $this->workerId,
            ]);

            return;
        }

        if ($pid === 0) {
            $this->childLoop($parentPid);
            exit(0);
        }

        $this->childPid = $pid;
    }

    /**
     * Продлевает lease из текущего процесса и сообщает, владеем ли мы ещё
     * задачей.
     */
    public function touch(): bool
    {
        $ok = $this->jobs->heartbeat($this->jobId, $this->workerId, $this->leaseSeconds, $this->leaseToken);

        if (!$ok) {
            $this->failed = true;
        }

        return $ok;
    }

    public function failed(): bool
    {
        return $this->failed;
    }

    public function childPid(): ?int
    {
        return $this->childPid;
    }

    public function stop(): void
    {
        $pid = $this->childPid;

        if ($pid === null) {
            return;
        }

        $this->childPid = null;

        $this->signal($pid, defined('SIGTERM') ? SIGTERM : 15);

        // Не блокируем Worker: ждём завершения ограниченное время, затем
        // эскалируем до SIGKILL. Если waitpid недоступен, просто не ждём.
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

    public function __destruct()
    {
        $this->stop();
    }

    private function childLoop(int $parentPid): void
    {
        $jobs = $this->jobs->withFreshConnection();
        $interval = max(1, $this->intervalSeconds);
        $maxIterations = (int) ceil(86400 / $interval);

        for ($i = 0; $i < $maxIterations; $i++) {
            usleep($interval * 1_000_000);

            if (!$this->parentAlive($parentPid)) {
                return;
            }

            if (!$jobs->heartbeat($this->jobId, $this->workerId, $this->leaseSeconds, $this->leaseToken)) {
                return;
            }
        }
    }

    private function parentAlive(int $parentPid): bool
    {
        if ($this->supports('posix_getppid')) {
            $ppid = @posix_getppid();

            if ($ppid !== false) {
                return $ppid === $parentPid;
            }
        }

        // Fallback: signal 0 проверяет существование процесса. После смерти
        // родителя ребёнок переподчиняется init, и kill(parentPid, 0) обычно
        // возвращает false.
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

        // Сюда не должны попадать при штатном start(), но fallback не даёт
        // зависнуть, если окружение изменилось.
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
