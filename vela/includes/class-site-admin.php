<?php
if (!defined('ABSPATH')) exit;

/**
 * 站点模板后台：空壳主题安装、全局 HTML、文章/归档/404 模板、全局 CSS。
 * Tailwind 标签页式界面；页面正文由「页面渲染引擎」原样直出，无容器模板。
 */
final class Vela_Site_Admin {

    const SLUG = 'vela-site';
    const THEME_SLUG = 'vela-shell';

    public function __construct() {
        add_action('admin_menu', [$this, 'menu'], 10);
        add_action('admin_post_vela_site_save', [$this, 'save']);
        add_action('admin_post_vela_site_icon_save', [$this, 'save_site_icon']);
        add_action('admin_enqueue_scripts', [$this, 'assets']);
        add_action('admin_post_vela_install_theme', [$this, 'install_theme']);
        add_action('admin_notices', [$this, 'theme_notice']);
        add_action('admin_init', [__CLASS__, 'sync_theme_preview']);
    }

    /** Only sync the bundled preview; never overwrite installed theme code. */
    public static function sync_theme_preview() {
        if (!current_user_can('manage_options') || !self::is_theme_installed()) return;
        $source = VELA_PATH . 'theme/' . self::THEME_SLUG . '/screenshot.png';
        $target = trailingslashit(get_theme_root()) . self::THEME_SLUG . '/screenshot.png';
        if (!is_readable($source)) return;
        $hash = hash_file('sha256', $source);
        if (get_option('vela_theme_preview_hash') === $hash && is_file($target)) return;
        if (is_file($target) && hash_file('sha256', $target) === $hash) { update_option('vela_theme_preview_hash', $hash, false); return; }
        if (@copy($source, $target)) {
            update_option('vela_theme_preview_hash', $hash, false);
            wp_clean_themes_cache();
        }
    }

    public function menu() {
        add_submenu_page('vela', '站点模板与样式', '站点模板', 'manage_options', self::SLUG, [$this, 'render']);
    }

    public function assets($hook) {
        if ($hook !== 'vela_page_' . self::SLUG || !current_user_can('manage_options')) return;
        wp_enqueue_media();
        wp_enqueue_script('vela-site-icon', VELA_URL . 'assets/site-icon.js', ['media-views'], VELA_VERSION, true);
    }

    /** Use WordPress's site-wide setting so wp_site_icon() remains the only output owner. */
    public static function set_site_icon($value) {
        if ((!is_string($value) && !is_int($value)) || !preg_match('/^(?:0|[1-9][0-9]*)$/D', (string) $value)) {
            return new WP_Error('invalid_icon', '请选择媒体库中的图片，或点击移除图标后保存。');
        }
        $id = (int) $value;
        if ($id > 0) {
            $attachment = get_post($id);
            if (!$attachment || $attachment->post_type !== 'attachment' || $attachment->post_status === 'trash' || !wp_attachment_is_image($id)) {
                return new WP_Error('invalid_icon', '所选文件不是可用的图片，请重新选择。');
            }
            $metadata = wp_get_attachment_metadata($id);
            $width = (int) ($metadata['width'] ?? 0);
            $height = (int) ($metadata['height'] ?? 0);
            if ($width < 512 || $height !== $width) {
                return new WP_Error('icon_dimensions', '站点图标需要至少 512 × 512 像素的正方形图片，建议使用 PNG。请先裁剪或更换图片。');
            }
        }
        // A false return can also mean the value was already saved; verify the actual setting.
        update_option('site_icon', $id);
        if ((int) get_option('site_icon', 0) !== $id) {
            return new WP_Error('icon_save_failed', '站点图标未能保存，请重试。');
        }
        return true;
    }

    public function save_site_icon() {
        if (!current_user_can('manage_options')) wp_die('权限不足');
        check_admin_referer('vela_site_icon_save');
        $result = self::set_site_icon(wp_unslash($_POST['site_icon'] ?? null));
        if (is_wp_error($result)) wp_die(esc_html($result->get_error_message()), '', ['back_link' => true]);
        wp_safe_redirect(add_query_arg(['page' => self::SLUG, 'site_icon_saved' => '1'], admin_url('admin.php')) . '#vela-site-icon');
        exit;
    }

