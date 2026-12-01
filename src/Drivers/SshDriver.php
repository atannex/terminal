<?php

declare(strict_types=1);

namespace Atannex\Terminal\Drivers;

use Atannex\Terminal\Exceptions\TerminalDriverException;
use Atannex\Terminal\Targets\Target;

/**
 * A shell on another machine over SSH, with a key and a known_hosts file
 * from the config: the host key must already be known (no trust on first
 * use), and nothing about the connection comes from the browser.
 *
 *     'production' => ['driver' => 'ssh', 'host' => 'app.example.com', 'port' => 22, 'username' => 'deploy',
 *                      'identity_file' => storage_path('app/terminal/id_ed25519'),
 *                      'known_hosts' => storage_path('app/terminal/known_hosts')]
 */
class SshDriver extends AbstractDriver
{
    public function problem(Target $target): ?string
    {
        if (! $this->program('ssh')) {
            return 'The ssh command was not found.';
        }

        try {
            $this->host($target);
            $this->username($target);
        } catch (TerminalDriverException $e) {
            return $e->getMessage();
        }

        $knownHosts = (string) $target->get('known_hosts', '');
        if ($knownHosts === '' || ! is_readable($knownHosts)) {
            return "The target [{$target->name}] needs a readable known_hosts file with the server's host key.";
        }

        $identity = $target->get('identity_file');
        if ($identity && ! is_readable((string) $identity)) {
            return "The key file for [{$target->name}] can't be read.";
        }

        return null;
    }

    public function interactive(Target $target, array $session): array
    {
        return [$this->ssh(), '-tt', ...$this->options($target), '--', $this->host($target)];
    }

    public function command(Target $target, string $script, string $cwd): array
    {
        // The remote side always runs commands through the user's shell: hand it one quoted script.
        $remote = 'cd '.escapeshellarg($cwd).' 2>/dev/null; exec sh -c '.escapeshellarg($script);

        return [$this->ssh(), '-T', ...$this->options($target), '--', $this->host($target), $remote];
    }

    public function workingDirectory(Target $target): string
    {
        return (string) ($target->get('cwd') ?: '.');
    }

    /** @return list<string> */
    public function options(Target $target): array
    {
        $options = [
            '-o', 'BatchMode=yes',
            '-o', 'StrictHostKeyChecking=yes',
            '-o', 'UserKnownHostsFile='.$target->get('known_hosts'),
            '-o', 'GlobalKnownHostsFile=/dev/null',
            '-o', 'ConnectTimeout='.(int) $target->get('timeout', 10),
            '-o', 'ServerAliveInterval=30',
            '-o', 'ServerAliveCountMax=3',
            '-o', 'ForwardAgent=no',
            '-o', 'ClearAllForwardings=yes',
            '-p', (string) (int) $target->get('port', 22),
            '-l', $this->username($target),
        ];

        if ($identity = $target->get('identity_file')) {
            array_push($options, '-o', 'IdentitiesOnly=yes', '-i', (string) $identity);
        }

        return $options;
    }

    private function host(Target $target): string
    {
        $host = (string) $target->get('host', '');

        if (! preg_match('/^[A-Za-z0-9.:\[\]_-]+$/', $host) || str_starts_with($host, '-')) {
            throw new TerminalDriverException("The target [{$target->name}] has no valid host.");
        }

        return $host;
    }

    private function username(Target $target): string
    {
        $user = (string) $target->get('username', '');

        if (! preg_match('/^[A-Za-z0-9._][A-Za-z0-9._-]{0,63}$/', $user)) {
            throw new TerminalDriverException("The target [{$target->name}] has no valid username.");
        }

        return $user;
    }

    private function ssh(): string
    {
        return $this->program('ssh') ?? throw new TerminalDriverException('The ssh command was not found.');
    }
}
