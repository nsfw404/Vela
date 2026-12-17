<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/class-search-config.php';

/**
 * 链接结构：
 * 1. 禁用附件页面（完整复刻 Disable Media Pages 插件行为）
 *    - 附件页返回 404，并取消 WP 6.4 内置的附件页跳转
 *    - 新附件 slug 自动使用 UUID，从根本上不与页面冲突
 *    - 附件链接直指文件本身
 *    - 提供「混淆现有 slug / 还原 slug」工具
 * 2. 页面链接默认去掉父级路径，单页可选择保留
 * 3. 分类链接去掉父级分类、可选去掉 /category/ 前缀
 */
final class Vela_SEO_Permalinks {

    const KEEP_FULL_META = '_vela_keep_full_url';

    private static $instance = null;

    public function __construct() {
        self::$instance = $this;

        // 功能 1：禁用附件页面（Disable Media Pages）
        add_filter('wp_unique_post_slug', [$this, 'unique_slug'], 10, 6);
        add_action('template_redirect', [$this, 'set_404']);
        add_filter('redirect_canonical', [$this, 'cancel_canonical_redirect'], 0, 2);
        add_filter('attachment_link', [$this, 'change_attachment_link'], 10, 2);

        // 功能 2：链接去父级 / 去分类前缀
        add_action('template_redirect', [$this, 'canonical_redirect'], 2);
        add_filter('page_link', [$this, 'filter_page_link'], 10, 3);
        add_filter('post_link', [$this, 'filter_post_link'], 10, 3);
        add_filter('request', [$this, 'resolve_bare_post_name']);
        add_filter('term_link', [$this, 'filter_term_link'], 10, 3);
        add_action('init', [$this, 'add_rewrites']);
        add_action('init', [$this, 'maybe_flush'], 99);
        add_action('created_category', [$this, 'flush']);
        add_action('edited_category', [$this, 'flush']);
        add_action('deleted_category', [$this, 'flush']);
        add_action('update_option_vela_seo_settings', [$this, 'flush']);
    }

    private static function settings() {
        return wp_parse_args((array) get_option('vela_seo_settings', []), Vela_SEO_Search_Config::defaults());
    }

    public function flush() {
        // Rebuild on the next request, after rules reflect the saved settings/terms.
        update_option('vela_flush_rewrite_rules', 1, false);
    }

    public function maybe_flush() {
        if (!get_option('vela_flush_rewrite_rules')) return;
        delete_option('vela_flush_rewrite_rules');
        flush_rewrite_rules();
    }

    /* ------------------------------------------------------------------ */
    /* 功能 1：禁用附件页面（复刻 Disable Media Pages）                     */
    /* ------------------------------------------------------------------ */

    private static function media_pages_disabled() {
        $s = self::settings();
        return !empty($s['disable_media_pages']);
    }

    /**
     * 附件 slug 统一使用 UUID v4（32 位十六进制，无连字符），
     * 从根本上保证不会与任何页面 / 文章的 slug 冲突。
     */
    public function unique_slug($slug, $post_ID, $post_status, $post_type, $post_parent, $original_slug) {
        if (!self::media_pages_disabled()) return $slug;
        if ($post_type === 'attachment' && !self::is_uuid($slug)) {
            return self::generate_uuid();
        }
        return $slug;
    }

    /**
     * 附件页访问返回 404，显示「页面未找到」模板。
     */
    public function set_404() {
        if (!self::media_pages_disabled() || !is_attachment()) return;
        global $wp_query;
        $wp_query->set_404();
        status_header(404);
    }

    /**
     * 取消 WordPress 6.4+ 内置的附件页跳转（跳到文件 URL），
     * 保证附件页严格返回 404 而不是 301。
     */
    public function cancel_canonical_redirect($redirect_url, $requested_url) {
        if (!self::media_pages_disabled() || !is_attachment()) return $redirect_url;

        global $wp_query;
        $wp_query->set_404();
        status_header(404);

        global $wp_version;
        if (version_compare($wp_version, '6.4', '>=')) {
            return false;
        }
        return $redirect_url;
    }

    /**
     * 附件链接直指文件本身（不再指向附件页）。
     */
    public function change_attachment_link($url, $id) {
        if (!self::media_pages_disabled()) return $url;
        $attachment_url = wp_get_attachment_url($id);
        return $attachment_url ? $attachment_url : $url;
    }

