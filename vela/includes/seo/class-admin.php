<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/class-search-config.php';
require_once __DIR__ . '/trait-admin-settings-view.php';

/**
 * SEO 辅助后台：收录状态列表 + 设置。Tailwind 标签页式界面。
 */
final class Vela_SEO_Admin {
    use Vela_SEO_Admin_Settings_View;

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

    private function request_settings() {
        foreach(['gsc_site_url','gsc_service_account','indexnow_endpoint','sitemap_path'] as $key)if(isset($_POST[$key])&&!is_string($_POST[$key]))wp_die('SEO 文本字段格式不正确，原设置保留。');
        foreach(['daily_limit','resubmit_cooldown_days'] as $key)if(isset($_POST[$key])&&(!is_scalar($_POST[$key])||!ctype_digit((string)$_POST[$key])))wp_die('SEO 数量与冷却天数须为整数，原设置保留。');
        $s=$this->settings();$old_sa=is_string($s['gsc_service_account']??null)?$s['gsc_service_account']:'';
        $s['gsc_enabled']=!empty($_POST['gsc_enabled']);$s['gsc_site_url']=trim(sanitize_text_field(wp_unslash($_POST['gsc_site_url']??'')));
        $s['indexnow_enabled']=!empty($_POST['indexnow_enabled']);$s['indexnow_endpoint']=esc_url_raw(wp_unslash($_POST['indexnow_endpoint']??''))?:'https://api.indexnow.org/indexnow';
        $s['daily_limit']=max(1,min(2000,absint($_POST['daily_limit']??50)));$s['auto_resubmit']=!empty($_POST['auto_resubmit']);
        $s['resubmit_cooldown_days']=max(0,min(90,absint($_POST['resubmit_cooldown_days']??3)));$s['sitemap_path']=trim(sanitize_text_field(wp_unslash($_POST['sitemap_path']??'wp-sitemap.xml')));
        $s['disable_media_pages']=!empty($_POST['disable_media_pages']);$s['clean_link_structure']=!empty($_POST['clean_link_structure']);
        $types=isset($_POST['post_types'])&&is_array($_POST['post_types'])?array_map('sanitize_key',wp_unslash($_POST['post_types'])):[];
        $s['post_types']=array_values(array_intersect($types,get_post_types(['public'=>true],'names')));
        $s['gsc_service_account']=$this->service_account_value($old_sa);
        if(!empty($_POST['gsc_clear_account']))$s['gsc_service_account']='';
        $this->validate_search_settings($s);
        return $s;
    }

    private function service_account_value($old_sa) {
        $input=isset($_POST['gsc_service_account'])?trim((string)wp_unslash($_POST['gsc_service_account'])):'';
        if($input!=='') {
            if(is_wp_error(Vela_SEO_GSC::validate_account(json_decode($input,true)))) {
                wp_safe_redirect(add_query_arg(['page'=>self::SLUG,'seo_error'=>rawurlencode('服务账号 JSON 格式不正确，需包含 client_email / private_key / token_uri。')],admin_url('admin.php')));exit;
            }
            $encrypted=Vela_Inquiry_Crypto::encrypt($input);
            if(is_wp_error($encrypted)||!is_string($encrypted)||strpos($encrypted,'v1:')!==0)wp_die('Google 凭据加密失败，原设置保留。');
            return $encrypted;
        }
        if(!Vela_Inquiry_Crypto::is_legacy_plaintext($old_sa))return $old_sa;
        $legacy=Vela_Inquiry_Crypto::decrypt($old_sa);$encrypted=Vela_Inquiry_Crypto::encrypt($legacy);
        if($legacy===''||is_wp_error($encrypted)||!is_string($encrypted)||strpos($encrypted,'v1:')!==0)wp_die('旧版 Google 凭据迁移失败，原设置保留。');
        return $encrypted;
    }

    private function validate_search_settings($s) {
        if(($s['gsc_site_url']!==''&&!Vela_SEO_GSC::valid_site($s['gsc_site_url']))||($s['gsc_enabled']&&($s['gsc_site_url']===''||$s['gsc_service_account']==='')))wp_die('请配置属于本站的有效 GSC 资源与服务账号，原设置保留。');
        if(!in_array($s['indexnow_endpoint'],Vela_SEO_IndexNow::endpoints(),true))wp_die('请选择官方 IndexNow 端点，原设置保留。');
        $map=Vela_SEO_Audit::resolve_url($s['sitemap_path'],home_url('/'));
        if(!$map||!Vela_SEO_Audit::safe_url($map)||!preg_match('/\.xml$/i',wp_parse_url($map,PHP_URL_PATH)?:''))wp_die('站点地图须为本站 XML 网址，原设置保留。');
    }

