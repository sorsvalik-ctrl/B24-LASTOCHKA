<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Admin\View;

/** @var list<array<string, mixed>> $locks */
/** @var list<array<string, mixed>> $running */

$expired = array_values(array_filter($locks, static fn (array $row): bool => (int) $row['active'] === 0));

include __DIR__ . '/_header.php';
?>
<div class="grid cols-3" style="margin-bottom: 20px;">
    <div class="metric">
        <div class="label">Активные блокировки</div>
        <div class="value"><?= count($locks) - count($expired) ?></div>
        <div class="hint">синхронизация сущностей</div>
    </div>
    <div class="metric <?= $expired !== [] ? 'warn' : '' ?>">
        <div class="label">Просроченные</div>
        <div class="value"><?= count($expired) ?></div>
        <div class="hint">можно безопасно освободить</div>
    </div>
    <div class="metric">
        <div class="label">Задач в работе</div>
        <div class="value"><?= count($running) ?></div>
        <div class="hint">держат lease воркеры</div>
    </div>
</div>

<?php if ($expired !== []): ?>
    <div class="notice">
        Просроченных блокировок: <?= count($expired) ?>. Они больше не защищают сущность и только мешают синхронизации.
        <form class="inline-form" method="post" action="<?= View::e($base) ?>/action"
              onsubmit="return confirm('Удалить все просроченные блокировки?');">
            <input type="hidden" name="csrf" value="<?= View::e($csrf) ?>">
            <input type="hidden" name="action" value="locks.release_expired">
            <input type="hidden" name="back" value="<?= View::e($base) ?>/locks">
            <button class="btn small primary" type="submit">Освободить просроченные</button>
        </form>
    </div>
<?php endif; ?>

<div class="card">
    <h2>Блокировки сущностей (sync_locks)</h2>
    <?php if ($locks === []): ?>
        <div class="empty">Блокировок нет.</div>
    <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Сущность</th><th>Владелец</th><th>Активна</th><th>Истекает</th><th>Взята</th></tr></thead>
                <tbody>
                <?php foreach ($locks as $row): ?>
                    <tr>
                        <td class="mono"><?= View::e($row['name']) ?></td>
                        <td class="mono truncate"><?= View::e($row['owner']) ?></td>
                        <td>
                            <?php if ((int) $row['active'] === 1): ?>
                                <span class="badge done">да</span>
                            <?php else: ?>
                                <span class="badge error">просрочена</span>
                            <?php endif; ?>
                        </td>
                        <td class="nowrap muted"><?= View::e(View::time((string) $row['expires_at'])) ?>
                            <span class="muted">(<?= View::e(View::ago((string) $row['expires_at'])); ?>)</span></td>
                        <td class="nowrap muted"><?= View::e(View::time((string) $row['acquired_at'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<div class="card">
    <h2>Задачи в работе (lease очереди)</h2>
    <?php if ($running === []): ?>
        <div class="empty">Ни одна задача сейчас не выполняется.</div>
    <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead><tr><th>ID</th><th>Тип</th><th>Попытка</th><th>Воркер</th><th>Lease до</th><th>Heartbeat</th><th>Статус lease</th></tr></thead>
                <tbody>
                <?php foreach ($running as $row): ?>
                    <tr>
                        <td class="mono"><a href="<?= View::e($base) ?>/jobs/<?= (int) $row['id'] ?>">#<?= (int) $row['id'] ?></a></td>
                        <td class="mono"><?= View::e($row['job_type']) ?></td>
                        <td class="nowrap"><?= (int) $row['attempts'] ?>/<?= (int) $row['max_attempts'] ?></td>
                        <td class="mono truncate"><?= View::e((string) ($row['locked_by'] ?? '—')) ?></td>
                        <td class="nowrap muted"><?= View::e(View::time((string) ($row['locked_until'] ?? ''))) ?></td>
                        <td class="nowrap muted"><?= View::e(View::ago((string) ($row['heartbeat_at'] ?? ''))) ?></td>
                        <td>
                            <?php if ((int) $row['active'] === 1): ?>
                                <span class="badge running">активен</span>
                            <?php else: ?>
                                <span class="badge error">истёк — ждёт reclaim</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
<?php include __DIR__ . '/_footer.php';
