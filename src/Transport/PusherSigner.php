<?php

declare(strict_types=1);

namespace Atannex\Terminal\Transport;

/** The Pusher protocol's signatures (Laravel Reverb speaks it): private-channel auth, and HTTP API requests. */
final class PusherSigner
{
    public function __construct(
        private readonly string $key,
        private readonly string $secret,
    ) {}

    /** The "auth" a browser presents to join a private channel. */
    public function channelAuth(string $socketId, string $channel): string
    {
        return $this->key.':'.hash_hmac('sha256', $socketId.':'.$channel, $this->secret);
    }

    /**
     * The query string for a request to the HTTP API.
     *
     * @return array<string, string>
     */
    public function query(string $method, string $path, string $body, ?int $time = null): array
    {
        $query = [
            'auth_key' => $this->key,
            'auth_timestamp' => (string) ($time ?? time()),
            'auth_version' => '1.0',
            'body_md5' => md5($body),
        ];
        ksort($query);

        $query['auth_signature'] = hash_hmac('sha256', strtoupper($method)."\n".$path."\n".http_build_query($query), $this->secret);

        return $query;
    }

    public static function validSocketId(string $socketId): bool
    {
        return (bool) preg_match('/^\d+\.\d+$/', $socketId);
    }
}
