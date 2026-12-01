<?php

declare(strict_types=1);

namespace Atannex\Terminal\Console;

use Atannex\Terminal\Exceptions\TerminalException;
use Atannex\Terminal\Support\Capabilities;
use Atannex\Terminal\Support\Diagnostics;
use Atannex\Terminal\TerminalManager;
use Illuminate\Console\Command;

/** What this server allows, PASS / WARN / FAIL, and how the terminal will run on it. */
class DiagnoseCommand extends Command
{
    protected $signature = 'terminal:diagnose
        {--spawn : Start a real session on a target, run a command in it, and close it}
        {--target= : The target for --spawn (default: the default target)}
        {--fresh : Forget what was found before and look again}
        {--json : Print the checks as JSON}';

    protected $description = 'Check what the terminal can do on this server';

    public function handle(Diagnostics $diagnostics, Capabilities $capabilities, TerminalManager $terminal): int
    {
        if ($this->option('fresh')) {
            $capabilities->forget();
        }

        $checks = $diagnostics->run();

        if ($this->option('json')) {
            $this->line(json_encode($checks, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $this->failed($checks) ? self::FAILURE : self::SUCCESS;
        }

        $group = null;
        foreach ($checks as $check) {
            if ($check['group'] !== $group) {
                $this->newLine();
                $this->line('  <options=bold>'.$check['group'].'</>');
                $group = $check['group'];
            }

            $status = match ($check['status']) {
                Diagnostics::PASS => '<fg=green;options=bold>PASS</>',
                Diagnostics::WARN => '<fg=yellow;options=bold>WARN</>',
                default => '<fg=red;options=bold>FAIL</>',
            };
            $this->components->twoColumnDetail("{$status}  {$check['check']}", $check['detail']);
        }

        $spawned = true;
        if ($this->option('spawn')) {
            $this->newLine();
            $spawned = $this->spawn($terminal);
        }

        $this->newLine();
        $counts = array_count_values(array_column($checks, 'status'));
        $this->line(sprintf('  %d passed, %d warnings, %d failed', $counts[Diagnostics::PASS] ?? 0, $counts[Diagnostics::WARN] ?? 0, $counts[Diagnostics::FAIL] ?? 0));

        return $this->failed($checks) || ! $spawned ? self::FAILURE : self::SUCCESS;
    }

    private function spawn(TerminalManager $terminal): bool
    {
        try {
            $session = $terminal->create(['owner' => 'diagnose:'.getmypid(), 'target' => $this->option('target'), 'cols' => 80, 'rows' => 24, 'context' => ['by' => 'terminal:diagnose']]);
        } catch (TerminalException $e) {
            $this->components->error('A live session could not start: '.$e->getMessage());

            return false;
        }

        $session->write("echo atannex-terminal-ok-\$((6*7))\r");
        $deadline = microtime(true) + 8;
        while (! str_contains($session->read(0)['data'], 'atannex-terminal-ok-42') && microtime(true) < $deadline) {
            usleep(100000);
        }

        $ok = str_contains($session->read(0)['data'], 'atannex-terminal-ok-42');
        $session->terminate('diagnose');

        $ok
            ? $this->components->info("PASS  A live session started on [{$session->target()}], ran a command and answered.")
            : $this->components->error("A session started on [{$session->target()}] but did not answer within 8 seconds.");

        return $ok;
    }

    private function failed(array $checks): bool
    {
        return in_array(Diagnostics::FAIL, array_column($checks, 'status'), true);
    }
}
