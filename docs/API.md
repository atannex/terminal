# API

## The facade

`Atannex\Terminal\Facades\Terminal` (alias `Terminal`), backed by `TerminalManager`.
Calls from code are trusted: they don't ask the Gate. Check with `allows()`
when acting for a user.

```php
use Atannex\Terminal\Facades\Terminal;
use Atannex\Terminal\Enums\Permission;

// Start a live session (throws TerminalException subclasses when it can't).
$session = Terminal::create([
    'user' => $user,              // or 'owner' => 'any-key'
    'target' => 'local',          // default: terminal.default_target
    'cols' => 120, 'rows' => 30,
    'context' => ['reason' => 'deploy'],  // recorded in the session's metadata
]);

Terminal::session($id);           // any session, or null
Terminal::session($id, $user);    // only if $user owns it
Terminal::sessions($user);        // a user's sessions (all states)
Terminal::sessions();             // everyone's
Terminal::active();               // running sessions

Terminal::target('app');          // Target
Terminal::targets();              // all configured
Terminal::targetsFor($user);      // those $user may open

Terminal::allows($user, Permission::Open, ['target' => 'local']);
Terminal::auth(fn ($user, Permission $permission, array $context) => ...);
Terminal::extend('name', fn ($app) => new MyDriver);
Terminal::driver('docker');

Terminal::mode();                 // 'interactive' or 'command'
Terminal::transport()->name();    // 'websocket', 'stream' or 'poll'
Terminal::capabilities();         // Support\Capabilities
Terminal::cleanup();              // ['reconciled' => …, 'stopped' => …, 'removed' => …, 'purged' => …]
Terminal::enabled();
```

## A session

`Atannex\Terminal\Sessions\TerminalSession`

```php
$session->id();
$session->owner();                // "App\Models\User:1"
$session->target();               // "local"
$session->driver();               // "local"
$session->status();               // SessionStatus (checks the worker)
$session->isRunning();
$session->exitCode();             // once it has ended

$session->write("ls -la\n");      // "\x03" Ctrl+C, "\x04" Ctrl+D; throws when ended
$session->resize(132, 40);
$session->read(0);                // ['offset' => next, 'from' => start, 'data' => bytes]
$session->read($offset, 65536);
$session->terminate();            // ends the shell and its process group

$session->record();               // SessionRecord (immutable)
$session->toArray();
```

`SessionStatus`: `Starting`, `Running`, `Exited`, `Terminated`, `Expired`,
`Failed`, `Lost` (`->active()` for the first two).

## Exceptions

All extend `TerminalException` (`->status()` is the HTTP status the routes use).

| | |
|---|---|
| `TerminalAuthorizationException` | 403 |
| `TerminalSessionException` | not found (404), ended (410), limits (429), no live sessions here (409) |
| `TerminalDriverException` | unknown target or driver, or a target that can't be used (422) |
| `TerminalProcessException` | a worker or program that couldn't start (503) |

## Events

| Event | When | Properties |
|---|---|---|
| `TerminalSessionStarted` | a shell started | `session`, `user` |
| `TerminalSessionStopped` | it exited, was closed, expired or was lost | `session`, `status`, `exitCode` |
| `TerminalSessionFailed` | one couldn't start | `target`, `user`, `reason` |
| `TerminalInputReceived` | keystrokes arrived (exactly as typed: may contain secrets) | `session`, `data` |
| `TerminalOutputReceived` | output was read over HTTP (not raised for WebSocket pushes) | `session`, `data`, `offset` |
| `TerminalAccessDenied` | a refusal: permission, address, origin, someone else's session | `user`, `reason`, `ip`, `sessionId` |

## Contracts to replace

| Interface | Default | |
|---|---|---|
| `Contracts\Driver` | Local, Docker, Ssh | `Terminal::extend()` |
| `Contracts\SessionRepository` | Database / File | `$this->app->bind(SessionRepository::class, …)` |
| `Contracts\Transport` | Http / WebSocket | (chosen by `TransportManager`) |

## HTTP endpoints

Under `terminal.path` (default `/terminal`), behind your middleware,
`Authorize`, and (except `confirm`) `ConfirmPassword` + `ValidateOrigin`.
Errors are JSON `{message}` with the status above; `423` means "enter the
password again" (go to `confirm?back=`), `419` "page expired".

| | | Permission |
|---|---|---|
| `GET /` | the full-screen terminal | view |
| `GET\|POST /confirm` | the password page | view |
| `GET /assets/{terminal.js,terminal.css}` | the client (no auth; 404 when off) | |
| `POST /run` `{command, cwd?, target?, cols?}` | command mode: streamed output, then `\x1e{"code","cwd"}` | write + target |
| `GET /sessions` | your sessions | view |
| `POST /sessions` `{target?, cols?, rows?}` | open one: `{session, transport}` | open + target |
| `GET /sessions/{id}` | `{session, transport, offset}` | view |
| `GET /sessions/{id}/stream?offset=` | SSE: `hello`, `output {from,to,data}`, `exit {session}`, `reconnect` | view |
| `GET /sessions/{id}/output?offset=` | `{from, offset, data, running, session}` | view |
| `POST /sessions/{id}/input` | body: the raw keystrokes (≤64 kB) | write |
| `POST /sessions/{id}/resize` `{cols, rows}` | | resize |
| `POST /sessions/{id}/heartbeat` | `{running, offset}` | view |
| `POST /sessions/{id}/channel` `{socket_id, channel_name}` | Pusher channel auth | view |
| `DELETE /sessions/{id}` | close it | terminate |

`data` is base64; offsets are absolute byte positions in the session's output.
