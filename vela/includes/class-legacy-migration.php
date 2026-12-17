<?php
if (!defined('ABSPATH')) exit;

/** One-time import of the previous development plugin. Original storage stays intact. */
final class Vela_Legacy_Migration {
    const MARKER = 'vela_legacy_migration';
    const LEGACY_PLUGIN = 'site-suite/site-suite.php';

    public static function run() {
        $completed = get_option(self::MARKER, false);
        if ($completed) return $completed;
        global $wpdb;
        $legacy_options = $wpdb->get_results($wpdb->prepare(
            "SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name LIKE %s",
            $wpdb->esc_like('site_suite_') . '%'
        ), ARRAY_A);
        if ($legacy_options === null || $wpdb->last_error) return new WP_Error('vela_migration_read', '无法读取旧版配置，旧插件与数据未切换。');
        if (!$legacy_options) return false;
        if (!add_option('vela_legacy_migration_lock', time(), '', false)) return new WP_Error('vela_migration_busy', '另一个迁移正在进行，请稍后重试。');

        $created = [];
        $new_options = [];
        $transaction = false;
        try {
            $tables = [];
            foreach (['inquiries', 'background_checks', 'mailboxes', 'assignments', 'logs', 'digests', 'search_cache', 'usage_metrics', 'seo_index'] as $suffix) {
                $source = $wpdb->prefix . 'site_suite_' . $suffix;
                $target = $wpdb->prefix . 'vela_' . $suffix;
                if (!self::table_exists($source)) continue;
                if (self::table_exists($target)) throw new RuntimeException('检测到同名 Vela 数据表，已停止迁移以保留现有数据。');
                $tables[$source] = $target;
            }
            foreach ($tables as $source => $target) {
                self::query('CREATE TABLE ' . self::identifier($target) . ' LIKE ' . self::identifier($source));
                $created[] = $target;
            }
            self::query('START TRANSACTION');
            $transaction = true;
            $counts = [];
            foreach ($tables as $source => $target) {
                self::query('INSERT INTO ' . self::identifier($target) . ' SELECT * FROM ' . self::identifier($source));
                $source_count = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . self::identifier($source));
                $target_count = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . self::identifier($target));
                if ($wpdb->last_error || $source_count !== $target_count) throw new RuntimeException('询盘数据复制校验失败，旧数据未修改。');
                $counts[substr($target, strlen($wpdb->prefix . 'vela_'))] = $target_count;
            }
            foreach ($legacy_options as $row) {
                $name = 'vela_' . substr($row['option_name'], strlen('site_suite_'));
                if (get_option($name, null) !== null) continue;
                $value = maybe_unserialize($row['option_value']);
                // Credentials remain byte-for-byte unchanged. Only template identifiers are rewritten.
                if ($name === 'vela_site_settings') $value = self::templates($value);
                if (!add_option($name, $value, '', in_array($row['autoload'], ['yes', 'on', 'auto', 'auto-on'], true))) throw new RuntimeException('旧版配置复制失败。');
                $new_options[] = $name;
            }
            if (get_option('vela_legacy_oauth_callback', null) === null) {
                if (!add_option('vela_legacy_oauth_callback', true, '', false)) throw new RuntimeException('邮箱授权回调配置复制失败。');
                $new_options[] = 'vela_legacy_oauth_callback';
            }
            $theme_mods = get_option('theme_mods_site-suite-shell', null);
            if ($theme_mods !== null && get_option('theme_mods_vela-shell', null) === null) {
                if (!add_option('theme_mods_vela-shell', $theme_mods, '', false)) throw new RuntimeException('主题菜单配置复制失败。');
                $new_options[] = 'theme_mods_vela-shell';
            }
            $prefix = '_site_suite_';
            $meta_pattern = $wpdb->esc_like($prefix) . '%';
            $post_ids = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $meta_pattern));
            if ($wpdb->last_error) throw new RuntimeException('无法读取页面 HTML 与 SEO 配置。');
            $metadata = self::query($wpdb->prepare(
                "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value)
                 SELECT old.post_id, CONCAT('_vela_', SUBSTRING(old.meta_key, %d)), old.meta_value
                 FROM {$wpdb->postmeta} AS old
                 WHERE old.meta_key LIKE %s AND NOT EXISTS (
                     SELECT 1 FROM {$wpdb->postmeta} AS existing
                     WHERE existing.post_id = old.post_id
                     AND existing.meta_key = CONCAT('_vela_', SUBSTRING(old.meta_key, %d))
                 )", strlen($prefix) + 1, $meta_pattern, strlen($prefix) + 1
            ));
            $summary = ['version' => VELA_VERSION, 'tables' => $counts, 'options' => count($new_options), 'metadata' => (int) $metadata, 'completed_at' => gmdate('c')];
            if (!add_option(self::MARKER, $summary, '', false)) throw new RuntimeException('无法记录迁移完成状态。');
            $new_options[] = self::MARKER;
            self::query('COMMIT');
            $transaction = false;
            foreach ($post_ids as $post_id) clean_post_cache((int) $post_id);
            return $summary;
        } catch (Throwable $error) {
            if ($transaction) $wpdb->query('ROLLBACK');
            foreach ($new_options as $name) delete_option($name);
            foreach ($created as $table) $wpdb->query('DROP TABLE ' . self::identifier($table));
            wp_cache_flush();
            return new WP_Error('vela_migration_failed', $error->getMessage());
        } finally {
            delete_option('vela_legacy_migration_lock');
        }
    }

    private static function identifier($name) {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    private static function table_exists($name) {
        global $wpdb;
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($name)));
        if ($wpdb->last_error) throw new RuntimeException('无法核对迁移数据表。');
        return $found === $name;
    }

    private static function query($sql) {
        global $wpdb;
        $result = $wpdb->query($sql);
        if ($result === false) throw new RuntimeException('迁移数据库操作失败，旧数据未修改。');
        return $result;
    }

    private static function templates($value) {
        if (is_array($value)) return array_map([__CLASS__, 'templates'], $value);
        if (!is_string($value)) return $value;
        return str_replace(['site-suite', 'site_suite_inquiry', '/inquiry-ai/v1/'], ['vela', 'vela_inquiry', '/vela/v1/'], $value);
    }

    public static function finish($summary) {
        if (!$summary) return;
        if (get_stylesheet() === 'site-suite-shell') {
            $result = Vela_Site_Admin::install_shell_theme();
            if (is_wp_error($result)) return new WP_Error('vela_migration_theme', 'Vela Theme 切换失败，旧插件仍保留启用状态。请检查主题目录写入权限后重新启用 Vela。');
        }
        deactivate_plugins(self::LEGACY_PLUGIN);
        return true;
    }

    public static function provision_apps() {
        if (!defined('VELA_MAIL_OAUTH_APPS') && defined('SITE_SUITE_MAIL_OAUTH_APPS')) define('VELA_MAIL_OAUTH_APPS', constant('SITE_SUITE_MAIL_OAUTH_APPS'));
    }

    public static function oauth_action() {
        return 'vela_mail_oauth';
    }
}
