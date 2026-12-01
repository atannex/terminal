<?php

declare(strict_types=1);

namespace Atannex\Terminal\Transport;

use Atannex\Terminal\Contracts\Transport;
use Atannex\Terminal\Support\Capabilities;

/**
 * Picks how output reaches the browser: config terminal.transport.driver,
 * where "auto" means WebSockets when credentials are configured (from
 * TERMINAL_WS_* or a reverb/pusher broadcasting connection), stream
 * otherwise, and poll under a one-request-at-a-time server.
 */
class TransportManager
{
    public function __construct(
        private readonly array $config,
        private readonly array $broadcasting,
        private readonly Capabilities $capabilities,
    ) {}

    public function transport(): Transport
    {
        $driver = (string) ($this->config['driver'] ?? 'auto');

        if ($driver === 'websocket' || ($driver === 'auto' && $this->websocket()->problem() === null)) {
            return $this->websocket();
        }

        if ($driver === 'poll' || $this->capabilities->singleThreadedServer()) {
            return new HttpTransport('poll');
        }

        return new HttpTransport('stream');
    }

    public function websocket(): WebSocketTransport
    {
        return new WebSocketTransport($this->credentials());
    }

    public function streamSeconds(): int
    {
        return max(5, (int) ($this->config['stream_seconds'] ?? 20));
    }

    /** @return array{app_id: string, key: string, secret: string, host: string, port: int, scheme: string, client_host: string, client_port: int, client_scheme: string} */
    public function credentials(): array
    {
        $ws = (array) ($this->config['websocket'] ?? []);
        $connection = (array) ($this->broadcasting['connections'][$ws['connection'] ?? 'reverb'] ?? []);
        $options = (array) ($connection['options'] ?? []);

        $usable = in_array($connection['driver'] ?? null, ['reverb', 'pusher'], true);
        $pick = fn (string $key, mixed $fromConnection) => (string) (($ws[$key] ?? null) ?: ($usable ? $fromConnection : '') ?: '');

        $scheme = $pick('scheme', $options['scheme'] ?? null) ?: 'http';
        $host = $pick('host', $options['host'] ?? null);
        $port = (int) ($pick('port', $options['port'] ?? null) ?: ($scheme === 'https' ? 443 : 8080));

        return [
            'app_id' => $pick('app_id', $connection['app_id'] ?? null),
            'key' => $pick('key', $connection['key'] ?? null),
            'secret' => $pick('secret', $connection['secret'] ?? null),
            'host' => $host,
            'port' => $port,
            'scheme' => $scheme,
            'client_host' => (string) (($ws['client_host'] ?? null) ?: $host),
            'client_port' => (int) (($ws['client_port'] ?? null) ?: $port),
            'client_scheme' => (string) (($ws['client_scheme'] ?? null) ?: $scheme),
        ];
    }
}
