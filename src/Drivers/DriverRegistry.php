<?php

declare(strict_types=1);

namespace Atannex\Terminal\Drivers;

use Atannex\Terminal\Contracts\Driver;
use Atannex\Terminal\Exceptions\TerminalDriverException;
use Closure;
use Illuminate\Contracts\Container\Container;

/** The drivers by name: local, docker, ssh, and any added with Terminal::extend(). */
class DriverRegistry
{
    /** @var array<string, Closure(Container): Driver> */
    private array $factories = [];

    /** @var array<string, Driver> */
    private array $drivers = [];

    public function __construct(private readonly Container $container)
    {
        $this->extend('local', fn (Container $app) => $app->make(LocalDriver::class));
        $this->extend('docker', fn (Container $app) => $app->make(DockerDriver::class));
        $this->extend('ssh', fn (Container $app) => $app->make(SshDriver::class));
    }

    /** @param Closure(Container): Driver $factory */
    public function extend(string $name, Closure $factory): void
    {
        $this->factories[$name] = $factory;
        unset($this->drivers[$name]);
    }

    public function get(string $name): Driver
    {
        if (! isset($this->factories[$name])) {
            throw new TerminalDriverException("There is no terminal driver [{$name}].");
        }

        return $this->drivers[$name] ??= ($this->factories[$name])($this->container);
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_keys($this->factories);
    }
}
