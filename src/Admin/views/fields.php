<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Admin\View;

/**
 * Карта полей с редактированием.
 *
 * @var list<string> $entities
 * @var string $selected
 * @var array<string, mixed> $summary
 * @var list<array<string, mixed>> $fields
 * @var array<string, array<string, string>> $stages
 * @var list<array<string, mixed>> $statusRows
 * @var list<array<string, mixed>> $statusRowsLastochka
 * @var list<array<string, mixed>> $statusRowsWrite
 * @var bool $dbPopulated
 * @var list<string> $transforms
 * @var string $csrf
 */

$titles = [
    'counterparty' => 'Компания',
    'contact' => 'Контакт',
    'shipment' => 'Отправка',
    'payment' => 'Платёж',
];

// Какой блок сейчас открыт для правки.
$editing = (string) ($_GET['edit'] ?? '');
$canEdit = $dbPopulated;

include __DIR__ . '/_header.php';
?>
<?php if (!$canEdit): ?>
    <div class="notice">
        Маппинг пока читается из <span class="mono">config/mapping.php</span> и в панели доступен только для просмотра.
        Чтобы включить редактирование, перенесите его в базу:
        <div class="mono" style="margin-top: 8px;">docker compose exec app php bin/console.php mapping:import</div>
    </div>
<?php endif; ?>

<div class="filters">
    <?php foreach ($entities as $entity): ?>
        <a class="btn small <?= $entity === $selected ? 'primary' : '' ?>"
           href="<?= View::e($base) ?>/fields?entity=<?= View::e($entity) ?>">
            <?= View::e($titles[$entity] ?? $entity) ?>
        </a>
    <?php endforeach; ?>
    <a class="btn small" href="<?= View::e($base) ?>/fields/check">Проверить в B24</a>
    <?php if ($canEdit): ?>
        <span class="badge ok">источник: база данных</span>
    <?php else: ?>
        <span class="badge info">источник: config/mapping.php</span>
    <?php endif; ?>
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
        <div class="hint"><?= $canEdit ? 'база данных' : 'config/mapping.php' ?></div>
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
        <?php if ($canEdit): ?>
            Кнопка «Изменить» открывает форму правки.
        <?php endif; ?>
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
                <?php if ($canEdit): ?><th></th><?php endif; ?>
            </tr>
            </thead>
            <tbody>
            <?php if ($fields === []): ?>
                <tr><td colspan="<?= $canEdit ? 6 : 5 ?>" class="empty">Для этой сущности поля не описаны.</td></tr>
            <?php endif; ?>
            <?php foreach ($fields as $field): ?>
                <?php $isEditing = $editing === $selected . '.' . $field['canonical']; ?>
                <tr>
                    <td class="mono"><?= View::e($field['canonical']) ?></td>
                    <td class="mono"><?= View::e($field['b24'] !== '' ? $field['b24'] : '—') ?></td>
                    <td class="mono"><?= View::e($field['lastochka'] !== '' ? $field['lastochka'] : '—') ?></td>
                    <td>
                        <span class="badge skipped"><?= View::e($field['transform_type']) ?></span>
                        <?php if ($field['enum'] !== null && $field['enum'] !== []): ?>
                            <div class="muted" style="font-size: 12px; margin-top: 4px;">
                                <?= count($field['enum']) ?> значений в карте
                            </div>
                        <?php endif; ?>
                    </td>
                    <td class="nowrap">
                        <?php if ($field['write_b24']): ?><span class="badge ok">B24</span><?php endif; ?>
                        <?php if ($field['write_lastochka']): ?><span class="badge ok">Лч</span><?php endif; ?>
                        <?php if (!$field['write_b24'] && !$field['write_lastochka']): ?><span class="badge info">только чтение</span><?php endif; ?>
                    </td>
                    <?php if ($canEdit): ?>
                        <td class="nowrap">
                            <a class="btn small" href="<?= View::e($base) ?>/fields?entity=<?= View::e($selected) ?>&edit=<?= View::e(rawurlencode($selected . '.' . $field['canonical'])) ?>">
                                <?= $isEditing ? 'Закрыть' : 'Изменить' ?>
                            </a>
                        </td>
                    <?php endif; ?>
                </tr>
                <?php if ($isEditing): ?>
                    <tr>
                        <td colspan="<?= $canEdit ? 6 : 5 ?>" style="background: var(--bg-deep);">
                            <form method="post" action="<?= View::e($base) ?>/action">
                                <input type="hidden" name="csrf" value="<?= View::e($csrf) ?>">
                                <input type="hidden" name="action" value="mapping.field">
                                <input type="hidden" name="entity" value="<?= View::e($selected) ?>">
                                <input type="hidden" name="canonical" value="<?= View::e($field['canonical']) ?>">
                                <input type="hidden" name="back" value="<?= View::e($base) ?>/fields?entity=<?= View::e($selected) ?>">

                                <div class="filters" style="margin-bottom: 12px;">
                                    <div class="field">
                                        <label for="b24-<?= View::e($field['canonical']) ?>">Поле Битрикс24</label>
                                        <input id="b24-<?= View::e($field['canonical']) ?>" type="text" name="b24"
                                               value="<?= View::e($field['b24']) ?>" placeholder="UF_CRM_... | синоним">
                                    </div>
                                    <div class="field">
                                        <label for="lc-<?= View::e($field['canonical']) ?>">Поле «Ласточки»</label>
                                        <input id="lc-<?= View::e($field['canonical']) ?>" type="text" name="lastochka"
                                               value="<?= View::e($field['lastochka']) ?>" placeholder="field | синоним">
                                    </div>
                                    <div class="field">
                                        <label for="tr-<?= View::e($field['canonical']) ?>">Преобразование</label>
                                        <select id="tr-<?= View::e($field['canonical']) ?>" name="transform">
                                            <?php foreach ($transforms as $t): ?>
                                                <option value="<?= View::e($t) ?>" <?= $t === $field['transform_type'] ? 'selected' : '' ?>>
                                                    <?= View::e($t) ?>
                                                </option>
                                            <?php endforeach; ?>
                                            <?php if ($field['transform_type'] === 'enum'): ?>
                                                <option value="enum" selected>enum (карта статусов)</option>
                                            <?php endif;?>

                                        </select>
                                    </div>
                                </div>

                                <div class="actions" style="margin-bottom: 12px;">
                                    <label class="muted">
                                        <input type="checkbox" name="write_b24" value="1" <?= $field['write_b24'] ? 'checked' : '' ?>>
                                        писать в Битрикс24
                                    </label>
                                    <label class="muted">
                                        <input type="checkbox" name="write_lastochka" value="1" <?= $field['write_lastochka'] ? 'checked' : '' ?>>
                                        писать в «Ласточку»
                                    </label>
                                </div>

                                <div class="actions">
                                    <button class="btn primary" type="submit">Сохранить</button>
                                    <a class="btn" href="<?= View::e($base) ?>/fields?entity=<?= View::e($selected) ?>">Отмена</a>
                                </div>

                                <?php if ($field['transform_type'] === 'enum'): ?>
                                    <p class="muted" style="margin-top: 10px;">
                                        Карта значений этого поля настраивается в блоке «Карта статусов» ниже.
                                    </p>
                                <?php endif; ?>
                            </form>
                        </td>
                    </tr>
                <?php endif; ?>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php
