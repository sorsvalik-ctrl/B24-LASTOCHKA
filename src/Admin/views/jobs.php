<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Admin\View;

/** @var array<string, string> $filters */
/** @var array{rows: list<array<string, mixed>>, total: int, page: int, pages: int} $result */
/** @var list<string> $jobTypes */
/** @var array<string, int> $stats */

$statuses = ['' => 'Все статусы', 'pending' => 'Ожидают', 'running' => 'В работе', 'done' => 'Готово', 'dead' => 'DLQ'];

$query = static function (array $override) use ($filters): string {
    $params = array_merge($filters, $override);
    $params = array_filter($params, static fn ($v): bool => $v !== '' && $v !== 0 && $v !== '0');

    return $params === [] ? '' : '?' . http_build_query($params);
};

include __DIR__ . '/_header.php';
?>
<div class="grid cols-4" style="margin-bottom: 16px;">
    <div class="metric"><div class="label">Ожидают</div><div class="value"><?= (int) ($stats['pending'] ?? 0) ?></div></div>
    <div class="metric"><div class="label">В работе</div><div class="value"><?= (int) ($stats['running'] ?? 0) ?></div></div>
    <div class="metric"><div class="label">Готово</div><div class="value"><?= (int) ($stats['done'] ?? 0) ?></div></div>
    <div class="metric <?= (int) ($stats['dead'] ?? 0) > 0 ? 'critical' : '' ?>"><div class="label">DLQ</div><div class="value"><?= (int) ($stats['dead'] ?? 0) ?></div></div>
</div>

<div class="card flat">
    <form class="filters" method="get" action="<?= View::e($base) ?>/jobs">
        <div class="field">
            <label for="status">Статус</label>
            <select id="status" name="status">
                <?php foreach ($statuses as $value => $label): ?>
                    <option value="<?= View::e($value) ?>" <?= $filters['status'] === $value ? 'selected' : '' ?>>
                        <?= View::e($label) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="job_type">Тип задачи</label>
            <select id="job_type" name="job_type">
                <option value="">Все типы</option>
                <?php foreach ($jobTypes as $type): ?>
                    <option value="<?= View::e($type) ?>" <?= $filters['job_type'] === $type ? 'selected' : '' ?>>
                        <?= View::e($type) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="q">Поиск</label>
            <input id="q" type="text" name="q" value="<?= View::e($filters['q']) ?>"
                   placeholder="ID задачи, event_id или dedupe_key">
        </div>
        <button class="btn primary" type="submit">Фильтровать</button>
        <a class="btn" href="<?= View::e($base) ?>/jobs">Сбросить</a>
    </form>

    <?php if ($filters['status'] === 'dead' && $result['total'] > 0): ?>
        <div class="notice">
            В DLQ <?= $result['total'] ?> задач. Повтор неоднозначных CREATE может создать дубль в «Ласточке» —
            такие задачи повторяются только через «force» и только администратором.
            <form class="inline-form" method="post" action="<?= View::e($base) ?>/action"
                  onsubmit="return confirm('Повторить все dead-задачи?<?= $user->canForce() ? '' : '' ?>');">
                <input type="hidden" name="csrf" value="<?= View::e($csrf) ?>">
                <input type="hidden" name="action" value="jobs.retry_all">
                <input type="hidden" name="back" value="<?= View::e($base) ?>/jobs?status=dead">
                <button class="btn small primary" type="submit">Повторить все</button>
            </form>
        </div>
    <?php endif; ?>

    <div class="table-wrap">
        <table>
            <thead>
            <tr>
                <th>ID</th>
                <th>Тип</th>
                <th>Статус</th>
                <th>Попытки</th>
                <th>След. попытка</th>
                <th>Воркер / lease</th>
                <th>Ошибка</th>
                <th>Обновлена</th>
                <th></th>
            </tr>
            </thead>
            <tbody>
            <?php if ($result['rows'] === []): ?>
                <tr><td colspan="9" class="empty">Задач по этим фильтрам нет.</td></tr>
            <?php endif; ?>
            <?php foreach ($result['rows'] as $job): ?>
                <?php $id = (int) $job['id']; ?>
                <tr>
                    <td class="mono"><a href="<?= View::e($base) ?>/jobs/<?= $id ?>">#<?= $id ?></a></td>
                    <td class="mono"><?= View::e($job['job_type']) ?></td>
                    <td><span class="badge <?= View::e($job['status']) ?>"><?= View::e($job['status']) ?></span></td>
                    <td class="nowrap"><?= (int) $job['attempts'] ?>/<?= (int) $job['max_attempts'] ?></td>
                    <td class="nowrap muted"><?= View::e(View::ago((string) $job['available_at'])) ?></td>
                    <td class="mono muted">
                        <?php if ($job['locked_by'] !== null): ?>
                            <?= View::e($job['locked_by']) ?><br>
                            до <?= View::e(View::time((string) $job['locked_until'])) ?>
                        <?php else: ?>
                            —
                        <?php endif; ?>
                    </td>
                    <td class="truncate" title="<?= View::e((string) ($job['last_error'] ?? '')) ?>">
                        <?= View::e((string) ($job['last_error'] ?? '')) ?>
                    </td>
                    <td class="nowrap muted"><?= View::e(View::ago((string) $job['updated_at'])) ?></td>
                    <td class="nowrap">
                        <div class="actions">
                            <?php if (in_array($job['status'], ['dead', 'pending'], true)): ?>
                                <form class="inline-form" method="post" action="<?= View::e($base) ?>/action"
                                      onsubmit="return confirm('Вернуть задачу #<?= $id ?> в очередь?');">
                                    <input type="hidden" name="csrf" value="<?= View::e($csrf) ?>">
                                    <input type="hidden" name="action" value="job.retry">
                                    <input type="hidden" name="id" value="<?= $id ?>">
                                    <input type="hidden" name="back" value="<?= View::e($base) ?>/jobs<?= View::e($query([])) ?>">
                                    <button class="btn small" type="submit">Повторить</button>
                                </form>
                                <?php if ($job['status'] === 'dead' && $user->canForce()): ?>
                                    <form class="inline-form" method="post" action="<?= View::e($base) ?>/action"
                                          onsubmit="return confirm('Повторить задачу #<?= $id ?> с force? Возможен дубль в «Ласточке».');">
                                        <input type="hidden" name="csrf" value="<?= View::e($csrf) ?>">
                                        <input type="hidden" name="action" value="job.retry">
                                        <input type="hidden" name="id" value="<?= $id ?>">
                                        <input type="hidden" name="force" value="1">
                                        <input type="hidden" name="back" value="<?= View::e($base) ?>/jobs<?= View::e($query([])) ?>">
                                        <button class="btn small danger" type="submit">force</button>
                                    </form>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <?php if ($result['pages'] > 1): ?>
        <div class="pager">
            <?php if ($result['page'] > 1): ?>
                <a class="btn small" href="<?= View::e($base) ?>/jobs<?= View::e($query(['page' => $result['page'] - 1])) ?>">← Назад</a>
            <?php endif; ?>
            <span>Страница <?= $result['page'] ?> из <?= $result['pages'] ?> (всего <?= $result['total'] ?>)</span>
            <?php if ($result['page'] < $result['pages']): ?>
                <a class="btn small" href="<?= View::e($base) ?>/jobs<?= View::e($query(['page' => $result['page'] + 1])) ?>">Вперед →</a>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>
<?php include __DIR__ . '/_footer.php';
