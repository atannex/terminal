<?php

declare(strict_types=1);

namespace Atannex\Terminal\Targets;

use Atannex\Terminal\Exceptions\TerminalDriverException;

/** The targets in config('terminal.targets'). */
class TargetRegistry
{
    /** @param array<string, array<string, mixed>> $targets */
    public function __construct(
        private readonly array $targets,
        private readonly string $default,
    ) {}

    public function get(?string $name = null): Target
    {
        $name = $name === null || $name === '' ? $this->default : $name;

        if (! preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $name) || ! is_array($this->targets[$name] ?? null)) {
            throw new TerminalDriverException(__('There is no terminal target [:name].', ['name' => $name]));
        }

        return Target::fromConfig($name, $this->targets[$name]);
    }

    public function has(string $name): bool
    {
        return is_array($this->targets[$name] ?? null);
    }

    /** @return list<Target> */
    public function all(): array
    {
        $targets = [];
        foreach ($this->targets as $name => $config) {
            if (is_array($config)) {
                $targets[] = Target::fromConfig((string) $name, $config);
            }
        }

        return $targets;
    }

    public function defaultName(): string
    {
        return $this->default;
    }
}