    private function capture_feature_before_image() {
        if(!class_exists('Vela_Features')||!isset($_POST['feature_controls']))return [null,null,false];
        $input=wp_unslash($_POST['feature_controls']);if(!Vela_Features::save_fields($input,false))wp_die('功能开关参数无效，原设置保留。');
        $missing=new stdClass();$before=get_option(Vela_Features::OPTION,$missing);return [$input,$before,$before!==$missing];
    }

    private function restore_option($name,$had_option,$before) {
        if(!$had_option){$missing=new stdClass();return get_option($name,$missing)===$missing||delete_option($name);}
        $current=get_option($name,new stdClass());return $current===$before||update_option($name,$before,false);
    }

    private function commit_search_settings($s) {
        list($feature_input,$feature_before,$feature_had_option)=$this->capture_feature_before_image();
        $missing=new stdClass();$previous_raw=get_option('vela_seo_settings',$missing);$settings_had_option=$previous_raw!==$missing;$previous=$settings_had_option?$previous_raw:[];
        $settings_changed=$previous!==$s;
        if($settings_changed&&!update_option('vela_seo_settings',$s)) {
            wp_safe_redirect(add_query_arg(['page'=>self::SLUG,'seo_error'=>'SEO 服务设置写入失败，请检查数据库后重新载入。'],admin_url('admin.php')));exit;
        }
        if($feature_input!==null&&!Vela_Features::save_fields($feature_input)) {
            $seo_restored=!$settings_changed||$this->restore_option('vela_seo_settings',$settings_had_option,$previous);
            $feature_restored=$this->restore_option(Vela_Features::OPTION,$feature_had_option,$feature_before);
            $message=$seo_restored&&$feature_restored?'功能开关保存失败；SEO 设置已恢复，请重新载入。':'功能开关保存失败，且两处设置回滚未完全确认。请立即重新载入并核对 SEO 服务与功能开关。';
            wp_safe_redirect(add_query_arg(['page'=>self::SLUG,'seo_error'=>$message],admin_url('admin.php')));exit;
        }
    }

