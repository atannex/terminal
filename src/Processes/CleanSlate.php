<?php

declare(strict_types=1);

namespace Atannex\Terminal\Processes;

/**
 * Starts a program with nothing but stdin, stdout and stderr open.
 *
 * A process started from a web request inherits that request's open file
 * descriptors: the web server's listening socket among them (PHP doesn't
 * mark it close-on-exec). A session that outlives the request would keep
 * the server's port held, and a restarted php-fpm or `artisan serve` could
 * not bind it again. So programs are started through a fixed /bin/sh line
 * that closes every descriptor above 2, then runs the program from its own
 * arguments ("$@"): nothing is pasted into the line.
 */
final class CleanSlate
{
    /** Closes fds 3 and up (listed from /dev/fd, which Linux and macOS both have), then runs "$@". */
    // No redirection around the loop: dash would keep stderr in a high descriptor meanwhile, which the loop would close.
    public const SCRIPT = 'for f in /dev/fd/*; do n=${f##*/}; case $n in 0|1|2|*[!0-9]*) ;; *) [ -e "/dev/fd/$n" ] && eval "exec $n>&-" ;; esac; done; exec "$@"';

    /**
     * @param  list<string>  $argv
     * @return list<string>
     */
    public static function wrap(array $argv): array
    {
        return ['/bin/sh', '-c', self::SCRIPT, 'terminal', ...$argv];
    }
}
