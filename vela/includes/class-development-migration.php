<?php
if (!defined('ABSPATH')) exit;

/** One-time import from the test-stage Keel namespace. Runtime uses Vela only. */
final class Vela_Development_Migration {
    const MARKER = 'vela_development_import';
    const LOCK = 'vela_development_import_lock';
    const SOURCE_PLUGIN = 'keel/keel.php';
    const SOURCE_THEME = 'keel-shell';
    const TABLES = ['inquiries', 'background_checks', 'mailboxes', 'assignments', 'logs', 'digests', 'search_cache', 'usage_metrics', 'seo_index'];

    public static function rename($value) {
        if (is_array($value)) {
            $result = [];
            foreach ($value as $key => $item) $result[is_string($key) ? self::rename($key) : $key] = self::rename($item);
            return $result;
        }
        if (!is_string($value)) return $value;
        return str_replace(['KEEL', 'Keel', 'keel'], ['VELA', 'Vela', 'vela'], $value);
    }

    /** Credentials are opaque bytes. Only code/configuration with identifiers is rewritten. */
    public static function option_value($name, $value) {
        if (in_array($name, ['keel_site_settings', 'keel_content_types', 'keel_content_builtin_fields', 'keel_seo_settings', 'keel_seo_metadata_settings'], true)
            || strpos($name, 'keel_code_') === 0) return self::rename($value);
        return $value;
    }

    private static function id($name) { return '`' . str_replace('`', '``', $name) . '`'; }
    private static function query($sql) {
        global $wpdb;
        $result = $wpdb->query($sql);
        if ($result === false) throw new RuntimeException('Vela 数据迁移写入失败，请恢复旧插件后重试。');
        return $result;
    }
    private static function exists($table) {
        global $wpdb;
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        if ($wpdb->last_error) throw new RuntimeException('无法核对旧版数据表。');
        return $found === $table;
    }
    private static function rows($sql) {
        global $wpdb;
        $rows = $wpdb->get_results($sql, ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error) throw new RuntimeException('无法读取旧版配置或内容。');
        return $rows;
    }
    private static function insert_option($name, $value, $autoload = false) {
        if (!add_option($name, $value, '', $autoload) || get_option($name, null) !== $value) throw new RuntimeException('Vela 配置复制校验失败。');
    }

