<?php
if (!defined('ABSPATH')) exit;

final class Vela_Queue {

    const GROUP = 'vela';

    public static function schedule($hook, array $args = [], $delay = 0) {
        $timestamp = time() + max(0, (int) $delay);
        if (self::uses_action_scheduler()) {
            return as_schedule_single_action($timestamp, $hook, $args, self::GROUP);
        }
        return wp_schedule_single_event($timestamp, $hook, $args);
    }

    public static function recurring($timestamp, $interval, $hook, array $args = []) {
        if (self::uses_action_scheduler()) {
            return as_schedule_recurring_action($timestamp, $interval, $hook, $args, self::GROUP);
        }
        // WP-Cron requires a registered recurrence name, not an interval in seconds.
        foreach (wp_get_schedules() as $recurrence => $schedule) {
            if ((int) $schedule['interval'] === (int) $interval) {
                return wp_schedule_event($timestamp, $recurrence, $hook, $args);
            }
        }
        return new WP_Error('vela_invalid_interval', '没有匹配该时间间隔的 WP-Cron 周期。');
    }

    public static function next_scheduled($hook, array $args = []) {
        if (self::uses_action_scheduler()) {
            return as_next_scheduled_action($hook, $args, self::GROUP);
        }
        return wp_next_scheduled($hook, $args);
    }

    public static function clear($hook) {
        if (self::uses_action_scheduler() && function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions($hook, [], self::GROUP);
        }
        // Also retire events left by the other engine after a scheduler change.
        // wp_clear_scheduled_hook() with [] misses jobs carrying inquiry IDs.
        if (function_exists('wp_unschedule_hook')) wp_unschedule_hook($hook);
        else wp_clear_scheduled_hook($hook);
    }

    public static function uses_action_scheduler() {
        return function_exists('as_schedule_single_action') && function_exists('as_schedule_recurring_action');
    }

    public static function engine() {
        return self::uses_action_scheduler() ? 'Action Scheduler' : 'WP-Cron fallback';
    }
}
