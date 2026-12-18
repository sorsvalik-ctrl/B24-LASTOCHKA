<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Admin\View;

/** @var array<string, mixed> $job */
/** @var array<string, mixed> $payload */
/** @var bool $raw */
/** @var array<string, mixed>|null $event */
/** @var list<array<string, mixed>> $audit */

$id = (int) $job['id'];
$backToList = $base . '/jobs';

include __DIR__ . '/_header.php';
?>
<div class="card">
    <div class="actions" style="margin-bottom: 16px;">
        <a class="btn" href="<?= View::e($base) ?>/jobs">← К очереди</a>
        <span class="badge <?= View::e($job['status']) ?>"><?= View::e($job['status']) ?></span>
        <span class="mono muted"><?= View::e($job['job_type']) ?></span>

        <?php if (in_array($job['status'], ['dead', 'pending'], true)): ?>
            <form class="inline-form" method="post" action="<?= View::e($base) ?>/action"
                  onsubmit="return confirm('Вернуть задачу #<?= $id ?> в очередь?');">
                <input type="hidden" name="csrf" value="<?= View::e($csrf) ?>">
                <input type="hidden" name="action" value="job.retry">
                <input type="hidden" name="id" value="<?= $id ?>">
                <input type="hidden" name="back" value="<?= View::e($base) ?>/jobs/<?= $id ?>">
                <button class="btn small primary" type="submit">Повторить</button>
            </form>
        <?php endif; ?>

        <?php if ($job['status'] !== 'dead' && $job['status'] !== 'done'): ?>
            <form class="inline-form" method="post" action="<?= View::e($base) ?>/action"
                  onsubmit="return confirm('Отправить задачу #<?= $id ?> в DLQ?');">
                <input type="hidden" name="csrf" value="<?= View::e($csrf) ?>">
                <input type="hidden" name="action" value="job.kill">
                <input type="hidden" name="id" value="<?= $id ?>">
                <input type="hidden" name="back" value="<?= View::e($base) ?>/jobs/<?= $id ?>">
                <button class="btn small danger" type="submit">В DLQ</button>
            </form>
        <?php endif; ?>
    </div>

    <dl class="kv">
        <dt>ID задачи</dt><dd class="mono">#<?= $id ?></dd>
        <dt>Тип</dt><dd class="mono"><?= View::e($job['job_type']) ?></dd>
        <dt>Очередь</dt><dd class="mono"><?= View::e($job['queue'] ?? 'default') ?></dd>
        <dt>Статус</dt><dd><?= View::e($job['status']) ?></dd>
        <dt>Попытки</dt><dd><?= (int) $job['attempts'] ?> из <?= (int) $job['max_attempts'] ?></dd>
        <dt>Доступна</dt><dd><?= View::e(View::time((string) $job['available_at'])) ?> <span class="muted">(<?= View::e(View::ago((string) $job['available_at'])) ?>)</span></dd>
        <dt>Создана</dt><dd><?= View::e(View::time((string) $job['created_at'])) ?></dd>
        <dt>Обновлена</dt><dd><?= View::e(View::time((string) $job['updated_at'])) ?></dd>
        <dt>Завершена</dt><dd><?= View::e(View::time((string) ($job['finished_at'] ?? ''))) ?></dd>
        <dt>Воркер</dt><dd class="mono"><?= View::e((string) ($job['locked_by'] ?? '—')) ?></dd>
        <dt>Lease до</dt><dd><?= View::e(View::time((string) ($job['locked_until'] ?? ''))) ?></dd>
        <dt>Heartbeat</dt><dd><?= View::e(View::time((string) ($job['heartbeat_at'] ?? ''))) ?></dd>
        <dt>Связь с событием</dt>
        <dd class="mono">
            <?php if ($event !== null): ?>
                <a href="<?= View::e($base) ?>/errors">event #<?= (int) $event['id'] ?></a>
                · <?= View::e($event['event_type']) ?>
                · <span class="badge <?= View::e($event['status']) ?>"><?= View::e($event['status']) ?></span>
            <?php else: ?>
                —
            <?php endif; ?>
        </dd>
        <dt>dedupe_key</dt><dd class="mono"><?= View::e((string) ($job['dedupe_key'] ?? '—')) ?></dd>
    </dl>
</div>

<?php if (!empty($job['last_error'])): ?>
    <div class="card">
        <h2>Ошибка</h2>
        <pre><?= View::e((string) $job['last_error']) ?></pre>
    </div>
<?php endif; ?>

<div class="card">
    <h2>Payload <?= $raw ? '— открытый' : '— маскированный' ?></h2>
    <?php if ($raw): ?>
        <p><a class="btn small" href="<?= View::e($base) ?>/jobs/<?= $id ?>">Скрыть персональные данные</a></p>
    <?php elseif ($user->canSeeRawPayload()): ?>
        <p><a class="btn small" href="<?= View::e($base) ?>/jobs/<?= $id ?>?raw=1">Показать как есть</a>
            <span class="muted">(персональные данные — только для внутренней диагностики)</span></p>
    <?php endif; ?>
    <pre><?= View::e((string) json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></pre>
</div>

<div class="card">
    <h2>Действия по этой задаче</h2>
    <?php $actions = array_values(array_filter($audit, static fn (array $row): bool => (string) $row['target'] === (string) $id)); ?>
    <?php if ($actions === []): ?>
        <div class="empty">Действий пока не было.</div>
    <?php else: ?>
        <table>
            <thead><tr><th>Время</th><th>Кто</th><th>Действие</th><th>Результат</th><th>Сообщение</th></tr></thead>
            <tbody>
            <?php foreach ($actions as $row): ?>
                <tr>
                    <td class="nowrap muted"><?= View::e(View::time((string) $row['created_at'])) ?></td>
                    <td><?= View::e($row['actor']) ?></td>
                    <td class="mono"><?= View::e($row['action']) ?></td>
                    <td><span class="badge <?= View::e($row['result']) ?>"><?= View::e($row['result']) ?></span></td>
                    <td class="muted"><?= View::e((string) ($row['message'] ?? '')) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>
<?php include __DIR__ . '/_footer.php';
