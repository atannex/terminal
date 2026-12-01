<?php

declare(strict_types=1);

namespace Atannex\Terminal\Http\Concerns;

use Atannex\Terminal\Audit\AuditLogger;
use Atannex\Terminal\Enums\Permission;
use Atannex\Terminal\Events\TerminalAccessDenied;
use Atannex\Terminal\Exceptions\TerminalException;
use Atannex\Terminal\Security\Authorizer;
use Atannex\Terminal\Sessions\TerminalSession;
use Atannex\Terminal\Terminal;
use Atannex\Terminal\TerminalManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Finding the requester's own session, checking a permission, and answering errors as JSON. */
trait ResolvesSessions
{
    abstract protected function manager(): TerminalManager;

    abstract protected function authorizer(): Authorizer;

    abstract protected function audit(): AuditLogger;

    /** The key the requester's sessions are filed under. */
    protected function owner(Request $request): string
    {
        $user = $request->user();

        return $user ? Terminal::ownerKey($user) : 'guest:'.hash('sha256', $request->session()->getId());
    }

    /**
     * The requester's session, or 404: an id that is someone else's answers
     * exactly like one that doesn't exist (and is recorded).
     */
    protected function session(Request $request, string $id, Permission $permission): TerminalSession
    {
        $this->allow($request, $permission, ['session' => $id]);

        $session = $this->manager()->sessionFor($id, null);

        if ($session === null || ! hash_equals($session->owner(), $this->owner($request))) {
            if ($session !== null) {
                $this->audit()->record('access denied', ['reason' => 'someone else\'s session'], $id, $request->user(), $request->ip());
                event(new TerminalAccessDenied($request->user(), 'someone else\'s session', $request->ip(), $id));
            }

            abort(404);
        }

        $session->seen();

        return $session;
    }

    protected function allow(Request $request, Permission $permission, array $context = []): void
    {
        if (! $this->authorizer()->allows($request->user(), $permission, $context)) {
            $this->audit()->record('access denied', ['reason' => 'permission', 'permission' => $permission->value], $context['session'] ?? null, $request->user(), $request->ip());
            event(new TerminalAccessDenied($request->user(), 'not allowed to '.$permission->value, $request->ip(), $context['session'] ?? null));

            abort(403, __('You may not :action in the terminal.', ['action' => $permission->value]));
        }
    }

    protected function failure(TerminalException $e, array $extra = []): JsonResponse
    {
        return response()->json(['message' => $e->getMessage(), ...$extra], $e->status());
    }

    /** @return array<string, string> */
    protected function context(Request $request): array
    {
        return array_filter(['ip' => $request->ip(), 'user_agent' => mb_substr((string) $request->userAgent(), 0, 200)]);
    }
}
