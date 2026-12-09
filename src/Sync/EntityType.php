<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Sync;

final class EntityType
{
    public const COUNTERPARTY = 'counterparty';
    public const CONTACT = 'contact';
    public const SHIPMENT = 'shipment';
    public const PAYMENT = 'payment';

    /**
     * Обратная совместимость: раньше сущность называлась order.
     */
    public const ORDER = self::SHIPMENT;

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return [self::COUNTERPARTY, self::CONTACT, self::SHIPMENT, self::PAYMENT];
    }
}
