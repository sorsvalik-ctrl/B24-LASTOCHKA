<?php

declare(strict_types=1);

/**
 * Соответствие статусов отправки и стадий сделки.
 *
 * Воронка «Отправки»: CATEGORY_ID = 2, стадии C2:NEW / C2:EXECUTING / C2:WON.
 *
 * Возвраты — это отдельные заказы, которые передаются как новые.
 * Для связи с завершённым заказом используется `relatedShipmentId`.
 */
return [
    'b24' => [
        'C2:NEW' => 'new',
        'C2:EXECUTING' => 'in_transit',
        'C2:WON' => 'completed',
        // C2:LOSE («Отменен») не маппится: отмена в B24 не меняет статус «Ласточки».
    ],

    'lastochka' => [
        'Новый' => 'new',
        'В Пути' => 'in_transit',
        'Завершен' => 'completed',
        // Кодовые варианты — на случай, если API отдаёт коды, а не подписи.
        'new' => 'new',
        'in_transit' => 'in_transit',
        'completed' => 'completed',
    ],

    'lastochka_write' => [
        'new' => 'Новый',
        'in_transit' => 'В Пути',
        'completed' => 'Завершен',
    ],
];
