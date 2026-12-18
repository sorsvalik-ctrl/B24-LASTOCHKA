<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Admin\View;

/** @var string $error */
/** @var string $base */
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Вход в панель · Ласточка · Битрикс24</title>
    <link rel="stylesheet" href="<?= View::e($base) ?>/assets/admin.css">
</head>
<body>
<div class="login-wrap">
    <form class="login-card" method="post" action="<?= View::e($base) ?>/login">
        <div class="brand"><span class="brand-dot"></span><?= View::e($brand ?? 'Ласточка · Битрикс24') ?></div>
        <div class="subtitle">Панель интеграции</div>

        <?php if ($error !== ''): ?>
            <div class="flash error"><?= View::e($error) ?></div>
        <?php endif; ?>

        <div class="field">
            <label for="login">Логин</label>
            <input id="login" type="text" name="login" autocomplete="username" required autofocus>
        </div>
        <div class="field">
            <label for="password">Пароль</label>
            <input id="password" type="password" name="password" autocomplete="current-password" required>
        </div>
        <button class="btn primary" type="submit">Войти</button>
    </form>
</div>
</body>
</html>
