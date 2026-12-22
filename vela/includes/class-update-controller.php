<?php
if (!defined('ABSPATH')) exit;

final class Vela_Update_Controller {

    const OPTION = 'vela_update_control';
    const RELEASE_TRANSIENT = 'vela_github_latest_release';
    const RELEASE_FAILURE_TRANSIENT = 'vela_github_latest_release_unavailable';
    const RELEASE_API = 'https://api.github.com/repos/nsfw404/Vela/releases/latest';
    const RELEASE_HOST = 'api.github.com';
    const DOWNLOAD_HOST = 'github.com';
    const PLUGIN_FILE = 'vela/vela.php';

    public function __construct() {
        add_action('admin_menu', [$this, 'menu'], 6);
        add_action('admin_post_vela_update_control', [$this, 'save_settings']);
        add_action('admin_post_vela_github_update_check', [$this, 'check_github_update']);
        add_action('admin_post_vela_categories_control', [$this, 'save_categories']);
        add_action('admin_post_vela_mail_provider_control', [$this, 'save_mail_provider']);
        add_action('admin_post_vela_feature_control', [$this, 'save_feature']);

        // 清空 WordPress 已缓存的更新对象。
        add_filter('site_transient_update_plugins', [$this, 'filter_plugins']);
        add_filter('site_transient_update_themes', [$this, 'filter_themes']);
        add_filter('site_transient_update_core', [$this, 'filter_core']);
        add_filter('site_transient_update_translations', [$this, 'filter_translations']);
        add_filter('pre_set_site_transient_update_plugins', [$this, 'filter_plugins']);
        add_filter('pre_set_site_transient_update_themes', [$this, 'filter_themes']);
        add_filter('pre_set_site_transient_update_core', [$this, 'filter_core']);
        add_filter('pre_set_site_transient_update_translations', [$this, 'filter_translations']);
        add_filter('plugins_api', [$this, 'plugin_information'], 10, 3);
        add_filter('upgrader_pre_download', [$this, 'verified_download'], 10, 3);

        // 二次保险：即使缓存被其他插件恢复，也不允许自动更新。
        add_filter('auto_update_plugin', [$this, 'disable_plugin'], 10, 2);
        add_filter('auto_update_theme', [$this, 'disable_theme'], 10, 2);
        add_filter('auto_update_core', [$this, 'disable_core'], 10, 2);
        add_filter('auto_update_translation', [$this, 'disable_translation'], 10, 2);
        add_filter('send_core_update_notification_email', [$this, 'disable_core_email'], 10, 2);
    }

    private function settings() {
        return wp_parse_args((array) get_option(self::OPTION, []), [
            'plugins' => false,
            'themes' => false,
            'core' => false,
            'translations' => false,
        ]);
    }

    public function menu() {
        add_submenu_page('vela', '站点功能开关', '功能开关', Vela_Capabilities::MANAGE, 'vela-updates', [$this, 'render_page']);
        add_submenu_page('vela', '检测更新', '检测更新', Vela_Capabilities::MANAGE, 'vela-check-updates', [$this, 'render_update_page']);
    }

    public function render_page() {
        if (!Vela_Capabilities::can_manage()) wp_die('权限不足');
        $wordpress = isset($_GET['tab']) && $_GET['tab'] === 'wordpress';
        Vela_Admin_UI::head(); Vela_Admin_UI::open();
        Vela_Admin_UI::page_header('功能开关', '插件功能与 WordPress 功能独立管理');
        echo '<div class="' . esc_attr(Vela_Admin_UI::WIDTH) . '"><nav class="ss-tabs" aria-label="功能分组">';
        foreach (['plugin'=>'插件功能','wordpress'=>'WordPress 功能'] as $tab=>$label) echo '<a class="ss-tab" href="' . esc_url(admin_url('admin.php?page=vela-updates&tab=' . $tab)) . '"' . (($wordpress ? 'wordpress' : 'plugin') === $tab ? ' aria-current="page"' : '') . '>' . esc_html($label) . '</a>';
        echo '</nav>';
        if ($wordpress) $this->render_wordpress_controls(); else $this->render_plugin_controls();
        echo '</div>'; Vela_Admin_UI::close();
    }

