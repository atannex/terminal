<?php

declare(strict_types=1);

namespace Atannex\Terminal\Drivers;

use Atannex\Terminal\Exceptions\TerminalDriverException;
use Atannex\Terminal\Targets\Target;

/**
 * A shell inside a running Docker container named in the config, through
 * `docker exec`. The browser only names the target; the container, user
 * and folder come from config. Whoever may open such a session can do
 * what that container's user can, so give these targets their own Gate
 * ability ("ability" in the target's config).
 *
 *     'app' => ['driver' => 'docker', 'container' => 'my-app', 'shell' => '/bin/sh', 'user' => 'www-data', 'workdir' => '/var/www/html']
 */
class DockerDriver extends AbstractDriver
{
    /** @var array<string, string|null> container => why not, checked once per request */
    private array $checked = [];

    public function problem(Target $target): ?string
    {
        if (! ($docker = $this->program('docker'))) {
            return 'The docker command was not found.';
        }

        $container = $this->container($target);

        return $this->checked[$container] ??= match ($this->check([$docker, 'inspect', '--format', '{{.State.Running}}', $container])) {
            'true' => null,
            'false' => "The container [{$container}] is not running.",
            default => "The container [{$container}] was not found, or Docker can't be reached by this user.",
        };
    }

    public function interactive(Target $target, array $session): array
    {
        $shell = (string) $target->get('shell', '/bin/sh');

        return [
            $this->docker(), 'exec', '--interactive', '--tty',
            ...$this->options($target, $target->get('workdir')),
            '--env', 'TERM=xterm-256color', '--env', 'COLORTERM=truecolor',
            $this->container($target),
            $shell,
            ...(basename($shell) === 'bash' ? ['-l'] : []),
        ];
    }

    public function command(Target $target, string $script, string $cwd): array
    {
        return [
            $this->docker(), 'exec', '--interactive',
            ...$this->options($target, $cwd),
            $this->container($target),
            (string) $target->get('command_shell', '/bin/sh'), '-c', $script,
        ];
    }

    public function workingDirectory(Target $target): string
    {
        return (string) ($target->get('workdir') ?: '/');
    }

    /** @return list<string> */
    private function options(Target $target, ?string $workdir): array
    {
        $options = [];
        if ($user = $target->get('user')) {
            $options[] = '--user';
            $options[] = (string) $user;
        }
        if ($workdir) {
            $options[] = '--workdir';
            $options[] = $workdir;
        }

        return $options;
    }

    private function container(Target $target): string
    {
        $container = (string) $target->get('container', '');

        // Docker names and ids: letters, digits, and _ . - (never an option).
        if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/', $container)) {
            throw new TerminalDriverException("The target [{$target->name}] has no valid container name.");
        }

        return $container;
    }

    private function docker(): string
    {
        return $this->program('docker') ?? throw new TerminalDriverException('The docker command was not found.');
    }
}
