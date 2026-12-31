<?php
if (!defined('ABSPATH')) exit;

/** Saved choices and effective state share one registry across all settings views. */
final class Vela_Features {
    const OPTION = 'vela_feature_controls';

    public static function defaults() {
        return ['inquiries'=>true, 'auto_analyze'=>true, 'background_search'=>true,
            'auto_assign'=>true, 'notify_child'=>true, 'notify_primary'=>true,
            'reports'=>true, 'search_services'=>true, 'mail_policy'=>'auto',
            'redirect_policy'=>'auto', 'cache_policy'=>'auto'];
    }

    public static function controls($fresh = false) {
        // This option is non-autoloaded. Refresh before queued work / external effects.
        if ($fresh) wp_cache_delete(self::OPTION, 'options');
        return wp_parse_args((array) get_option(self::OPTION, []), self::defaults());
    }

    public static function definitions() {
        return [
            'inquiries'=>['询盘接收与处理', 'vela-inquiry&tab=settings#ss-setting-workflow', '接收新询盘、AI 分析、分配与询盘通知；关闭后仍可查看历史记录。周期报表独立控制。'],
            'seo_output'=>['SEO 输出', 'vela-seo&tab=metadata', '控制标题、描述、Canonical、社交标签、结构化数据及 Vela 单页 robots 输出。'],
            'page_cache'=>['页面缓存', 'vela-cache&tab=page-cache', '缓存公开页面的最终 HTML；Redis 是此缓存的可选存储，关闭不会删除连接配置。'],
            'static_assets'=>['静态资源', 'vela-cache&tab=assets', '将已发布的全局和页面 CSS / JS 输出为独立文件，与 HTML 页面缓存分开控制。'],
            'redirects'=>['重定向', 'vela-seo&tab=redirects', '控制全部 Vela 跳转；单条规则仍可分别启停，关闭保留规则。'],
            'log_404'=>['404 记录', 'vela-seo&tab=404', '控制新 404 访问的记录；历史记录的到期清理继续执行。'],
            'search_services'=>['搜索引擎服务', 'vela-seo&tab=settings', '控制 Google 收录检查、IndexNow 与自动重提；技术检查和全站爬取可独立使用。'],
            'mail_provider'=>['邮件通道接管', 'vela-inquiry&tab=settings#ss-setting-mail', '控制 Vela SMTP、邮件 API 与发件身份；询盘通知和报表有独立开关。'],
            'reports'=>['周期报表', 'vela-inquiry&tab=settings#ss-setting-reports', '一键暂停全部周期；保留日报、周报、月报的选择、时间及模板。'],
        ];
    }

    /** Existing module options remain authoritative; no shadow copies of their switches. */
    public static function storage() {
        return [
            'seo_output'=>['vela_seo_metadata_settings','enabled',true],
            'page_cache'=>['vela_page_cache_settings','enabled',false],
            'static_assets'=>['vela_static_assets_settings','enabled',false],
            'redis'=>['vela_redis_cache_settings','enabled',false],
            'redirects'=>['vela_seo_redirects_enabled',null,true],
            'log_404'=>['vela_seo_404_settings','enabled',false],
            'mail_provider'=>['vela_mail_provider_enabled',null,true],
        ];
    }

    public static function saved($key) {
        $map = self::storage();
        if (isset($map[$key])) {
            list($option, $field, $default) = $map[$key];
            $value = get_option($option, $field === null ? ($default ? '1' : '0') : []);
            return $field === null ? (bool) $value : (array_key_exists($field, (array) $value) ? !empty($value[$field]) : $default);
        }
        $controls = self::controls();
        return isset(self::defaults()[$key]) && is_bool(self::defaults()[$key]) && !empty($controls[$key]);
    }

    public static function detected_plugins($known) {
        $active = (array) get_option('active_plugins', []);
        if (function_exists('get_site_option')) $active = array_merge($active, array_keys((array) get_site_option('active_sitewide_plugins', [])));
        $found = [];
        foreach ($active as $file) {
            if (!is_string($file)) continue;
            foreach ($known as $path=>$label) if ($file === $path) $found[$label] = $label;
        }
        // MU plugins are returned as absolute paths and generally have no plugin
        // directory slug. Restrict basename matching to those explicit entries.
        if (function_exists('wp_get_mu_plugins')) foreach ((array) wp_get_mu_plugins() as $file) {
            if (!is_string($file)) continue;
            foreach ($known as $path=>$label) if (basename($file) === basename($path)) $found[$label] = $label;
        }
        return array_values($found);
    }

    public static function redirect_providers() {
        $providers = self::detected_plugins(['redirection/redirection.php'=>'Redirection', 'safe-redirect-manager/safe-redirect-manager.php'=>'Safe Redirect Manager']);
        $modules = get_option('rank_math_modules', []);
        if (defined('RANK_MATH_VERSION') && is_array($modules) && in_array('redirections', $modules, true)) $providers[] = 'Rank Math 重定向';
        return $providers;
    }

