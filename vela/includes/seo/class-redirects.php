<?php
if (!defined('ABSPATH')) exit;
require_once dirname(__DIR__) . '/class-admin-ui.php';

/** Explicit same-site path redirects, before HTML cache and canonical redirects. */
final class Vela_SEO_Redirects {
    const OPTION = 'vela_seo_redirects';
    const ENABLED_OPTION = 'vela_seo_redirects_enabled';
    const LIMIT = 200;

    public function __construct() {
        add_action('template_redirect', [$this, 'redirect'], -110);
        add_action('admin_post_vela_seo_redirect', [$this, 'save_action']);
        add_action('admin_post_vela_seo_redirect_control', [$this, 'save_control']);
        add_action('admin_post_vela_seo_redirect_test', [$this, 'test_action']);
    }

    public static function enabled() { return class_exists('Vela_Features') ? Vela_Features::on('redirects') : get_option(self::ENABLED_OPTION, '1') !== '0'; }

    public function save_control() {
        if (!current_user_can('manage_options')) wp_die('权限不足');
        check_admin_referer('vela_seo_redirect_control');
        $value = $_POST['redirects_enabled'] ?? null;
        if (!is_string($value) || !in_array($value, ['0','1'], true)) wp_die('开关表单不完整，请重新加载。');
        if (class_exists('Vela_Features') && isset($_POST['feature_controls']) && !Vela_Features::save_fields(wp_unslash($_POST['feature_controls']))) wp_die('接管方式保存失败。');
        if (get_option(self::ENABLED_OPTION, null) !== $value && !update_option(self::ENABLED_OPTION, $value, false)) wp_die('开关保存失败，原设置保留。');
        if (class_exists('Vela_Page_Cache')) Vela_Page_Cache::invalidate('redirects-control');
        wp_safe_redirect(self::admin_url(['control_saved'=>'1'])); exit;
    }

    public static function state() {
        $stored = get_option(self::OPTION, false);
        return is_array($stored) ? $stored : ['revision'=>'initial', 'rules'=>[]];
    }

    private static function error($message) { return new WP_Error('vela_redirect', $message); }

