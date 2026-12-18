<?php

declare(strict_types=1);

namespace Lidmo\Api;

/**
 * The slice of the API used by the admin connection screen. Exists so the
 * screen can be tested with a fake (Client is final).
 */
interface ConnectionApi
{
    /**
     * @return array<int, mixed>
     * @throws ApiException
     */
    public function listTemplates(): array;

    /**
     * @return array<int, mixed>
     * @throws ApiException
     */
    public function listAssets(): array;

    /**
     * @param string[] $eventTypes
     * @return array<string, mixed>
     * @throws ApiException
     */
    public function registerWebhook(string $url, string $secret, array $eventTypes): array;
}
