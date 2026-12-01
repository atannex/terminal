<?php

declare(strict_types=1);

namespace Atannex\Terminal\Exceptions;

/** A session that can't be started, found or used. */
class TerminalSessionException extends TerminalException
{
    public function __construct(string $message, private readonly int $httpStatus = 409)
    {
        parent::__construct($message);
    }

    public static function notFound(): self
    {
        return new self(__('There is no such terminal session.'), 404);
    }

    public static function ended(): self
    {
        return new self(__('This terminal session has ended.'), 410);
    }

    public static function limit(string $message): self
    {
        return new self($message, 429);
    }

    public function status(): int
    {
        return $this->httpStatus;
    }
}
