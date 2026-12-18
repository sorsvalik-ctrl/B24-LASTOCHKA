<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Admin\View;

/**
 * Карта полей: каноническое поле ↔ Битрикс24 ↔ «Ласточка».
 *
 * @var list<string> $entities
 * @var string $selected
 * @var array<string, mixed> $summary
 * @var list<array<string, mixed>> $fields
 * @var array<string, array<string, string>> $stages
 */

$titles = [
    'counterparty' => 'Компания',
    'contact' => 'Контакт',
    'shipment' => 'Отправка',
    'payment' => 'Платёж',
];

include __DIR__ . '/_header.php';
?>
<div class="filters">
    <?php foreach ($entities as $entity): ?>
        <a class="btn small <?= $entity === $selected ? 'primary' : '' ?>"
           href="<?= View::e($base) ?>/fields?entity=<?= View::e($entity) ?>">
            <?= View::e($titles[$entity] ?? $entity) ?>
        </a>
    <?php endforeach; ?>
</div>

<div class="grid cols-4" style="margin-bottom: 16px;">
    <div class="metric">
        <div class="label">Сущность в B24</div>
        <div class="value" style="font-size: 18px;"><?= View::e($summary['b24_entity'] ?? '—') ?></div>
        <div class="hint">ID: <?= View::e($summary['b24_id_field'] ?? '—') ?></div>
    </div>
    <div class="metric">
        <div class="label">Ресурс в «Ласточке»</div>
        <div class="value" style="font-size: 18px;"><?= View::e($summary['lastochka_resource'] ?? '—') ?></div>
        <div class="hint">ID: <?= View::e($summary['lastochka_id_field'] ?? '—') ?></div>
    </div>
    <div class="metric">
        <div class="label">Полей в маппинге</div>
        <div class="value"><?= (int) ($summary['fields'] ?? 0) ?></div>
        <div class="hint">config/mapping.php</div>
    </div>
    <div class="metric">
        <div class="label">Сопоставление</div>
        <div class="value" style="font-size: 13px; line-height: 1.6;">
            B24: <?= View::e(implode(', ', (array) ($summary['match_b24'] ?? []))) ?: '—' ?><br>
            Лч: <?= View::e(implode(', ', (array) ($summary['match_lastochka'] ?? []))) ?: '—' ?>
        </div>
        <div class="hint">поиск существующей записи</div>
    </div>
</div>

<div class="card">
    <h2>Поля «<?= View::e($titles[$selected] ?? $selected) ?>»</h2>
    <p class="muted" style="margin-top:-6px;">
        Слева — имя поля в канонической модели, по нему работает вся бизнес-логика.
        Изменения вносятся только в <span class="mono">config/mapping.php</span>.
    </p>

    <div class="table-wrap">
        <table>
            <thead>
            <tr>
                <th>Каноническое поле</th>
                <th>Битрикс24</th>
                <th>«Ласточка»</th>
                <th>Преобразование</th>
                <th>Запись</th>
            </tr>
            </thead>
            <tbody>
            <?php if ($fields === []): ?>
                <tr><td colspan="5" class="empty">Для этой сущности поля не описаны.</td></tr>
            <?php endif; ?>
            <?php foreach ($fields as $field): ?>
                <tr>
                    <td class="mono"><?= View::e($field['canonical']) ?></td>
                    <td class="mono"><?= View::e($field['b24'] !== '' ? $field['b24'] : '—') ?></td>
                    <td class="mono"><?= View::e($field['lastochka'] !== '' ? $field['lastochka'] : '—') ?></td>
                    <td>
                        <span class="badge skipped"><?= View::e($field['transform']) ?></span>
                        <?php if ($field['enum'] !== null && $field['enum'] !== []): ?>
                            <div class="muted" style="font-size: 12px; margin-top: 4px;">
                                <?= count($field['enum']) ?> значений в карте
                            </div>
                        <?php endif; ?>
                    </td>
                    <td class="nowrap">
                        <?php if ($field['write_b24']): ?>
                            <span class="badge ok">B24</span>
                        <?php endif; ?>
                        <?php if ($field['write_lastochka']): ?>
                            <span class="badge ok">Лч</span>
                        <?php endif; ?>
                        <?php if (!$field['write_b24'] && !$field['write_lastochka']): ?>
                            <span class="badge info">только чтение</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php
// Карта статусов показываем только для отправок: это единственная
// сущность, где enum-поле — стадия сделки.
$statusField = null;
foreach ($fields as $field) {
    if ($field['enum'] !== null) {
        $statusField = $field;
        break;
    }
}
?>

<?php if ($statusField !== null && $statusField['enum'] !== []): ?>
    <div class="card">
        <h2>Карта статусов: <?= View::e($statusField['canonical']) ?></h2>
        <p class="muted" style="margin-top:-6px;">
            Источник — <span class="mono">config/stages.php</span>. Воронка «Отправки»: CATEGORY_ID = 2.
        </p>
        <div class="table-wrap">
            <table>
                <thead>
                <tr>
                    <th>Стадия Битрикс24</th>
                    <th>Канонический статус</th>
                    <th>Статус «Ласточки»</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($statusField['enum'] as $row): ?>
                    <tr>
                        <td class="mono"><?= View::e($row['b24']) ?></td>
                        <td><span class="badge running"><?= View::e($row['canonical']) ?></span></td>
                        <td class="mono"><?= View::e($row['lastochka']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?php if ($stages['lastochka_write'] !== []): ?>
            <h3 style="margin-top: 18px;">Обратная запись в «Ласточку»</h3>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Канонический статус</th><th>Отправляется как</th></tr></thead>
                    <tbody>
                    <?php foreach ($stages['lastochka_write'] as $canonical => $written): ?>
                        <tr>
                            <td><span class="badge running"><?= View::e($canonical) ?></span></td>
                            <td class="mono"><?= View::e($written) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
<?php endif; ?>

<div class="card flat">
    <h3>Как читать таблицу</h3>
    <ul class="muted" style="margin: 0; padding-left: 18px; line-height: 1.8;">
        <li><strong>Каноническое поле</strong> — имя внутри модуля; от него не зависят ни B24, ни «Ласточка».</li>
        <li><strong>Битрикс24 / «Ласточка»</strong> — имя поля в каждой системе; через <span class="mono">|</span> указаны синонимы для чтения.</li>
        <li><strong>Преобразование</strong> — что делается со значением при переносе (см. <span class="mono">src/Sync/Transformer.php</span>).</li>
        <li><strong>Запись</strong> — в какие системы поле пишется; «только чтение» — поле приходит, но не перезаписывается.</li>
    </ul>
</div>
<?php include __DIR__ . '/_footer.php';
