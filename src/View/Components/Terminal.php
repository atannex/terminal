<?php

declare(strict_types=1);

namespace Atannex\Terminal\View\Components;

use Atannex\Terminal\Enums\Permission;
use Atannex\Terminal\Http\Controllers\PageController;
use Atannex\Terminal\Security\Authorizer;
use Atannex\Terminal\Targets\Target;
use Atannex\Terminal\TerminalManager;
use Atannex\Terminal\Transport\TransportManager;
use Illuminate\Contracts\View\View;
use Illuminate\View\Component;

/**
 * <x-terminal />: the terminal inside any page of the app.
 *
 *     <x-terminal height="70vh" :tabs="true" :shortcuts="false" target="app" />
 *
 * The full-screen page at /terminal is this with tabs, filling the window.
 * It renders nothing for someone who may not use the terminal.
 */
class Terminal extends Component
{
    public function __construct(
        public string $height = '480px',
        public bool $tabs = false,
        public bool $shortcuts = true,
        public bool $fill = false,
        public ?string $target = null,
    ) {}

    public function shouldRender(): bool
    {
        return \Atannex\Terminal\Terminal::enabled()
            && app(Authorizer::class)->allows(request()->user(), Permission::View);
    }

    public function render(): View
    {
        // The scripts and styles go on a page once, however many terminals it has (kept per request, so Octane is fine).
        $request = request();
        $assets = ! $request->attributes->get('terminal.assets', false);
        $request->attributes->set('terminal.assets', true);

        return view('terminal::components.terminal', ['assets' => $assets, 'payload' => $this->settings()]);
    }

    public static function assetUrl(string $file): string
    {
        $version = PageController::version($file);

        return config('terminal.frontend.assets') === 'published'
            ? asset('vendor/terminal/'.$file).'?v='.$version
            : route('terminal.asset', ['file' => $file, 'v' => $version]);
    }

    /** @return array<string, mixed> what the browser needs, as data-terminal */
    public function settings(): array
    {
        $terminal = app(TerminalManager::class);
        $request = request();
        $user = $request->user();
        $targets = $terminal->targetsFor($user);
        $default = $this->target ?? config('terminal.default_target', 'local');
        $sessions = route('terminal.sessions.index');
        $transport = app(TransportManager::class)->transport();

        return [
            'mode' => $terminal->mode(),
            'reason' => $terminal->mode() === 'command' ? $terminal->capabilities()->interactiveProblem() : null,
            'transport' => $transport->name(),
            'tabs' => $this->tabs,
            'targets' => array_map(fn (Target $target) => ['name' => $target->name, 'label' => $target->label(), 'driver' => $target->driver], $targets),
            'target' => collect($targets)->contains(fn (Target $target) => $target->name === $default) ? $default : ($targets[0]->name ?? null),
            'shortcuts' => $this->shortcuts ? array_values((array) config('terminal.frontend.shortcuts', [])) : [],
            'home' => $targets ? $terminal->driver($targets[0]->driver)->workingDirectory($targets[0]) : base_path(),
            'host' => $request->getHost(),
            'user' => $user?->name ?? $user?->email ?? null,
            'storageKey' => 'atannex-terminal:'.substr(hash('sha256', $request->getHost().'|'.($user ? get_class($user).':'.$user->getAuthIdentifier() : 'guest')), 0, 16),
            'theme' => (array) config('terminal.frontend.theme', []),
            'csrf' => csrf_token(),
            'urls' => [
                'run' => route('terminal.run'),
                'sessions' => $sessions,
                'session' => $sessions.'/__ID__',
                'confirm' => route('terminal.confirm', ['back' => '/'.ltrim($request->path(), '/')]),
            ],
        ];
    }
}
