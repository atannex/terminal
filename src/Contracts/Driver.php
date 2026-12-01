<?php

declare(strict_types=1);

namespace Atannex\Terminal\Contracts;

use Atannex\Terminal\Targets\Target;

/**
 * Turns a target into the program a session runs. Drivers never run
 * anything themselves: they return an argument list (no shell string),
 * which the session worker runs on a PTY, or command mode runs once.
 *
 * Register your own with Terminal::extend('name', fn ($app) => new MyDriver).
 */
interface Driver
{
    /** Why this target can't be used here, or null when it can. */
    public function problem(Target $target): ?string;

    /**
     * The program for a live session, as an argument list.
     *
     * @param  array{rc: string, cwd: string}  $session  the session's start-up file and folder (local shells use them)
     * @return list<string>
     */
    public function interactive(Target $target, array $session): array;

    /**
     * The program that runs one script in command mode, as an argument list.
     * The script is the authorized user's own command plus the package's
     * prelude; it is handed over as one argument, never pasted into a shell line.
     *
     * @return list<string>
     */
    public function command(Target $target, string $script, string $cwd): array;

    /** The folder a command-mode session starts in. */
    public function workingDirectory(Target $target): string;

    /** Whether the folder a command ends in can be checked on this machine (false for containers and remote hosts). */
    public function localFilesystem(): bool;
}
