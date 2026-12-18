<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Admin\View;

/** @var int $hours */
/** @var array<string, mixed> $errors */
/** @var array{rows: list<array<string, mixed>>, total: int, page: int, pages: int} $failedEvents */

$counts = is_array($errors['counts'] ?? null) ? $errors['counts'] : [];
$windows = [1 => '1 час', 24 => '24 часа', 168 => '7 дней', 720 => '30 дней'];

include __DIR__ . '/_header.php';
?>
<div class="filters">
    <?php foreach ($windows as $value => $label): ?>
        <a class="btn small <?= $hours === $value ? 'primary' : '' ?>"
           href="<?= View::e($base) ?>/errors?hours=<?= $value ?>"><?= View::e($label) ?></a>
    <?php endforeach; ?>
</div>

<div class="grid cols-3" style="margin-bottom: 20px;">
    <div class="metric <?= (int) ($counts['dead'] ?? 0) > 0 ? 'critical' : '' ?>">
        <div class="label">В DLQ (всего)</div>
        <div class="value"><?= (int) ($counts['dead'] ?? 0) ?></div>
        <div class="hint">повтор — на странице <a href="<?= View::e($base) ?>/jobs?status=dead">DLQ</a></div>
    </div>
    <div class="metric <?= (int) ($counts['failed_events'] ?? 0) > 0 ? 'warn' : '' ?>">
        <div class="label">Событий failed</div>
        <div class="value"><?= (int) ($counts['failed_events'] ?? 0) ?></div>
        <div class="hint">не обработаны входящим вебхуком</div>
    </div>
    <div class="metric <?= (int) ($counts['sync_errors'] ?? 0) > 0 ? 'warn' : '' ?>">
        <div class="label">Ошибки синхронизации</div>
        <div class="value"><?= (int) ($counts['sync_errors'] ?? 0) ?></div>
        <div class="hint">за <?= View::e($windows[$hours] ?? '24 часа') ?></div>
    </div>
</div>

<div class="card">
    <h2>Задачи в DLQ</h2>
    <?php if (($errors['dead'] ?? []) === []): ?>
        <div class="empty">DLQ пуст.</div>
    <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead><tr><th>ID</th><th>Тип</th><th>Попытки</th><th>Ошибка</th><th>Когда</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($errors['dead'] as $job): ?>
                    <?php $id = (int) $job['id']; ?>
                    <tr>
                        <td class="mono"><a href="<?= View::e($base) ?>/jobs/<?= $id ?>">#<?= $id ?></a></td>
                        <td class="mono"><?= View::e($job['job_type']) ?></td>
                        <td class="nowrap"><?= (int) $job['attempts'] ?>/<?= (int) $job['max_attempts'] ?></td>
                        <td class="truncate" title="<?= View::e((string) $job['last_error']) ?>"><?= View::e((string) $job['last_error']) ?></td>
                        <td class="nowrap muted"><?= View::e(View::ago((string) $job['updated_at'])) ?></td>
                        <td>
                            <form class="inline-form" method="post" action="<?= View::e($base) ?>/action"
                                  onsubmit="return confirm('Вернуть задачу #<?= $id ?> в очередь?');">
                                <input type="hidden" name="csrf" value="<?= View::e($csrf) ?>">
                                <input type="hidden" name="action" value="job.retry">
                                <input type="hidden" name="id" value="<?= $id ?>">
                                <input type="hidden" name="back" value="<?= View::e($base) ?>/errors?hours=<?= $hours ?>">
                                <button class="btn small" type="submit">Повторить</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<div class="card">
    <h2>Повторяющиеся ошибки задач</h2>
    <?php if (($errors['job_errors'] ?? []) === []): ?>
        <div class="empty">Ошибок задач за период нет.</div>
    <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Раз</th><th>Тип</th><th>Ошибка</th><th>Последняя</th></tr></thead>
                <tbody>
                <?php foreach ($errors['job_errors'] as $row): ?>
                    <tr>
                        <td class="nowrap"><strong><?= (int) $row['cnt'] ?></strong></td>
                        <td class="mono"><?= View::e($row['job_type']) ?></td>
                        <td class="truncate" title="<?= View::e((string) $row['last_error']) ?>"><?= View::e((string) $row['last_error']) ?></td>
                        <td class="nowrap muted"><?= View::e(View::ago((string) $row['last_at'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<div class="card">
    <h2>Ошибки синхронизации</h2>
    <?php if (($errors['sync_errors'] ?? []) === []): ?>
        <div class="empty">Ошибок синхронизации за период нет.</div>
    <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Раз</th><th>Направление</th><th>Действие</th><th>Сообщение</th><th>Последняя</th></tr></thead>
                <tbody>
                <?php foreach ($errors['sync_errors'] as $row): ?>
                    <tr>
                        <td class="nowrap"><strong><?= (int) $row['cnt'] ?></strong></td>
                        <td class="mono"><?= View::e($row['direction']) ?></td>
                        <td><?= View::e($row['action']) ?></td>
                        <td class="truncate" title="<?= View::e((string) ($row['message'] ?? '')) ?>"><?= View::e((string) ($row['message'] ?? '')) ?></td>
                        <td class="nowrap muted"><?= View::e(View::ago((string) $row['last_at'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<div class="card">
    <h2>События со статусом failed</h2>
    <?php if ($failedEvents['rows'] === []): ?>
        <div class="empty">Таких событий нет.</div>
    <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead><tr><th>ID</th><th>Источник</th><th>Тип</th><th>Сущность</th><th>Ошибка</th><th>Получено</th></tr></thead>
                <tbody>
                <?php foreach ($failedEvents['rows'] as $row): ?>
                    <tr>
                        <td class="mono">#<?= (int) $row['id'] ?></td>
                        <td class="mono"><?= View::e($row['source']) ?></td>
                        <td class="mono"><?= View::e($row['event_type']) ?></td>
                        <td class="mono"><?= View::e((string) ($row['entity_type'] ?? '')) ?> <?= View::e((string) ($row['entity_id'] ?? '')) ?></td>
                        <td class="truncate" title="<?= View::e((string) ($row['error'] ?? '')) ?>"><?= View::e((string) ($row['error'] ?? '')) ?></td>
                        <td class="nowrap muted"><?= View::e(View::ago((string) $row['received_at'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="muted" style="margin-top: 8px;">
            Показаны последние <?= count($failedEvents['rows']) ?> из <?= $failedEvents['total'] ?>.
        </div>
    <?php endif; ?>
</div>
<?php include __DIR__ . '/_footer.php';
