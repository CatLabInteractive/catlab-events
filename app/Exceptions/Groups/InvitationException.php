<?php

namespace App\Exceptions\Groups;

use App\Exceptions\Exception;

/**
 * A team invitation was refused or could not be sent. The reason tells the
 * caller (API controller, thanks page) which message to show.
 */
class InvitationException extends Exception
{
    const LIMIT = 'limit';
    const DUPLICATE = 'duplicate';
    const RATE_LIMITED = 'rate_limited';
    const MAIL_FAILED = 'mail_failed';

    /**
     * @var string One of the reason constants.
     */
    public string $reason;

    /**
     * @param string $reason
     * @param \Throwable|null $previous
     * @return InvitationException
     */
    public static function make(string $reason, ?\Throwable $previous = null): InvitationException
    {
        $exception = new self($reason, 0, $previous);
        $exception->reason = $reason;
        return $exception;
    }
}
