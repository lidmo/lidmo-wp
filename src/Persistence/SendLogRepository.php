<?php

declare(strict_types=1);

namespace Lidmo\Persistence;

use RuntimeException;

final class SendLogRepository implements SendLogStore
{
    private const MAX_PER_PAGE = 100;

    /** Progressive states, lowest to highest. */
    private const RANK = [
        'pending'   => 0,
        'sending'   => 1,
        'accepted'  => 2,
        'sent'      => 3,
        'delivered' => 4,
        'read'      => 5,
    ];

    /** Terminal states: never overwritten once set. */
    private const TERMINAL = ['invalid', 'failed'];

    private const EXTRA_COLUMNS = ['provider_message_id', 'error_code', 'error_title'];

    private function table(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'lidmo_send_log';
    }

    /**
     * Inserts a pending row. Returns false when client_reference already
     * exists (race-safe: enforced by the UNIQUE index, not read-then-write).
     *
     * @param array<string, mixed> $row
     */
    public function insertPending(array $row): bool
    {
        global $wpdb;

        $now   = gmdate('Y-m-d H:i:s');
        $state = 'invalid' === ($row['state'] ?? null) ? 'invalid' : 'pending';

        $cols   = ['client_reference', 'rule_id', 'trigger_id', 'recipient_masked', 'sender_external_id', 'template_name', 'state'];
        $fmts   = ['%s', '%d', '%s', '%s', '%s', '%s', '%s'];
        $params = [
            (string) ($row['client_reference'] ?? ''),
            (int) ($row['rule_id'] ?? 0),
            (string) ($row['trigger_id'] ?? ''),
            (string) ($row['recipient_masked'] ?? ''),
            (string) ($row['sender_external_id'] ?? ''),
            (string) ($row['template_name'] ?? ''),
            $state,
        ];
        // Optional columns stay NULL unless provided.
        if (isset($row['error_title'])) {
            $cols[]   = 'error_title';
            $fmts[]   = '%s';
            $params[] = substr((string) $row['error_title'], 0, 255);
        }
        if (isset($row['payload'])) {
            $cols[]   = 'payload';
            $fmts[]   = '%s';
            $params[] = (string) $row['payload'];
        }
        $cols   = array_merge($cols, ['attempts', 'created_at', 'updated_at']);
        $fmts   = array_merge($fmts, ['0', '%s', '%s']);
        $params = array_merge($params, [$now, $now]);

        $sql = $wpdb->prepare(
            'INSERT INTO ' . $this->table() . ' (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $fmts) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table and column names are safe internal identifiers; all values are prepared.
            $params
        );

        $suppress = $wpdb->suppress_errors(true);
        $result   = $wpdb->query($sql); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPressVIPMinimum.Variables.RestrictedVariables, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is already built via $wpdb->prepare(); table name is a safe internal identifier.
        $error    = (string) $wpdb->last_error;
        $errno    = $this->lastErrno();
        $wpdb->suppress_errors($suppress);

        if (false === $result) {
            if (1062 === $errno || (0 === $errno && false !== stripos($error, 'duplicate entry'))) {
                return false;
            }
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal persistence error; caught before any output, never echoed raw.
            throw new RuntimeException('Could not insert send log row: ' . $error);
        }

        return true;
    }

    private function lastErrno(): int
    {
        global $wpdb;

        $dbh = $wpdb->dbh ?? null;
        if ($dbh instanceof \mysqli) {
            return (int) $dbh->errno;
        }

        return 0;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByClientReference(string $ref): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM ' . $this->table() . ' WHERE client_reference = %s', $ref), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name is a safe internal identifier; the value is prepared.
            ARRAY_A
        );

