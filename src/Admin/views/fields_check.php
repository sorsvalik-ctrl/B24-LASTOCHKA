<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Admin\View;

/**
 * Результат сверки маппинга с полями портала Битрикс24.
 *
 * @var list<string> $entities
 * @var string $requested
 * @var list<array<string, mixed>> $results
 * @var string|null $error
 */

$titles = [
    'counterparty' => 'Компания',
    'contact' => 'Контакт',
    'shipment' => 'Отправка',
    'payment' => 'Платёж',
];

$labels = [
    'ok' => ['ok', 'найдено'],
    'missing' => ['error', 'НЕТ на портале'],
    'unknown' => ['blocked', 'не UF-поле'],
    'no-b24' => ['info', 'только «Ласточка»'],
];

include __DIR__ . '/_header.php';
?>
<div class="filters">
    <a class="btn small <?= $requested === '' ? 'primary' : '' ?>" href="<?= View::e($base) ?>/fields/check">Все сущности</a>
    <?php foreach ($entities as $entity): ?>
        <a class="btn small <?= $requested === $entity ? 'primary' : '' ?>"
           href="<?= View::e($base) ?>/fields/check?entity=<?= View::e($entity) ?>">
            <?= View::e($titles[$entity] ?? $entity) ?>
        </a>
    <?php endforeach; ?>
    <a class="btn small" href="<?= View::e($base) ?>/fields" style="margin-left:auto;">← К полям</a>
</div>

<?php if ($error !== null): ?>
    <div class="notice">
        Проверить поля не удалось: <?= View::e($error) ?>
        <div class="muted" style="margin-top: 8px;">
            Проверка обращается к REST Битрикс24 через входящий вебхук
            (<span class="mono">B24_INBOUND_WEBHOOK</span>). Убедитесь, что вебхук настроен
            и портал доступен из контейнера.
        </div>
    </div>
<?php endif; ?>

<?php foreach ($results as $result): ?>
    <div class="card">
        <h2>
            <?= View::e($titles[$result['entity']] ?? $result['entity']) ?>
            <span class="muted" style="font-weight:400; font-size:14px;">· <?= View::e($result['b24_entity']) ?></span>
            <?php if ($result['error'] === null): ?>
                <span class="badge <?= $result['missing'] > 0 ? 'error' : 'ok' ?>" style="margin-left:8px;">
                    <?= $result['missing'] > 0 ? $result['missing'] . ' отсутствует' : 'все поля на месте' ?>
                </span>
            <?php endif; ?>
        </h2>

        <?php if ($result['error'] !== null): ?>
            <div class="empty"><?= View::e($result['error']) ?></div>
        <?php else: ?>
            <p class="muted" style="margin-top:-6px;">
                Проверено <?= $result['total'] ?> полей. Системные поля (ID, TITLE, STAGE_ID) не проверяются —
                они есть всегда; сверяются только <span class="mono">UF_CRM_*</span>.
            </p>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Каноническое поле</th><th>Поле Битрикс24</th><th>Результат</th></tr></thead>
                    <tbody>
                    <?php foreach ($result['fields'] as $row): ?>
                        <?php [$badge, $text] = $labels[$row['status']] ?? ['info', $row['status']]; ?>
                        <tr>
                            <td class="mono"><?= View::e($row['canonical']) ?></td>
                            <td class="mono"><?= View::e($row['field']) ?></td>
                            <td><span class="badge <?= View::e($badge) ?>"><?= View::e($text) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
<?php endforeach; ?>

<div class="card flat">
    <h3>Что означает результат</h3>
    <ul class="muted" style="margin: 0; padding-left: 18px; line-height: 1.8;">
        <li><span class="badge ok">найдено</span> — поле есть на портале, синхронизация получит значение.</li>
        <li><span class="badge error">НЕТ на портале</span> — поле не создано; данные в это поле не попадут.
            Создайте поле в настройках сущности Битрикс24 или исправьте маппинг.</li>
        <li><span class="badge blocked">не UF-поле</span> — системное или нестандартное имя; возможно, сущность отвечает другим набором полей.</li>
        <li><span class="badge info">только «Ласточка»</span> — поля в Битрикс24 нет по определению, проверять нечего.</li>
    </ul>
</div>
<?php include __DIR__ . '/_footer.php';
