# atannex/terminal

A real terminal for Laravel, in the browser. Authorized people open live shell
sessions on the server, inside a Docker container, or on another machine over
SSH: `vim`, `top`, `tail -f`, prompts that ask questions, colours, tabs, a
Ctrl+C that really interrupts. Output arrives over WebSockets (Laravel Reverb)
or plain HTTP, so it works on a VPS, in Docker, on localhost, and on shared
hosting that allows processes to run.

It is a process-management engine with a Laravel layer on top, not a
controller that runs commands: each session is a supervised background worker
holding a shell on a real pseudo-terminal, with an owner, a lifetime, limits
and an audit trail.

**It is off, and nobody may use it, until you say so.** A browser terminal is a
door into the server; read [docs/SECURITY.md](docs/SECURITY.md) before you open
it in production.

```bash
composer require atannex/terminal
php artisan terminal:install
php artisan migrate
```

```php
// app/Providers/AppServiceProvider.php, boot()
use Atannex\Terminal\Terminal;

Terminal::auth(fn ($user) => $user?->isSuperAdmin());
```

```dotenv
TERMINAL_ENABLED=true
```

Then open `/terminal`, or put `<x-terminal />` in one of your own pages.

## Contents

- [What you get](#what-you-get)
- [Requirements](#requirements)
- [How it works](#how-it-works)
- [Using it](#using-it)
- [From your own code](#from-your-own-code)
- [Commands](#commands)
- [Shared hosting](#shared-hosting)
- [Known limitations](#known-limitations)
- [Documentation](#documentation)
- [Developing the package](#developing-the-package)

## What you get

- **Live sessions on a PTY**: full-screen programs, job control, resizing,
  Ctrl+C / Ctrl+D, colours, window titles, clickable links.
- **Targets**: this server (`local`), a running Docker container (`docker`),
  another machine over SSH (`ssh`), or your own driver (`Terminal::extend()`).
  The browser only ever names a target; hosts, containers and keys stay in
  your config.
- **Transports**: output pushed over WebSockets through Laravel Reverb (or any
  Pusher-protocol server), or over HTTP as server-sent events, or polled. Each
  piece of output carries its byte offsets, so nothing is shown twice or lost:
  gaps are filled over HTTP, and when the socket drops the page keeps up over
  HTTP until it is back.
- **Sessions survive reloads**: a page that reloads reattaches and replays
  what the server still keeps.
- **Command mode**, automatically, where a host won't let a process outlive a
  request: each command runs on its own and streams its output; `cd` and your
  history are remembered.
- **Interface**: tabs, a target picker, clear, reconnect, full screen, close,
  a status line, shortcut buttons that fill the prompt (never run anything by
  themselves), extra keys (Esc, Tab, Ctrl, arrows) on phones and tablets.
  Standalone page at `/terminal`, and an `<x-terminal />` Blade component for
  your own layouts. No build step, no framework assumed.
- **Security**: off by default, deny by default, five Gate-backed permissions
  plus per-target abilities, password re-check, origin checks, IP allow-list,
  per-route rate limits, sessions bound to their owner, limits on sessions,
  lifetime, idleness, output and (with python3) memory/CPU/processes, and an
  audit trail in the log and the database. No terminal output is stored in the
  database; typed commands only if you switch that on.
- **Operations**: `terminal:diagnose` (PASS / WARN / FAIL), `terminal:status`,
  `terminal:sessions`, `terminal:cleanup`; events for every session lifecycle
  step and security refusal.

## Requirements

- PHP 8.2+, Laravel 11, 12 or 13
- Linux or macOS on the machine running the sessions (see
  [Known limitations](#known-limitations) for Windows)
- `proc_open` allowed
- For live sessions: `python3` (preferred: also gives resizing-by-signal and
  resource limits) or util-linux `script`
- `ext-pcntl` and `ext-posix` in the command-line PHP: optional, recommended
- For WebSockets: Laravel Reverb (or another Pusher-protocol server); optional
- For the `docker` driver: the `docker` CLI and access to the daemon; for
  `ssh`: the `ssh` client, a key and a `known_hosts` file

`php artisan terminal:diagnose` checks all of this on the server.

## How it works

```
 Browser (xterm.js)                    Laravel (any PHP SAPI)                 Background
 ─────────────────                     ──────────────────────                 ──────────
 keystrokes ── POST /sessions/{id}/input ──► Runtime::write ──► in  ──►  terminal-worker ──► pty-bridge.py ──► bash / docker exec / ssh
                                                                                │             (a real PTY)
 output ◄── WebSocket (Reverb) ◄────────── Pusher HTTP API ◄──────────────────┤ publishes {from,to,data}
        ◄── SSE / poll  GET …/stream ◄──── Runtime::read ◄── out (+ base) ◄────┘ appends, keeps max_output_size
```

Opening a session records it (owner, target, status), writes its folder in
`storage/terminal/sessions/{id}`, and starts `bin/terminal-worker` detached
from the request (it forks itself with pcntl, or is started through `/bin/sh`
with `setsid`), with none of the request's open file descriptors. The worker
runs the target's program on a PTY, writes its output to the folder (and
publishes it when WebSockets are on), feeds it what is typed, applies resizes,
and ends it, and its whole process group, when it exits, is closed, has
nobody watching, or reaches its lifetime. More in
[docs/ARCHITECTURE.md](docs/ARCHITECTURE.md).

## Using it

```blade
<x-terminal />
<x-terminal height="70vh" :tabs="true" :shortcuts="false" target="app" />
```

Props: `height` (default `480px`), `tabs` (several sessions), `shortcuts`,
`fill` (fill the parent), `target` (the default for new tabs). The component
renders nothing for someone who may not use the terminal. Restyle with CSS
custom properties (`.atx-terminal { --atx-bg: #000; --atx-accent: #ff7a59 }`)
and the screen with `terminal.frontend.theme`.

Keys: Ctrl+C interrupts (or copies, when text is selected), Ctrl+Shift+C/V copy
and paste, Ctrl+D ends the shell, Enter on an ended session starts a new one.

## From your own code

```php
use Atannex\Terminal\Facades\Terminal;

$session = Terminal::create(['user' => $user, 'target' => 'local']);
$session->write("php artisan about\n");
$session->read(0)['data'];          // output from byte 0
$session->status();                 // SessionStatus::Running
$session->terminate();

Terminal::session($id, $user);      // null unless $user owns it
Terminal::extend('kubernetes', fn ($app) => new KubernetesDriver(...));
```

Calls from code are trusted (no Gate check); use `Terminal::allows($user,
Permission::Open)` when you need one. Full reference: [docs/API.md](docs/API.md).

## Commands

```bash
php artisan terminal:install                 # publish config (--migrations, --assets), then diagnose
php artisan terminal:diagnose [--spawn] [--target=] [--fresh] [--json]
php artisan terminal:status
php artisan terminal:sessions [--all] [--kill=ID] [--kill-all]
php artisan terminal:cleanup [--minutes=10]  # schedule it hourly
```

## Shared hosting

Shared hosts differ in what they allow. The package finds out instead of
assuming: `terminal:diagnose` shows whether programs can start, whether there
is a PTY, and (with `--spawn`) whether a session survives; a host seen killing
a session's worker is remembered and gets command mode. Typical fixes it makes
for you: the command-line PHP instead of php-fpm/lsphp for `php`, a `PATH`
with the folders an SSH login would have (so `composer` is found), a clean
environment (so an edited `.env` takes effect), and polling where a server
buffers responses. It never tries to get around a host's restrictions.
Details in [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md).

## Known limitations

- **Windows** servers are not supported: there is no PTY, and the command-mode
  runner uses POSIX shells. Diagnose says so. (WSL works as Linux.)
- **The `ssh` driver** has been tested for the commands it builds and the
  checks it makes (strict host keys, no agent forwarding, no options from the
  browser), but not end-to-end against an SSH server in this package's test
  suite, as none was available where it was built.
- **Kubernetes** has no bundled driver; one is a small class (see
  [docs/DRIVERS.md](docs/DRIVERS.md)), e.g. wrapping `kubectl exec -it`.
- **Typed-command auditing** in live sessions is a best guess (a PTY can't
  tell typing from what programs echo; editing inside `vim` isn't a command).
- **Resource limits** (memory, CPU, processes, file size) need the python3 PTY
  backend and apply to local sessions. `processes` counts all of the web
  server user's processes, so set it generously.
- **Output pushed over WebSockets** goes from the worker to Reverb without
  Laravel, so `TerminalOutputReceived` is raised only for output read over
  HTTP.
- **Sessions live on one machine.** Behind a load balancer, pin `/terminal` to
  one server (or use a shared storage path).
- Under `php artisan serve` with one worker, typing waits for output to be
  read; the package polls there by itself, or set `PHP_CLI_SERVER_WORKERS=4`.

## Documentation

| | |
|---|---|
| [INSTALLATION](docs/INSTALLATION.md) | Installing, upgrading, removing |
| [CONFIGURATION](docs/CONFIGURATION.md) | Every setting |
| [SECURITY](docs/SECURITY.md) | The security model, and how to run it safely |
| [ARCHITECTURE](docs/ARCHITECTURE.md) | How the parts fit, the session folder, the protocols |
| [DRIVERS](docs/DRIVERS.md) | local, docker, ssh, and writing your own |
| [API](docs/API.md) | Facade, sessions, events, HTTP endpoints |
| [DEPLOYMENT](docs/DEPLOYMENT.md) | Local, Linux servers, Docker, Reverb, shared hosting |
| [TROUBLESHOOTING](docs/TROUBLESHOOTING.md) | When something doesn't work |

## Developing the package

```bash
composer install && npm install
npm run build            # resources/js + resources/css -> dist/
composer test            # PHPUnit: real PTY sessions, Docker, a stand-in Pusher server
composer serve           # playground at http://127.0.0.1:8000/terminal and /embedded
composer reverb          # Reverb for the playground (TERMINAL_TRANSPORT=websocket)
vendor/bin/pint          # code style
```

The playground lets anyone on the machine in and starts shells in a temporary
folder, away from the package's own files.

## License

MIT. Security issues: atangageihlekecollins@gmail.com, not a public issue.
