<?php
if (!defined('ABSPATH')) exit;

trait Vela_Inquiry_Admin_Operations_View {
    public function render_mailboxes() {
        global $wpdb;
        if (!Vela_Capabilities::can_manage()) wp_die('权限不足');
        $rows = (array) $wpdb->get_results("SELECT * FROM {$wpdb->prefix}vela_mailboxes ORDER BY sort_order ASC, id ASC", ARRAY_A);
        $active_count = 0; $next_order = 0;
        foreach ($rows as $row) { if ($row['status'] === 'active') $active_count++; $next_order = max($next_order, (int) $row['sort_order'] + 10); }
        $edit_id = absint($_GET['mailbox_edit'] ?? 0); $editing = null;
        foreach ($rows as $row) if ((int) $row['id'] === $edit_id) $editing = $row;
        $open = $editing || isset($_GET['mailbox_new']);
        require __DIR__ . '/view-mailboxes.php';
    }

    public function render_usage() {
        global $wpdb;
        if (!Vela_Capabilities::can_manage()) wp_die('权限不足');

        $totals = $wpdb->get_row("SELECT COUNT(*) AS calls, SUM(prompt_tokens) AS prompt_tokens, SUM(completion_tokens) AS completion_tokens, SUM(total_tokens) AS total_tokens, SUM(input_cost) AS input_cost, SUM(output_cost) AS output_cost, SUM(search_calls) AS search_calls, SUM(cached_hits) AS cached_hits, SUM(search_cost) AS search_cost, SUM(total_cost) AS total_cost, SUM(duration_ms) AS duration_ms FROM {$wpdb->prefix}vela_usage_metrics", ARRAY_A) ?: [];
        $rows = $wpdb->get_results("SELECT m.*, i.email AS inquiry_email FROM {$wpdb->prefix}vela_usage_metrics m LEFT JOIN {$wpdb->prefix}vela_inquiries i ON i.id = m.inquiry_id ORDER BY m.id DESC LIMIT 100", ARRAY_A);
        $cache = $wpdb->get_row("SELECT COUNT(*) AS entries, SUM(hits) AS hits FROM {$wpdb->prefix}vela_search_cache", ARRAY_A) ?: [];
        $stats = [
            [(int) ($totals['calls'] ?? 0), '分析次数'],
            [number_format_i18n((float) ($totals['total_tokens'] ?? 0)), '总 Token'],
            [number_format_i18n((float) ($totals['search_calls'] ?? 0)), '搜索调用'],
            [esc_html(number_format_i18n((float) ($totals['total_cost'] ?? 0), 6)), '总费用'],
        ];
        require __DIR__ . '/view-usage.php';
    }

}
