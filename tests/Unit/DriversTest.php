<?php

declare(strict_types=1);

namespace Atannex\Terminal\Tests\Unit;

use Atannex\Terminal\Drivers\DockerDriver;
use Atannex\Terminal\Drivers\LocalDriver;
use Atannex\Terminal\Drivers\SshDriver;
use Atannex\Terminal\Exceptions\TerminalDriverException;
use Atannex\Terminal\Support\Environment;
use Atannex\Terminal\Targets\Target;
use Atannex\Terminal\Targets\TargetRegistry;
use Atannex\Terminal\Tests\TestCase;

class DriversTest extends TestCase
{
    private function environment(): Environment
    {
        return new Environment([]);
    }

    public function test_the_local_driver_starts_the_shell_with_its_startup_file(): void
    {
        $driver = new LocalDriver($this->environment());
        $target = Target::fromConfig('local', ['driver' => 'local', 'shell' => 'bash']);

        $argv = $driver->interactive($target, ['rc' => '/x/rc', 'cwd' => '/tmp']);
        $this->assertSame('bash', basename($argv[0]));
        $this->assertSame(['--rcfile', '/x/rc', '-i'], array_slice($argv, 1));
        $this->assertNull($driver->problem($target));
        $this->assertSame('The shell [no-such-shell] was not found.', $driver->problem(Target::fromConfig('x', ['shell' => 'no-such-shell'])));
    }

    public function test_the_docker_driver_builds_an_exec_from_config_only(): void
    {
        $driver = new DockerDriver($this->environment());
        if ($this->environment()->find('docker') === null) {
            $this->markTestSkipped('docker is not installed.');
        }
        $target = Target::fromConfig('app', ['driver' => 'docker', 'container' => 'my-app', 'shell' => '/bin/bash', 'user' => 'www-data', 'workdir' => '/var/www']);

        $argv = $driver->interactive($target, ['rc' => '', 'cwd' => '']);
        $this->assertSame(['exec', '--interactive', '--tty', '--user', 'www-data', '--workdir', '/var/www'], array_slice($argv, 1, 7));
        $this->assertSame(['my-app', '/bin/bash', '-l'], array_slice($argv, -3));

        $this->assertSame(['my-app', '/bin/sh', '-c', 'echo hi'], array_slice($driver->command($target, 'echo hi', '/srv'), -4));
        $this->assertContains('/srv', $driver->command($target, 'echo hi', '/srv'));
    }

    public function test_container_names_cannot_be_options(): void
    {
        $this->expectException(TerminalDriverException::class);

        (new DockerDriver($this->environment()))->interactive(Target::fromConfig('x', ['container' => '--privileged']), ['rc' => '', 'cwd' => '']);
    }

    public function test_the_ssh_driver_requires_a_known_host_key(): void
    {
        if ($this->environment()->find('ssh') === null) {
            $this->markTestSkipped('ssh is not installed.');
        }

        $driver = new SshDriver($this->environment());
        $knownHosts = tempnam(sys_get_temp_dir(), 'known');
        $target = Target::fromConfig('prod', ['driver' => 'ssh', 'host' => 'app.example.com', 'port' => 2222, 'username' => 'deploy', 'known_hosts' => $knownHosts]);

        $argv = $driver->interactive($target, ['rc' => '', 'cwd' => '']);
        $this->assertSame('-tt', $argv[1]);
        $this->assertContains('StrictHostKeyChecking=yes', $argv);
        $this->assertContains('BatchMode=yes', $argv);
        $this->assertContains('ForwardAgent=no', $argv);
        $this->assertContains('UserKnownHostsFile='.$knownHosts, $argv);
        $this->assertSame(['--', 'app.example.com'], array_slice($argv, -2));
        $this->assertNull($driver->problem($target));

        $remote = $driver->command($target, "echo 'hi'", '/srv/app');
        $this->assertSame("cd '/srv/app' 2>/dev/null; exec sh -c 'echo '\\''hi'\\'''", end($remote));

        $this->assertStringContainsString('known_hosts', (string) $driver->problem(Target::fromConfig('p', ['host' => 'a.example', 'username' => 'u'])));
        $this->assertStringContainsString('valid host', (string) $driver->problem(Target::fromConfig('p', ['host' => '-oProxyCommand=x', 'username' => 'u', 'known_hosts' => $knownHosts])));
        $this->assertStringContainsString('valid username', (string) $driver->problem(Target::fromConfig('p', ['host' => 'a.example', 'username' => '-x', 'known_hosts' => $knownHosts])));
        @unlink($knownHosts);
    }

    public function test_targets_are_looked_up_by_safe_names_only(): void
    {
        $registry = new TargetRegistry(['local' => ['driver' => 'local'], 'app' => ['driver' => 'docker']], 'local');

        $this->assertSame('local', $registry->get()->name);
        $this->assertSame('docker', $registry->get('app')->driver);
        $this->assertCount(2, $registry->all());
        $this->assertThrows(fn () => $registry->get('nope'), TerminalDriverException::class);
        $this->assertThrows(fn () => $registry->get('../local'), TerminalDriverException::class);
    }
}
