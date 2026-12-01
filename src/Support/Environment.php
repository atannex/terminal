<?php

declare(strict_types=1);

namespace Atannex\Terminal\Support;

/**
 * What a shell started from a web request needs, which the web server
 * usually doesn't give: the command-line PHP (PHP_BINARY is php-fpm or
 * lsphp there), a PATH with the folders an SSH login would have, HOME, and
 * an environment without the app's own variables (Laravel puts .env into
 * the process; passed on, they would beat an edited .env in `php artisan`).
 */
class Environment
{
    /** Variables of the web server's process that a shell may keep. */
    private const INHERIT = ['USER', 'LOGNAME', 'LANG', 'LANGUAGE', 'TZ', 'TMPDIR', 'TEMP', 'TMP', 'HOSTNAME', 'SystemRoot', 'COMSPEC', 'PATHEXT', 'WINDIR'];

    /** @var array<string, string|null> */
    private array $found = [];

    /** @param array{php?: ?string, path?: ?string, env?: array<string, string>} $config config('terminal.shell') */
    public function __construct(private readonly array $config) {}

    public function home(): string
    {
        $home = getenv('HOME') ?: null;

        if (! $home && function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
            $home = posix_getpwuid(posix_geteuid())['dir'] ?? null;
        }

        return $home && @is_dir($home) ? $home : base_path();
    }

    /** The folder asked for, if it exists; the project's root otherwise. */
    public function cwd(?string $wanted = null): string
    {
        return $wanted && @is_dir($wanted) ? $wanted : base_path();
    }

    /** Where commands are looked for: config first, then the server's PATH, then the usual places. */
    public function path(): string
    {
        $home = $this->home();
        $php = $this->configuredPhp();

        $dirs = [
            ...explode(':', (string) ($this->config['path'] ?? '')),
            $php && str_contains($php, '/') ? dirname($php) : '',
            ...explode(':', (string) getenv('PATH')),
            "{$home}/bin",
            "{$home}/.local/bin",
            "{$home}/.config/composer/vendor/bin",
            "{$home}/.composer/vendor/bin",
            '/home/linuxbrew/.linuxbrew/bin',
            '/opt/homebrew/bin',
            '/usr/local/sbin',
            '/usr/local/bin',
            '/usr/sbin',
            '/usr/bin',
            '/sbin',
            '/bin',
        ];

        $kept = [];
        foreach ($dirs as $dir) {
            $dir = trim($dir);
            $dir = $dir === '/' ? $dir : rtrim($dir, '/');
            if ($dir !== '' && ! in_array($dir, $kept, true) && @is_dir($dir)) {
                $kept[] = $dir;
            }
        }

        return implode(':', $kept);
    }

    /** The first of these programs on the PATH above, or null. */
    public function find(string ...$names): ?string
    {
        foreach ($names as $name) {
            if (array_key_exists($name, $this->found)) {
                if ($this->found[$name] !== null) {
                    return $this->found[$name];
                }

                continue;
            }

            $this->found[$name] = null;

            if (str_contains($name, '/')) {
                if (@is_file($name) && @is_executable($name)) {
                    return $this->found[$name] = $name;
                }

                continue;
            }

            foreach (explode(':', $this->path()) as $dir) {
                $file = $dir.'/'.$name;
                if (@is_file($file) && @is_executable($file)) {
                    return $this->found[$name] = $file;
                }
            }
        }

        return null;
    }

    /** The command-line PHP. */
    public function php(): ?string
    {
        if ($php = $this->configuredPhp()) {
            return $this->find($php) ?? $php;
        }

        if (PHP_SAPI === 'cli' && PHP_BINARY !== '') {
            return PHP_BINARY;
        }

        $version = PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION;
        $nodot = PHP_MAJOR_VERSION.PHP_MINOR_VERSION;

        // The CLI beside the running PHP first (same version), then the usual names.
        return $this->find(
            PHP_BINDIR.'/php',
            "/opt/alt/php{$nodot}/usr/bin/php",
            "/usr/local/php{$nodot}/bin/php",
            "php{$version}",
            "php{$nodot}",
            'php',
        );
    }

    /** The shell asked for, if it can be found; bash, zsh or sh otherwise. */
    public function shell(?string $wanted = null): string
    {
        return ($wanted ? $this->find($wanted) : null) ?? $this->find('bash', 'zsh', 'sh') ?? '/bin/sh';
    }

    /** @return array<string, string> the environment a shell runs with */
    public function variables(array $extra = []): array
    {
        $env = [];
        foreach (self::INHERIT as $key) {
            if (($value = getenv($key)) !== false && $value !== '') {
                $env[$key] = $value;
            }
        }

        foreach (getenv() as $key => $value) {
            if (str_starts_with($key, 'LC_')) {
                $env[$key] = $value;
            }
        }

        return [
            ...$env,
            'HOME' => $this->home(),
            'PATH' => $this->path(),
            'SHELL' => $this->shell(),
            'TERM' => 'xterm-256color',
            'COLORTERM' => 'truecolor',
            'LANG' => $env['LANG'] ?? 'C.UTF-8',
            ...array_map('strval', (array) ($this->config['env'] ?? [])),
            ...$extra,
        ];
    }

    /**
     * Lines for the top of a shell script: `php` is the CLI PHP (as a
     * function, so it also wins over a php-fpm earlier on the PATH), and
     * `composer` falls back to a composer.phar where none is installed.
     *
     * @return list<string>
     */
    public function prelude(): array
    {
        $lines = [];

        if ($php = $this->php()) {
            $lines[] = 'php() { command '.escapeshellarg($php).' "$@"; }';
            $lines[] = 'export -f php 2>/dev/null';
        }

        $phars = array_map('escapeshellarg', [base_path('composer.phar'), $this->home().'/composer.phar', $this->home().'/bin/composer.phar']);
        $lines[] = 'if ! command -v composer >/dev/null 2>&1; then for __phar in '.implode(' ', $phars).'; do if [ -f "$__phar" ]; then composer() { php "$__phar" "$@"; }; break; fi; done; fi';

        return $lines;
    }

    private function configuredPhp(): ?string
    {
        $php = $this->config['php'] ?? null;

        return is_string($php) && $php !== '' ? $php : null;
    }
}
