<?php

declare(strict_types=1);

namespace Atannex\Terminal\Sessions;

use Atannex\Terminal\Enums\SessionStatus;
use Atannex\Terminal\Exceptions\TerminalSessionException;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * A terminal session, as the rest of the app sees it:
 *
 *     $session = Terminal::create(['user' => $user, 'target' => 'local']);
 *     $session->write("php artisan about\n");
 *     $session->read(0)['data'];
 *     $session->status();        // SessionStatus::Running
 *     $session->terminate();
 *
 * Its state is checked against the worker whenever it is asked for.
 */
class TerminalSession
{
    public function __construct(
        private SessionRecord $record,
        private readonly Runtime $runtime,
        private readonly SessionManager $manager,
    ) {}

    public function id(): string
    {
        return $this->record->id;
    }

    public function owner(): string
    {
        return $this->record->owner;
    }

    public function target(): string
    {
        return $this->record->target;
    }

    public function driver(): string
    {
        return $this->record->driver;
    }

    public function record(): SessionRecord
    {
        return $this->record;
    }

    public function runtime(): Runtime
    {
        return $this->runtime;
    }

    /** The state now (asks the worker). */
    public function status(): SessionStatus
    {
        return $this->refresh()->record->status;
    }

    public function isRunning(): bool
    {
        return $this->status() === SessionStatus::Running;
    }

    public function exitCode(): ?int
    {
        return $this->refresh()->record->exitCode;
    }

    /**
     * Sends keystrokes ("\n" or "\r" for Enter, "\x03" for Ctrl+C, "\x04" for Ctrl+D).
     *
     * @throws TerminalSessionException when the session has ended
     */
    public function write(string $data): void
    {
        if (! $this->isRunning()) {
            throw TerminalSessionException::ended();
        }

        $this->runtime->write($data);
        $this->manager->touch($this);
    }

    public function resize(int $cols, int $rows): void
    {
        if (! $this->isRunning()) {
            throw TerminalSessionException::ended();
        }

        $this->runtime->resize(max(2, min(1000, $cols)), max(2, min(1000, $rows)));
    }

    /**
     * Output from an absolute byte offset (0 is the start of the session), as far as it is still kept.
     *
     * @return array{offset: int, from: int, data: string} offset: where to read next; from: where data starts
     */
    public function read(int $offset = 0, int $max = 262144): array
    {
        return $this->runtime->read($offset, $max);
    }

    /** Ends the shell and everything it started; $by and $ip go into the audit trail. */
    public function terminate(string $reason = 'terminated', ?Authenticatable $by = null, ?string $ip = null): void
    {
        $this->record = $this->manager->terminate($this, $reason, $by, $ip)->record;
    }

    /** Someone is still watching (keeps the session from going idle). */
    public function seen(): void
    {
        $this->runtime->seen();
    }

    /** @internal */
    public function setRecord(SessionRecord $record): void
    {
        $this->record = $record;
    }

    /** @return array<string, mixed> what a browser is told about it */
    public function toArray(): array
    {
        $record = $this->refresh()->record;

        return [
            'id' => $record->id,
            'target' => $record->target,
            'label' => $record->metadata['label'] ?? $record->target,
            'driver' => $record->driver,
            'status' => $record->status->value,
            'running' => $record->status === SessionStatus::Running,
            'exit_code' => $record->exitCode,
            'started_at' => $record->startedAt?->format(DATE_ATOM),
            'ended_at' => $record->terminatedAt?->format(DATE_ATOM),
        ];
    }

    private function refresh(): self
    {
        $this->record = $this->manager->reconcile($this->record);

        return $this;
    }
}
