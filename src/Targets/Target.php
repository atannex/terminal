<?php

declare(strict_types=1);

namespace Atannex\Terminal\Targets;

/**
 * Where a session's shell runs: one entry of config('terminal.targets').
 * The browser only ever names it; everything else stays on the server.
 */
final class Target
{
    /** @param array<string, mixed> $config */
    public function __construct(
        public readonly string $name,
        public readonly string $driver,
        public readonly array $config,
    ) {}

    /** @param array<string, mixed> $config */
    public static function fromConfig(string $name, array $config): self
    {
        return new self($name, (string) ($config['driver'] ?? 'local'), $config);
    }

    public function label(): string
    {
        return (string) ($this->config['label'] ?? $this->name);
    }

    /** An extra Gate ability this target asks for, if any. */
    public function ability(): ?string
    {
        $ability = $this->config['ability'] ?? null;

        return is_string($ability) && $ability !== '' ? $ability : null;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->config[$key] ?? $default;
    }
}
