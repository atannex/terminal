<?php

declare(strict_types=1);

namespace Atannex\Terminal\Http\Controllers;

use Atannex\Terminal\Audit\AuditLogger;
use Atannex\Terminal\Enums\Permission;
use Atannex\Terminal\Exceptions\TerminalException;
use Atannex\Terminal\Http\Concerns\ResolvesSessions;
use Atannex\Terminal\Processes\CommandRunner;
use Atannex\Terminal\Security\Authorizer;
use Atannex\Terminal\Support\Environment;
use Atannex\Terminal\TerminalManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Command mode, for hosts where a shell can't outlive a request: each
 * command runs once, in the folder the last one ended in, on the chosen
 * target, its output streamed back as it comes. The command is the
 * authorized user's own shell command, so it runs in a shell; it is handed
 * to the target's driver as one argument, never pasted into a command line.
 *
 * The response ends with TRAILER and {"code", "cwd"}. Output past
 * process.max_output_size, or running past process.command_timeout, stops
 * the command and everything it started (Processes\CommandRunner).
 */
class CommandController extends Controller
{
    use ResolvesSessions;

    public const TRAILER = "\x1e";

    /** What the script prints as it exits, before the folder it ended in. */
    private const MARK = "\x1e\x1e";

    // Resolved per call, not injected: Laravel keeps a controller instance on its route, and these read the config.

    public function run(Request $request): StreamedResponse|JsonResponse
    {
        $data = $request->validate([
            'command' => ['required', 'string', 'max:8000'],
            'cwd' => ['nullable', 'string', 'max:2000'],
            'target' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_.-]+$/'],
            'cols' => ['nullable', 'integer', 'min:20', 'max:500'],
        ]);

        try {
            $target = $this->manager()->target($data['target'] ?? null);
            $driver = $this->manager()->driver($target->driver);
        } catch (TerminalException $e) {
            return $this->failure($e);
        }

        $this->allow($request, Permission::Write, ['target' => $target->name]);
        if (! $this->authorizer()->allowsTarget($request->user(), $target)) {
            abort(403, __('You may not run commands on :target.', ['target' => $target->label()]));
        }

        if (! $this->manager()->capabilities()->canRunPrograms()) {
            return response()->json(['message' => __('PHP may not start programs on this server (proc_open is disabled).')], 503);
        }

        if (($problem = $driver->problem($target)) !== null) {
            return response()->json(['message' => $problem], 422);
        }

        $cwd = (string) ($data['cwd'] ?? '');
        if ($cwd === '' || ($driver->localFilesystem() && ! @is_dir($cwd)) || str_contains($cwd, "\0")) {
            $cwd = $driver->workingDirectory($target);
        }

        $command = $data['command'];
        $user = $request->user();
        $ip = $request->ip();
        $timeout = max(1, (int) config('terminal.process.command_timeout', 300));
        $limit = max(1024, (int) config('terminal.process.max_output_size', 1048576));
        $script = $this->script($command, $driver->localFilesystem());
        $argv = $driver->command($target, $script, $cwd);

        $this->audit()->record('command', $this->audit()->recordsCommands() ? ['target' => $target->name, 'cwd' => $cwd, 'command' => $command] : ['target' => $target->name], null, $user, $ip);

        return response()->stream(function () use ($argv, $cwd, $driver, $timeout, $limit, $data, $user, $ip, $target) {
            @set_time_limit($timeout + 15);
            $code = 1;
            $next = $cwd;
            $tail = '';
            $ending = null;

            $emit = function (string $text) {
                echo $text;
                $this->flush();
            };

            try {
                $result = app(CommandRunner::class)->run(
                    $argv,
                    $driver->localFilesystem() ? $cwd : null,
                    $this->environment()->variables(['COLUMNS' => (string) ($data['cols'] ?? 120)]),
                    $timeout,
                    $limit,
                    function (string $chunk) use (&$tail, &$ending, $emit) {
                        $tail .= $chunk;
                        $this->drain($tail, $ending, $emit);
                    },
                    fn () => connection_aborted() === 1,
                );
                $this->drain($tail, $ending, $emit, true);
                $code = $result['code'];

                if ($result['timed_out']) {
                    $emit("\r\n".__('Stopped: the command ran for more than :seconds seconds.', ['seconds' => $timeout])."\r\n");
                } elseif ($result['too_much']) {
                    $emit("\r\n".__('Stopped: the command printed more than :size bytes.', ['size' => $limit])."\r\n");
                }
            } catch (Throwable $e) {
                $emit("\r\n".__('The command could not run: :error', ['error' => $e->getMessage()])."\r\n");
                $code = 126;
            }

            if ($ending !== null && $ending !== '' && (! $driver->localFilesystem() || @is_dir($ending))) {
                $next = $ending;
            }

            $this->audit()->record('command finished', ['target' => $target->name, 'code' => $code], null, $user, $ip);

            echo self::TRAILER.json_encode(['code' => $code, 'cwd' => $next], JSON_UNESCAPED_SLASHES);
            $this->flush();
        }, 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store, no-transform',
            'Content-Encoding' => 'none',
            'X-Accel-Buffering' => 'no',
            'X-LiteSpeed-Cache-Control' => 'no-cache',
        ]);
    }

    /**
     * Passes output on, but keeps back the end marker and the folder after it
     * (and anything that might be the start of the marker, until more comes).
     */
    private function drain(string &$tail, ?string &$ending, callable $emit, bool $final = false): void
    {
        if ($ending !== null) {
            $ending .= $tail;
            $tail = '';
            if ($final) {
                $ending = trim($ending);
            }

            return;
        }

        $at = strpos($tail, self::MARK);
        if ($at !== false) {
            $emit(substr($tail, 0, $at));
            $ending = substr($tail, $at + strlen(self::MARK));
            $tail = '';
            if ($final) {
                $ending = trim($ending);
            }

            return;
        }

        $keep = $final ? 0 : (str_ends_with($tail, "\x1e") ? 1 : 0);
        $emit(substr($tail, 0, strlen($tail) - $keep));
        $tail = $keep ? "\x1e" : '';
    }

    /** The command, with stderr in the same stream, the folder it ends in printed at the end, and (locally) the prelude. */
    private function script(string $command, bool $local): string
    {
        return implode("\n", [
            'exec 2>&1',
            "trap 'printf \"\\036\\036%s\" \"\$PWD\"' EXIT",
            ...($local ? $this->environment()->prelude() : []),
            $command,
        ]);
    }

    protected function manager(): TerminalManager
    {
        return app(TerminalManager::class);
    }

    protected function authorizer(): Authorizer
    {
        return app(Authorizer::class);
    }

    protected function audit(): AuditLogger
    {
        return app(AuditLogger::class);
    }

    private function environment(): Environment
    {
        return app(Environment::class);
    }

    private function flush(): void
    {
        if (ob_get_level() > 0) {
            @ob_flush();
        }
        flush();
    }
}
