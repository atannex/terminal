# Changelog

## 1.0.1 - 2026-12-02

- Fix: sessions and command-mode commands failed to start (exit 127) when the
  process starting them had file descriptors numbered above 9 open, as on
  busy web servers and CI runners: a POSIX `sh` can't close those. Processes
  are now started through bash when there is one, which closes every inherited
  descriptor; plain `sh` closes 3 to 9.
- Documentation: everything is now in one README; the docs/ folder is gone.

## 1.0.0 - 2026-12-01

First release.

- Live terminal sessions on a real PTY (python3 `pty`, or util-linux
  `script`), each a detached, supervised worker: full-screen programs,
  resizing, Ctrl+C/Ctrl+D, reattaching after a reload.
- Drivers: `local`, `docker` (`docker exec`), `ssh` (strict host keys), and
  custom drivers through `Terminal::extend()`.
- Transports: WebSockets through Laravel Reverb or any Pusher-protocol server
  (output pushed by the worker, ordered by byte offsets, gaps filled over
  HTTP, HTTP while the socket is down), server-sent events, and polling.
- Command mode where a host can't keep a process alive, chosen automatically.
- Off and deny-by-default; permissions (view, open, write, resize, terminate)
  through `Terminal::auth()`, Gate abilities or an allow-list; per-target
  abilities; password re-check; origin checks; IP allow-list; rate limits;
  sessions bound to their owner; limits on sessions, idleness, lifetime,
  output and (python3) memory/CPU/processes/file size.
- Processes never inherit the web server's file descriptors.
- Database records (`terminal_sessions`) and audit trail
  (`terminal_audit_logs`), or files without a database; retention.
- Events for the session lifecycle, input, output and refusals.
- `/terminal` page and `<x-terminal />` component: tabs, target picker,
  clear, reconnect, full screen, extra keys on touch screens, shortcut buttons
  that only fill the prompt; no build step.
- `terminal:install`, `terminal:diagnose`, `terminal:status`,
  `terminal:sessions`, `terminal:cleanup`.
