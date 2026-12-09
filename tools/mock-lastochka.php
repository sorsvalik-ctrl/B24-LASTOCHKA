<?php

declare(strict_types=1);

/**
 * Локальный мок REST API «Ласточки».
 *
 * Запуск:
 *   php -S 127.0.0.1:8099 tools/mock-lastochka.php
 *
 * Реализованы типовые CRUD + журнал изменений:
 *   GET    /health
 *   GET    /{resource}?limit=&updated_since=&cursor=&<field>=...
 *   POST   /{resource}
 *   GET    /{resource}/{id}
 *   PATCH  /{resource}/{id}
 *   DELETE /{resource}/{id}
 *   GET    /changes?resource=&cursor=&limit=
 *   POST   /_reset
 *   GET    /_dump
 *
 * Если задан MOCK_LASTOCHKA_SECRET, проверяется HMAC-подпись
 * X-Lastochka-Timestamp / X-Lastochka-Signature.
 */

$storageFile = dirname(__DIR__) . '/var/mock-lastochka.json';

$state = is_file($storageFile)
    ? (json_decode((string) file_get_contents($storageFile), true) ?: [])
    : [];

$state += [
    'data' => [],
    'sequences' => [],
    'version' => 0,
    'calls' => [],
];

$resourceMap = [
    'counterparties' => 'counterparty',
    'contacts' => 'contact',
    'orders' => 'shipment',
    'shipments' => 'shipment',
    'payments' => 'payment',
];

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
$path = '/' . trim($path, '/');
$query = $_GET;
$raw = (string) file_get_contents('php://input');
$body = json_decode($raw, true);
$body = is_array($body) ? $body : [];

function respond(int $status, mixed $data = null): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');

    if ($data !== null) {
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}

