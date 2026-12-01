<?php

namespace Workbench\App\Providers;

use Atannex\Terminal\Terminal;
use Illuminate\Support\ServiceProvider;

/**
 * The package's playground (`composer serve`, and `composer reverb` for
 * WebSockets): no accounts, anyone on this machine may use it, and shells
 * start in a scratch folder, away from this package's own files. Set
 * PLAYGROUND_CONTAINER to a running container's name to get a Docker target.
 */
class WorkbenchServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Before the package's boot() reads them for its routes.
        config(['terminal.middleware' => ['web']]);

        $sandbox = sys_get_temp_dir().'/atannex-terminal-playground';
        @mkdir($sandbox, 0700, true);
        config([
            'terminal.targets.local.cwd' => $sandbox,
            'terminal.security.confirm_password' => false,
        ]);

        $container = env('PLAYGROUND_CONTAINER') ?: (is_file($sandbox.'/.container') ? trim((string) file_get_contents($sandbox.'/.container')) : null);
        if ($container) {
            config(['terminal.targets.box' => ['driver' => 'docker', 'label' => 'Docker: '.$container, 'container' => $container, 'shell' => '/bin/sh', 'workdir' => '/tmp']]);
        }
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../../resources/views', 'workbench');

        Terminal::auth(fn () => true);
    }
}
