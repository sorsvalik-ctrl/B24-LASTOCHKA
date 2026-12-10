<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Sync;

/**
 * Связанная компания не найдена или не синхронизирована.
 *
 * Исключение retryable: worker повторит задачу с backoff. Если компания
 * появится в течение окна повторов, следующая попытка создаст сущность
 * уже со связью. Если нет — задача уйдёт в DLQ.
 */
final class LinkedCompanyMissingException extends SyncException
{
}
