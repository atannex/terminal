<?php

declare(strict_types=1);

namespace Atannex\Terminal\Support;

use Atannex\Terminal\Audit\AuditLogger;
use Atannex\Terminal\Drivers\DriverRegistry;
use Atannex\Terminal\Targets\TargetRegistry;
use Atannex\Terminal\Terminal;
use Atannex\Terminal\Transport\TransportManager;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Foundation\Application;
use Throwable;

/**
 * Everything `terminal:diagnose` checks: PHP and Laravel, starting programs,
 * a PTY, the command-line PHP, storage, the database, authorization, the
 * transport, and each target (Docker, SSH). Each check is PASS, WARN or FAIL
 * with what to do about it.
 */
class Diagnostics
{
    public const PASS = 'PASS';

    public const WARN = 'WARN';

    public const FAIL = 'FAIL';

    public function __construct(
        private readonly array $config,
        private readonly Environment $environment,
        private readonly Capabilities $capabilities,
        private readonly TargetRegistry $targets,
        private readonly DriverRegistry $drivers,
        private readonly TransportManager $transports,
        private readonly AuditLogger $audit,
        private readonly ConnectionResolverInterface $db,
        private readonly Gate $gate,
    ) {}

    /** @return list<array{group: string, check: string, status: string, detail: string}> */
    public function run(): array
    {
        return [
            ...$this->platform(),
            ...$this->processes(),
            ...$this->storage(),
            ...$this->security(),
            ...$this->transport(),
            ...$this->targetChecks(),
        ];
    }

    private function platform(): array
    {
        $extensions = array_map(fn (string $ext) => extension_loaded($ext) ? $ext : "{$ext} (missing)", ['json', 'mbstring', 'posix', 'pcntl', 'curl']);

        return [
            $this->check('Platform', 'Operating system', $this->capabilities->unixLike() ? self::PASS : self::FAIL, PHP_OS_FAMILY.' '.php_uname('r').($this->capabilities->unixLike() ? '' : ' (live terminals need Linux or macOS)')),
            $this->check('Platform', 'PHP', version_compare(PHP_VERSION, '8.2.0', '>=') ? self::PASS : self::FAIL, PHP_VERSION.' ('.PHP_SAPI.')'),
            $this->check('Platform', 'Laravel', self::PASS, Application::VERSION),
            $this->check('Platform', 'Extensions', in_array('posix (missing)', $extensions, true) || in_array('pcntl (missing)', $extensions, true) ? self::WARN : self::PASS, implode(', ', $extensions).(extension_loaded('pcntl') ? '' : ' — without pcntl, workers are started through /bin/sh')),
            $this->check('Platform', 'Enabled', Terminal::enabled() ? self::PASS : self::WARN, Terminal::enabled() ? 'yes' : 'no: set TERMINAL_ENABLED=true to switch it on'),
        ];
    }

    private function processes(): array
    {
        $backend = $this->capabilities->ptyBackend();
        $failure = $this->capabilities->failure();
        $php = $this->environment->php();
        $mode = $this->capabilities->mode((string) ($this->config['mode'] ?? 'auto'));

        return [
            $this->check('Processes', 'proc_open', $this->capabilities->canRunPrograms() ? self::PASS : self::FAIL, $this->capabilities->canRunPrograms() ? 'allowed' : 'disabled (disable_functions): the terminal cannot run here'),
            $this->check('Processes', 'Command-line PHP', $php ? self::PASS : self::FAIL, $php ?? 'not found: set TERMINAL_PHP to the CLI php'),
            $this->check('Processes', 'Shell', self::PASS, $this->environment->shell()),
            $this->check('Processes', 'PTY', $backend ? self::PASS : self::WARN, $backend ? "{$backend} (".($backend === 'python' ? 'resource limits available' : 'resource limits need python3').')' : 'none: install python3 (or util-linux) for live sessions; command mode works without'),
            $this->check('Processes', 'Background sessions', $failure ? self::FAIL : self::PASS, $failure ? 'the host stopped a session: '.$failure['reason'].' (terminal:diagnose --fresh to look again)' : 'no failure seen (terminal:diagnose --spawn proves it)'),
            $this->check('Processes', 'Mode', $mode === 'interactive' ? self::PASS : self::WARN, $mode.($mode === 'command' ? ' — '.($this->capabilities->interactiveProblem() ?? 'set by TERMINAL_MODE') : '')),
            $this->check('Processes', 'PATH', self::PASS, $this->environment->path()),
        ];
    }

