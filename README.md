# atannex/terminal

A real terminal for your Laravel app, in the browser. The people you choose
open live shell sessions on the server, inside a Docker container, or on
another machine over SSH: `vim`, `top`, `tail -f`, prompts that ask questions,
colours, tabs, and a Ctrl+C that really interrupts. Output arrives over
WebSockets (Laravel Reverb) or plain HTTP, so it works on a VPS, in Docker, on
localhost, and on shared hosting that allows processes to run.

> **It is off, and nobody may use it, until you say so.** A terminal in a web
> page gives whoever uses it everything the server account can do. Read
> [Security](#security) before you switch it on in production.

## Contents

1. [Requirements](#requirements)
2. [Installation](#installation)
3. [Who may use it](#who-may-use-it)
4. [Opening the terminal](#opening-the-terminal)
5. [Targets: this server, Docker, SSH](#targets-this-server-docker-ssh)
6. [WebSockets with Reverb](#websockets-with-reverb)
7. [Using it from your code](#using-it-from-your-code)
8. [Events](#events)
9. [Artisan commands](#artisan-commands)
10. [Configuration](#configuration)
11. [Security](#security)
12. [Deployment notes](#deployment-notes)
13. [Troubleshooting](#troubleshooting)
14. [Known limitations](#known-limitations)
15. [Upgrading and removing](#upgrading-and-removing)

## Requirements

- PHP 8.2+, Laravel 11, 12 or 13
- Linux or macOS on the machine running the sessions
- `proc_open` allowed (it is on almost every host)
- For live sessions: `python3` (recommended) or util-linux `script`. Without
  either, you get **command mode**: each command runs on its own and streams
  its output, but full-screen programs and prompts don't work.
- Optional: `ext-pcntl` and `ext-posix` in the command-line PHP; Laravel Reverb
  for WebSockets; the `docker` CLI for Docker targets; the `ssh` client for SSH
  targets.

`php artisan terminal:diagnose` checks all of this on your server.

## Installation

```bash
composer require atannex/terminal
php artisan terminal:install
php artisan migrate
```

`terminal:install` publishes `config/terminal.php`, explains the next steps and
checks your server. The migration adds two tables: `terminal_sessions` (who
opened which session, on what, and how it ended) and `terminal_audit_logs`.
Without them the package still works, keeping sessions in files and the audit
trail in your log.

Then, in `.env`:

```dotenv
TERMINAL_ENABLED=true
```

And schedule the cleanup (`routes/console.php`):

```php
Schedule::command('terminal:cleanup')->hourly();
```

## Who may use it

Nobody, until you say who. Pick one of these (they are checked in this order).

**A callback**, in a service provider's `boot()`:

```php
use Atannex\Terminal\Terminal;

Terminal::auth(fn ($user) => $user?->isSuperAdmin());
```

The callback also receives the permission being checked and some context, so
you can be finer-grained:

```php
use Atannex\Terminal\Enums\Permission;

Terminal::auth(function ($user, Permission $permission, array $context) {
    if (! $user?->hasRole('admin')) {
        return false;
    }

    // Admins may watch sessions; only the lead may type into them.
    return $permission === Permission::View || $user->email === 'lead@example.com';
});
```

**A list of people**, in `.env` (ids or emails): `TERMINAL_ALLOW_USERS=you@example.com,ops@example.com`

**Gate abilities**: `viewTerminal` for everything, or one per permission:
`terminal.view`, `terminal.open`, `terminal.write`, `terminal.resize`,
`terminal.terminate`.

```php
Gate::define('viewTerminal', fn ($user) => in_array($user->email, ['you@example.com']));
```

A `Gate::before()` hook alone (such as "super admins may do anything") does
**not** open the terminal: switching it on is always a deliberate choice.

The permissions are: **view** (the page, your sessions, their output),
**open** (start a session or run a command), **write** (type), **resize**,
**terminate** (close a session).

## Opening the terminal

**The full-screen page** is at `https://your-app/terminal`. It has tabs, a
picker for new tabs when there are several targets, clear, reconnect, full
screen and close buttons, and a status line.

**Inside your own pages**, use the Blade component:

```blade
<x-terminal />
<x-terminal height="70vh" />
<x-terminal :tabs="true" :shortcuts="false" target="app" class="my-terminal" />
```

| Prop | Default | |
|---|---|---|
| `height` | `480px` | |
| `tabs` | `false` | Several sessions in one terminal. |
| `shortcuts` | `true` | Show the shortcut buttons from the config. |
| `fill` | `false` | Fill the parent element instead of a fixed height. |
| `target` | the default target | The target new tabs open on. |

The component brings its own script and stylesheet (no build step, no
`vendor:publish`), once per page however many terminals it has. It renders
nothing for someone who may not use the terminal, and works in Livewire and
Turbo pages.

**Keys**: Ctrl+C interrupts (or copies, when text is selected),
Ctrl+Shift+C / Ctrl+Shift+V copy and paste, Ctrl+D ends the shell, and Enter
on an ended session starts a new one. On phones and tablets a row of extra
keys appears (Esc, Tab, Ctrl, arrows, ^C, ^D).

**Shortcut buttons** put a command on the prompt; Enter runs it, never the
click. Set your own in `config/terminal.php`:

```php
'frontend' => [
    'shortcuts' => [
        'git pull',
        'composer install --no-dev --optimize-autoloader',
        'php artisan migrate --force',
        'php artisan optimize',
    ],
],
```

**Restyling**: the frame uses CSS custom properties, and the screen's colours
and font come from `terminal.frontend.theme`:

```css
.atx-terminal { --atx-bg: #000; --atx-accent: #ff7a59; --atx-radius: 0; }
```

Sessions survive a page reload: the page reattaches to its running shells and
replays what they printed.

## Targets: this server, Docker, SSH

A target is where a session's shell runs. The browser only ever sends a
target's name; hosts, containers and keys stay in your config.

```php
// config/terminal.php
'default_target' => 'local',

'targets' => [

    // A shell on the machine running Laravel.
    'local' => [
        'driver' => 'local',
        'label' => 'This server',
        'shell' => null,            // bash, else sh
        'cwd' => null,              // the project's root
    ],

    // A shell inside a running Docker container (docker exec).
    'app' => [
        'driver' => 'docker',
        'label' => 'App container',
        'container' => 'my-app-php',
        'shell' => '/bin/sh',
        'user' => 'www-data',       // optional
        'workdir' => '/var/www/html',
        'ability' => 'terminal.docker',
    ],

    // A shell on another machine over SSH.
    'production' => [
        'driver' => 'ssh',
        'label' => 'Production',
        'host' => 'app.example.com',
        'port' => 22,
        'username' => 'deploy',
        'identity_file' => storage_path('app/terminal/id_ed25519'),
        'known_hosts' => storage_path('app/terminal/known_hosts'),
        'ability' => 'terminal.production',
    ],
],
```

**`ability`** is an extra Gate ability a user needs before opening a session
on that target. Give every Docker and SSH target one:

```php
Gate::define('terminal.production', fn ($user) => $user->email === 'lead@example.com');
```

**Docker**: the web server's user needs access to the Docker daemon, which is
root-equivalent on most hosts; grant it deliberately. If Laravel itself runs
in a container, the `local` target already is a shell in that container.

**SSH**: the server's host key must already be in your `known_hosts` file
(there is no trust-on-first-use). Fill it once and check the fingerprint:

```bash
ssh-keyscan -p 22 app.example.com > storage/app/terminal/known_hosts
```

Use a dedicated key (`chmod 600`), outside `public/`. Connections use strict
host-key checking and batch mode, with no agent or port forwarding.

**Your own driver** (Kubernetes, say): implement
`Atannex\Terminal\Contracts\Driver` and register it in a provider:

```php
use Atannex\Terminal\Contracts\Driver;
use Atannex\Terminal\Facades\Terminal;
use Atannex\Terminal\Targets\Target;

class KubernetesDriver implements Driver
{
    public function problem(Target $target): ?string
    {
        return null; // or why this target can't be used right now
    }

    public function interactive(Target $target, array $session): array
    {
        return ['kubectl', '-n', $target->get('namespace', 'default'), 'exec', '-it', $target->get('pod'), '--', '/bin/sh'];
    }

    public function command(Target $target, string $script, string $cwd): array
    {
        return ['kubectl', '-n', $target->get('namespace', 'default'), 'exec', '-i', $target->get('pod'), '--', 'sh', '-c', $script];
    }

    public function workingDirectory(Target $target): string
    {
        return '/';
    }

    public function localFilesystem(): bool
    {
        return false;
    }
}

Terminal::extend('kubernetes', fn ($app) => new KubernetesDriver);
```

```php
'targets' => ['web' => ['driver' => 'kubernetes', 'pod' => 'web-0', 'namespace' => 'prod', 'ability' => 'terminal.k8s']],
```

Drivers return argument lists, never shell strings; validate any config value
that ends up as an argument.

## WebSockets with Reverb

Out of the box, output reaches the browser over HTTP (a response held open,
or polling where a server buffers). With Laravel Reverb it is pushed over
WebSockets the moment it is produced:

```bash
php artisan install:broadcasting    # installs Reverb, writes REVERB_* to .env
php artisan reverb:start            # keep it running (Supervisor, systemd)
```

```dotenv
TERMINAL_TRANSPORT=websocket        # or auto: WebSockets when a reverb connection is configured
```

The package reads the `reverb` connection from `config/broadcasting.php` and
authorizes its own channels; your `routes/channels.php` isn't involved. If
browsers reach Reverb through a proxy at another address:

```dotenv
TERMINAL_WS_CLIENT_HOST=ws.example.com
TERMINAL_WS_CLIENT_PORT=443
TERMINAL_WS_CLIENT_SCHEME=https
```

Typing always goes to the server as ordinary HTTP requests. If Reverb goes
down, terminals keep working over HTTP and switch back when it returns.
Nothing is lost or shown twice. Any Pusher-protocol server works the same way.

## Using it from your code

```php
use Atannex\Terminal\Facades\Terminal;

$session = Terminal::create(['user' => $user, 'target' => 'local']);

$session->write("php artisan about\n");   // "\x03" is Ctrl+C, "\x04" Ctrl+D
$output = $session->read(0)['data'];      // what it printed, from the start
$session->resize(132, 40);
$session->status();                       // SessionStatus::Running
$session->terminate();                    // ends the shell and everything it started

Terminal::session($id, $user);            // a session, only if $user owns it
Terminal::sessions($user);                // a user's sessions
Terminal::active();                       // every running session
Terminal::targetsFor($user);              // the targets $user may open
Terminal::allows($user, Permission::Open);
Terminal::mode();                         // 'interactive' or 'command'
```

Calls from your code are trusted: `create()` doesn't check permissions (the
web routes do). Use `Terminal::allows()` when you act for a user.

`read($offset)` returns `['offset' => where to read next, 'from' => where this
output starts, 'data' => the bytes]`. Statuses: `Starting`, `Running`,
`Exited`, `Terminated`, `Expired`, `Failed`, `Lost`.

Errors are `Atannex\Terminal\Exceptions\TerminalException` subclasses:
authorization (403), session (not found, ended, limit reached), driver
(unknown or unusable target), process (couldn't start).

## Events

| Event | When |
|---|---|
| `TerminalSessionStarted` | a shell started (`session`, `user`) |
| `TerminalSessionStopped` | it exited, was closed, expired or was lost (`session`, `status`, `exitCode`) |
| `TerminalSessionFailed` | one couldn't start (`target`, `user`, `reason`) |
| `TerminalInputReceived` | keystrokes arrived (`session`, `data`: exactly as typed, which can include passwords) |
| `TerminalOutputReceived` | output was read over HTTP (`session`, `data`, `offset`); not raised for WebSocket pushes |
| `TerminalAccessDenied` | a refusal: permission, address, origin, or someone else's session (`user`, `reason`, `ip`, `sessionId`) |

All in `Atannex\Terminal\Events`. For example, to be told about refusals:

```php
Event::listen(TerminalAccessDenied::class, fn ($e) => Log::channel('security')->warning('Terminal refused', ['reason' => $e->reason, 'ip' => $e->ip]));
```

## Artisan commands

```bash
php artisan terminal:install            # publish the config (--migrations, --assets), then check the server
php artisan terminal:diagnose           # PASS / WARN / FAIL for everything it needs
php artisan terminal:diagnose --spawn   # ...and start a real session to prove it works
php artisan terminal:diagnose --fresh   # forget earlier findings and look again
php artisan terminal:status             # on/off, mode, transport, targets, running sessions
php artisan terminal:sessions           # running sessions (--all for ended ones)
php artisan terminal:sessions --kill=ID # close one (--kill-all for every one)
php artisan terminal:cleanup            # end expired sessions, remove leftovers, forget old records
```

## Configuration

Every setting has an `.env` variable. The defaults are the safe ones.

| .env | Default | |
|---|---|---|
| `TERMINAL_ENABLED` | `false` | Off: every route is 404. |
| `TERMINAL_PATH_PREFIX` | `terminal` | Where it lives. |
| `TERMINAL_DOMAIN` | | Serve it on one domain only. |
| `TERMINAL_ALLOW_USERS` | | Ids or emails given every permission. |
| `TERMINAL_CONFIRM_PASSWORD` | `true` | Ask for the password before it opens. |
| `TERMINAL_PASSWORD_TIMEOUT` | `900` | Seconds without typing before asking again. |
| `TERMINAL_VALIDATE_ORIGIN` | `true` | Changes must come from your app's pages. |
| `TERMINAL_ALLOWED_ORIGINS` | | More allowed origins, comma-separated. |
| `TERMINAL_ALLOWED_IPS` | any | IPs or CIDR ranges, comma-separated. |
| `TERMINAL_MODE` | `auto` | `interactive`, `command`, or `auto`. |
| `TERMINAL_TARGET` | `local` | The default target. |
| `TERMINAL_SHELL` | bash, else sh | The local shell. |
| `TERMINAL_CWD` | project root | Where local shells start. |
| `TERMINAL_PHP` | found | The command-line PHP (what `php` means in the terminal). |
| `TERMINAL_PATH` | | More folders to find commands in, colon-separated. |
| `TERMINAL_SESSION_STORE` | `auto` | `database`, `file`, or `auto`. |
| `TERMINAL_DB_CONNECTION` | default | |
| `TERMINAL_STORAGE` | `storage/terminal` | Running sessions' files. |
| `TERMINAL_MAX_SESSIONS_PER_USER` | `2` | |
| `TERMINAL_MAX_SESSIONS` | `10` | For the whole server. |
| `TERMINAL_IDLE_TIMEOUT` | `900` | Seconds with nobody watching before a session closes. |
| `TERMINAL_SESSION_LIFETIME` | `28800` | Seconds a session may live at all. |
| `TERMINAL_SESSION_RETENTION` | `7` | Days ended sessions are remembered. |
| `TERMINAL_MAX_OUTPUT` | `1048576` | Bytes of output kept per session (and the most a command may print in command mode). |
| `TERMINAL_COMMAND_TIMEOUT` | `300` | Command mode: seconds a command may run. |
| `TERMINAL_LIMIT_MEMORY` | | MB per process (needs python3). |
| `TERMINAL_LIMIT_CPU` | | CPU seconds (needs python3). |
| `TERMINAL_LIMIT_PROCESSES` | | Counts all the server user's processes: be generous. |
| `TERMINAL_LIMIT_FILE_SIZE` | | MB per file written. |
| `TERMINAL_TRANSPORT` | `auto` | `websocket`, `stream`, `poll`, or `auto`. |
| `TERMINAL_STREAM_SECONDS` | `20` | How long one streamed response is held open. |
| `TERMINAL_BROADCAST_CONNECTION` | `reverb` | Where WebSocket credentials come from. |
| `TERMINAL_WS_APP_ID`, `_KEY`, `_SECRET`, `_HOST`, `_PORT`, `_SCHEME` | | Or set them directly. |
| `TERMINAL_WS_CLIENT_HOST`, `_PORT`, `_SCHEME` | same | Where browsers connect, if different. |
| `TERMINAL_AUDIT` | `true` | The audit trail. |
| `TERMINAL_AUDIT_CHANNEL` | default | Log channel for it. |
| `TERMINAL_AUDIT_DATABASE` | `true` | Also in `terminal_audit_logs`. |
| `TERMINAL_AUDIT_COMMANDS` | `false` | Also record each line typed. Can capture secrets. |
| `TERMINAL_AUDIT_RETENTION` | `90` | Days audit entries are kept. |
| `TERMINAL_ASSETS` | `route` | `published` to serve them from `public/vendor/terminal`. |

In `config/terminal.php` only: `middleware` (default `['web', 'auth']`; use
your admin guard, e.g. `['web', 'auth:admin']`), `targets`, `shell.env` (extra
variables for every shell), `security.rate_limits`, `frontend.shortcuts` and
`frontend.theme`.

## Security

What the package does for you:

- **Off by default**, and denied to everyone until you say who.
- **Password re-check** before the terminal opens, and again after 15 minutes
  without typing.
- **Origin check, CSRF and rate limits** on every request that changes
  something; an optional IP allow-list.
- **Private sessions**: each session answers only to the account that opened
  it. Someone else's session id answers like one that doesn't exist, and the
  attempt is recorded.
- **Limits**: sessions per person and per server, idle time, total lifetime,
  output kept, and (with python3) memory, CPU and processes. When a session
  ends, everything it started is ended too.
- **Clean processes**: shells don't inherit your app's `.env` variables or the
  web server's open sockets. Nothing from a URL is ever executed; targets are
  chosen by name only.
- **Audit trail** in your log and the database: sessions started and ended,
  commands run in command mode, and every refusal. Terminal output is never
  stored in the database. Typed commands are recorded only if you set
  `TERMINAL_AUDIT_COMMANDS=true` (they can contain passwords).

What is up to you:

- Give access only to people who would otherwise have SSH. A shell can't be
  limited to "some commands"; for ordinary users, build specific features
  instead of giving them a terminal.
- In production: HTTPS only, `TERMINAL_ALLOWED_IPS` set to your office or VPN,
  named people rather than a broad role, and the web server running as an
  unprivileged user (never root).
- Give Docker and SSH targets their own `ability`, and a dedicated SSH key.
- Send the audit log somewhere the terminal's user can't change.
- Consider switching the terminal on only when you need it.

Report security issues to atangageihlekecollins@gmail.com rather than in a
public issue.

## Deployment notes

**Local**: `php artisan serve` handles one request at a time; the package
polls there automatically, or run `PHP_CLI_SERVER_WORKERS=4 php artisan serve`.

**Linux server (VPS)**: install `python3`; make sure the command-line PHP has
`pcntl` and `posix`; make `storage/terminal` writable by the web server's
user. Restarting PHP-FPM doesn't end sessions; to end them on deploy, run
`php artisan terminal:sessions --kill-all`.

**Docker**: the image needs a shell and `python3` (Alpine: `apk add bash
python3`), `pcntl` and `posix` (`docker-php-ext-install pcntl posix`), and an
init that reaps orphans (`tini`, or `docker run --init`).

**Several servers behind a load balancer**: sessions live on the server that
started them, so send `/terminal` to one server.

**Shared hosting**: hosts differ, so check rather than assume:
`php artisan terminal:diagnose --spawn`.

- `proc_open` disabled: the terminal can't run at all on that host.
- No `python3`/`script`, or background processes killed: command mode,
  automatically.
- `php` runs the wrong PHP: set `TERMINAL_PHP` (e.g. `/usr/bin/php`, or
  `/opt/alt/php83/usr/bin/php` on CloudLinux).
- `composer` or `git` not found: `TERMINAL_PATH=/folder/with/them`.
- Output arrives in bursts: the page switches to polling by itself;
  `TERMINAL_TRANSPORT=poll` skips the attempt.

The package never tries to get around a host's restrictions.

## Troubleshooting

**`/terminal` is 404**: `TERMINAL_ENABLED` isn't `true`, or the config is
cached (`php artisan config:clear`).

**403**: nobody has been allowed yet (`Terminal::auth()`, `viewTerminal`, or
`TERMINAL_ALLOW_USERS`), or `TERMINAL_ALLOWED_IPS` doesn't include you. Behind
a proxy, configure Laravel's trusted proxies. `terminal_audit_logs` records why.

**403 "did not come from this site"**: your page is on a different origin from
the app; add it to `TERMINAL_ALLOWED_ORIGINS`.

**It asks for the password every time**: the session cookie isn't kept;
check `SESSION_DOMAIN`, and `SESSION_SECURE_COOKIE` on plain HTTP.

**"command mode" instead of a live shell**: hover the badge, or run
`terminal:diagnose`. Install `python3`, set `TERMINAL_PHP`, or, if the host
stopped a session and you've fixed that, run `terminal:diagnose --fresh`.

**"The live terminal could not start"**: the message includes the worker's own
error; most often `TERMINAL_PHP` needs the full path of the command-line PHP.

**WebSocket never connects**: is `reverb:start` running and reachable from the
browser? An HTTPS page needs `wss`. `terminal:diagnose` checks the server side.
The terminal keeps working over HTTP meanwhile.

**Sessions close by themselves**: nobody was watching them for
`TERMINAL_IDLE_TIMEOUT` seconds, or they reached `TERMINAL_SESSION_LIFETIME`.

**"You have 2 terminal sessions open"**: `TERMINAL_MAX_SESSIONS_PER_USER`.
Close a tab, or `php artisan terminal:sessions --kill=ID`.

## Known limitations

- Windows servers aren't supported (WSL works as Linux).
- The SSH driver's commands and checks are tested, but it hasn't been tested
  end-to-end against an SSH server.
- There is no bundled Kubernetes driver; see the example above.
- Recording typed commands in live sessions is a best guess: a terminal can't
  tell typing from what programs echo.
- Resource limits need python3, and apply to local sessions.
- With a plain POSIX `sh` and no bash, open descriptors numbered above 9 are
  not closed before a session starts.
- Sessions live on one machine (see the load-balancer note above).

## Upgrading and removing

**Upgrading**:

```bash
composer update atannex/terminal
php artisan migrate
php artisan terminal:diagnose
```

Running sessions keep going; new ones use the new version. If you published
the assets, publish them again: `php artisan vendor:publish --tag=terminal-assets --force`.

**Removing**: nothing is deleted for you.

1. `php artisan terminal:sessions --kill-all`
2. Remove your `Terminal::auth()` or Gate definitions and any `<x-terminal />`.
3. `composer remove atannex/terminal`
4. If you want the data gone too: drop the `terminal_audit_logs` and
   `terminal_sessions` tables, and delete `storage/terminal/`,
   `config/terminal.php` and the `TERMINAL_*` lines in `.env`.

## Developing the package

```bash
composer install && npm install
npm run build        # resources/js and resources/css into dist/
composer test        # includes real PTY sessions, Docker, and a stand-in WebSocket server
composer serve       # a playground at /terminal and /embedded
composer reverb      # Reverb for the playground
vendor/bin/pint      # code style
```

## License

MIT
