<?php

declare(strict_types=1);

namespace Lidmo\Admin;

use Lidmo\Persistence\SendLogRepository;

/**
 * Admin screen: read-only, paginated send log with the live delivery state.
 *
 * The recipient is shown exactly as stored (already masked); the payload
 * (which may hold the full number while pending) is never read for display.
 */
final class SendLogPage
{
    public const SLUG = 'lidmo-send-log';

    private const CAP      = 'manage_options';
    private const PER_PAGE = 20;

    /** @var SendLogRepository */
    private $log;

    public function __construct(SendLogRepository $log)
    {
        $this->log = $log;
    }

    public function register(): void
    {
        add_action('admin_menu', [$this, 'addMenu']);
    }

    public function addMenu(): void
    {
        add_submenu_page(
            ConnectionPage::SLUG,
            'Lídmo - ' . __('Send log', 'lidmo'),
            __('Send log', 'lidmo'),
            self::CAP,
            self::SLUG,
            [$this, 'render']
        );
    }

    public function render(): void
    {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('You do not have permission to access this page.', 'lidmo'), 403);
        }

        $result = $this->log->paginate($this->currentPage(), self::PER_PAGE);

        echo '<div class="wrap"><h1>' . esc_html__('Lídmo send log', 'lidmo') . '</h1>';
        if ([] === $result['items']) {
            echo '<p>' . esc_html__('No messages sent yet.', 'lidmo') . '</p></div>';

            return;
        }

        echo '<table class="widefat striped"><thead><tr>';
        foreach ([
            __('Date (UTC)', 'lidmo'), __('Trigger', 'lidmo'), __('Recipient', 'lidmo'),
            __('Sender', 'lidmo'), __('Template', 'lidmo'), __('State', 'lidmo'),
        ] as $heading) {
            echo '<th>' . esc_html($heading) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($result['items'] as $row) {
            $this->renderRow($row);
        }
        echo '</tbody></table>';

        $this->renderPagination($result['total'], $result['page'], $result['per_page']);
        echo '</div>';
    }

    /** @param array<string, mixed> $row */
    private function renderRow(array $row): void
    {
        $state = (string) ($row['state'] ?? '');
        $error = (string) ($row['error_title'] ?? '');
        $cell  = esc_html($state);
        if ('' !== $error) {
            $cell .= ' <small>(' . esc_html($error) . ')</small>';
        }

        echo '<tr>';
        foreach (['created_at', 'trigger_id', 'recipient_masked', 'sender_external_id', 'template_name'] as $col) {
            echo '<td>' . esc_html((string) ($row[$col] ?? '')) . '</td>';
        }
        echo '<td>' . $cell . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- both parts escaped above.
    }

    private function renderPagination(int $total, int $page, int $perPage): void
    {
        $pages = (int) ceil($total / max(1, $perPage));
        echo '<p class="displaying-num">'
            . esc_html(sprintf(
                /* translators: %d: total number of messages */
                _n('%d message', '%d messages', $total, 'lidmo'),
                $total
            ))
            . '</p>';
        if ($pages < 2) {
            return;
        }
        $links = paginate_links([
            'base'      => add_query_arg('paged', '%#%'),
            'format'    => '',
            'current'   => $page,
            'total'     => $pages,
            'prev_text' => '&laquo;',
            'next_text' => '&raquo;',
        ]);
        if (is_string($links)) {
            echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post($links) . '</div></div>';
        }
    }

    private function currentPage(): int
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, navigational pagination parameter; no state change.
        $raw = isset($_GET['paged']) ? sanitize_text_field(wp_unslash($_GET['paged'])) : '1';
        if (!ctype_digit($raw)) {
            return 1;
        }

        return max(1, min(100000, (int) $raw));
    }
}
