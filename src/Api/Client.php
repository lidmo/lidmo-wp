<?php

declare(strict_types=1);

namespace Lidmo\Api;

use Lidmo\Settings\Credentials;

/**
 * Thin client for the Lidmo API. The API key is only ever sent in the
 * Authorization header; it is never logged or placed in exceptions.
 */
final class Client implements MessageSender, ConnectionApi
{
    private const TIMEOUT = 15;

    /** @var Credentials */
    private $credentials;

    public function __construct(Credentials $credentials)
    {
        $this->credentials = $credentials;
    }

    /** @return array<int, mixed> */
    public function listTemplates(): array
    {
        $body = $this->request('GET', '/v1/templates');

        return isset($body['data']) && is_array($body['data']) ? $body['data'] : [];
    }

    /** @return array<int, mixed> */
    public function listAssets(): array
    {
        $body = $this->request('GET', '/v1/assets');

        return isset($body['data']) && is_array($body['data']) ? $body['data'] : [];
    }

    /**
     * @param string[] $eventTypes
     * @return array<string, mixed>
     */
    public function registerWebhook(string $url, string $secret, array $eventTypes): array
    {
        return $this->request('POST', '/v1/webhook-endpoints', [
            'url'            => $url,
            'event_types'    => $eventTypes,
            'signing_secret' => $secret,
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function send(array $payload): array
    {
        return $this->request('POST', '/v1/messages', $payload);
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?array $payload = null): array
    {
        $apiKey = $this->credentials->getApiKey();
        $base   = rtrim($this->credentials->apiBaseUrl(), '/');

        if (null === $apiKey || '' === $apiKey || '' === $base) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- First arg is a KIND discriminator, not output; message is caught and mapped to a safe string before display.
            throw new ApiException(ApiException::KIND_CONFIG, 'Lidmo API is not configured.');
        }

        $args = [
            'headers' => [
                'Authorization' => 'Bearer ' . $apiKey,
                'Content-Type'  => 'application/json',
                'Accept'        => 'application/json',
            ],
            'timeout' => self::TIMEOUT,
        ];

        $url = $base . $path;

        if ('POST' === $method) {
            $args['body'] = wp_json_encode($payload ?? []);
            $resp         = wp_remote_post($url, $args);
        } else {
            $resp = wp_remote_get($url, $args);
        }

        if (is_wp_error($resp)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- First arg is a KIND discriminator, not output; message is caught and mapped to a safe string before display.
            throw new ApiException(ApiException::KIND_TRANSIENT, 'Could not reach the Lidmo API.');
        }

        $status  = (int) wp_remote_retrieve_response_code($resp);
        $decoded = json_decode((string) wp_remote_retrieve_body($resp), true);
        $decoded = is_array($decoded) ? $decoded : [];

        if ($status >= 200 && $status < 300) {
            return $decoded;
        }

        $code    = isset($decoded['code']) && is_string($decoded['code']) ? $decoded['code'] : null;
        $message = isset($decoded['message']) && is_string($decoded['message'])
            ? $decoded['message']
            : 'Lidmo API request failed (HTTP ' . $status . ').';

        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- First arg is a KIND discriminator, not output; message is caught and mapped to a safe string before display.
        throw new ApiException($this->kindFor($status), $message, $code, $status);
    }

    private function kindFor(int $status): string
    {
        if (401 === $status) {
            return ApiException::KIND_AUTH;
        }
        if (402 === $status) {
            return ApiException::KIND_BILLING;
        }
        if ($status >= 500) {
            return ApiException::KIND_TRANSIENT;
        }

        return ApiException::KIND_VALIDATION;
    }
}
