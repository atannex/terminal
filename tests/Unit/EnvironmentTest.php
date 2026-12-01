<?php

declare(strict_types=1);

namespace Atannex\Terminal\Tests\Unit;

use Atannex\Terminal\Support\Environment;
use Atannex\Terminal\Tests\TestCase;

class EnvironmentTest extends TestCase
{
    public function test_the_path_has_extra_folders_first_and_no_duplicates_or_missing_ones(): void
    {
        $dirs = explode(':', (new Environment(['path' => '/tmp:/does/not/exist:/tmp/']))->path());

        $this->assertSame('/tmp', $dirs[0]);
        $this->assertNotContains('/does/not/exist', $dirs);
        $this->assertSame($dirs, array_values(array_unique($dirs)));
        $this->assertContains('/usr/bin', $dirs);
    }

    public function test_the_shell_does_not_inherit_the_apps_variables(): void
    {
        putenv('DB_PASSWORD_FOR_TEST=secret');

        try {
            $env = (new Environment(['env' => ['EXTRA' => 'yes']]))->variables(['MINE' => '1']);
        } finally {
            putenv('DB_PASSWORD_FOR_TEST');
        }

        $this->assertArrayNotHasKey('DB_PASSWORD_FOR_TEST', $env);
        $this->assertSame('xterm-256color', $env['TERM']);
        $this->assertSame('yes', $env['EXTRA']);
        $this->assertSame('1', $env['MINE']);
        $this->assertNotEmpty($env['HOME']);
    }

    public function test_the_cli_php_is_found_and_a_configured_one_wins(): void
    {
        $php = (new Environment([]))->php();
        $this->assertSame('cli', trim((string) shell_exec(escapeshellarg($php).' -r "echo PHP_SAPI;"')));

        $this->assertSame(PHP_BINARY, (new Environment(['php' => PHP_BINARY]))->php());
    }

    public function test_folders_and_shells_that_dont_exist_fall_back(): void
    {
        $environment = new Environment([]);

        $this->assertSame(base_path(), $environment->cwd('/does/not/exist'));
        $this->assertSame('/tmp', $environment->cwd('/tmp'));
        $this->assertNotSame('nope-shell', basename($environment->shell('nope-shell')));
    }
}
