<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\SupportTicket;
use App\Entity\User;

/**
 * Tenant isolation of support tickets and their attachments: tickets are shared
 * inside a company and invisible to every other company, by collection, by id,
 * through the user filter and through the attachment's media record.
 */
final class IsolationSupportTicketsApiTest extends IsolationTestCase
{
    private SupportTicket $ticketA;
    private SupportTicket $ticketB;

    protected static function prefix(): string
    {
        return 'iso-sup';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->ticketA = $this->makeTicket($this->userA);
        $this->ticketB = $this->makeTicket($this->userB, true);
        $this->em->flush();
    }

    public function testTicketCollectionShowsOnlyTheOwnCompany(): void
    {
        foreach ($this->companyAUsers() as $label => $user) {
            $list = $this->get('/api/v1/support_tickets', $user);
            self::assertSame(200, $list['status'], $label);
            self::assertSame([(string) $this->ticketA->getId()], $this->ids($list), $label);
            self::assertStringNotContainsString('attachment-' . $this->key, $list['raw'], $label);
            self::assertStringNotContainsString($this->userB->getEmail(), $list['raw'], $label);
        }

        // Control: the admin sees B's ticket with its attachment.
        $admin = $this->get('/api/v1/support_tickets?user=' . $this->userB->getId(), $this->admin);
        self::assertSame([(string) $this->ticketB->getId()], $this->ids($admin));
        self::assertStringContainsString('attachment-' . $this->key, $admin['raw']);
    }

    public function testUserFilterCannotReachAnotherCompany(): void
    {
        $filters = [
            'user=' . $this->userB->getId(),
            'user=' . urlencode($this->iri('users', $this->userB)),
            'user[]=' . $this->userB->getId() . '&user[]=' . $this->userA->getId(),
            'status=open',
        ];

        foreach ($filters as $filter) {
            foreach ($this->companyAUsers() as $label => $user) {
                $list = $this->get('/api/v1/support_tickets?' . $filter, $user);
                self::assertSame(200, $list['status'], "$filter as $label");
                self::assertNotContains((string) $this->ticketB->getId(), $this->ids($list), "$filter as $label");
            }
        }

        // Control: the filter itself works on the own company's tickets.
        $own = $this->get('/api/v1/support_tickets?user=' . $this->userA->getId(), $this->adminA);
        self::assertSame([(string) $this->ticketA->getId()], $this->ids($own));
    }

    public function testTicketOfAnotherCompanyCannotBeReadOrChanged(): void
    {
        $url = $this->iri('support_tickets', $this->ticketB);

        foreach ($this->companyAUsers() as $label => $user) {
            $read = $this->get($url, $user);
            self::assertSame(404, $read['status'], $label);
            self::assertStringNotContainsString('attachment-' . $this->key, $read['raw'], $label);
            self::assertSame(200, $this->get($this->iri('support_tickets', $this->ticketA), $user)['status'], $label . ' control');

            $patch = $this->request('PATCH', $url, $user, ['status' => 'closed']);
            self::assertContains($patch['status'], [403, 404], $label);
        }
        self::assertSame('open', $this->dbValue('SELECT status FROM support_ticket WHERE id = :id', ['id' => $this->ticketB->getId()]));

        // Control: the same change is accepted on a ticket of the own company.
        $own = $this->request('PATCH', $this->iri('support_tickets', $this->ticketA), $this->adminA, ['status' => 'closed']);
        self::assertSame(200, $own['status'], json_encode($own['body']));
        self::assertSame('closed', $this->dbValue('SELECT status FROM support_ticket WHERE id = :id', ['id' => $this->ticketA->getId()]));
    }

    public function testAttachmentRecordIsNotReachableThroughTheMediaApi(): void
    {
        $mediaId = (int) $this->dbValue('SELECT attachment_id FROM support_ticket WHERE id = :id', ['id' => $this->ticketB->getId()]);
        self::assertGreaterThan(0, $mediaId);

        foreach ($this->companyAUsers() as $label => $user) {
            $item = $this->get('/api/v1/media_items/' . $mediaId, $user);
            self::assertSame(403, $item['status'], $label);
            self::assertStringNotContainsString('attachment-' . $this->key, $item['raw'], $label);

            self::assertSame(403, $this->get('/api/v1/media_items', $user)['status'], $label);
            self::assertSame(403, $this->request('PATCH', '/api/v1/media_items/' . $mediaId, $user, ['filename' => 'x.pdf'])['status'], $label);
            self::assertSame(403, $this->request('DELETE', '/api/v1/media_items/' . $mediaId, $user)['status'], $label);
        }
        self::assertSame(1, (int) $this->dbValue('SELECT COUNT(*) FROM media_item WHERE id = :id', ['id' => $mediaId]));

        self::assertSame(200, $this->get('/api/v1/media_items/' . $mediaId, $this->admin)['status'], 'control');
    }

