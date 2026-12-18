<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Admin;

use Firmova\LastochkaB24\Storage\Repository\AdminAuditRepository;
use Firmova\LastochkaB24\Storage\Repository\MappingRepository;

/**
 * Правка маппинга из панели.
 *
 * Каждое изменение валидируется до записи: пустое имя поля, неизвестная
 * трансформация или кривой JSON в карте статусов отвергаются, чтобы не
 * сломать синхронизацию. Всё пишется в аудит.
 */
final class AdminMappingActions
{
    /** Трансформации, которые понимает Transformer. */
    public const TRANSFORMS = [
        'none', 'trim', 'string', 'money', 'upper', 'digits', 'phone',
        'bool', 'date', 'datetime', 'first', 'multi', 'json', 'enum',
    ];

    public function __construct(
        private readonly MappingRepository $mapping,
        private readonly AdminAuditRepository $audit
    ) {
    }

    /**
     * Обновить поле.
     *
     * @param array<string, mixed> $input b24, lastochka, transform, write_b24, write_lastochka
     * @return array{ok: bool, message: string}
     */
    public function updateField(AdminUser $user, string $entityType, string $canonical, array $input, ?string $ip): array
    {
        if (!$this->mapping->isPopulated()) {
            return $this->refuse($user, 'mapping.field', $canonical, 'Маппинг ещё не перенесён в БД: выполните mapping:import', $ip);
        }

        $b24 = $this->parsePaths((string) ($input['b24'] ?? ''));
        $lastochka = $this->parsePaths((string) ($input['lastochka'] ?? ''));

        if ($b24 === [] && $lastochka === []) {
            return $this->refuse($user, 'mapping.field', $canonical, 'Поле не может быть пустым в обеих системах', $ip);
        }

        $transform = (string) ($input['transform'] ?? 'none');

        // Поле карты статусов нельзя превратить в обычное поле из формы:
        // карта значений останется в mapping_statuses и снова подставится.
        // В БД у владельца карты хранится только маркер type=enum.
        $existing = $this->mapping->findField($entityType, $canonical);

        if ($existing !== null) {
            $current = json_decode((string) $existing['transform'], true);

            // Владелец карты хранится как {"type":"enum"}, остальные —
            // как строка имени трансформации.
            if ((is_array($current) && ($current['type'] ?? '') === 'enum') || $current === 'enum') {
                $transform = 'enum';
            }
        }

        if (!in_array($transform, self::TRANSFORMS, true) && $transform !== 'enum') {
            return $this->refuse($user, 'mapping.field', $canonical, 'Неизвестное преобразование: ' . $transform, $ip);
        }

        $changes = [
            'b24' => $b24 === [] ? null : json_encode($b24, JSON_UNESCAPED_UNICODE),
            'lastochka' => $lastochka === [] ? null : json_encode($lastochka, JSON_UNESCAPED_UNICODE),
            // Владелец карты статусов хранится объектом-маркером: по нему
            // загрузка подставит карту из mapping_statuses.
            'transform' => $transform === 'enum'
                ? json_encode(['type' => 'enum'], JSON_UNESCAPED_UNICODE)
                : json_encode($transform, JSON_UNESCAPED_UNICODE),
            'write_b24' => isset($input['write_b24']) ? 1 : 0,
            'write_lastochka' => isset($input['write_lastochka']) ? 1 : 0,
        ];

        if (!$this->mapping->updateField($entityType, $canonical, $changes)) {
            return $this->refuse($user, 'mapping.field', $entityType . '.' . $canonical, 'Поле не найдено', $ip);
        }

        $this->audit->add(
            $user->login,
            $user->role,
            'mapping.field',
            $entityType . '.' . $canonical,
            'ok',
            sprintf('b24=%s lastochka=%s transform=%s write=%s/%s',
                implode('|', $b24), implode('|', $lastochka), $transform,
                isset($input['write_b24']) ? '1' : '0',
                isset($input['write_lastochka']) ? '1' : '0'
            ),
            $ip
        );

        return ['ok' => true, 'message' => 'Поле ' . $entityType . '.' . $canonical . ' сохранено'];
    }

    /**
     * Добавить значение в карту статусов.
     *
     * @return array{ok: bool, message: string}
     */
    public function addStatus(AdminUser $user, string $kind, string $source, string $canonical, ?string $ip): array
    {
        if (!$this->mapping->isPopulated()) {
            return $this->refuse($user, 'mapping.status.add', $source, 'Маппинг ещё не перенесён в БД: выполните mapping:import', $ip);
        }

        if (!in_array($kind, ['b24', 'lastochka', 'lastochka_write'], true)) {
            return $this->refuse($user, 'mapping.status.add', $source, 'Неизвестный тип карты', $ip);
        }

        $source = trim($source);
        $canonical = trim($canonical);

        if ($source === '' || $canonical === '') {
            return $this->refuse($user, 'mapping.status.add', $source, 'Значение и канонический статус обязательны', $ip);
        }

        if (!$this->mapping->addStatus(['kind' => $kind, 'source' => $source, 'canonical' => $canonical])) {
            return $this->refuse($user, 'mapping.status.add', $kind . ':' . $source, 'Такое значение уже есть', $ip);
        }

        $this->audit->add($user->login, $user->role, 'mapping.status.add', $kind . ':' . $source, 'ok', $canonical, $ip);

        return ['ok' => true, 'message' => 'Статус ' . $source . ' добавлен'];
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public function deleteStatus(AdminUser $user, int $id, ?string $ip): array
    {
        if (!$this->mapping->deleteStatus($id)) {
            return $this->refuse($user, 'mapping.status.delete', (string) $id, 'Запись не найдена', $ip);
        }

        $this->audit->add($user->login, $user->role, 'mapping.status.delete', (string) $id, 'ok', null, $ip);

        return ['ok' => true, 'message' => 'Значение удалено'];
    }

    /**
     * «route | route_old» -> ['route', 'route_old'].
     *
     * @return list<string>
     */
    private function parsePaths(string $raw): array
    {
        $parts = preg_split('/[|,]/', $raw) ?: [];
        $paths = [];

        foreach ($parts as $part) {
            $part = trim($part);

            if ($part !== '' && !in_array($part, $paths, true)) {
                $paths[] = $part;
            }
        }

        return $paths;
    }

    /**
     * @return array{ok: bool, message: string}
     */
    private function refuse(AdminUser $user, string $action, string $target, string $message, ?string $ip): array
    {
        $this->audit->add($user->login, $user->role, $action, $target, 'blocked', $message, $ip);

        return ['ok' => false, 'message' => $message];
    }
}
