<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Bitrix24\WebhookVerificationException;
use Firmova\LastochkaB24\Bitrix24\WebhookVerifier as B24WebhookVerifier;
use Firmova\LastochkaB24\Lastochka\Signature;
use Firmova\LastochkaB24\Lastochka\WebhookVerificationException as LastochkaWebhookException;
use Firmova\LastochkaB24\Lastochka\WebhookVerifier as LastochkaWebhookVerifier;

test('Проверка application_token вебхука Битрикс24', static function (): void {
    $verifier = new B24WebhookVerifier('secret-token', 'portal.bitrix24.ru', 'member-1');

    $verifier->verify([
        'auth' => [
            'application_token' => 'secret-token',
            'domain' => 'portal.bitrix24.ru',
            'member_id' => 'member-1',
        ],
    ]);

    TestCase::assertTrue(true);
});

test('Вебхук Битрикс24 с неверным токеном отклоняется', static function (): void {
    $verifier = new B24WebhookVerifier('secret-token');

    try {
        $verifier->verify(['auth' => ['application_token' => 'wrong']]);
        TestCase::assertTrue(false, 'Ожидалось исключение');
    } catch (WebhookVerificationException $e) {
        TestCase::assertStringContains('application_token', $e->getMessage());
    }
});

test('Вебхук Битрикс24 без настроенного токена отклоняется', static function (): void {
    $verifier = new B24WebhookVerifier('');

    try {
        $verifier->verify(['auth' => ['application_token' => '']]);
        TestCase::assertTrue(false, 'Ожидалось исключение');
    } catch (WebhookVerificationException $e) {
        TestCase::assertStringContains('application_token', $e->getMessage());
    }
});

test('Подпись «Ласточки»: вычисление и проверка', static function (): void {
    $secret = 'top-secret';
    $timestamp = (string) time();
    $body = '{"event":"shipment.updated","data":{"id":"1"}}';

    $signature = Signature::compute($secret, $timestamp, $body);

    TestCase::assertTrue(Signature::verify($secret, $timestamp, $body, $signature));
    TestCase::assertFalse(Signature::verify($secret, $timestamp, $body, 'bad-signature'));
    TestCase::assertFalse(Signature::verify($secret, (string) (time() - 1000), $body, $signature, 300));
});

test('Проверка входящего вебхука «Ласточки»', static function (): void {
    $secret = 'webhook-secret';
    $body = '{"event":"shipment.updated","data":{"id":"42"}}';
    $timestamp = (string) time();
    $signature = Signature::compute($secret, $timestamp, $body);

    $verifier = new LastochkaWebhookVerifier($secret);
    $verifier->verify([
        'X-Lastochka-Signature' => $signature,
        'X-Lastochka-Timestamp' => $timestamp,
    ], $body);

    TestCase::assertTrue(true);
});

test('Вебхук «Ласточки» с неверной подписью отклоняется', static function (): void {
    $verifier = new LastochkaWebhookVerifier('webhook-secret');

    try {
        $verifier->verify([
            'X-Lastochka-Signature' => 'bad',
            'X-Lastochka-Timestamp' => (string) time(),
        ], '{}');
        TestCase::assertTrue(false, 'Ожидалось исключение');
    } catch (LastochkaWebhookException $e) {
        TestCase::assertStringContains('подпись', $e->getMessage());
    }
});

test('Вебхук Битрикс24 принимает предыдущий токен при ротации', static function (): void {
    $verifier = new B24WebhookVerifier('new-token', null, null, 'old-token');

    $verifier->verify([
        'auth' => [
            'application_token' => 'old-token',
        ],
    ]);

    TestCase::assertTrue(true);
});

test('Вебхук «Ласточки» принимает предыдущий секрет при ротации', static function (): void {
    $timestamp = (string) time();
    $body = '{"event":"shipment.updated","data":{"id":"1"}}';
    $signature = Signature::compute('old-secret', $timestamp, $body);

    $verifier = new LastochkaWebhookVerifier(
        'new-secret',
        'X-Lastochka-Signature',
        'X-Lastochka-Timestamp',
        300,
        'old-secret'
    );

    $verifier->verify([
        'X-Lastochka-Signature' => $signature,
        'X-Lastochka-Timestamp' => $timestamp,
    ], $body);

    TestCase::assertTrue(true);
});

test('Логгер вырезает токены из URL и контекста', static function (): void {
    $file = tempnam(sys_get_temp_dir(), 'lastochka-log-');
    TestCase::assertNotNull($file);

    $logger = new \Firmova\LastochkaB24\Support\Logger('test', $file, 'debug');
    $logger->info('проверка', [
        'url' => 'https://portal.bitrix24.ru/rest/1/super-secret-token/crm.deal.get.json',
        'token' => 'super-secret-token',
    ]);

    $content = (string) file_get_contents($file);
    @unlink($file);

    TestCase::assertStringContains('[redacted]', $content);
    TestCase::assertTrue(!str_contains($content, 'super-secret-token'));
});