    private function storage(): array
    {
        $root = rtrim((string) (($this->config['sessions']['storage'] ?? null) ?: storage_path('terminal')), '/');
        @mkdir($root, 0700, true);
        $store = (string) ($this->config['sessions']['store'] ?? 'auto');

        $checks = [
            $this->check('Storage', 'Session files', is_writable($root) ? self::PASS : self::FAIL, $root.(is_writable($root) ? '' : ' is not writable')),
            $this->check('Storage', 'Temporary folder', is_writable(sys_get_temp_dir()) ? self::PASS : self::WARN, sys_get_temp_dir()),
        ];

        try {
            $connection = $this->db->connection($this->config['sessions']['connection'] ?? null);
            $connection->getPdo();
            $checks[] = $this->check('Storage', 'Database', self::PASS, $connection->getName().' ('.$connection->getDriverName().')');

            $sessions = $connection->getSchemaBuilder()->hasTable((string) ($this->config['sessions']['table'] ?? 'terminal_sessions'));
            $checks[] = $this->check('Storage', 'Migrations', $sessions ? self::PASS : ($store === 'database' ? self::FAIL : self::WARN), $sessions ? 'terminal tables present' : 'not migrated: run php artisan migrate (until then sessions are kept in files'.($store === 'database' ? ', but TERMINAL_SESSION_STORE=database' : '').')');
            $checks[] = $this->check('Storage', 'Audit table', $this->audit->hasTable() ? self::PASS : self::WARN, $this->audit->hasTable() ? 'present' : 'missing: the audit trail goes to the log only');
        } catch (Throwable $e) {
            $checks[] = $this->check('Storage', 'Database', $store === 'database' ? self::FAIL : self::WARN, 'not reachable: '.$e->getMessage());
        }

        return $checks;
    }

    private function security(): array
    {
        $security = (array) ($this->config['security'] ?? []);
        $allow = (array) ($this->config['authorization']['allow_users'] ?? []);
        $gates = array_filter(['viewTerminal', 'terminal.view', 'terminal.open'], fn (string $ability) => $this->gate->has($ability));

        $who = match (true) {
            Terminal::authCallback() !== null => 'Terminal::auth() callback',
            $allow !== [] => count($allow).' user(s) in TERMINAL_ALLOW_USERS',
            $gates !== [] => 'Gate: '.implode(', ', $gates),
            default => null,
        };

        return [
            $this->check('Security', 'Authorization', $who ? self::PASS : self::WARN, $who ?? 'nobody may use it yet: define Terminal::auth(), a viewTerminal gate, or TERMINAL_ALLOW_USERS'),
            $this->check('Security', 'Password re-check', ($security['confirm_password'] ?? true) ? self::PASS : self::WARN, ($security['confirm_password'] ?? true) ? 'on, every '.(int) ($security['password_timeout'] ?? 900).'s without typing' : 'off'),
            $this->check('Security', 'Origin check', ($security['validate_origin'] ?? true) ? self::PASS : self::WARN, ($security['validate_origin'] ?? true) ? 'on' : 'off'),
            $this->check('Security', 'IP allow-list', ($security['allowed_ips'] ?? []) ? self::PASS : self::WARN, ($security['allowed_ips'] ?? []) ? implode(', ', $security['allowed_ips']) : 'any address (consider TERMINAL_ALLOWED_IPS in production)'),
            $this->check('Security', 'HTTPS', str_starts_with((string) config('app.url'), 'https://') || app()->environment('local') ? self::PASS : self::WARN, (string) config('app.url')),
        ];
    }

    private function transport(): array
    {
        $transport = $this->transports->transport();
        $websocket = $this->transports->websocket();
        $configured = (string) ($this->config['transport']['driver'] ?? 'auto');

        $checks = [$this->check('Transport', 'Output transport', self::PASS, $transport->name().($configured === 'auto' ? ' (auto)' : ''))];

        if ($configured === 'websocket' || $transport->name() === 'websocket') {
            $problem = $websocket->problem();
            $checks[] = $this->check('Transport', 'WebSocket credentials', $problem ? self::FAIL : self::PASS, $problem ?? 'app '.$this->transports->credentials()['app_id']);

            if (! $problem) {
                $c = $this->transports->credentials();
                $socket = @fsockopen(($c['scheme'] === 'https' ? 'tls://' : '').$c['host'], $c['port'], $errno, $error, 2);
                $checks[] = $this->check('Transport', 'WebSocket server', $socket ? self::PASS : self::FAIL, "{$c['scheme']}://{$c['host']}:{$c['port']}".($socket ? ' answers' : " does not answer ({$error}); is `php artisan reverb:start` running?"));
                if ($socket) {
                    fclose($socket);
                }
            }
        }

        return $checks;
    }

    private function targetChecks(): array
    {
        $checks = [];
        foreach ($this->targets->all() as $target) {
            try {
                $problem = $this->drivers->get($target->driver)->problem($target);
            } catch (Throwable $e) {
                $problem = $e->getMessage();
            }

            $checks[] = $this->check('Targets', "{$target->name} ({$target->driver})", $problem ? self::FAIL : self::PASS, $problem ?? $target->label().($target->ability() ? ', needs the "'.$target->ability().'" ability' : ''));
        }

        return $checks;
    }

    /** @return array{group: string, check: string, status: string, detail: string} */
    private function check(string $group, string $check, string $status, string $detail): array
    {
        return compact('group', 'check', 'status', 'detail');
    }
}
