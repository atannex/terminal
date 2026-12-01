<?php

declare(strict_types=1);

namespace Atannex\Terminal\Events;

use Atannex\Terminal\Sessions\TerminalSession;

/**
 * Output was read from a session through the HTTP API (stream or poll),
 * $offset being where $data starts. Output pushed over WebSockets goes from
 * the session worker straight to the socket server, without Laravel, and
 * does not raise this.
 */
final class TerminalOutputReceived
{
    public function __construct(
        public readonly TerminalSession $session,
        public readonly string $data,
        public readonly int $offset,
    ) {}
}
