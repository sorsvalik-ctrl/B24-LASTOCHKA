<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Admin\View;

/** @var array<string, mixed> $snapshot */
/** @var array{level: string, label: string, reasons: list<string>} $health */
/** @var array<string, mixed> $errors */
/** @var list<array<string, mixed>> $recentLog */
/** @var list<array<string, mixed>> $audit */

$queue = is_array($snapshot['queue'] ?? null) ? $snapshot['queue'] : [];
$events = is_array($snapshot['events'] ?? null) ? $snapshot['events'] : [];
$cursors = is_array($snapshot['cursors'] ?? null) ? $snapshot['cursors'] : [];
$lastSuccess = is_array($snapshot['last_successful_sync'] ?? null) ? $snapshot['last_successful_sync'] : [];
$counts = is_array($errors['counts'] ?? null) ? $errors['counts'] : [];

include __DIR__ . '/_header.php';
?>
<div class="health <?= View::e($health['level']) ?>">
    <div class="lamp"></div>
    <div>
        <div class="health-title"><?= View::e($health['label']) ?></div>
        <?php if ($health['reasons'] !== []): ?>
            <ul>
                <?php foreach ($health['reasons'] as $reason): ?>
                    <li><?= View::e($reason) ?></li>
                <?php endforeach; ?>
            </ul>
        <?php else: ?>
            <div class="muted">Очередь движется, ошибок и зависших задач нет.</div>
        <?php endif; ?>
    </div>
</div>

<div class="grid cols-4" style="margin-top: 20px;">
    <div class="metric <?= (int) ($queue['dead'] ?? 0) > 0 ? 'critical' : 'ok' ?>">
        <div class="label">DLQ / dead</div>
        <div class="value"><?= (int) ($queue['dead'] ?? 0) ?></div>
        <div class="hint"><a href="<?= View::e($base) ?>/jobs?status=dead">открыть</a></div>
    </div>
    <div class="metric">
        <div class="label">В очереди</div>
        <div class="value"><?= (int) ($queue['pending'] ?? 0) ?></div>
        <div class="hint">с повторами: <?= (int) ($queue['pending_with_retries'] ?? 0) ?></div>
    </div>
    <div class="metric <?= (int) ($queue['stuck_running'] ?? 0) > 0 ? 'critical' : '' ?>">
        <div class="label">В работе</div>
        <div class="value"><?= (int) ($queue['running'] ?? 0) ?></div>
        <div class="hint">зависших: <?= (int) ($queue['stuck_running'] ?? 0) ?></div>
    </div>
    <div class="metric">
        <div class="label">Самая старая в очереди</div>
        <div class="value">
            <?= $queue['oldest_pending_age_seconds'] !== null
                ? View::duration((int) $queue['oldest_pending_age_seconds'])
                : '—' ?>
        </div>
        <div class="hint">готово за всё время: <?= (int) ($queue['done'] ?? 0) ?></div>
    </div>
</div>

<div class="grid cols-4 section-gap">
    <div class="metric <?= (int) ($events['failed'] ?? 0) > 0 ? 'warn' : '' ?>">
        <div class="label">События failed</div>
        <div class="value"><?= (int) ($events['failed'] ?? 0) ?></div>
        <div class="hint">без задач: <?= (int) ($events['without_jobs'] ?? 0) ?></div>
    </div>
    <div class="metric">
        <div class="label">События в очереди</div>
        <div class="value"><?= (int) ($events['queued'] ?? 0) ?></div>
        <div class="hint">новых: <?= (int) ($events['new'] ?? 0) ?></div>
    </div>
    <div class="metric">
        <div class="label">Ошибки синхронизации</div>
        <div class="value"><?= (int) ($snapshot['recent_failures'] ?? 0) ?></div>
        <div class="hint"><a href="<?= View::e($base) ?>/errors">разобрать</a></div>
    </div>
    <div class="metric">
        <div class="label">Конфликты полей</div>
        <div class="value"><?= (int) ($snapshot['conflicts'] ?? 0) ?></div>
        <div class="hint"><a href="<?= View::e($base) ?>/map#conflicts">журнал</a></div>
    </div>
</div>

