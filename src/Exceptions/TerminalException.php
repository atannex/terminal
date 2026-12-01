<?php

declare(strict_types=1);

namespace Atannex\Terminal\Exceptions;

use RuntimeException;

/** Everything the package throws; status() is the HTTP status it answers with. */
class TerminalException extends RuntimeException
{
    public function status(): int
    {
        return 500;
    }
}