    public static function run() {
        $done = get_option(self::MARKER, false);
        if ($done) return $done;
        global $wpdb;
        try {
            $source = self::rows($wpdb->prepare("SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('keel_') . '%'));
        } catch (Throwable $error) { return new WP_Error('vela_import_read', $error->getMessage()); }
        if (!$source) return false;
        if (!add_option(self::LOCK, time(), '', false)) return new WP_Error('vela_import_busy', '另一个 Vela 迁移正在进行，请稍后重试。');
        $created = []; $options = []; $transaction = false;
        try {
            $destinations = self::rows($wpdb->prepare("SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('vela_') . '%'));
            foreach ($destinations as $row) if ($row['option_name'] !== self::LOCK) throw new RuntimeException('已有 Vela 配置，停止导入以免覆盖。请勿把两套数据合并使用。');
            foreach (self::TABLES as $suffix) {
                $old = $wpdb->prefix . 'keel_' . $suffix; $new = $wpdb->prefix . 'vela_' . $suffix;
                if (self::exists($new)) throw new RuntimeException('已有 Vela 数据表，停止导入以免覆盖。');
                if (!self::exists($old)) continue;
                self::query('CREATE TABLE ' . self::id($new) . ' LIKE ' . self::id($old)); $created[$old] = $new;
            }
            // Shared WordPress tables must support rollback before changing content identifiers.
            $tables = self::rows('SHOW TABLE STATUS');
            foreach ([$wpdb->options, $wpdb->posts, $wpdb->postmeta, $wpdb->term_taxonomy] as $name) {
                $engine = '';
                foreach ($tables as $table) if ($table['Name'] === $name) $engine = strtolower($table['Engine'] ?? '');
                if ($engine !== 'innodb') throw new RuntimeException('迁移需要 WordPress 数据表使用 InnoDB，以便失败时回滚。');
            }
            self::query('START TRANSACTION'); $transaction = true; $counts = [];
            foreach ($created as $old => $new) {
                self::query('INSERT INTO ' . self::id($new) . ' SELECT * FROM ' . self::id($old));
                $a = $wpdb->get_var('SELECT COUNT(*) FROM ' . self::id($old));
                $b = $wpdb->get_var('SELECT COUNT(*) FROM ' . self::id($new));
                if ($wpdb->last_error || (string)$a !== (string)$b) throw new RuntimeException('Vela 数据表数量校验失败。');
                $counts[substr($new, strlen($wpdb->prefix . 'vela_'))] = (int)$b;
            }
            foreach ($source as $row) {
                $old = $row['option_name'];
                if (preg_match('/(?:lock|legacy_migration|legacy_oauth_callback|page_cache_generation)$/', $old)) continue;
                $name = self::rename($old); $value = self::option_value($old, maybe_unserialize($row['option_value']));
                if (in_array($old, ['keel_seo_crawl', 'keel_seo_performance'], true) && is_array($value) && ($value['status'] ?? '') === 'running') $value['status'] = 'paused';
                self::insert_option($name, $value, in_array($row['autoload'], ['yes','on','auto','auto-on'], true)); $options[] = $name;
            }
            $mods = get_option('theme_mods_' . self::SOURCE_THEME, null);
            if ($mods !== null) { self::insert_option('theme_mods_vela-shell', $mods); $options[] = 'theme_mods_vela-shell'; }
            $post_count = 0;
            foreach (self::rows('SELECT ID, post_type, post_title, post_content, post_excerpt FROM ' . $wpdb->posts) as $post) {
                $changes = [];
                foreach (['post_type','post_title','post_content','post_excerpt'] as $field) {
                    $next = self::rename($post[$field]); if ($next !== $post[$field]) $changes[$field] = $next;
                }
                if (!$changes) continue;
                if ($wpdb->update($wpdb->posts, $changes, ['ID'=>(int)$post['ID']]) === false) throw new RuntimeException('内容标识迁移失败。');
                $post_count++;
            }
            $meta_count = 0;
            $meta = self::rows($wpdb->prepare("SELECT meta_id, post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key LIKE %s OR meta_key = '_menu_item_object'", $wpdb->esc_like('_keel_') . '%'));
            foreach ($meta as $row) {
                $key = self::rename($row['meta_key']); $value = $row['meta_value'];
                if (in_array($row['meta_key'], ['_keel_page_html','_keel_seo_metadata','_menu_item_object'], true)) $value = maybe_serialize(self::rename(maybe_unserialize($value)));
                if ($wpdb->update($wpdb->postmeta, ['meta_key'=>$key,'meta_value'=>$value], ['meta_id'=>(int)$row['meta_id']]) === false) throw new RuntimeException('页面字段迁移失败。');
                $meta_count++;
            }
            foreach (self::rows($wpdb->prepare("SELECT term_taxonomy_id, taxonomy FROM {$wpdb->term_taxonomy} WHERE taxonomy LIKE %s", $wpdb->esc_like('keel_') . '%')) as $row) {
                if ($wpdb->update($wpdb->term_taxonomy, ['taxonomy'=>self::rename($row['taxonomy'])], ['term_taxonomy_id'=>(int)$row['term_taxonomy_id']]) === false) throw new RuntimeException('内容分类迁移失败。');
            }
            // Menu item metadata and relationships keep their existing numeric IDs.
            $summary = ['version'=>VELA_VERSION,'tables'=>$counts,'options'=>count($options),'posts'=>$post_count,'metadata'=>$meta_count,'completed_at'=>gmdate('c')];
            self::insert_option(self::MARKER, $summary); $options[] = self::MARKER;
            self::query('COMMIT'); $transaction = false;
            wp_cache_flush();
            return $summary;
        } catch (Throwable $error) {
            if ($transaction) $wpdb->query('ROLLBACK');
            foreach ($options as $name) delete_option($name);
            foreach ($created as $table) $wpdb->query('DROP TABLE ' . self::id($table));
            wp_cache_flush();
            return new WP_Error('vela_import_failed', $error->getMessage());
        } finally { delete_option(self::LOCK); }
    }

    public static function finish($summary) {
        if (!$summary) return true;
        if (get_stylesheet() === self::SOURCE_THEME) {
            $result = Vela_Site_Admin::install_shell_theme();
            if (is_wp_error($result)) return new WP_Error('vela_import_theme', '数据已迁入，Vela 主题安装失败。请检查主题目录权限后重新启用 Vela。');
        }
        deactivate_plugins(self::SOURCE_PLUGIN);
        update_option('vela_content_flush', '1', false);
        return true;
    }
}
