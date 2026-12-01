<?php

declare(strict_types=1);

namespace Atannex\Terminal\Processes;

use Atannex\Terminal\Exceptions\TerminalProcessException;
use Atannex\Terminal\Support\Environment;

/**
 * Runs one command for command mode and hands its output on as it comes,
 * with a time limit and an output limit, stopping everything it started.
 *
 * Not Symfony Process: on Linux its reader drains a pipe until it is
 * momentarily empty in one call, so a program that writes faster than it is
 * read (`yes`) holds that call, and its memory, without end. Here every read
 * is at most 64 kB, between which the limits are checked. The program gets
 * its own process group (setsid), so stopping it stops what it started too.
 */
class CommandRunner
{
    public const TIMED_OUT = 124;

    public const TOO_MUCH_OUTPUT = 141;

    public function __construct(private readonly Environment $environment) {}

    /**
     * @param  list<string>  $argv  an argument list (no shell line)
     * @param  callable(string): void  $output  gets each piece of output (stdout and stderr together)
     * @param  callable(): bool|null  $abandoned  true when nobody is listening any more (the browser left)
     * @return array{code: int, timed_out: bool, too_much: bool}
     */
    public function run(array $argv, ?string $cwd, array $env, int $timeout, int $limit, callable $output, ?callable $abandoned = null): array
    {
        $setsid = function_exists('posix_kill') ? $this->environment->find('setsid') : null;
        if ($setsid !== null) {
            array_unshift($argv, $setsid);
        }
        // Nothing the request has open (the web server's socket among it) is handed down.
        $argv = CleanSlate::wrap($argv, $this->environment->find('bash'));

        $process = @proc_open($argv, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $cwd, $env);
        if (! is_resource($process)) {
            throw new TerminalProcessException(error_get_last()['message'] ?? 'proc_open failed');
        }

        $stdout = $pipes[1];
        stream_set_blocking($stdout, false);
        $pid = (int) proc_get_status($process)['pid'];
        $started = microtime(true);
        $sent = 0;
        $timedOut = $tooMuch = false;
        $code = null;

        while (true) {
            $read = [$stdout];
            $write = $except = null;

            if (@stream_select($read, $write, $except, 0, 50000)) {
                $chunk = fread($stdout, 65536);
                if ($chunk !== false && $chunk !== '') {
                    if ($sent + strlen($chunk) > $limit) {
                        $output(substr($chunk, 0, $limit - $sent));
                        $tooMuch = true;
                    } else {
                        $sent += strlen($chunk);
                        $output($chunk);
                    }
                } elseif (feof($stdout)) {
                    break;
                }
            }

            $status = proc_get_status($process);
            if (! $status['running']) {
                $code = $status['exitcode'];
                // What it printed last, still within the limit.
                while (! $tooMuch && ($chunk = fread($stdout, 65536)) !== false && $chunk !== '') {
                    $take = substr($chunk, 0, max(0, $limit - $sent));
                    $sent += strlen($take);
                    $output($take);
                    $tooMuch = strlen($take) < strlen($chunk);
                }
                break;
            }

            $timedOut = microtime(true) - $started > $timeout;
            if ($tooMuch || $timedOut || ($abandoned && $abandoned())) {
                $this->stop($process, $pid, $setsid !== null);
                break;
            }
        }

        fclose($stdout);
        $closed = proc_close($process);
        $code ??= $closed;

        return [
            'code' => $timedOut ? self::TIMED_OUT : ($tooMuch ? self::TOO_MUCH_OUTPUT : (int) $code),
            'timed_out' => $timedOut,
            'too_much' => $tooMuch,
        ];
    }

    /** Hangs up the whole process group, then forces it. */
    private function stop($process, int $pid, bool $grouped): void
    {
        $grouped ? @posix_kill(-$pid, SIGTERM) : proc_terminate($process, 15);

        for ($i = 0; $i < 20 && proc_get_status($process)['running']; $i++) {
            usleep(25000);
        }

        if (proc_get_status($process)['running'] || $grouped) {
            $grouped ? @posix_kill(-$pid, SIGKILL) : proc_terminate($process, 9);
        }
    }
}
