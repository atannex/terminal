<?php

declare(strict_types=1);

namespace Atannex\Terminal;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * The package's static hooks, for a service provider's boot():
 *
 *     Terminal::auth(fn ($user, Permission $permission, array $context) => $user?->isSuperAdmin());
 *
 * Everything else is on the Terminal facade (TerminalManager).
 */
final class Terminal
{
    public const VERSION = '1.0.0';

    private static ?Closure $auth = null;

    /** Decides who may do what (see Security\Authorizer); null puts the default rules back. */
    public static function auth(?Closure $callback): void
    {
        self::$auth = $callback;
    }

    public static function authCallback(): ?Closure
    {
        return self::$auth;
    }

    public static function enabled(): bool
    {
        return (bool) config('terminal.enabled', false);
    }

    /** The key a user's sessions are filed under. */
    public static function ownerKey(Authenticatable $user): string
    {
        return get_class($user).':'.$user->getAuthIdentifier();
    }
}
