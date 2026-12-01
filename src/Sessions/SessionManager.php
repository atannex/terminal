<?php

declare(strict_types=1);

namespace Atannex\Terminal\Sessions;

use Atannex\Terminal\Audit\AuditLogger;
use Atannex\Terminal\Contracts\SessionRepository;
use Atannex\Terminal\Drivers\DriverRegistry;
use Atannex\Terminal\Enums\SessionStatus;
use Atannex\Terminal\Events\TerminalSessionFailed;
use Atannex\Terminal\Events\TerminalSessionStarted;
use Atannex\Terminal\Events\TerminalSessionStopped;
use Atannex\Terminal\Exceptions\TerminalDriverException;
use Atannex\Terminal\Exceptions\TerminalProcessException;
use Atannex\Terminal\Exceptions\TerminalSessionException;
use Atannex\Terminal\Processes\WorkerLauncher;
use Atannex\Terminal\Support\Capabilities;
use Atannex\Terminal\Support\Environment;
use Atannex\Terminal\Targets\Target;
use Atannex\Terminal\Transport\TransportManager;
use DateTimeImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Str;

/**
 * The session engine: starts a session (a record, a folder, and a worker
 * running the target's program on a PTY), keeps its record in step with
 * its worker, ends it, and cleans up after it.
 */
class SessionManager
{
    /** Seconds a new worker has to show it is alive. */
    private const START_TIMEOUT = 8;

    /** A session the host kills sooner than this says the host kills background processes. */
    private const EARLY_DEATH = 30;

    /** Seconds between writes of last_activity_at. */
    private const ACTIVITY_EVERY = 30;

    public function __construct(
        private readonly array $config,
        private readonly SessionRepository $repository,
        private readonly DriverRegistry $drivers,
        private readonly Environment $environment,
        private readonly Capabilities $capabilities,
        private readonly WorkerLauncher $launcher,
        private readonly TransportManager $transports,
        private readonly AuditLogger $audit,
        private readonly Dispatcher $events,
    ) {}

