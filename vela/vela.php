<?php
/**
 * Plugin Name: Vela
 * Description: 轻量建站套件：内容类型与自定义字段、HTML 模板、Vela Theme、功能开关、AI 询盘分析/分配与周期报表。
 * Version: 1.0.10
 * Author: 林凌
 * Text Domain: vela
 * Requires at least: 6.0
 * Requires PHP: 8.0
 */

if (!defined('ABSPATH')) {
    exit;
}

define('VELA_VERSION', '1.0.10');
define('VELA_FILE', __FILE__);
define('VELA_PATH', plugin_dir_path(__FILE__));
define('VELA_URL', plugin_dir_url(__FILE__));
define('VELA_DB_VERSION', '5');

require_once VELA_PATH . 'includes/class-legacy-migration.php';
require_once VELA_PATH . 'includes/class-development-migration.php';
Vela_Legacy_Migration::provision_apps();
require_once VELA_PATH . 'includes/class-capabilities.php';
require_once VELA_PATH . 'includes/class-admin-ui.php';
require_once VELA_PATH . 'includes/class-dashboard.php';
require_once VELA_PATH . 'includes/class-queue.php';
require_once VELA_PATH . 'includes/class-features.php';
require_once VELA_PATH . 'includes/class-template-engine.php';
require_once VELA_PATH . 'includes/class-html-compatibility.php';
require_once VELA_PATH . 'includes/class-code-releases.php';
require_once VELA_PATH . 'includes/class-release-history.php';
require_once VELA_PATH . 'includes/class-site-releases.php';
require_once VELA_PATH . 'includes/class-code-backup.php';
require_once VELA_PATH . 'includes/class-code-backup-admin.php';
require_once VELA_PATH . 'includes/class-code-restore.php';
require_once VELA_PATH . 'includes/class-code-restore-admin.php';
require_once VELA_PATH . 'includes/class-content-backup.php';
require_once VELA_PATH . 'includes/class-content-backup-admin.php';
require_once VELA_PATH . 'includes/class-content-bundle.php';
require_once VELA_PATH . 'includes/class-content-restore.php';
require_once VELA_PATH . 'includes/class-content-restore-admin.php';
require_once VELA_PATH . 'includes/class-page-cache.php';
require_once VELA_PATH . 'includes/class-cache-dependencies.php';
require_once VELA_PATH . 'includes/class-static-assets.php';
require_once VELA_PATH . 'includes/class-redis-cache.php';
require_once VELA_PATH . 'includes/class-edge-cache.php';
require_once VELA_PATH . 'includes/class-page-html.php';
require_once VELA_PATH . 'includes/class-page-preview.php';
require_once VELA_PATH . 'includes/class-page-html-export.php';
require_once VELA_PATH . 'includes/class-content.php';
require_once VELA_PATH . 'includes/class-content-admin.php';
require_once VELA_PATH . 'includes/class-editor-controller.php';
require_once VELA_PATH . 'includes/class-site-templates.php';
require_once VELA_PATH . 'includes/class-site-admin.php';
require_once VELA_PATH . 'includes/class-update-controller.php';
require_once VELA_PATH . 'includes/class-comments-controller.php';
require_once VELA_PATH . 'includes/class-categories-controller.php';
require_once VELA_PATH . 'includes/inquiry/class-crypto.php';
require_once VELA_PATH . 'includes/inquiry/class-attachments.php';
require_once VELA_PATH . 'includes/inquiry/class-schema.php';
require_once VELA_PATH . 'includes/inquiry/class-form-renderer.php';
require_once VELA_PATH . 'includes/inquiry/class-rate-limiter.php';
require_once VELA_PATH . 'includes/inquiry/class-antispam.php';
require_once VELA_PATH . 'includes/inquiry/class-submission.php';
require_once VELA_PATH . 'includes/inquiry/class-ai.php';
require_once VELA_PATH . 'includes/inquiry/class-presentation.php';
require_once VELA_PATH . 'includes/inquiry/class-email-templates.php';
require_once VELA_PATH . 'includes/inquiry/class-mail-settings.php';
require_once VELA_PATH . 'includes/inquiry/class-mail-oauth.php';
require_once VELA_PATH . 'includes/inquiry/class-mailer.php';
require_once VELA_PATH . 'includes/inquiry/class-reports.php';
require_once VELA_PATH . 'includes/inquiry/class-report-settings.php';
require_once VELA_PATH . 'includes/inquiry/class-admin.php';
require_once VELA_PATH . 'includes/seo/class-schema.php';
require_once VELA_PATH . 'includes/seo/class-gsc.php';
require_once VELA_PATH . 'includes/seo/class-indexnow.php';
require_once VELA_PATH . 'includes/seo/class-noindex.php';
require_once VELA_PATH . 'includes/seo/class-metadata.php';
require_once VELA_PATH . 'includes/seo/class-audit.php';
require_once VELA_PATH . 'includes/seo/class-crawler.php';
require_once VELA_PATH . 'includes/seo/class-performance.php';
require_once VELA_PATH . 'includes/seo/class-redirects.php';
require_once VELA_PATH . 'includes/seo/class-404-log.php';
require_once VELA_PATH . 'includes/seo/class-permalinks.php';
require_once VELA_PATH . 'includes/seo/class-checker.php';
require_once VELA_PATH . 'includes/seo/class-admin.php';