    public function render_update_page() {
        if (!Vela_Capabilities::can_manage()) wp_die('权限不足');
        Vela_Admin_UI::head(); Vela_Admin_UI::open();
        Vela_Admin_UI::page_header('检测更新', '手动检测 Vela 是否有可用更新');
        echo '<div class="' . esc_attr(Vela_Admin_UI::WIDTH) . '"><section class="ss-card"><div class="ss-card-header"><h2>Vela 更新</h2><p>检测 Vela 是否有新版本；如有可用更新，可在 WordPress「插件」页面查看并安装。</p></div><div class="ss-card-body">';
        if (isset($_GET['update_checked'])) echo '<p role="status">已完成 Vela 更新检测；如有新版本，请在「插件」页面查看并安装。</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="vela_github_update_check">';
        wp_nonce_field('vela_github_update_check');
        echo '<button type="submit" class="ss-button ss-button-primary">检测 Vela 更新</button></form><p class="ss-field-help">仅检测更新，不会自动安装或开启自动更新。</p></div></section></div>';
        Vela_Admin_UI::close();
    }

    private function render_plugin_controls() {
        echo '<p>这里管理模块总开关，具体设置中管理子功能。两处共用配置；点击总开关立即保存，关闭保留数据及子功能选择。</p>';
        if (isset($_GET['feature_saved'])) echo '<div class="ss-notice ss-notice--success" role="status"><p>模块开关已保存，相关任务与缓存已同步。</p></div>';
        echo '<div class="vela-feature-grid">';
        foreach (Vela_Features::definitions() as $key=>$card) {
            $on = Vela_Features::saved($key);
            echo '<section class="ss-card"><div class="ss-card-body"><h3>' . esc_html($card[0]) . '</h3><p>' . esc_html($card[2]) . '</p><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="vela_feature_control"><input type="hidden" name="feature" value="' . esc_attr($key) . '"><input type="hidden" name="enabled" value="' . ($on ? '0' : '1') . '">';
            wp_nonce_field('vela_feature_control'); Vela_Admin_UI::action_toggle($card[0] . '总开关', $on);
            echo '</form>'; Vela_Features::notice($key);
            echo '<a class="ss-button" href="' . esc_url(admin_url('admin.php?page=' . $card[1])) . '">子功能与设置</a></div></section>';
        }
        echo '<section class="ss-card"><div class="ss-card-body"><h3>内容类型</h3><p>每个栏目分别配置公开访问与独立分类。变更会影响已有网址，需在具体栏目中核对后保存。</p><a class="ss-button" href="' . esc_url(admin_url('admin.php?page=vela-content')) . '">管理内容类型</a></div></section></div><p class="ss-field-help">互斥检测覆盖已知插件；页面缓存、对象缓存与 CDN 属于不同层次，可以按实际需要共存。独立工具的清理仍需分别管理。</p>';
    }

    public function save_feature() {
        if (!Vela_Capabilities::can_manage()) wp_die('权限不足');
        check_admin_referer('vela_feature_control');
        $key = $_POST['feature'] ?? null; $value = $_POST['enabled'] ?? null;
        if (!is_string($key) || !isset(Vela_Features::definitions()[$key]) || !is_string($value) || !in_array($value, ['0','1'], true)) wp_die('模块开关参数无效');
        if (!Vela_Features::set($key, $value === '1')) wp_die('开关保存失败，原设置保留。');
        Vela_Features::reconcile();
        wp_safe_redirect(add_query_arg(['page'=>'vela-updates','tab'=>'plugin','feature_saved'=>'1'], admin_url('admin.php'))); exit;
    }

