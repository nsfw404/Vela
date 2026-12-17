<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/class-search-config.php';

/**
 * SEO 辅助后台：收录状态列表 + 设置。Tailwind 标签页式界面。
 */
final class Vela_SEO_Admin {

    const SLUG = 'vela-seo';

    public function __construct() {
        add_action('admin_menu', [$this, 'menu'], 13);
        add_action('admin_post_vela_seo_save', [$this, 'save']);
        add_action('admin_post_vela_seo_run_check', [$this, 'run_check']);
        add_action('admin_post_vela_seo_resubmit', [$this, 'resubmit']);
        add_action('admin_post_vela_seo_regenerate_key', [$this, 'regenerate_key']);
        add_action('admin_post_vela_seo_mangle', [$this, 'mangle_slugs']);
        add_action('admin_post_vela_seo_restore', [$this, 'restore_slugs']);
    }

    public function menu() {
        add_submenu_page('vela', 'SEO 辅助', 'SEO 辅助', 'manage_options', self::SLUG, [$this, 'render']);
    }

    private function url($args = []) {
        return admin_url(add_query_arg(array_merge(['page' => self::SLUG], $args), 'admin.php'));
    }

    private function settings() {
        return wp_parse_args((array) get_option('vela_seo_settings', []), Vela_SEO_Search_Config::defaults());
    }

    /* ------------------------------------------------------------------ */
    /* 操作                                                                */
    /* ------------------------------------------------------------------ */

    private function guard($action) {
        if (!current_user_can('manage_options')) wp_die('权限不足');
        check_admin_referer($action);
    }

    public function save() {
        $this->guard('vela_seo_save');
        foreach(['gsc_site_url','gsc_service_account','indexnow_endpoint','sitemap_path'] as $key)if(isset($_POST[$key])&&!is_string($_POST[$key]))wp_die('SEO 文本字段格式不正确，原设置保留。');
        foreach(['daily_limit','resubmit_cooldown_days'] as $key)if(isset($_POST[$key])&&(!is_scalar($_POST[$key])||!ctype_digit((string)$_POST[$key])))wp_die('SEO 数量与冷却天数须为整数，原设置保留。');
        $s = $this->settings();
        $old_sa = (string) $s['gsc_service_account'];

        $s['gsc_enabled'] = !empty($_POST['gsc_enabled']);
        $s['gsc_site_url'] = trim(sanitize_text_field(wp_unslash($_POST['gsc_site_url'] ?? '')));
        $s['indexnow_enabled'] = !empty($_POST['indexnow_enabled']);
        $s['indexnow_endpoint'] = esc_url_raw(wp_unslash($_POST['indexnow_endpoint'] ?? '')) ?: 'https://api.indexnow.org/indexnow';
        $s['daily_limit'] = max(1, min(2000, absint($_POST['daily_limit'] ?? 50)));
        $s['auto_resubmit'] = !empty($_POST['auto_resubmit']);
        $s['resubmit_cooldown_days'] = max(0, min(90, absint($_POST['resubmit_cooldown_days'] ?? 3)));
        $s['sitemap_path'] = trim(sanitize_text_field(wp_unslash($_POST['sitemap_path'] ?? 'wp-sitemap.xml')));
        $s['disable_media_pages'] = !empty($_POST['disable_media_pages']);
        $s['clean_link_structure'] = !empty($_POST['clean_link_structure']);

        $types = isset($_POST['post_types']) && is_array($_POST['post_types']) ? array_map('sanitize_key', wp_unslash($_POST['post_types'])) : [];
        $s['post_types'] = array_values(array_intersect($types, get_post_types(['public' => true], 'names')));

        // 服务账号：仅在填写了新内容时更新（留空 = 不变）
        $sa_input = isset($_POST['gsc_service_account']) ? trim((string) wp_unslash($_POST['gsc_service_account'])) : '';
        if ($sa_input !== '') {
            $decoded = json_decode($sa_input, true);
            $account_check=Vela_SEO_GSC::validate_account($decoded);
            if (is_wp_error($account_check)) {
                wp_safe_redirect(add_query_arg(['page' => self::SLUG, 'seo_error' => rawurlencode('服务账号 JSON 格式不正确，需包含 client_email / private_key / token_uri。')], admin_url('admin.php')));
                exit;
            }
            $s['gsc_service_account'] = Vela_Inquiry_Crypto::encrypt($sa_input);
            if(strpos($s['gsc_service_account'],'v1:')!==0)wp_die('Google 凭据加密失败，原设置保留。');
        } else {
            $s['gsc_service_account'] = $old_sa;
        }

        if(!empty($_POST['gsc_clear_account']))$s['gsc_service_account']='';
        if(($s['gsc_site_url']!=='' && !Vela_SEO_GSC::valid_site($s['gsc_site_url'])) || ($s['gsc_enabled'] && ($s['gsc_site_url']==='' || $s['gsc_service_account']==='')))wp_die('请配置属于本站的有效 GSC 资源与服务账号，原设置保留。');
        if(!in_array($s['indexnow_endpoint'],Vela_SEO_IndexNow::endpoints(),true))wp_die('请选择官方 IndexNow 端点，原设置保留。');
        $map=Vela_SEO_Audit::resolve_url($s['sitemap_path'],home_url('/'));
        if(!$map||!Vela_SEO_Audit::safe_url($map)||!preg_match('/\.xml$/i',wp_parse_url($map,PHP_URL_PATH)?:''))wp_die('站点地图须为本站 XML 网址，原设置保留。');

        if (class_exists('Vela_Features') && isset($_POST['feature_controls']) && !Vela_Features::save_fields(wp_unslash($_POST['feature_controls']))) wp_die('功能开关保存失败，请重新载入。');
        update_option('vela_seo_settings', $s);
        Vela_SEO_Checker::schedule();
        wp_safe_redirect(add_query_arg(['page' => self::SLUG, 'seo_updated' => '1'], admin_url('admin.php')));
        exit;
    }

