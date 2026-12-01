<?php

declare(strict_types=1);

namespace Atannex\Terminal\Events;

use Atannex\Terminal\Sessions\TerminalSession;

/**
 * Keystrokes were sent to a session. $data is exactly what was typed, which
 * can include passwords: don't store it without thinking about that.
 */
final class TerminalInputReceived
{
    public function __construct(
        public readonly TerminalSession $session,
        public readonly string $data,
    ) {}
}
