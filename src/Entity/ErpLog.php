<?php

namespace App\Entity;

use App\Repository\ErpLogRepository;
use DateTimeInterface;
use Doctrine\ORM\Mapping as ORM;

/**
 * One message exchanged with the ERP middleware: an order we sent (or only
 * logged, in "log" mode), a document we fetched, or a callback we received.
 * Kept for troubleshooting next to the middleware's own /requests monitor.
 */
#[ORM\Entity(repositoryClass: ErpLogRepository::class)]
#[ORM\Table(name: 'erp_log')]
#[ORM\Index(name: 'idx_erp_log_order', columns: ['order_id'])]
#[ORM\Index(name: 'idx_erp_log_created_at', columns: ['created_at'])]
class ErpLog
{
    public const DIRECTION_OUT = 'out';
    public const DIRECTION_IN = 'in';

    public const KIND_SEND_ORDER = 'send_order';
    public const KIND_LOG_ONLY = 'log_only';
    public const KIND_RESULT = 'result';
    public const KIND_CONFIRMATION = 'confirmation';
    public const KIND_DOCUMENT = 'document';
    public const KIND_PING = 'ping';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Order::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Order $order = null;

    #[ORM\Column(length: 3)]
    private string $direction = self::DIRECTION_OUT;

    #[ORM\Column(length: 30)]
    private string $kind = self::KIND_SEND_ORDER;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $payload = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $response = null;

    #[ORM\Column(type: 'smallint', nullable: true)]
    private ?int $httpStatus = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $error = null;

    #[ORM\Column(type: 'datetime')]
    private ?DateTimeInterface $createdAt = null;

    public function __construct(string $direction, string $kind, ?Order $order = null)
    {
        $this->direction = $direction;
        $this->kind = $kind;
        $this->order = $order;
        $this->createdAt = new \DateTime();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getOrder(): ?Order
    {
        return $this->order;
    }

    public function setOrder(?Order $order): static
    {
        $this->order = $order;

        return $this;
    }

    public function getDirection(): string
    {
        return $this->direction;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function getPayload(): ?string
    {
        return $this->payload;
    }

    public function setPayload(?string $payload): static
    {
        $this->payload = $payload;

        return $this;
    }

    public function getResponse(): ?string
    {
        return $this->response;
    }

    public function setResponse(?string $response): static
    {
        $this->response = $response;

        return $this;
    }

    public function getHttpStatus(): ?int
    {
        return $this->httpStatus;
    }

    public function setHttpStatus(?int $httpStatus): static
    {
        $this->httpStatus = $httpStatus;

        return $this;
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    public function setError(?string $error): static
    {
        $this->error = $error;

        return $this;
    }

    public function getCreatedAt(): ?DateTimeInterface
    {
        return $this->createdAt;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'direction' => $this->direction,
            'kind' => $this->kind,
            'payload' => $this->payload,
            'response' => $this->response,
            'httpStatus' => $this->httpStatus,
            'error' => $this->error,
            'createdAt' => $this->createdAt?->format(DATE_ATOM),
        ];
    }
}
