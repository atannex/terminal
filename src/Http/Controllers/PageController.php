<?php

declare(strict_types=1);

namespace Atannex\Terminal\Http\Controllers;

use Atannex\Terminal\Http\Middleware\ConfirmPassword;
use Atannex\Terminal\Terminal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** The full-screen terminal page, the password page before it, and the package's own scripts and styles. */
class PageController extends Controller
{
    /** @var array<string, string> */
    private const ASSETS = ['terminal.js' => 'text/javascript; charset=UTF-8', 'terminal.css' => 'text/css; charset=UTF-8'];

    public function index(): View
    {
        return view('terminal::page');
    }

    public function confirm(Request $request): View|RedirectResponse
    {
        // From <x-terminal /> on one of the app's own pages: back there afterwards (this site only).
        $back = (string) $request->query('back', '');
        if ($back !== '' && str_starts_with($back, '/') && ! str_starts_with($back, '//')) {
            $request->session()->put('url.intended', $back);
        }

        if (! ConfirmPassword::needed($request)) {
            return redirect()->intended(route('terminal.index'));
        }

        return view('terminal::confirm');
    }

    public function confirmStore(Request $request): RedirectResponse
    {
        $request->validate(['password' => ['required', 'string']]);
        $key = 'terminal-confirm:'.$request->user()->getAuthIdentifier();

        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['password' => __('Too many tries. Try again in :seconds seconds.', ['seconds' => RateLimiter::availableIn($key)])]);
        }

        $guard = Auth::guard();
        $credentials = ['password' => $request->input('password')];
        $valid = method_exists($guard, 'getProvider')
            ? $guard->getProvider()->validateCredentials($request->user(), $credentials)
            : $guard->validate([...$credentials, 'email' => $request->user()->email]);

        if (! $valid) {
            RateLimiter::hit($key, 300);

            throw ValidationException::withMessages(['password' => __('That password is not right.')]);
        }

        RateLimiter::clear($key);
        $request->session()->put(ConfirmPassword::KEY, time());

        return redirect()->intended(route('terminal.index'));
    }

    public function asset(Request $request, string $file): BinaryFileResponse
    {
        abort_unless(Terminal::enabled() && isset(self::ASSETS[$file]), 404);
        $path = dirname(__DIR__, 3).'/dist/'.$file;
        abort_unless(is_file($path), 404);

        $response = response()->file($path, ['Content-Type' => self::ASSETS[$file]]);

        // Linked with ?v=<hash of the file>: a new build is a new address, so it can be kept for good.
        return $request->query('v') === self::version($file)
            ? $response->setPublic()->setMaxAge(31536000)->setImmutable()
            : $response->setPublic()->setMaxAge(300);
    }

    public static function version(string $file): string
    {
        $path = dirname(__DIR__, 3).'/dist/'.$file;

        return is_file($path) ? substr(md5_file($path), 0, 12) : '0';
    }
}
