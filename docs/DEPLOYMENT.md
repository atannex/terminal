# Deployment

## Local development

```bash
TERMINAL_ENABLED=true php artisan serve
```

`php artisan serve` answers one request at a time unless told otherwise; the
package polls there by itself, or run `PHP_CLI_SERVER_WORKERS=4 php artisan
serve` for streaming. With Herd, Valet or Sail nothing special is needed.

## A Linux server (VPS, dedicated)

- Run PHP-FPM as an unprivileged user. Sessions run as that user.
- The command-line PHP should have `pcntl` and `posix` (most distributions:
  `php-cli` has them). Check with `php artisan terminal:diagnose`.
- Install `python3` for resizing by signal and resource limits.
- Make sure `storage/terminal` is writable by the FPM user.
- Nginx: streaming needs no special config (the responses send
  `X-Accel-Buffering: no`). Keep `fastcgi_read_timeout` above
  `TERMINAL_STREAM_SECONDS` (default 20 s; nginx's default 60 s is fine).
- Schedule `terminal:cleanup` hourly.
- Systemd units that restart PHP-FPM don't take sessions down with them
  (workers run in their own session), and sessions don't hold FPM's socket.
  To end them all on deploy: `php artisan terminal:sessions --kill-all`.
- Several app servers behind a load balancer: sessions live on the machine
  that started them. Route `/terminal` to one server, or put
  `TERMINAL_STORAGE` on shared storage and run the workers' machine as the
  terminal host.

## WebSockets with Reverb

```bash
php artisan install:broadcasting     # installs Reverb, writes REVERB_* to .env
php artisan reverb:start             # keep it running (Supervisor/systemd)
```

```dotenv
TERMINAL_TRANSPORT=websocket   # or auto
```

The worker publishes to Reverb's HTTP API at `REVERB_HOST:REVERB_PORT` (from
the `reverb` broadcasting connection, or `TERMINAL_WS_*`); browsers connect to
the same unless `TERMINAL_WS_CLIENT_HOST/PORT/SCHEME` say otherwise (e.g.
Reverb on `127.0.0.1:8080` behind an Nginx `wss://ws.example.com` proxy):

```dotenv
TERMINAL_WS_HOST=127.0.0.1
TERMINAL_WS_PORT=8080
TERMINAL_WS_SCHEME=http
TERMINAL_WS_CLIENT_HOST=ws.example.com
TERMINAL_WS_CLIENT_PORT=443
TERMINAL_WS_CLIENT_SCHEME=https
```

The package authorizes its own channels (`POST /terminal/sessions/{id}/channel`);
your `routes/channels.php` and Echo setup aren't involved. If Reverb is down,
terminals keep working over HTTP and switch back when it returns.
`terminal:diagnose` checks the credentials and that the server answers.

Any Pusher-protocol server works the same way (Soketi, Pusher itself; note
that a hosted service sees your terminal output).

## Docker

**Laravel in a container**: the `local` target is a shell in that container.
The image needs a shell, and `python3` (or util-linux) for live sessions:

```dockerfile
RUN apk add --no-cache bash python3        # Alpine
# RUN apt-get install -y python3 procps    # Debian
```

`pcntl` and `posix` in the image's PHP (`docker-php-ext-install pcntl posix`).
Keep the container's main process an init that reaps orphans (`tini`,
`--init`), since session workers detach.

**Reaching other containers**: the `docker` driver, with the Docker CLI in the
app's environment and access to the daemon (mounting `/var/run/docker.sock`
gives root on the host: only for trusted setups).

## Kubernetes

Each pod is its own machine: sessions live in the pod that started them, so
route `/terminal` with session affinity, or run a separate admin deployment
with one replica. To reach other pods, write a `kubectl exec` driver
([DRIVERS.md](DRIVERS.md)) with a service account limited to `pods/exec` in the
namespaces it needs.

## Shared hosting

What works depends on the host. Check, don't assume:

```bash
php artisan terminal:diagnose --spawn
```

- `proc_open` disabled: no terminal at all (diagnose says FAIL); the host's
  choice. Nothing to do but ask them or move.
- No `python3` and no util-linux `script`, or background processes killed:
  command mode, automatically. Commands run and stream; no vim, no prompts.
- `php` meaning the wrong PHP: set `TERMINAL_PHP` to the CLI binary (e.g.
  `/opt/alt/php83/usr/bin/php` on CloudLinux, `/usr/bin/php`).
- `composer`, `git` not found: `TERMINAL_PATH=/folder/with/them`.
- Output arriving in bursts (LiteSpeed/Apache buffering): the page switches to
  polling by itself; `TERMINAL_TRANSPORT=poll` to skip the attempt.
- Entry-process limits (often 20–30): each open tab holds one request while
  streaming; use `poll` if you hit the limit.

It never tries to get around a host's restrictions.

## Minimum requirements

| | Live sessions | Command mode |
|---|---|---|
| OS | Linux, macOS | Linux, macOS |
| PHP | 8.2, `proc_open` | 8.2, `proc_open` |
| PTY | `python3` or util-linux `script` | |
| Background processes | allowed | |
| Writable | `storage/terminal` | |
