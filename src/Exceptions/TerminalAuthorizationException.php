<?php

declare(strict_types=1);

namespace Atannex\Terminal\Exceptions;

/** The user may not do this. */
class TerminalAuthorizationException extends TerminalException
{
    public function status(): int
    {
        return 403;
    }
}