    /**
     * Starts a live session. Authorization is the caller's job (the HTTP
     * layer does it); this checks the host, the target and the limits.
     *
     * @param  array<string, mixed>  $context  recorded with the session (ip, ...)
     *
     * @throws TerminalSessionException|TerminalDriverException|TerminalProcessException
     */
    public function start(Target $target, string $owner, ?Authenticatable $user = null, int $cols = 120, int $rows = 30, array $context = []): TerminalSession
    {
        if (($problem = $this->capabilities->interactiveProblem()) !== null && ($this->config['mode'] ?? 'auto') !== 'interactive') {
            throw new TerminalSessionException($problem, 409);
        }

        $driver = $this->drivers->get($target->driver);
        if (($problem = $driver->problem($target)) !== null) {
            $this->fail($target, $user, $problem, $context);

            throw new TerminalDriverException($problem);
        }

        $backend = $this->capabilities->ptyBackend() ?? throw new TerminalSessionException(__('This server has no way to give a shell a terminal (python3 or util-linux script).'), 501);

        $this->enforceLimits($owner);

        $id = Str::lower(Str::random(40));
        $runtime = new Runtime($this->root().'/'.$id);
        if (! @mkdir($runtime->path, 0700, true) && ! is_dir($runtime->path)) {
            throw new TerminalProcessException(__('The terminal could not write to :path.', ['path' => $runtime->path]));
        }

        $cols = max(20, min(500, $cols));
        $rows = max(5, min(200, $rows));
        $cwd = $driver->localFilesystem() ? $driver->workingDirectory($target) : $runtime->path;
        $rc = $runtime->path.'/rc';

        file_put_contents($rc, $this->rc($driver->workingDirectory($target)));
        file_put_contents($runtime->path.'/size', "{$rows} {$cols}");
        file_put_contents($runtime->path.'/base', '0');
        foreach (['out', 'in', 'seen'] as $file) {
            touch($runtime->path.'/'.$file);
        }

        $program = $driver->interactive($target, ['rc' => $rc, 'cwd' => $cwd]);
        $sessions = (array) ($this->config['sessions'] ?? []);

        file_put_contents($runtime->path.'/meta.json', json_encode([
            'id' => $id,
            'backend' => $backend,
            'argv' => $this->onPty($backend, $program, $runtime, $cols, $rows, $target->driver === 'local'),
            'cwd' => $cwd,
            'env' => $this->environment->variables(['TERMINAL_SESSION' => $id, 'ENV' => $rc, 'COLUMNS' => (string) $cols, 'LINES' => (string) $rows]),
            'idle_timeout' => (int) ($sessions['idle_timeout'] ?? 900),
            'lifetime' => (int) ($sessions['lifetime'] ?? 28800),
            'buffer' => (int) ($this->config['process']['max_output_size'] ?? 1048576),
            'publish' => $this->transports->transport()->worker($id),
        ], JSON_UNESCAPED_SLASHES));
        chmod($runtime->path.'/meta.json', 0600);

        $now = new DateTimeImmutable;
        $record = new SessionRecord(
            id: $id,
            owner: $owner,
            userType: $user ? get_class($user) : null,
            userId: $user ? (string) $user->getAuthIdentifier() : null,
            target: $target->name,
            driver: $target->driver,
            status: SessionStatus::Starting,
            metadata: array_filter(['label' => $target->label(), 'backend' => $backend, 'cols' => $cols, 'rows' => $rows, ...$context], fn ($v) => $v !== null),
            lastActivityAt: $now,
            createdAt: $now,
        );
        $this->repository->save($record);

        try {
            $this->launcher->launch($runtime->path);
        } catch (TerminalProcessException $e) {
            $this->abandon($record, $runtime, $target, $user, $e->getMessage(), $context);

            throw $e;
        }

        $deadline = microtime(true) + self::START_TIMEOUT;
        while (! $runtime->alive() && $runtime->ending() === null && microtime(true) < $deadline) {
            usleep(25000);
        }

        if (! $runtime->alive()) {
            $why = trim((string) @file_get_contents($runtime->path.'/worker.log').' '.trim($runtime->read(0)['data']));
            $why = $why !== '' ? Str::limit($why, 300) : 'the background worker did not start';
            $this->capabilities->recordFailure($why);
            $this->abandon($record, $runtime, $target, $user, $why, $context);

            throw new TerminalProcessException(__('The live terminal could not start on this server: :reason', ['reason' => $why]));
        }

        touch($runtime->path.'/started');
        $record = $record->with(['status' => SessionStatus::Running, 'processId' => $runtime->pid(), 'startedAt' => new DateTimeImmutable]);
        $this->repository->save($record);

        $session = new TerminalSession($record, $runtime, $this);
        $this->audit->record('session started', ['target' => $target->name, 'driver' => $target->driver, 'backend' => $backend], $id, $user, $context['ip'] ?? null);
        $this->events->dispatch(new TerminalSessionStarted($session, $user));

        return $session;
    }

    public function find(string $id): ?TerminalSession
    {
        if (! preg_match('/^[a-z0-9]{40}$/', $id)) {
            return null;
        }

        $record = $this->repository->find($id);

        return $record ? new TerminalSession($this->reconcile($record), $this->runtime($id), $this) : null;
    }

    /** @return list<TerminalSession> */
    public function forOwner(string $owner): array
    {
        return array_map(fn (SessionRecord $record) => new TerminalSession($this->reconcile($record), $this->runtime($record->id), $this), $this->repository->forOwner($owner));
    }

    /** @return list<TerminalSession> */
    public function all(): array
    {
        return array_map(fn (SessionRecord $record) => new TerminalSession($this->reconcile($record), $this->runtime($record->id), $this), $this->repository->all());
    }

    /** @return list<TerminalSession> sessions still running */
    public function active(): array
    {
        $active = [];
        foreach ($this->repository->active() as $record) {
            $record = $this->reconcile($record);
            if ($record->status->active()) {
                $active[] = new TerminalSession($record, $this->runtime($record->id), $this);
            }
        }

        return $active;
    }