    private function render_wordpress_controls() {
        echo '<p>此分组控制 WordPress 原生评论、文章分类与更新行为。Vela 的内容分类、SEO 和邮件开关在「插件功能」中管理。</p><div class="vela-feature-grid">';
        $items = [
            ['comments', '站点评论', Vela_Comments_Controller::enabled(), '关闭后停止接收并隐藏前台评论，已有评论保留；开启后遵循 WordPress 讨论设置。'],
            ['categories', '文章分类', Vela_Site_Templates::categories_enabled(), '关闭原生文章分类入口、归档及前台分类显示，已有归属保留；不影响 Vela 自定义内容的独立分类。'],
        ];
        foreach ($items as $item) {
            echo '<section class="ss-card"><div class="ss-card-body"><h3>' . esc_html($item[1]) . '</h3><p>' . esc_html($item[3]) . '</p>';
            if (isset($_GET[$item[0] . '_updated'])) echo '<p role="status">开关已保存。</p>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="vela_' . esc_attr($item[0]) . '_control"><input type="hidden" name="' . esc_attr($item[0]) . '_enabled" value="' . ($item[2] ? '0' : '1') . '">';
            wp_nonce_field('vela_' . $item[0] . '_control'); Vela_Admin_UI::action_toggle($item[1],$item[2]);
            echo '</form><p class="ss-field-help">点击开关立即保存。</p></div></section>';
        }
        echo '</div><section class="ss-card"><div class="ss-card-header"><h2>Vela GitHub 更新</h2><p>只检查 nsfw404/Vela 的 GitHub 正式 Release；WordPress 原生更新页会显示可安装的新版本，下载前会校验 Release asset SHA256。</p></div><div class="ss-card-body">';
        if (isset($_GET['github_checked'])) echo '<p role="status">已请求 GitHub Release 检查；请打开「插件」页查看可用更新。</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="vela_github_update_check">';
        wp_nonce_field('vela_github_update_check');
        echo '<button type="submit" class="ss-button">立即检查 GitHub 更新</button></form><p class="ss-field-help">不会启用自动更新，不会读取或发送本站凭据；GitHub 不可用时保留当前版本并显示 WordPress 原生更新结果。</p></div></section><section class="ss-card"><div class="ss-card-header"><h2>WordPress 更新屏蔽</h2><p>开启代表屏蔽该类更新检测与自动更新；保存后生效。</p></div><div class="ss-card-body">';
        if (isset($_GET['updated'])) echo '<p role="status">更新控制已保存。</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="vela_update_control">';
        wp_nonce_field('vela_update_control'); $settings = $this->settings();
        foreach (['plugins'=>'屏蔽插件更新','themes'=>'屏蔽主题更新','core'=>'屏蔽 WordPress 核心更新','translations'=>'屏蔽翻译包更新'] as $key=>$label) Vela_Admin_UI::toggle($key,$label,!empty($settings[$key]));
        echo '<button type="submit" class="ss-button ss-button-primary">保存更新控制</button></form></div></section>';
    }

    public function save_categories() {
        if (!Vela_Capabilities::can_manage()) wp_die('权限不足');
        check_admin_referer('vela_categories_control');

        $enabled = isset($_POST['categories_enabled']) ? wp_unslash($_POST['categories_enabled']) : null;
        if (!is_string($enabled) || !in_array($enabled, ['0', '1'], true)) {
            wp_die('文章分类开关参数无效');
        }
        // Explicit strings persist the first disable and make repeated requests safe.
        if (get_option(Vela_Site_Templates::CATEGORIES_OPTION, null) !== $enabled && !update_option(Vela_Site_Templates::CATEGORIES_OPTION, $enabled, false)) wp_die('文章分类开关保存失败，原设置保留。');
        wp_safe_redirect(add_query_arg(['page' => 'vela-updates', 'tab'=>'wordpress', 'categories_updated' => '1'], admin_url('admin.php')));
        exit;
    }

    public function save_mail_provider() {
        if (!Vela_Capabilities::can_manage()) wp_die('权限不足');
        check_admin_referer('vela_mail_provider_control');
        $enabled = isset($_POST['mail_provider_enabled']) ? wp_unslash($_POST['mail_provider_enabled']) : null;
        if (!is_string($enabled) || !in_array($enabled, ['0', '1'], true)) wp_die('邮件服务商开关参数无效');
        if (get_option(Vela_Inquiry_Mail_Settings::ENABLED_OPTION, null) !== $enabled && !update_option(Vela_Inquiry_Mail_Settings::ENABLED_OPTION, $enabled, false)) wp_die('邮件服务商开关保存失败，原设置保留。');
        $args = ['page'=>'vela-updates', 'mail_provider_updated'=>'1'];
        if (isset($_POST['return_to']) && $_POST['return_to'] === 'inquiry') $args = ['page'=>'vela-inquiry', 'tab'=>'settings', 'mail_provider_updated'=>'1'];
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit;
    }

