<?php

declare(strict_types=1);

namespace Atannex\Terminal\Drivers;

use Atannex\Terminal\Targets\Target;

/**
 * A shell on the machine running Laravel. Live sessions start it with the
 * package's start-up file (the user's own ~/.bashrc, then `php` meaning the
 * command-line PHP, a composer.phar fallback, a prompt and the start
 * folder). Linux and macOS.
 */
class LocalDriver extends AbstractDriver
{
    public function problem(Target $target): ?string
    {
        if (DIRECTORY_SEPARATOR !== '/') {
            return 'The local driver needs Linux or macOS.';
        }

        $wanted = $target->get('shell');
        if ($wanted && $this->environment->find((string) $wanted) === null) {
            return "The shell [{$wanted}] was not found.";
        }

        return null;
    }

    public function interactive(Target $target, array $session): array
    {
        $shell = $this->environment->shell($target->get('shell'));

        // bash reads the start-up file given; other shells read $ENV, which the session sets to it.
        return basename($shell) === 'bash'
            ? [$shell, '--rcfile', $session['rc'], '-i']
            : [$shell, '-i'];
    }

    public function command(Target $target, string $script, string $cwd): array
    {
        // The prelude uses `export -f`, which only bash has; elsewhere that line fails quietly.
        return [$this->environment->find('bash') ?? $this->environment->shell($target->get('shell')), '-c', $script];
    }

    public function workingDirectory(Target $target): string
    {
        return $this->environment->cwd($target->get('cwd'));
    }

    public function localFilesystem(): bool
    {
        return true;
    }
}
