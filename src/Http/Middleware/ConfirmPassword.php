<?php

declare(strict_types=1);

namespace Atannex\Terminal\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The account's password, entered within terminal.password_timeout seconds
 * of the last use (terminal.security.password_timeout). Each command or keystroke sent counts as use, so a
 * terminal in use stays open; one left alone asks again. Without a signed-in account with a
 * password, there is nothing to ask.
 */
class ConfirmPassword
{
    public const KEY = 'terminal.password_confirmed_at';

    public function handle(Request $request, Closure $next): Response
    {
        if (self::needed($request)) {
            if ($request->expectsJson() || $request->isMethod('post') || $request->isMethod('delete')) {
                return response()->json(['message' => __('Enter your password again to keep using the terminal.')], 423);
            }

            $request->session()->put('url.intended', $request->fullUrl());

            return redirect()->route('terminal.confirm');
        }

        // Typing (a POST) counts as use; watching the output does not.
        if ($this->applies($request) && ! $request->isMethodSafe()) {
            $request->session()->put(self::KEY, time());
        }

        return $next($request);
    }

    public static function needed(Request $request): bool
    {
        if (! (new self)->applies($request)) {
            return false;
        }

        $at = (int) $request->session()->get(self::KEY, 0);

        return time() - $at > max(30, (int) config('terminal.security.password_timeout', 900));
    }

    private function applies(Request $request): bool
    {
        return config('terminal.security.confirm_password', true)
            && $request->hasSession()
            && $request->user() !== null
            && filled($request->user()->getAuthPassword());
    }
}
