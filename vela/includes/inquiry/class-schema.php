<?php
if (!defined('ABSPATH')) exit;

final class Vela_Inquiry_Schema {

    const DB_VERSION = '5';

    public static function install() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $prefix = $wpdb->prefix . 'vela_';

        $tables = [];

        $tables[] = "CREATE TABLE {$prefix}inquiries (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            source VARCHAR(32) NOT NULL DEFAULT 'form',
            status VARCHAR(32) NOT NULL DEFAULT 'pending',
            grade VARCHAR(16) NOT NULL DEFAULT '',
            score TINYINT UNSIGNED NOT NULL DEFAULT 0,
            reason TEXT NULL,
            confidence TINYINT UNSIGNED NOT NULL DEFAULT 0,
            name VARCHAR(191) NOT NULL DEFAULT '',
            email VARCHAR(191) NOT NULL DEFAULT '',
            phone VARCHAR(64) NOT NULL DEFAULT '',
            company VARCHAR(191) NOT NULL DEFAULT '',
            country VARCHAR(191) NOT NULL DEFAULT '',
            website VARCHAR(255) NOT NULL DEFAULT '',
            subject VARCHAR(255) NOT NULL DEFAULT '',
            message LONGTEXT NULL,
            raw LONGTEXT NULL,
            attachments LONGTEXT NULL,
            background_result LONGTEXT NULL,
            page_url TEXT NULL,
            product_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            ip VARCHAR(64) NOT NULL DEFAULT '',
            user_agent TEXT NULL,
            content_hash CHAR(64) NOT NULL DEFAULT '',
            assigned_mailbox_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            assigned_email VARCHAR(191) NOT NULL DEFAULT '',
            assigned_remark VARCHAR(191) NOT NULL DEFAULT '',
            error TEXT NULL,
            PRIMARY KEY  (id),
            KEY status (status),
            KEY grade (grade),
            KEY email (email),
            KEY created_at (created_at),
            KEY content_hash (content_hash),
            KEY product_id (product_id)
        ) {$charset};";

        $tables[] = "CREATE TABLE {$prefix}background_checks (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            inquiry_id BIGINT UNSIGNED NOT NULL,
            provider VARCHAR(64) NOT NULL DEFAULT '',
            query TEXT NULL,
            result LONGTEXT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY inquiry_id (inquiry_id),
            KEY provider (provider)
        ) {$charset};";

        $tables[] = "CREATE TABLE {$prefix}mailboxes (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            email VARCHAR(191) NOT NULL,
            remark VARCHAR(191) NOT NULL DEFAULT '',
            status VARCHAR(16) NOT NULL DEFAULT 'active',
            sort_order INT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY email (email),
            KEY status (status),
            KEY sort_order (sort_order)
        ) {$charset};";

        $tables[] = "CREATE TABLE {$prefix}assignments (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            inquiry_id BIGINT UNSIGNED NOT NULL,
            mailbox_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            email VARCHAR(191) NOT NULL,
            remark VARCHAR(191) NOT NULL DEFAULT '',
            status VARCHAR(32) NOT NULL DEFAULT 'sent',
            message_id VARCHAR(191) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY inquiry_id (inquiry_id),
            KEY mailbox_id (mailbox_id),
            KEY status (status)
        ) {$charset};";

        $tables[] = "CREATE TABLE {$prefix}logs (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            type VARCHAR(32) NOT NULL DEFAULT 'system',
            ref_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            message TEXT NULL,
            context LONGTEXT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY type (type),
            KEY ref_id (ref_id),
            KEY created_at (created_at)
        ) {$charset};";

        $tables[] = "CREATE TABLE {$prefix}digests (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            digest_date DATE NOT NULL,
            spam_count INT UNSIGNED NOT NULL DEFAULT 0,
            status VARCHAR(32) NOT NULL DEFAULT 'pending',
            result LONGTEXT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY digest_date (digest_date)
        ) {$charset};";

        $tables[] = "CREATE TABLE {$prefix}reports (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            period_key VARCHAR(32) NOT NULL,
            report_type VARCHAR(16) NOT NULL,
            period_start DATETIME NOT NULL,
            period_end DATETIME NOT NULL,
            total_count INT UNSIGNED NOT NULL DEFAULT 0,
            spam_count INT UNSIGNED NOT NULL DEFAULT 0,
            status VARCHAR(32) NOT NULL DEFAULT 'processing',
            result TEXT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY period_key (period_key)
        ) {$charset};";

        $tables[] = "CREATE TABLE {$prefix}search_cache (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            query_hash CHAR(64) NOT NULL,
            provider VARCHAR(64) NOT NULL,
            query TEXT NULL,
            result LONGTEXT NULL,
            hits BIGINT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            expires_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY query_hash (query_hash),
            KEY provider (provider),
            KEY expires_at (expires_at)
        ) {$charset};";

        $tables[] = "CREATE TABLE {$prefix}usage_metrics (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            inquiry_id BIGINT UNSIGNED NOT NULL,
            provider VARCHAR(64) NOT NULL DEFAULT '',
            model VARCHAR(191) NOT NULL DEFAULT '',
            prompt_tokens BIGINT UNSIGNED NOT NULL DEFAULT 0,
            completion_tokens BIGINT UNSIGNED NOT NULL DEFAULT 0,
            total_tokens BIGINT UNSIGNED NOT NULL DEFAULT 0,
            input_cost DECIMAL(18,6) NOT NULL DEFAULT 0,
            output_cost DECIMAL(18,6) NOT NULL DEFAULT 0,
            search_calls INT UNSIGNED NOT NULL DEFAULT 0,
            cached_hits INT UNSIGNED NOT NULL DEFAULT 0,
            search_cost DECIMAL(18,6) NOT NULL DEFAULT 0,
            total_cost DECIMAL(18,6) NOT NULL DEFAULT 0,
            duration_ms INT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY inquiry_id (inquiry_id),
            KEY provider (provider),
            KEY created_at (created_at)
        ) {$charset};";

        foreach ($tables as $sql) dbDelta($sql);
        update_option('vela_db_version', self::DB_VERSION, false);
    }

    public static function seed_default_options() {
        if (!get_option('vela_inquiry_settings', false)) {
            add_option('vela_inquiry_settings', self::inquiry_defaults(), '', false);
        }
        if (!get_option('vela_ai_settings', false)) {
            add_option('vela_ai_settings', self::ai_defaults(), '', false);
        }
        if (!get_option('vela_email_templates', false)) {
            add_option('vela_email_templates', Vela_Email_Templates::defaults(), '', false);
        }
        if (!get_option('vela_update_control', false)) {
            add_option('vela_update_control', ['plugins'=>false,'themes'=>false,'core'=>false,'translations'=>false], '', false);
        }
    }

    public static function inquiry_defaults() {
        return [
            'auto_forms' => true,
            'secret' => wp_generate_password(40, false, false),
            'ip_whitelist' => '',
            'rate_limit' => 5,
            'rate_window' => 600,
            'dedupe_window' => 15,
            'prescreen_enabled' => true,
            'prescreen_min_seconds' => 3,
            'prescreen_review_score' => 2,
            'prescreen_provider' => '',
            'prescreen_site_key' => '',
            'prescreen_secret' => '',
            'retention_days' => 0,
            'digest_time' => '09:00',
            'report_schedules' => Vela_Inquiry_Reports::defaults(),
            'report_skip_empty' => true,
            'report_csv' => false,
            'primary_email' => get_option('admin_email'),
            'from_email' => get_option('admin_email'),
            'from_name' => get_bloginfo('name'),
            'smtp_host' => '',
            'mail_transport' => 'smtp',
            'mail_provider' => '',
            'mail_connections' => [],
            'api_region' => 'us',
            'api_channel' => '',
            'api_secret' => '',
            'oauth_client_id' => '',
            'oauth_client_secret' => '',
            'oauth_tenant' => 'common',
            'oauth_account_id' => '',
            'api_provider' => 'brevo',
            'api_endpoint' => '',
            'api_key' => '',
            'api_domain' => '',
            'smtp_port' => 587,
            'smtp_secure' => 'tls',
            'smtp_username' => '',
            'smtp_password' => '',
            'retry_limit' => 2,
            'retry_interval' => 0,
            'daily_send_limit' => 0,
            'auto_reassign' => false,
            'verify_source' => true,
            'upload_max_mb' => 10,
            'upload_max_files' => 5,
            'allowed_types' => "pdf\ndoc\ndocx\nxls\nxlsx\ncsv\njpg\njpeg\npng\nwebp\nzip",
        ];
    }

    public static function ai_defaults() {
        return [
            'provider' => 'openai',
            'base_url' => 'https://api.openai.com/v1',
            'api_key' => '',
            'model' => 'gpt-4o-mini',
            'timeout' => 60,
            'retries' => 1,
            'max_tokens' => 3000,
            'temperature' => 0.1,
            'search_providers' => [],
            'search_results_per_query' => 5,
            'search_total_chars' => 30000,
            'search_timeout' => 20,
            'search_cache_days' => 7,
            'input_cost_per_m' => 0,
            'output_cost_per_m' => 0,
            'search_cost_per_call' => 0,
            'google_cx' => '',
        ];
    }
}
