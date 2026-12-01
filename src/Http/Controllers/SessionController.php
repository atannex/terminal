<?php

declare(strict_types=1);

namespace Atannex\Terminal\Http\Controllers;

use Atannex\Terminal\Audit\AuditLogger;
use Atannex\Terminal\Enums\Permission;
use Atannex\Terminal\Events\TerminalInputReceived;
use Atannex\Terminal\Events\TerminalOutputReceived;
use Atannex\Terminal\Exceptions\TerminalException;
use Atannex\Terminal\Http\Concerns\ResolvesSessions;
use Atannex\Terminal\Security\Authorizer;
use Atannex\Terminal\Sessions\TerminalSession;
use Atannex\Terminal\TerminalManager;
use Atannex\Terminal\Transport\PusherSigner;
use Atannex\Terminal\Transport\TransportManager;
use Atannex\Terminal\Transport\WebSocketTransport;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Live sessions over HTTP: open one, type into it (the raw body, in order),
 * resize it, close it, and read its output: streamed as server-sent events
 * (a response held open, then reopened from the last offset), polled, or
 * pushed over WebSockets (this only authorizes joining the channel). Every
 * session answers only to the account that opened it.
 */
class SessionController extends Controller
{
    use ResolvesSessions;

    // Resolved per call, not injected: Laravel keeps a controller instance on its route (and Octane keeps routes), and these read the config.

    public function index(Request $request): JsonResponse
    {
        $this->allow($request, Permission::View);

        return response()->json([
            'sessions' => array_map(fn (TerminalSession $session) => $session->toArray(), $this->terminal()->sessionsFor($this->owner($request))),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'target' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_.-]+$/'],
            'cols' => ['nullable', 'integer', 'min:20', 'max:500'],
            'rows' => ['nullable', 'integer', 'min:5', 'max:200'],
        ]);

        try {
            $target = $this->terminal()->target($data['target'] ?? null);
        } catch (TerminalException $e) {
            return $this->failure($e);
        }

        if (! $this->authorizer()->allowsTarget($request->user(), $target)) {
            $this->allow($request, Permission::Open, ['target' => $target->name]);
            $this->audit()->record('access denied', ['reason' => 'target', 'target' => $target->name], null, $request->user(), $request->ip());

            abort(403, __('You may not open a terminal on :target.', ['target' => $target->label()]));
        }

        if ($this->terminal()->mode() !== 'interactive') {
            return response()->json(['message' => $this->terminal()->capabilities()->interactiveProblem() ?? __('Live terminals are switched off.'), 'mode' => 'command'], 409);
        }

        try {
            $session = $this->terminal()->create([
                'user' => $request->user(),
                'owner' => $this->owner($request),
                'target' => $target->name,
                'cols' => (int) ($data['cols'] ?? 120),
                'rows' => (int) ($data['rows'] ?? 30),
                'context' => $this->context($request),
            ]);
        } catch (TerminalException $e) {
            return $this->failure($e, ['mode' => $this->terminal()->mode()]);
        }

        return response()->json(['session' => $session->toArray(), 'transport' => $this->transports()->transport()->client($session)], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $session = $this->session($request, $id, Permission::View);

        return response()->json(['session' => $session->toArray(), 'transport' => $this->transports()->transport()->client($session), 'offset' => $session->runtime()->end()]);
    }

    public function stream(Request $request, string $id): StreamedResponse
    {
        $session = $this->session($request, $id, Permission::View);
        $offset = max(0, (int) $request->query('offset', 0));
        $seconds = $this->transports()->streamSeconds();

        return response()->stream(function () use ($session, $offset, $seconds) {
            @set_time_limit($seconds + 15);
            @ini_set('zlib.output_compression', '0');

            // 4 kB first: some proxies hold a response back until they have that much.
            echo ':'.str_repeat(' ', 4096)."\n\n";
            $this->event('hello', ['offset' => $offset]);

            $deadline = microtime(true) + $seconds;
            $lastSend = $lastSeen = microtime(true);
            $runtime = $session->runtime();

            while (microtime(true) < $deadline && ! connection_aborted()) {
                $chunk = $runtime->read($offset);

                if ($chunk['data'] !== '') {
                    $this->event('output', ['from' => $chunk['from'], 'to' => $chunk['offset'], 'data' => base64_encode($chunk['data'])]);
                    $this->events()->dispatch(new TerminalOutputReceived($session, $chunk['data'], $chunk['from']));
                    $offset = $chunk['offset'];
                    $lastSend = microtime(true);

                    continue;
                }

                if (! $runtime->alive()) {
                    $this->event('exit', ['offset' => $offset, 'session' => $session->toArray()]);

                    return;
                }

                if (microtime(true) - $lastSeen > 5) {
                    $runtime->seen();
                    $lastSeen = microtime(true);
                }

                if (microtime(true) - $lastSend > 10) {
                    echo ": ping\n\n";
                    $this->flush();
                    $lastSend = microtime(true);
                }

                usleep(20000);
            }

            $this->event('reconnect', ['offset' => $offset]);
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=UTF-8',
            'Cache-Control' => 'no-store, no-transform',
            'Content-Encoding' => 'none',
            'X-Accel-Buffering' => 'no',
            'X-LiteSpeed-Cache-Control' => 'no-cache',
        ]);
    }

