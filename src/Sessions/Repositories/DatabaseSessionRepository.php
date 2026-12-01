<?php

declare(strict_types=1);

namespace Atannex\Terminal\Sessions\Repositories;

use Atannex\Terminal\Contracts\SessionRepository;
use Atannex\Terminal\Enums\SessionStatus;
use Atannex\Terminal\Sessions\SessionRecord;
use DateTimeInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;

/** Sessions in the terminal_sessions table (the package's migration). */
class DatabaseSessionRepository implements SessionRepository
{
    public function __construct(
        private readonly ConnectionResolverInterface $db,
        private readonly ?string $connection,
        private readonly string $table,
    ) {}

    public function save(SessionRecord $record): void
    {
        $row = $record->toArray();
        $row['metadata'] = json_encode($record->metadata, JSON_UNESCAPED_SLASHES);
        foreach (['started_at', 'last_activity_at', 'terminated_at'] as $key) {
            $row[$key] = $this->date($row[$key]);
        }
        unset($row['created_at']);
        $row['updated_at'] = now();

        if ($this->query()->where('id', $record->id)->exists()) {
            $this->query()->where('id', $record->id)->update($row);
        } else {
            $this->query()->insert([...$row, 'created_at' => now()]);
        }
    }

    public function find(string $id): ?SessionRecord
    {
        $row = $this->query()->where('id', $id)->first();

        return $row ? SessionRecord::fromArray((array) $row) : null;
    }

    public function active(): array
    {
        return $this->map($this->query()->whereIn('status', [SessionStatus::Starting->value, SessionStatus::Running->value]));
    }

    public function forOwner(string $owner): array
    {
        return $this->map($this->query()->where('owner', $owner));
    }

    public function all(): array
    {
        return $this->map($this->query());
    }

    public function delete(string $id): void
    {
        $this->query()->where('id', $id)->delete();
    }

    public function purgeEndedBefore(DateTimeInterface $before): int
    {
        return $this->query()
            ->whereNotIn('status', [SessionStatus::Starting->value, SessionStatus::Running->value])
            ->where(fn (Builder $query) => $query->where('terminated_at', '<', $before)->orWhere(fn (Builder $q) => $q->whereNull('terminated_at')->where('updated_at', '<', $before)))
            ->delete();
    }

    /** @return list<SessionRecord> */
    private function map(Builder $query): array
    {
        return $query->orderBy('created_at')->orderBy('id')->get()->map(fn ($row) => SessionRecord::fromArray((array) $row))->all();
    }

    private function query(): Builder
    {
        return $this->db->connection($this->connection)->table($this->table);
    }

    private function date(?string $iso): ?string
    {
        return $iso ? date('Y-m-d H:i:s', strtotime($iso)) : null;
    }
}
