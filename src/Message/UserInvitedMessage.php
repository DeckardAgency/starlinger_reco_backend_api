<?php

namespace App\Message;

/**
 * Sends the invitation mail. It carries the token for the link because only the
 * token's hash is stored; the message is deleted from the queue once handled.
 */
class UserInvitedMessage
{
    public function __construct(
        private readonly int $invitationId,
        private readonly ?string $registrationToken = null,
    ) {
    }

    public function getInvitationId(): int
    {
        return $this->invitationId;
    }

    public function getRegistrationToken(): ?string
    {
        return $this->registrationToken;
    }
}
