<?php

declare(strict_types=1);

namespace Atannex\Terminal\Drivers;

use Atannex\Terminal\Contracts\Driver;
use Atannex\Terminal\Support\Environment;
use Symfony\Component\Process\Process;
use Throwable;

/** What the bundled drivers share: finding programs, and running a quick check. */
abstract class AbstractDriver implements Driver
{
    public function __construct(protected readonly Environment $environment) {}

    public function localFilesystem(): bool
    {
        return false;
    }

    /** The full path of a program this driver needs, or null. */
    protected function program(string $name): ?string
    {
        return $this->environment->find($name);
    }

    /**
     * Runs a short check (an argument list, no shell) and returns its output, or null when it failed.
     *
     * @param  list<string>  $command
     */
    protected function check(array $command, int $timeout = 5): ?string
    {
        try {
            $process = new Process($command, null, $this->environment->variables(), null, $timeout);
            $process->run();

            return $process->isSuccessful() ? trim($process->getOutput()) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