    /** Brings a record in line with its worker: ended, expired, or lost. */
    public function reconcile(SessionRecord $record): SessionRecord
    {
        if (! $record->status->active()) {
            return $record;
        }

        $runtime = $this->runtime($record->id);
        $ending = $runtime->ending();

        if ($ending === null) {
            if ($runtime->alive()) {
                return $record;
            }

            // Still starting (the worker has a few seconds to show it is alive).
            $age = time() - ($record->createdAt?->getTimestamp() ?? 0);
            if ($record->status === SessionStatus::Starting && $age < self::START_TIMEOUT + 2) {
                return $record;
            }

            if ($runtime->exists() && $age < self::EARLY_DEATH) {
                $this->capabilities->recordFailure('The host stopped a terminal session '.$age.' seconds after it started.');
            }
        }

        $status = match ($ending['reason'] ?? null) {
            'exited' => SessionStatus::Exited,
            'idle', 'lifetime' => SessionStatus::Expired,
            'failed' => SessionStatus::Failed,
            null => SessionStatus::Lost,
            default => SessionStatus::Terminated,
        };

        $record = $record->with([
            'status' => $status,
            'exitCode' => $ending['code'] ?? null,
            'terminatedAt' => new DateTimeImmutable('@'.($ending['ended_at'] ?? time())),
            'metadata' => [...$record->metadata, 'reason' => $ending['reason'] ?? 'lost'],
        ]);
        $this->repository->save($record);

        $this->audit->record('session ended', ['status' => $status->value, 'reason' => $ending['reason'] ?? 'lost', 'exit_code' => $record->exitCode], $record->id);
        $this->events->dispatch(new TerminalSessionStopped(new TerminalSession($record, $runtime, $this), $status, $record->exitCode));

        return $record;
    }

    /** Ends a session: asks its worker to hang up, and records who did. */
    public function terminate(TerminalSession $session, string $reason = 'terminated', ?Authenticatable $user = null, ?string $ip = null): TerminalSession
    {
        $record = $this->reconcile($session->record());
        if (! $record->status->active()) {
            return $session;
        }

        $session->runtime()->stop($reason);

        // Give it a moment, so the answer can say how it ended.
        for ($i = 0; $i < 40 && $session->runtime()->ending() === null && $session->runtime()->alive(); $i++) {
            usleep(50000);
        }

        $ending = $session->runtime()->ending();
        $record = $record->with([
            'status' => SessionStatus::Terminated,
            'exitCode' => $ending['code'] ?? null,
            'terminatedAt' => new DateTimeImmutable,
            'metadata' => [...$record->metadata, 'reason' => $reason],
        ]);
        $this->repository->save($record);
        $session->setRecord($record);

        $this->audit->record('session terminated', ['reason' => $reason], $record->id, $user, $ip);
        $this->events->dispatch(new TerminalSessionStopped($session, SessionStatus::Terminated, $record->exitCode));

        return $session;
    }

    /** Notes activity: keeps the worker from timing out, and (now and then) last_activity_at. */
    public function touch(TerminalSession $session): void
    {
        $session->runtime()->seen();

        $record = $session->record();
        if (time() - ($record->lastActivityAt?->getTimestamp() ?? 0) >= self::ACTIVITY_EVERY) {
            $record = $record->with(['lastActivityAt' => new DateTimeImmutable]);
            $this->repository->save($record);
            $session->setRecord($record);
        }
    }

