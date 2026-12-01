<?php

declare(strict_types=1);

namespace Atannex\Terminal\Sessions;

/**
 * A running session's channel: the folder its worker (bin/terminal-worker)
 * and the web requests share. Output is read by absolute offset, so a page
 * that reconnects carries on where it stopped and never sees a byte twice.
 */
final class Runtime
{
    /** Seconds without a heartbeat before the worker counts as gone. */
    public const BEAT_TIMEOUT = 6;

    public function __construct(public readonly string $path) {}

    public function exists(): bool
    {
        return is_file($this->path.'/meta.json');
    }

    public function alive(): bool
    {
        if ($this->ending() !== null) {
            return false;
        }

        clearstatcache(true, $this->path.'/beat');
        $beat = @filemtime($this->path.'/beat');

        return $beat !== false && time() - $beat <= self::BEAT_TIMEOUT;
    }

    /** The worker's process id, while it runs. */
    public function pid(): ?int
    {
        $pid = (int) @file_get_contents($this->path.'/beat');

        return $pid > 0 ? $pid : null;
    }

    /** @return array{code: int, reason: string, ended_at: int}|null how the worker ended; null while it runs */
    public function ending(): ?array
    {
        $exit = @json_decode((string) @file_get_contents($this->path.'/exit.json'), true);

        return is_array($exit) ? $exit : null;
    }

    /** The worker vanished without writing how it ended. */
    public function lost(): bool
    {
        return is_file($this->path.'/started') && $this->ending() === null && ! $this->alive();
    }

    /** @return array{offset: int, from: int, data: string} output from $offset (or the oldest still kept), and where to read next */
    public function read(int $offset, int $max = 262144): array
    {
        $lock = @fopen($this->path.'/lock', 'c');
        if ($lock) {
            flock($lock, LOCK_SH);
        }

        try {
            $base = (int) @file_get_contents($this->path.'/base');
            clearstatcache(true, $this->path.'/out');
            $end = $base + (int) @filesize($this->path.'/out');
            $from = min(max($offset, $base), $end);

            if ($from >= $end) {
                return ['offset' => $end, 'from' => $from, 'data' => ''];
            }

            $handle = fopen($this->path.'/out', 'rb');
            fseek($handle, $from - $base);
            $data = (string) fread($handle, $max);
            fclose($handle);

            return ['offset' => $from + strlen($data), 'from' => $from, 'data' => $data];
        } finally {
            if ($lock) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    public function end(): int
    {
        clearstatcache(true, $this->path.'/out');

        return (int) @file_get_contents($this->path.'/base') + (int) @filesize($this->path.'/out');
    }

    public function write(string $data): void
    {
        $handle = fopen($this->path.'/in', 'ab');
        flock($handle, LOCK_EX);
        fwrite($handle, $data);
        fflush($handle);
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    public function resize(int $cols, int $rows): void
    {
        file_put_contents($this->path.'/size', "{$rows} {$cols}");
        touch($this->path.'/resize');
    }

    /** Someone is still watching: keeps the session from going idle. */
    public function seen(): void
    {
        @touch($this->path.'/seen');
    }

    public function lastSeen(): int
    {
        clearstatcache(true, $this->path.'/seen');

        return (int) @filemtime($this->path.'/seen');
    }

    /** Asks the worker to hang up, saying why. */
    public function stop(string $reason = 'terminated'): void
    {
        @file_put_contents($this->path.'/stop', $reason);
    }

    public function remove(): void
    {
        self::deleteDirectory($this->path);
    }

    public static function deleteDirectory(string $dir): void
    {
        foreach (array_diff(@scandir($dir) ?: [], ['.', '..']) as $name) {
            $file = $dir.'/'.$name;
            is_dir($file) && ! is_link($file) ? self::deleteDirectory($file) : @unlink($file);
        }

        @rmdir($dir);
    }
}
