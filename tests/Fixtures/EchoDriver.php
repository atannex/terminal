<?php

declare(strict_types=1);

namespace Atannex\Terminal\Tests\Fixtures;

use Atannex\Terminal\Contracts\Driver;
use Atannex\Terminal\Targets\Target;

/** A custom driver, as an app would add one with Terminal::extend(). */
class EchoDriver implements Driver
{
    public function problem(Target $target): ?string
    {
        return $target->get('broken') ? 'This one is broken.' : null;
    }

    public function interactive(Target $target, array $session): array
    {
        return ['/bin/sh', '-c', 'echo custom-driver-'.$target->get('greeting', 'hi').'; exec /bin/sh -i'];
    }

    public function command(Target $target, string $script, string $cwd): array
    {
        return ['/bin/sh', '-c', $script];
    }

    public function workingDirectory(Target $target): string
    {
        return sys_get_temp_dir();
    }

    public function localFilesystem(): bool
    {
        return true;
    }
}
