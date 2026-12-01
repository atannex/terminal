<?php

declare(strict_types=1);

namespace Atannex\Terminal\Tests;

use Atannex\Terminal\Sessions\Runtime;
use Atannex\Terminal\Terminal;
use Atannex\Terminal\TerminalManager;
use Atannex\Terminal\TerminalServiceProvider;
use Atannex\Terminal\Tests\Fixtures\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    protected string $storage;

    protected function getPackageProviders($app): array
    {
        return [TerminalServiceProvider::class];
    }

    protected function getPackageAliases($app): array
    {
        return ['Terminal' => \Atannex\Terminal\Facades\Terminal::class];
    }

    protected function defineEnvironment($app): void
    {
        $this->storage = sys_get_temp_dir().'/atannex-terminal-tests-'.getmypid();

        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
        $app['config']->set('app.url', 'http://localhost');
        $app['config']->set('database.default', 'testing');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('session.driver', 'array');
        $app['config']->set('auth.providers.users.model', User::class);
        $app['config']->set('terminal.enabled', true);
        $app['config']->set('terminal.sessions.storage', $this->storage);
        $app['config']->set('terminal.transport.driver', 'stream');
    }

    protected function defineRoutes($router): void
    {
        Route::get('/login', fn () => 'login')->name('login');
    }

    protected function defineDatabaseMigrations(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Most tests are about what the terminal does once allowed; the authorization tests start from nothing.
        Terminal::auth(fn () => true);
    }

    protected function tearDown(): void
    {
        Terminal::auth(null);

        // Sessions a test left running: hang them up, then remove what they left.
        foreach (glob($this->storage.'/sessions/*', GLOB_ONLYDIR) ?: [] as $dir) {
            @file_put_contents($dir.'/stop', 'test');
        }
        $deadline = microtime(true) + 3;
        while (glob($this->storage.'/sessions/*/beat') && microtime(true) < $deadline) {
            usleep(50000);
        }
        Runtime::deleteDirectory($this->storage);

        parent::tearDown();
    }

    protected function user(array $attributes = []): User
    {
        return User::query()->create([
            'name' => 'Ada',
            'email' => uniqid('ada', true).'@example.com',
            'password' => 'a long enough password',
            ...$attributes,
        ]);
    }

    /** Signed in, with the password just entered. */
    protected function signedIn(?User $user = null): static
    {
        return $this->actingAs($user ?? $this->user())->withSession(['terminal.password_confirmed_at' => time()]);
    }

    protected function terminal(): TerminalManager
    {
        return $this->app->make(TerminalManager::class);
    }

    protected function liveSessionsPossible(): void
    {
        if ($this->terminal()->mode() !== 'interactive') {
            $this->markTestSkipped('No live terminal on this machine: '.$this->terminal()->capabilities()->interactiveProblem());
        }
    }

    /** Waits until $condition is true (or fails after $seconds). */
    protected function eventually(callable $condition, float $seconds = 8, string $message = 'It never happened.'): mixed
    {
        $deadline = microtime(true) + $seconds;
        do {
            if ($result = $condition()) {
                return $result;
            }
            usleep(50000);
        } while (microtime(true) < $deadline);

        $this->fail($message);
    }
}
