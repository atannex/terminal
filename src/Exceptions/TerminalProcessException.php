<?php

declare(strict_types=1);

namespace Atannex\Terminal\Exceptions;

/** A process (the session worker, or a command) could not be started or run. */
class TerminalProcessException extends TerminalException
{
    public function status(): int
    {
        return 503;
    }
}
