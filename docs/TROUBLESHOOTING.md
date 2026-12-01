# Troubleshooting

Start with `php artisan terminal:diagnose` (add `--spawn` to start a real
session, `--fresh` to forget earlier findings).

**`/terminal` is 404.** `TERMINAL_ENABLED` isn't true (or the config is
cached: `php artisan config:clear`). Routes are cached? `php artisan
route:clear`.

**403.** Nobody may use it until you say who: `Terminal::auth()`, a
`viewTerminal` ability, or `TERMINAL_ALLOW_USERS`. A `Gate::before()` alone
doesn't count. Also check `TERMINAL_ALLOWED_IPS`, and, behind a proxy,
Laravel's `TrustProxies` (otherwise every request seems to come from the proxy).
`terminal_audit_logs` says why (`access denied`, with a reason).

**403 "did not come from this site".** The origin check: your page is on
another origin than the app (a different domain or port). Add it to
`TERMINAL_ALLOWED_ORIGINS`.

**The page keeps asking for the password.** That is the re-check
(`TERMINAL_PASSWORD_TIMEOUT`). If it asks every time, the session cookie isn't
kept (check `SESSION_DOMAIN`, `SESSION_SECURE_COOKIE` on plain HTTP).

**"command mode" instead of a live shell.** Hover the badge, or diagnose:
- no PTY: install `python3`;
- no command-line PHP: set `TERMINAL_PHP`;
- the host stopped a session: it kills background processes. If you fixed
  that, `php artisan terminal:diagnose --fresh`.

**"The live terminal could not start".** The message includes the worker's
own error (`storage/terminal/sessions/{id}/worker.log` while it exists). Most
often the command-line PHP: `TERMINAL_PHP=/usr/bin/php`.

**Typing works, output comes in bursts.** The server buffers responses. The
page should switch to polling within a few seconds; set
`TERMINAL_TRANSPORT=poll`, or use WebSockets.

**WebSocket never connects ("WebSocket unavailable: using HTTP").** Is Reverb
running and reachable from the browser at `TERMINAL_WS_CLIENT_HOST:PORT`
(mixed content: an HTTPS page needs `wss`)? Diagnose checks the server side.

**`composer: command not found` (or `git`).** The web server's PATH is bare;
the package adds the usual places. Anything else: `TERMINAL_PATH`.

**`php artisan` uses old settings after editing `.env`.** Cached config:
`php artisan config:clear`. (The shell doesn't inherit the app's variables, so
it isn't that.)

**`vim`/`top` look wrong after resizing.** With util-linux `script` (no
python3), resizes reach the shell only when it starts. Install python3.

**Sessions end after 15 minutes.** Nobody was watching them
(`TERMINAL_IDLE_TIMEOUT`), or they reached `TERMINAL_SESSION_LIFETIME`.

**"You have 2 terminal sessions open".** `TERMINAL_MAX_SESSIONS_PER_USER`.
Close tabs, or `php artisan terminal:sessions --kill=ID`.

**A deploy left old shells running.** `php artisan terminal:sessions
--kill-all`; schedule `terminal:cleanup`.

**PHP-FPM won't restart: address already in use.** Not this package (its
processes close inherited sockets); check for other daemons started from PHP.
