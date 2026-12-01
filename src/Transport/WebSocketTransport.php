<?php

declare(strict_types=1);

namespace Atannex\Terminal\Transport;

use Atannex\Terminal\Contracts\Transport;
use Atannex\Terminal\Sessions\TerminalSession;

/**
 * Output pushed over WebSockets through Laravel Reverb, or any server that
 * speaks the Pusher protocol. The session worker publishes each piece of
 * output to the session's private channel as it is produced, marked with
 * its byte offsets; the browser applies them in order, skips what it has,
 * and fills any gap over HTTP. Joining the channel is authorized by the
 * package (only the session's owner), not by the app's broadcasting routes.
 */
final class WebSocketTransport implements Transport
{
    public const EVENT = 'output';

    /** @param array{app_id: string, key: string, secret: string, host: string, port: int, scheme: string, client_host: string, client_port: int, client_scheme: string} $credentials */
    public function __construct(private readonly array $credentials) {}

    public static function channel(string $sessionId): string
    {
        return 'private-terminal-session.'.$sessionId;
    }

    public function name(): string
    {
        return 'websocket';
    }

    public function problem(): ?string
    {
        foreach (['app_id', 'key', 'secret', 'host'] as $key) {
            if (($this->credentials[$key] ?? '') === '') {
                return "WebSockets need a {$key}: set TERMINAL_WS_* or a Reverb/Pusher connection in config/broadcasting.php.";
            }
        }

        return null;
    }

    public function client(TerminalSession $session): array
    {
        return [
            'driver' => 'websocket',
            'key' => $this->credentials['key'],
            'host' => $this->credentials['client_host'],
            'port' => $this->credentials['client_port'],
            'tls' => $this->credentials['client_scheme'] === 'https',
            'channel' => self::channel($session->id()),
            'event' => self::EVENT,
        ];
    }

    public function worker(string $sessionId): ?array
    {
        $path = '/apps/'.$this->credentials['app_id'].'/events';

        return [
            'url' => $this->credentials['scheme'].'://'.$this->credentials['host'].':'.$this->credentials['port'].$path,
            'path' => $path,
            'key' => $this->credentials['key'],
            'secret' => $this->credentials['secret'],
            'channel' => self::channel($sessionId),
            'event' => self::EVENT,
        ];
    }

    public function signer(): PusherSigner
    {
        return new PusherSigner($this->credentials['key'], $this->credentials['secret']);
    }
}