    public function save() {
        $this->guard('vela_seo_save');$settings=$this->request_settings();$this->commit_search_settings($settings);
        Vela_SEO_Checker::schedule();
        wp_safe_redirect(add_query_arg(['page'=>self::SLUG,'seo_updated'=>'1'],admin_url('admin.php')));exit;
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
            'errors' => (int) $summary['errors'],
            'message_count' => count($summary['messages']??[]),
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
            'message_count' => count($result['messages']??[]),
        ], admin_url('admin.php')));
        exit;
    }

    public function regenerate_key() {
        $this->guard('vela_seo_regenerate_key');
        $key=Vela_SEO_IndexNow::regenerate_key();
        if(is_wp_error($key)) {
            wp_safe_redirect(add_query_arg(['page'=>self::SLUG,'seo_error'=>$key->get_error_message()],admin_url('admin.php')));exit;
        }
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

        $counts = ['all' => 0, 'indexed' => 0, 'not_indexed' => 0, 'unknown' => 0, 'error' => 0];
        foreach ((array) $wpdb->get_results("SELECT state, COUNT(*) c FROM {$table} GROUP BY state", ARRAY_A) as $row) {
            $counts['all'] += (int) $row['c'];
            if (isset($counts[$row['state']])) $counts[$row['state']] = (int) $row['c'];
        }

        $where = $filter !== 'all' && isset($counts[$filter]) ? $wpdb->prepare('WHERE state = %s', $filter) : '';
        $rows = $wpdb->get_results("SELECT * FROM {$table} {$where} ORDER BY last_checked IS NULL DESC, last_checked DESC LIMIT 200", ARRAY_A);

        $key_result = Vela_SEO_IndexNow::ensure_key();
        $key_error = is_wp_error($key_result) ? $key_result->get_error_message() : '';
        $key = $key_error === '' ? $key_result : '';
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

            <?php $this->render_notices($key_error); ?>

            <?php $this->render_navigation($tab); ?>

            <?php $this->render_tab($tab, $s, $filter, $counts, $rows, $gsc_ok, $in_ok, $key, $key_url); ?>
        </div>
        <?php
        Vela_Admin_UI::close();
    }

    private function render_tab($tab, $s, $filter, $counts, $rows, $gsc_ok, $in_ok, $key, $key_url) {
        if ($tab === 'status') { $this->render_status_panel($s, $filter, $counts, $rows); return; }
        if ($tab === 'crawl' && class_exists('Vela_SEO_Crawler')) { Vela_SEO_Crawler::render(); return; }
        if ($tab === 'performance' && class_exists('Vela_SEO_Performance')) { Vela_SEO_Performance::render(); return; }
        if ($tab === 'health' && class_exists('Vela_SEO_Audit')) { Vela_SEO_Audit::render(); return; }
        if ($tab === 'redirects' && class_exists('Vela_SEO_Redirects')) { Vela_SEO_Redirects::render(); return; }
        if ($tab === '404' && class_exists('Vela_SEO_404_Log')) { Vela_SEO_404_Log::render(); return; }
        if ($tab === 'metadata' && class_exists('Vela_SEO_Metadata')) { Vela_SEO_Metadata::render_settings(); return; }
        $this->render_settings_panel($s, $gsc_ok, $in_ok, $key, $key_url);
    }

    private function render_status_panel($s, $filter, $counts, $rows) {
        ?>
            <?php $this->render_status_filters($s, $filter, $counts, $rows); ?>
            <?php $this->render_status_table($s, $filter, $counts, $rows); ?>
            <?php $this->render_status_summary($s, $filter, $counts, $rows); ?>
        <?php
    }


    private function render_status_filters($s, $filter, $counts, $rows) {
        ?>
                <div class="flex flex-wrap gap-2 mb-5">
                    <?php foreach (['all' => '全部', 'indexed' => '已收录', 'not_indexed' => '未收录', 'unknown' => '未知', 'error' => '检查错误'] as $key2 => $label) : ?>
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

        <?php
    }

    private function render_status_table($s, $filter, $counts, $rows) {
        ?>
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

        <?php
    }

    private function render_status_summary($s, $filter, $counts, $rows) {
        ?>
                <div class="mt-4 bg-slate-50 border border-slate-200 rounded-xl px-5 py-4 text-[13px] text-slate-600 leading-relaxed">
                    每日自动检查 <?php echo (int) $s['daily_limit']; ?> 条（最久未查优先）。未收录页面<?php echo !empty($s['auto_resubmit']) ? '每 ' . (int) $s['resubmit_cooldown_days'] . ' 天通过 IndexNow 自动重提，并每天最多重提一次 GSC 站点地图' : '不会自动重提（自动重提未开启）'; ?>。
                </div>

        <?php
    }

    private function render_notices($key_error='') {
        $this->render_save_notices($key_error);
        $this->render_key_notice();
        $this->render_check_notice();
        $this->render_resubmit_notice();
    }

    private function render_save_notices($key_error) {
        ?>
            <?php if (isset($_GET['seo_updated'])) : ?>
                <div class="ss-notice ss-notice--success" role="status">SEO 设置已保存。</div>
            <?php endif; ?>
            <?php if (isset($_GET['seo_error'])) : ?>
                <div class="ss-notice ss-notice--error" role="alert"><?php echo esc_html(rawurldecode((string) $_GET['seo_error'])); ?></div>
            <?php endif; ?>
            <?php if ($key_error !== '') : ?>
                <div class="ss-notice ss-notice--error" role="alert"><?php echo esc_html($key_error); ?></div>
            <?php endif; ?>
        <?php
    }

    private function render_key_notice() {
        ?>
            <?php if (isset($_GET['seo_key'])) : ?>
                <div class="ss-notice ss-notice--success" role="status">IndexNow Key 已重新生成。旧 Key 立即失效。</div>
            <?php endif; ?>
        <?php
    }

    private function render_check_notice() {
        ?>
            <?php if (isset($_GET['seo_check'])) : ?>
                <div class="ss-notice ss-notice--info" role="status">
                    手动检查完成：检查 <?php echo (int) $_GET['checked']; ?> 条，未收录 <?php echo (int) $_GET['not_indexed']; ?> 条，错误 <?php echo (int) ($_GET['errors']??0); ?> 条，重提 <?php echo (int) $_GET['resubmitted']; ?> 条。
                    <?php if ((int) ($_GET['message_count']??0)>0) : ?>另有 <?php echo min(20,(int)$_GET['message_count']); ?> 条失败 / 持久化说明，请在近期系统日志中核对。<?php endif; ?>
                </div>
            <?php endif; ?>
        <?php
    }

    private function render_resubmit_notice() {
        ?>
            <?php if (isset($_GET['seo_resubmit'])) : ?>
                <div class="ss-notice ss-notice--info" role="status">
                    重提完成：IndexNow 提交 <?php echo (int) $_GET['count']; ?> 条，GSC 站点地图<?php echo !empty($_GET['sitemap']) ? '已重提' : '未重提'; ?>。
                    <?php if ((int) ($_GET['message_count']??0)>0) : ?>另有 <?php echo min(20,(int)$_GET['message_count']); ?> 条状态 / 部分失败说明，请在近期系统日志中核对。<?php endif; ?>
                </div>
            <?php endif; ?>
        <?php
    }


    private function render_navigation($tab) {
        ?>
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

        <?php
    }

}
