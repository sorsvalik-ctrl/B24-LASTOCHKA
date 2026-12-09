<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Sync\EntityType;
use Firmova\LastochkaB24\Sync\Schema;

test('Schema::filter оставляет только известные поля', static function (): void {
    $filtered = Schema::filter(EntityType::COUNTERPARTY, [
        'name' => 'ООО Тест',
        'inn' => '7701234567',
        'unknown' => 'лишнее',
    ]);

    TestCase::assertSame(['name' => 'ООО Тест', 'inn' => '7701234567'], $filtered);
});

test('Schema::hash стабилен и игнорирует служебные поля', static function (): void {
    $a = [
        'name' => 'ООО Тест',
        'inn' => '7701234567',
        'updatedAt' => '2026-12-01T10:00:00Z',
        'raw' => ['x' => 1],
    ];
    $b = [
        'inn' => '7701234567',
        'name' => 'ООО Тест',
        'updatedAt' => '2026-12-02T10:00:00Z',
        'raw' => ['x' => 2],
    ];

    TestCase::assertSame(Schema::hash(EntityType::COUNTERPARTY, $a), Schema::hash(EntityType::COUNTERPARTY, $b));
});

test('Schema::hash меняется при изменении бизнес-поля', static function (): void {
    $a = ['name' => 'ООО Тест', 'inn' => '7701234567'];
    $b = ['name' => 'ООО Тест 2', 'inn' => '7701234567'];

    TestCase::assertTrue(Schema::hash(EntityType::COUNTERPARTY, $a) !== Schema::hash(EntityType::COUNTERPARTY, $b));
});

test('Schema::validate требует обязательные поля', static function (): void {
    $errors = Schema::validate(EntityType::COUNTERPARTY, ['inn' => '7701234567']);

    TestCase::assertCount(1, $errors);
    TestCase::assertStringContains('name', $errors[0]);
});
