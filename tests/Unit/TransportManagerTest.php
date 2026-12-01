<?php

declare(strict_types=1);

namespace Atannex\Terminal\Tests\Unit;

use Atannex\Terminal\Sessions\TerminalSession;
use Atannex\Terminal\Support\Capabilities;
use Atannex\Terminal\Support\Environment;
use Atannex\Terminal\Tests\TestCase;
use Atannex\Terminal\Transport\TransportManager;

class TransportManagerTest extends TestCase
{
    private function manager(array $transport, array $broadcasting = []): TransportManager
    {
        return new TransportManager($transport, $broadcasting, new Capabilities(new Environment([]), $this->storage));
    }

    public function test_auto_uses_websockets_once_credentials_are_there(): void
    {
        $this->assertSame('stream', $this->manager(['driver' => 'auto'])->transport()->name());

        $reverb = ['connections' => ['reverb' => ['driver' => 'reverb', 'key' => 'k', 'secret' => 's', 'app_id' => '1', 'options' => ['host' => 'ws.example.com', 'port' => 443, 'scheme' => 'https']]]];
        $manager = $this->manager(['driver' => 'auto', 'websocket' => ['connection' => 'reverb']], $reverb);

        $this->assertSame('websocket', $manager->transport()->name());
        $this->assertSame(['app_id' => '1', 'key' => 'k', 'secret' => 's', 'host' => 'ws.example.com', 'port' => 443, 'scheme' => 'https', 'client_host' => 'ws.example.com', 'client_port' => 443, 'client_scheme' => 'https'], $manager->credentials());
    }

    public function test_explicit_settings_win_and_the_browser_never_gets_the_secret(): void
    {
        $manager = $this->manager(['driver' => 'websocket', 'websocket' => ['key' => 'mine', 'secret' => 'shh', 'app_id' => '9', 'host' => '127.0.0.1', 'port' => 8080, 'client_host' => 'ws.example.com', 'client_port' => 443, 'client_scheme' => 'https']]);
        $transport = $manager->websocket();

        $this->assertNull($transport->problem());
        $this->assertSame('http://127.0.0.1:8080/apps/9/events', $transport->worker('x')['url']);
        $this->assertSame('shh', $transport->worker('x')['secret']);
        $this->assertSame('private-terminal-session.x', $transport->worker('x')['channel']);

        $session = $this->createMock(TerminalSession::class);
        $session->method('id')->willReturn('x');
        $client = $transport->client($session);
        $this->assertArrayNotHasKey('secret', $client);
        $this->assertSame(['ws.example.com', 443, true], [$client['host'], $client['port'], $client['tls']]);
    }

    public function test_incomplete_websocket_settings_are_explained(): void
    {
        $this->assertStringContainsString('need a key', (string) $this->manager(['driver' => 'websocket', 'websocket' => ['app_id' => '1', 'host' => 'h']])->websocket()->problem());
    }

    public function test_poll_can_be_asked_for(): void
    {
        $this->assertSame('poll', $this->manager(['driver' => 'poll'])->transport()->name());
    }
}