function saveState(): void
{
    global $state, $storageFile;
    file_put_contents($storageFile, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

function nextTimestamp(): string
{
    global $state;
    $state['version']++;

    return gmdate('Y-m-d\TH:i:s') . sprintf('.%06dZ', $state['version']);
}

function headers(): array
{
    if (function_exists('getallheaders')) {
        $headers = getallheaders();
        if (is_array($headers)) {
            return array_change_key_case($headers, CASE_LOWER);
        }
    }

    $headers = [];
    foreach ($_SERVER as $key => $value) {
        if (is_string($value) && str_starts_with($key, 'HTTP_')) {
            $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $value;
        }
    }

    return $headers;
}

$secret = (string) (getenv('MOCK_LASTOCHKA_SECRET') ?: '');
if ($secret !== '') {
    $h = headers();
    $timestamp = (string) ($h['x-lastochka-timestamp'] ?? '');
    $signature = (string) ($h['x-lastochka-signature'] ?? '');
    $expected = hash_hmac('sha256', $timestamp . '.' . $raw, $secret);

    if ($timestamp === '' || !hash_equals($expected, strtolower($signature))) {
        respond(401, ['error' => ['code' => 'INVALID_SIGNATURE', 'message' => 'Bad signature']]);
        exit;
    }
}

if ($method === 'GET' && $path === '/health') {
    respond(200, ['status' => 'ok', 'time' => gmdate('Y-m-d\TH:i:s\Z')]);
    exit;
}

if ($method === 'POST' && $path === '/_reset') {
    $state = ['data' => [], 'sequences' => [], 'version' => 0, 'calls' => []];
    saveState();
    respond(200, ['status' => 'reset']);
    exit;
}

if ($method === 'GET' && $path === '/_dump') {
    respond(200, $state['data']);
    exit;
}

if ($method === 'GET' && $path === '/_calls') {
    respond(200, $state['calls']);
    exit;
}

if ($path === '/changes' && $method === 'GET') {
    $resource = $resourceMap[(string) ($query['resource'] ?? '')] ?? (string) ($query['resource'] ?? '');
    $cursor = isset($query['cursor']) ? (string) $query['cursor'] : null;
    $limit = max(1, (int) ($query['limit'] ?? 100));

    $items = array_values($state['data'][$resource] ?? []);
    usort($items, static fn (array $a, array $b): int => strcmp((string) $a['updated_at'], (string) $b['updated_at']));

    if ($cursor !== null && $cursor !== '') {
        $items = array_values(array_filter($items, static fn (array $item): bool => (string) $item['updated_at'] > $cursor));
    }

    $items = array_slice($items, 0, $limit);
    $next = $items !== [] ? (string) end($items)['updated_at'] : $cursor;

    $state['calls'][] = ['method' => 'changes', 'resource' => $resource, 'cursor' => $cursor, 'at' => nextTimestamp()];
    saveState();

    respond(200, ['items' => $items, 'next' => $next]);
    exit;
}

$parts = array_values(array_filter(explode('/', $path), static fn (string $p): bool => $p !== ''));
$resourcePath = $parts[0] ?? '';
$resource = $resourceMap[$resourcePath] ?? null;
$id = $parts[1] ?? null;

if ($resource === null) {
    respond(404, ['error' => ['code' => 'NOT_FOUND', 'message' => 'Unknown resource']]);
    exit;
}

$state['data'][$resource] ??= [];
$state['calls'][] = ['method' => $method, 'resource' => $resource, 'id' => $id, 'at' => nextTimestamp()];

if ($method === 'GET' && $id === null) {
    $items = array_values($state['data'][$resource]);
    usort($items, static fn (array $a, array $b): int => strcmp((string) $a['updated_at'], (string) $b['updated_at']));

    if (isset($query['updated_since']) && $query['updated_since'] !== '') {
        $since = (string) $query['updated_since'];
        $items = array_values(array_filter($items, static fn (array $item): bool => (string) $item['updated_at'] > $since));
    }

    foreach ($query as $key => $value) {
        if (in_array($key, ['limit', 'cursor', 'updated_since'], true) || !is_scalar($value)) {
            continue;
        }

        $items = array_values(array_filter(
            $items,
            static fn (array $item): bool => (string) ($item[$key] ?? '') === (string) $value
        ));
    }

    $limit = max(1, (int) ($query['limit'] ?? 100));
    $items = array_slice($items, 0, $limit);

    saveState();
    respond(200, ['items' => $items, 'next' => null]);
    exit;
}

if ($method === 'GET' && $id !== null) {
    if (!isset($state['data'][$resource][$id])) {
        respond(404, ['error' => ['code' => 'NOT_FOUND', 'message' => 'Not found']]);
        exit;
    }

    respond(200, ['data' => $state['data'][$resource][$id]]);
    exit;
}

if ($method === 'POST' && $id === null) {
    $state['sequences'][$resource] = ($state['sequences'][$resource] ?? 0) + 1;
    $newId = 'LO-' . strtoupper(substr($resource, 0, 3)) . '-' . $state['sequences'][$resource];
    $now = nextTimestamp();

    $entity = array_merge($body, [
        'id' => $newId,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $state['data'][$resource][$newId] = $entity;
    saveState();

    respond(201, ['data' => $entity]);
    exit;
}

if ($method === 'PATCH' && $id !== null) {
    if (!isset($state['data'][$resource][$id])) {
        respond(404, ['error' => ['code' => 'NOT_FOUND', 'message' => 'Not found']]);
        exit;
    }

    $entity = array_merge($state['data'][$resource][$id], $body, [
        'id' => $id,
        'updated_at' => nextTimestamp(),
    ]);

    $state['data'][$resource][$id] = $entity;
    saveState();

    respond(200, ['data' => $entity]);
    exit;
}

if ($method === 'DELETE' && $id !== null) {
    unset($state['data'][$resource][$id]);
    saveState();
    respond(204);
    exit;
}

respond(405, ['error' => ['code' => 'METHOD_NOT_ALLOWED', 'message' => 'Method not allowed']]);