    private static function origin($parts) {
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])) return '';
        $scheme = strtolower($parts['scheme']);
        if (!in_array($scheme, ['http','https'], true)) return '';
        return $scheme . '://' . strtolower($parts['host']) . ':' . ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
    }

    /** Reject ambiguous encoded separators, nested encoding and dot segments. */
    public static function path($path) {
        if (!is_string($path) || $path === '' || strlen($path) > 1500 || $path[0] !== '/' || strpos($path, '//') !== false
            || preg_match('/%(?![a-f0-9]{2})|%(?:2f|5c|25)/i', $path)) return false;
        $decoded = rawurldecode($path);
        if (!preg_match('//u', $decoded) || preg_match('/[\x00-\x20\x7f\\\\?#<>\"]/', $decoded)) return false;
        $segments = explode('/', $decoded);
        foreach ($segments as $segment) if ($segment === '.' || $segment === '..') return false;
        return implode('/', array_map('rawurlencode', $segments));
    }

    private static function key($path) { return rtrim($path, '/') ?: '/'; }

    public static function public_path($path) {
        $base = self::path(wp_parse_url(home_url('/'), PHP_URL_PATH) ?: '/');
        if ($base === false || ($base !== '/' && strpos($path . '/', rtrim($base, '/') . '/') !== 0)) return false;
        $relative = substr($path, strlen(rtrim($base, '/')));
        // Include index.php routes used by some WordPress permalink setups.
        $relative = preg_replace('~^/index\.php(?=/)~i', '', $relative);
        if (preg_match('~^/(?:wp-admin|wp-json|wp-content|wp-includes)(?:/|$)|^/(?:wp-login|wp-cron|xmlrpc|wp-comments-post|wp-signup|wp-activate)\.php(?:/|$)|^/robots\.txt$|(?:^|/)(?:wp-sitemap[^/]*|[^/]*sitemap[^/]*)\.xml$~i', $relative)) return false;
        // WordPress can be installed in a different directory from home_url.
        foreach ([admin_url('/'), site_url('/wp-login.php'), site_url('/wp-cron.php'), site_url('/xmlrpc.php')] as $url) {
            $reserved = self::path(wp_parse_url($url, PHP_URL_PATH) ?: '/');
            if ($reserved && (self::key($path) === self::key($reserved) || strpos($path, rtrim($reserved, '/') . '/') === 0)) return false;
        }
        return true;
    }

    private static function safe_query($query) {
        if (!is_string($query) || strlen($query) > 2000 || preg_match('/%(?![a-f0-9]{2})|[\x00-\x20\x7f<>\"\\\\]/i', $query)) return false;
        if (preg_match('/[\x00-\x1f\x7f]/', rawurldecode($query))) return false;
        $args = []; parse_str($query, $args);
        foreach (array_keys($args) as $key) {
            if (in_array(strtolower($key), ['s','rest_route','preview','preview_id','preview_nonce','vela_preview','vela_revision','vela_preview_nonce','feed','_wpnonce'], true)) return false;
        }
        return true;
    }

    public static function sanitize_rule($input) {
        if (!is_array($input)) return self::error('重定向规则格式不正确。');
        foreach (['source','target','status','query','enabled'] as $field) if (!isset($input[$field]) || !is_scalar($input[$field])) return self::error('重定向表单不完整，请重新打开。');
        $source = self::path(trim((string) $input['source']));
        $home_path = self::path(wp_parse_url(home_url('/'), PHP_URL_PATH) ?: '/');
        if ($source === false || self::key($source) === self::key($home_path ?: '/') || !self::public_path($source)) return self::error('来源须为本站公开路径，不能包含查询参数、首页或 WordPress 系统路径。');
        $target = trim((string) $input['target']);
        if ($target === '' || strlen($target) > 3000 || preg_match('/[\x00-\x20\x7f<>\"\\\\]/', $target)) return self::error('目标网址格式不正确。');
        $base = wp_parse_url(home_url('/'));
        if ($target[0] === '/' && substr($target, 0, 2) !== '//') {
            $prefix = $base['scheme'] . '://' . $base['host'] . (isset($base['port']) ? ':' . $base['port'] : '');
            $target = $prefix . $target;
        }
        $parts = wp_parse_url($target);
        if (self::origin($parts) === '' || self::origin($parts) !== self::origin($base)) return self::error('目标须为本站路径或与本站同协议、域名和端口的完整网址。');
        $path = self::path($parts['path'] ?? '/');
        if ($path === false || !self::public_path($path) || !self::safe_query($parts['query'] ?? '')
            || preg_match('/[\x00-\x20\x7f<>\"\\\\]|%(?![a-f0-9]{2})/i', $parts['fragment'] ?? '')
            || preg_match('/[\x00-\x1f\x7f]/', rawurldecode($parts['fragment'] ?? ''))) return self::error('目标包含不支持的路径、查询参数或片段。');
        if (self::key($source) === self::key($path)) return self::error('来源和目标不能是同一路径，改变查询参数或末尾斜杠也会产生循环。');
        if (!in_array((string) $input['status'], ['301','302','307','308'], true) || !in_array($input['query'], ['drop','preserve'], true)
            || !in_array((string) $input['enabled'], ['0','1'], true)) return self::error('请选择有效的状态码、查询参数策略和启用状态。');
        $url = $base['scheme'] . '://' . $base['host'] . (isset($base['port']) ? ':' . $base['port'] : '') . $path;
        if (isset($parts['query']) && $parts['query'] !== '') $url .= '?' . $parts['query'];
        if (isset($parts['fragment']) && $parts['fragment'] !== '') $url .= '#' . $parts['fragment'];
        return ['source'=>self::key($source), 'target'=>$url, 'status'=>(int) $input['status'], 'query'=>$input['query'], 'enabled'=>(bool) $input['enabled']];
    }

    /** Validate every rule, including duplicates among disabled rules and active graph cycles. */
    public static function validate_rules($rules) {
        if (!is_array($rules) || count($rules) > self::LIMIT) return self::error('最多保存 ' . self::LIMIT . ' 条重定向规则。');
        $clean = []; $sources = []; $graph = [];
        foreach ($rules as $rule) {
            if (!is_array($rule) || !isset($rule['id']) || !is_string($rule['id']) || !preg_match('/^[a-f0-9]{32}$/D', $rule['id']) || isset($clean[$rule['id']])) return self::error('规则标识无效或重复。');
            if (!isset($rule['enabled']) || !in_array($rule['enabled'], [true,false,0,1,'0','1'], true)) return self::error('规则启用状态无效。');
            $input = $rule; $input['enabled'] = !empty($rule['enabled']) ? '1' : '0';
            $value = self::sanitize_rule($input);
            if (is_wp_error($value)) return $value;
            if (isset($sources[$value['source']])) return self::error('该来源路径已存在规则，请编辑已有规则。');
            $sources[$value['source']] = true;
            $clean[$rule['id']] = ['id'=>$rule['id']] + $value;
            if ($value['enabled']) $graph[$value['source']] = self::key(wp_parse_url($value['target'], PHP_URL_PATH));
        }
        foreach ($graph as $source => $target) {
            $seen = [$source=>true];
            while (isset($graph[$target])) {
                if (isset($seen[$target])) return self::error('这些规则会产生循环跳转，请修改目标或停用冲突规则。');
                $seen[$target] = true; $target = $graph[$target];
            }
        }
        return array_values($clean);
    }

    /** Atomic compare-and-swap also protects the first save on WordPress 6.0. */
    public static function change($command, $id, $input, $revision) {
        global $wpdb;
        wp_cache_delete(self::OPTION, 'options');
        wp_cache_delete('alloptions', 'options');
        $stored = get_option(self::OPTION, false);
        $old = $stored === false ? ['revision'=>'initial', 'rules'=>[]] : $stored;
        if (!is_array($old) || !isset($old['revision'], $old['rules']) || !is_array($old['rules']) || !is_string($revision)
            || !is_string($old['revision']) || !hash_equals($old['revision'], $revision)) return self::error('规则已在其他窗口更新，请重新加载后再保存。');
        if (!in_array($command, ['save','toggle','delete'], true) || !is_string($id)) return self::error('操作格式不正确。');
        $rules = $old['rules']; $found = null;
        foreach ($rules as $index => $rule) if (is_array($rule) && ($rule['id'] ?? '') === $id) $found = $index;
        if ($id !== '' && $found === null) return self::error('规则已不存在，请重新加载。');
        if ($command === 'save') {
            $value = self::sanitize_rule($input);
            if (is_wp_error($value)) return $value;
            $value = ['id'=>$id ?: str_replace('-', '', wp_generate_uuid4())] + $value;
            if ($found === null) $rules[] = $value; else $rules[$found] = $value;
        } else {
            if ($found === null) return self::error('请选择要操作的规则。');
            if ($command === 'delete') array_splice($rules, $found, 1);
            else $rules[$found]['enabled'] = !$rules[$found]['enabled'];
        }
        $rules = self::validate_rules($rules);
        if (is_wp_error($rules)) return $rules;
        $next = ['revision'=>str_replace('-', '', wp_generate_uuid4()), 'rules'=>$rules];
        if ($stored === false) $ok = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::OPTION, maybe_serialize($next))) === 1;
        else $ok = $wpdb->update($wpdb->options, ['option_value'=>maybe_serialize($next)], ['option_name'=>self::OPTION, 'option_value'=>maybe_serialize($stored)], ['%s'], ['%s','%s']) === 1;
        wp_cache_delete(self::OPTION, 'options'); wp_cache_delete('notoptions', 'options'); wp_cache_delete('alloptions', 'options');
        if (!$ok) return self::error('规则已在其他窗口更新，或数据库写入失败。原规则未被本次操作覆盖，请重新加载后再试。');
        if (class_exists('Vela_Page_Cache')) Vela_Page_Cache::invalidate('redirects');
        do_action('vela_seo_redirects_changed', $next);
        if (get_option(self::OPTION, false) !== $next) return self::error('规则读取校验失败，请重新加载确认当前状态。');
        return $next;
    }

    public static function decision($uri, $method = 'GET') {
        if (!self::enabled()) return false;
        if (!in_array($method, ['GET','HEAD'], true) || !is_string($uri) || strlen($uri) > 3500 || substr($uri, 0, 2) === '//') return false;
        $parts = wp_parse_url($uri);
        if (!is_array($parts) || isset($parts['scheme']) || isset($parts['host']) || isset($parts['fragment']) || !self::safe_query($parts['query'] ?? '')) return false;
        $path = self::path($parts['path'] ?? '');
        if (!$path || !self::public_path($path)) return false;
        $rules = self::validate_rules(self::state()['rules'] ?? null);
        if (is_wp_error($rules)) return false;
        foreach ($rules as $rule) {
            if (!$rule['enabled'] || $rule['source'] !== self::key($path)) continue;
            $target = $rule['target'];
            if ($rule['query'] === 'preserve' && !empty($parts['query'])) {
                $dest = wp_parse_url($target); $incoming = []; $configured = [];
                parse_str($parts['query'], $incoming); parse_str($dest['query'] ?? '', $configured);
                $query = http_build_query(array_merge($incoming, $configured), '', '&', PHP_QUERY_RFC3986);
                if (!self::safe_query($query)) return false;
                $target = explode('?', explode('#', $target, 2)[0], 2)[0] . ($query !== '' ? '?' . $query : '') . (isset($dest['fragment']) ? '#' . $dest['fragment'] : '');
            }
            return ['target'=>$target, 'status'=>$rule['status'], 'id'=>$rule['id']];
        }
        return false;
    }

    public function redirect() {
        if (is_admin() || wp_doing_ajax() || wp_doing_cron() || (defined('REST_REQUEST') && REST_REQUEST) || headers_sent()
            || $_POST || !empty($_SERVER['HTTP_AUTHORIZATION']) || !empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])
            || is_preview() || is_search() || is_feed() || is_robots() || is_trackback() || is_embed()) return;
        // Do not redirect private/password content even when the administrator can view it.
        $post = is_singular() ? get_post(get_queried_object_id()) : null;
        if ($post && ($post->post_status !== 'publish' || $post->post_password !== '' || $post->post_type === 'attachment')) return;
        $base = wp_parse_url(home_url('/'));
        $request_origin = self::origin(wp_parse_url((is_ssl() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? '')));
        if ($request_origin === '' || $request_origin !== self::origin($base)) return;
        $decision = self::decision($_SERVER['REQUEST_URI'] ?? '', $_SERVER['REQUEST_METHOD'] ?? '');
        if (!$decision) return;
        nocache_headers();
        if (wp_safe_redirect($decision['target'], $decision['status'], 'Vela')) exit;
    }

    private static function admin_url($args = []) {
        return add_query_arg(array_merge(['page'=>'vela-seo','tab'=>'redirects'], $args), admin_url('admin.php'));
    }

    public function save_action() {
        if (!current_user_can('manage_options')) wp_die('权限不足', '', ['response'=>403]);
        check_admin_referer('vela_seo_redirect');
        $post = wp_unslash($_POST);
        $command = isset($post['command']) && is_string($post['command']) ? $post['command'] : '';
        $id = isset($post['id']) && is_string($post['id']) ? $post['id'] : '';
        $revision = isset($post['revision']) && is_string($post['revision']) ? $post['revision'] : '';
        $result = self::change($command, $id, $post, $revision);
        if (is_wp_error($result)) {
            $draft = [];
            if ($command === 'save') foreach (['source','target','status','query','enabled'] as $field) $draft[$field] = isset($post[$field]) && is_scalar($post[$field]) ? substr((string) $post[$field], 0, 3000) : '';
            set_transient('vela_redirect_notice_' . get_current_user_id(), ['error'=>$result->get_error_message(), 'draft'=>$draft, 'id'=>$id], 10 * MINUTE_IN_SECONDS);
            wp_safe_redirect(self::admin_url($id !== '' ? ['edit'=>$id] : []));
        } else wp_safe_redirect(self::admin_url(['redirect_saved'=>'1']));
        exit;
    }

    /** Read-only simulation against saved rules; never sends an HTTP request. */
    public function test_action() {
        if (!current_user_can('manage_options')) wp_die('权限不足', '', ['response'=>403]);
        check_admin_referer('vela_seo_redirect_test');
        $input=isset($_POST['test_path']) && is_string($_POST['test_path']) ? trim(wp_unslash($_POST['test_path'])) : '';
        $path=self::path($input);
        $result=['path'=>is_string($input) ? substr($input,0,1500) : '', 'enabled'=>self::enabled(), 'decision'=>false, 'error'=>''];
        if ($path===false || strpos($input,'?')!==false || strpos($input,'#')!==false || !self::public_path($path)) {
            $result['error']='输入本站公开路径（从 / 开始），不含查询参数或 # 片段。';
        } else {
            $result['path']=$path;
            $result['decision']=self::decision($path,'GET');
        }
        set_transient('vela_redirect_test_' . get_current_user_id(), $result, 5 * MINUTE_IN_SECONDS);
        wp_safe_redirect(self::admin_url(['redirect_test'=>'1'])); exit;
    }

    private static function hidden($state, $id, $command) {
        echo '<input type="hidden" name="action" value="vela_seo_redirect"><input type="hidden" name="command" value="' . esc_attr($command) . '"><input type="hidden" name="id" value="' . esc_attr($id) . '"><input type="hidden" name="revision" value="' . esc_attr($state['revision'] ?? '') . '">';
        wp_nonce_field('vela_seo_redirect');
    }

    public static function render() {
        if (!current_user_can('manage_options')) return;
        $state = self::state(); $rules = $state['rules'] ?? []; $edit = isset($_GET['edit']) && is_string($_GET['edit']) ? wp_unslash($_GET['edit']) : '';
        $value = ['source'=>'','target'=>'','status'=>301,'query'=>'drop','enabled'=>true];
        foreach ((array) $rules as $rule) if (is_array($rule) && ($rule['id'] ?? '') === $edit) $value = $rule;
        // Opening a 404 record supplies a source only, never an enabled rule.
        if ($edit === '' && isset($_GET['source']) && is_string($_GET['source'])) {
            $probe = self::sanitize_rule(['source'=>wp_unslash($_GET['source']),'target'=>home_url('/'),'status'=>'302','query'=>'drop','enabled'=>'1']);
            if (!is_wp_error($probe)) $value['source'] = $probe['source'];
        }
        $notice_key = 'vela_redirect_notice_' . get_current_user_id(); $notice = get_transient($notice_key);
        if (is_array($notice)) {
            delete_transient($notice_key);
            echo '<div role="alert" class="ss-notice ss-notice--error" role="alert"><p>' . esc_html($notice['error'] ?? '') . '</p></div>';
            if (!empty($notice['draft']) && ($notice['id'] ?? '') === $edit) $value = array_merge($value, $notice['draft']);
        }
        if (isset($_GET['redirect_saved'])) echo '<div role="status" class="ss-notice ss-notice--success" role="status"><p>重定向规则已保存。</p></div>';
        ?>
        <style>.vela-redirect-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px}.vela-redirect-grid input,.vela-redirect-grid select{width:100%;max-width:100%;box-sizing:border-box}.vela-redirect-grid label{display:block;font-weight:600;margin-bottom:6px}.vela-redirect-rule{display:flex;gap:16px;align-items:center;justify-content:space-between;padding:18px 0;border-bottom:1px solid #e2e8f0}.vela-redirect-paths{min-width:0;overflow-wrap:anywhere}.vela-redirect-actions{display:flex;gap:8px;flex-wrap:wrap;flex-shrink:0}.vela-redirect-actions form{margin:0}@media(max-width:782px){.vela-redirect-grid{grid-template-columns:minmax(0,1fr)}.vela-redirect-rule{align-items:flex-start;flex-direction:column}.vela-redirect-actions{flex-shrink:1}}</style>
        <div class="ss-card bg-white border border-slate-200 rounded-2xl mb-5" style="padding:24px">
            <h2 style="margin-top:0">重定向管理</h2>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="vela_seo_redirect_control">
                <?php wp_nonce_field('vela_seo_redirect_control'); Vela_Admin_UI::toggle('redirects_enabled','启用 Vela 重定向',class_exists('Vela_Features') ? Vela_Features::saved('redirects') : self::enabled()); ?>
                <?php if (class_exists('Vela_Features')) { Vela_Features::notice('redirects'); Vela_Features::policy_field('redirects', 'feature_controls[redirect_policy]'); } ?>
                <p>由其他插件接管重定向时可关闭；所有规则保留。修改后保存生效。</p><button type="submit" class="ss-button">保存重定向开关</button>
                <?php if (isset($_GET['control_saved'])) echo '<p role="status">重定向开关已保存。</p>'; ?>
            </form>
            <p>用于网址迁移。按本站路径匹配，末尾斜杠视为相同路径；只接受本站目标。不会自动为网址变更创建规则。</p>
            <p>支持最多 <?php echo (int) self::LIMIT; ?> 条规则。后台、API、系统路径、预览、搜索、订阅与表单提交不跳转。301 / 308 可能被浏览器或 CDN 长期缓存；测试时可先使用 302。</p>
            <h3><?php echo $edit !== '' ? '编辑规则' : '添加规则'; ?></h3>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php self::hidden($state, $edit, 'save'); ?>
                <div class="vela-redirect-grid">
                    <div><label for="vela-redirect-source">来源路径</label><input id="vela-redirect-source" name="source" type="text" required maxlength="1500" placeholder="/old-page/" value="<?php echo esc_attr($value['source']); ?>"><p class="description">从 / 开始，不含域名、查询参数或 # 片段。子目录站点需包含站点目录。</p></div>
                    <div><label for="vela-redirect-target">目标路径或本站网址</label><input id="vela-redirect-target" name="target" type="text" required maxlength="3000" placeholder="/new-page/" value="<?php echo esc_attr($value['target']); ?>"><p class="description">可包含查询参数及 # 片段。</p></div>
                    <div><label for="vela-redirect-status">跳转状态码</label><select id="vela-redirect-status" name="status"><?php foreach ([301=>'301 · 永久跳转',302=>'302 · 临时跳转',307=>'307 · 临时跳转',308=>'308 · 永久跳转'] as $code=>$label) echo '<option value="' . (int) $code . '" ' . selected((string) $value['status'], (string) $code, false) . '>' . esc_html($label) . '</option>'; ?></select></div>
                    <div><label for="vela-redirect-query">访客查询参数</label><select id="vela-redirect-query" name="query"><option value="drop" <?php selected($value['query'], 'drop'); ?>>丢弃访客查询参数</option><option value="preserve" <?php selected($value['query'], 'preserve'); ?>>保留（目标中配置的同名参数优先）</option></select></div>
                    <div><?php Vela_Admin_UI::toggle('enabled','启用此规则',!empty($value['enabled']),'vela-redirect-enabled'); ?></div>
                </div>
                <p><button type="submit" class="button button-primary"><?php echo $edit !== '' ? '保存修改' : '添加规则'; ?></button> <?php if ($edit !== '') : ?><a class="button" href="<?php echo esc_url(self::admin_url()); ?>">取消编辑</a><?php endif; ?></p>
            </form>
        </div>
        <div class="ss-card bg-white border border-slate-200 rounded-2xl" style="padding:24px;margin-top:20px">
            <h2 style="margin-top:0">测试已保存规则</h2>
            <p>只按当前保存规则模拟一个 GET 路径匹配；不保存规则、不请求目标网址，也不检查其他插件、WordPress Canonical 或服务器跳转。</p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="vela_seo_redirect_test">
                <?php wp_nonce_field('vela_seo_redirect_test'); ?>
                <label for="vela-redirect-test-path">本站公开路径（不含查询参数）</label>
                <input id="vela-redirect-test-path" name="test_path" type="text" maxlength="1500" value="" placeholder="/old-page/" style="width:100%;max-width:640px;box-sizing:border-box">
                <p><button type="submit" class="ss-button">模拟 GET 匹配</button></p>
            </form>
            <?php
            if (isset($_GET['redirect_test'])) {
                $test=get_transient('vela_redirect_test_' . get_current_user_id());
                if (is_array($test)) {
                    if (!empty($test['error'])) echo '<p role="alert">' . esc_html($test['error']) . '</p>';
                    elseif (!empty($test['decision']) && is_array($test['decision'])) {
                        echo '<p role="status">GET ' . esc_html($test['path']) . ' 会命中规则并返回 HTTP ' . (int)$test['decision']['status'] . ' → ' . esc_html($test['decision']['target']) . '。不会继续请求目标或模拟后续多步跳转。</p>';
                    } else {
                        $reason=empty($test['enabled']) ? 'Vela 重定向当前未生效（总开关关闭或由外部提供方接管）。' : '当前保存的启用规则中没有匹配此路径的规则。';
                        echo '<p role="status">GET ' . esc_html($test['path']) . '：' . esc_html($reason) . '</p>';
                    }
                    delete_transient('vela_redirect_test_' . get_current_user_id());
                }
            }
            ?>
        </div>
        <div class="ss-card bg-white border border-slate-200 rounded-2xl" style="padding:24px">
            <h2 style="margin-top:0">已保存规则（<?php echo count((array) $rules); ?>）</h2>
            <?php if (!$rules) echo '<p>暂无重定向规则。</p>'; ?>
            <?php foreach ((array) $rules as $rule) : if (!is_array($rule) || !isset($rule['id'],$rule['source'],$rule['target'],$rule['status'],$rule['enabled'],$rule['query'])) continue; ?>
                <div class="vela-redirect-rule">
                    <div class="vela-redirect-paths"><strong><?php echo esc_html($rule['source']); ?></strong><div>→ <?php echo esc_html($rule['target']); ?></div><p class="description"><?php echo (int) $rule['status']; ?> · <?php echo $rule['enabled'] ? '启用' : '停用'; ?> · <?php echo $rule['query'] === 'preserve' ? '保留访客查询参数' : '丢弃访客查询参数'; ?></p></div>
                    <div class="vela-redirect-actions"><a class="button" href="<?php echo esc_url(self::admin_url(['edit'=>$rule['id']])); ?>">编辑</a><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php self::hidden($state, $rule['id'], 'toggle'); Vela_Admin_UI::action_toggle('规则 ' . $rule['source'], !empty($rule['enabled'])); ?></form><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php self::hidden($state, $rule['id'], 'delete'); ?><button type="submit" class="button">删除</button></form></div>
                </div>
            <?php endforeach; ?>
            <p class="description">每条规则的开关点击立即保存；总开关关闭时，规则保留但不执行。重复来源与循环规则会被拒绝。已有多步跳转不会自动合并，请直接指向最终网址。若同时使用其他重定向插件，请避免为同一路径重复配置。</p>
        </div>
        <?php
    }
}
