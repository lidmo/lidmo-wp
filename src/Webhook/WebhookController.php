<?php

declare(strict_types=1);

namespace Lidmo\Webhook;

use Lidmo\Persistence\SendLogStore;
use Lidmo\Settings\Credentials;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Receives signed `message.status` deliveries and advances the send log.
 *
 * Dedup storage: one transient per event id (`lidmo_wh_evt_<hash>`), TTL 1 day
 * (well above the 300s replay window). The id is the envelope's top-level `id`,
 * which the signature covers (headers are not). Event ids are marked only after
 * processing, so a failed attempt can be retried; advanceState is monotonic,
 * which makes a concurrent double-processing harmless.
 */
final class WebhookController
{
    private const DEDUP_TTL = 86400;

    /** @var Credentials */
    private $credentials;
    /** @var SendLogStore */
    private $log;
    /** @var SignatureVerifier */
    private $verifier;

    public function __construct(Credentials $credentials, SendLogStore $log, SignatureVerifier $verifier)
    {
        $this->credentials = $credentials;
        $this->log         = $log;
        $this->verifier    = $verifier;
    }

    public function registerRoutes(): void
    {
        register_rest_route('lidmo/v1', '/webhook', [
            'methods'             => 'POST',
            'callback'            => [$this, 'handle'],
            'permission_callback' => '__return_true',
        ]);
    }

    public function handle(WP_REST_Request $req): WP_REST_Response
    {
        $body = (string) $req->get_body();

        $valid = $this->verifier->verify(
            $body,
            (string) $req->get_header('x-lidmo-signature'),
            $this->credentials->getWebhookSecret()
        );
        if (!$valid) {
            return new WP_REST_Response(['error' => 'invalid_signature'], 401);
        }

        $envelope = json_decode($body, true);
        $eventId  = is_array($envelope) ? ($envelope['id'] ?? null) : null;
        if (!is_string($eventId) || '' === $eventId) {
            return new WP_REST_Response(['error' => 'missing_event_id'], 400);
        }

        $dedupKey = 'lidmo_wh_evt_' . md5($eventId);
        if (false !== get_transient($dedupKey)) {
            return $this->ok('duplicate');
        }

        $result = $this->process($envelope);

        set_transient($dedupKey, 1, self::DEDUP_TTL);

        return $this->ok($result);
    }

    /** @param array<mixed> $envelope */
    private function process(array $envelope): string
    {
        if ('message.status' !== ($envelope['type'] ?? null)) {
            return 'ignored';
        }

        $data = $envelope['data'] ?? null;
        if (!is_array($data)) {
            return 'ignored';
        }

        $ref    = isset($data['client_reference']) && is_string($data['client_reference']) ? $data['client_reference'] : '';
        $status = isset($data['status']) && is_string($data['status']) ? strtolower($data['status']) : '';
        if ('' === $ref || '' === $status) {
            return 'ignored';
        }

        if (null === $this->log->findByClientReference($ref)) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug-only diagnostic, gated behind WP_DEBUG; no PII logged.
                error_log('[lidmo] webhook: unknown client_reference, ignored');
            }

            return 'unknown_reference';
        }

        $extra = [];
        if (isset($data['provider_message_id']) && is_string($data['provider_message_id'])) {
            $extra['provider_message_id'] = $data['provider_message_id'];
        }
        if ('failed' === $status) {
            if (isset($data['error_code'])) {
                $extra['error_code'] = (string) $data['error_code'];
            }
            if (isset($data['error_title'])) {
                $extra['error_title'] = substr((string) $data['error_title'], 0, 255);
            }
        }

        $this->log->advanceState($ref, $status, $extra);

        return 'processed';
    }

    private function ok(string $result): WP_REST_Response
    {
        return new WP_REST_Response(['status' => $result], 200);
    }
}
