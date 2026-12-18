<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Admin\AdminMappingActions;
use Firmova\LastochkaB24\Admin\AdminUser;
use Firmova\LastochkaB24\Storage\Repository\AdminAuditRepository;
use Firmova\LastochkaB24\Storage\Repository\MappingRepository;

/**
 * Правка маппинга из панели: валидация, сохранение, аудит.
 */
function mappingActions(): array
{
    $db = freshTestDb();
    $repo = new MappingRepository($db);
    $audit = new AdminAuditRepository($db);

    /** @var array<string, mixed> $mapping */
    $mapping = require APP_ROOT . '/config/mapping.php';
    /** @var array<string, mixed> $stages */
    $stages = require APP_ROOT . '/config/stages.php';
    $repo->save($mapping, $stages);

    return [new AdminMappingActions($repo, $audit), $repo, $audit];
}

TestCase::add('правка поля: без импорта в БД изменения запрещены', function (): void {
    $db = freshTestDb();
    $actions = new AdminMappingActions(new MappingRepository($db), new AdminAuditRepository($db));

    $result = $actions->updateField(new AdminUser('ilya', 'admin'), 'shipment', 'route', [
        'b24' => 'UF_CRM_X', 'lastochka' => 'route', 'transform' => 'trim',
        'write_b24' => '1', 'write_lastochka' => '1',
    ], null);

    TestCase::assertSame(false, $result['ok']);
});

TestCase::add('правка поля: оба пустых значения отвергаются', function (): void {
    [$actions] = mappingActions();

    $result = $actions->updateField(new AdminUser('ilya', 'admin'), 'shipment', 'route', [
        'b24' => '', 'lastochka' => '', 'transform' => 'trim',
    ], null);

    TestCase::assertSame(false, $result['ok']);
    TestCase::assertSame('Поле не может быть пустым в обеих системах', $result['message']);
});

TestCase::add('правка поля: неизвестное преобразование отвергается', function (): void {
    [$actions] = mappingActions();

    $result = $actions->updateField(new AdminUser('ilya', 'admin'), 'shipment', 'route', [
        'b24' => 'UF_CRM_X', 'lastochka' => 'route', 'transform' => 'hack',
    ], null);

    TestCase::assertSame(false, $result['ok']);
});

TestCase::add('правка поля: имена сохраняются и синонимы разбираются', function (): void {
    [$actions, $repo] = mappingActions();

    $result = $actions->updateField(new AdminUser('ilya', 'admin'), 'shipment', 'carrierId', [
        'b24' => 'UF_CRM_CARRIER',
        'lastochka' => 'transport_company | carrier_id | new_one',
        'transform' => 'trim',
        'write_b24' => '1',
        'write_lastochka' => '1',
    ], '10.0.0.1');

    TestCase::assertTrue($result['ok']);

    $field = $repo->findField('shipment', 'carrierId');
    TestCase::assertSame('["transport_company","carrier_id","new_one"]', (string) $field['lastochka']);
    TestCase::assertSame(1, (int) $field['write_b24']);
    TestCase::assertSame(1, (int) $field['write_lastochka']);
});

TestCase::add('правка поля: снятые флаги записи сохраняются как 0', function (): void {
    [$actions, $repo] = mappingActions();

    $actions->updateField(new AdminUser('ilya', 'admin'), 'shipment', 'route', [
        'b24' => 'UF_CRM_ROUTE', 'lastochka' => 'route', 'transform' => 'trim',
    ], null);

    $field = $repo->findField('shipment', 'route');
    TestCase::assertSame(0, (int) $field['write_b24']);
    TestCase::assertSame(0, (int) $field['write_lastochka']);
});

TestCase::add('правка поля: карта статусов не сбрасывается формой', function (): void {
    [$actions, $repo] = mappingActions();

    // Форма не присылает enum — тип должен сохраниться.
    $actions->updateField(new AdminUser('ilya', 'admin'), 'shipment', 'status', [
        'b24' => 'STAGE_ID', 'lastochka' => 'status', 'transform' => 'trim',
        'write_b24' => '1', 'write_lastochka' => '1',
    ], null);

    // В строке БД остаётся маркер типа…
    $field = $repo->findField('shipment', 'status');
    $stored = json_decode((string) $field['transform'], true);
    TestCase::assertSame('enum', $stored['type'] ?? null);

    // …а при загрузке подставляется полная карта из mapping_statuses.
    $loaded = $repo->load();
    $transform = $loaded['shipment']['b24']['fields']['status']['transform'];
    TestCase::assertSame('enum', $transform['type'] ?? null);
    TestCase::assertSame(true, isset($transform['write_map']));
    TestCase::assertSame('C2:NEW', $transform['write_map']['b24']['new'] ?? null);

    // И для секции «Ласточки» тоже.
    $lc = $loaded['shipment']['lastochka']['fields']['status']['transform'];
    TestCase::assertSame('Принят', $lc['write_map']['lastochka']['new'] ?? null);
});

TestCase::add('правка поля: каждое изменение попадает в аудит', function (): void {
    [$actions, , $audit] = mappingActions();

    $actions->updateField(new AdminUser('ilya', 'admin'), 'shipment', 'route', [
        'b24' => 'UF_CRM_R', 'lastochka' => 'route', 'transform' => 'trim',
        'write_b24' => '1', 'write_lastochka' => '1',
    ], '127.0.0.1');

    $rows = $audit->recent(5);
    TestCase::assertSame('mapping.field', (string) $rows[0]['action']);
    TestCase::assertSame('ok', (string) $rows[0]['result']);
    TestCase::assertSame('shipment.route', (string) $rows[0]['target']);
});

TestCase::add('статусы: добавление и запрет дубля', function (): void {
    [$actions, $repo] = mappingActions();
    $admin = new AdminUser('ilya', 'admin');

    $first = $actions->addStatus($admin, 'b24', 'C2:LOSE', 'cancelled', null);
    $second = $actions->addStatus($admin, 'b24', 'C2:LOSE', 'cancelled', null);

    TestCase::assertTrue($first['ok']);
    TestCase::assertSame(false, $second['ok']);
    TestCase::assertSame(true, in_array('C2:LOSE', array_column($repo->statuses('b24'), 'source'), true));
});

TestCase::add('статусы: пустые значения и неизвестный тип отвергаются', function (): void {
    [$actions] = mappingActions();
    $admin = new AdminUser('ilya', 'admin');

    TestCase::assertSame(false, $actions->addStatus($admin, 'b24', '', 'new', null)['ok']);
    TestCase::assertSame(false, $actions->addStatus($admin, 'b24', 'C2:X', '', null)['ok']);
    TestCase::assertSame(false, $actions->addStatus($admin, 'nope', 'C2:X', 'new', null)['ok']);
});

TestCase::add('статусы: удаление убирает значение из действующей карты', function (): void {
    [$actions, $repo] = mappingActions();
    $admin = new AdminUser('ilya', 'admin');

    $rows = $repo->statuses('b24');
    $target = null;
    foreach ($rows as $row) {
        if ($row['source'] === 'C2:NEW') {
            $target = (int) $row['id'];
        }
    }

    TestCase::assertTrue($target !== null);
    TestCase::assertTrue($actions->deleteStatus($admin, $target, null)['ok']);
    TestCase::assertSame(false, in_array('C2:NEW', array_column($repo->statuses('b24'), 'source'), true));
});
