<?php

declare(strict_types=1);

namespace Lidmo\Persistence;

final class RulesRepository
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

        $rows = $wpdb->get_results('SELECT * FROM ' . $this->table() . ' ORDER BY id ASC', ARRAY_A);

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
                'SELECT * FROM ' . $this->table() . ' WHERE trigger_id = %s AND active = 1 ORDER BY id ASC',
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
            $wpdb->prepare('SELECT * FROM ' . $this->table() . ' WHERE id = %d', $id),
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

        $now  = gmdate('Y-m-d H:i:s');
        $data = [
            'trigger_id'         => (string) ($rule['trigger_id'] ?? ''),
            'template_name'      => (string) ($rule['template_name'] ?? ''),
            'template_language'  => (string) ($rule['template_language'] ?? ''),
            'recipient_source'   => (string) wp_json_encode($rule['recipient_source'] ?? []),
            'bindings'           => (string) wp_json_encode($rule['bindings'] ?? []),
            'sender_external_id' => (string) ($rule['sender_external_id'] ?? ''),
            'active'             => empty($rule['active']) ? 0 : 1,
            'updated_at'         => $now,
        ];
        $formats = ['%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s'];

        $id = isset($rule['id']) ? (int) $rule['id'] : 0;
        if ($id > 0) {
            $wpdb->update($this->table(), $data, ['id' => $id], $formats, ['%d']);

            return $id;
        }

        $data['created_at'] = $now;
        $formats[]          = '%s';
        $wpdb->insert($this->table(), $data, $formats);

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
