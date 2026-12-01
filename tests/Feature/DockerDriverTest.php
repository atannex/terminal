<?php

declare(strict_types=1);

namespace Atannex\Terminal\Tests\Feature;

use Atannex\Terminal\Http\Controllers\CommandController;
use Atannex\Terminal\Tests\TestCase;

/**
 * Against a real container: a throwaway one made from a small image that is
 * already on this machine (nothing is downloaded), removed afterwards.
 */
class DockerDriverTest extends TestCase
{
    private const IMAGE = 'redis:7-alpine';

    private static ?string $container = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (self::$container === null) {
            $docker = trim((string) shell_exec('command -v docker'));
            if ($docker === '' || trim((string) shell_exec('docker image inspect '.self::IMAGE.' --format ok 2>/dev/null')) !== 'ok') {
                $this->markTestSkipped('Docker, or the '.self::IMAGE.' image, is not available here.');
            }

            self::$container = 'atannex-terminal-test-'.getmypid();
            shell_exec('docker run -d --rm --name '.escapeshellarg(self::$container).' --entrypoint sleep '.self::IMAGE.' 600 2>&1');
            $name = self::$container;
            register_shutdown_function(fn () => shell_exec('docker rm -f '.escapeshellarg($name).' >/dev/null 2>&1'));
        }

        config(['terminal.targets.box' => [
            'driver' => 'docker',
            'label' => 'Test container',
            'container' => self::$container,
            'shell' => '/bin/sh',
            'workdir' => '/tmp',
        ]]);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$container !== null) {
            shell_exec('docker rm -f '.escapeshellarg(self::$container).' 2>&1');
            self::$container = null;
        }

        parent::tearDownAfterClass();
    }

    public function test_a_live_session_runs_inside_the_container(): void
    {
        $this->liveSessionsPossible();

        $id = $this->signedIn()->postJson('/terminal/sessions', ['target' => 'box', 'cols' => 90, 'rows' => 20])->assertCreated()->json('session.id');
        $this->assertDatabaseHas('terminal_sessions', ['id' => $id, 'driver' => 'docker', 'target' => 'box']);

        $this->call('POST', "/terminal/sessions/{$id}/input", [], [], [], ['CONTENT_TYPE' => 'application/octet-stream'], "echo in-\$(hostname)-\$(pwd); stty size\r");

        $hostname = trim((string) shell_exec('docker inspect --format {{.Config.Hostname}} '.escapeshellarg(self::$container)));
        $this->eventually(function () use ($id, $hostname) {
            $output = base64_decode($this->getJson("/terminal/sessions/{$id}/output?offset=0")->json('data'));

            return str_contains($output, "in-{$hostname}-/tmp") && str_contains($output, '20 90');
        }, 10, 'The container shell never answered.');

        $this->deleteJson("/terminal/sessions/{$id}")->assertOk();
    }

    public function test_command_mode_runs_inside_the_container(): void
    {
        $response = $this->signedIn()->postJson('/terminal/run', ['command' => 'cd /etc && cat alpine-release >/dev/null && echo alpine', 'target' => 'box']);
        [$output, $trailer] = explode(CommandController::TRAILER, $response->assertOk()->streamedContent(), 2);

        $this->assertSame("alpine\n", $output);
        $this->assertSame(['code' => 0, 'cwd' => '/etc'], json_decode($trailer, true));
    }

    public function test_a_stopped_or_unknown_container_is_explained(): void
    {
        config(['terminal.targets.gone' => ['driver' => 'docker', 'container' => 'atannex-no-such-container']]);

        $this->signedIn()->postJson('/terminal/sessions', ['target' => 'gone'])->assertStatus(422)->assertJsonFragment(['message' => 'The container [atannex-no-such-container] was not found, or Docker can\'t be reached by this user.']);
        $this->postJson('/terminal/run', ['command' => 'id', 'target' => 'gone'])->assertStatus(422);
    }
}
