<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Storage\Repository;

/**
 * Попытка изменить состояние задачи без действительного fencing token.
 *
 * Это программная ошибка вызывающего кода: heartbeat()/complete()/fail()/
 * kill() не имеют «небезопасного» режима совместимости. NULL, пустая строка
 * и строка из пробелов отклоняются до выполнения SQL.
 */
final class InvalidLeaseTokenException extends \InvalidArgumentException
{
}