    /**
     * UUID v4，使用 random_int 提升随机性（WordPress 内置函数在 8 万次后可能重复）。
     */
    public static function generate_uuid() {
        try {
            $uuid = sprintf(
                '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
                random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0xffff),
                random_int(0, 0x0fff) | 0x4000,
                random_int(0, 0x3fff) | 0x8000,
                random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0xffff)
            );
        } catch (Exception $e) {
            $uuid = wp_generate_uuid4();
        }
        return str_replace('-', '', $uuid);
    }

    public static function is_uuid($slug) {
        return (bool) preg_match(
            '/^[0-9a-f]{8}[0-9a-f]{4}4[0-9a-f]{3}[89ab][0-9a-f]{3}[0-9a-f]{12}$/',
            (string) $slug
        );
    }

    /**
     * 待混淆：slug 不是 UUID 的附件（即仍可能占用页面名称的）。
     */
    public static function get_attachments_to_mangle() {
        global $wpdb;
        return $wpdb->get_col(
            "SELECT ID FROM {$wpdb->posts}
             WHERE post_type = 'attachment'
               AND post_name NOT RLIKE '^[a-f0-9]{8}-?[a-f0-9]{4}-?4[a-f0-9]{3}-?[89ab][a-f0-9]{3}-?[a-f0-9]{12}$'"
        );
    }

    /**
     * 待还原：slug 已是 UUID 的附件。
     */
    public static function get_attachments_to_restore() {
        global $wpdb;
        return $wpdb->get_col(
            "SELECT ID FROM {$wpdb->posts}
             WHERE post_type = 'attachment'
               AND post_name RLIKE '^[a-f0-9]{8}-?[a-f0-9]{4}-?4[a-f0-9]{3}-?[89ab][a-f0-9]{3}-?[a-f0-9]{12}$'
             ORDER BY post_date ASC"
        );
    }

    /**
     * 混淆现有附件 slug：全部改为 UUID，页面即可使用被占用的名称。
     */
    public static function mangle_all() {
        $ids = self::get_attachments_to_mangle();
        $mangled = 0;
        foreach ((array) $ids as $id) {
            $post = get_post($id);
            if (!$post || self::is_uuid($post->post_name)) continue;
            $result = wp_update_post(['ID' => (int) $id, 'post_name' => self::generate_uuid()], true);
            if (!is_wp_error($result)) $mangled++;
        }
        return $mangled;
    }

    /**
     * 还原附件 slug：UUID 改回按标题生成的常规 slug（还原前先解除 UUID 过滤）。
     */
    public static function restore_all() {
        $ids = self::get_attachments_to_restore();
        $restored = 0;

        if (self::$instance) {
            remove_filter('wp_unique_post_slug', [self::$instance, 'unique_slug'], 10);
        }

        foreach ((array) $ids as $id) {
            $post = get_post($id);
            if (!$post || !self::is_uuid($post->post_name)) continue;
            $result = wp_update_post(['ID' => (int) $id, 'post_name' => sanitize_title($post->post_title)], true);
            if (!is_wp_error($result)) $restored++;
        }

        if (self::$instance) {
            add_filter('wp_unique_post_slug', [self::$instance, 'unique_slug'], 10, 6);
        }
        return $restored;
    }

    /* ------------------------------------------------------------------ */
    /* 功能 2a：页面链接去父级（单页可选择保留）                            */
    /* ------------------------------------------------------------------ */

    /**
     * 是否对该条目保留完整链接结构（默认跟随全局开关）。
     */
    public static function keep_full_url($post_id) {
        $s = self::settings();
        $meta = get_post_meta($post_id, self::KEEP_FULL_META, true);
        if ($meta !== '') return $meta === '1';
        return empty($s['clean_link_structure']); // 全局开启 = 默认去除
    }

    public function filter_page_link($link, $post_id, $sample) {
        $s = self::settings();
        if (empty($s['clean_link_structure'])) return $link;

        $post = get_post($post_id);
        if (!$post || $post->post_type !== 'page' || (int) $post->post_parent === 0) return $link;
        if (self::keep_full_url($post->ID)) return $link;

        return home_url(user_trailingslashit($post->post_name));
    }

    /**
     * 文章链接：固定链接结构含 %category% 时，去掉分类路径。
     */
    public function filter_post_link($link, $post, $leavename) {
        $s = self::settings();
        if (empty($s['clean_link_structure'])) return $link;
        if (strpos((string) get_option('permalink_structure'), '%category%') === false) return $link;
        if (self::keep_full_url($post->ID)) return $link;

        return home_url(user_trailingslashit($post->post_name));
    }

    /**
     * 固定链接结构含 %category% 时，裸 slug（/文章名/）默认无法解析为文章。
     * 在 request 解析后：pagename 未命中页面时，尝试按文章名解析。
     */
    public function resolve_bare_post_name($query_vars) {
        $s = self::settings();
        if (empty($s['clean_link_structure'])) return $query_vars;
        if (empty($query_vars['pagename'])) return $query_vars;

        $name = $query_vars['pagename'];
        if (strpos($name, '/') !== false) return $query_vars; // 多级路径不处理

        $page = get_page_by_path($name, OBJECT, 'page');
        if ($page) return $query_vars; // 页面优先

        // WordPress resolves hierarchical pages by their complete path. A flattened
        // child slug must be looked up explicitly; ambiguous slugs remain a 404.
        $pages = get_posts([
            'post_type' => 'page',
            'post_status' => 'publish',
            'name' => $name,
            'posts_per_page' => 2,
            'no_found_rows' => true,
        ]);
        if (count($pages) === 1) {
            unset($query_vars['pagename']);
            $query_vars['page_id'] = (int) $pages[0]->ID;
            return $query_vars;
        }
        if (count($pages) > 1) return $query_vars;

        if (strpos((string) get_option('permalink_structure'), '%category%') === false) return $query_vars;

        $post = get_page_by_path($name, OBJECT, 'post');
        if ($post && !self::keep_full_url($post->ID)) {
            unset($query_vars['pagename']);
            $query_vars['name'] = $post->post_name;
        }
        return $query_vars;
    }

    public function canonical_redirect() {
        if (!is_page() || is_preview()) return;
        $s = self::settings();
        if (empty($s['clean_link_structure'])) return;

        $post_id = get_queried_object_id();
        if (!$post_id || (int) get_post_field('post_parent', $post_id) === 0) return;

        $request = isset($_SERVER['REQUEST_URI']) ? (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH) : '';
        $req = trim(rawurldecode($request), '/');

        if (self::keep_full_url($post_id)) {
            $flat = (string) get_post_field('post_name', $post_id);
            if ($req !== '' && $req === $flat) {
                wp_safe_redirect(get_permalink($post_id), 301);
                exit;
            }
        } else {
            $uri = trim((string) get_page_uri($post_id), '/');
            if ($uri !== '' && $req === $uri) {
                wp_safe_redirect(get_permalink($post_id), 301);
                exit;
            }
        }
    }

    /* ------------------------------------------------------------------ */
    /* 功能 2b：分类链接去父级 / 去 /category/ 前缀                         */
    /* ------------------------------------------------------------------ */

    private static function category_full_path($term) {
        $path = $term->slug;
        $parent = (int) $term->parent;
        $guard = 0;
        while ($parent > 0 && $guard++ < 10) {
            $p = get_term($parent, 'category');
            if (!$p || is_wp_error($p)) break;
            $path = $p->slug . '/' . $path;
            $parent = (int) $p->parent;
        }
        return $path;
    }

    public function filter_term_link($link, $term, $taxonomy) {
        $s = self::settings();
        if ($taxonomy !== 'category') return $link;

        if (!empty($s['clean_link_structure']) && !empty($term->parent)) {
            $link = home_url(user_trailingslashit('category/' . $term->slug));
        }

        if (!empty($s['clean_link_structure'])) {
            $link = str_replace(home_url('/category/'), home_url('/'), $link);
        }
        return $link;
    }

    public function add_rewrites() {
        $s = self::settings();
        if (empty($s['clean_link_structure'])) return;

        $terms = get_terms(['taxonomy' => 'category', 'hide_empty' => false]);
        if (is_wp_error($terms)) return;

        foreach ($terms as $term) {
            $full = self::category_full_path($term);
            $rule = $term->slug; // 去父级 + 去前缀：直接用 slug

            add_rewrite_rule('^' . $rule . '/?$', 'index.php?category_name=' . $full, 'top');
            add_rewrite_rule('^' . $rule . '/page/([0-9]{1,})/?$', 'index.php?category_name=' . $full . '&paged=$matches[1]', 'top');
            add_rewrite_rule('^' . $rule . '/feed/(feed|rdf|rss|rss2|atom)/?$', 'index.php?category_name=' . $full . '&feed=$matches[1]', 'top');
        }
    }
}
