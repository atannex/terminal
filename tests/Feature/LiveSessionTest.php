<?php

declare(strict_types=1);

namespace Atannex\Terminal\Tests\Feature;

use Atannex\Terminal\Enums\SessionStatus;
use Atannex\Terminal\Events\TerminalAccessDenied;
use Atannex\Terminal\Events\TerminalInputReceived;
use Atannex\Terminal\Events\TerminalSessionStarted;
use Atannex\Terminal\Events\TerminalSessionStopped;
use Atannex\Terminal\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;

/** Real sessions, as in production: a detached worker and a shell on a PTY. */
class LiveSessionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->liveSessionsPossible();
    }

    private function open(array $body = ['cols' => 100, 'rows' => 30]): string
    {
        return $this->postJson('/terminal/sessions', $body)->assertCreated()->json('session.id');
    }

    private function type(string $id, string $data): TestResponse
    {
        return $this->call('POST', "/terminal/sessions/{$id}/input", [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], $data);
    }

    /** Polls the output until it contains $needle. */
    private function waitFor(string $id, string $needle, int $offset = 0): string
    {
        $seen = '';

        $this->eventually(function () use ($id, $needle, &$offset, &$seen) {
            $answer = $this->getJson("/terminal/sessions/{$id}/output?offset={$offset}")->assertOk();
            $seen .= base64_decode($answer->json('data'));
            $offset = $answer->json('offset');

            return str_contains($seen, $needle);
        }, 8, "Never saw [{$needle}]");

        return $seen;
    }

    private function waitUntilEnded(string $id): array
    {
        return $this->eventually(function () use ($id) {
            $session = $this->getJson("/terminal/sessions/{$id}")->assertOk()->json('session');

            return $session['running'] ? null : $session;
        }, 10, 'The session never ended.');
    }

    public function test_a_shell_starts_and_answers(): void
    {
        Event::fake([TerminalSessionStarted::class, TerminalInputReceived::class]);
        $user = $this->user();
        $id = $this->signedIn($user)->open();

        $this->type($id, "echo hello-\$((40+2))\r")->assertOk();
        $this->waitFor($id, 'hello-42');

        Event::assertDispatched(TerminalSessionStarted::class, fn ($e) => $e->session->id() === $id && $e->user->is($user));
        Event::assertDispatched(TerminalInputReceived::class, fn ($e) => $e->data === "echo hello-\$((40+2))\r");
        $this->assertDatabaseHas('terminal_sessions', ['id' => $id, 'status' => 'running', 'user_id' => (string) $user->id, 'target' => 'local', 'driver' => 'local']);
        $this->assertDatabaseHas('terminal_audit_logs', ['terminal_session_id' => $id, 'event' => 'session started']);
    }

    public function test_it_is_a_real_terminal_that_keeps_its_state(): void
    {
        $id = $this->signedIn()->open(['cols' => 100, 'rows' => 30]);

        $this->type($id, "cd /tmp && export KEPT=yes\r")->assertOk();
        $this->type($id, "[ -t 0 ] && echo tty-\$KEPT-\$(pwd) && stty size\r")->assertOk();

        $output = $this->waitFor($id, '30 100');
        $this->assertStringContainsString('tty-yes-'.realpath('/tmp'), $output);
    }

    public function test_it_resizes(): void
    {
        $id = $this->signedIn()->open();
        $this->waitFor($id, '$');

        $this->postJson("/terminal/sessions/{$id}/resize", ['cols' => 132, 'rows' => 40])->assertOk();
        usleep(300000);
        $this->type($id, "stty size\r");

        $this->waitFor($id, '40 132');
    }

    public function test_ctrl_c_interrupts_and_ctrl_d_ends_the_shell(): void
    {
        $id = $this->signedIn()->open();

        $this->type($id, "sleep 30; echo slept\r");
        usleep(500000);
        $this->type($id, "\x03");
        $this->type($id, "echo after-\$((1+1))\r");
        $output = $this->waitFor($id, 'after-2');
        $this->assertDoesNotMatchRegularExpression('/(?<!echo )slept\r\n/', $output);

        $this->type($id, "\x04");
        $this->assertSame('exited', $this->waitUntilEnded($id)['status']);
    }

    public function test_output_streams_as_ordered_server_sent_events(): void
    {
        config(['terminal.transport.stream_seconds' => 5]);
        $id = $this->signedIn()->open();
        $this->type($id, "echo streamed-ok; exit\r");

        $body = $this->get("/terminal/sessions/{$id}/stream?offset=0")
            ->assertOk()
            ->assertHeader('Content-Type', 'text/event-stream; charset=UTF-8')
            ->streamedContent();

        $this->assertStringContainsString('event: hello', $body);
        $this->assertStringContainsString('event: exit', $body);

        preg_match_all('/event: output\ndata: (.+)\n/', $body, $matches);
        $chunks = array_map(fn ($json) => json_decode($json, true), $matches[1]);
        $expected = 0;
        foreach ($chunks as $chunk) {
            $this->assertSame($expected, $chunk['from'], 'Chunks follow on from each other.');
            $expected = $chunk['to'];
        }
        $this->assertStringContainsString('streamed-ok', implode('', array_map(fn ($c) => base64_decode($c['data']), $chunks)));
    }

    public function test_exit_ends_the_session_with_its_code_and_later_input_is_refused(): void
    {
        Event::fake([TerminalSessionStopped::class]);
        $id = $this->signedIn()->open();
        $this->type($id, "exit 7\r");

        $session = $this->waitUntilEnded($id);
        $this->assertSame('exited', $session['status']);
        $this->assertSame(7, $session['exit_code']);

        $this->type($id, 'x')->assertStatus(410);
        $this->postJson("/terminal/sessions/{$id}/resize", ['cols' => 80, 'rows' => 24])->assertStatus(410);
        Event::assertDispatched(TerminalSessionStopped::class, fn ($e) => $e->status === SessionStatus::Exited && $e->exitCode === 7);
        $this->assertDatabaseHas('terminal_sessions', ['id' => $id, 'status' => 'exited', 'exit_code' => 7]);
    }

    public function test_closing_a_session_ends_its_shell(): void
    {
        $id = $this->signedIn()->open();
        $pid = $this->terminal()->session($id)->runtime()->pid();

        $this->deleteJson("/terminal/sessions/{$id}")->assertOk()->assertJsonPath('session.status', 'terminated');

        $this->eventually(fn () => ! posix_kill($pid, 0), 5, 'The worker kept running.');
        $this->type($id, "id\r")->assertStatus(410);
        $this->assertDatabaseHas('terminal_audit_logs', ['terminal_session_id' => $id, 'event' => 'session terminated']);
    }

    public function test_a_session_is_its_owners_alone(): void
    {
        Event::fake([TerminalAccessDenied::class]);
        $id = $this->signedIn()->open();

        $this->signedIn($this->user());
        $this->getJson("/terminal/sessions/{$id}")->assertNotFound();
        $this->getJson("/terminal/sessions/{$id}/output")->assertNotFound();
        $this->get("/terminal/sessions/{$id}/stream")->assertNotFound();
        $this->type($id, "id\r")->assertNotFound();
        $this->postJson("/terminal/sessions/{$id}/resize", ['cols' => 80, 'rows' => 24])->assertNotFound();
        $this->postJson("/terminal/sessions/{$id}/channel", ['socket_id' => '1.2', 'channel_name' => 'private-terminal-session.'.$id])->assertNotFound();
        $this->deleteJson("/terminal/sessions/{$id}")->assertNotFound();
        $this->getJson('/terminal/sessions')->assertOk()->assertJsonCount(0, 'sessions');

        Event::assertDispatched(TerminalAccessDenied::class, fn ($e) => $e->sessionId === $id);
        $this->assertTrue($this->terminal()->session($id)->isRunning(), 'Still running for its owner.');
    }

    public function test_invalid_session_ids_are_rejected(): void
    {
        $this->signedIn();

        foreach (['nope', str_repeat('a', 40), str_repeat('z', 64), 'abc%2F..%2F'] as $id) {
            $this->getJson("/terminal/sessions/{$id}/output")->assertNotFound();
        }
        $this->getJson('/terminal/sessions/'.str_repeat('a', 65).'/output')->assertNotFound();
    }

    public function test_the_number_of_sessions_is_limited(): void
    {
        config(['terminal.sessions.max_per_user' => 1]);

        $this->signedIn()->open();
        $this->postJson('/terminal/sessions')->assertStatus(429);

        config(['terminal.sessions.max_per_user' => 5, 'terminal.sessions.max_total' => 1]);
        $this->signedIn($this->user())->postJson('/terminal/sessions')->assertStatus(429);
    }

    public function test_a_session_nobody_watches_expires(): void
    {
        config(['terminal.sessions.idle_timeout' => 5]);
        $id = $this->signedIn()->open();

        // Nobody looks (no requests touch it) for longer than the idle timeout.
        $session = $this->terminal()->session($id);
        $this->eventually(fn () => $session->runtime()->ending() !== null, 12, 'It never expired.');

        $this->assertSame(SessionStatus::Expired, $session->status());
        $this->assertSame('idle', $session->record()->metadata['reason']);
    }

    public function test_a_session_ends_at_its_lifetime_even_when_in_use(): void
    {
        config(['terminal.sessions.lifetime' => 10]);
        $id = $this->signedIn()->open();
        $session = $this->terminal()->session($id);

        $this->eventually(function () use ($session) {
            $session->seen();

            return $session->runtime()->ending() !== null;
        }, 15, 'It outlived its lifetime.');

        $this->assertSame(SessionStatus::Expired, $session->status());
        $this->assertSame('lifetime', $session->record()->metadata['reason']);
    }

    public function test_output_kept_for_reconnecting_is_limited(): void
    {
        config(['terminal.process.max_output_size' => 65536]);
        $id = $this->signedIn()->open();

        $this->type($id, "head -c 300000 /dev/zero | tr '\\0' x; echo; echo done-\$((2+2))\r");
        $this->waitFor($id, 'done-4', 0);

        $runtime = $this->terminal()->session($id)->runtime();
        $this->assertLessThanOrEqual(65536, filesize($runtime->path.'/out'));
        $this->assertGreaterThan(300000, $runtime->end());

        // Reading from the start gives what is still kept, starting later.
        $this->assertGreaterThan(0, $this->getJson("/terminal/sessions/{$id}/output?offset=0")->json('from'));
    }

    public function test_process_limits_apply_to_the_shell(): void
    {
        if ($this->terminal()->capabilities()->ptyBackend() !== 'python') {
            $this->markTestSkipped('Resource limits need the python3 PTY backend.');
        }

        config(['terminal.process.limits.memory_mb' => 512, 'terminal.process.limits.file_size_mb' => 1]);
        $id = $this->signedIn()->open();
        $this->type($id, "echo limits-\$(ulimit -v)-\$(ulimit -f)\r");

        $this->waitFor($id, 'limits-524288-1024');
    }

    public function test_a_host_that_kills_the_worker_is_remembered_and_gets_command_mode(): void
    {
        Event::fake([TerminalSessionStopped::class]);
        $id = $this->signedIn()->open();
        $runtime = $this->terminal()->session($id)->runtime();

        posix_kill($runtime->pid(), SIGKILL);
        @unlink($runtime->path.'/beat');
        usleep(200000);

        $this->getJson("/terminal/sessions/{$id}")->assertOk()->assertJsonPath('session.status', 'lost');
        $this->assertSame('command', $this->terminal()->mode());
        $this->getJson('/terminal')->assertOk();
        $this->postJson('/terminal/sessions')->assertStatus(409)->assertJson(['mode' => 'command']);
        Event::assertDispatched(TerminalSessionStopped::class, fn ($e) => $e->status === SessionStatus::Lost);

        $this->terminal()->capabilities()->forget();
    }

    public function test_cleanup_removes_what_ended_sessions_left(): void
    {
        $id = $this->signedIn()->open();
        $this->deleteJson("/terminal/sessions/{$id}")->assertOk();
        $runtime = $this->terminal()->session($id)->runtime();
        $this->eventually(fn () => $runtime->ending() !== null, 5);

        $summary = $this->terminal()->cleanup(0);

        $this->assertSame(1, $summary['removed']);
        $this->assertDirectoryDoesNotExist($runtime->path);
    }

    public function test_cleanup_stops_workers_whose_record_is_gone(): void
    {
        $id = $this->signedIn()->open();
        $runtime = $this->terminal()->session($id)->runtime();
        DB::table('terminal_sessions')->where('id', $id)->delete();

        $this->assertSame(1, $this->terminal()->cleanup(0)['stopped']);
        $this->eventually(fn () => $runtime->ending() !== null, 5, 'The orphaned worker kept running.');
    }

    public function test_a_reloaded_page_reattaches_and_replays(): void
    {
        $id = $this->signedIn()->open();
        $this->type($id, "echo before-reload\r");
        $this->waitFor($id, 'before-reload');

        // The page comes back: it asks for its session, then reads from 0.
        $this->getJson("/terminal/sessions/{$id}")->assertOk()->assertJsonPath('session.running', true);
        $this->assertStringContainsString('before-reload', base64_decode($this->getJson("/terminal/sessions/{$id}/output?offset=0")->json('data')));
    }

    public function test_sessions_work_without_the_database(): void
    {
        config(['terminal.sessions.store' => 'file']);

        $id = $this->signedIn()->open();
        $this->type($id, "echo file-store-ok\r");
        $this->waitFor($id, 'file-store-ok');

        $this->assertDatabaseMissing('terminal_sessions', ['id' => $id]);
        $this->assertFileExists($this->storage.'/records/'.$id.'.json');
    }

    public function test_sessions_do_not_hold_the_web_servers_sockets(): void
    {
        if (! is_dir('/proc/self/fd')) {
            $this->markTestSkipped('Needs /proc (Linux).');
        }

        // Like php-fpm or `artisan serve`: a listening socket open in the process that starts the session.
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $id = $this->signedIn()->open();
        $this->type($id, "sleep 30 &\r");
        $this->waitFor($id, '$');

        $pids = [$this->terminal()->session($id)->runtime()->pid()];
        for ($i = 0; $i < count($pids); $i++) {
            foreach (array_filter(explode("\n", (string) shell_exec('pgrep -P '.(int) $pids[$i]))) as $child) {
                $pids[] = (int) $child;
            }
        }
        $this->assertGreaterThanOrEqual(3, count($pids), 'The worker, the PTY bridge and the shell.');

        foreach ($pids as $pid) {
            foreach (glob("/proc/{$pid}/fd/*") ?: [] as $fd) {
                $this->assertStringStartsNotWith('socket:', (string) @readlink($fd), "Process {$pid} holds a socket it inherited.");
            }
        }

        fclose($server);
    }
}
