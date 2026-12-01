<?php

declare(strict_types=1);

namespace Atannex\Terminal\Sessions\Repositories;

use Atannex\Terminal\Contracts\SessionRepository;
use Atannex\Terminal\Sessions\SessionRecord;
use DateTimeInterface;

/** Sessions as JSON files, for apps that don't run the package's migrations. */
class FileSessionRepository implements SessionRepository
{
    public function __construct(private readonly string $directory) {}

    public function save(SessionRecord $record): void
    {
        @mkdir($this->directory, 0700, true);
        $data = $record->toArray();
        $data['created_at'] ??= date(DATE_ATOM);
        $data['updated_at'] = date(DATE_ATOM);

        $file = $this->file($record->id);
        file_put_contents($file.'.tmp', json_encode($data, JSON_UNESCAPED_SLASHES), LOCK_EX);
        rename($file.'.tmp', $file);
    }

    public function find(string $id): ?SessionRecord
    {
        if (! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) {
            return null;
        }

        $data = json_decode((string) @file_get_contents($this->file($id)), true);

        return is_array($data) ? SessionRecord::fromArray($data) : null;
    }

    public function active(): array
    {
        return array_values(array_filter($this->all(), fn (SessionRecord $record) => $record->status->active()));
    }

    public function forOwner(string $owner): array
    {
        return array_values(array_filter($this->all(), fn (SessionRecord $record) => $record->owner === $owner));
    }

    public function all(): array
    {
        $records = [];
        foreach (glob($this->directory.'/*.json') ?: [] as $file) {
            if ($record = $this->find(basename($file, '.json'))) {
                $records[] = $record;
            }
        }

        usort($records, fn (SessionRecord $a, SessionRecord $b) => [$a->createdAt, $a->id] <=> [$b->createdAt, $b->id]);

        return $records;
    }

    public function delete(string $id): void
    {
        @unlink($this->file($id));
    }

    public function purgeEndedBefore(DateTimeInterface $before): int
    {
        $count = 0;
        foreach ($this->all() as $record) {
            $ended = $record->terminatedAt ?? $record->createdAt;
            if (! $record->status->active() && $ended !== null && $ended < $before) {
                $this->delete($record->id);
                $count++;
            }
        }

        return $count;
    }

    private function file(string $id): string
    {
        return $this->directory.'/'.$id.'.json';
    }
}
