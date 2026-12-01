<?php

declare(strict_types=1);

namespace Atannex\Terminal\Tests\Unit;

use Atannex\Terminal\Enums\SessionStatus;
use Atannex\Terminal\Sessions\Repositories\FileSessionRepository;
use Atannex\Terminal\Sessions\SessionRecord;
use Atannex\Terminal\Tests\TestCase;
use DateTimeImmutable;

class SessionRecordTest extends TestCase
{
    private function record(string $id = 'abc', SessionStatus $status = SessionStatus::Running): SessionRecord
    {
        return new SessionRecord($id, 'App\Models\User:1', 'App\Models\User', '1', 'local', 'local', $status, metadata: ['label' => 'This server'], createdAt: new DateTimeImmutable('2026-12-01 10:00:00'));
    }

    public function test_it_is_immutable(): void
    {
        $record = $this->record();
        $changed = $record->with(['status' => SessionStatus::Exited, 'exitCode' => 3]);

        $this->assertSame(SessionStatus::Running, $record->status);
        $this->assertSame(SessionStatus::Exited, $changed->status);
        $this->assertSame(3, $changed->exitCode);

        $this->expectException(\InvalidArgumentException::class);
        $record->with(['nope' => 1]);
    }

    public function test_it_round_trips_through_an_array(): void
    {
        $record = $this->record();

        $this->assertEquals($record, SessionRecord::fromArray($record->toArray()));
    }

    public function test_the_file_repository_stores_finds_and_purges(): void
    {
        $repository = new FileSessionRepository($this->storage.'/records');
        $repository->save($this->record('one'));
        $repository->save($this->record('two', SessionStatus::Exited)->with(['terminatedAt' => new DateTimeImmutable('-30 days')]));

        $this->assertSame('one', $repository->find('one')?->id);
        $this->assertNull($repository->find('../../etc/passwd'));
        $this->assertSame(['one'], array_map(fn ($r) => $r->id, $repository->active()));
        $this->assertCount(2, $repository->forOwner('App\Models\User:1'));

        $this->assertSame(1, $repository->purgeEndedBefore(new DateTimeImmutable('-7 days')));
        $this->assertNull($repository->find('two'));
    }
}
