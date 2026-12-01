<?php

declare(strict_types=1);

namespace Atannex\Terminal\Console;

use Atannex\Terminal\Sessions\TerminalSession;
use Atannex\Terminal\TerminalManager;
use Illuminate\Console\Command;

/** The terminal sessions, and closing them. */
class SessionsCommand extends Command
{
    protected $signature = 'terminal:sessions
        {--all : Include sessions that have ended}
        {--kill= : Close the session with this id}
        {--kill-all : Close every running session}';

    protected $description = 'List terminal sessions, or close them';

    public function handle(TerminalManager $terminal): int
    {
        if ($id = $this->option('kill')) {
            $session = $terminal->session((string) $id);
            if (! $session) {
                $this->components->error("There is no session {$id}.");

                return self::FAILURE;
            }
            $session->terminate('closed by terminal:sessions');
            $this->components->info("Closed {$id}.");

            return self::SUCCESS;
        }

        if ($this->option('kill-all')) {
            $active = $terminal->active();
            foreach ($active as $session) {
                $session->terminate('closed by terminal:sessions');
            }
            $this->components->info('Closed '.count($active).' '.str('session')->plural(count($active)).'.');

            return self::SUCCESS;
        }

        $sessions = $this->option('all') ? $terminal->sessions() : $terminal->active();
        if ($sessions === []) {
            $this->components->info($this->option('all') ? 'No terminal sessions.' : 'No running terminal sessions (--all shows ended ones).');

            return self::SUCCESS;
        }

        $this->table(['Id', 'Owner', 'Target', 'Status', 'Pid', 'Started', 'Last activity'], array_map(function (TerminalSession $session) {
            $record = $session->record();

            return [
                $record->id,
                $record->owner,
                $record->target.' ('.$record->driver.')',
                $record->status->value.($record->exitCode !== null ? " ({$record->exitCode})" : ''),
                $record->processId ?? '-',
                $record->startedAt?->format('Y-m-d H:i:s') ?? '-',
                $record->lastActivityAt?->format('Y-m-d H:i:s') ?? '-',
            ];
        }, $sessions));

        return self::SUCCESS;
    }
}
