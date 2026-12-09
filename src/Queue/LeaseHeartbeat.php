<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Queue;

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
 */
final class LeaseHeartbeat
{
    private ?int $childPid = null;
    private bool $failed = false;

    public function __construct(
        private readonly JobRepository $jobs,
        private readonly int $jobId,
        private readonly string $workerId,
        private readonly string $leaseToken,
        private readonly int $leaseSeconds,
        private readonly int $intervalSeconds,
        private readonly Logger $logger
    ) {
    }

    public function start(): void
    {
        if (!function_exists('pcntl_fork')) {
            return;
        }

        $parentPid = getmypid();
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

    public function stop(): void
    {
        if ($this->childPid === null) {
            return;
        }

        if (function_exists('posix_kill') && defined('SIGTERM')) {
            @posix_kill($this->childPid, SIGTERM);
        }

        if (function_exists('pcntl_waitpid')) {
            @pcntl_waitpid($this->childPid, $status);
        }

        $this->childPid = null;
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

            if (function_exists('posix_getppid') && posix_getppid() !== $parentPid) {
                return;
            }

            if (!$jobs->heartbeat($this->jobId, $this->workerId, $this->leaseSeconds, $this->leaseToken)) {
                return;
            }
        }
    }
}
