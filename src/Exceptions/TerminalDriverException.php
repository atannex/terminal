<?php

declare(strict_types=1);

namespace Atannex\Terminal\Exceptions;

/** A target or driver that doesn't exist, isn't configured properly, or can't run here. */
class TerminalDriverException extends TerminalException
{
    public function status(): int
    {
        return 422;
    }
}