        return is_array($row) ? $this->hydrate($row) : null;
    }

    /**
     * Moves a row to $state without ever regressing: terminal rows are never
     * touched, terminal targets always apply, progressive targets apply only
     * when ranked higher. Evaluated atomically in a single UPDATE.
     *
     * @param array<string, mixed> $extra provider_message_id|error_code|error_title
     */
    public function advanceState(string $ref, string $state, array $extra = []): void
    {
        global $wpdb;

        $isTerminal = in_array($state, self::TERMINAL, true);
        if (!$isTerminal && !isset(self::RANK[$state])) {
            return;
        }

        if (!$isTerminal && 0 === self::RANK[$state]) {
            return; // nothing ranks below pending
        }

        $sets   = ['state = %s', 'updated_at = %s'];
        $params = [$state, gmdate('Y-m-d H:i:s')];
        // The payload holds the full recipient number: drop it once the send
        // is resolved (it is only needed while pending/sending).
        if ($isTerminal || in_array($state, ['accepted', 'sent', 'delivered', 'read'], true)) {
            $sets[] = 'payload = NULL';
        }
        foreach (self::EXTRA_COLUMNS as $col) {
            if (array_key_exists($col, $extra) && null !== $extra[$col]) {
                $sets[]   = $col . ' = %s';
                $params[] = (string) $extra[$col];
            }
        }

        $where    = ['client_reference = %s'];
        $params[] = $ref;

        $terminalIn = implode(',', array_fill(0, count(self::TERMINAL), '%s'));
        $where[]    = 'state NOT IN (' . $terminalIn . ')';
        $params     = array_merge($params, self::TERMINAL);

        if (!$isTerminal) {
            $lower = [];
            foreach (self::RANK as $name => $rank) {
                if ($rank < self::RANK[$state]) {
                    $lower[] = $name;
                }
            }
            $where[] = 'state IN (' . implode(',', array_fill(0, count($lower), '%s')) . ')';
            $params  = array_merge($params, $lower);
        }

        $sql = 'UPDATE ' . $this->table() . ' SET ' . implode(', ', $sets) . ' WHERE ' . implode(' AND ', $where);
        $wpdb->query($wpdb->prepare($sql, $params)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql uses a safe internal table name; all values are passed through $wpdb->prepare().
    }

    /**
     * Atomically claims a pending row for sending. Exactly one concurrent
     * caller wins (single conditional UPDATE).
     */
    public function claim(string $ref): bool
    {
        global $wpdb;

        $wpdb->query(
            $wpdb->prepare(
                'UPDATE ' . $this->table() . ' SET state = %s, updated_at = %s WHERE client_reference = %s AND state = %s', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name is a safe internal identifier; all values are prepared.
                'sending',
                gmdate('Y-m-d H:i:s'),
                $ref,
                'pending'
            )
        );

        return 1 === (int) $wpdb->rows_affected;
    }

    /**
     * Returns a claimed ('sending') row to 'pending' so a retry can claim it.
     */
    public function release(string $ref): void
    {
        global $wpdb;

        $wpdb->query(
            $wpdb->prepare(
                'UPDATE ' . $this->table() . ' SET state = %s, updated_at = %s WHERE client_reference = %s AND state = %s', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name is a safe internal identifier; all values are prepared.
                'pending',
                gmdate('Y-m-d H:i:s'),
                $ref,
                'sending'
            )
        );
    }

    /**
     * Atomically increments attempts and returns the new value.
     */
    public function bumpAttempts(string $ref): int
    {
        global $wpdb;

        $wpdb->query(
            $wpdb->prepare(
                'UPDATE ' . $this->table() . ' SET attempts = attempts + 1, updated_at = %s WHERE client_reference = %s', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name is a safe internal identifier; the value is prepared.
                gmdate('Y-m-d H:i:s'),
                $ref
            )
        );

        $row = $this->findByClientReference($ref);

        return null === $row ? 0 : (int) $row['attempts'];
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function paginate(int $page, int $perPage): array
    {
        global $wpdb;

        $page    = max(1, $page);
        $perPage = min(self::MAX_PER_PAGE, max(1, $perPage));
        $offset  = ($page - 1) * $perPage;

        $total = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $this->table()); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name is a safe internal identifier; no user input in the query.
        $rows  = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM ' . $this->table() . ' ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name is a safe internal identifier; all values are prepared.
                $perPage,
                $offset
            ),
            ARRAY_A
        );

        return [
            'items'    => array_map([$this, 'hydrate'], is_array($rows) ? $rows : []),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrate(array $row): array
    {
        $row['id']       = (int) $row['id'];
        $row['rule_id']  = (int) $row['rule_id'];
        $row['attempts'] = (int) $row['attempts'];

        return $row;
    }
}