final class Vela_Plugin {

    private static $instance = null;

    public static function instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        register_activation_hook(VELA_FILE, [__CLASS__, 'activate']);
        register_deactivation_hook(VELA_FILE, [__CLASS__, 'deactivate']);

        add_action('plugins_loaded', [__CLASS__, 'maybe_upgrade']);
        // Modules register their own init callbacks, so construct them beforehand.
        add_action('plugins_loaded', [__CLASS__, 'load_modules'], 20);
    }

    public static function activate() {
        $development = Vela_Development_Migration::run();
        if (is_wp_error($development)) wp_die(esc_html($development->get_error_message()), 'Vela 迁移未完成', ['back_link' => true]);
        Vela_Page_Cache::invalidate('activate');
        $migration = $development ? false : Vela_Legacy_Migration::run();
        if (is_wp_error($migration)) wp_die(esc_html($migration->get_error_message()), 'Vela 迁移未完成', ['back_link' => true]);
        Vela_Inquiry_Schema::install();
        Vela_Inquiry_Schema::seed_default_options();
        Vela_SEO_Schema::install();
        Vela_Capabilities::install();
        $switch = Vela_Legacy_Migration::finish($migration);
        if (is_wp_error($switch)) wp_die(esc_html($switch->get_error_message()), 'Vela 切换未完成', ['back_link' => true]);
        $switch = Vela_Development_Migration::finish($development);
        if (is_wp_error($switch)) wp_die(esc_html($switch->get_error_message()), 'Vela 切换未完成', ['back_link' => true]);
        self::schedule_inquiry_cron();
        Vela_SEO_Checker::schedule();
    }

    public static function deactivate() {
        Vela_Page_Cache::invalidate('deactivate');
        Vela_Queue::clear(Vela_Edge_Cache::JOB);
        delete_option(Vela_Edge_Cache::PENDING);
        Vela_Queue::clear(Vela_Static_Assets::JOB);
        update_option('vela_content_flush', '1', false);
        Vela_Queue::clear('vela_inquiry_analyze');
        Vela_Queue::clear('vela_manual_analyze');
        Vela_Queue::clear('vela_inquiry_analyze_once');
        Vela_Queue::clear('vela_inquiry_ai_test');
        Vela_Inquiry_Reports::clear();
        Vela_Queue::clear('vela_cleanup');
        Vela_Queue::clear('vela_seo_index_check');
        Vela_Queue::clear(Vela_SEO_404_Log::JOB);
        Vela_Queue::clear(Vela_SEO_Crawler::JOB);
        Vela_Queue::clear(Vela_SEO_Performance::JOB);
    }

    public static function maybe_upgrade() {
        if (get_option('vela_db_version') !== VELA_DB_VERSION) {
            Vela_Inquiry_Schema::install();
            Vela_Inquiry_Schema::seed_default_options();
            Vela_SEO_Schema::install();
            Vela_Capabilities::install();
            update_option('vela_db_version', VELA_DB_VERSION);
        }
        // Repair missing recurring jobs on updates, including old WP-Cron installs.
        self::schedule_inquiry_cron();
        Vela_SEO_Checker::schedule();
        Vela_SEO_404_Log::schedule();
    }

    public static function schedule_inquiry_cron() {
        Vela_Inquiry_Reports::schedule();
        if (!Vela_Queue::next_scheduled('vela_cleanup')) {
            Vela_Queue::recurring(time() + 6 * HOUR_IN_SECONDS, DAY_IN_SECONDS, 'vela_cleanup');
        }
    }

    public static function load_modules() {
        new Vela_Dashboard();
        new Vela_HTML_Compatibility();
        new Vela_Code_Releases();
        new Vela_Site_Releases();
        new Vela_Code_Backup_Admin();
        new Vela_Code_Restore_Admin();
        new Vela_Content_Backup_Admin();
        new Vela_Content_Restore_Admin();
        new Vela_Page_Cache();
        new Vela_Edge_Cache();
        new Vela_Cache_Dependencies();
        new Vela_Static_Assets();
        new Vela_Redis_Cache();
        new Vela_Site_Templates();
        new Vela_Site_Admin();
        new Vela_Page_HTML();
        new Vela_Page_HTML_Export();
        new Vela_Content();
        new Vela_Content_Admin();
        new Vela_Editor_Controller();
        new Vela_Update_Controller();
        new Vela_Comments_Controller();
        new Vela_Categories_Controller();
        new Vela_Inquiry_Submission();
        new Vela_Inquiry_Rate_Limiter();
        new Vela_Inquiry_Attachments();
        new Vela_Inquiry_AI();
        new Vela_Inquiry_Mailer();
        new Vela_Inquiry_Reports();
        new Vela_Inquiry_Admin();
        new Vela_SEO_Noindex();
        new Vela_SEO_Metadata();
        new Vela_SEO_Audit();
        new Vela_SEO_Crawler();
        new Vela_SEO_Performance();
        new Vela_SEO_Redirects();
        new Vela_SEO_404_Log();
        new Vela_SEO_Permalinks();
        new Vela_SEO_Checker();
        new Vela_SEO_Admin();

        add_action('init', ['Vela_SEO_IndexNow', 'maybe_serve_key']);
    }
}

Vela_Plugin::instance();
