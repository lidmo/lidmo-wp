<?php

declare(strict_types=1);

namespace Lidmo\Api;

/**
 * Normalized API failure. Never carries the API key.
 */
final class ApiException extends \RuntimeException
{
    public const KIND_AUTH       = 'auth';
    public const KIND_BILLING    = 'billing';
    public const KIND_VALIDATION = 'validation';
    public const KIND_TRANSIENT  = 'transient';
    public const KIND_CONFIG     = 'config';

    /** @var string */
    private $kind;

    /** @var string|null */
    private $apiCode;

    /** @var int */
    private $status;

    public function __construct(string $kind, string $message, ?string $apiCode = null, int $status = 0)
    {
        parent::__construct($message, $status);
        $this->kind    = $kind;
        $this->apiCode = $apiCode;
        $this->status  = $status;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    /** Backend error code (e.g. service_suspended), when present. */
    public function getApiCode(): ?string
    {
        return $this->apiCode;
    }

    /** HTTP status, or 0 when no response was received. */
    public function getStatus(): int
    {
        return $this->status;
    }
}
