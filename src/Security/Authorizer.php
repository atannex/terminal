<?php

declare(strict_types=1);

namespace Atannex\Terminal\Security;

use Atannex\Terminal\Enums\Permission;
use Atannex\Terminal\Exceptions\TerminalAuthorizationException;
use Atannex\Terminal\Targets\Target;
use Atannex\Terminal\Terminal;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Decides who may do what. Nobody may, until the app says so, in this order:
 *
 *  1. Terminal::auth(fn ($user, Permission $permission, array $context) => bool)
 *  2. config('terminal.authorization.allow_users'): ids or emails, given everything
 *  3. a Gate ability for the permission (terminal.open, ...) if one is defined
 *  4. a "viewTerminal" Gate ability, for every permission
 *
 * A target's own "ability" must pass as well before a session opens on it.
 * Gate::before() hooks only take part once one of those abilities exists, so
 * a "super admins may do anything" hook doesn't open the terminal by itself.
 */
class Authorizer
{
    public function __construct(
        private readonly Gate $gate,
        private readonly array $allowUsers,
    ) {}

    /** @param array<string, mixed> $context */
    public function allows(?Authenticatable $user, Permission $permission, array $context = []): bool
    {
        if (($callback = Terminal::authCallback()) !== null) {
            return (bool) $callback($user, $permission, $context);
        }

        if ($user === null) {
            return false;
        }

        if ($this->listed($user)) {
            return true;
        }

        $gate = $this->gate->forUser($user);

        if ($gate->has($permission->ability())) {
            return $gate->allows($permission->ability(), [$context]);
        }

        if ($gate->has('viewTerminal')) {
            return $gate->allows('viewTerminal', [$permission, $context]);
        }

        return false;
    }

    /** May this user open a session on this target? */
    public function allowsTarget(?Authenticatable $user, Target $target): bool
    {
        if (! $this->allows($user, Permission::Open, ['target' => $target->name])) {
            return false;
        }

        if (($ability = $target->ability()) === null) {
            return true;
        }

        return $user !== null && $this->gate->forUser($user)->has($ability) && $this->gate->forUser($user)->allows($ability, [$target]);
    }

    /** @throws TerminalAuthorizationException */
    public function authorize(?Authenticatable $user, Permission $permission, array $context = []): void
    {
        if (! $this->allows($user, $permission, $context)) {
            throw new TerminalAuthorizationException(__('You may not :action in the terminal.', ['action' => $permission->value]));
        }
    }

    private function listed(Authenticatable $user): bool
    {
        if ($this->allowUsers === []) {
            return false;
        }

        $keys = array_filter([(string) $user->getAuthIdentifier(), $user->email ?? null]);

        return array_intersect(array_map('strval', $this->allowUsers), $keys) !== [];
    }
}
