<?php

declare(strict_types=1);

namespace Lidmo\Persistence;

use RuntimeException;

final class RulesRepository implements RuleReader
{
    private function table(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'lidmo_rules';
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function all(): array
    {
        global $wpdb;

        $rows = $wpdb->get_results('SELECT * FROM ' . $this->table() . ' ORDER BY id ASC', ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name is a safe internal identifier ($wpdb->prefix + constant); no user input in the query.

        return array_map([$this, 'hydrate'], is_array($rows) ? $rows : []);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function activeForTrigger(string $triggerId): array
    {
        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM ' . $this->table() . ' WHERE trigger_id = %s AND active = 1 ORDER BY id ASC', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name is a safe internal identifier ($wpdb->prefix + constant); the value is prepared.
                $triggerId
            ),
            ARRAY_A
        );

        return array_map([$this, 'hydrate'], is_array($rows) ? $rows : []);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM ' . $this->table() . ' WHERE id = %d', $id), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name is a safe internal identifier ($wpdb->prefix + constant); the value is prepared.
            ARRAY_A
        );

        return is_array($row) ? $this->hydrate($row) : null;
    }

    /**
     * Inserts (no/zero id) or updates (id given) a rule. Returns its id.
     *
     * @param array<string, mixed> $rule
     */
    public function save(array $rule): int
    {
        global $wpdb;

        $now    = gmdate('Y-m-d H:i:s');
        $source = wp_json_encode($rule['recipient_source'] ?? []);
        $binds  = wp_json_encode($rule['bindings'] ?? []);
        if (false === $source || false === $binds) {
            throw new RuntimeException('Could not encode rule JSON columns.');
        }
        $data = [
            'trigger_id'         => (string) ($rule['trigger_id'] ?? ''),
            'template_name'      => (string) ($rule['template_name'] ?? ''),
            'template_language'  => (string) ($rule['template_language'] ?? ''),
            'recipient_source'   => $source,
            'bindings'           => $binds,
            'sender_external_id' => (string) ($rule['sender_external_id'] ?? ''),
            'active'             => empty($rule['active']) ? 0 : 1,
            'updated_at'         => $now,
        ];
        $formats = ['%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s'];

        $id = isset($rule['id']) ? (int) $rule['id'] : 0;
        if ($id > 0) {
            $result = $wpdb->update($this->table(), $data, ['id' => $id], $formats, ['%d']);
            if (false === $result) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal persistence error; caught and shown via esc_html() at the admin-notice render site, never echoed raw.
                throw new RuntimeException('Could not update rule: ' . $wpdb->last_error);
            }

            return $id;
        }

        $data['created_at'] = $now;
        $formats[]          = '%s';
        $result             = $wpdb->insert($this->table(), $data, $formats);
        if (false === $result || (int) $wpdb->insert_id <= 0) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal persistence error; caught and shown via esc_html() at the admin-notice render site, never echoed raw.
            throw new RuntimeException('Could not insert rule: ' . $wpdb->last_error);
        }

        return (int) $wpdb->insert_id;
    }

    public function delete(int $id): void
    {
        global $wpdb;

        $wpdb->delete($this->table(), ['id' => $id], ['%d']);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrate(array $row): array
    {
        $row['id']               = (int) $row['id'];
        $row['active']           = (bool) (int) $row['active'];
        $row['recipient_source'] = $this->decode($row['recipient_source'] ?? null);
        $row['bindings']         = $this->decode($row['bindings'] ?? null);

        return $row;
    }

    /**
     * @param mixed $json
     * @return array<mixed>
     */
    private function decode($json): array
    {
        $decoded = is_string($json) ? json_decode($json, true) : null;

        return is_array($decoded) ? $decoded : [];
    }
}
