<?php

declare(strict_types=1);

namespace Atannex\Terminal\Events;

use Atannex\Terminal\Enums\SessionStatus;
use Atannex\Terminal\Sessions\TerminalSession;

/** A session ended: its shell exited, someone closed it, it expired, or its worker was lost. */
final class TerminalSessionStopped
{
    public function __construct(
        public readonly TerminalSession $session,
        public readonly SessionStatus $status,
        public readonly ?int $exitCode,
    ) {}
}
