<?php

declare(strict_types=1);

namespace Atannex\Terminal\Contracts;

use Atannex\Terminal\Sessions\SessionRecord;

/**
 * Where sessions are recorded: who opened them, on what, and their state.
 * The package ships a database store (its migration) and a file store (no
 * database); bind your own to this interface to keep them elsewhere.
 */
interface SessionRepository
{
    public function save(SessionRecord $record): void;

    public function find(string $id): ?SessionRecord;

    /** @return list<SessionRecord> active sessions (starting or running), oldest first */
    public function active(): array;

    /** @return list<SessionRecord> every session of this owner, oldest first */
    public function forOwner(string $owner): array;

    /** @return list<SessionRecord> every session, oldest first */
    public function all(): array;

    public function delete(string $id): void;

    /** Forgets ended sessions that ended before this time. @return int how many */
    public function purgeEndedBefore(\DateTimeInterface $before): int;
}
