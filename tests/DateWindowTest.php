<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Support\DateWindow;

test('DateWindow вычитает секунды, сохраняя офсет', static function (): void {
    $result = DateWindow::subtractSeconds('2026-12-07T15:00:00+03:00', 120);

    TestCase::assertSame('2026-12-07T14:58:00+03:00', $result);
});

test('DateWindow выбирает более позднюю дату', static function (): void {
    $a = '2026-12-07T10:00:00+00:00';
    $b = '2026-12-07T12:00:00+00:00';

    TestCase::assertSame($b, DateWindow::max($a, $b));
    TestCase::assertSame($b, DateWindow::max($b, $a));
    TestCase::assertSame($a, DateWindow::max($a, null));
});