    public function testAnAttachmentIsDownloadedOnlyByThoseWhoMayReadTheTicket(): void
    {
        $ticket = $this->makeTicket($this->userA, true);
        $this->em->flush();
        $url = '/api/v1/support_tickets/' . $ticket->getId() . '/attachment';

        $read = $this->get('/api/v1/support_tickets/' . $ticket->getId(), $this->adminA);
        self::assertSame($url, $read['body']['attachmentUrl'] ?? null, 'the ticket names the download, not a public file');

        foreach (['author' => $this->userA, 'colleague' => $this->adminA, 'Starlinger admin' => $this->admin] as $label => $user) {
            $download = $this->request('GET', $url, $user);
            self::assertSame(200, $download['status'], $label);
            self::assertStringStartsWith('%PDF', $download['raw'], $label);
            $headers = $this->client->getResponse()->headers;
            self::assertStringContainsString('no-store', (string) $headers->get('Cache-Control'), $label);
            self::assertStringContainsString('attachment', (string) $headers->get('Content-Disposition'), $label);
        }

        foreach (['other company' => $this->userB, 'other company admin' => $this->adminB] as $label => $user) {
            self::assertSame(404, $this->request('GET', $url, $user)['status'], $label);
        }
        self::assertSame(401, $this->request('GET', $url, null)['status']);

        // The file is not under the web root.
        $stored = (string) $this->dbValue('SELECT m.file_path FROM media_item m JOIN support_ticket t ON t.attachment_id = m.id WHERE t.id = :id', ['id' => $ticket->getId()]);
        self::assertStringStartsWith('storage:ticket-attachments/', $stored);
    }

    public function testNewTicketAlwaysBelongsToItsAuthor(): void
    {
        // A "user" field in the form must not attribute the ticket to someone else.
        $this->em->clear();
        $this->client->request('POST', '/api/v1/support_tickets', [
            'subject' => 'Spoofed ' . $this->key,
            'message' => 'This ticket tries to name another owner.',
            'urgency' => 'low',
            'user' => $this->iri('users', $this->userB),
        ], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . self::getContainer()
                ->get(\Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface::class)->create($this->userA),
            'HTTP_ACCEPT' => 'application/ld+json',
            'CONTENT_TYPE' => 'multipart/form-data',
        ]);

        self::assertSame(201, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        self::assertSame($this->userA->getId(), (int) $this->dbValue(
            'SELECT user_id FROM support_ticket WHERE subject = :s',
            ['s' => 'Spoofed ' . $this->key]
        ));

        // Company B does not see it, company A does.
        $listB = $this->get('/api/v1/support_tickets', $this->adminB);
        self::assertStringNotContainsString('Spoofed ' . $this->key, $listB['raw']);
        $listA = $this->get('/api/v1/support_tickets', $this->adminA);
        self::assertStringContainsString('Spoofed ' . $this->key, $listA['raw']);
    }

    public function testFinanceRoleCannotOpenOrChangeTickets(): void
    {
        $before = (int) $this->dbValue('SELECT COUNT(*) FROM support_ticket');
        $open = $this->request('POST', '/api/v1/support_tickets', $this->financeA, ['subject' => 'Finance ' . $this->key, 'message' => 'A long enough message.'], 'multipart/form-data');
        self::assertSame(403, $open['status'], 'opening a ticket');
        self::assertSame($before, (int) $this->dbValue('SELECT COUNT(*) FROM support_ticket'));

        $response = $this->request('PATCH', $this->iri('support_tickets', $this->ticketA), $this->financeA, ['status' => 'closed']);
        self::assertSame(403, $response['status'], 'changing a ticket');
        self::assertSame('open', $this->dbValue('SELECT status FROM support_ticket WHERE id = :id', ['id' => $this->ticketA->getId()]));
    }

    /** @return array<string, User> */
    private function companyAUsers(): array
    {
        return ['user' => $this->userA, 'client admin' => $this->adminA, 'finance' => $this->financeA];
    }
}
