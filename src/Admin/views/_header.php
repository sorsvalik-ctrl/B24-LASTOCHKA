<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Admin\View;

/** @var string $base */
/** @var string $brand */
/** @var \Firmova\LastochkaB24\Admin\AdminUser $user */
/** @var string $csrf */
/** @var string $navKey */
/** @var array{message: string, type: string}|null $flash */

$nav = [
    'dashboard' => ['', 'Обзор'],
    'jobs' => ['/jobs', 'Очередь'],
    'errors' => ['/errors', 'Ошибки'],
    'locks' => ['/locks', 'Блокировки'],
    'sync' => ['/sync', 'Успешные'],
    'map' => ['/map', 'Карта ID'],
    'fields' => ['/fields', 'Поля'],
];
$active = (string) ($navKey ?? '');
?>
<header class="topbar">
  <div class="topbar-inner" style="display:flex; align-items:center; justify-content:space-between; gap:16px;">
    <div class="brand"><span class="brand-dot"></span><?= View::e($brand) ?></div>
    <div class="userbox">
        <span><?= View::e($user->login) ?></span>
        <span class="role-badge <?= $user->role === 'admin' ? 'admin' : '' ?>">
            <?= $user->role === 'admin' ? 'администратор' : 'интеграция' ?>
        </span>
        <form class="inline-form" method="post" action="<?= View::e($base) ?>/logout">
            <button class="btn small" type="submit">Выйти</button>
        </form>
    </div>
  </div>
</header>
<nav class="nav"><div class="nav-inner">
    <?php foreach ($nav as $key => [$path, $label]): ?>
        <a href="<?= View::e($base . $path) ?>"
           class="<?= $key === $active ? 'active' : '' ?>"><?= View::e($label) ?></a>
    <?php endforeach; ?>
</div></nav>
<main class="page">
<?php if (is_array($flash)): ?>
    <div class="flash <?= View::e($flash['type']) ?>"><?= View::e($flash['message']) ?></div>
<?php endif; ?>
    <h1><?= View::e($title) ?></h1>
    <?php if (($subtitle ?? '') !== ''): ?>
        <div class="subtitle"><?= View::e($subtitle) ?></div>
    <?php endif; ?>
</main>
