<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Storage\Database;
use Firmova\LastochkaB24\Storage\Repository\JobRepository;

require dirname(__DIR__, 2) . '/bootstrap.php';

$dsn = (string) ($argv[1] ?? '');
$worker = (string) ($argv[2] ?? '');
$barrier = (string) ($argv[3] ?? '');

if ($dsn === '' || $worker === '') {
    fwrite(STDERR, "usage: reserve_job.php <dsn> <worker_id> <barrier_file>\n");
    exit(2);
}

$db = new Database($dsn);
$jobs = new JobRepository($db);

while ($barrier !== '' && !file_exists($barrier)) {
    usleep(1000);
}

try {
    $job = $jobs->reserve('default', $worker, 60);

    fwrite(STDOUT, json_encode([
        'worker' => $worker,
        'job_id' => $job !== null ? (int) $job['id'] : null,
        'lease_token' => $job['lease_token'] ?? null,
    ], JSON_UNESCAPED_UNICODE) . PHP_EOL);
} catch (Throwable $e) {
    fwrite(STDERR, $e::class . ': ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
