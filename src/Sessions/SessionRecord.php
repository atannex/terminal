<?php

declare(strict_types=1);

namespace Atannex\Terminal\Sessions;

use Atannex\Terminal\Enums\SessionStatus;
use DateTimeImmutable;

/** What is recorded about a session. Immutable: with() gives a changed copy. */
final class SessionRecord
{
    /** @param array<string, mixed> $metadata */
    public function __construct(
        public readonly string $id,
        public readonly string $owner,
        public readonly ?string $userType,
        public readonly ?string $userId,
        public readonly string $target,
        public readonly string $driver,
        public readonly SessionStatus $status,
        public readonly ?int $processId = null,
        public readonly ?int $exitCode = null,
        public readonly array $metadata = [],
        public readonly ?DateTimeImmutable $startedAt = null,
        public readonly ?DateTimeImmutable $lastActivityAt = null,
        public readonly ?DateTimeImmutable $terminatedAt = null,
        public readonly ?DateTimeImmutable $createdAt = null,
    ) {}

    /** @param array<string, mixed> $changes */
    public function with(array $changes): self
    {
        $values = get_object_vars($this);

        foreach ($changes as $key => $value) {
            if (! array_key_exists($key, $values)) {
                throw new \InvalidArgumentException("SessionRecord has no [{$key}].");
            }
            $values[$key] = $value;
        }

        return new self(...$values);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $date = fn (?DateTimeImmutable $at) => $at?->format(DATE_ATOM);

        return [
            'id' => $this->id,
            'owner' => $this->owner,
            'user_type' => $this->userType,
            'user_id' => $this->userId,
            'target' => $this->target,
            'driver' => $this->driver,
            'status' => $this->status->value,
            'process_id' => $this->processId,
            'exit_code' => $this->exitCode,
            'metadata' => $this->metadata,
            'started_at' => $date($this->startedAt),
            'last_activity_at' => $date($this->lastActivityAt),
            'terminated_at' => $date($this->terminatedAt),
            'created_at' => $date($this->createdAt),
        ];
    }

    /** @param array<string, mixed> $row */
    public static function fromArray(array $row): self
    {
        $date = fn ($value) => $value ? new DateTimeImmutable(is_numeric($value) ? '@'.$value : (string) $value) : null;
        $metadata = $row['metadata'] ?? [];

        return new self(
            id: (string) $row['id'],
            owner: (string) $row['owner'],
            userType: isset($row['user_type']) ? (string) $row['user_type'] : null,
            userId: isset($row['user_id']) ? (string) $row['user_id'] : null,
            target: (string) $row['target'],
            driver: (string) $row['driver'],
            status: SessionStatus::from((string) $row['status']),
            processId: isset($row['process_id']) ? (int) $row['process_id'] : null,
            exitCode: isset($row['exit_code']) ? (int) $row['exit_code'] : null,
            metadata: is_array($metadata) ? $metadata : (json_decode((string) $metadata, true) ?: []),
            startedAt: $date($row['started_at'] ?? null),
            lastActivityAt: $date($row['last_activity_at'] ?? null),
            terminatedAt: $date($row['terminated_at'] ?? null),
            createdAt: $date($row['created_at'] ?? null),
        );
    }
}
