<?php

declare(strict_types=1);

namespace Atannex\Terminal\Http\Middleware;

use Atannex\Terminal\Audit\AuditLogger;
use Atannex\Terminal\Events\TerminalAccessDenied;
use Atannex\Terminal\Security\OriginValidator;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Requests that change something must come from one of this app's pages (on top of CSRF). */
class ValidateOrigin
{
    public function __construct(
        private readonly OriginValidator $origins,
        private readonly AuditLogger $audit,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (config('terminal.security.validate_origin', true) && ! $request->isMethodSafe() && ! $this->origins->valid($request)) {
            $this->audit->record('access denied', ['reason' => 'origin', 'origin' => $request->headers->get('Origin')], null, $request->user(), $request->ip());
            event(new TerminalAccessDenied($request->user(), 'origin not allowed', $request->ip()));

            abort(403, __('This request did not come from this site.'));
        }

        return $next($request);
    }
}
