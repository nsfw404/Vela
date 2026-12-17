<?php
if (!defined('ABSPATH')) exit;

/** Search-service configuration is separate from per-document JSON-LD fields. */
final class Vela_SEO_Search_Config {
    public static function defaults() {
        return ['gsc_enabled'=>false,'gsc_service_account'=>'','gsc_site_url'=>'',
            'indexnow_enabled'=>false,'indexnow_key'=>'','indexnow_endpoint'=>'https://api.indexnow.org/indexnow',
            'daily_limit'=>50,'auto_resubmit'=>true,'resubmit_cooldown_days'=>3,'post_types'=>['post','page'],
            'sitemap_path'=>'wp-sitemap.xml','disable_media_pages'=>true,'clean_link_structure'=>false];
    }

    public static function install() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $table = $wpdb->prefix . 'vela_seo_index';
        dbDelta("CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            post_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            url VARCHAR(1000) NOT NULL DEFAULT '',
            engine VARCHAR(20) NOT NULL DEFAULT 'google',
            state VARCHAR(32) NOT NULL DEFAULT 'unknown',
            coverage VARCHAR(255) NOT NULL DEFAULT '',
            detail LONGTEXT NULL,
            last_checked DATETIME NULL,
            last_submitted DATETIME NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY url_engine (url(255), engine),
            KEY post_id (post_id), KEY state (state),
            KEY last_checked (last_checked), KEY last_submitted (last_submitted)
        ) {$charset};");
        if (!get_option('vela_seo_settings')) update_option('vela_seo_settings', self::defaults(), false);
    }
}
