<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Storage\Database;
use Firmova\LastochkaB24\Storage\Repository\EventRepository;
use Firmova\LastochkaB24\Storage\Repository\JobRepository;

require dirname(__DIR__, 2) . '/bootstrap.php';

$dsn = (string) ($argv[1] ?? '');
$key = (string) ($argv[2] ?? '');
$barrier = (string) ($argv[3] ?? '');

if ($dsn === '' || $key === '') {
    fwrite(STDERR, "usage: accept_event.php <dsn> <event_key> <barrier_file>\n");
    exit(2);
}

$db = new Database($dsn);
$events = new EventRepository($db, new JobRepository($db));

// Стартовый барьер: оба процесса начинают одновременно.
while ($barrier !== '' && !file_exists($barrier)) {
    usleep(1000);
}

try {
    $result = $events->accept(
        'b24',
        $key,
        'ONCRMCOMPANYUPDATE',
        'counterparty',
        '1',
        ['auth' => ['application_token' => 'x']],
        [
            'type' => 'b24.entity.sync',
            'payload' => [
                'entity_type' => 'counterparty',
                'entity_id' => '1',
                'action' => 'update',
                'correlation_id' => 'concurrent-test',
            ],
        ]
    );

    fwrite(STDOUT, json_encode($result, JSON_UNESCAPED_UNICODE) . PHP_EOL);
} catch (Throwable $e) {
    fwrite(STDERR, $e::class . ': ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
