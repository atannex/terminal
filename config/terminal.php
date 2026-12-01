<?php

/*
|--------------------------------------------------------------------------
| atannex/terminal
|--------------------------------------------------------------------------
|
| A shell in the browser is a door into the server. Everything here is shut
| until you open it: the terminal is off until TERMINAL_ENABLED=true, and
| nobody may use it until you say who (authorization below). Read
| the Security section of the README before switching it on in production.
|
*/

return [

    'enabled' => (bool) env('TERMINAL_ENABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Where it lives
    |--------------------------------------------------------------------------
    */

    'path' => env('TERMINAL_PATH_PREFIX', 'terminal'),

    'domain' => env('TERMINAL_DOMAIN'),

    // Run before the terminal's own checks; "auth" sends guests to your login page.
    'middleware' => ['web', 'auth'],

    /*
    |--------------------------------------------------------------------------
    | Who may do what
    |--------------------------------------------------------------------------
    |
    | Nobody, until one of these says otherwise:
    |
    |  - Terminal::auth(fn ($user, $permission, $context) => ...) in a provider;
    |  - Gate abilities: "viewTerminal" for everything, or one per permission
    |    (terminal.view, terminal.open, terminal.write, terminal.resize,
    |    terminal.terminate) and per target (a target's "ability");
    |  - allow_users: account ids or emails, given every permission.
    |
    */

    'authorization' => [
        'allow_users' => array_values(array_filter(array_map('trim', explode(',', (string) env('TERMINAL_ALLOW_USERS', ''))))),
    ],

    'security' => [
        // The account's password again before the terminal opens, and after this many seconds without typing.
        'confirm_password' => (bool) env('TERMINAL_CONFIRM_PASSWORD', true),
        'password_timeout' => (int) env('TERMINAL_PASSWORD_TIMEOUT', 900),

        // Requests that change something must come from these origins (empty: the app's own URL and the request's host).
        'validate_origin' => (bool) env('TERMINAL_VALIDATE_ORIGIN', true),
        'allowed_origins' => array_values(array_filter(explode(',', (string) env('TERMINAL_ALLOWED_ORIGINS', '')))),

        // Only these addresses (exact IPs or CIDR ranges); empty means any.
        'allowed_ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('TERMINAL_ALLOWED_IPS', ''))))),

        // Requests per minute, per account.
        'rate_limits' => [
            'open' => 20,
            'input' => 1200,
            'read' => 1200,
            'command' => 60,
            'other' => 120,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Mode
    |--------------------------------------------------------------------------
    |
    | interactive: a live shell on a PTY per tab (vim, top, prompts, Ctrl+C).
    | command:     each command runs on its own and streams its output, for
    |              hosts that don't allow processes to outlive a request.
    | auto:        interactive where the host allows it, command otherwise.
    |
    */

    'mode' => env('TERMINAL_MODE', 'auto'),

    /*
    |--------------------------------------------------------------------------
    | Targets
    |--------------------------------------------------------------------------
    |
    | Where a session's shell runs. The browser only ever sends a target's
    | name; hosts, containers and keys stay here. Drivers: local, docker,
    | ssh, or your own (Terminal::extend()). A target's "ability" is an
    | extra Gate ability checked before a session opens on it.
    |
    */

    'default_target' => env('TERMINAL_TARGET', 'local'),

    'targets' => [

        'local' => [
            'driver' => 'local',
            'label' => 'This server',
            'shell' => env('TERMINAL_SHELL'),        // empty: bash, else sh
            'cwd' => env('TERMINAL_CWD'),            // empty: the project's root
        ],

        // 'app' => [
        //     'driver' => 'docker',
        //     'label' => 'App container',
        //     'container' => 'my-app-php',
        //     'shell' => '/bin/sh',
        //     'user' => null,                      // e.g. www-data
        //     'workdir' => '/var/www/html',
        //     'ability' => 'terminal.docker',
        // ],

        // 'production' => [
        //     'driver' => 'ssh',
        //     'label' => 'Production',
        //     'host' => 'app.example.com',
        //     'port' => 22,
        //     'username' => 'deploy',
        //     'identity_file' => storage_path('app/terminal/id_ed25519'),
        //     'known_hosts' => storage_path('app/terminal/known_hosts'),
        //     'ability' => 'terminal.production',
        // ],

    ],

    /*
    |--------------------------------------------------------------------------
    | The local shell's environment
    |--------------------------------------------------------------------------
    |
    | Under a web server PHP_BINARY is php-fpm or lsphp and PATH is bare; the
    | shell gets the command-line PHP and the folders an SSH login would have.
    | It does not inherit the app's own variables (from .env).
    |
    */

    'shell' => [
        'php' => env('TERMINAL_PHP'),                // e.g. /usr/bin/php; empty: found
        'path' => env('TERMINAL_PATH'),              // more folders, colon-separated
        'env' => [],                                 // extra variables
    ],

    /*
    |--------------------------------------------------------------------------
    | Sessions
    |--------------------------------------------------------------------------
    */

    'sessions' => [
        // database (the package's migrations), file (no database), or auto (database once migrated).
        'store' => env('TERMINAL_SESSION_STORE', 'auto'),
        'connection' => env('TERMINAL_DB_CONNECTION'),
        'table' => 'terminal_sessions',

        // Where running sessions keep their pipes and output. Empty: storage/terminal.
        'storage' => env('TERMINAL_STORAGE'),

        'max_per_user' => (int) env('TERMINAL_MAX_SESSIONS_PER_USER', 2),
        'max_total' => (int) env('TERMINAL_MAX_SESSIONS', 10),

        // Seconds with nobody watching before a session closes.
        'idle_timeout' => (int) env('TERMINAL_IDLE_TIMEOUT', 900),

        // Seconds a session may live at all.
        'lifetime' => (int) env('TERMINAL_SESSION_LIFETIME', 28800),

        // Ended sessions are forgotten after this many days.
        'retention_days' => (int) env('TERMINAL_SESSION_RETENTION', 7),
    ],

    /*
    |--------------------------------------------------------------------------
    | Processes
    |--------------------------------------------------------------------------
    */

    'process' => [
        // Bytes of output a session keeps for reconnecting; older output is dropped.
        'max_output_size' => (int) env('TERMINAL_MAX_OUTPUT', 1048576),

        // Command mode: seconds a command may run.
        'command_timeout' => (int) env('TERMINAL_COMMAND_TIMEOUT', 300),

        // Limits for the shell and everything it starts (local driver, live sessions), where the OS supports them.
        'limits' => [
            'memory_mb' => env('TERMINAL_LIMIT_MEMORY'),
            'cpu_seconds' => env('TERMINAL_LIMIT_CPU'),
            'processes' => env('TERMINAL_LIMIT_PROCESSES'),
            'file_size_mb' => env('TERMINAL_LIMIT_FILE_SIZE'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Transport
    |--------------------------------------------------------------------------
    |
    | How output reaches the browser (typing always goes up as ordered HTTP
    | requests):
    |
    | websocket: pushed through Laravel Reverb (or any Pusher-protocol server)
    |            the moment it is produced; HTTP fills any gap.
    | stream:    server-sent events on a response held open, then reopened.
    | poll:      short requests.
    | auto:      websocket when configured below, else stream, falling back
    |            to poll where the server buffers responses.
    |
    */

    'transport' => [
        'driver' => env('TERMINAL_TRANSPORT', 'auto'),

        'stream_seconds' => (int) env('TERMINAL_STREAM_SECONDS', 20),

        'websocket' => [
            // A connection from config/broadcasting.php to borrow credentials from.
            'connection' => env('TERMINAL_BROADCAST_CONNECTION', 'reverb'),

            // Or set them here (these win).
            'app_id' => env('TERMINAL_WS_APP_ID'),
            'key' => env('TERMINAL_WS_KEY'),
            'secret' => env('TERMINAL_WS_SECRET'),

            // Where the server publishes (the worker calls its HTTP API).
            'host' => env('TERMINAL_WS_HOST'),
            'port' => env('TERMINAL_WS_PORT'),
            'scheme' => env('TERMINAL_WS_SCHEME'),

            // Where browsers connect, if different (behind a proxy).
            'client_host' => env('TERMINAL_WS_CLIENT_HOST'),
            'client_port' => env('TERMINAL_WS_CLIENT_PORT'),
            'client_scheme' => env('TERMINAL_WS_CLIENT_SCHEME'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Audit
    |--------------------------------------------------------------------------
    |
    | Who opened, closed and was refused sessions goes to the log channel and,
    | once migrated, the terminal_audit_logs table.
    |
    | "commands" also records each line typed into a session. Off by default:
    | typed lines can hold passwords and secrets. A best guess in live
    | sessions, since a PTY can't tell typing from what programs echo.
    |
    */

    'audit' => [
        'enabled' => (bool) env('TERMINAL_AUDIT', true),
        'channel' => env('TERMINAL_AUDIT_CHANNEL'),
        'database' => (bool) env('TERMINAL_AUDIT_DATABASE', true),
        'table' => 'terminal_audit_logs',
        'commands' => (bool) env('TERMINAL_AUDIT_COMMANDS', false),
        'retention_days' => (int) env('TERMINAL_AUDIT_RETENTION', 90),
    ],

    /*
    |--------------------------------------------------------------------------
    | Interface
    |--------------------------------------------------------------------------
    */

    'frontend' => [
        // route: served by the package; published: from public/vendor/terminal (php artisan vendor:publish --tag=terminal-assets).
        'assets' => env('TERMINAL_ASSETS', 'route'),

        // Buttons that put a command on the prompt; Enter runs it, never the click.
        'shortcuts' => [
            'php artisan about',
            'php artisan optimize:clear',
            'php artisan migrate:status',
            'git status',
        ],

        'theme' => [
            'font_family' => 'ui-monospace, "SFMono-Regular", "JetBrains Mono", "Cascadia Code", Menlo, Consolas, monospace',
            'font_size' => 13,
            'line_height' => 1.25,
            'background' => '#0b0d12',
            'foreground' => '#e6e8ee',
            'cursor' => '#7aa2ff',
            'selection' => '#3355aa66',
        ],
    ],

];
