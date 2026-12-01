<?php

declare(strict_types=1);

namespace Atannex\Terminal\Console;

use Atannex\Terminal\Terminal;
use Atannex\Terminal\TerminalManager;
use Illuminate\Console\Command;

/** At a glance: on or off, the mode, the transport, the targets, and how many sessions are running. */
class StatusCommand extends Command
{
    protected $signature = 'terminal:status';

    protected $description = 'Show the terminal\'s runtime status';

    public function handle(TerminalManager $terminal): int
    {
        $active = $terminal->active();
        $config = (array) config('terminal.sessions');

        $this->components->twoColumnDetail('Version', Terminal::VERSION);
        $this->components->twoColumnDetail('Enabled', Terminal::enabled() ? '<fg=green>yes</>' : '<fg=yellow>no</>');
        $this->components->twoColumnDetail('Mode', $terminal->mode());
        $this->components->twoColumnDetail('Transport', $terminal->transport()->name());
        $this->components->twoColumnDetail('PTY', $terminal->capabilities()->ptyBackend() ?? 'none');
        $this->components->twoColumnDetail('Targets', implode(', ', array_map(fn ($target) => "{$target->name} ({$target->driver})", $terminal->targets())));
        $this->components->twoColumnDetail('Running sessions', count($active).' of '.(int) ($config['max_total'] ?? 10).' allowed');
        $this->components->twoColumnDetail('Idle timeout / lifetime', (int) ($config['idle_timeout'] ?? 900).'s / '.(int) ($config['lifetime'] ?? 28800).'s');

        return self::SUCCESS;
    }
}
