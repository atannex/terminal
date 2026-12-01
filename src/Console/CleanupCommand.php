<?php

declare(strict_types=1);

namespace Atannex\Terminal\Console;

use Atannex\Terminal\TerminalManager;
use Illuminate\Console\Command;

/**
 * Ends sessions that outlived their limits or lost their worker, removes
 * what ended sessions left on disk, and forgets records and audit entries
 * past their retention. Safe to run any time; schedule it hourly.
 */
class CleanupCommand extends Command
{
    protected $signature = 'terminal:cleanup {--minutes=10 : Keep the files of ended sessions this long}';

    protected $description = 'Clean up expired terminal sessions and abandoned processes';

    public function handle(TerminalManager $terminal): int
    {
        $summary = $terminal->cleanup(max(0, (int) $this->option('minutes')) * 60);

        $this->components->twoColumnDetail('Sessions brought up to date', (string) $summary['reconciled']);
        $this->components->twoColumnDetail('Workers asked to stop', (string) $summary['stopped']);
        $this->components->twoColumnDetail('Session folders removed', (string) $summary['removed']);
        $this->components->twoColumnDetail('Old records forgotten', (string) $summary['purged']);

        return self::SUCCESS;
    }
}
