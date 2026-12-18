<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Admin\View;

/** @var array<string, string> $filters */
/** @var array{rows: list<array<string, mixed>>, total: int, page: int, pages: int} $result */
/** @var array<string, string> $lastSuccess */

$query = static function (array $override) use ($filters): string {
    $params = array_merge($filters, $override);
    $params = array_filter($params, static fn ($v): bool => $v !== '' && $v !== 0 && $v !== '0');

    return $params === [] ? '' : '?' . http_build_query($params);
};

include __DIR__ . '/_header.php';
?>
<div class="grid cols-2" style="margin-bottom: 16px;">
    <div class="metric">
        <div class="label">B24 → «Ласточка»</div>
        <div class="value" style="font-size: 16px;">
            <?= View::e(isset($lastSuccess['b24_to_lastochka']) ? View::time($lastSuccess['b24_to_lastochka']) : '—') ?>
        </div>
        <div class="hint">последняя успешная операция</div>
    </div>
    <div class="metric">
        <div class="label">«Ласточка» → B24</div>
        <div class="value" style="font-size: 16px;">
            <?= View::e(isset($lastSuccess['lastochka_to_b24']) ? View::time($lastSuccess['lastochka_to_b24']) : '—') ?>
        </div>
        <div class="hint">последняя успешная операция</div>
    </div>
</div>

<div class="card flat">
    <form class="filters" method="get" action="<?= View::e($base) ?>/sync">
        <div class="field">
            <label for="result">Результат</label>
            <select id="result" name="result">
                <option value="">Все результаты</option>
                <?php foreach (['ok' => 'Успешно (ok)', 'skipped' => 'Пропущено (skipped)', 'error' => 'Ошибка (error)'] as $value => $label): ?>
                    <option value="<?= View::e($value) ?>" <?= $filters['result'] === $value ? 'selected' : '' ?>><?= View::e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="direction">Направление</label>
            <select id="direction" name="direction">
                <option value="">Оба</option>
                <?php foreach (['b24_to_lastochka' => 'B24 → «Ласточка»', 'lastochka_to_b24' => '«Ласточка» → B24'] as $value => $label): ?>
                    <option value="<?= View::e($value) ?>" <?= $filters['direction'] === $value ? 'selected' : '' ?>><?= View::e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button class="btn primary" type="submit">Фильтровать</button>
        <a class="btn" href="<?= View::e($base) ?>/sync?result=ok">Только успешные</a>
        <a class="btn" href="<?= View::e($base) ?>/sync">Сбросить</a>
    </form>

    <div class="table-wrap">
        <table>
            <thead>
            <tr><th>Время</th><th>Направление</th><th>Сущность</th><th>B24 ID</th><th>«Ласточка» ID</th><th>Действие</th><th>Результат</th><th>Сообщение</th></tr>
            </thead>
            <tbody>
            <?php if ($result['rows'] === []): ?>
                <tr><td colspan="8" class="empty">Записей нет.</td></tr>
            <?php endif; ?>
            <?php foreach ($result['rows'] as $row): ?>
                <tr>
                    <td class="nowrap muted"><?= View::e(View::time((string) $row['created_at'])) ?></td>
                    <td class="mono"><?= View::e($row['direction']) ?></td>
                    <td class="mono"><?= View::e($row['entity_type']) ?></td>
                    <td class="mono"><?= View::e((string) ($row['b24_id'] ?? '')) ?></td>
                    <td class="mono"><?= View::e((string) ($row['lastochka_id'] ?? '')) ?></td>
                    <td><?= View::e($row['action']) ?></td>
                    <td><span class="badge <?= View::e($row['result'] === 'ok' ? 'ok' : ($row['result'] === 'error' ? 'error' : 'skipped')) ?>"><?= View::e($row['result']) ?></span></td>
                    <td class="truncate" title="<?= View::e((string) ($row['message'] ?? '')) ?>"><?= View::e((string) ($row['message'] ?? '')) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <?php if ($result['pages'] > 1): ?>
        <div class="pager">
            <?php if ($result['page'] > 1): ?>
                <a class="btn small" href="<?= View::e($base) ?>/sync<?= View::e($query(['page' => $result['page'] - 1])) ?>">← Назад</a>
            <?php endif; ?>
            <span>Страница <?= $result['page'] ?> из <?= $result['pages'] ?> (всего <?= $result['total'] ?>)</span>
            <?php if ($result['page'] < $result['pages']): ?>
                <a class="btn small" href="<?= View::e($base) ?>/sync<?= View::e($query(['page' => $result['page'] + 1])) ?>">Вперед →</a>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>
<?php include __DIR__ . '/_footer.php';
