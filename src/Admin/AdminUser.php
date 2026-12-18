<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Admin;

/**
 * Пользователь панели администратора.
 *
 * На текущем этапе роль определяет только «можно ли выполнять действия»:
 * admin и integration. Механика вынесена в отдельные методы, чтобы при
 * разведении доступов (например, «только просмотр» для внешних) менялся
 * только этот класс.
 */
final class AdminUser
{
    public const ROLE_ADMIN = 'admin';
    public const ROLE_INTEGRATION = 'integration';

    public function __construct(
        public readonly string $login,
        public readonly string $role
    ) {
    }

    public function canAct(): bool
    {
        return $this->role === self::ROLE_ADMIN || $this->role === self::ROLE_INTEGRATION;
    }

    /**
     * «Опасные» действия: force-повтор неоднозначных CREATE и освобождение
     * чужих блокировок. Пока оставлены за admin.
     */
    public function canForce(): bool
    {
        return $this->role === self::ROLE_ADMIN;
    }

    public function canSeeRawPayload(): bool
    {
        return $this->canAct();
    }
}
