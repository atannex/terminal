<?php

declare(strict_types=1);

namespace Atannex\Terminal\Http\Middleware;

use Atannex\Terminal\Audit\AuditLogger;
use Atannex\Terminal\Enums\Permission;
use Atannex\Terminal\Events\TerminalAccessDenied;
use Atannex\Terminal\Security\Authorizer;
use Atannex\Terminal\Terminal;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * The door: not there at all while the terminal is off (404); then only
 * for allowed addresses, and for users allowed to view it (403, recorded).
 */
class Authorize
{
    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(Terminal::enabled(), 404);

        $ips = array_values(array_filter((array) config('terminal.security.allowed_ips', [])));
        if ($ips !== [] && ! IpUtils::checkIp((string) $request->ip(), $ips)) {
            $this->deny($request, 'address not allowed');
        }

        if (! $this->authorizer->allows($request->user(), Permission::View)) {
            $this->deny($request, 'not allowed to view');
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'same-origin');

        return $response;
    }

    private function deny(Request $request, string $reason): never
    {
        $this->audit->record('access denied', ['reason' => $reason, 'path' => $request->path()], null, $request->user(), $request->ip());
        event(new TerminalAccessDenied($request->user(), $reason, $request->ip()));

        abort(403);
    }
}