$statusField = null;
foreach ($fields as $field) {
    if ($field['transform_type'] === 'enum') {
        $statusField = $field;
        break;
    }
}
?>

<?php if ($statusField !== null): ?>
    <div class="card">
        <h2>Карта статусов: <?= View::e($statusField['canonical']) ?></h2>
        <p class="muted" style="margin-top:-6px;">
            Откуда приходит значение и в какой канонический статус оно превращается.
            <?php if ($canEdit): ?>Строки можно добавлять и удалять.<?php endif; ?>
        </p>

        <div class="grid cols-2">
            <div>
                <h3>Стадии Битрикс24 → канонический статус</h3>
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>Стадия B24</th><th>Канонический</th><?php if ($canEdit): ?><th></th><?php endif; ?></tr></thead>
                        <tbody>
                        <?php if ($canEdit): ?>
                            <?php foreach ($statusRows as $row): ?>
                                <tr>
                                    <td class="mono"><?= View::e($row['source']) ?></td>
                                    <td><span class="badge running"><?= View::e($row['canonical']) ?></span></td>
                                    <td>
                                        <form class="inline-form" method="post" action="<?= View::e($base) ?>/action"
                                              onsubmit="return confirm('Удалить стадию <?= View::e($row['source']) ?>?');">
                                            <input type="hidden" name="csrf" value="<?= View::e($csrf) ?>">
                                            <input type="hidden" name="action" value="mapping.status.delete">
                                            <input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
                                            <input type="hidden" name="back" value="<?= View::e($base) ?>/fields?entity=<?= View::e($selected) ?>">
                                            <button class="btn small danger" type="submit">×</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <?php foreach ($statusField['enum'] as $row): ?>
                                <tr>
                                    <td class="mono"><?= View::e($row['b24']) ?></td>
                                    <td><span class="badge running"><?= View::e($row['canonical']) ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <?php if ($canEdit): ?>
                    <form method="post" action="<?= View::e($base) ?>/action" style="margin-top: 12px;">
                        <input type="hidden" name="csrf" value="<?= View::e($csrf) ?>">
                        <input type="hidden" name="action" value="mapping.status.add">
                        <input type="hidden" name="kind" value="b24">
                        <input type="hidden" name="back" value="<?= View::e($base) ?>/fields?entity=<?= View::e($selected) ?>">
                        <div class="filters" style="margin-bottom: 0;">
                            <div class="field">
                                <label>Новая стадия B24</label>
                                <input type="text" name="source" placeholder="C2:LOSE" required>
                            </div>
                            <div class="field">
                                <label>Канонический статус</label>
                                <input type="text" name="canonical" placeholder="cancelled" required>
                            </div>
                            <button class="btn small primary" type="submit">Добавить</button>
                        </div>
                    </form>
                <?php endif; ?>
            </div>

            <div>
                <h3>Статусы «Ласточки» → канонический</h3>
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>Статус «Ласточки»</th><th>Канонический</th><?php if ($canEdit): ?><th></th><?php endif; ?></tr></thead>
                        <tbody>
                        <?php if ($canEdit): ?>
                            <?php foreach ($statusRowsLastochka as $row): ?>
                                <tr>
                                    <td class="mono"><?= View::e($row['source']) ?></td>
                                    <td><span class="badge running"><?= View::e($row['canonical']) ?></span></td>
                                    <td>
                                        <form class="inline-form" method="post" action="<?= View::e($base) ?>/action"
                                              onsubmit="return confirm('Удалить статус <?= View::e($row['source']) ?>?');">
                                            <input type="hidden" name="csrf" value="<?= View::e($csrf) ?>">
                                            <input type="hidden" name="action" value="mapping.status.delete">
                                            <input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
                                            <input type="hidden" name="back" value="<?= View::e($base) ?>/fields?entity=<?= View::e($selected) ?>">
                                            <button class="btn small danger" type="submit">×</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <?php foreach ($statusField['enum'] as $row): ?>
                                <tr>
                                    <td class="mono"><?= View::e($row['lastochka']) ?></td>
                                    <td><span class="badge running"><?= View::e($row['canonical']) ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <?php if ($canEdit): ?>
                    <form method="post" action="<?= View::e($base) ?>/action" style="margin-top: 12px;">
                        <input type="hidden" name="csrf" value="<?= View::e($csrf) ?>">
                        <input type="hidden" name="action" value="mapping.status.add">
                        <input type="hidden" name="kind" value="lastochka">
                        <input type="hidden" name="back" value="<?= View::e($base) ?>/fields?entity=<?= View::e($selected) ?>">
                        <div class="filters" style="margin-bottom: 0;">
                            <div class="field">
                                <label>Новый статус «Ласточки»</label>
                                <input type="text" name="source" placeholder="Отменен" required>
                            </div>
                            <div class="field">
                                <label>Канонический статус</label>
                                <input type="text" name="canonical" placeholder="cancelled" required>
                            </div>
                            <button class="btn small primary" type="submit">Добавить</button>
                        </div>
                    </form>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($stages['lastochka_write'] !== []): ?>
            <h3 style="margin-top: 20px;">Обратная запись в «Ласточку»</h3>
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
    <h3>Как это работает</h3>
    <ul class="muted" style="margin: 0; padding-left: 18px; line-height: 1.8;">
        <li><strong>Каноническое поле</strong> — имя внутри модуля; от него не зависят ни B24, ни «Ласточка».</li>
        <li><strong>Битрикс24 / «Ласточка»</strong> — имя поля в каждой системе; через <span class="mono">|</span> указываются синонимы для чтения.</li>
        <li><strong>Преобразование</strong> — что делается со значением при переносе (см. <span class="mono">src/Sync/Transformer.php</span>).</li>
        <li><strong>Запись</strong> — в какие системы поле пишется; «только чтение» — поле приходит, но не перезаписывается.</li>
        <li><strong>Применение</strong> — изменения вступают в силу для новых задач; текущие завершатся по прежнему маппингу.</li>
    </ul>
</div>
<?php include __DIR__ . '/_footer.php';
