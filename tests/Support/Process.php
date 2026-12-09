<?php

declare(strict_types=1);

/**
 * Запуск нескольких независимых PHP-процессов для конкурентных тестов.
 *
 * @return array{proc: resource, pipes: array<int, resource>, script: string}
 */
function startPhpProcess(string $script, array $args): array
{
    $command = array_merge([PHP_BINARY, $script], $args);
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $proc = proc_open($command, $descriptors, $pipes);

    if (!is_resource($proc)) {
        throw new RuntimeException('Не удалось запустить процесс: ' . $script);
    }

    fclose($pipes[0]);

    return ['proc' => $proc, 'pipes' => $pipes, 'script' => $script];
}

/**
 * @param list<array{proc: resource, pipes: array<int, resource>, script: string}> $processes
 * @return list<array{stdout: string, stderr: string, code: int}>
 */
function waitPhpProcesses(array $processes): array
{
    $results = [];

    foreach ($processes as $process) {
        $stdout = (string) stream_get_contents($process['pipes'][1]);
        $stderr = (string) stream_get_contents($process['pipes'][2]);
        fclose($process['pipes'][1]);
        fclose($process['pipes'][2]);
        $code = proc_close($process['proc']);

        $results[] = ['stdout' => $stdout, 'stderr' => $stderr, 'code' => $code];
    }

    return $results;
}
