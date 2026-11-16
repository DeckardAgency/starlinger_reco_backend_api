<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Client;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Write operations carry their own `security` expression instead of relying only on
 * the URL-regex rules in security.yaml. Those rules anchor on `(/|$)`, so they do not
 * match the format suffix API Platform also routes (`/api/v1/product_groups.jsonld`);
 * without the expression such a collection POST would need nothing but ROLE_USER.
 */
final class OperationSecurityApiTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private string $suffix;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->suffix = bin2hex(random_bytes(4));

        $company = (new Client())->setName('OpSec ' . $this->suffix)->setCode('OS-' . $this->suffix);
        $this->em->persist($company);
        foreach (['customer' => 'ROLE_CLIENT', 'finance' => 'ROLE_FINANCE', 'cadmin' => 'ROLE_CLIENT_ADMIN'] as $tag => $role) {
            $user = (new User())
                ->setEmail($tag . '-' . $this->suffix . '@example.test')
                ->setFirstName('Test')
                ->setLastName(ucfirst($tag));
            $user->setPassword('not-used-in-tests');
            $user->setRoles([$role]);
            $user->setClient($company);
            $this->em->persist($user);
        }
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->em) && $this->em->isOpen()) {
                $this->em->clear();
                $like = '%-' . $this->suffix . '@example.test';
                $conn = $this->em->getConnection();
                // Nothing below should exist (every write is expected to be refused);
                // cleaned anyway so a regression cannot leave rows behind.
                $conn->executeStatement('DELETE FROM product_group WHERE name LIKE :s', ['s' => 'OpSec%' . $this->suffix]);
                $conn->executeStatement('DELETE FROM warehouse WHERE name LIKE :s', ['s' => 'OpSec%' . $this->suffix]);
                $this->em->createQuery('DELETE App\Entity\UserInvitation i WHERE i.email LIKE :s')
                    ->setParameter('s', $like)->execute();
                $this->em->createQuery('DELETE App\Entity\User u WHERE u.email LIKE :s')
                    ->setParameter('s', $like)->execute();
                $this->em->createQuery('DELETE App\Entity\Client c WHERE c.code LIKE :s')
                    ->setParameter('s', 'OS-%' . $this->suffix)->execute();
            }
        } finally {
            parent::tearDown();
        }
    }

    /** @return iterable<string, array{string, string, array<string,mixed>}> */
    public static function forbiddenWrites(): iterable
    {
        // [acting user tag, url, payload], with and without the format suffix.
        foreach (['', '.jsonld'] as $format) {
            yield 'customer creates product group' . $format => ['customer', '/api/v1/product_groups' . $format, ['name' => 'OpSec group %s']];
            yield 'customer creates warehouse' . $format => ['customer', '/api/v1/warehouses' . $format, ['name' => 'OpSec warehouse %s']];
            yield 'customer creates client' . $format => ['customer', '/api/v1/clients' . $format, ['name' => 'OpSec client %s', 'code' => 'OS-X-%s']];
            yield 'client admin creates client' . $format => ['cadmin', '/api/v1/clients' . $format, ['name' => 'OpSec client %s', 'code' => 'OS-Y-%s']];
            yield 'customer creates invitation' . $format => ['customer', '/api/v1/user_invitations' . $format, [
                'email' => 'invited-%s@example.test', 'firstName' => 'In', 'lastName' => 'Vited', 'roles' => ['ROLE_CLIENT_ADMIN'],
            ]];
            yield 'finance user creates address' . $format => ['finance', '/api/v1/addresses' . $format, ['street' => 'OpSec street %s']];
            yield 'finance user creates support ticket' . $format => ['finance', '/api/v1/support_tickets' . $format, ['subject' => 'OpSec %s', 'message' => 'x']];
        }
    }

    /** @param array<string,mixed> $payload */
    #[DataProvider('forbiddenWrites')]
    public function testWriteIsForbidden(string $as, string $url, array $payload): void
    {
        $payload = array_map(fn ($v) => is_string($v) ? sprintf($v, $this->suffix) : $v, $payload);
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $as . '-' . $this->suffix . '@example.test']);

        $this->client->request('POST', $url, [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . self::getContainer()->get(JWTTokenManagerInterface::class)->create($user),
            'HTTP_ACCEPT' => 'application/ld+json',
            'CONTENT_TYPE' => 'application/ld+json',
        ], json_encode($payload, JSON_THROW_ON_ERROR));

        self::assertSame(403, $this->client->getResponse()->getStatusCode(), $this->client->getResponse()->getContent() ?: '');
    }
}
