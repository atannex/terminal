<?php

declare(strict_types=1);

namespace Atannex\Terminal\Events;

use Atannex\Terminal\Targets\Target;
use Illuminate\Contracts\Auth\Authenticatable;

/** A session could not start. */
final class TerminalSessionFailed
{
    public function __construct(
        public readonly Target $target,
        public readonly ?Authenticatable $user,
        public readonly string $reason,
    ) {}
}