    private function site_icon_card() {
        $id = (int) get_option('site_icon', 0);
        $url = get_site_icon_url(64, '');
        ?>
        <section id="vela-site-icon" class="ss-card bg-white border border-slate-200 rounded-2xl px-5 py-5" aria-labelledby="vela-site-icon-title">
            <h2 id="vela-site-icon-title" class="text-[18px] font-bold text-slate-800 m-0 mb-2">站点图标（Favicon）</h2>
            <p class="ss-field-help">显示在浏览器标签页、收藏夹和移动设备中。请选择至少 512 × 512 像素的正方形图片，建议使用 PNG。</p>
            <?php if (isset($_GET['site_icon_saved']) && $_GET['site_icon_saved'] === '1') : ?>
                <p class="ss-notice ss-notice--success" role="status" role="status">站点图标已保存。</p>
            <?php endif; ?>
            <form id="vela-site-icon-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="vela_site_icon_save">
                <?php wp_nonce_field('vela_site_icon_save'); ?>
                <input type="hidden" name="site_icon" value="<?php echo esc_attr($id); ?>" data-icon-input>
                <div class="vela-site-icon-preview">
                    <div class="vela-site-icon-tile">
                        <img data-icon-image <?php if ($url) : ?>src="<?php echo esc_url($url); ?>"<?php endif; ?> alt="站点图标预览" width="64" height="64" <?php echo $url ? '' : 'hidden'; ?>>
                        <span data-icon-placeholder class="dashicons dashicons-admin-site-alt3" aria-hidden="true" <?php echo $url ? 'hidden' : ''; ?>></span>
                    </div>
                    <div class="vela-site-icon-tab" aria-label="浏览器标签页预览">
                        <img data-icon-image <?php if ($url) : ?>src="<?php echo esc_url($url); ?>"<?php endif; ?> alt="" width="16" height="16" <?php echo $url ? '' : 'hidden'; ?>>
                        <span data-icon-placeholder class="dashicons dashicons-admin-site-alt3" aria-hidden="true" <?php echo $url ? 'hidden' : ''; ?>></span>
                        <span><?php echo esc_html(get_bloginfo('name')); ?></span>
                    </div>
                </div>
                <div class="vela-site-icon-actions">
                    <button type="button" class="ss-button" data-icon-select><?php echo $id ? '更换图标' : '选择图标'; ?></button>
                    <button type="button" class="ss-button" data-icon-remove <?php echo $id ? '' : 'hidden'; ?>>移除图标</button>
                </div>
                <p class="ss-field-help" data-icon-status role="status" aria-live="polite">选择或移除后点击保存，立即应用到网站。</p>
                <button type="submit" class="ss-button ss-button-primary w-full mt-3">保存站点图标</button>
            </form>
        </section>
        <?php
    }

    /** One place decides whether Vela output is active; page code uses the same check. */
    public static function theme_active() {
        return get_stylesheet() === self::THEME_SLUG;
    }

    /**
     * Single warning for the missing theme. It is the only notice about this topic,
     * so the page editor must not add a second copy.
     */
    public function theme_notice() {
        if (self::theme_active()) return;
        if (!current_user_can('manage_options') && !$this->is_page_editor_screen()) return;
        echo '<div class="ss-notice ss-notice--warning" role="status"><p><strong>Vela：</strong>'
            . '当前主题不是 Vela Theme，页眉页脚、文章模板、归档模板不会生效；页面渲染引擎也会暂停输出页面代码，'
            . '前台改用 WordPress 正文，避免出现「Vela 片段 + 原主题外壳」的混合页。'
            . '「发布页面代码」与联合发布中的页面资源会被拒绝，切回 Vela Theme 后恢复。';
        if (current_user_can('manage_options')) {
            $label = self::is_theme_installed() ? '启用 Vela Theme' : '安装并启用 Vela Theme';
            $url = wp_nonce_url(admin_url('admin-post.php?action=vela_install_theme'), 'vela_install_theme');
            echo ' <a class="button button-primary" href="' . esc_url($url) . '">' . esc_html($label) . '</a>';
        } else {
            echo ' 请联系站点管理员启用 Vela Theme。';
        }
        echo '</p></div>';
    }

    /** The page editor, where a missing theme silently changes what the page shows. */
    private function is_page_editor_screen() {
        if (!function_exists('get_current_screen')) return false;
        $screen = get_current_screen();
        if (!$screen || $screen->base !== 'post' || $screen->post_type !== 'page') return false;
        $post_id = is_scalar($_GET['post'] ?? null) ? absint($_GET['post']) : 0;
        return $post_id ? current_user_can('edit_post', $post_id) : current_user_can('edit_pages');
    }