    public static function cache_providers() {
        $providers = self::detected_plugins(['wp-rocket/wp-rocket.php'=>'WP Rocket',
            'litespeed-cache/litespeed-cache.php'=>'LiteSpeed Cache', 'wp-super-cache/wp-cache.php'=>'WP Super Cache',
            'w3-total-cache/w3-total-cache.php'=>'W3 Total Cache', 'wp-fastest-cache/wpFastestCache.php'=>'WP Fastest Cache',
            'cache-enabler/cache-enabler.php'=>'Cache Enabler']);
        $external = apply_filters('vela_page_cache_external_providers', []);
        if (!is_array($external)) return $providers;
        foreach ($external as $label) {
            if (!is_string($label)) continue;
            $label = trim(sanitize_text_field($label));
            if ($label === '' || strlen($label) > 120 || in_array($label, $providers, true)) continue;
            $providers[] = $label;
            if (count($providers) >= 16) break;
        }
        return $providers;
    }

    public static function policy($module) {
        $key = ['mail_provider'=>'mail_policy','redirects'=>'redirect_policy','page_cache'=>'cache_policy'][$module] ?? '';
        $controls = self::controls();
        $value = $key ? $controls[$key] : 'auto';
        $allowed = $module === 'page_cache' ? ['auto','vela','external'] : ['auto','external'];
        return in_array($value, $allowed, true) ? $value : 'auto';
    }

    public static function state($key) {
        $saved = self::saved($key);
        $result = ['saved'=>$saved, 'effective'=>$saved, 'code'=>$saved ? 'on' : 'off', 'message'=>$saved ? '已开启' : '已关闭'];
        if (!$saved) return $result;
        $parents = ['auto_analyze'=>'inquiries','background_search'=>'inquiries','auto_assign'=>'inquiries','notify_child'=>'inquiries','notify_primary'=>'inquiries','redis'=>'page_cache'];
        if (isset($parents[$key]) && !self::state($parents[$key])['effective']) {
            return array_merge($result, ['effective'=>false, 'code'=>'parent', 'message'=>'已保存开启；因上级功能未生效，暂不执行']);
        }
        if ($key === 'auto_analyze') {
            $ai = wp_parse_args((array) get_option('vela_ai_settings', []), Vela_Inquiry_Schema::ai_defaults());
            if (empty($ai['api_key']) || empty($ai['model'])) return array_merge($result, ['effective'=>false,'code'=>'config','message'=>'已保存开启；需配置模型 API Key 和模型']);
        }
        $provider = '';
        if ($key === 'seo_output') $provider = Vela_SEO_Metadata::external_provider();
        if ($key === 'mail_provider' && self::policy($key) === 'auto') $provider = implode('、', Vela_Inquiry_Mail_Settings::detected_plugins());
        if ($key === 'redirects' && self::policy($key) === 'auto') $provider = implode('、', self::redirect_providers());
        if ($key === 'page_cache' && self::policy($key) === 'auto') $provider = implode('、', self::cache_providers());
        if ($provider) return array_merge($result, ['effective'=>false, 'code'=>'external', 'message'=>'已让位，由 ' . (is_string($provider) ? $provider : '其他插件') . ' 接管']);
        if (in_array($key, ['mail_provider','redirects','page_cache'], true) && self::policy($key) === 'external') {
            return array_merge($result, ['effective'=>false,'code'=>'external','message'=>'已指定由 WordPress／其他工具接管']);
        }
        if ($key === 'page_cache' && get_stylesheet() !== 'vela-shell') return array_merge($result, ['effective'=>false,'code'=>'theme','message'=>'已保存开启；需使用 Vela Theme']);
        if ($key === 'static_assets') {
            if (get_stylesheet() !== 'vela-shell') return array_merge($result, ['effective'=>false,'code'=>'theme','message'=>'已保存开启；需使用 Vela Theme']);
            $assets = wp_parse_args((array) get_option('vela_static_assets_settings', []), ['css'=>true,'js'=>false]);
            $result['message'] = empty($assets['css']) && empty($assets['js']) ? '总开关已开启；CSS 和 JavaScript 子功能均关闭' : '已开启；实际文件与内联回退请使用匿名检查确认';
        }
        if ($key === 'redis') $result['message'] = '已启用为页面缓存存储；连接结果请使用 Redis 连接检查确认';
        if ($key === 'reports') {
            $s = (array) get_option('vela_inquiry_settings', []); $selected = false;
            foreach ((array) ($s['report_schedules'] ?? []) as $item) if (!empty($item['enabled'])) $selected = true;
            if (!$selected) $result['message'] = '总开关已开启；尚未启用日报、周报或月报';
        }
        if ($key === 'search_services') {
            $s = (array) get_option('vela_seo_settings', []);
            if (empty($s['gsc_enabled']) && empty($s['indexnow_enabled'])) $result['message'] = '总开关已开启；尚未启用 Google 或 IndexNow';
        }
        return $result;
    }

    public static function on($key, $fresh = false) {
        if ($fresh) self::controls(true);
        return self::state($key)['effective'];
    }

