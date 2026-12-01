<?php

declare(strict_types=1);

namespace Atannex\Terminal\Tests\Feature;

use Atannex\Terminal\Tests\TestCase;
use Illuminate\Support\Facades\Schema;

class MigrationTest extends TestCase
{
    public function test_the_tables_are_created(): void
    {
        $this->assertTrue(Schema::hasColumns('terminal_sessions', ['id', 'user_type', 'user_id', 'owner', 'target', 'driver', 'status', 'process_id', 'exit_code', 'metadata', 'started_at', 'last_activity_at', 'terminated_at', 'created_at', 'updated_at']));
        $this->assertTrue(Schema::hasColumns('terminal_audit_logs', ['id', 'terminal_session_id', 'user_type', 'user_id', 'event', 'metadata', 'ip_address', 'created_at']));
    }

    public function test_they_can_be_rolled_back(): void
    {
        $migration = require __DIR__.'/../../database/migrations/2026_12_01_000000_create_terminal_tables.php';

        $migration->down();
        $this->assertFalse(Schema::hasTable('terminal_sessions'));
        $this->assertFalse(Schema::hasTable('terminal_audit_logs'));

        $migration->up();
        $this->assertTrue(Schema::hasTable('terminal_sessions'));
    }

    public function test_no_terminal_output_is_kept_in_the_database(): void
    {
        foreach (['terminal_sessions', 'terminal_audit_logs'] as $table) {
            $this->assertEmpty(array_intersect(Schema::getColumnListing($table), ['output', 'input', 'data']));
        }
    }
}
