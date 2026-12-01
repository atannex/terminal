<?php

declare(strict_types=1);

namespace Atannex\Terminal\Support;

use Symfony\Component\Process\Process;
use Throwable;

/**
 * What this host allows: starting programs at all, a PTY for live
 * sessions (python3's pty module, or util-linux `script`), and processes
 * that outlive a request. What it finds is kept in storage/terminal/host.json
 * for a day; a host seen killing a session's worker is remembered there too
 * and gets command mode instead of live sessions.
 */
class Capabilities
{
    /** Seconds a finding is trusted. */
    private const TTL = 86400;

    private ?array $host = null;

    public function __construct(
        private readonly Environment $environment,
        private readonly string $storage,
    ) {}

    public function canRunPrograms(): bool
    {
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));

        return function_exists('proc_open') && ! in_array('proc_open', $disabled, true);
    }

    public function unixLike(): bool
    {
        return DIRECTORY_SEPARATOR === '/';
    }

    /** python, script, script-bsd, or null: what gives a shell its PTY. */
    public function ptyBackend(): ?string
    {
        return $this->probe()['backend'];
    }

    public function python(): ?string
    {
        return $this->probe()['backend'] === 'python' ? $this->probe()['detail'] : null;
    }

    /** Why there can't be live sessions here, or null when there can. */
    public function interactiveProblem(): ?string
    {
        return match (true) {
            ! $this->canRunPrograms() => 'PHP may not start programs here (proc_open is disabled).',
            ! $this->unixLike() => 'Live terminals need Linux or macOS.',
            $this->environment->php() === null => 'No command-line PHP was found; set TERMINAL_PHP.',
            $this->ptyBackend() === null => 'Neither python3 nor util-linux `script` is available to give the shell a terminal.',
            ($failure = $this->failure()) !== null => 'The host stopped a background session: '.$failure['reason'],
            default => null,
        };
    }

    /** interactive or command, for the configured mode. */
    public function mode(string $configured): string
    {
        return match ($configured) {
            'command' => 'command',
            'interactive' => 'interactive',
            default => $this->interactiveProblem() === null ? 'interactive' : 'command',
        };
    }

    /** True under `php artisan serve` with one worker: a held-open response would block typing. */
    public function singleThreadedServer(): bool
    {
        return PHP_SAPI === 'cli-server' && (int) (getenv('PHP_CLI_SERVER_WORKERS') ?: 1) < 2;
    }

    public function recordFailure(string $reason): void
    {
        $this->update('failure', ['reason' => mb_substr($reason, 0, 500), 'at' => time()]);
    }

    /** @return array{reason: string, at: int}|null */
    public function failure(): ?array
    {
        $this->host = null; // another request may have just recorded one
        $failure = $this->host()['failure'] ?? null;

        return is_array($failure) && time() - (int) $failure['at'] < self::TTL ? $failure : null;
    }

    /** Forgets what was found, so the next look starts fresh. */
    public function forget(): void
    {
        $this->host = [];
        @unlink($this->file());
    }

    /** @return array{backend: string|null, detail: string} */
    private function probe(): array
    {
        $host = $this->host();
        $key = md5($this->environment->path());

        if (($host['probe']['key'] ?? null) === $key && time() - ($host['probe']['at'] ?? 0) < self::TTL) {
            return $host['probe'];
        }

        $probe = ['backend' => null, 'detail' => '', 'key' => $key, 'at' => time()];

        if ($this->canRunPrograms() && $this->unixLike()) {
            $env = $this->environment->variables();

            if (($python = $this->environment->find('python3', 'python'))
                && $this->run([$python, '-c', 'import sys, pty, fcntl, termios, select, resource; sys.exit(0 if sys.version_info[0] >= 3 else 1)'], $env)?->isSuccessful()) {
                $probe = [...$probe, 'backend' => 'python', 'detail' => $python];
            } elseif ($script = $this->environment->find('script')) {
                $version = $this->run([$script, '--version'], $env);
                $output = $version ? $version->getOutput().$version->getErrorOutput() : '';
                $backend = str_contains($output, 'util-linux') ? 'script' : (in_array(PHP_OS_FAMILY, ['Darwin', 'BSD'], true) ? 'script-bsd' : null);
                $probe = [...$probe, 'backend' => $backend, 'detail' => $script];
            }
        }

        $this->update('probe', $probe);

        return $probe;
    }

    /** @param list<string> $command */
    private function run(array $command, array $env): ?Process
    {
        try {
            $process = new Process($command, null, $env, null, 5);
            $process->run();

            return $process;
        } catch (Throwable) {
            return null;
        }
    }

    private function host(): array
    {
        return $this->host ??= (json_decode((string) @file_get_contents($this->file()), true) ?: []);
    }

    /** Changes one finding, on top of what the file holds now (other requests write to it too). */
    private function update(string $key, array $value): void
    {
        @mkdir(dirname($this->file()), 0700, true);
        $handle = @fopen($this->file(), 'c+');
        if (! $handle) {
            $this->host = [...$this->host(), $key => $value];

            return;
        }

        flock($handle, LOCK_EX);
        $host = json_decode((string) stream_get_contents($handle), true) ?: [];
        $host[$key] = $value;
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, json_encode($host, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
        flock($handle, LOCK_UN);
        fclose($handle);

        $this->host = $host;
    }

    private function file(): string
    {
        return rtrim($this->storage, '/').'/host.json';
    }
}