    public function save_settings() {
        if (!Vela_Capabilities::can_manage()) wp_die('权限不足');
        if (!isset($_POST['_wpnonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'])), 'vela_update_control')) wp_die('Nonce 校验失败');

        $value = [
            'plugins' => !empty($_POST['plugins']),
            'themes' => !empty($_POST['themes']),
            'core' => !empty($_POST['core']),
            'translations' => !empty($_POST['translations']),
        ];
        if (get_option(self::OPTION, []) !== $value && !update_option(self::OPTION, $value, false)) wp_die('更新控制保存失败，原设置保留。');

        // 立即清空已有更新缓存。
        delete_site_transient('update_plugins');
        delete_site_transient('update_themes');
        delete_site_transient('update_core');
        delete_site_transient('update_translations');

        wp_safe_redirect(add_query_arg(['updated' => '1'], wp_get_referer() ?: admin_url('admin.php?page=vela-updates')));
        exit;
    }

    public function check_github_update() {
        if (!Vela_Capabilities::can_manage()) wp_die('权限不足');
        check_admin_referer('vela_github_update_check');
        delete_site_transient(self::RELEASE_TRANSIENT);
        delete_site_transient('update_plugins');
        delete_site_transient(self::RELEASE_FAILURE_TRANSIENT);
        if (function_exists('wp_update_plugins')) wp_update_plugins();
        wp_safe_redirect(add_query_arg(['page'=>'vela-check-updates', 'update_checked'=>'1'], admin_url('admin.php')));
        exit;
    }

    public function filter_plugins($transient) {
        if ($this->settings()['plugins'] && is_object($transient)) {
            $transient->response = [];
            return $transient;
        }
        if (is_object($transient)) {
            $release = $this->latest_release();
            if (is_array($release) && version_compare($release['version'], VELA_VERSION, '>')) {
                $item = (object) [
                    'id' => 'https://github.com/nsfw404/Vela',
                    'slug' => 'vela',
                    'plugin' => self::PLUGIN_FILE,
                    'new_version' => $release['version'],
                    'url' => $release['html_url'],
                    'package' => $release['package'],
                    'tested' => get_bloginfo('version'),
                    'requires' => '6.0',
                    'requires_php' => '8.0',
                    'icons' => [],
                ];
                $transient->response[self::PLUGIN_FILE] = $item;
            }
        }
        return $transient;
    }

    public function plugin_information($result, $action, $args) {
        if ($action !== 'plugin_information' || !is_object($args) || ($args->slug ?? '') !== 'vela') return $result;
        $release = $this->latest_release();
        if (!is_array($release)) return $result;
        return (object) [
            'name' => 'Vela', 'slug' => 'vela', 'version' => $release['version'],
            'author' => '<a href="https://github.com/nsfw404">林凌</a>',
            'homepage' => 'https://github.com/nsfw404/Vela', 'requires' => '6.0', 'requires_php' => '8.0',
            'last_updated' => $release['published_at'], 'download_link' => $release['package'],
            'sections' => ['description'=>'Vela 官方 GitHub Release。', 'changelog'=>nl2br(esc_html($release['body']))],
            'icons' => [],
        ];
    }

    public function verified_download($reply, $package, $upgrader) {
        if (!is_string($package)) return $reply;
        $parts = wp_parse_url($package);
        if (!$parts || ($parts['scheme'] ?? '') !== 'https' || strtolower($parts['host'] ?? '') !== self::DOWNLOAD_HOST
            || !preg_match('~\A/nsfw404/Vela/releases/download/v[0-9]+\.[0-9]+\.[0-9]+/vela-[0-9]+\.[0-9]+\.[0-9]+\.zip\z~D', $parts['path'] ?? '')) return $reply;
        $release = $this->latest_release();
        if (!is_array($release) || $package !== $release['package']) {
            return new WP_Error('vela_update_release_changed', 'GitHub 上的 Vela Release 已变化或无法验证；请重新检查插件更新后再试。');
        }
        if (!function_exists('download_url')) return new WP_Error('vela_update_download', 'WordPress 下载组件不可用，无法校验 Vela 更新包。');
        $file = download_url($package, 30);
        if (is_wp_error($file)) return $file;
        $hash = hash_file('sha256', $file);
        if (!is_string($hash) || !hash_equals($release['digest'], strtolower($hash))) {
            @unlink($file);
            return new WP_Error('vela_update_digest', 'Vela 更新包 SHA256 与 GitHub Release 不一致，已拒绝安装。');
        }
        return $file;
    }

    private function latest_release() {
        $cached = get_site_transient(self::RELEASE_TRANSIENT);
        if (is_array($cached) && !empty($cached['version']) && !empty($cached['package'])) return $cached;
        if (get_site_transient(self::RELEASE_FAILURE_TRANSIENT)) return false;
        $response = wp_safe_remote_get(self::RELEASE_API, [
            'headers'=>['Accept'=>'application/vnd.github+json', 'User-Agent'=>'Vela-WordPress-Update/'.VELA_VERSION],
            'timeout'=>10, 'redirection'=>0, 'limit_response_size'=>1024 * 1024,
        ]);
        if (is_wp_error($response) || (int)wp_remote_retrieve_response_code($response) !== 200) {
            set_site_transient(self::RELEASE_FAILURE_TRANSIENT, 1, 5 * MINUTE_IN_SECONDS);
            return false;
        }
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($data) || !empty($data['draft']) || !empty($data['prerelease'])) {
            set_site_transient(self::RELEASE_FAILURE_TRANSIENT, 1, 5 * MINUTE_IN_SECONDS);
            return false;
        }
        $tag = is_string($data['tag_name'] ?? null) ? $data['tag_name'] : '';
        if (!preg_match('/^v(\d+\.\d+\.\d+)$/D', $tag, $match)) {
            set_site_transient(self::RELEASE_FAILURE_TRANSIENT, 1, 5 * MINUTE_IN_SECONDS);
            return false;
        }
        $version = $match[1]; $asset = null;
        foreach ((array)($data['assets'] ?? []) as $candidate) {
            if (is_array($candidate) && ($candidate['name'] ?? '') === 'vela-' . $version . '.zip') { $asset = $candidate; break; }
        }
        $package = is_array($asset) && is_string($asset['browser_download_url'] ?? null) ? $asset['browser_download_url'] : '';
        $digest = is_array($asset) && is_string($asset['digest'] ?? null) ? strtolower($asset['digest']) : '';
        $parts = wp_parse_url($package);
        $expected_path = '/nsfw404/Vela/releases/download/' . rawurlencode($tag) . '/vela-' . $version . '.zip';
        if (!$parts || ($parts['scheme'] ?? '') !== 'https' || strtolower($parts['host'] ?? '') !== self::DOWNLOAD_HOST
            || ($parts['path'] ?? '') !== $expected_path || !preg_match('/^sha256:[a-f0-9]{64}$/', $digest)) {
            set_site_transient(self::RELEASE_FAILURE_TRANSIENT, 1, 5 * MINUTE_IN_SECONDS);
            return false;
        }
        $release = [
            'version'=>$version, 'package'=>$package, 'digest'=>substr($digest, 7),
            'html_url'=>is_string($data['html_url'] ?? null) ? $data['html_url'] : 'https://github.com/nsfw404/Vela/releases/tag/' . rawurlencode($tag),
            'published_at'=>is_string($data['published_at'] ?? null) ? $data['published_at'] : '',
            'body'=>is_string($data['body'] ?? null) ? $data['body'] : '',
        ];
        delete_site_transient(self::RELEASE_FAILURE_TRANSIENT);
        set_site_transient(self::RELEASE_TRANSIENT, $release, 12 * HOUR_IN_SECONDS);
        return $release;
    }

    public function filter_themes($transient) {
        if ($this->settings()['themes'] && is_object($transient)) $transient->response = [];
        return $transient;
    }

    public function filter_core($transient) {
        if ($this->settings()['core'] && is_object($transient)) $transient->updates = [];
        return $transient;
    }

    public function filter_translations($transient) {
        if ($this->settings()['translations'] && is_object($transient)) $transient->response = [];
        return $transient;
    }

    public function disable_plugin($update, $item) { return $this->settings()['plugins'] ? false : $update; }
    public function disable_theme($update, $item) { return $this->settings()['themes'] ? false : $update; }
    public function disable_core($update) { return $this->settings()['core'] ? false : $update; }
    public function disable_translation($update, $item) { return $this->settings()['translations'] ? false : $update; }
    public function disable_core_email($send, $type) { return $this->settings()['core'] ? false : $send; }
}
