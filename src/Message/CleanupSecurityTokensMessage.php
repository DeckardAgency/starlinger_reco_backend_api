<?php

namespace App\Message;

/**
 * Marker message dispatched daily by the scheduler to purge expired password-reset
 * tokens, finished invitations and expired refresh tokens.
 */
class CleanupSecurityTokensMessage
{
}
