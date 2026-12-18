<?php

declare(strict_types=1);

namespace Lidmo\Api;

interface MessageSender
{
    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     * @throws ApiException
     */
    public function send(array $payload): array;
}
