<?php

namespace App\Service;

use App\Entity\User;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Tells the holder of an account about changes someone else made to their login:
 * a password set by an administrator or client administrator, and a new e-mail
 * address (the notice goes to the old address, which no longer logs in). Without it
 * a colleague could move a login to an address it controls and the holder would only
 * notice when the own login fails.
 */
class AccountChangeNotifier
{
    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(ORDER_SENDER_EMAIL)%')]
        private readonly string $senderEmail,
    ) {
    }

    public function passwordSetBySomeoneElse(User $user): void
    {
        $this->send($user->getEmail(), 'The password of your Starlinger RECO account was changed', [
            sprintf('The password of your Starlinger RECO account %s was changed by an administrator.', $user->getEmail()),
            '',
            'If you did not ask for this, contact your administrator or Starlinger at once.',
        ]);
    }

    public function emailChanged(User $user, string $oldEmail): void
    {
        $this->send($oldEmail, 'The e-mail address of your Starlinger RECO account was changed', [
            sprintf('The e-mail address of your Starlinger RECO account was changed from %s to %s.', $oldEmail, self::mask((string) $user->getEmail())),
            'You can no longer log in with this address.',
            '',
            'If you did not ask for this, contact your administrator or Starlinger at once.',
        ]);
    }

    /** j***@example.com: enough to recognise the address, not enough to learn it. */
    public static function mask(string $email): string
    {
        $parts = explode('@', $email, 2);
        if (count($parts) !== 2 || $parts[0] === '') {
            return '***';
        }

        return mb_substr($parts[0], 0, 1) . '***@' . $parts[1];
    }

    /** @param list<string> $lines */
    private function send(?string $to, string $subject, array $lines): void
    {
        if ($to === null || $to === '') {
            return;
        }

        try {
            $this->mailer->send((new Email())
                ->from(new Address($this->senderEmail, 'Starlinger RECO'))
                ->to($to)
                ->subject($subject)
                ->text(implode("\n", $lines)));
        } catch (\Throwable $e) {
            // The change itself is done and audited; a lost notice must not undo it.
            $this->logger->error('Account change notice could not be sent', ['subject' => $subject, 'error' => $e->getMessage()]);
        }
    }
}
