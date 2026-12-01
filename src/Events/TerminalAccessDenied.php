<?php

declare(strict_types=1);

namespace Atannex\Terminal\Events;

use Illuminate\Contracts\Auth\Authenticatable;

/** A request to the terminal was refused (permission, address, origin, or someone else's session). */
final class TerminalAccessDenied
{
    public function __construct(
        public readonly ?Authenticatable $user,
        public readonly string $reason,
        public readonly ?string $ip,
        public readonly ?string $sessionId = null,
    ) {}
}
