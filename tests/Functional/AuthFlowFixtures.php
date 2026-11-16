<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Client;
use App\Entity\RefreshToken;
use App\Entity\User;
use App\Message\UserInvitedMessage;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\Cookie as BrowserCookie;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Mime\Email;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * Fixtures and request helpers shared by the authentication flow tests.
 *
 * Every fixture carries the per-test suffix and is removed in tearDown through the
 * plain database connection, so cleanup also works after a request closed the
 * EntityManager. Requests never share cookies: the cookie jar is cleared before each
 * one and cookies are passed explicitly. Each request gets its own client IP unless
 * a test pins one to exercise a rate limiter; such buckets are reset in tearDown.
 */
trait AuthFlowFixtures
{
    private const PASSWORD = 'Correct-Horse-9';
    private const ALLOWED_ORIGIN = 'http://localhost:4200';

    private static ?string $passwordHash = null;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private string $suffix;
    private int $queueFloor;
    /** @var list<array{string, string}> limiter service id and key of every bucket filled on purpose */
    private array $filledBuckets = [];
    /** @var string[] */
    private array $clientCodes = [];

    private function bootFixtures(string $prefix): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->suffix = $prefix . bin2hex(random_bytes(4));
        $this->queueFloor = (int) $this->em->getConnection()->fetchOne('SELECT COALESCE(MAX(id), 0) FROM messenger_messages');
        $this->filledBuckets = [];
        $this->clientCodes = [];
    }

    private function removeFixtures(): void
    {
        foreach ($this->filledBuckets as [$limiter, $key]) {
            /** @var RateLimiterFactory $factory */
            $factory = self::getContainer()->get($limiter);
            $factory->create($key)->reset();
        }

        if (!isset($this->em)) {
            return;
        }

        $conn = $this->em->getConnection();
        $like = '%-' . $this->suffix . '@example.test';

        $queued = $this->ownQueueRowIds();
        if ($queued !== []) {
            $conn->executeStatement('DELETE FROM messenger_messages WHERE id IN (' . implode(',', $queued) . ')');
        }

        $conn->executeStatement('DELETE FROM refresh_tokens WHERE username LIKE :s', ['s' => $like]);
        $conn->executeStatement('DELETE FROM user_invitation WHERE email LIKE :s', ['s' => $like]);
        $conn->executeStatement(
            'DELETE t FROM password_reset_token t JOIN user u ON t.user_id = u.id WHERE u.email LIKE :s',
            ['s' => $like]
        );
        $conn->executeStatement('DELETE FROM user WHERE email LIKE :s', ['s' => $like]);
        foreach ($this->clientCodes as $code) {
            $conn->executeStatement(
                'DELETE m FROM client_agent_managed_clients m JOIN client c ON c.id IN (m.agent_client_id, m.managed_client_id) WHERE c.code = :c',
                ['c' => $code]
            );
        }
        foreach ($this->clientCodes as $code) {
            $conn->executeStatement('DELETE FROM client WHERE code = :c', ['c' => $code]);
        }
    }

    /**
     * Ids of the queue rows this test produced: mails addressed to its fixtures and
     * invitation messages of its invitations.
     *
     * @return int[]
     */
    private function ownQueueRowIds(): array
    {
        $conn = $this->em->getConnection();
        $rows = $conn->fetchAllAssociative('SELECT id, body FROM messenger_messages WHERE id > :floor', ['floor' => $this->queueFloor]);
        $invitationIds = array_map('intval', $conn->fetchFirstColumn(
            'SELECT id FROM user_invitation WHERE email LIKE :s',
            ['s' => '%-' . $this->suffix . '@example.test']
        ));
        $serializer = new PhpSerializer();
        $marker = '-' . $this->suffix . '@example.test';
        $ids = [];
        foreach ($rows as $row) {
            try {
                $message = $serializer->decode(['body' => $row['body']])->getMessage();
            } catch (\Throwable) {
                continue;
            }
            if ($message instanceof UserInvitedMessage && in_array($message->getInvitationId(), $invitationIds, true)) {
                $ids[] = (int) $row['id'];
                continue;
            }
            if (!$message instanceof SendEmailMessage || !$message->getMessage() instanceof Email) {
                continue;
            }
            foreach ($message->getMessage()->getTo() as $to) {
                if (str_ends_with($to->getAddress(), $marker)) {
                    $ids[] = (int) $row['id'];
                    break;
                }
            }
        }

        return $ids;
    }

    /** @return Email[] mails queued for one address since the test started */
    private function queuedMailsTo(string $address): array
    {
        $rows = $this->em->getConnection()->fetchAllAssociative(
            'SELECT body FROM messenger_messages WHERE id > :floor ORDER BY id',
            ['floor' => $this->queueFloor]
        );
        $serializer = new PhpSerializer();
        $mails = [];
        foreach ($rows as $row) {
            try {
                $message = $serializer->decode(['body' => $row['body']])->getMessage();
            } catch (\Throwable) {
                continue;
            }
            if (!$message instanceof SendEmailMessage || !$message->getMessage() instanceof Email) {
                continue;
            }
            foreach ($message->getMessage()->getTo() as $to) {
                if ($to->getAddress() === $address) {
                    $mails[] = $message->getMessage();
                    break;
                }
            }
        }

        return $mails;
    }

    private function makeClient(string $tag): Client
    {
        $code = 'AF-' . $tag . '-' . $this->suffix;
        $client = (new Client())->setName('Auth Flow ' . $tag . ' ' . $this->suffix)->setCode($code);
        $this->em->persist($client);
        $this->em->flush();
        $this->clientCodes[] = $code;

        return $client;
    }

    /** @param string[] $roles */
    private function makeUser(string $tag, array $roles, ?Client $client): User
    {
        $user = (new User())
            ->setEmail($tag . '-' . $this->suffix . '@example.test')
            ->setFirstName('Test')
            ->setLastName(ucfirst($tag));
        $user->setRoles($roles);
        $user->setClient($client !== null ? $this->em->find(Client::class, $client->getId()) : null);
        self::$passwordHash ??= self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, self::PASSWORD);
        $user->setPassword(self::$passwordHash);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function makeRefreshToken(User $user, string $valid = '+1 day'): string
    {
        $value = bin2hex(random_bytes(32));
        $token = new RefreshToken();
        $token->setRefreshToken($value);
        $token->setUsername($user->getEmail());
        $token->setValid(new \DateTime($valid));
        $this->em->persist($token);
        $this->em->flush();

        return $value;
    }

    private function countRefreshTokens(User $user): int
    {
        return (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM refresh_tokens WHERE username = :u',
            ['u' => $user->getEmail()]
        );
    }

    /** Fresh, managed copy straight from the database. */
    private function reload(User $user): User
    {
        $this->em->clear();

        return $this->em->find(User::class, $user->getId());
    }

    private function email(string $tag): string
    {
        return $tag . '-' . $this->suffix . '@example.test';
    }

    private function randomIp(): string
    {
        return sprintf('10.%d.%d.%d', random_int(1, 254), random_int(1, 254), random_int(1, 254));
    }

    private function bearer(User $user): string
    {
        return self::getContainer()->get(JWTTokenManagerInterface::class)->create($user);
    }

    /**
     * @param array<string, string> $cookies request cookies, name to value
     * @param array<string, string> $server  extra server parameters (REMOTE_ADDR, HTTP_ORIGIN, ...)
     *
     * @return array{status:int, body:array<mixed>, cookies:array<string, Cookie>, headers:\Symfony\Component\HttpFoundation\ResponseHeaderBag}
     */
    private function call(string $method, string $url, ?array $json = null, array $cookies = [], array $server = [], ?string $raw = null): array
    {
        $this->client->getCookieJar()->clear();
        $this->em->clear();

        $server += [
            'REMOTE_ADDR' => $this->randomIp(),
            'HTTP_ACCEPT' => 'application/ld+json',
            'CONTENT_TYPE' => 'application/json',
        ];
        // Request cookies come from the browser's jar, never from a Cookie header.
        foreach ($cookies as $name => $value) {
            $this->client->getCookieJar()->set(new BrowserCookie($name, $value));
        }

        $content = $raw ?? ($json !== null ? json_encode($json, JSON_THROW_ON_ERROR) : null);
        $this->client->request($method, $url, [], [], $server, $content);
        $response = $this->client->getResponse();
        $body = json_decode($response->getContent() ?: 'null', true);

        $set = [];
        foreach ($response->headers->getCookies() as $cookie) {
            $set[$cookie->getName()] = $cookie;
        }

        return [
            'status' => $response->getStatusCode(),
            'body' => is_array($body) ? $body : [],
            'cookies' => $set,
            'headers' => $response->headers,
        ];
    }

    /** @return array{status:int, body:array<mixed>, cookies:array<string, Cookie>, headers:\Symfony\Component\HttpFoundation\ResponseHeaderBag} */
    private function login(string $identifier, string $password, ?string $ip = null): array
    {
        return $this->call(
            'POST',
            '/api/login_check',
            ['username' => $identifier, 'password' => $password],
            [],
            $ip !== null ? ['REMOTE_ADDR' => $ip] : []
        );
    }

    /** @return array{status:int, body:array<mixed>, cookies:array<string, Cookie>, headers:\Symfony\Component\HttpFoundation\ResponseHeaderBag} */
    private function asUser(User $user, string $method, string $url, ?array $json = null): array
    {
        $server = ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->bearer($user)];
        if ($json !== null) {
            $server['CONTENT_TYPE'] = $method === 'PATCH' ? 'application/merge-patch+json' : 'application/ld+json';
        }

        return $this->call($method, $url, $json, [], $server);
    }

    /** Remembers a limiter bucket a test fills on purpose, so tearDown resets it. */
    private function willFill(string $limiter, string $key): void
    {
        $this->filledBuckets[] = [$limiter, $key];
    }
}