    public function run_check() {
        $this->guard('vela_seo_run_check');
        $checker = new Vela_SEO_Checker();
        $summary = $checker->run(['limit' => 10]);
        wp_safe_redirect(add_query_arg([
            'page' => self::SLUG,
            'seo_check' => '1',
            'checked' => (int) $summary['checked'],
            'not_indexed' => (int) $summary['not_indexed'],
            'resubmitted' => (int) $summary['resubmitted'],
        ], admin_url('admin.php')));
        exit;
    }

    public function resubmit() {
        $this->guard('vela_seo_resubmit');
        $checker = new Vela_SEO_Checker();
        $result = $checker->resubmit_unindexed(false);
        wp_safe_redirect(add_query_arg([
            'page' => self::SLUG,
            'seo_resubmit' => '1',
            'count' => (int) $result['submitted'],
            'sitemap' => $result['sitemap'] ? '1' : '0',
        ], admin_url('admin.php')));
        exit;
    }

    public function regenerate_key() {
        $this->guard('vela_seo_regenerate_key');
        Vela_SEO_IndexNow::regenerate_key();
        wp_safe_redirect(add_query_arg(['page' => self::SLUG, 'seo_key' => '1'], admin_url('admin.php')));
        exit;
    }

    public function mangle_slugs() {
        $this->guard('vela_seo_mangle');
        $count = Vela_SEO_Permalinks::mangle_all();
        wp_safe_redirect(add_query_arg(['page' => self::SLUG, 'slugs_mangled' => (int) $count], admin_url('admin.php')));
        exit;
    }

    public function restore_slugs() {
        $this->guard('vela_seo_restore');
        $count = Vela_SEO_Permalinks::restore_all();
        wp_safe_redirect(add_query_arg(['page' => self::SLUG, 'slugs_restored' => (int) $count], admin_url('admin.php')));
        exit;
    }

    /* ------------------------------------------------------------------ */
    /* 界面                                                                */
    /* ------------------------------------------------------------------ */

    private function state_badge($state) {
        $map = [
            'indexed'     => 'bg-emerald-50 text-emerald-700 border-emerald-200',
            'not_indexed' => 'bg-red-50 text-red-700 border-red-200',
            'unknown'     => 'bg-slate-100 text-slate-500 border-slate-200',
            'error'       => 'bg-orange-50 text-orange-700 border-orange-200',
        ];
        $labels = ['indexed' => '已收录', 'not_indexed' => '未收录', 'unknown' => '未知', 'error' => '错误'];
        $class = $map[$state] ?? $map['unknown'];
        $label = $labels[$state] ?? $state;
        return '<span class="ss-badge inline-flex items-center px-2.5 py-0.5 rounded-md border text-[12px] font-bold ' . $class . '">' . esc_html($label) . '</span>';
    }

