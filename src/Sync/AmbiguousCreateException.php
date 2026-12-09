<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Sync;

/**
 * Результат CREATE неизвестен: внешний сервер мог создать сущность, но
 * ответ потерян, а reconciliation не нашёл её по стабильному идентификатору.
 *
 * Такую задачу нельзя автоматически повторять: повторный CREATE может
 * создать дубль. Воркер переводит её в DLQ для ручной проверки.
 */
final class AmbiguousCreateException extends SyncException
{
}
