<?php

namespace App\MessageHandler;

use App\Entity\UserInvitation;
use App\Message\UserInvitedMessage;
use App\Repository\UserInvitationRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Twig\Environment;

#[AsMessageHandler]
class UserInvitedMessageHandler
{
    public function __construct(
        private readonly UserInvitationRepository $userInvitationRepository,
        private readonly MailerInterface $mailer,
        private readonly LoggerInterface $logger,
        private readonly Environment $twig,
        private readonly string $clientAppUrl,
        private readonly string $senderEmail = 'noreply@example.com',
        private readonly string $senderName = 'Starlinger RECO'
    ) {
    }

    public function __invoke(UserInvitedMessage $message): void
    {
        $invitationId = $message->getInvitationId();

        $this->logger->info('Handling UserInvitedMessage', [
            'invitation_id' => $invitationId        ]);

        try {
            $invitation = $this->userInvitationRepository->find($invitationId);

            if (!$invitation) {
                $this->logger->error('User invitation not found in database', [
                    'invitation_id' => $invitationId
                ]);
                return;
            }

            // Only send email for pending invitations
            if (!$invitation->isPending()) {
                $this->logger->info('Skipping email for non-pending invitation', [
                    'invitation_id' => $invitationId,
                    'status' => $invitation->getStatus()
                ]);
                return;
            }

            $this->logger->info('Found invitation', [
                'email' => $invitation->getEmail(),
                'status' => $invitation->getStatus(),
                'expires_at' => $invitation->getExpiresAt()?->format('Y-m-d H:i:s')
            ]);

            $token = $message->getRegistrationToken();
            if ($token === null || UserInvitation::hashToken($token) !== $invitation->getToken()) {
                // A message queued before tokens were hashed, or one that does not match:
                // without the token there is no link to send.
                $this->logger->error('Invitation message without a usable token; revoke and invite again', [
                    'invitation_id' => $invitationId,
                ]);
                return;
            }

            $this->sendInvitationEmail($invitation, $token);

        } catch (\Exception $e) {
            $this->logger->error('Error in UserInvitedMessageHandler', [
                'exception' => get_class($e),
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
        }
    }

    private function sendInvitationEmail(UserInvitation $invitation, string $token): void
    {
        try {
            $registrationUrl = sprintf(
                '%s/register?token=%s',
                rtrim($this->clientAppUrl, '/'),
                $token
            );

            $now = new \DateTime();
            $expiresAt = $invitation->getExpiresAt();
            $expirationDays = $now->diff($expiresAt)->days;

            $templateParams = [
                'invitation' => $invitation,
                'registrationUrl' => $registrationUrl,
                'expirationDays' => $expirationDays,
            ];

            $htmlContent = $this->twig->render('emails/user/invitation.html.twig', $templateParams);

            $email = (new Email())
                ->from(new Address($this->senderEmail, $this->senderName))
                ->to(new Address($invitation->getEmail(), $invitation->getFullName()))
                ->subject('You\'ve been invited to Starlinger RECO')
                ->html($htmlContent);

            // Never the link: its token creates the account.
            $this->logger->info('Sending invitation email', [
                'invitation_id' => $invitation->getId(),
                'to' => $invitation->getEmail(),
            ]);

            $this->mailer->send($email);

            $this->logger->info('Invitation email sent successfully', [
                'invitation_id' => $invitation->getId(),
                'email' => $invitation->getEmail()
            ]);
        } catch (\Exception $e) {
            $this->logger->error('Failed to send invitation email', [
                'invitation_id' => $invitation->getId(),
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
        }
    }
}
