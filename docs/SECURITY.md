# Security

A browser terminal gives whoever uses it everything the server account it runs
as can do: read `.env`, change code, reach the database, run anything. Treat
access to it like SSH access to the server. This page is how the package keeps
that door shut, and what is left to you.

## The model

**Trusted administrators only.** The terminal is for the people who would
otherwise have SSH. It is not a feature for ordinary users of your app, and no
setting makes it safe for them: a shell can't be restricted to "some commands".
If you need users to run specific tasks, build those tasks (queued jobs,
Artisan commands behind buttons), not a terminal.

**Off, and closed, by default.**

| Layer | Default | Where |
|---|---|---|
| Switched on | no (`TERMINAL_ENABLED=false`); every route 404s | `Authorize` middleware |
| Your middleware | `web`, `auth` | `terminal.middleware` |
| Who may | nobody | `Security\Authorizer` |
| Address | any; set `TERMINAL_ALLOWED_IPS` | `Authorize` |
| Password re-check | on: before opening, and after 15 minutes without typing | `ConfirmPassword` |
| Origin | must be this app (or `TERMINAL_ALLOWED_ORIGINS`) for every change | `ValidateOrigin` |
| CSRF | on every change (your `web` middleware) | Laravel |
| Rate limits | per account, per kind of request | `terminal-*` limiters |
| Session ownership | every request checks the session belongs to the requester | `ResolvesSessions` |

## Authorization

Nothing is allowed until one of these says so, checked in this order:

1. `Terminal::auth(fn (?User $user, Permission $permission, array $context) => bool)`
2. `TERMINAL_ALLOW_USERS` (ids or emails): every permission
3. a Gate ability for the permission: `terminal.view`, `terminal.open`,
   `terminal.write`, `terminal.resize`, `terminal.terminate`
4. a `viewTerminal` Gate ability: every permission

Permissions: **view** (the page, one's own sessions, their output), **open**
(start a session or run a command), **write** (type), **resize**, **terminate**.
A read-only observer, for instance, can be given view without write.

A target can ask for one more ability (`'ability' => 'terminal.production'`),
checked before a session opens on it or a command runs on it. An ability that
isn't defined does not pass.

`Gate::before()` hooks (e.g. "super admins may do anything") take part only once
one of the abilities above is defined. They do not open the terminal by
themselves: enabling it is always a deliberate act.

## Sessions

- Ids are 40 random characters (≈206 bits). They are checked against the
  owner on every request; someone else's id answers exactly like one that
  doesn't exist (404), and the attempt is recorded.
- Joining a session's WebSocket channel is authorized by the package (only
  its owner), with the channel's name checked against the session.
- A session ends when its shell exits, when it is closed, after
  `idle_timeout` (default 15 min) with nobody watching, or after `lifetime`
  (default 8 h) whatever happens. Its whole process group is hung up, then
  killed. Ended sessions refuse input (410).
- Limits: `max_per_user` (2) and `max_total` (10) running sessions.
- Session folders are created `0700`; `meta.json` (which can hold WebSocket
  credentials) `0600`.
- Processes never inherit the web server's open file descriptors (its
  listening socket among them).

## Process execution

- Drivers return argument lists; programs are started without a shell line
  built from data. Two fixed exceptions, both made only of package paths and
  config, each escaped: starting the worker where pcntl is missing
  (`/bin/sh -c '… &'`), and util-linux `script` (which takes one command line).
- Command mode necessarily runs the user's command in a shell: that is what
  the user asked for. It is handed to the driver as one argument.
- Nothing from a URL is executed. The browser chooses a target by name only;
  hosts, containers, users, keys and folders come from config.
- The shell does not inherit the app's environment variables (Laravel puts
  `.env` into the process); it gets a clean set plus `terminal.shell.env`.
- Limits: `command_timeout` and `max_output_size` in command mode (the whole
  process group is stopped); output kept per session; with python3, memory,
  CPU, process and file-size limits (`terminal.process.limits`).

## Docker and SSH targets

- **Docker**: whoever may open a session on a docker target can do what that
  container's user can. Give such targets their own ability. Access to the
  Docker daemon is root-equivalent on most hosts: the web server user should
  only have it if you mean it. Container names are validated (never an option).
- **SSH**: `StrictHostKeyChecking=yes` with your own `known_hosts` (no trust on
  first use), `BatchMode`, no agent or port forwarding, the key from config.
  Keys and hosts never reach the browser. Use a dedicated key with only the
  rights the terminal needs, and keep it out of the web root (e.g.
  `storage/app/terminal`, mode `0600`).

## Audit

Recorded in the log (`TERMINAL_AUDIT_CHANNEL` to separate it) and, once
migrated, `terminal_audit_logs`: sessions started, ended, terminated and
failed; commands run in command mode (that one was run, not what); every
refusal (permission, address, origin, someone else's session). Events
(`TerminalAccessDenied`, `TerminalSessionStarted`, …) let you alert on them.

**Typed commands are not recorded by default.** `TERMINAL_AUDIT_COMMANDS=true`
records each line typed (and command-mode commands in full). Lines typed can
contain passwords and tokens: if you turn it on, protect and expire that log
(`audit.retention_days`). Terminal output is never stored in the database.

## Running it in production

- Keep it off unless needed; switch it on for a maintenance window if you can.
- Serve the app over HTTPS only.
- Set `TERMINAL_ALLOWED_IPS` (an office or VPN range).
- Grant access to named people, not a role many people have.
- Keep the password re-check on; consider a shorter `TERMINAL_PASSWORD_TIMEOUT`.
- Run the web server as an unprivileged user; never as root.
- Ship the audit log somewhere the terminal's user can't edit.
- Schedule `terminal:cleanup` hourly.
- Run `terminal:diagnose` after every deploy.

## Reporting

Security issues: atangageihlekecollins@gmail.com, not a public issue.
