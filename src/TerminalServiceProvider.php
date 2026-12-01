<?php

declare(strict_types=1);

namespace Atannex\Terminal;

use Atannex\Terminal\Audit\AuditLogger;
use Atannex\Terminal\Console\CleanupCommand;
use Atannex\Terminal\Console\DiagnoseCommand;
use Atannex\Terminal\Console\InstallCommand;
use Atannex\Terminal\Console\SessionsCommand;
use Atannex\Terminal\Console\StatusCommand;
use Atannex\Terminal\Contracts\SessionRepository;
use Atannex\Terminal\Drivers\DriverRegistry;
use Atannex\Terminal\Security\Authorizer;
use Atannex\Terminal\Security\OriginValidator;
use Atannex\Terminal\Sessions\Repositories\DatabaseSessionRepository;
use Atannex\Terminal\Sessions\Repositories\FileSessionRepository;
use Atannex\Terminal\Sessions\SessionManager;
use Atannex\Terminal\Support\Capabilities;
use Atannex\Terminal\Support\Environment;
use Atannex\Terminal\Targets\TargetRegistry;
use Atannex\Terminal\Transport\TransportManager;
use Atannex\Terminal\View\Components\Terminal as TerminalComponent;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Throwable;

class TerminalServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/terminal.php', 'terminal');

        // Bound per resolution, not shared: each reads the config as it is now. What is costly to find out is kept on disk (Capabilities).
        $config = fn (Application $app): array => (array) $app['config']['terminal'];
        $storage = fn (Application $app): string => (string) (($app['config']['terminal.sessions.storage'] ?? null) ?: storage_path('terminal'));

        $this->app->bind(Environment::class, fn (Application $app) => new Environment((array) $app['config']['terminal.shell']));
        $this->app->bind(Capabilities::class, fn (Application $app) => new Capabilities($app->make(Environment::class), $storage($app)));
        $this->app->bind(TargetRegistry::class, fn (Application $app) => new TargetRegistry((array) $app['config']['terminal.targets'], (string) $app['config']['terminal.default_target']));
        $this->app->singleton(DriverRegistry::class, fn (Application $app) => new DriverRegistry($app));
        $this->app->bind(Authorizer::class, fn (Application $app) => new Authorizer($app['Illuminate\Contracts\Auth\Access\Gate'], (array) $app['config']['terminal.authorization.allow_users']));
        $this->app->bind(OriginValidator::class, fn (Application $app) => new OriginValidator((array) $app['config']['terminal.security.allowed_origins'], $app['config']['app.url']));
        $this->app->bind(AuditLogger::class, fn (Application $app) => new AuditLogger((array) $app['config']['terminal.audit'], $app['db'], $app['config']['terminal.sessions.connection']));
        $this->app->bind(TransportManager::class, fn (Application $app) => new TransportManager((array) $app['config']['terminal.transport'], (array) $app['config']['broadcasting'], $app->make(Capabilities::class)));
        $this->app->bind(SessionRepository::class, fn (Application $app) => $this->repository($app, $storage($app)));
        $this->app->bind(SessionManager::class, fn (Application $app) => new SessionManager(
            $config($app),
            $app->make(SessionRepository::class),
            $app->make(DriverRegistry::class),
            $app->make(Environment::class),
            $app->make(Capabilities::class),
            $app->make(Processes\WorkerLauncher::class),
            $app->make(TransportManager::class),
            $app->make(AuditLogger::class),
            $app['events'],
        ));
        $this->app->singleton(TerminalManager::class, fn (Application $app) => new TerminalManager($app));
        $this->app->bind(Support\Diagnostics::class, fn (Application $app) => new Support\Diagnostics(
            $config($app),
            $app->make(Environment::class),
            $app->make(Capabilities::class),
            $app->make(TargetRegistry::class),
            $app->make(DriverRegistry::class),
            $app->make(TransportManager::class),
            $app->make(AuditLogger::class),
            $app['db'],
            $app['Illuminate\Contracts\Auth\Access\Gate'],
        ));
        $this->app->alias(TerminalManager::class, 'terminal');
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'terminal');
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        $this->rateLimits();

        if (! $this->app->routesAreCached()) {
            Route::group([], fn () => $this->loadRoutesFrom(__DIR__.'/../routes/terminal.php'));
        }

        Blade::component('terminal', TerminalComponent::class);
        Blade::component('terminal::terminal', TerminalComponent::class);

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/terminal.php' => config_path('terminal.php')], 'terminal-config');
            $this->publishes([__DIR__.'/../database/migrations' => database_path('migrations')], 'terminal-migrations');
            $this->publishes([__DIR__.'/../dist' => public_path('vendor/terminal')], 'terminal-assets');
            $this->publishes([__DIR__.'/../resources/views' => resource_path('views/vendor/terminal')], 'terminal-views');

            $this->commands([InstallCommand::class, DiagnoseCommand::class, StatusCommand::class, SessionsCommand::class, CleanupCommand::class]);
        }
    }

    /** database once the package's tables exist (or when asked for), files otherwise. */
    private function repository(Application $app, string $storage): SessionRepository
    {
        $store = (string) ($app['config']['terminal.sessions.store'] ?? 'auto');
        $connection = $app['config']['terminal.sessions.connection'];
        $table = (string) ($app['config']['terminal.sessions.table'] ?? 'terminal_sessions');

        if ($store === 'database' || ($store === 'auto' && $this->hasTable($app, $connection, $table))) {
            return new DatabaseSessionRepository($app['db'], $connection, $table);
        }

        return new FileSessionRepository(rtrim($storage, '/').'/records');
    }

    private function hasTable(Application $app, ?string $connection, string $table): bool
    {
        static $known = [];
        $key = ($connection ?? 'default').'.'.$table;

        try {
            return $known[$key] ??= $app['db']->connection($connection)->getSchemaBuilder()->hasTable($table);
        } catch (Throwable) {
            return false;
        }
    }

    private function rateLimits(): void
    {
        $by = fn (Request $request) => $request->user()?->getAuthIdentifier() ?? $request->ip();

        foreach (['open' => 20, 'input' => 1200, 'read' => 1200, 'command' => 60, 'other' => 120] as $name => $default) {
            RateLimiter::for('terminal-'.$name, fn (Request $request) => Limit::perMinute(max(1, (int) config("terminal.security.rate_limits.{$name}", $default)))->by($name.'|'.$by($request)));
        }
    }
}