    public function install_theme() {
        if (!current_user_can('manage_options')) wp_die('权限不足');
        check_admin_referer('vela_install_theme');

        $result = self::install_shell_theme();
        $args = ['page' => self::SLUG];
        if (is_wp_error($result)) {
            $args['theme_error'] = rawurlencode($result->get_error_message());
        } else {
            $args['theme_ok'] = '1';
        }
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit;
    }

    public static function is_theme_installed() {
        return is_dir(trailingslashit(get_theme_root()) . self::THEME_SLUG);
    }

    public static function install_shell_theme() {
        $source = VELA_PATH . 'theme/' . self::THEME_SLUG;
        if (!is_dir($source)) {
            return new WP_Error('vela_theme_missing', '插件目录中缺少 Vela Theme 文件。');
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';
        if (!WP_Filesystem()) {
            return new WP_Error('vela_fs', '无法初始化文件系统，请检查 wp-content/themes 目录权限。');
        }

        global $wp_filesystem;
        $target = trailingslashit(get_theme_root()) . self::THEME_SLUG;

        if (!$wp_filesystem->is_dir($target)) {
            if (!$wp_filesystem->mkdir($target, FS_CHMOD_DIR)) {
                return new WP_Error('vela_mkdir', '无法创建主题目录：' . $target);
            }
        }

        $copied = copy_dir($source, $target);
        if (is_wp_error($copied)) return $copied;

        switch_theme(self::THEME_SLUG);
        return true;
    }

    public function save() {
        if (!Vela_Code_Releases::allowed('site')) wp_die('当前账号没有编辑完整模板代码的权限。');
        check_admin_referer('vela_site_save');

        $fields = array_keys(Vela_Site_Templates::defaults());
        $values = [];
        $posted = isset($_POST['ss']) && is_array($_POST['ss']) ? wp_unslash($_POST['ss']) : [];

        $error = '';
        foreach ($fields as $field) {
            if (!isset($posted[$field]) || !is_string($posted[$field])) $error = '模板提交不完整，请返回重新保存。';
            else $values[$field] = $posted[$field];
        }
        if (empty($_POST['vela_site_complete'])) $error = '模板提交不完整，请返回重新保存。';
        if (strlen(wp_json_encode($values)) > 16 * MB_IN_BYTES) $error = '模板总大小超过 16 MB，请减少资源后重试。';
        if (preg_match('~</style\b~i', $values['css'] ?? '') || preg_match('~</script\b~i', $values['js'] ?? '')) $error = '全局 CSS / JS 请填写纯代码，结束标签需要转义。';
        $revision = is_string($_POST['code_revision'] ?? null) ? wp_unslash($_POST['code_revision']) : '';
        $intent = is_string($_POST['code_intent'] ?? null) ? wp_unslash($_POST['code_intent']) : 'draft';
        $result = $error === '' ? Vela_Site_Templates::save($values, $revision) : new WP_Error('invalid_input', $error);
        $url = add_query_arg(['page'=>self::SLUG], admin_url('admin.php'));
        if (is_wp_error($result)) {
            set_transient('vela_site_failed_' . get_current_user_id(), ['values'=>$posted, 'revision'=>$revision, 'message'=>$result->get_error_message()], 1800);
            wp_safe_redirect(add_query_arg('code_error', '1', $url)); exit;
        }
        if ($intent === 'publish') {
            $result = Vela_Code_Releases::publish('site', Vela_Code_Releases::fallback('site'), $result['revision']);
            if (is_wp_error($result)) wp_die(esc_html($result->get_error_message()), '', ['back_link'=>true]);
        } elseif ($intent === 'preview') {
            $target = Vela_Code_Releases::safe_preview_target(wp_unslash($_POST['preview_target'] ?? ''), home_url('/'));
            wp_safe_redirect(Vela_Code_Releases::preview_url('site', Vela_Code_Releases::fallback('site'), $target)); exit;
        }
        delete_transient('vela_site_failed_' . get_current_user_id());
        wp_safe_redirect(add_query_arg('code_saved', $intent === 'publish' ? 'published' : 'draft', $url));
        exit;
    }

    private function tabs() {
        return [
            'structure' => [
                'label' => '全局结构',
                'icon'  => 'dashicons-editor-ul',
                'desc'  => '全站共用的页眉、页脚、弹窗。支持粘贴 MoRank HTML 与内联样式，重复的样式依赖会自动合并。',
                'fields' => [
                    'header_html' => [
                        'label' => '全局页眉',
                        'desc'  => '输出在 <body> 顶部，全站唯一。导航通过 {{nav}} 读取「外观 → 菜单」的 Primary Menu。',
                        'rows'  => 12,
                        'ph'    => ['site_name', 'home_url', 'nav', 'year', 'tagline'],
                    ],
                    'footer_html' => [
                        'label' => '全局页脚',
                        'desc'  => '输出在页面末尾。底部导航通过 {{footer_nav}} 读取 Footer Menu。',
                        'rows'  => 10,
                        'ph'    => ['site_name', 'home_url', 'footer_nav', 'year'],
                    ],
                    'modal_html' => [
                        'label' => '全局弹窗',
                        'desc'  => '留空则不输出。关闭逻辑、延迟、频率控制请写在内联 <script> 中。',
                        'rows'  => 12,
                        'ph'    => ['site_name', 'home_url'],
                    ],
                ],
            ],
            'single' => [
                'label' => '文章单页',
                'icon'  => 'dashicons-media-document',
                'desc'  => '文章详情页布局。正文只写标题、正文、标签等数据，后台写文章时不需要写样式。',
                'fields' => [
                    'single_template' => [
                        'label' => '文章单页模板',
                        'desc'  => '支持 MoRank 的 {{post_title}}、{{post_content}}、{{post_date}} 与图片地址 {{post_thumbnail}}。自动目录基于正文 h2/h3。',
                        'rows'  => 22,
                        'ph'    => ['title', 'content', 'excerpt', 'date', 'modified', 'author', 'author_url', 'permalink', 'featured_image', 'categories', 'tags', 'breadcrumb', 'toc', 'related', 'adjacent', 'post_title', 'post_content', 'post_date', 'post_thumbnail'],
                    ],
                    'card_template' => [
                        'label' => '文章卡片',
                        'desc'  => '用于归档列表与相关文章的单张卡片。',
                        'rows'  => 14,
                        'ph'    => ['permalink', 'title', 'excerpt', 'date', 'thumbnail', 'category'],
                    ],
                ],
            ],
            'archive' => [
                'label' => '博客列表',
                'icon'  => 'dashicons-list-view',
                'desc'  => '博客首页、分类、标签、搜索、作者、日期归档共用这一份列表模板。',
                'fields' => [
                    'archive_template' => [
                        'label' => '归档 / 列表模板',
                        'desc'  => '{{loop}} 输出文章卡片；{{pagination}} 输出分页。兼容 MoRank 的 {{blog_list}}，一次输出卡片网格和分页。',
                        'rows'  => 16,
                        'ph'    => ['archive_title', 'archive_description', 'loop', 'pagination', 'breadcrumb', 'result_count', 'search_query', 'blog_list'],
                    ],
                ],
            ],
            'e404' => [
                'label' => '404 页面',
                'icon'  => 'dashicons-dismiss',
                'desc'  => '访问不存在页面时显示。',
                'fields' => [
                    '404_template' => [
                        'label' => '404 模板',
                        'desc'  => '建议保留返回首页按钮。',
                        'rows'  => 10,
                        'ph'    => ['home_url', 'site_name', 'breadcrumb'],
                    ],
                ],
            ],
            'css' => [
                'label' => '全局样式',
                'icon'  => 'dashicons-art',
                'desc'  => '全站唯一一份 CSS。页面 HTML、文章、页眉页脚共用。改品牌色请只改 :root 里的 CSS 变量。',
                'fields' => [
                    'css' => [
                        'label' => '全局 CSS',
                        'desc'  => '输出在 <head> 内 <style id="vela-css"> 中。',
                        'rows'  => 30,
                        'ph'    => [],
                    ],
                ],
            ],
            'code' => [
                'label' => '附加代码',
                'icon'  => 'dashicons-editor-code',
                'desc'  => '统计、字体、客服、埋点等第三方代码。',
                'fields' => [
                    'head_html' => [
                        'label' => 'head 附加代码',
                        'desc'  => '输出在 </head> 之前。',
                        'rows'  => 8,
                        'ph'    => [],
                    ],
                    'body_end_html' => [
                        'label' => 'body 末尾附加代码',
                        'desc'  => '输出在 </body> 之前。',
                        'rows'  => 8,
                        'ph'    => [],
                    ],
                    'js' => ['label'=>'全局 JavaScript', 'desc'=>'填写纯 JavaScript，在全局末尾附加代码之后、页面 JS 之前输出。', 'rows'=>12, 'ph'=>[]],
                ],
            ],
        ];
    }

    private function field($key, $cfg) {
        $fallback = Vela_Code_Releases::fallback('site');
        $draft = Vela_Code_Releases::data('site', $fallback, true);
        $failed = !empty($_GET['code_error']) ? get_transient('vela_site_failed_' . get_current_user_id()) : false;
        $value = $failed && is_string($failed['values'][$key] ?? null) ? $failed['values'][$key] : ($draft[$key] ?? '');
        $defaults = Vela_Site_Templates::defaults();
        $is_default = isset($defaults[$key]) && $value === (string) $defaults[$key];
        ?>
        <div class="ss-card bg-white border border-slate-200 rounded-xl p-5 mb-4" data-key="<?php echo esc_attr($key); ?>">
            <div class="vela-template-field-head">
                <div class="vela-template-field-copy">
                    <label for="ss-template-<?php echo esc_attr($key); ?>" class="text-[15px] font-semibold text-slate-800"><strong><?php echo esc_html($cfg['label']); ?></strong></label>
                    <p class="text-[13px] text-slate-500 leading-relaxed mt-1 mb-0"><?php echo esc_html($cfg['desc']); ?></p>
                </div>
                <div class="vela-template-field-actions">
                    <span class="text-[12px] font-semibold px-2.5 py-1 rounded-full <?php echo $is_default ? 'bg-slate-100 text-slate-500' : 'bg-blue-50 text-blue-700'; ?>">
                        <?php echo $is_default ? '默认' : '已自定义'; ?>
                    </span>
                    <button type="button" class="ss-button" data-key="<?php echo esc_attr($key); ?>">恢复默认</button>
                </div>
            </div>
            <?php if (!empty($cfg['ph'])) : ?>
                <div class="flex flex-wrap gap-1.5 mb-3">
                    <?php foreach ($cfg['ph'] as $ph) : ?>
                        <code class="text-[12px] bg-blue-50 text-blue-700 border border-blue-100 px-2 py-0.5 rounded-md">{{<?php echo esc_html($ph); ?>}}</code>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <textarea
                id="ss-template-<?php echo esc_attr($key); ?>"
                name="ss[<?php echo esc_attr($key); ?>]"
                rows="<?php echo (int) $cfg['rows']; ?>"
                spellcheck="false"
                class="ss-editor w-full font-mono"
                style="min-height:120px;tab-size:2"><?php echo esc_textarea($value); ?></textarea>
        </div>
        <?php
    }

    public function render() {
        if (!current_user_can('manage_options')) wp_die('权限不足');

        $tabs = $this->tabs();
        $active = get_stylesheet() === self::THEME_SLUG;
        $installed = self::is_theme_installed();
        $install_url = wp_nonce_url(admin_url('admin-post.php?action=vela_install_theme'), 'vela_install_theme');
        $defaults_json = wp_json_encode(Vela_Site_Templates::defaults());
        $tab_ids = array_keys($tabs);
        $fallback = Vela_Code_Releases::fallback('site');
        $state = Vela_Code_Releases::state('site', $fallback);
        $failed = !empty($_GET['code_error']) ? get_transient('vela_site_failed_' . get_current_user_id()) : false;
        $site_managed = class_exists('Vela_Site_Releases') && Vela_Site_Releases::manages('site');

        Vela_Admin_UI::head();
        Vela_Admin_UI::open();
        Vela_Admin_UI::page_header('站点模板', '页眉、页脚、弹窗、文章单页、博客列表、404、全局样式');
        ?>
        <style>
        .ss-admin .ss-editor:focus{box-shadow:0 0 0 3px rgba(37,99,235,.25);outline:none}
        .vela-site-icon-preview{display:flex;flex-wrap:wrap;align-items:center;gap:12px;margin:16px 0}.vela-site-icon-tile{display:flex;align-items:center;justify-content:center;width:80px;height:80px;flex:0 0 80px;border:1px solid #dbe3ef;border-radius:12px;background:#f8fafc}.vela-site-icon-tile img{object-fit:contain}.vela-site-icon-tile .dashicons{font-size:32px;width:32px;height:32px;color:#94a3b8}.vela-site-icon-tab{display:flex;align-items:center;gap:8px;min-width:0;max-width:100%;flex:1 1 140px;padding:10px 12px;border:1px solid #dbe3ef;border-radius:8px;background:#f8fafc;font-size:12px;color:#475569}.vela-site-icon-tab img{flex-shrink:0;object-fit:contain}.vela-site-icon-tab>span:last-child{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.vela-site-icon-actions{display:flex;flex-wrap:wrap;gap:8px}#vela-site-icon [hidden]{display:none!important}
        </style>
        <style>
        .vela-template-field-head{display:flex;align-items:flex-start;justify-content:space-between;gap:16px;margin-bottom:12px}
        .vela-template-field-copy{flex:1 1 auto;min-width:0}
        .vela-template-field-actions{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
        @media(max-width:782px){.vela-template-field-head{flex-direction:column;gap:10px}.vela-template-field-actions{width:100%}}
        </style>
        <div class="<?php echo esc_attr(Vela_Admin_UI::WIDTH); ?>">

            <?php if ($failed) : ?><div class="ss-notice ss-notice--error" role="alert"><p><?php echo esc_html($failed['message']); ?> 当前提交已暂存，请复制修改后<a href="<?php echo esc_url(admin_url('admin.php?page=' . self::SLUG)); ?>">重新加载当前版本</a>。</p></div><?php endif; ?>
            <?php if (!empty($_GET['code_saved'])) : ?><div class="ss-notice ss-notice--success" role="status"><p><?php echo $_GET['code_saved'] === 'published' ? '站点模板已发布。' : '站点模板草稿已保存，正式网站未改变。'; ?></p></div><?php endif; ?>
            <?php if (!empty($_GET['code_restored'])) : ?><div class="ss-notice ss-notice--success" role="status"><p>所选版本已载入草稿，请预览后发布。</p></div><?php endif; ?>

            <?php if (isset($_GET['updated'])) : ?>
                <div class="ss-notice ss-notice--success" role="status">模板已保存。</div>
            <?php endif; ?>
            <?php if (isset($_GET['theme_ok'])) : ?>
                <div class="ss-notice ss-notice--success" role="status">Vela Theme 已安装并启用。</div>
            <?php endif; ?>
            <?php if (isset($_GET['theme_error'])) : ?>
                <div class="ss-notice ss-notice--error" role="alert">主题安装失败：<?php echo esc_html(rawurldecode((string) $_GET['theme_error'])); ?></div>
            <?php endif; ?>

            <div class="vela-mobile-save-dock" role="group" aria-label="站点模板快速保存">
                <button type="submit" form="ss-site-form" name="code_intent" value="draft" class="ss-button">保存草稿</button>
                <button type="submit" form="ss-site-form" name="code_intent" value="preview" class="ss-button">预览草稿</button>
                <?php if ($site_managed) : ?>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=vela-releases')); ?>" class="ss-button ss-button-primary">联合发布</a>
                <?php else : ?>
                    <button type="submit" form="ss-site-form" name="code_intent" value="publish" class="ss-button ss-button-primary">发布模板</button>
                <?php endif; ?>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-[1fr_240px] gap-6 items-start">

                <!-- 主编辑区 -->
                <form id="ss-site-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="min-w-0">
                    <input type="hidden" name="action" value="vela_site_save">
                    <input type="hidden" name="code_revision" value="<?php echo esc_attr($failed ? $failed['revision'] : $state['revision']); ?>">
                    <?php wp_nonce_field('vela_site_save'); ?>

                    <nav class="ss-tabs" role="tablist" aria-label="模板分类">
                        <?php $first = true; foreach ($tabs as $id => $tab) : ?>
                            <button type="button" role="tab" id="ss-site-tab-<?php echo esc_attr($id); ?>" aria-controls="ss-site-panel-<?php echo esc_attr($id); ?>" aria-selected="<?php echo $first ? 'true' : 'false'; ?>" tabindex="<?php echo $first ? '0' : '-1'; ?>" class="ss-tab" data-tab="<?php echo esc_attr($id); ?>">
                                <span class="dashicons <?php echo esc_attr($tab['icon']); ?> text-base"></span><?php echo esc_html($tab['label']); ?>
                            </button>
                        <?php $first = false; endforeach; ?>
                    </nav>

                    <?php $first = true; foreach ($tabs as $id => $tab) : ?>
                        <section id="ss-site-panel-<?php echo esc_attr($id); ?>" role="tabpanel" aria-labelledby="ss-site-tab-<?php echo esc_attr($id); ?>" class="ss-panel <?php echo $first ? '' : 'hidden'; ?>" data-panel="<?php echo esc_attr($id); ?>">
                            <div class="flex gap-3 items-start bg-slate-50 border border-slate-200 rounded-xl px-5 py-4 mb-4 text-[13px] text-slate-600 leading-relaxed">
                                <span class="dashicons dashicons-info-outline text-blue-600 text-xl mt-0.5"></span>
                                <span><?php echo esc_html($tab['desc']); ?></span>
                            </div>
                            <?php foreach ($tab['fields'] as $key => $cfg) $this->field($key, $cfg); ?>
                        </section>
                    <?php $first = false; endforeach; ?>
                    <input type="hidden" name="vela_site_complete" value="1">
                </form>

                <!-- 右侧栏 -->
                <aside class="vela-site-sidebar space-y-4 lg:sticky lg:top-6">

                    <div class="ss-card vela-site-save-card bg-white border border-slate-200 p-6">
                        <button type="submit" form="ss-site-form" name="code_intent" value="draft" class="ss-button w-full">保存全部草稿</button>
                        <label class="ss-field-help">预览网址<input type="url" name="preview_target" form="ss-site-form" value="<?php echo esc_url(home_url('/')); ?>" class="widefat"></label>
                        <button type="submit" form="ss-site-form" name="code_intent" value="preview" class="ss-button w-full">保存并预览草稿</button>
                        <?php if ($site_managed) : ?>
                            <p class="ss-notice ss-notice--info" role="status">全局模板由当前 Site Release 管理，请在<a href="<?php echo esc_url(admin_url('admin.php?page=vela-releases')); ?>">联合发布</a>操作。</p>
                        <?php else : ?>
                            <button type="submit" form="ss-site-form" name="code_intent" value="publish" class="ss-button ss-button-primary w-full">发布全部模板</button>
                            <p class="text-[12px] text-slate-500 m-0 mt-2.5 text-center">发布包含页眉、页脚、模板及全局资源</p>
                        <?php endif; ?>
                    </div>
                    <?php Vela_Code_Releases::controls('site', $fallback, admin_url('admin.php?page=' . self::SLUG)); ?>

                    <?php $this->site_icon_card(); ?>

                    <div class="rounded-xl p-6 border <?php echo $active ? 'border-emerald-200 bg-emerald-50' : 'border-slate-200 bg-white'; ?>">
                        <img src="<?php echo esc_url(VELA_URL . 'theme/vela-shell/screenshot.png?ver=' . VELA_VERSION); ?>" alt="Vela Theme 双帆 Logo 预览" width="1200" height="900" style="display:block;width:100%;height:auto;border-radius:10px;margin-bottom:16px">
                        <div class="flex items-center justify-between gap-2 mb-2">
                            <h2 class="text-[18px] font-bold text-slate-800 m-0">Vela Theme</h2>
                            <span class="inline-flex items-center gap-1.5 text-[12px] font-semibold px-2.5 py-1 rounded-full <?php echo $active ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-700'; ?>">
                                <span class="w-1.5 h-1.5 rounded-full <?php echo $active ? 'bg-emerald-500' : 'bg-amber-500'; ?>"></span>
                                <?php echo $active ? '已启用' : ($installed ? '未启用' : '未安装'); ?>
                            </span>
                        </div>
                        <p class="text-[13px] text-slate-600 leading-relaxed m-0 mb-4">不含任何样式，只输出文档骨架，所有内容都由本插件渲染。</p>
                        <a href="<?php echo esc_url($install_url); ?>" class="ss-button w-full <?php echo $active ? '' : 'ss-button-primary'; ?>">
                            <?php echo $installed ? '重新安装 / 启用' : '安装并启用'; ?>
                        </a>
                    </div>

                    <?php $first = true; foreach ($tabs as $id => $tab) :
                        $all_ph = [];
                        foreach ($tab['fields'] as $cfg) foreach ((array) $cfg['ph'] as $ph) $all_ph[$ph] = true;
                        if (!$all_ph) { $first = false; continue; } ?>
                        <div class="ss-side-panel <?php echo $first ? '' : 'hidden'; ?> bg-white border border-slate-200 rounded-2xl px-5 py-5" data-side="<?php echo esc_attr($id); ?>">
                            <h3 class="text-[13px] font-bold text-slate-800 m-0 mb-1">「<?php echo esc_html($tab['label']); ?>」占位符</h3>
                            <p class="text-[12px] text-slate-500 m-0 mb-3">点击复制，粘贴到左侧模板中使用。</p>
                            <div class="flex flex-wrap gap-1.5">
                                <?php foreach (array_keys($all_ph) as $ph) : ?>
                                    <button type="button" class="ss-copy-ph text-[12px] font-mono bg-blue-50 text-blue-700 border border-blue-100 px-2.5 py-1 rounded-md hover:bg-blue-100 transition" data-ph="{{<?php echo esc_attr($ph); ?>}}">{{<?php echo esc_html($ph); ?>}}</button>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php $first = false; endforeach; ?>

                    <div class="ss-card bg-white border border-slate-200 rounded-2xl px-5 py-5">
                        <h3 class="text-[13px] font-bold text-slate-800 m-0 mb-2.5">模板语法</h3>
                        <div class="space-y-2 text-[12px] text-slate-600 leading-relaxed">
                            <div><code class="bg-slate-100 px-1.5 py-0.5 rounded font-mono">{{site_name}}</code> 输出变量</div>
                            <div><code class="bg-slate-100 px-1.5 py-0.5 rounded font-mono">{{#if x}}...{{/if}}</code> 非空时输出</div>
                            <div><code class="bg-slate-100 px-1.5 py-0.5 rounded font-mono">{{#unless x}}...{{/unless}}</code> 为空时输出</div>
                            <div class="text-slate-500">未知占位符输出空字符串；if / unless 条件支持嵌套，请成对闭合。</div>
                        </div>
                    </div>

                    <div class="bg-slate-50 border border-slate-200 rounded-xl p-6">
                        <h3 class="text-[15px] font-bold text-slate-800 m-0 mb-2">说明</h3>
                        <p class="text-[12px] text-slate-600 leading-relaxed m-0">页面正文由「页面渲染引擎」原样直出。「恢复默认」只改编辑框，正式网站在发布后更新。预览网址可填写本网站的文章、产品或列表页，检查对应模板。</p>
                    </div>
                </aside>
            </div>
        </div>

        <script>
        (function () {
            'use strict';
            var defaults = <?php echo $defaults_json; ?>;
            var tabs = document.querySelectorAll('.ss-tab');
            var panels = document.querySelectorAll('.ss-panel');
            var sides = document.querySelectorAll('.ss-side-panel');

            function activate(id) {
                tabs.forEach(function (t) {
                    var on = t.getAttribute('data-tab') === id;
                    t.setAttribute('aria-selected', String(on));
                    t.setAttribute('tabindex', on ? '0' : '-1');
                    t.classList.toggle('bg-blue-600', on);
                    t.classList.toggle('text-white', on);
                    t.classList.toggle('text-slate-600', !on);
                });
                panels.forEach(function (p) { p.classList.toggle('hidden', p.getAttribute('data-panel') !== id); });
                sides.forEach(function (p) { p.classList.toggle('hidden', p.getAttribute('data-side') !== id); });
                if (history.replaceState) history.replaceState(null, '', '#' + id);
            }

            tabs.forEach(function (t) {
                t.addEventListener('click', function () { activate(t.getAttribute('data-tab')); });
                t.addEventListener('keydown', function (e) {
                    if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
                    e.preventDefault();
                    var list = Array.prototype.slice.call(tabs);
                    var i = list.indexOf(t);
                    i = e.key === 'ArrowRight' ? (i + 1) % list.length : (i - 1 + list.length) % list.length;
                    list[i].focus();
                    activate(list[i].getAttribute('data-tab'));
                });
            });

            var hash = (location.hash || '').replace('#', '');
            if (hash && document.querySelector('[data-panel="' + hash + '"]')) activate(hash);

            document.querySelectorAll('.ss-copy-ph').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    var text = btn.getAttribute('data-ph');
                    if (navigator.clipboard) navigator.clipboard.writeText(text);
                    var old = btn.textContent;
                    btn.textContent = '已复制';
                    setTimeout(function () { btn.textContent = old; }, 900);
                });
            });

            document.querySelectorAll('.ss-admin button[data-key]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    var key = btn.getAttribute('data-key');
                    var box = document.querySelector('.ss-admin [data-key="' + key + '"] textarea');
                    if (!box || !(key in defaults)) return;
                    if (!window.confirm('恢复「' + key + '」为默认内容？当前编辑器内容会被替换，仍需点击保存。')) return;
                    box.value = defaults[key];
                    box.dispatchEvent(new Event('input', {bubbles:true}));
                });
            });
            var form = document.getElementById('ss-site-form');
            var dirty = false;
            form.addEventListener('input', function () { dirty = true; });
            form.addEventListener('submit', function () { dirty = false; });
            window.addEventListener('beforeunload', function (event) { if (dirty) { event.preventDefault(); event.returnValue = ''; } });
        })();
        </script>
        <?php
        Vela_Admin_UI::close();
    }
}
