<?php

declare(strict_types=1);

/**
 * @return array{proc: resource, base_url: string}
 */
function startTestHttpServer(): array
{
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

    if ($socket === false) {
        throw new RuntimeException("Не удалось выделить порт: {$errstr}");
    }

    $name = (string) stream_socket_get_name($socket, false);
    $port = (int) substr($name, strrpos($name, ':') + 1);
    fclose($socket);

    $router = __DIR__ . '/../scripts/http_router.php';
    $command = [PHP_BINARY, '-S', '127.0.0.1:' . $port, $router];
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $proc = proc_open($command, $descriptors, $pipes);

    if (!is_resource($proc)) {
        throw new RuntimeException('Не удалось запустить тестовый HTTP-сервер');
    }

    fclose($pipes[0]);
    // stdout/stderr не читаем: сервер пишет только access log.
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $deadline = microtime(true) + 5;

    while (microtime(true) < $deadline) {
        $probe = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);

        if (is_resource($probe)) {
            fclose($probe);

            return ['proc' => $proc, 'base_url' => 'http://127.0.0.1:' . $port];
        }

        usleep(50_000);
    }

    proc_terminate($proc);

    throw new RuntimeException('Тестовый HTTP-сервер не запустился');
}

/**
 * @param resource $proc
 */
function stopTestHttpServer($proc): void
{
    proc_terminate($proc);
    proc_close($proc);
}
