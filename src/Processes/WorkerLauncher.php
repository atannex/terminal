<?php

declare(strict_types=1);

namespace Atannex\Terminal\Processes;

use Atannex\Terminal\Exceptions\TerminalProcessException;
use Atannex\Terminal\Support\Environment;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Starts a session's worker (bin/terminal-worker) so that it outlives the
 * request. First without any shell: the worker forks itself into the
 * background (`--detach`, which needs pcntl in the command-line PHP). Where
 * it can't, through `/bin/sh -c '… &'` (with setsid when there is one); that
 * line is made only of paths the package chose, each escaped, never of
 * anything a user sent. Either way it starts with a clean slate of file
 * descriptors (CleanSlate), so it never holds the web server's socket.
 */
class WorkerLauncher
{
    public function __construct(private readonly Environment $environment) {}

    public function launch(string $directory): void
    {
        $php = $this->environment->php() ?? throw new TerminalProcessException(__('No command-line PHP was found to run the session worker; set TERMINAL_PHP.'));
        $worker = $this->worker();
        $env = $this->environment->variables();

        try {
            $process = new Process(CleanSlate::wrap([$php, $worker, '--detach', $directory], $this->environment->find('bash')), $directory, $env, null, 15);
            $process->run();

            if ($process->isSuccessful() && str_starts_with(trim($process->getOutput()), 'detached')) {
                return;
            }
        } catch (Throwable) {
            // Fall through to the shell launch.
        }

        $command = implode(' ', array_map('escapeshellarg', CleanSlate::wrap([$php, $worker, $directory], $this->environment->find('bash'))));
        $setsid = $this->environment->find('setsid');
        $line = ($setsid ? escapeshellarg($setsid).' ' : '').$command.' >/dev/null 2>>'.escapeshellarg($directory.'/worker.log').' </dev/null &';

        try {
            (new Process(['/bin/sh', '-c', $line], $directory, $env, null, 15))->run();
        } catch (Throwable $e) {
            throw new TerminalProcessException(__('The session worker could not be started: :error', ['error' => $e->getMessage()]), 0, $e);
        }
    }

    public function worker(): string
    {
        return dirname(__DIR__, 2).'/bin/terminal-worker';
    }

    public function bridge(): string
    {
        return dirname(__DIR__, 2).'/bin/pty-bridge.py';
    }
}
