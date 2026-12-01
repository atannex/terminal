# Configuration

`config/terminal.php` (publish it with `php artisan terminal:install`). Every
setting has an `.env` variable; the defaults are the safe ones.

## Switching on and routing

| Key | .env | Default | |
|---|---|---|---|
| `enabled` | `TERMINAL_ENABLED` | `false` | Off: every route is 404, the component renders nothing. |
| `path` | `TERMINAL_PATH_PREFIX` | `terminal` | Where the routes live. |
| `domain` | `TERMINAL_DOMAIN` | | Serve them on one domain only. |
| `middleware` | | `['web', 'auth']` | Run first. Use your admin guard here (`['web', 'auth:admin']`). |

## Authorization and security

| Key | .env | Default | |
|---|---|---|---|
| `authorization.allow_users` | `TERMINAL_ALLOW_USERS` | none | Ids or emails given every permission. |
| `security.confirm_password` | `TERMINAL_CONFIRM_PASSWORD` | `true` | Ask for the password first. |
| `security.password_timeout` | `TERMINAL_PASSWORD_TIMEOUT` | `900` | Seconds without typing before asking again. |
| `security.validate_origin` | `TERMINAL_VALIDATE_ORIGIN` | `true` | Changes must come from this app. |
| `security.allowed_origins` | `TERMINAL_ALLOWED_ORIGINS` | | More origins, comma-separated. |
| `security.allowed_ips` | `TERMINAL_ALLOWED_IPS` | any | IPs or CIDR ranges, comma-separated. |
| `security.rate_limits` | | open 20, input 1200, read 1200, command 60, other 120 | Requests per minute per account. |

## Mode

| Key | .env | Default | |
|---|---|---|---|
| `mode` | `TERMINAL_MODE` | `auto` | `interactive`, `command`, or `auto` (interactive where the host allows it). |

## Targets

```php
'default_target' => env('TERMINAL_TARGET', 'local'),

'targets' => [
    'local' => ['driver' => 'local', 'label' => 'This server', 'shell' => null, 'cwd' => null],
    'app' => ['driver' => 'docker', 'container' => 'my-app', 'shell' => '/bin/sh', 'user' => 'www-data', 'workdir' => '/var/www/html', 'ability' => 'terminal.docker'],
    'production' => ['driver' => 'ssh', 'host' => 'app.example.com', 'port' => 22, 'username' => 'deploy',
                     'identity_file' => storage_path('app/terminal/id_ed25519'),
                     'known_hosts' => storage_path('app/terminal/known_hosts'), 'ability' => 'terminal.production'],
],
```

Every target takes `driver`, `label` and `ability`; the rest is per driver, see
[DRIVERS.md](DRIVERS.md). Names may use letters, digits, `_ . -`.

## The local shell

| Key | .env | Default | |
|---|---|---|---|
| `shell.php` | `TERMINAL_PHP` | found | The command-line PHP (`php` in the shell, and the worker). |
| `shell.path` | `TERMINAL_PATH` | | Folders to look in first, colon-separated. |
| `shell.env` | | `[]` | Extra variables for every shell. |
| `targets.local.shell` | `TERMINAL_SHELL` | bash, else sh | |
| `targets.local.cwd` | `TERMINAL_CWD` | project root | |

## Sessions

| Key | .env | Default | |
|---|---|---|---|
| `sessions.store` | `TERMINAL_SESSION_STORE` | `auto` | `database`, `file`, or `auto`. Bind `Contracts\SessionRepository` for your own. |
| `sessions.connection` | `TERMINAL_DB_CONNECTION` | default | Database connection for both tables. |
| `sessions.storage` | `TERMINAL_STORAGE` | `storage/terminal` | Running sessions' folders. |
| `sessions.max_per_user` | `TERMINAL_MAX_SESSIONS_PER_USER` | `2` | |
| `sessions.max_total` | `TERMINAL_MAX_SESSIONS` | `10` | |
| `sessions.idle_timeout` | `TERMINAL_IDLE_TIMEOUT` | `900` | Seconds with nobody watching. |
| `sessions.lifetime` | `TERMINAL_SESSION_LIFETIME` | `28800` | Seconds a session may live at all. |
| `sessions.retention_days` | `TERMINAL_SESSION_RETENTION` | `7` | Ended sessions' records are forgotten after. |

## Processes

| Key | .env | Default | |
|---|---|---|---|
| `process.max_output_size` | `TERMINAL_MAX_OUTPUT` | `1048576` | Bytes kept per session; in command mode, the most a command may print. |
| `process.command_timeout` | `TERMINAL_COMMAND_TIMEOUT` | `300` | Command mode. |
| `process.limits.memory_mb` | `TERMINAL_LIMIT_MEMORY` | none | Address space per process (python3 backend). |
| `process.limits.cpu_seconds` | `TERMINAL_LIMIT_CPU` | none | |
| `process.limits.processes` | `TERMINAL_LIMIT_PROCESSES` | none | Counts all the server user's processes: be generous. |
| `process.limits.file_size_mb` | `TERMINAL_LIMIT_FILE_SIZE` | none | |

## Transport

| Key | .env | Default | |
|---|---|---|---|
| `transport.driver` | `TERMINAL_TRANSPORT` | `auto` | `websocket`, `stream`, `poll`, `auto`. |
| `transport.stream_seconds` | `TERMINAL_STREAM_SECONDS` | `20` | How long one streamed response is held open. |
| `transport.websocket.connection` | `TERMINAL_BROADCAST_CONNECTION` | `reverb` | A `config/broadcasting.php` connection to borrow credentials from. |
| `transport.websocket.app_id` / `key` / `secret` | `TERMINAL_WS_APP_ID` / `_KEY` / `_SECRET` | | Or set them directly. |
| `transport.websocket.host` / `port` / `scheme` | `TERMINAL_WS_HOST` / `_PORT` / `_SCHEME` | | Where the server publishes (the worker calls the HTTP API). |
| `transport.websocket.client_host` / `client_port` / `client_scheme` | `TERMINAL_WS_CLIENT_*` | same | Where browsers connect, if different (behind a proxy). |

## Audit

| Key | .env | Default | |
|---|---|---|---|
| `audit.enabled` | `TERMINAL_AUDIT` | `true` | |
| `audit.channel` | `TERMINAL_AUDIT_CHANNEL` | default | Log channel. |
| `audit.database` | `TERMINAL_AUDIT_DATABASE` | `true` | Also `terminal_audit_logs`, once migrated. |
| `audit.commands` | `TERMINAL_AUDIT_COMMANDS` | `false` | Record typed lines. Can capture secrets. |
| `audit.retention_days` | `TERMINAL_AUDIT_RETENTION` | `90` | |

## Interface

| Key | .env | Default | |
|---|---|---|---|
| `frontend.assets` | `TERMINAL_ASSETS` | `route` | `route` (served by the package) or `published` (`public/vendor/terminal`). |
| `frontend.shortcuts` | | a few read-only commands | Buttons that put a command on the prompt; Enter runs it. |
| `frontend.theme` | | dark | Font, size, line height, colours of the screen. |
