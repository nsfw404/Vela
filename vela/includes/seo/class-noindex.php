<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/class-search-config.php';

/**
 * noindex：在文章 / 页面编辑页提供开关，前台输出 <meta name="robots" content="noindex">。
 * WP 5.7+ 使用 wp_robots 过滤器；旧版本回退到 wp_head 输出 meta。
 */
final class Vela_SEO_Noindex {

    const META_KEY = '_vela_noindex';

    public function __construct() {
        add_action('add_meta_boxes', [$this, 'add_meta_box']);
        add_action('save_post', [$this, 'save'], 10, 2);
        add_filter('wp_robots', [$this, 'robots']);
        add_action('wp_head', [$this, 'legacy_meta'], 1);
    }

    public function add_meta_box() {
        $types = $this->post_types();
        foreach ($types as $type) {
            add_meta_box(
                'vela_seo',
                'Vela · SEO',
                [$this, 'render_meta_box'],
                $type,
                'normal',
                'high'
            );
        }
    }

    private function post_types() {
        $s = wp_parse_args((array) get_option('vela_seo_settings', []), Vela_SEO_Search_Config::defaults());
        $types = (array) ($s['post_types'] ?? ['post', 'page']);
        // Editing metadata is independent of the indexing-check type selection.
        $types = array_merge($types, array_keys(get_post_types(['public' => true], 'names')));
        $types = array_values(array_filter(array_map('sanitize_key', $types)));
        if (class_exists('Vela_Content')) {
            foreach (Vela_Content::definitions() as $key => $definition) $types[] = Vela_Content::post_type($key);
        }
        $types = array_values(array_unique($types));
        $types = array_values(array_diff($types, ['attachment']));
        return $types ? $types : ['post', 'page'];
    }

    public function render_meta_box($post) {
        $checked = get_post_meta($post->ID, self::META_KEY, true) === '1';
        Vela_Admin_UI::styles();
        wp_nonce_field('vela_seo_noindex', 'vela_seo_noindex_nonce');
        ?>
        <div class="vela-seo-panel-head" hidden>
            <strong>Vela · SEO</strong>
            <button type="button" aria-label="关闭 SEO 设置" popovertarget="vela_seo" popovertargetaction="hide"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button>
        </div>
        <div class="ss-admin ss-embedded">
        <details class="vela-seo-index-options" open>
        <summary>搜索收录与链接</summary>
        <label style="display:flex;align-items:flex-start;gap:8px;line-height:1.5;">
            <input type="checkbox" role="switch" name="vela_noindex" value="1" <?php checked($checked, true); ?> style="margin-top:4px;">
            <span>
                <strong>noindex</strong><br>
                <span style="color:#646970;font-size:12px;">由 Vela 管理单页 robots 时，禁止搜索引擎收录此页面；关闭输出或让其他 SEO 插件接管时，此选择保留但不输出。该页面仍排除在 Vela 收录检查与重提之外。</span>
            </span>
        </label>
        <?php
        $s = wp_parse_args((array) get_option('vela_seo_settings', []), Vela_SEO_Search_Config::defaults());
        $clean_on = !empty($s['clean_link_structure']);
        $meta = get_post_meta($post->ID, Vela_SEO_Permalinks::KEEP_FULL_META, true);
        $keep = $meta !== '' ? $meta === '1' : !$clean_on; // 默认跟随全局设置
        ?>
        <?php if (in_array($post->post_type, ['post', 'page'], true)) : ?>
        <hr style="margin:12px 0;border:0;border-top:1px solid #f0f0f1;">
        <label style="display:flex;align-items:flex-start;gap:8px;line-height:1.5;">
            <input type="checkbox" role="switch" name="vela_keep_full_url" value="1" <?php checked($keep, true); ?> style="margin-top:4px;">
            <span>
                <strong>URL 保留完整结构</strong><br>
                <span style="color:#646970;font-size:12px;"><?php echo $post->post_type === 'page' ? '勾选后链接显示为 /父级/本页/，不勾选为 /本页/' : '固定链接含分类时，勾选保留分类路径，不勾选为 /文章名/'; ?>。需在「SEO 辅助 → 设置」启用链接简化后生效，默认跟随全局设置。</span>
            </span>
        </label>
        <?php endif; ?>
        </details>
        <?php if (class_exists('Vela_SEO_Metadata')) Vela_SEO_Metadata::render_fields($post); ?>
        </div>
        <?php
    }

    public function save($post_id, $post) {
        if (!isset($_POST['vela_seo_noindex_nonce']) || !is_string($_POST['vela_seo_noindex_nonce'])) return;
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['vela_seo_noindex_nonce'])), 'vela_seo_noindex')) return;
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) return;
        if (!in_array($post->post_type ?? '', $this->post_types(), true)) return;
        if (!current_user_can('edit_post', $post_id)) return;

        if (!empty($_POST['vela_noindex'])) {
            update_post_meta($post_id, self::META_KEY, '1');
        } else {
            delete_post_meta($post_id, self::META_KEY);
        }

        if (!in_array($post->post_type, ['post', 'page'], true)) return;
        if (!empty($_POST['vela_keep_full_url'])) {
            update_post_meta($post_id, Vela_SEO_Permalinks::KEEP_FULL_META, '1');
            flush_rewrite_rules();
        } else {
            update_post_meta($post_id, Vela_SEO_Permalinks::KEEP_FULL_META, '0');
            flush_rewrite_rules();
        }
    }

    public function robots($robots) {
        if (class_exists('Vela_Features') && (!Vela_SEO_Metadata::active() || empty(Vela_SEO_Metadata::settings()['robots_enabled']))) return $robots;
        $post_id = class_exists('Vela_SEO_Metadata') ? Vela_SEO_Metadata::context_id() : (is_singular() ? get_queried_object_id() : 0);
        if ($post_id && get_post_meta($post_id, self::META_KEY, true) === '1') {
            $robots['noindex'] = true;
            if (empty($robots['nofollow'])) $robots['follow'] = true;
        }
        return $robots;
    }

    public function legacy_meta() {
        if (class_exists('Vela_Features') && (!Vela_SEO_Metadata::active() || empty(Vela_SEO_Metadata::settings()['robots_enabled']))) return;
        if (function_exists('wp_robots')) return; // wp_robots 已处理
        $post_id = class_exists('Vela_SEO_Metadata') ? Vela_SEO_Metadata::context_id() : (is_singular() ? get_queried_object_id() : 0);
        if ($post_id && get_post_meta($post_id, self::META_KEY, true) === '1') {
            echo '<meta name="robots" content="noindex, follow">' . "\n";
        }
    }
}
