# Drivers

A driver turns a target (an entry of `config('terminal.targets')`) into the
program a session runs. It never runs anything itself: it returns argument
lists, which the session worker runs on a PTY (live) or `CommandRunner` runs
once (command mode).

## local

A shell on the machine running Laravel (Linux, macOS).

| Option | Default | |
|---|---|---|
| `shell` | bash, zsh, then sh | Name or path. |
| `cwd` | project root | Start folder. |

## docker

A shell in a running container, through `docker exec`.

```php
'app' => [
    'driver' => 'docker',
    'label' => 'App container',
    'container' => 'my-app-php',     // name or id
    'shell' => '/bin/sh',            // /bin/bash adds -l
    'user' => 'www-data',            // optional
    'workdir' => '/var/www/html',    // optional
    'command_shell' => '/bin/sh',    // command mode; default /bin/sh
    'ability' => 'terminal.docker',  // recommended
],
```

Needs the `docker` CLI and access to the daemon for the web server's user
(Docker access is root-equivalent on most hosts: decide that deliberately).
`terminal:diagnose` checks the container is running. Tested end-to-end against
a real container (Alpine), live and command mode.

**Laravel itself running in Docker?** Then the `local` driver is a shell in
*that* container, which is usually what you want. The `docker` driver is for
reaching other containers from the app's host.

## ssh

A shell on another machine.

```php
'production' => [
    'driver' => 'ssh',
    'host' => 'app.example.com',
    'port' => 22,
    'username' => 'deploy',
    'identity_file' => storage_path('app/terminal/id_ed25519'), // 0600, outside public/
    'known_hosts' => storage_path('app/terminal/known_hosts'),  // required
    'cwd' => '/var/www/app',          // command mode start folder
    'timeout' => 10,                  // connect timeout
    'ability' => 'terminal.production',
],
```

Fill `known_hosts` once: `ssh-keyscan -p 22 app.example.com > storage/app/terminal/known_hosts`
(then check the fingerprint against the server's). Connections use
`StrictHostKeyChecking=yes`, `BatchMode=yes`, `IdentitiesOnly`, no agent or
port forwarding, keep-alives; nothing comes from the browser. A host or user
that could be read as an option is refused.

The argument lists and checks are covered by tests; an end-to-end session over
SSH was not part of the test run (no SSH server was available).

## Your own

Implement `Atannex\Terminal\Contracts\Driver` and register it:

```php
use Atannex\Terminal\Contracts\Driver;
use Atannex\Terminal\Targets\Target;

class KubernetesDriver implements Driver
{
    public function problem(Target $target): ?string
    {
        return trim((string) shell_exec('command -v kubectl')) === '' ? 'kubectl is not installed.' : null;
    }

    public function interactive(Target $target, array $session): array
    {
        return ['kubectl', '--namespace', $target->get('namespace', 'default'), 'exec', '-it', $target->get('pod'), '--', $target->get('shell', '/bin/sh')];
    }

    public function command(Target $target, string $script, string $cwd): array
    {
        return ['kubectl', '--namespace', $target->get('namespace', 'default'), 'exec', '-i', $target->get('pod'), '--', 'sh', '-c', 'cd '.escapeshellarg($cwd).'; '.$script];
    }

    public function workingDirectory(Target $target): string
    {
        return $target->get('workdir', '/');
    }

    public function localFilesystem(): bool
    {
        return false;
    }
}

// a service provider's boot()
Terminal::extend('kubernetes', fn ($app) => new KubernetesDriver);
```

```php
'targets' => ['pod' => ['driver' => 'kubernetes', 'pod' => 'web-0', 'namespace' => 'prod', 'ability' => 'terminal.k8s']],
```

Rules for drivers:

- Return argument lists; never build a shell line from target values.
- Validate every target value that ends up as an argument (a value starting
  with `-` can be read as an option).
- `problem()` should be quick (it runs before every session) and explain what
  to fix.
- `interactive()` gets the program a PTY; programs that need one (`kubectl exec
  -it`, `docker exec -t`, `ssh -tt`) work as on a desktop terminal.
