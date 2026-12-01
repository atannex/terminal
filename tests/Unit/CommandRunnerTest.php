<?php

declare(strict_types=1);

namespace Atannex\Terminal\Tests\Unit;

use Atannex\Terminal\Processes\CommandRunner;
use Atannex\Terminal\Support\Environment;
use Atannex\Terminal\Tests\TestCase;

class CommandRunnerTest extends TestCase
{
    private function execute(string $script, int $timeout = 10, int $limit = 1048576, string &$output = ''): array
    {
        $environment = new Environment([]);

        return (new CommandRunner($environment))->run(['/bin/sh', '-c', $script], sys_get_temp_dir(), $environment->variables(), $timeout, $limit, function (string $chunk) use (&$output) {
            $output .= $chunk;
        });
    }

    public function test_a_program_that_never_stops_talking_is_cut_off_without_filling_memory(): void
    {
        $before = memory_get_usage();
        $output = '';

        $result = $this->execute('yes', 10, 100000, $output);

        $this->assertTrue($result['too_much']);
        $this->assertSame(CommandRunner::TOO_MUCH_OUTPUT, $result['code']);
        $this->assertSame(100000, strlen($output));
        $this->assertLessThan(5 * 1048576, memory_get_usage() - $before);
    }

    public function test_stopping_a_command_stops_everything_it_started(): void
    {
        $seconds = 600 + getmypid() % 1000;
        $result = $this->execute("sleep {$seconds} & sleep {$seconds} & echo started; wait", 1);

        $this->assertTrue($result['timed_out']);
        $this->assertSame(CommandRunner::TIMED_OUT, $result['code']);
        usleep(200000);
        // Anchored, so it can't match the shell running pgrep itself.
        $this->assertSame('', trim((string) shell_exec('pgrep -f '.escapeshellarg("^sleep {$seconds}\$"))), 'Nothing it started is left running.');
    }

    public function test_exit_codes_and_output_come_back(): void
    {
        $output = '';
        $result = $this->execute('echo out; echo err >&2; exit 4', 10, 1048576, $output);

        $this->assertSame(4, $result['code']);
        $this->assertSame("out\nerr\n", $output);
    }
}