<div class="grid cols-2 section-gap">
    <div class="card">
        <h2>Последняя синхронизация</h2>
        <?php if ($lastSuccess === []): ?>
            <div class="empty">Успешных операций пока нет.</div>
        <?php else: ?>
            <dl class="kv">
                <?php foreach ($lastSuccess as $direction => $at): ?>
                    <dt><?= View::e($direction) ?></dt>
                    <dd><?= View::e(View::time((string) $at)) ?> <span class="muted">(<?= View::e(View::ago((string) $at)) ?>)</span></dd>
                <?php endforeach; ?>
            </dl>
        <?php endif; ?>
        <h3 class="section-gap">Курсоры pull</h3>
        <?php if ($cursors === []): ?>
            <div class="empty">Не задано ни одного курсора.</div>
        <?php else: ?>
            <table>
                <tbody>
                <?php foreach ($cursors as $name => $row): ?>
                    <tr>
                        <td class="mono"><?= View::e($name) ?></td>
                        <td class="mono truncate"><?= View::e(is_array($row) ? (string) ($row['value'] ?? '') : (string) $row) ?></td>
                        <td class="nowrap muted">
                            <?= View::e(is_array($row) ? View::ago((string) ($row['updated_at'] ?? '')) : '') ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>

    <div class="card">
        <h2>Свежие ошибки</h2>
        <?php if (($errors['dead'] ?? []) === [] && ($errors['sync_errors'] ?? []) === []): ?>
            <div class="empty">За последние 24 часа ошибок нет.</div>
        <?php endif; ?>

        <?php foreach (array_slice($errors['dead'] ?? [], 0, 5) as $job): ?>
            <div style="border-bottom:1px solid var(--line-soft); padding:8px 0;">
                <span class="badge dead">DLQ</span>
                <a href="<?= View::e($base) ?>/jobs/<?= (int) $job['id'] ?>">#<?= (int) $job['id'] ?></a>
                <span class="mono muted"><?= View::e($job['job_type']) ?></span>
                <div class="muted truncate" title="<?= View::e($job['last_error'] ?? '') ?>">
                    <?= View::e((string) ($job['last_error'] ?? '')) ?>
                </div>
            </div>
        <?php endforeach; ?>

        <?php foreach (array_slice($errors['sync_errors'] ?? [], 0, 5) as $row): ?>
            <div style="border-bottom:1px solid var(--line-soft); padding:8px 0;">
                <span class="badge error">sync</span>
                <span class="mono"><?= View::e($row['direction']) ?> · <?= View::e($row['action']) ?></span>
                <span class="muted">· <?= (int) $row['cnt'] ?> раз</span>
                <div class="muted truncate" title="<?= View::e($row['message'] ?? '') ?>">
                    <?= View::e((string) ($row['message'] ?? '')) ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</div>

<div class="grid cols-2 section-gap">
    <div class="card">
        <h2>Последние операции синхронизации</h2>
        <?php if ($recentLog === []): ?>
            <div class="empty">Журнал пуст.</div>
        <?php else: ?>
            <table>
                <thead><tr><th>Время</th><th>Направление</th><th>Действие</th><th>Результат</th></tr></thead>
                <tbody>
                <?php foreach ($recentLog as $row): ?>
                    <tr>
                        <td class="nowrap muted"><?= View::e(View::time((string) $row['created_at'])) ?></td>
                        <td class="mono"><?= View::e($row['direction']) ?></td>
                        <td><?= View::e($row['action']) ?></td>
                        <td><span class="badge <?= View::e($row['result'] === 'ok' ? 'ok' : ($row['result'] === 'error' ? 'error' : 'skipped')) ?>">
                            <?= View::e($row['result']) ?></span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>

    <div class="card">
        <h2>Действия операторов</h2>
        <?php if ($audit === []): ?>
            <div class="empty">Действий из панели ещё не было.</div>
        <?php else: ?>
            <table>
                <thead><tr><th>Время</th><th>Кто</th><th>Действие</th><th>Результат</th></tr></thead>
                <tbody>
                <?php foreach ($audit as $row): ?>
                    <tr>
                        <td class="nowrap muted"><?= View::e(View::time((string) $row['created_at'])) ?></td>
                        <td><?= View::e($row['actor']) ?></td>
                        <td class="mono"><?= View::e($row['action']) ?><?= $row['target'] !== null ? ' #' . View::e((string) $row['target']) : '' ?></td>
                        <td><span class="badge <?= View::e($row['result']) ?>"><?= View::e($row['result']) ?></span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</div>
<?php include __DIR__ . '/_footer.php';
