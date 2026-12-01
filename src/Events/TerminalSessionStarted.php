<?php

declare(strict_types=1);

namespace Atannex\Terminal\Events;

use Atannex\Terminal\Sessions\TerminalSession;
use Illuminate\Contracts\Auth\Authenticatable;

/** A session's shell started. */
final class TerminalSessionStarted
{
    public function __construct(
        public readonly TerminalSession $session,
        public readonly ?Authenticatable $user,
    ) {}
}
