<?php

declare(strict_types=1);

namespace Lidmo\Dispatch\Queue;

final class QueueFactory
{
    /**
     * Action Scheduler when available (WooCommerce ships it), otherwise WP-Cron.
     */
    public static function make(): QueueInterface
    {
        if (function_exists('as_enqueue_async_action') && function_exists('as_schedule_single_action')) {
            return new ActionSchedulerQueue();
        }

        return new WpCronQueue();
    }
}
