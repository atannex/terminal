<?php

declare(strict_types=1);

namespace Atannex\Terminal\Console;

use Illuminate\Console\Command;

/** Publishes the config (and, if asked, the migrations and assets), then says what to do next. */
class InstallCommand extends Command
{
    protected $signature = 'terminal:install
        {--migrations : Also copy the migrations into database/migrations (they run from the package otherwise)}
        {--assets : Also publish the scripts and styles to public/vendor/terminal}
        {--force : Overwrite files already published}';

    protected $description = 'Set up atannex/terminal';

    public function handle(): int
    {
        $this->publish('terminal-config', 'config/terminal.php');
        if ($this->option('migrations')) {
            $this->publish('terminal-migrations', 'database/migrations');
        }
        if ($this->option('assets')) {
            $this->publish('terminal-assets', 'public/vendor/terminal (set TERMINAL_ASSETS=published)');
        }

        $this->newLine();
        $this->components->warn('The terminal is a shell on this server in a web page. It stays off, and nobody may use it, until you say so.');

        $this->components->bulletList([
            'Create the tables (sessions and the audit trail): <fg=cyan>php artisan migrate</>',
            'Decide who may use it, in a service provider\'s boot():'.PHP_EOL
                .'  <fg=cyan>Terminal::auth(fn ($user) => $user?->isSuperAdmin());</>'.PHP_EOL
                .'  or a <fg=cyan>viewTerminal</> Gate ability, or <fg=cyan>TERMINAL_ALLOW_USERS=you@example.com</>',
            'Switch it on in .env: <fg=cyan>TERMINAL_ENABLED=true</>',
            'In production, also consider <fg=cyan>TERMINAL_ALLOWED_IPS</>; read the Security section of the README',
            'Optional, output over WebSockets: run Laravel Reverb and set <fg=cyan>TERMINAL_TRANSPORT=websocket</> (it works over plain HTTP without)',
            'Open <fg=cyan>'.url((string) config('terminal.path', 'terminal')).'</>, or put <fg=cyan><x-terminal /></> in one of your pages',
        ]);

        $this->components->info('Checking this server...');
        $this->call('terminal:diagnose');

        return self::SUCCESS;
    }

    private function publish(string $tag, string $where): void
    {
        $this->callSilently('vendor:publish', ['--tag' => $tag, '--force' => (bool) $this->option('force')]);
        $this->components->task("Published {$where}");
    }
}
