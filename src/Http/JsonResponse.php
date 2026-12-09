<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Http;

final class JsonResponse
{
    /**
     * @param array<string, mixed> $data
     */
    public static function send(int $status, array $data): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');

        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD') {
            echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
    }
}
