<?php
if (!defined('WP_UNINSTALL_PLUGIN') || !WP_UNINSTALL_PLUGIN) exit;

if (get_option('vela_uninstall_delete_data', 'no') !== 'yes') return;

// Generated public assets keep their retention window for cached external HTML.
wp_clear_scheduled_hook('vela_static_assets_cleanup');
delete_option('vela_static_assets_settings');

global $wpdb;
$tables = [
    $wpdb->prefix . 'vela_inquiries',
    $wpdb->prefix . 'vela_background_checks',
    $wpdb->prefix . 'vela_mailboxes',
    $wpdb->prefix . 'vela_assignments',
    $wpdb->prefix . 'vela_logs',
    $wpdb->prefix . 'vela_digests',
    $wpdb->prefix . 'vela_reports',
    $wpdb->prefix . 'vela_search_cache',
    $wpdb->prefix . 'vela_usage_metrics',
    $wpdb->prefix . 'vela_seo_index',
];
foreach ($tables as $table) {
    $wpdb->query("DROP TABLE IF EXISTS {$table}");
}

delete_option('vela_db_version');
delete_option('vela_inquiry_settings');
$rate_options = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('vela_inquiry_rate_v1_') . '%'));
foreach ((array) $rate_options as $rate_option) delete_option($rate_option);
delete_option('vela_ai_settings');
delete_option('vela_search_settings');
delete_option('vela_email_templates');
delete_option('vela_ai_prompts');
delete_option('vela_update_control');
delete_option('vela_feature_controls');
delete_option('vela_comments_enabled');
delete_option('vela_categories_enabled');
delete_option('vela_site_settings');
// Version records follow the same explicit data-deletion setting as other data.
$code_options = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('vela_code_') . '%'));
foreach ($code_options as $code_option) delete_option($code_option);
$release_options = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('vela_site_release_') . '%'));
foreach ($release_options as $release_option) delete_option($release_option);
foreach (['_transient_vela_site_release_preview_', '_transient_timeout_vela_site_release_preview_'] as $release_prefix) {
    $release_previews = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like($release_prefix) . '%'));
    foreach ($release_previews as $release_preview) delete_option($release_preview);
}
delete_option('vela_seo_settings');
delete_option('vela_seo_metadata_settings');
delete_option('vela_seo_redirects');
delete_option('vela_seo_404_settings');
delete_option('vela_seo_404_log');
delete_option('vela_seo_static_home_migrated');
delete_option('vela_page_cache_settings');
delete_option('vela_seo_redirects_enabled');
delete_option('vela_page_cache_generation');
$content_epochs = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('vela_cache_content_') . '%'));
foreach ($content_epochs as $content_epoch) delete_option($content_epoch);
delete_option('vela_redis_cache_settings');
delete_option('vela_edge_cache_settings');
delete_option('vela_edge_cache_status');
delete_option('vela_edge_cache_pending_purge');
delete_option('vela_edge_cache_purge_lock');
delete_option('vela_seo_crawl');
delete_option('vela_seo_crawl_lock');
delete_option('vela_seo_performance');
delete_option('vela_seo_performance_lock');
delete_post_meta_by_key('_vela_seo_metadata');
delete_option('vela_seo_last_sitemap_submit');
delete_option('vela_mailbox_cursor');
delete_option('vela_uninstall_delete_data');
delete_option('vela_legacy_migration');
delete_option('vela_legacy_migration_lock');
delete_option('vela_legacy_oauth_callback');
delete_option('vela_development_import');
delete_option('vela_development_import_lock');
wp_clear_scheduled_hook('vela_inquiry_analyze');
wp_clear_scheduled_hook('vela_manual_analyze');
wp_clear_scheduled_hook('vela_manual_analyze');
wp_clear_scheduled_hook('vela_daily_digest');
foreach (['daily','weekly','monthly'] as $type) wp_clear_scheduled_hook('vela_report_' . $type);
delete_option('vela_theme_preview_hash');
wp_clear_scheduled_hook('vela_cleanup');
wp_clear_scheduled_hook('vela_seo_404_cleanup');
wp_clear_scheduled_hook('vela_seo_crawl_batch');
wp_clear_scheduled_hook('vela_seo_performance_batch');
if (function_exists('as_unschedule_all_actions')) as_unschedule_all_actions('vela_edge_cache_purge', [], 'vela');
wp_clear_scheduled_hook('vela_edge_cache_purge');