    public function render() {
        if (!current_user_can('manage_options')) wp_die('权限不足');

        global $wpdb;
        $s = $this->settings();
        $tab = isset($_GET['tab']) ? sanitize_key($_GET['tab']) : 'status';
        $filter = isset($_GET['filter']) ? sanitize_key($_GET['filter']) : 'all';
        $table = $wpdb->prefix . 'vela_seo_index';

        $counts = ['all' => 0, 'indexed' => 0, 'not_indexed' => 0, 'unknown' => 0];
        foreach ((array) $wpdb->get_results("SELECT state, COUNT(*) c FROM {$table} GROUP BY state", ARRAY_A) as $row) {
            $counts['all'] += (int) $row['c'];
            if (isset($counts[$row['state']])) $counts[$row['state']] = (int) $row['c'];
        }

        $where = $filter !== 'all' && isset($counts[$filter]) ? $wpdb->prepare('WHERE state = %s', $filter) : '';
        $rows = $wpdb->get_results("SELECT * FROM {$table} {$where} ORDER BY last_checked IS NULL DESC, last_checked DESC LIMIT 200", ARRAY_A);

        $key = Vela_SEO_IndexNow::ensure_key();
        $key_url = home_url('/' . $key . '.txt');
        $gsc_ok = Vela_SEO_GSC::enabled();
        $in_ok = Vela_SEO_IndexNow::enabled();

        Vela_Admin_UI::head();
        Vela_Admin_UI::open();
        Vela_Admin_UI::page_header('SEO 辅助', '每日收录检查 · 未收录自动重提 · noindex 管理',
                '<div class="flex gap-3 flex-wrap">'
                . Vela_Admin_UI::stat_pill($counts['all'], '已追踪')
                . Vela_Admin_UI::stat_pill($counts['indexed'], '已收录')
                . Vela_Admin_UI::stat_pill($counts['not_indexed'], '未收录')
            . '</div>');
        ?>
        <div class="<?php echo esc_attr(Vela_Admin_UI::WIDTH); ?>">

            <?php if (isset($_GET['seo_updated'])) : ?>
                <div class="ss-notice ss-notice--success" role="status">SEO 设置已保存。</div>
            <?php endif; ?>
            <?php if (isset($_GET['seo_error'])) : ?>
                <div class="ss-notice ss-notice--error" role="alert"><?php echo esc_html(rawurldecode((string) $_GET['seo_error'])); ?></div>
            <?php endif; ?>
            <?php if (isset($_GET['seo_key'])) : ?>
                <div class="ss-notice ss-notice--success" role="status">IndexNow Key 已重新生成。旧 Key 立即失效。</div>
            <?php endif; ?>
            <?php if (isset($_GET['seo_check'])) : ?>
                <div class="ss-notice ss-notice--info" role="status">
                    手动检查完成：检查 <?php echo (int) $_GET['checked']; ?> 条，未收录 <?php echo (int) $_GET['not_indexed']; ?> 条，重提 <?php echo (int) $_GET['resubmitted']; ?> 条。
                </div>
            <?php endif; ?>
            <?php if (isset($_GET['seo_resubmit'])) : ?>
                <div class="ss-notice ss-notice--info" role="status">
                    重提完成：IndexNow 提交 <?php echo (int) $_GET['count']; ?> 条，GSC 站点地图<?php echo !empty($_GET['sitemap']) ? '已重提' : '未重提'; ?>。
                </div>
            <?php endif; ?>

            <nav class="ss-hub-nav" aria-label="SEO 功能">
                <a href="<?php echo esc_url($this->url(['tab' => 'status'])); ?>" <?php if ($tab === 'status') echo 'aria-current="page"'; ?>>
                    <span class="dashicons dashicons-search text-base"></span>收录状态
                </a>
                <a href="<?php echo esc_url($this->url(['tab' => 'metadata'])); ?>" <?php if ($tab === 'metadata') echo 'aria-current="page"'; ?>>
                    <span class="dashicons dashicons-media-text text-base"></span>站点 SEO 默认值
                </a>
                <a href="<?php echo esc_url($this->url(['tab' => 'settings'])); ?>" <?php if ($tab === 'settings') echo 'aria-current="page"'; ?>>
                    <span class="dashicons dashicons-admin-settings text-base"></span>设置
                </a>
                <a href="<?php echo esc_url($this->url(['tab' => 'health'])); ?>" <?php if ($tab === 'health') echo 'aria-current="page"'; ?>>
                    <span class="dashicons dashicons-yes-alt text-base"></span>技术检查
                </a>
                <a href="<?php echo esc_url($this->url(['tab' => 'redirects'])); ?>" <?php if ($tab === 'redirects') echo 'aria-current="page"'; ?>>
                    <span class="dashicons dashicons-randomize text-base"></span>重定向
                </a>
                <a href="<?php echo esc_url($this->url(['tab' => '404'])); ?>" <?php if ($tab === '404') echo 'aria-current="page"'; ?>>
                    <span class="dashicons dashicons-warning text-base"></span>404 记录
                </a>
                <a href="<?php echo esc_url($this->url(['tab'=>'crawl'])); ?>" <?php if ($tab==='crawl') echo 'aria-current="page"'; ?>>全站爬取</a>
                <a href="<?php echo esc_url($this->url(['tab'=>'performance'])); ?>" <?php if ($tab==='performance') echo 'aria-current="page"'; ?>>搜索表现</a>
            </nav>

            <?php if ($tab === 'status') : ?>

                <div class="flex flex-wrap gap-2 mb-5">
                    <?php foreach (['all' => '全部', 'indexed' => '已收录', 'not_indexed' => '未收录', 'unknown' => '未知'] as $key2 => $label) : ?>
                        <a href="<?php echo esc_url($this->url(['tab' => 'status', 'filter' => $key2])); ?>"
                           class="ss-filter px-3.5 py-1.5 rounded-full text-[13px] font-medium no-underline transition <?php echo $filter === $key2 ? 'bg-blue-600 text-white shadow-sm' : 'bg-white text-slate-600 border border-slate-200 hover:border-slate-400'; ?>">
                            <?php echo esc_html($label); ?>（<?php echo (int) $counts[$key2]; ?>）
                        </a>
                    <?php endforeach; ?>
                    <div class="flex-1"></div>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="inline">
                        <input type="hidden" name="action" value="vela_seo_run_check">
                        <?php wp_nonce_field('vela_seo_run_check'); ?>
                        <button type="submit" class="ss-button ss-button-primary">立即检查 10 条</button>
                    </form>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="inline">
                        <input type="hidden" name="action" value="vela_seo_resubmit">
                        <?php wp_nonce_field('vela_seo_resubmit'); ?>
                        <button type="submit" class="ss-button">重提全部未收录</button>
                    </form>
                </div>

                <div class="ss-card bg-white border border-slate-200 rounded-xl overflow-hidden shadow-sm">
                    <div class="overflow-x-auto">
                        <table class="w-full text-[13px]" style="border-collapse:collapse">
                            <thead>
                                <tr class="bg-slate-50 text-left text-[12px] uppercase tracking-wider text-slate-500">
                                    <th class="px-4 py-3">页面</th>
                                    <th class="px-4 py-3">状态</th>
                                    <th class="px-4 py-3">覆盖详情</th>
                                    <th class="px-4 py-3">最近检查</th>
                                    <th class="px-4 py-3">最近重提</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ((array) $rows as $row) :
                                $post = $row['post_id'] ? get_post($row['post_id']) : null; ?>
                                <tr class="border-t border-slate-100 hover:bg-slate-50/70 transition-colors">
                                    <td class="px-4 py-3">
                                        <?php if ($post) : ?>
                                            <a href="<?php echo esc_url(get_permalink($post)); ?>" class="text-blue-600 hover:text-blue-800 font-medium no-underline" target="_blank"><?php echo esc_html(get_the_title($post)); ?></a>
                                            <span class="text-slate-500 text-xs ml-1.5"><?php echo esc_html($post->post_type); ?></span>
                                        <?php else : ?>
                                            <a href="<?php echo esc_url($row['url']); ?>" class="text-blue-600 hover:text-blue-800 no-underline" target="_blank"><?php echo esc_html(wp_html_excerpt($row['url'], 70, '…')); ?></a>
                                        <?php endif; ?>
                                    </td>
                                    <td class="px-4 py-3"><?php echo $this->state_badge($row['state']); ?></td>
                                    <td class="px-4 py-3 text-slate-500 max-w-[320px] truncate" title="<?php echo esc_attr($row['coverage']); ?>"><?php echo esc_html($row['coverage'] ?: '—'); ?></td>
                                    <td class="px-4 py-3 text-slate-500 whitespace-nowrap"><?php echo esc_html($row['last_checked'] ?: '未检查'); ?></td>
                                    <td class="px-4 py-3 text-slate-500 whitespace-nowrap"><?php echo esc_html($row['last_submitted'] ?: '未重提'); ?></td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (!$rows) : ?>
                                <tr><td colspan="5" class="px-4 py-14 text-center text-slate-500">暂无收录数据。请先在「设置」中配置 GSC，然后点击「立即检查」。</td></tr>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="mt-4 bg-slate-50 border border-slate-200 rounded-xl px-5 py-4 text-[13px] text-slate-600 leading-relaxed">
                    每日自动检查 <?php echo (int) $s['daily_limit']; ?> 条（最久未查优先）。未收录页面<?php echo !empty($s['auto_resubmit']) ? '每 ' . (int) $s['resubmit_cooldown_days'] . ' 天通过 IndexNow 自动重提，并每天最多重提一次 GSC 站点地图' : '不会自动重提（自动重提未开启）'; ?>。
                </div>

            <?php elseif ($tab === 'crawl' && class_exists('Vela_SEO_Crawler')) : ?>
                <?php Vela_SEO_Crawler::render(); ?>
            <?php elseif ($tab === 'performance' && class_exists('Vela_SEO_Performance')) : ?>
                <?php Vela_SEO_Performance::render(); ?>
            <?php elseif ($tab === 'health' && class_exists('Vela_SEO_Audit')) : ?>
                <?php Vela_SEO_Audit::render(); ?>
            <?php elseif ($tab === 'redirects' && class_exists('Vela_SEO_Redirects')) : ?>
                <?php Vela_SEO_Redirects::render(); ?>
            <?php elseif ($tab === '404' && class_exists('Vela_SEO_404_Log')) : ?>
                <?php Vela_SEO_404_Log::render(); ?>
            <?php elseif ($tab === 'metadata' && class_exists('Vela_SEO_Metadata')) : ?>

                <?php Vela_SEO_Metadata::render_settings(); ?>

            <?php else : ?>

                <form id="ss-seo-settings-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="vela_seo_save">
                    <?php wp_nonce_field('vela_seo_save'); ?>
                    <?php if (class_exists('Vela_Features')) : ?><div class="ss-card ss-card-body mb-5"><?php Vela_Admin_UI::toggle('feature_controls[search_services]', '搜索引擎服务总开关', Vela_Features::saved('search_services')); Vela_Features::notice('search_services'); ?><p class="ss-field-help">关闭后停止收录检查、IndexNow 和自动重提，保留凭据及子功能选择。技术检查和爬取仍可独立使用。</p></div><?php endif; ?>

                    <!-- Google Search Console -->
                    <div class="ss-card bg-white border border-slate-200 rounded-2xl overflow-hidden mb-5">
                        <div class="ss-card-header px-6 py-4 border-b border-slate-100 bg-slate-50/70 flex items-center justify-between flex-wrap gap-3">
                            <div>
                                <h2 class="text-[18px] font-bold text-slate-800 m-0">Google Search Console</h2>
                                <p class="text-[13px] text-slate-500 mt-1 mb-0">用于检查 Google 收录状态（URL Inspection API）。需要 Google Cloud 服务账号，并在 GSC 中给该账号添加「完整」权限。</p>
                            </div>
                            <span class="inline-flex items-center gap-1.5 text-[12px] font-semibold px-3 py-1 rounded-full <?php echo $gsc_ok ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-500'; ?>"><?php echo $gsc_ok ? '已启用' : '未启用'; ?></span>
                        </div>
                        <div class="ss-card-body p-6 space-y-4">
                            <label class="flex items-center gap-2.5 text-[14px] text-slate-700">
                                <input type="checkbox" role="switch" name="gsc_enabled" value="1" <?php checked(!empty($s['gsc_enabled'])); ?>>
                                启用 Google 收录检查
                            </label>
                            <div>
                                <label for="vela-gsc-site-url" class="block text-[13px] font-semibold text-slate-700 mb-1.5">GSC 资源地址（siteUrl）</label>
                                <input id="vela-gsc-site-url" type="text" name="gsc_site_url" value="<?php echo esc_attr($s['gsc_site_url']); ?>" placeholder="sc-domain:example.com 或 https://example.com" class="w-full rounded-lg h-10 px-3.5 border-slate-300 text-[13px]">
                                <p class="text-[12px] text-slate-500 mt-1.5 mb-0">域名资源填 sc-domain:example.com；URL 前缀资源填完整 https:// 地址。</p>
                            </div>
                            <div>
                                <label for="vela-gsc-service-account" class="block text-[13px] font-semibold text-slate-700 mb-1.5">服务账号 JSON</label>
                                <textarea id="vela-gsc-service-account" name="gsc_service_account" rows="6" spellcheck="false" class="ss-editor w-full font-mono" placeholder='<?php echo $s['gsc_service_account'] !== '' ? '已保存（留空表示不修改）' : '粘贴 Google Cloud 服务账号 JSON（含 client_email / private_key / token_uri）'; ?>'></textarea>
                                <p class="text-[12px] text-slate-500 mt-1.5 mb-0"><?php echo $s['gsc_service_account'] !== '' ? '已保存，加密存储。留空保存不会覆盖。' : '未保存。'; ?></p>
                                <label><input type="checkbox" name="gsc_clear_account" value="1"> 清除已保存 GSC 服务账号</label>
                            </div>
                        </div>
                    </div>

                    <!-- IndexNow -->
                    <div class="ss-card bg-white border border-slate-200 rounded-2xl overflow-hidden mb-5">
                        <div class="ss-card-header px-6 py-4 border-b border-slate-100 bg-slate-50/70 flex items-center justify-between flex-wrap gap-3">
                            <div>
                                <h2 class="text-[18px] font-bold text-slate-800 m-0">IndexNow 重提</h2>
                                <p class="text-[13px] text-slate-500 mt-1 mb-0">向 Bing / Yandex / Seznam 等支持 IndexNow 的搜索引擎批量提交未收录 URL（每批 500 条）。</p>
                            </div>
                            <span class="inline-flex items-center gap-1.5 text-[12px] font-semibold px-3 py-1 rounded-full <?php echo $in_ok ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-500'; ?>"><?php echo $in_ok ? '已启用' : '未启用'; ?></span>
                        </div>
                        <div class="ss-card-body p-6 space-y-4">
                            <label class="flex items-center gap-2.5 text-[14px] text-slate-700">
                                <input type="checkbox" role="switch" name="indexnow_enabled" value="1" <?php checked(!empty($s['indexnow_enabled'])); ?>>
                                启用 IndexNow 自动重提
                            </label>
                            <div>
                                <label for="vela-indexnow-key" class="block text-[13px] font-semibold text-slate-700 mb-1.5">Key</label>
                                <div class="flex gap-2 items-center">
                                    <input id="vela-indexnow-key" type="text" readonly value="<?php echo esc_attr($key); ?>" class="flex-1 rounded-lg h-10 px-3.5 border-slate-300 font-mono text-[13px] bg-slate-50">
                                    <button type="button" onclick="if(confirm('重新生成 Key？旧 Key 立即失效。')) window.location='<?php echo esc_js(wp_nonce_url(admin_url('admin-post.php?action=vela_seo_regenerate_key'), 'vela_seo_regenerate_key')); ?>'" class="ss-button">重新生成</button>
                                </div>
                                <p class="text-[12px] text-slate-500 mt-1.5 mb-0">验证文件已自动托管在 <code class="bg-slate-100 px-1.5 py-0.5 rounded"><?php echo esc_html($key_url); ?></code></p>
                            </div>
                            <div>
                                <label for="vela-indexnow-endpoint" class="block text-[13px] font-semibold text-slate-700 mb-1.5">提交端点</label>
                                <input id="vela-indexnow-endpoint" type="text" name="indexnow_endpoint" value="<?php echo esc_attr($s['indexnow_endpoint']); ?>" class="w-full rounded-lg h-10 px-3.5 border-slate-300 text-[13px] font-mono">
                            </div>
                        </div>
                    </div>

                    <!-- 检查与重提策略 -->
                    <div class="ss-card bg-white border border-slate-200 rounded-2xl overflow-hidden mb-5">
                        <div class="ss-card-header px-6 py-4 border-b border-slate-100 bg-slate-50/70">
                            <h2 class="text-[18px] font-bold text-slate-800 m-0">检查与重提策略</h2>
                        </div>
                        <div class="ss-card-body p-6 grid grid-cols-1 md:grid-cols-2 gap-4">
                            <div>
                                <label for="vela-daily-limit" class="block text-[13px] font-semibold text-slate-700 mb-1.5">每日检查数量</label>
                                <input id="vela-daily-limit" type="number" name="daily_limit" value="<?php echo (int) $s['daily_limit']; ?>" min="1" max="2000" class="w-full rounded-lg h-10 px-3.5 border-slate-300 text-[13px]">
                                <p class="text-[12px] text-slate-500 mt-1.5 mb-0">GSC 配额：每个资源每天 2000 次。建议 50–200。</p>
                            </div>
                            <div>
                                <label for="vela-resubmit-cooldown" class="block text-[13px] font-semibold text-slate-700 mb-1.5">重提冷却（天）</label>
                                <input id="vela-resubmit-cooldown" type="number" name="resubmit_cooldown_days" value="<?php echo (int) $s['resubmit_cooldown_days']; ?>" min="0" max="90" class="w-full rounded-lg h-10 px-3.5 border-slate-300 text-[13px]">
                            </div>
                            <div>
                                <label class="block text-[13px] font-semibold text-slate-700 mb-1.5">检查内容类型</label>
                                <div class="flex flex-wrap gap-3 pt-1.5">
                                    <?php foreach (get_post_types(['public' => true], 'names') as $type) :
                                        if (in_array($type, ['attachment'], true)) continue; ?>
                                        <label class="flex items-center gap-2 text-[13px] text-slate-600">
                                            <input type="checkbox" name="post_types[]" value="<?php echo esc_attr($type); ?>" <?php checked(in_array($type, (array) $s['post_types'], true)); ?>>
                                            <?php echo esc_html($type); ?>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                            <div>
                                <label for="vela-sitemap-path" class="block text-[13px] font-semibold text-slate-700 mb-1.5">站点地图路径</label>
                                <input id="vela-sitemap-path" type="text" name="sitemap_path" value="<?php echo esc_attr($s['sitemap_path']); ?>" class="w-full rounded-lg h-10 px-3.5 border-slate-300 text-[13px] font-mono">
                                <p class="text-[12px] text-slate-500 mt-1.5 mb-0">存在未收录页面时，每天最多向 GSC 重提一次该站点地图。</p>
                            </div>
                            <label class="flex items-center gap-2.5 text-[14px] text-slate-700 md:col-span-2">
                                <input type="checkbox" role="switch" name="auto_resubmit" value="1" <?php checked(!empty($s['auto_resubmit'])); ?>>
                                检查后自动重提未收录页面（IndexNow + GSC 站点地图）
                            </label>
                        </div>
                    </div>

                    <!-- 链接结构 -->
                    <div class="ss-card bg-white border border-slate-200 rounded-2xl overflow-hidden mb-5">
                        <div class="ss-card-header px-6 py-4 border-b border-slate-100 bg-slate-50/70">
                            <h2 class="text-[18px] font-bold text-slate-800 m-0">链接结构</h2>
                            <p class="text-[12px] text-slate-500 mt-1 mb-0">修改后自动刷新固定链接规则。启用前请确认现有 URL 不会被外部大量引用。</p>
                        </div>
                        <div class="ss-card-body p-6 space-y-5">
                            <div class="border border-slate-200 rounded-xl p-5">
                                <div class="flex items-center gap-2 mb-4">
                                    <span class="w-9 h-9 rounded-lg bg-cyan-50 text-cyan-600 flex items-center justify-center"><span class="dashicons dashicons-format-image"></span></span>
                                    <strong class="text-[14px] text-slate-800">禁用附件页面（完整复刻 Disable Media Pages）</strong>
                                </div>

                                <label class="flex items-start gap-2.5 text-[14px] text-slate-700 cursor-pointer">
                                    <input type="checkbox" role="switch" name="disable_media_pages" value="1" class="vela-switch-offset" <?php checked(!empty($s['disable_media_pages'])); ?>>
                                    <span>
                                        <strong>启用</strong>
                                        <span class="block text-[12px] text-slate-500 mt-1 leading-relaxed">
                                            1. 附件页返回 404（同时取消 WP 6.4 内置跳转），不再产生薄内容页<br>
                                            2. 新上传附件的 slug 自动改为唯一 ID，从根本上不与页面名称冲突（不再出现 about-2）<br>
                                            3. 内容中的附件链接直指文件本身
                                        </span>
                                    </span>
                                </label>

                                <?php
                                $to_mangle = count((array) Vela_SEO_Permalinks::get_attachments_to_mangle());
                                $to_restore = count((array) Vela_SEO_Permalinks::get_attachments_to_restore());
                                ?>
                                <div class="mt-4 pl-7 rounded-lg bg-slate-50 border border-slate-100 px-4 py-3 flex items-center justify-between flex-wrap gap-3">
                                    <span class="text-[13px] <?php echo $to_mangle > 0 ? 'text-amber-700' : 'text-emerald-700'; ?> font-medium">
                                        <?php echo $to_mangle > 0 ? $to_mangle . ' 个附件的 slug 尚未混淆（可能占用页面名称）' : '全部附件已使用唯一 ID'; ?>
                                    </span>
                                    <div class="flex items-center gap-2 flex-wrap">
                                        <button type="submit" form="ss-seo-mangle-form" class="ss-button ss-button-primary" <?php disabled($to_mangle, 0); ?>>混淆现有附件 slug</button>
                                        <button type="submit" form="ss-seo-restore-form" class="ss-button" <?php disabled($to_restore, 0); ?>>还原附件 slug（<?php echo (int) $to_restore; ?>）</button>
                                    </div>
                                </div>

                                <?php if (isset($_GET['slugs_mangled'])) : ?>
                                    <div class="mt-3 pl-7 text-[13px] text-emerald-700">已混淆 <?php echo (int) $_GET['slugs_mangled']; ?> 个附件的 slug。之前被占用的页面名称现在可以直接使用了。</div>
                                <?php endif; ?>
                                <?php if (isset($_GET['slugs_restored'])) : ?>
                                    <div class="mt-3 pl-7 text-[13px] text-emerald-700">已还原 <?php echo (int) $_GET['slugs_restored']; ?> 个附件的 slug。</div>
                                <?php endif; ?>
                                <p class="mt-3 pl-7 text-[12px] text-slate-500 m-0 leading-relaxed">混淆只改附件页地址（已返回 404），<strong>图片文件本身的 URL 完全不变</strong>。还原会把 UUID 改回按标题生成的常规 slug。</p>
                            </div>
                            <div class="border border-slate-200 rounded-xl p-5">
                                <label class="flex items-start gap-2.5 text-[14px] text-slate-700 cursor-pointer">
                                    <input type="checkbox" role="switch" name="clean_link_structure" value="1" class="vela-switch-offset" <?php checked(!empty($s['clean_link_structure'])); ?>>
                                    <span>
                                        <strong>链接默认去除多余结构</strong>
                                        <span class="block text-[12px] text-slate-500 mt-1 leading-relaxed">
                                            页面：/父级/本页/ → /本页/<br>
                                            文章：固定链接含分类时，/分类/文章名/ → /文章名/<br>
                                            分类：/category/父分类/子分类/ → /子分类/<br>
                                            访问旧路径自动 301 到新路径。
                                        </span>
                                    </span>
                                </label>
                                <div class="mt-3 pl-7 text-[12px] text-slate-500 leading-relaxed">
                                    编辑页面或文章时，点击顶栏「SEO」，在「搜索收录与链接」中勾选「URL 保留完整结构」可覆盖此默认值。
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="ss-form-actions">
                        <button type="submit" class="ss-button ss-button-primary">保存设置</button>
                    </div>
                </form>

                <form id="ss-seo-mangle-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="vela_seo_mangle">
                    <?php wp_nonce_field('vela_seo_mangle'); ?>
                </form>
                <form id="ss-seo-restore-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="vela_seo_restore">
                    <?php wp_nonce_field('vela_seo_restore'); ?>
                </form>

            <?php endif; ?>
        </div>
        <?php
        Vela_Admin_UI::close();
    }
}