    public function output(Request $request, string $id): JsonResponse
    {
        $session = $this->session($request, $id, Permission::View);
        $chunk = $session->read(max(0, (int) $request->query('offset', 0)));

        if ($chunk['data'] !== '') {
            $this->events()->dispatch(new TerminalOutputReceived($session, $chunk['data'], $chunk['from']));
        }

        $running = $session->runtime()->alive();

        return response()->json([
            'from' => $chunk['from'],
            'offset' => $chunk['offset'],
            'data' => base64_encode($chunk['data']),
            // While output is still waiting to be read, it isn't over yet.
            'running' => $running || $chunk['offset'] < $session->runtime()->end(),
            'session' => $running ? null : $session->toArray(),
        ]);
    }

    public function input(Request $request, string $id): JsonResponse
    {
        $session = $this->session($request, $id, Permission::Write);

        // The raw body, as typed: a form field would lose a trailing Enter to the TrimStrings middleware.
        $data = $request->getContent();
        if ($data === '' || strlen($data) > 65536) {
            return response()->json(['message' => __('Send between 1 byte and 64 kB of input.')], 422);
        }

        try {
            $session->write($data);
        } catch (TerminalException $e) {
            return $this->failure($e, ['session' => $session->toArray()]);
        }

        $this->audit()->keystrokes($session->runtime()->path.'/line', $data, $session->id(), $request->user(), $request->ip());
        $this->events()->dispatch(new TerminalInputReceived($session, $data));

        return response()->json(['ok' => true]);
    }

    public function resize(Request $request, string $id): JsonResponse
    {
        $session = $this->session($request, $id, Permission::Resize);
        $data = $request->validate([
            'cols' => ['required', 'integer', 'min:20', 'max:500'],
            'rows' => ['required', 'integer', 'min:5', 'max:200'],
        ]);

        try {
            $session->resize((int) $data['cols'], (int) $data['rows']);
        } catch (TerminalException $e) {
            return $this->failure($e);
        }

        return response()->json(['ok' => true]);
    }

    /** Still here: for the WebSocket transport, which has no requests of its own to say so. */
    public function heartbeat(Request $request, string $id): JsonResponse
    {
        $session = $this->session($request, $id, Permission::View);

        return response()->json(['running' => $session->isRunning(), 'offset' => $session->runtime()->end()]);
    }

    /** Lets the owner's browser join the session's private WebSocket channel (Pusher protocol auth). */
    public function channel(Request $request, string $id): JsonResponse
    {
        $session = $this->session($request, $id, Permission::View);
        $socket = (string) $request->input('socket_id');
        $channel = (string) $request->input('channel_name');

        if (! PusherSigner::validSocketId($socket) || $channel !== WebSocketTransport::channel($session->id())) {
            return response()->json(['message' => __('Not this channel.')], 403);
        }

        return response()->json(['auth' => $this->transports()->websocket()->signer()->channelAuth($socket, $channel)]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $session = $this->session($request, $id, Permission::Terminate);
        $session->terminate('terminated', $request->user(), $request->ip());

        return response()->json(['session' => $session->toArray()]);
    }

    protected function manager(): TerminalManager
    {
        return app(TerminalManager::class);
    }

    private function terminal(): TerminalManager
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

    private function transports(): TransportManager
    {
        return app(TransportManager::class);
    }

    private function events(): Dispatcher
    {
        return app('events');
    }

    private function event(string $name, array $data): void
    {
        echo "event: {$name}\ndata: ".json_encode($data, JSON_UNESCAPED_SLASHES)."\n\n";
        $this->flush();
    }

    private function flush(): void
    {
        if (ob_get_level() > 0) {
            @ob_flush();
        }
        flush();
    }
}
