<?php

declare(strict_types=1);

namespace Atannex\Terminal\Audit;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The audit trail: sessions opened, closed and refused, access denied, and,
 * only when audit.commands is on, each line typed. To the log channel and,
 * once migrated, the terminal_audit_logs table. Never terminal output.
 */
class AuditLogger
{
    private ?bool $tableExists = null;

    public function __construct(
        private readonly array $config,
        private readonly ConnectionResolverInterface $db,
        private readonly ?string $connection,
    ) {}

    /** @param array<string, mixed> $metadata */
    public function record(string $event, array $metadata = [], ?string $sessionId = null, ?Authenticatable $user = null, ?string $ip = null): void
    {
        if (! ($this->config['enabled'] ?? true)) {
            return;
        }

        $context = array_filter([
            'session' => $sessionId,
            'user' => $user ? get_class($user).':'.$user->getAuthIdentifier() : null,
            'ip' => $ip,
            ...$metadata,
        ], fn ($value) => $value !== null);

        $channel = $this->config['channel'] ?? null;
        ($channel ? Log::channel($channel) : Log::getFacadeRoot())->info('[terminal] '.$event, $context);

        if (($this->config['database'] ?? true) && $this->hasTable()) {
            try {
                $this->db->connection($this->connection)->table($this->table())->insert([
                    'terminal_session_id' => $sessionId,
                    'user_type' => $user ? get_class($user) : null,
                    'user_id' => $user ? (string) $user->getAuthIdentifier() : null,
                    'event' => mb_substr($event, 0, 64),
                    'metadata' => $metadata === [] ? null : json_encode($metadata, JSON_UNESCAPED_SLASHES),
                    'ip_address' => $ip,
                    'created_at' => now(),
                ]);
            } catch (Throwable $e) {
                Log::warning('[terminal] the audit log could not be written to the database: '.$e->getMessage());
            }
        }
    }

    public function recordsCommands(): bool
    {
        return (bool) ($this->config['enabled'] ?? true) && (bool) ($this->config['commands'] ?? false);
    }

    /**
     * Follows what is typed into a live session and records each line on Enter
     * (only when audit.commands is on). A best guess: arrow keys, completion and
     * full-screen programs are not replayed.
     */
    public function keystrokes(string $lineFile, string $data, ?string $sessionId, ?Authenticatable $user, ?string $ip): void
    {
        if (! $this->recordsCommands()) {
            return;
        }

        $line = (string) @file_get_contents($lineFile);
        $data = (string) preg_replace('/\x1b(\[[0-9;?]*[ -\/]*[@-~]|O.|.)/s', '', $data);

        foreach (preg_split('//u', $data, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
            if ($char === "\r" || $char === "\n") {
                if (trim($line) !== '') {
                    $this->record('command', ['command' => trim($line)], $sessionId, $user, $ip);
                }
                $line = '';
            } elseif ($char === "\x7f" || $char === "\x08") {
                $line = mb_substr($line, 0, -1);
            } elseif ($char === "\x03" || $char === "\x15") {
                $line = '';
            } elseif (! preg_match('/[\x00-\x1f]/', $char) && mb_strlen($line) < 4000) {
                $line .= $char;
            }
        }

        @file_put_contents($lineFile, $line);
    }

    /** Forgets entries older than audit.retention_days. @return int how many */
    public function purge(): int
    {
        $days = (int) ($this->config['retention_days'] ?? 90);
        if ($days <= 0 || ! $this->hasTable()) {
            return 0;
        }

        return $this->db->connection($this->connection)->table($this->table())->where('created_at', '<', now()->subDays($days))->delete();
    }

    public function hasTable(): bool
    {
        try {
            return $this->tableExists ??= $this->db->connection($this->connection)->getSchemaBuilder()->hasTable($this->table());
        } catch (Throwable) {
            return $this->tableExists = false;
        }
    }

    private function table(): string
    {
        return (string) ($this->config['table'] ?? 'terminal_audit_logs');
    }
}
