<?php

declare(strict_types=1);

namespace Atannex\Terminal\Facades;

use Atannex\Terminal\TerminalManager;
use Illuminate\Support\Facades\Facade;

/**
 * @method static \Atannex\Terminal\Sessions\TerminalSession create(array $options = [])
 * @method static \Atannex\Terminal\Sessions\TerminalSession|null session(string $id, ?\Illuminate\Contracts\Auth\Authenticatable $user = null)
 * @method static \Atannex\Terminal\Sessions\TerminalSession|null sessionFor(string $id, ?string $owner)
 * @method static list<\Atannex\Terminal\Sessions\TerminalSession> sessions(?\Illuminate\Contracts\Auth\Authenticatable $user = null)
 * @method static list<\Atannex\Terminal\Sessions\TerminalSession> active()
 * @method static \Atannex\Terminal\Targets\Target target(?string $name = null)
 * @method static list<\Atannex\Terminal\Targets\Target> targets()
 * @method static list<\Atannex\Terminal\Targets\Target> targetsFor(?\Illuminate\Contracts\Auth\Authenticatable $user)
 * @method static void extend(string $name, \Closure $factory)
 * @method static \Atannex\Terminal\Contracts\Driver driver(string $name)
 * @method static void auth(?\Closure $callback)
 * @method static bool allows(?\Illuminate\Contracts\Auth\Authenticatable $user, \Atannex\Terminal\Enums\Permission $permission, array $context = [])
 * @method static string mode()
 * @method static \Atannex\Terminal\Contracts\Transport transport()
 * @method static array cleanup(int $keepEndedSeconds = 600)
 * @method static bool enabled()
 *
 * @see TerminalManager
 */
class Terminal extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return TerminalManager::class;
    }
}
