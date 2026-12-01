<?php

declare(strict_types=1);

namespace Atannex\Terminal\Transport;

use Atannex\Terminal\Contracts\Transport;
use Atannex\Terminal\Sessions\TerminalSession;

/**
 * Output over plain HTTP: "stream" holds a response open as server-sent
 * events (then reopens it from the last offset), "poll" asks in short
 * requests. The browser falls back from stream to poll by itself when a
 * server holds responses back.
 */
final class HttpTransport implements Transport
{
    public function __construct(private readonly string $mode) {}

    public function name(): string
    {
        return $this->mode;
    }

    public function problem(): ?string
    {
        return null;
    }

    public function client(TerminalSession $session): array
    {
        return ['driver' => $this->mode];
    }

    public function worker(string $sessionId): ?array
    {
        return null;
    }
}
