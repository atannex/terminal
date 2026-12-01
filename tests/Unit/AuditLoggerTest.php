<?php

declare(strict_types=1);

namespace Atannex\Terminal\Tests\Unit;

use Atannex\Terminal\Audit\AuditLogger;
use Atannex\Terminal\Tests\TestCase;
use Illuminate\Support\Facades\DB;

class AuditLoggerTest extends TestCase
{
    private function logger(array $config = []): AuditLogger
    {
        return new AuditLogger(['enabled' => true, 'database' => true, 'commands' => true, ...$config], $this->app['db'], null);
    }

    public function test_typed_lines_are_recorded_on_enter_when_asked(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'line');
        $logger = $this->logger();

        $logger->keystrokes($file, 'ls -la', 's', null, null);
        $logger->keystrokes($file, "x\x7f\r", 's', null, null);           // a typo rubbed out, then Enter
        $logger->keystrokes($file, "git pu\x1b[Dll\r", 's', null, null);   // an arrow key in the middle
        $logger->keystrokes($file, "nope\x03", 's', null, null);           // Ctrl+C drops the line
        $logger->keystrokes($file, "\r", 's', null, null);
        @unlink($file);

        $commands = DB::table('terminal_audit_logs')->where('event', 'command')->pluck('metadata')->map(fn ($m) => json_decode($m, true)['command'])->all();
        $this->assertSame(['ls -la', 'git pull'], $commands);
    }

    public function test_typed_lines_are_not_recorded_by_default(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'line');
        $this->logger(['commands' => false])->keystrokes($file, "echo secret\r", 's', null, null);
        @unlink($file);

        $this->assertSame(0, DB::table('terminal_audit_logs')->count());
    }

    public function test_nothing_is_recorded_when_switched_off(): void
    {
        $this->logger(['enabled' => false])->record('session started');

        $this->assertSame(0, DB::table('terminal_audit_logs')->count());
    }

    public function test_entries_past_their_retention_are_purged(): void
    {
        DB::table('terminal_audit_logs')->insert([['event' => 'old', 'created_at' => now()->subDays(100)], ['event' => 'new', 'created_at' => now()]]);

        $this->assertSame(1, $this->logger(['retention_days' => 90])->purge());
        $this->assertSame(['new'], DB::table('terminal_audit_logs')->pluck('event')->all());
    }
}