    public static function notice($key) {
        $state = self::state($key);
        echo '<p class="vela-feature-status" data-feature="' . esc_attr($key) . '" data-state="' . esc_attr($state['code']) . '" role="status"><span class="vela-status-dot" aria-hidden="true"></span>' . esc_html($state['message']) . '</p>';
    }

    public static function policy_field($module, $name) {
        $cache = $module === 'page_cache';
        $id = 'vela-owner-' . $module;
        echo '<label class="vela-policy-label" for="' . esc_attr($id) . '">接管方式<select id="' . esc_attr($id) . '" name="' . esc_attr($name) . '">';
        $choices = ['auto'=>'自动协调（检测到已知同类插件时让位）'];
        if ($cache) $choices['vela'] = '由 Vela 缓存页面（手动确认缓存分工）';
        $choices['external'] = '由 WordPress／其他工具接管';
        foreach ($choices as $value=>$label) {
            echo '<option value="' . esc_attr($value) . '"' . selected(self::policy($module), $value, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select></label><p class="ss-field-help">让位时保留配置。检测包含已知页面缓存插件、可识别的 MU 文件和通过 Vela 扩展接口报告的主机缓存；未接入的服务器 / CDN 仍需结合实际响应核对。</p>';
    }

    public static function set($key, $enabled) {
        $map = self::storage();
        if (isset($map[$key])) {
            list($option, $field) = $map[$key];
            $value = $field === null ? ($enabled ? '1' : '0') : array_merge((array) get_option($option, []), [$field=>(bool) $enabled]);
            return get_option($option, null) === $value || update_option($option, $value, false);
        }
        $controls = self::controls(true);
        if (!array_key_exists($key, self::defaults()) || !is_bool(self::defaults()[$key])) return false;
        $controls[$key] = (bool) $enabled;
        return get_option(self::OPTION, []) === $controls || update_option(self::OPTION, $controls, false);
    }

    /** Apply only fields rendered by a form; disabled/omitted subchoices survive. */
    public static function save_fields($input, $persist = true) {
        if (!is_array($input)) return false;
        $controls = self::controls(true);
        foreach (self::defaults() as $key=>$default) {
            if (!array_key_exists($key, $input)) continue;
            if (is_bool($default)) {
                if (!is_string($input[$key]) || !in_array($input[$key], ['0','1'], true)) return false;
                $controls[$key] = $input[$key] === '1';
            } else {
                $allowed = $key === 'cache_policy' ? ['auto','vela','external'] : ['auto','external'];
                if (!is_string($input[$key]) || !in_array($input[$key], $allowed, true)) return false;
                $controls[$key] = $input[$key];
            }
        }
        return !$persist || get_option(self::OPTION, []) === $controls || update_option(self::OPTION, $controls, false);
    }

    public static function reconcile() {
        if (!self::on('auto_analyze')) {
            Vela_Queue::clear('vela_inquiry_analyze');
            Vela_Queue::clear('vela_manual_analyze');
        }
        if (!self::on('inquiries')) { Vela_Queue::clear('vela_inquiry_ai_test'); Vela_Queue::clear('vela_inquiry_analyze_once'); }
        Vela_Inquiry_Reports::schedule(true);
        Vela_SEO_Checker::schedule();
        Vela_SEO_404_Log::schedule();
        Vela_Static_Assets::schedule();
        Vela_Page_Cache::invalidate('feature-controls');
    }

    public static function render_inquiry_controls() {
        echo '<div id="ss-setting-workflow" data-setting="功能与流程" class="ss-settings-panel ss-card"><div class="ss-card-header"><h2>功能与流程</h2><p>保存后生效。关闭总开关保留配置和记录；重新开启不自动补跑暂停期间的历史询盘，可从列表手动分析。</p></div><div class="ss-card-body">';
        Vela_Admin_UI::toggle('feature_controls[inquiries]', '询盘接收与处理总开关', self::saved('inquiries'));
        self::notice('inquiries');
        echo '<p class="ss-field-help">关闭后表单接口返回暂停提示，后台录入、分析和分配也暂停；历史查看、设置和周期报表仍可使用。</p>';
        echo '<div class="vela-feature-children"><h3>子功能</h3>';
        foreach (['auto_analyze'=>'自动 AI 分析','background_search'=>'分析时搜索并核实客户信息','auto_assign'=>'分析后自动分配有效询盘','notify_child'=>'向子邮箱发送询盘通知','notify_primary'=>'向主邮箱发送分配及无可用邮箱通知'] as $key=>$label) {
            Vela_Admin_UI::toggle('feature_controls[' . $key . ']', $label, self::saved($key)); self::notice($key);
        }
        echo '</div><p class="ss-field-help">关闭自动分析后，新询盘保留为待分析；仍可手动分析。关闭自动分配后保留分析结论，可手动分配。通知开关也适用于手动分配；两个通知全关时仅分配，不发邮件。搜索核实开关同时适用于手动分析和 AI 测试。</p></div></div>';
    }
}
