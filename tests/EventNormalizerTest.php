<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Lastochka\EventNormalizer;

test('EventNormalizer извлекает стабильный event_id и версию', static function (): void {
    $event = (new EventNormalizer())->normalize([
        'event_id' => 'evt_01JTEST',
        'event' => 'shipment.updated',
        'version' => 7,
        'data' => [
            'id' => 'LO-SHP-1',
            'route' => 'Минск → Москва',
        ],
    ]);

    TestCase::assertNotNull($event);
    TestCase::assertSame('evt_01JTEST', $event['event_id']);
    TestCase::assertSame(7, $event['version']);
    TestCase::assertSame('shipment', $event['entity_type']);
    TestCase::assertSame('update', $event['action']);
    TestCase::assertSame('LO-SHP-1', $event['entity_id']);
});

test('EventNormalizer ищет event_id и версию внутри data', static function (): void {
    $event = (new EventNormalizer())->normalize([
        'event' => 'shipment.updated',
        'data' => [
            'id' => 'LO-SHP-2',
            'event_id' => 'evt_nested',
            'version' => '42',
        ],
    ]);

    TestCase::assertNotNull($event);
    TestCase::assertSame('evt_nested', $event['event_id']);
    TestCase::assertSame(42, $event['version']);
});

test('EventNormalizer не считает ID сущности ID события', static function (): void {
    $event = (new EventNormalizer())->normalize([
        'event' => 'shipment.updated',
        'id' => 'LO-SHP-3',
        'data' => [
            'id' => 'LO-SHP-3',
        ],
    ]);

    TestCase::assertNotNull($event);
    TestCase::assertSame('LO-SHP-3', $event['entity_id']);
    TestCase::assertNull($event['event_id']);
    TestCase::assertNull($event['version']);
});
