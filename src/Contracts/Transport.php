<?php

declare(strict_types=1);

namespace Atannex\Terminal\Contracts;

use Atannex\Terminal\Sessions\TerminalSession;

/**
 * How a session's output reaches the browser. Input always goes up as
 * ordered HTTP requests; only the way down differs.
 */
interface Transport
{
    public function name(): string;

    /** Why it can't be used here, or null when it can. */
    public function problem(): ?string;

    /** @return array<string, mixed> what the browser needs to receive output */
    public function client(TerminalSession $session): array;

    /** @return array<string, mixed>|null what the session worker needs to push output itself (null: it doesn't) */
    public function worker(string $sessionId): ?array;
}
