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

    /**
     * The Dutch sentence for the person who tried to invite. One place, so
     * the API and the thanks page say the same thing.
     * @return string
     */
    public function userMessage(): string
    {
        switch ($this->reason) {
            case self::RATE_LIMITED:
                return 'Je hebt in korte tijd te veel uitnodigingen verstuurd. Probeer het over een uur opnieuw.';

            case self::LIMIT:
                return 'Er staan al ' . \App\Services\TeamInvitations::MAX_OPEN . ' uitnodigingen open voor dit team. Wacht tot iemand reageert of trek een uitnodiging in.';

            case self::DUPLICATE:
                return 'Dit e-mailadres is al uitgenodigd of is al lid van dit team.';

            default:
                return 'De uitnodiging kon niet verstuurd worden. Probeer het later opnieuw.';
        }
    }

    /**
     * @return int The HTTP status the API answers with.
     */
    public function httpStatus(): int
    {
        switch ($this->reason) {
            case self::RATE_LIMITED:
                return 429;

            case self::LIMIT:
            case self::DUPLICATE:
                return 422;

            default:
                return 503;
        }
    }
}
