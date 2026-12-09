<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Support;

final class Config
{
    /** @param array<string, mixed> $data */
    public function __construct(private readonly array $data)
    {
    }

    public static function fromFile(string $path): self
    {
        if (!is_file($path)) {
            throw new \RuntimeException("Не найден файл конфигурации: {$path}");
        }

        /** @var array<string, mixed> $data */
        $data = require $path;

        if (!is_array($data)) {
            throw new \RuntimeException("Файл конфигурации должен возвращать массив: {$path}");
        }

        return new self($data);
    }

    public function get(string $path, mixed $default = null): mixed
    {
        $current = $this->data;

        foreach (explode('.', $path) as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return $default;
            }

            $current = $current[$segment];
        }

        return $current;
    }

    /**
     * @return array<string, mixed>
     */
    public function section(string $path): array
    {
        $value = $this->get($path, []);

        return is_array($value) ? $value : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->data;
    }
}