    /**
     * Ends what has run too long or been abandoned, removes what ended
     * sessions left on disk, and forgets old records.
     *
     * @return array{reconciled: int, stopped: int, removed: int, purged: int}
     */
    public function cleanup(int $keepEndedSeconds = 600): array
    {
        $summary = ['reconciled' => 0, 'stopped' => 0, 'removed' => 0, 'purged' => 0];
        $sessions = (array) ($this->config['sessions'] ?? []);
        $idle = (int) ($sessions['idle_timeout'] ?? 900);
        $lifetime = (int) ($sessions['lifetime'] ?? 28800);

        foreach ($this->repository->active() as $record) {
            $updated = $this->reconcile($record);
            if ($updated->status !== $record->status) {
                $summary['reconciled']++;

                continue;
            }

            // The worker enforces these; this catches one that stopped checking.
            $runtime = $this->runtime($record->id);
            $age = time() - ($record->startedAt?->getTimestamp() ?? time());
            if (time() - $runtime->lastSeen() > $idle + 60 || $age > $lifetime + 60) {
                $runtime->stop($age > $lifetime + 60 ? 'lifetime' : 'idle');
                $summary['stopped']++;
            }
        }

        foreach (glob($this->root().'/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $runtime = new Runtime($dir);
            $record = $this->repository->find(basename($dir));

            if ($record !== null && $record->status->active()) {
                continue;
            }

            // A folder whose session is over (or unknown): stop a worker still in it, then remove it once it is old enough.
            if ($runtime->alive()) {
                $runtime->stop('cleanup');
                $summary['stopped']++;

                continue;
            }

            $ended = $runtime->ending()['ended_at'] ?? $record?->terminatedAt?->getTimestamp() ?? (int) @filemtime($dir);
            if (time() - $ended >= $keepEndedSeconds) {
                $runtime->remove();
                $summary['removed']++;
            }
        }

        $retention = (int) ($sessions['retention_days'] ?? 7);
        if ($retention > 0) {
            $summary['purged'] = $this->repository->purgeEndedBefore(new DateTimeImmutable("-{$retention} days"));
        }
        $this->audit->purge();

        return $summary;
    }

    public function runtime(string $id): Runtime
    {
        return new Runtime($this->root().'/'.$id);
    }

    public function root(): string
    {
        return rtrim((string) (($this->config['sessions']['storage'] ?? null) ?: storage_path('terminal')), '/').'/sessions';
    }

    private function enforceLimits(string $owner): void
    {
        $active = $this->active();
        $mine = array_filter($active, fn (TerminalSession $session) => $session->owner() === $owner);
        $sessions = (array) ($this->config['sessions'] ?? []);

        if (count($mine) >= max(1, (int) ($sessions['max_per_user'] ?? 2))) {
            throw TerminalSessionException::limit(__('You have :count terminal sessions open, the most allowed. Close one first.', ['count' => count($mine)]));
        }

        if (count($active) >= max(1, (int) ($sessions['max_total'] ?? 10))) {
            throw TerminalSessionException::limit(__('The server has as many terminal sessions open as it allows. Try again later.'));
        }
    }

    /**
     * The program wrapped so it runs on a PTY.
     *
     * @param  list<string>  $program
     * @return list<string>
     */
    private function onPty(string $backend, array $program, Runtime $runtime, int $cols, int $rows, bool $limited): array
    {
        return match ($backend) {
            'python' => [
                (string) $this->capabilities->python(), $this->launcher->bridge(),
                (string) $rows, (string) $cols, $runtime->path.'/size',
                ...($limited ? $this->limits() : []),
                '--', ...$program,
            ],
            // util-linux script runs one command line; it is built only from the target's config, each part escaped.
            'script' => [(string) $this->environment->find('script'), '-qfec', implode(' ', array_map('escapeshellarg', $program)), '/dev/null'],
            'script-bsd' => [(string) $this->environment->find('script'), '-q', '/dev/null', ...$program],
        };
    }

    /** @return list<string> --limit options for the PTY bridge */
    private function limits(): array
    {
        $limits = (array) ($this->config['process']['limits'] ?? []);
        $options = [];

        foreach (['memory_mb' => ['AS', 1048576], 'cpu_seconds' => ['CPU', 1], 'processes' => ['NPROC', 1], 'file_size_mb' => ['FSIZE', 1048576]] as $key => [$name, $unit]) {
            if (is_numeric($limits[$key] ?? null) && (int) $limits[$key] > 0) {
                array_push($options, '--limit', $name.'='.((int) $limits[$key] * $unit));
            }
        }

        return $options;
    }

    /** A local shell's start-up file: the user's own, then `php`, composer, a prompt and the start folder. */
    private function rc(string $cwd): string
    {
        return implode("\n", [
            '# atannex/terminal',
            '[ -n "$BASH_VERSION" ] && [ -f /etc/bash.bashrc ] && . /etc/bash.bashrc',
            '[ -n "$BASH_VERSION" ] && [ -f "$HOME/.bashrc" ] && . "$HOME/.bashrc"',
            ...$this->environment->prelude(),
            'case "$PS1" in ""|"\\s-\\v\\$ "|"$ "|"# ") PS1=\'\\[\\e[1;32m\\]\\u@\\h\\[\\e[0m\\]:\\[\\e[1;34m\\]\\w\\[\\e[0m\\]\\$ \' ;; esac',
            'cd '.escapeshellarg($cwd).' 2>/dev/null',
            '',
        ]);
    }

    private function fail(Target $target, ?Authenticatable $user, string $reason, array $context): void
    {
        $this->audit->record('session failed', ['target' => $target->name, 'reason' => $reason], null, $user, $context['ip'] ?? null);
        $this->events->dispatch(new TerminalSessionFailed($target, $user, $reason));
    }

    private function abandon(SessionRecord $record, Runtime $runtime, Target $target, ?Authenticatable $user, string $reason, array $context): void
    {
        $runtime->stop('failed');
        $this->repository->save($record->with(['status' => SessionStatus::Failed, 'terminatedAt' => new DateTimeImmutable, 'metadata' => [...$record->metadata, 'reason' => $reason]]));
        $this->fail($target, $user, $reason, $context);
    }
}
