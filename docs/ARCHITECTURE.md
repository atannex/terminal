# Architecture

A process-management engine (sessions, workers, drivers, transports) with a
Laravel integration layer (HTTP, Blade, Artisan, Gate, events) on top.

## Parts

```
src/
├── TerminalManager.php          the API (Terminal facade)
├── Terminal.php                 static hooks: Terminal::auth(), enabled()
├── TerminalServiceProvider.php  bindings, routes, limiters, publishing, commands
├── Contracts/                   Driver, SessionRepository, Transport
├── Drivers/                     Local, Docker, Ssh, AbstractDriver, DriverRegistry
├── Targets/                     Target (a config entry), TargetRegistry
├── Sessions/                    SessionManager (the engine), TerminalSession (the API object),
│                                SessionRecord (immutable state), Runtime (a session's folder),
│                                Repositories/ Database…, File…
├── Processes/                   WorkerLauncher, CommandRunner, CleanSlate
├── Transport/                   TransportManager, HttpTransport, WebSocketTransport, PusherSigner
├── Security/                    Authorizer, OriginValidator
├── Audit/                       AuditLogger
├── Support/                     Environment (PHP, PATH, env), Capabilities (what the host allows), Diagnostics
├── Http/                        Controllers (Page, Session, Command), Middleware, Concerns
├── Events/ Exceptions/ Enums/ Console/ View/
bin/
├── terminal-worker              the session worker (standalone PHP, no Laravel)
└── pty-bridge.py                runs a program on a PTY, bridges it to stdio
resources/js/                    the browser client (xterm.js), built to dist/
```

Each class has one job and gets what it needs injected. Services that read
config are bound per resolution (not shared), and the controllers and manager
resolve them when used, so a long-lived process (Octane, a queue worker, the
facade) always sees the current config.

## A live session

1. `POST /terminal/sessions {target, cols, rows}`: Authorize → ConfirmPassword
   → ValidateOrigin → `SessionController::store` checks the target's ability,
   then `TerminalManager::create`.
2. `SessionManager::start` checks the host (`Capabilities`), the driver
   (`Driver::problem`), and the limits; creates `storage/terminal/sessions/{id}`
   (`0700`) with `meta.json`, `rc`, `size`, `base`, `out`, `in`, `seen`; saves a
   `SessionRecord` (starting); and starts the worker (`WorkerLauncher`).
3. `bin/terminal-worker --detach DIR` forks into its own session (pcntl) and
   closes the request's descriptors (`CleanSlate`). Without pcntl, it is started
   through `/bin/sh -c '… &'`, with `setsid` when present.
4. The worker runs `meta.argv`: `pty-bridge.py ROWS COLS size [--limit …] --
   <driver's program>`, or util-linux `script`. The bridge forks the program on
   a PTY (applying resource limits first), and relays bytes.
5. The worker loop (every ≤15 ms): read output → append to `out`, trim to
   `max_output_size` (advancing `base`), publish if WebSockets are on; take
   `in` (under a lock) → write to the PTY; apply `resize`; touch `beat`; end on
   exit, `stop`, idle (`seen` too old) or lifetime. On the way out it hangs up
   the program's process group and writes `exit.json`.
6. Once `beat` appears, the record becomes running, `TerminalSessionStarted`
   fires, and the browser is told the session and its transport.

The session folder is the only channel between requests and the worker:

| File | Written by | |
|---|---|---|
| `meta.json` | manager | the program, env, limits, publish settings (`0600`) |
| `in` | requests | keystrokes, appended under `flock`; the worker takes and truncates |
| `out`, `base` | worker | output; `base` is the absolute offset of `out`'s first byte |
| `size`, `resize` | requests | the size, and a flag to apply it (SIGUSR1 to the bridge) |
| `seen` | requests | touched by every request: someone is watching |
| `beat` | worker | its pid, touched every second |
| `stop` | requests/cleanup | the reason to hang up |
| `exit.json` | worker | `{code, reason, ended_at}` |
| `lock` | both | shared/exclusive lock while `out` is read/trimmed |

Output is addressed by absolute byte offset: a reader asks "from N", gets
`{from, to, data}` (from ≥ N if older output was trimmed). That is what makes
reconnecting, replay, ordering and gap-filling exact.

## State

`SessionStatus`: starting → running → exited | terminated | expired | failed |
lost. `SessionManager::reconcile` brings a record in line with its folder
whenever it is read: `exit.json` decides the end state; no heartbeat and no
`exit.json` means lost (a host that kills a session within 30 s is remembered
in `storage/terminal/host.json`, and gets command mode). Records live in a
`SessionRepository`: the database (`terminal_sessions`) or JSON files.

## Transports

Input always goes up as `POST …/input` with the raw bytes as the body (a form
field would lose a trailing Enter to `TrimStrings`), one request at a time per
tab, so keystrokes keep their order.

Output comes down one of three ways:

- **websocket**: the worker publishes each batch (≤10 ms, ≤6000 bytes per
  message) to `private-terminal-session.{id}` through the Pusher HTTP API
  (Reverb speaks it), signed with the app secret: event `output`
  `{from, to, data: base64}`, and `ended` `{code, reason, offset}`. The browser
  joins the channel with auth from `POST …/channel` (owner only), catches up
  over HTTP, then applies pushed chunks in order; a chunk past its offset
  triggers a fill over HTTP. A heartbeat (`POST …/heartbeat`, 30 s) keeps the
  session from idling and catches a gap at the end. If the socket drops, the
  page polls until it is back.
- **stream**: `GET …/stream?offset=N` holds a response open for
  `stream_seconds` as server-sent events (`hello`, `output`, `exit`,
  `reconnect`), starting with 4 kB of padding so proxies pass it on. If
  `hello` doesn't arrive in 3.5 s (a buffering server), the page polls.
- **poll**: `GET …/output?offset=N`, every 30–400 ms (slower while idle or hidden).

## Command mode

`POST /terminal/run {command, cwd, target}`: the driver turns the command
(with `exec 2>&1`, an EXIT trap printing `\x1e\x1e$PWD`, and the prelude for
local targets) into an argument list; `CommandRunner` runs it with `proc_open`
in its own process group, with bounded reads, the timeout and the output limit,
and stops the whole group when either is hit or the browser leaves. The
response streams the output, then `\x1e{"code","cwd"}`.

Not Symfony Process here: its pipe reader drains a fast producer in one call,
without bound. Symfony Process is used for the short checks (probes, `docker
inspect`), where output is small.

## The environment of a shell

`Environment` builds it: the command-line PHP (not php-fpm/lsphp), a PATH with
config folders, the server's PATH and the usual places (`/usr/local/bin`,
`~/bin`, `~/.composer/vendor/bin`, linuxbrew, homebrew…), `HOME`, `TERM`,
locale, and nothing of the app's own variables. Local shells read a start-up
file (`rc`): the user's `.bashrc`, then `php()` meaning the CLI PHP, a
`composer.phar` fallback, a default prompt, and the start folder.
