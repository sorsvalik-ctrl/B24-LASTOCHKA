<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Admin\View;

/** @var list<array<string, mixed>> $maps */
/** @var list<array<string, mixed>> $conflicts */
/** @var list<array<string, mixed>> $cursors */
/** @var list<array<string, mixed>> $rateLimits */
/** @var list<array<string, mixed>> $snapshots */

include __DIR__ . '/_header.php';
?>
<div class="card">
    <h2>Карта ID (entity_map)</h2>
    <?php if ($maps === []): ?>
        <div class="empty">Соответствий пока нет.</div>
    <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Тип</th><th>B24 ID</th><th>«Ласточка» ID</th><th>Направление</th><th>Источник</th><th>Синхронизировано</th></tr></thead>
                <tbody>
                <?php foreach ($maps as $row): ?>
                    <tr>
                        <td class="mono"><?= View::e($row['entity_type']) ?></td>
                        <td class="mono"><?= View::e((string) ($row['b24_id'] ?? '')) ?></td>
                        <td class="mono"><?= View::e((string) ($row['lastochka_id'] ?? '')) ?></td>
                        <td class="mono muted"><?= View::e((string) ($row['last_direction'] ?? '')) ?></td>
                        <td class="mono muted"><?= View::e((string) ($row['last_source'] ?? '')) ?></td>
                        <td class="nowrap muted"><?= View::e(View::time((string) ($row['last_synced_at'] ?? ''))) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<div class="card" id="conflicts">
    <h2>Конфликты полей (последние 50)</h2>
    <?php if ($conflicts === []): ?>
        <div class="empty">Конфликтов не было.</div>
    <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Время</th><th>Сущность</th><th>B24</th><th>«Ласточка»</th><th>Поле</th><th>Победитель</th><th>Причина</th></tr></thead>
                <tbody>
                <?php foreach ($conflicts as $row): ?>
                    <tr>
                        <td class="nowrap muted"><?= View::e(View::time((string) $row['created_at'])) ?></td>
                        <td class="mono"><?= View::e($row['entity_type']) ?></td>
                        <td class="mono"><?= View::e((string) ($row['b24_id'] ?? '')) ?></td>
                        <td class="mono"><?= View::e((string) ($row['lastochka_id'] ?? '')) ?></td>
                        <td class="mono"><?= View::e($row['field']) ?></td>
                        <td><?= View::e($row['winner']) ?></td>
                        <td class="muted"><?= View::e($row['reason']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<div class="grid cols-2">
    <div class="card">
        <h2>Курсоры pull</h2>
        <?php if ($cursors === []): ?>
            <div class="empty">Не задано.</div>
        <?php else: ?>
            <table>
                <thead><tr><th>Имя</th><th>Значение</th><th>Обновлён</th></tr></thead>
                <tbody>
                <?php foreach ($cursors as $row): ?>
                    <tr>
                        <td class="mono"><?= View::e($row['name']) ?></td>
                        <td class="mono truncate"><?= View::e($row['value']) ?></td>
                        <td class="nowrap muted"><?= View::e(View::ago((string) $row['updated_at'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>

    <div class="card">
        <h2>Общий лимитер Битрикс24 (rate_limits)</h2>
        <?php if ($rateLimits === []): ?>
            <div class="empty">Записей нет.</div>
        <?php else: ?>
            <table>
                <thead><tr><th>Имя</th><th>Следующий запрос через</th><th>Обновлён</th></tr></thead>
                <tbody>
                <?php foreach ($rateLimits as $row): ?>
                    <?php $waitMs = max(0, (int) $row['next_at_ms'] - (int) (microtime(true) * 1000)); ?>
                    <tr>
                        <td class="mono"><?= View::e($row['name']) ?></td>
                        <td class="nowrap"><?= $waitMs > 0 ? $waitMs . ' мс' : 'свободно' ?></td>
                        <td class="nowrap muted"><?= View::e(View::ago((string) $row['updated_at'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</div>

<div class="card">
    <h2>Снимки метрик (для будущих графиков)</h2>
    <div class="muted" style="margin-bottom: 10px;">
        История копится раз в 15 минут; графики появятся отдельным этапом. Здесь — последние снимки.
    </div>
    <?php if ($snapshots === []): ?>
        <div class="empty">Снимков ещё нет. Они появятся после первого запуска <span class="mono">metrics:snapshot</span> из cron.</div>
    <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Время</th><th>pending</th><th>running</th><th>dead</th><th>stuck</th><th>oldest</th><th>events failed</th><th>sync errors</th></tr></thead>
                <tbody>
                <?php foreach ($snapshots as $row): ?>
                    <tr>
                        <td class="nowrap muted"><?= View::e(View::time((string) $row['captured_at'])) ?></td>
                        <td><?= (int) $row['jobs_pending'] ?></td>
                        <td><?= (int) $row['jobs_running'] ?></td>
                        <td><?= (int) $row['jobs_dead'] ?></td>
                        <td><?= (int) $row['jobs_stuck_running'] ?></td>
                        <td><?= $row['oldest_pending_age_seconds'] !== null ? View::e(View::duration((int) $row['oldest_pending_age_seconds'])) : '—' ?></td>
                        <td><?= (int) $row['events_failed'] ?></td>
                        <td><?= (int) $row['sync_errors'] ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
<?php include __DIR__ . '/_footer.php';
