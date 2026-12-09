<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';
require __DIR__ . '/TestCase.php';

foreach (glob(__DIR__ . '/Support/*.php') ?: [] as $file) {
    require $file;
}

foreach (glob(__DIR__ . '/*Test.php') ?: [] as $file) {
    require $file;
}

exit(TestCase::run());
