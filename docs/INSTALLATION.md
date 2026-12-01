# Installation

## Install

```bash
composer require atannex/terminal
php artisan terminal:install
php artisan migrate
```

`terminal:install` publishes `config/terminal.php` (`--migrations` copies the
migrations into your app instead of running them from the package; `--assets`
publishes the scripts and styles to `public/vendor/terminal`), explains the
next steps, and runs `terminal:diagnose`.

The migration adds `terminal_sessions` and `terminal_audit_logs`. Without it the
package keeps sessions in files (`TERMINAL_SESSION_STORE=auto` picks the
database once the tables exist) and the audit trail in the log only.

## Decide who may use it

Nobody may until you say. In `AppServiceProvider::boot()`:

```php
use Atannex\Terminal\Terminal;

Terminal::auth(fn ($user) => $user?->hasRole('super-admin'));
```

or with Gates (see [SECURITY.md](SECURITY.md) for the order):

```php
Gate::define('viewTerminal', fn ($user) => in_array($user->email, config('terminal.admins')));
Gate::define('terminal.production', fn ($user) => $user->email === 'lead@example.com');
```

or, for a quick start, `TERMINAL_ALLOW_USERS=you@example.com`.

## Switch it on

```dotenv
TERMINAL_ENABLED=true
TERMINAL_ALLOWED_IPS=203.0.113.0/24   # recommended in production
```

Open `https://your-app/terminal`, or put `<x-terminal />` in a page of your own.

## WebSockets (optional)

With Laravel Reverb installed and running (`php artisan install:broadcasting`,
`php artisan reverb:start`), output is pushed over WebSockets: set
`TERMINAL_TRANSPORT=websocket` (or leave `auto`, which uses it when a `reverb`
broadcasting connection is configured). The package authorizes its own
channels; it doesn't need your `routes/channels.php`. See
[DEPLOYMENT.md](DEPLOYMENT.md#websockets-with-reverb).

## Schedule the cleanup

```php
// routes/console.php
Schedule::command('terminal:cleanup')->hourly();
```

## Upgrading

```bash
composer update atannex/terminal
php artisan migrate
php artisan terminal:diagnose
```

Running sessions keep their worker until they end; new ones use the new code.
If you published the assets (`TERMINAL_ASSETS=published`), publish them again:
`php artisan vendor:publish --tag=terminal-assets --force`.

## Removing

Nothing is deleted for you. To remove the package:

1. Close the sessions: `php artisan terminal:sessions --kill-all`
2. Remove your `Terminal::auth()` / Gate definitions and any `<x-terminal />`.
3. `composer remove atannex/terminal`
4. If you want the data gone too (it is yours to keep):
   - the tables: a migration dropping `terminal_audit_logs` and
     `terminal_sessions` (or `php artisan migrate:rollback` if the package's
     migration was the last batch, before removing the package);
   - `storage/terminal/`;
   - `config/terminal.php`, `public/vendor/terminal`, `resources/views/vendor/terminal`
     if you published them;
   - the `TERMINAL_*` lines in `.env`.
