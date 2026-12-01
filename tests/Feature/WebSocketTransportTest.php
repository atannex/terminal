<?php

declare(strict_types=1);

namespace Atannex\Terminal\Tests\Feature;

use Atannex\Terminal\Tests\TestCase;
use Atannex\Terminal\Transport\WebSocketTransport;

/**
 * The worker publishes output to a Pusher-protocol server (what Laravel
 * Reverb speaks): here a stand-in that records each request, so what is
 * published, how it is signed, and in what order can be checked.
 */
class WebSocketTransportTest extends TestCase
{
    private $server;

    private string $log;

    private int $port;

    protected function setUp(): void
    {
        parent::setUp();
        $this->liveSessionsPossible();

        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $this->port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        $this->log = tempnam(sys_get_temp_dir(), 'pusher');
        $this->server = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$this->port}", __DIR__.'/../Fixtures/pusher-server.php'], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes, null, ['PUSHER_LOG' => $this->log, 'PATH' => getenv('PATH')]);
        $this->eventually(fn () => @fsockopen('127.0.0.1', $this->port), 5, 'The stand-in server did not start.');

        config([
            'terminal.transport.driver' => 'websocket',
            'terminal.transport.websocket' => [
                'connection' => null,
                'app_id' => 'test-app',
                'key' => 'test-key',
                'secret' => 'test-secret',
                'host' => '127.0.0.1',
                'port' => $this->port,
                'scheme' => 'http',
            ],
        ]);
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        @unlink($this->log);

        parent::tearDown();
    }

    /** @return list<array{name: string, channels: list<string>, data: array, query: array, body: string, path: string}> */
    private function published(): array
    {
        $events = [];
        foreach (array_filter(explode("\n", (string) file_get_contents($this->log))) as $line) {
            $request = json_decode($line, true);
            $body = json_decode($request['body'], true);
            $events[] = [...$body, 'data' => json_decode($body['data'], true), 'query' => $request['query'], 'body' => $request['body'], 'path' => $request['path']];
        }

        return $events;
    }

    public function test_output_is_pushed_to_the_sessions_private_channel_in_order(): void
    {
        $answer = $this->signedIn()->postJson('/terminal/sessions')->assertCreated();
        $id = $answer->json('session.id');

        $answer->assertJsonPath('transport.driver', 'websocket')
            ->assertJsonPath('transport.key', 'test-key')
            ->assertJsonPath('transport.channel', 'private-terminal-session.'.$id)
            ->assertJsonMissingPath('transport.secret');

        $this->call('POST', "/terminal/sessions/{$id}/input", [], [], [], ['CONTENT_TYPE' => 'application/octet-stream'], "echo pushed-\$((20+22)); exit 5\r");

        $events = $this->eventually(function () {
            $events = $this->published();

            return in_array('ended', array_column($events, 'name'), true) ? $events : null;
        }, 10, 'Nothing ended up published.');

        $output = array_values(array_filter($events, fn ($e) => $e['name'] === 'output'));
        $this->assertNotEmpty($output);

        $expected = 0;
        $text = '';
        foreach ($output as $event) {
            $this->assertSame(['private-terminal-session.'.$id], $event['channels']);
            $this->assertSame($expected, $event['data']['from'], 'Pieces follow on from each other.');
            $expected = $event['data']['to'];
            $text .= base64_decode($event['data']['data']);
        }
        $this->assertStringContainsString('pushed-42', $text);

        $ended = array_values(array_filter($events, fn ($e) => $e['name'] === 'ended'))[0];
        $this->assertSame(5, $ended['data']['code']);
        $this->assertSame($expected, $ended['data']['offset']);
    }

    public function test_each_publish_is_signed_as_the_pusher_http_api_requires(): void
    {
        $id = $this->signedIn()->postJson('/terminal/sessions')->assertCreated()->json('session.id');
        $event = $this->eventually(fn () => $this->published()[0] ?? null, 8, 'Nothing was published.');

        $this->assertSame('/apps/test-app/events', $event['path']);
        $query = $event['query'];
        $signature = $query['auth_signature'];
        unset($query['auth_signature']);
        ksort($query);

        $this->assertSame('test-key', $query['auth_key']);
        $this->assertSame(md5($event['body']), $query['body_md5']);
        $this->assertSame(hash_hmac('sha256', "POST\n/apps/test-app/events\n".http_build_query($query), 'test-secret'), $signature);
        $this->assertEqualsWithDelta(time(), (int) $query['auth_timestamp'], 30);

        $this->deleteJson("/terminal/sessions/{$id}");
    }

    public function test_only_the_owner_may_join_the_channel(): void
    {
        $id = $this->signedIn()->postJson('/terminal/sessions')->assertCreated()->json('session.id');
        $channel = WebSocketTransport::channel($id);

        $this->postJson("/terminal/sessions/{$id}/channel", ['socket_id' => '123.456', 'channel_name' => $channel])
            ->assertOk()
            ->assertJsonPath('auth', 'test-key:'.hash_hmac('sha256', "123.456:{$channel}", 'test-secret'));

        $this->postJson("/terminal/sessions/{$id}/channel", ['socket_id' => '123.456', 'channel_name' => 'private-terminal-session.other'])->assertForbidden();
        $this->postJson("/terminal/sessions/{$id}/channel", ['socket_id' => 'x:1', 'channel_name' => $channel])->assertForbidden();

        $this->signedIn($this->user())->postJson("/terminal/sessions/{$id}/channel", ['socket_id' => '123.456', 'channel_name' => $channel])->assertNotFound();
    }

    public function test_the_heartbeat_keeps_a_websocket_session_alive(): void
    {
        $id = $this->signedIn()->postJson('/terminal/sessions')->assertCreated()->json('session.id');
        $seen = $this->terminal()->session($id)->runtime()->lastSeen();
        sleep(1);

        $this->postJson("/terminal/sessions/{$id}/heartbeat")->assertOk()->assertJsonPath('running', true);
        $this->assertGreaterThan($seen, $this->terminal()->session($id)->runtime()->lastSeen());
    }
}
