<?php

declare(strict_types=1);

namespace Atannex\Terminal\Enums;

enum SessionStatus: string
{
    /** Its worker has been started and has not yet shown it is alive. */
    case Starting = 'starting';

    case Running = 'running';

    /** The shell ended by itself (exit, or the program finished). */
    case Exited = 'exited';

    /** Closed by someone (the user, an admin, terminal:sessions). */
    case Terminated = 'terminated';

    /** Closed for being idle too long or reaching its lifetime. */
    case Expired = 'expired';

    /** It could not start. */
    case Failed = 'failed';

    /** Its worker vanished without saying how it ended (killed by the host, a reboot). */
    case Lost = 'lost';

    public function active(): bool
    {
        return $this === self::Starting || $this === self::Running;
    }
}
