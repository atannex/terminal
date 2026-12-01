<?php

declare(strict_types=1);

namespace Atannex\Terminal\Tests\Unit;

use Atannex\Terminal\Sessions\Runtime;
use Atannex\Terminal\Tests\TestCase;

class RuntimeTest extends TestCase
{
    private function runtime(string $out, int $base): Runtime
    {
        $dir = $this->storage.'/sessions/'.str_repeat('a', 40);
        @mkdir($dir, 0700, true);
        file_put_contents($dir.'/out', $out);
        file_put_contents($dir.'/base', (string) $base);

        return new Runtime($dir);
    }

    public function test_output_is_read_by_absolute_offset(): void
    {
        $runtime = $this->runtime('hello world', 0);

        $this->assertSame(['offset' => 11, 'from' => 0, 'data' => 'hello world'], $runtime->read(0));
        $this->assertSame(['offset' => 11, 'from' => 6, 'data' => 'world'], $runtime->read(6));
        $this->assertSame(['offset' => 11, 'from' => 11, 'data' => ''], $runtime->read(11));
        $this->assertSame(['offset' => 11, 'from' => 11, 'data' => ''], $runtime->read(500));
        $this->assertSame(['offset' => 5, 'from' => 0, 'data' => 'hello'], $runtime->read(0, 5));
    }

    public function test_output_already_dropped_starts_at_what_is_kept(): void
    {
        $runtime = $this->runtime('kept', 1000);

        $this->assertSame(['offset' => 1004, 'from' => 1000, 'data' => 'kept'], $runtime->read(10));
        $this->assertSame(['offset' => 1004, 'from' => 1002, 'data' => 'pt'], $runtime->read(1002));
        $this->assertSame(1004, $runtime->end());
    }

    public function test_input_is_queued_in_order(): void
    {
        $runtime = $this->runtime('', 0);
        $runtime->write('ls');
        $runtime->write("\r");

        $this->assertSame("ls\r", file_get_contents($runtime->path.'/in'));
    }

    public function test_without_a_heartbeat_the_worker_is_not_alive(): void
    {
        $runtime = $this->runtime('', 0);
        $this->assertFalse($runtime->alive());

        file_put_contents($runtime->path.'/beat', '123');
        $this->assertTrue($runtime->alive());
        $this->assertSame(123, $runtime->pid());

        touch($runtime->path.'/beat', time() - 60);
        $this->assertFalse($runtime->alive());

        touch($runtime->path.'/started');
        $this->assertTrue($runtime->lost());
    }
}
