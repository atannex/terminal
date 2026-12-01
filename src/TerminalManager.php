<?php

declare(strict_types=1);

namespace Atannex\Terminal;

use Atannex\Terminal\Contracts\Driver;
use Atannex\Terminal\Contracts\Transport;
use Atannex\Terminal\Drivers\DriverRegistry;
use Atannex\Terminal\Enums\Permission;
use Atannex\Terminal\Exceptions\TerminalSessionException;
use Atannex\Terminal\Security\Authorizer;
use Atannex\Terminal\Sessions\SessionManager;
use Atannex\Terminal\Sessions\TerminalSession;
use Atannex\Terminal\Support\Capabilities;
use Atannex\Terminal\Targets\Target;
use Atannex\Terminal\Targets\TargetRegistry;
use Atannex\Terminal\Transport\TransportManager;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;

/**
 * The package's API, behind the Terminal facade:
 *
 *     $session = Terminal::create(['user' => $user, 'target' => 'local']);
 *     $session = Terminal::session($id, $user);       // null unless $user owns it
 *     Terminal::extend('kubernetes', fn ($app) => new KubernetesDriver(...));
 *
 * Calls from code are trusted: create() does not ask Terminal::auth() or
 * the Gate (the HTTP layer does, for browsers). Use allows() to check.
 */
class TerminalManager
{
    /**
     * Its collaborators are made when used, not held: the facade keeps one
     * manager for the life of the process (Octane, queue workers), and they
     * read the config, which may have changed since.
     */
    public function __construct(private readonly Container $container) {}

    /**
     * Starts a live session.
     *
     * @param  array{user?: Authenticatable|null, owner?: string, target?: string, cols?: int, rows?: int, context?: array<string, mixed>}  $options
     */
    public function create(array $options = []): TerminalSession
    {
        $user = $options['user'] ?? null;
        $owner = $options['owner'] ?? ($user ? Terminal::ownerKey($user) : null);

        if ($owner === null || $owner === '') {
            throw new TerminalSessionException(__('A terminal session needs a user (or an owner key).'), 422);
        }

        return $this->engine()->start(
            $this->registry()->get($options['target'] ?? null),
            $owner,
            $user,
            (int) ($options['cols'] ?? 120),
            (int) ($options['rows'] ?? 30),
            (array) ($options['context'] ?? []),
        );
    }

    /** A session by id; with a user, only if that user owns it. */
    public function session(string $id, ?Authenticatable $user = null): ?TerminalSession
    {
        return $this->sessionFor($id, $user ? Terminal::ownerKey($user) : null);
    }

    /** A session by id; with an owner key, only if it is that owner's. */
    public function sessionFor(string $id, ?string $owner): ?TerminalSession
    {
        $session = $this->engine()->find($id);

        if ($session === null || ($owner !== null && ! hash_equals($session->owner(), $owner))) {
            return null;
        }

        return $session;
    }

    /** @return list<TerminalSession> a user's sessions, or everyone's */
    public function sessions(?Authenticatable $user = null): array
    {
        return $user ? $this->engine()->forOwner(Terminal::ownerKey($user)) : $this->engine()->all();
    }

    /** @return list<TerminalSession> */
    public function sessionsFor(string $owner): array
    {
        return $this->engine()->forOwner($owner);
    }

    /** @return list<TerminalSession> the sessions still running */
    public function active(): array
    {
        return $this->engine()->active();
    }

    public function target(?string $name = null): Target
    {
        return $this->registry()->get($name);
    }

    /** @return list<Target> */
    public function targets(): array
    {
        return $this->registry()->all();
    }

    /** @return list<Target> the targets this user may open sessions on */
    public function targetsFor(?Authenticatable $user): array
    {
        return array_values(array_filter($this->registry()->all(), fn (Target $target) => $this->authorizer()->allowsTarget($user, $target)));
    }

    /** Adds a driver: Terminal::extend('name', fn ($app) => new MyDriver). */
    public function extend(string $name, Closure $factory): void
    {
        $this->drivers()->extend($name, $factory);
    }

    public function driver(string $name): Driver
    {
        return $this->drivers()->get($name);
    }

    public function auth(?Closure $callback): void
    {
        Terminal::auth($callback);
    }

    public function allows(?Authenticatable $user, Permission $permission, array $context = []): bool
    {
        return $this->authorizer()->allows($user, $permission, $context);
    }

    /** interactive or command: how the terminal runs on this host. */
    public function mode(): string
    {
        return $this->capabilities()->mode((string) $this->container->make('config')->get('terminal.mode', 'auto'));
    }

    public function transport(): Transport
    {
        return $this->transports()->transport();
    }

    public function capabilities(): Capabilities
    {
        return $this->container->make(Capabilities::class);
    }

    /** @return array{reconciled: int, stopped: int, removed: int, purged: int} */
    public function cleanup(int $keepEndedSeconds = 600): array
    {
        return $this->engine()->cleanup($keepEndedSeconds);
    }

    public function enabled(): bool
    {
        return Terminal::enabled();
    }

    private function engine(): SessionManager
    {
        return $this->container->make(SessionManager::class);
    }

    private function registry(): TargetRegistry
    {
        return $this->container->make(TargetRegistry::class);
    }

    private function drivers(): DriverRegistry
    {
        return $this->container->make(DriverRegistry::class);
    }

    private function authorizer(): Authorizer
    {
        return $this->container->make(Authorizer::class);
    }

    private function transports(): TransportManager
    {
        return $this->container->make(TransportManager::class);
    }
}
