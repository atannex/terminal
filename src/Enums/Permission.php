<?php

declare(strict_types=1);

namespace Atannex\Terminal\Enums;

/** What a user may do with the terminal; each is also a Gate ability (terminal.view, ...). */
enum Permission: string
{
    /** See the terminal page and one's own sessions. */
    case View = 'view';

    /** Open a session (or run a command in command mode). */
    case Open = 'open';

    /** Type into a session. */
    case Write = 'write';

    /** Resize a session's screen. */
    case Resize = 'resize';

    /** Close a session. */
    case Terminate = 'terminate';

    public function ability(): string
    {
        return 'terminal.'.$this->value;
    }
}
