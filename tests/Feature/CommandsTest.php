<?php

declare(strict_types=1);

namespace Atannex\Terminal\Tests\Feature;

use Atannex\Terminal\Facades\Terminal;
use Atannex\Terminal\Tests\TestCase;
use Illuminate\Support\Facades\File;

class CommandsTest extends TestCase
{
    public function test_install_publishes_the_config_and_explains_the_next_steps(): void
    {
        File::delete(config_path('terminal.php'));

        $this->artisan('terminal:install')
            ->expectsOutputToContain('Published config/terminal.php')
            ->expectsOutputToContain('TERMINAL_ENABLED=true')
            ->expectsOutputToContain('Terminal::auth')
            ->assertSuccessful();

        $this->assertFileExists(config_path('terminal.php'));
        File::delete(config_path('terminal.php'));
    }

    public function test_diagnose_reports_pass_warn_and_fail(): void
    {
        // Read the whole output: how the console splits it into writes differs between Laravel versions.
        $this->assertSame(0, \Artisan::call('terminal:diagnose'));
        $output = \Artisan::output();
        foreach (['PASS', 'Operating system', 'PTY', 'Migrations', 'Authorization'] as $expected) {
            $this->assertStringContainsString($expected, $output);
        }

        config(['terminal.targets.gone' => ['driver' => 'ssh', 'host' => 'example.invalid', 'username' => 'deploy']]);
        $this->assertSame(1, \Artisan::call('terminal:diagnose'));
        $this->assertStringContainsString('FAIL', \Artisan::output());
    }

    public function test_diagnose_speaks_json(): void
    {
        \Artisan::call('terminal:diagnose', ['--json' => true]);

        $checks = json_decode(\Artisan::output(), true);
        $this->assertNotEmpty($checks);
        $this->assertSame(['group', 'check', 'status', 'detail'], array_keys($checks[0]));
    }

    public function test_diagnose_can_start_a_real_session(): void
    {
        $this->liveSessionsPossible();

        $this->artisan('terminal:diagnose', ['--spawn' => true])
            ->expectsOutputToContain('ran a command and answered')
            ->assertSuccessful();
    }

    public function test_status_sessions_and_cleanup(): void
    {
        $this->liveSessionsPossible();
        $session = Terminal::create(['owner' => 'tests', 'target' => 'local']);

        $this->artisan('terminal:status')->expectsOutputToContain('1 of 10 allowed')->assertSuccessful();
        $this->artisan('terminal:sessions')->expectsOutputToContain($session->id())->assertSuccessful();
        $this->artisan('terminal:sessions', ['--kill' => $session->id()])->expectsOutputToContain('Closed')->assertSuccessful();
        $this->artisan('terminal:sessions')->expectsOutputToContain('No running terminal sessions')->assertSuccessful();
        $this->artisan('terminal:sessions', ['--all' => true])->expectsOutputToContain('terminated')->assertSuccessful();

        $this->eventually(fn () => $session->runtime()->ending() !== null, 5);
        $this->artisan('terminal:cleanup', ['--minutes' => 0])->expectsOutputToContain('Session folders removed')->assertSuccessful();
        $this->assertDirectoryDoesNotExist($session->runtime()->path);
    }

    public function test_cleanup_forgets_old_records_and_audit_entries(): void
    {
        \DB::table('terminal_sessions')->insert(['id' => str_repeat('o', 40), 'owner' => 'x', 'target' => 'local', 'driver' => 'local', 'status' => 'exited', 'terminated_at' => now()->subDays(30), 'created_at' => now()->subDays(30), 'updated_at' => now()->subDays(30)]);
        \DB::table('terminal_audit_logs')->insert(['event' => 'old', 'created_at' => now()->subDays(400)]);

        $this->artisan('terminal:cleanup')->assertSuccessful();

        $this->assertDatabaseMissing('terminal_sessions', ['id' => str_repeat('o', 40)]);
        $this->assertDatabaseMissing('terminal_audit_logs', ['event' => 'old']);
    }
}
