<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Sync;

/**
 * Блокировка сущности потеряна: истёк TTL, её перехватил другой процесс или
 * владелец изменился. Дальнейшие внешние мутации запрещены; блокировку
 * нового владельца освобождать нельзя.
 */
final class LockLostException extends SyncException
{
}
