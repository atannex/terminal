<?php

declare(strict_types=1);

namespace Atannex\Terminal\Tests\Feature;

use Atannex\Terminal\Http\Controllers\CommandController;
use Atannex\Terminal\Tests\TestCase;
use Illuminate\Testing\TestResponse;

class CommandModeTest extends TestCase
{
    /** @return array{0: string, 1: array{code: int, cwd: string}} */
    private function ran(TestResponse $response): array
    {
        [$output, $trailer] = explode(CommandController::TRAILER, $response->assertOk()->streamedContent(), 2);

        return [$output, json_decode($trailer, true)];
    }

    public function test_a_command_runs_and_its_output_comes_back(): void
    {
        [$output, $end] = $this->ran($this->signedIn()->postJson('/terminal/run', ['command' => 'echo hi; echo oops >&2']));

        $this->assertSame("hi\noops\n", $output);
        $this->assertSame(0, $end['code']);
        $this->assertSame(base_path(), $end['cwd']);
    }

    public function test_the_folder_a_command_ends_in_is_handed_back(): void
    {
        [, $end] = $this->ran($this->signedIn()->postJson('/terminal/run', ['command' => 'cd /tmp']));
        $this->assertSame(realpath('/tmp'), $end['cwd']);

        [$output] = $this->ran($this->postJson('/terminal/run', ['command' => 'pwd', 'cwd' => $end['cwd']]));
        $this->assertSame(realpath('/tmp')."\n", $output);

        // A folder that doesn't exist falls back to the start folder.
        [$output] = $this->ran($this->postJson('/terminal/run', ['command' => 'pwd', 'cwd' => '/does/not/exist']));
        $this->assertSame(base_path()."\n", $output);
    }

    public function test_exit_codes_come_back(): void
    {
        [, $end] = $this->ran($this->signedIn()->postJson('/terminal/run', ['command' => 'exit 3']));
        $this->assertSame(3, $end['code']);

        [$output, $end] = $this->ran($this->postJson('/terminal/run', ['command' => 'definitely-not-a-command-xyz']));
        $this->assertSame(127, $end['code']);
        $this->assertStringContainsString('not found', $output);
    }

    public function test_a_command_that_runs_too_long_is_stopped(): void
    {
        config(['terminal.process.command_timeout' => 1]);

        $started = microtime(true);
        [$output, $end] = $this->ran($this->signedIn()->postJson('/terminal/run', ['command' => 'sleep 20']));

        $this->assertSame(124, $end['code']);
        $this->assertStringContainsString('more than 1 seconds', $output);
        $this->assertLessThan(10, microtime(true) - $started);
    }

    public function test_output_past_the_limit_stops_the_command(): void
    {
        config(['terminal.process.max_output_size' => 2048]);

        [$output] = $this->ran($this->signedIn()->postJson('/terminal/run', ['command' => 'yes']));

        $this->assertLessThan(2400, strlen($output));
        $this->assertStringContainsString('more than 2048 bytes', $output);
    }

    public function test_the_apps_own_variables_do_not_reach_the_shell(): void
    {
        putenv('APP_SECRET_FOR_TEST=leaked');

        try {
            [$output] = $this->ran($this->signedIn()->postJson('/terminal/run', ['command' => 'echo "[${APP_SECRET_FOR_TEST}]"; echo "$TERM"']));
        } finally {
            putenv('APP_SECRET_FOR_TEST');
        }

        $this->assertSame("[]\nxterm-256color\n", $output);
    }

    public function test_commands_are_found_when_the_web_server_gives_a_bare_path(): void
    {
        $where = trim((string) shell_exec('command -v composer'));
        if ($where === '') {
            $this->markTestSkipped('composer is not installed here.');
        }

        $path = getenv('PATH');
        config(['terminal.shell.path' => dirname($where)]);
        putenv('PATH=/nonexistent');

        try {
            [$output, $end] = $this->ran($this->signedIn()->postJson('/terminal/run', ['command' => 'command -v composer']));
        } finally {
            putenv("PATH={$path}");
        }

        $this->assertSame(0, $end['code'], $output);
        $this->assertStringEndsWith("composer\n", $output);
    }

    public function test_php_means_the_command_line_php(): void
    {
        [$output] = $this->ran($this->signedIn()->postJson('/terminal/run', ['command' => 'php -r "echo PHP_SAPI;"']));

        $this->assertSame('cli', $output);
    }

    public function test_commands_are_audited_only_when_asked(): void
    {
        $this->ran($this->signedIn()->postJson('/terminal/run', ['command' => 'echo secret-token-123']));
        $this->assertDatabaseMissing('terminal_audit_logs', ['metadata' => json_encode(['target' => 'local', 'cwd' => base_path(), 'command' => 'echo secret-token-123'], JSON_UNESCAPED_SLASHES)]);
        $this->assertStringNotContainsString('secret-token-123', (string) \DB::table('terminal_audit_logs')->pluck('metadata')->implode(' '));

        config(['terminal.audit.commands' => true]);
        $this->ran($this->postJson('/terminal/run', ['command' => 'echo logged-on-purpose']));
        $this->assertStringContainsString('logged-on-purpose', (string) \DB::table('terminal_audit_logs')->pluck('metadata')->implode(' '));
    }

    public function test_input_is_validated(): void
    {
        $this->signedIn()->postJson('/terminal/run', [])->assertStatus(422);
        $this->postJson('/terminal/run', ['command' => str_repeat('x', 8001)])->assertStatus(422);
        $this->postJson('/terminal/run', ['command' => 'id', 'target' => '../../x'])->assertStatus(422);
    }
}
