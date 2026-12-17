<?php
if (!defined('ABSPATH')) exit;
require_once dirname(__DIR__) . '/class-admin-ui.php';

/** Bounded path-only observations of final WordPress 404 GET responses. */
final class Vela_SEO_404_Log {
    const OPTION = 'vela_seo_404_log';
    const SETTINGS = 'vela_seo_404_settings';
    const JOB = 'vela_seo_404_cleanup';
    const LIMIT = 200;
    const PER_MINUTE = 60;
    const DAYS = 30;

    public function __construct() {
        add_action('shutdown', [$this, 'record'], 999);
        add_action(self::JOB, [__CLASS__, 'cleanup']);
        add_action('admin_post_vela_seo_404_settings', [$this, 'save_settings']);
    }

    public static function enabled() {
        $settings = get_option(self::SETTINGS, []);
        return is_array($settings) && !empty($settings['enabled']);
    }

    public static function schedule() {
        if ((self::enabled() || get_option(self::OPTION, false) !== false) && !Vela_Queue::next_scheduled(self::JOB))
            Vela_Queue::recurring(time() + DAY_IN_SECONDS, DAY_IN_SECONDS, self::JOB);
    }

    /** Query values are never returned or persisted; skip special query routes. */
    public static function source($uri) {
        if (!is_string($uri) || strlen($uri) > 3500 || substr($uri, 0, 2) === '//') return false;
        $parts = wp_parse_url($uri);
        if (!is_array($parts) || isset($parts['scheme']) || isset($parts['host']) || isset($parts['fragment'])) return false;
        $args = []; parse_str($parts['query'] ?? '', $args);
        foreach (array_keys($args) as $key) if (in_array(strtolower($key), ['s','rest_route','preview','preview_id','preview_nonce','vela_preview','vela_revision','vela_preview_nonce','feed','_wpnonce'], true)) return false;
        $path = Vela_SEO_Redirects::path($parts['path'] ?? '');
        if (!$path || !Vela_SEO_Redirects::public_path($path)) return false;
        $home = Vela_SEO_Redirects::path(wp_parse_url(home_url('/'), PHP_URL_PATH) ?: '/');
        if ((rtrim($path, '/') ?: '/') === (rtrim($home ?: '/', '/') ?: '/')) return false;
        return rtrim($path, '/') ?: '/';
    }

    public static function entries($state, $now) {
        if (!is_array($state) || !isset($state['entries']) || !is_array($state['entries'])) return [];
        $entries = [];
        foreach ($state['entries'] as $hash => $row) {
            if (!is_array($row) || !isset($row['path'],$row['hits'],$row['first'],$row['last']) || !is_string($row['path'])
                || !is_int($row['hits']) || $row['hits'] < 1 || !is_int($row['first']) || !is_int($row['last'])
                || $row['first'] > $row['last'] || $row['last'] > $now || $row['last'] < $now - self::DAYS * DAY_IN_SECONDS
                || !is_string($hash) || !hash_equals(hash('sha256', $row['path']), $hash) || self::source($row['path']) !== $row['path']) continue;
            $entries[$hash] = $row;
        }
        uasort($entries, function ($a, $b) { return $b['last'] <=> $a['last']; });
        return array_slice($entries, 0, self::LIMIT, true);
    }

    /** Quiet SQL CAS: log failures must never print SQL errors in a public page. */
    private static function swap($old, $next) {
        global $wpdb;
        $quiet = $wpdb->suppress_errors(true);
        try {
            if ($old === false) $ok = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::OPTION, maybe_serialize($next))) === 1;
            else $ok = $wpdb->update($wpdb->options, ['option_value'=>maybe_serialize($next)], ['option_name'=>self::OPTION,'option_value'=>maybe_serialize($old)], ['%s'], ['%s','%s']) === 1;
        } finally { $wpdb->suppress_errors($quiet); }
        // This option is never autoloaded; keep the site's shared alloptions cache intact.
        wp_cache_delete(self::OPTION, 'options'); wp_cache_delete('notoptions', 'options');
        return $ok;
    }

    /** Three retries retain concurrent hits without locks or unbounded work. */
    public static function observe($path, $now) {
        if (!self::enabled() || !is_int($now) || !is_string($path) || self::source($path) !== $path) return false;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            wp_cache_delete(self::OPTION, 'options');
            $old = get_option(self::OPTION, false);
            if ($old !== false && (!is_array($old) || !isset($old['entries'],$old['window'],$old['writes']) || !is_array($old['entries']) || !is_int($old['window']) || !is_int($old['writes']) || $old['writes'] < 0)) return false;
            $window = intdiv($now, 60);
            $writes = $old !== false && $old['window'] === $window ? $old['writes'] : 0;
            if ($writes >= self::PER_MINUTE) return false;
            $entries = self::entries($old, $now); $hash = hash('sha256', $path);
            if (isset($entries[$hash])) {
                $entries[$hash]['hits'] = min(2147483647, $entries[$hash]['hits'] + 1); $entries[$hash]['last'] = $now;
            } else {
                if (count($entries) >= self::LIMIT) array_pop($entries);
                $entries[$hash] = ['path'=>$path,'hits'=>1,'first'=>$now,'last'=>$now];
            }
            $next = ['entries'=>$entries,'window'=>$window,'writes'=>$writes + 1];
            if (self::swap($old, $next)) return true;
        }
        return false;
    }

    public function record() {
        if (!self::enabled() || !is_404() || http_response_code() !== 404 || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET'
            || is_admin() || wp_doing_ajax() || wp_doing_cron() || (defined('REST_REQUEST') && REST_REQUEST)
            || $_POST || is_preview() || is_search() || is_feed() || is_robots() || is_trackback() || is_embed()
            || !empty($_SERVER['HTTP_AUTHORIZATION']) || !empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) return;
        $home = wp_parse_url(home_url('/'));
        $host = strtolower($_SERVER['HTTP_HOST'] ?? '');
        $expected = strtolower($home['host'] ?? '') . (isset($home['port']) ? ':' . $home['port'] : '');
        if ($host !== $expected || (is_ssl() ? 'https' : 'http') !== ($home['scheme'] ?? '')) return;
        $path = self::source($_SERVER['REQUEST_URI'] ?? '');
        if ($path) self::observe($path, time());
    }

    public static function cleanup() {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            wp_cache_delete(self::OPTION, 'options'); $old = get_option(self::OPTION, false);
            if (!is_array($old) || !isset($old['entries']) || !is_array($old['entries'])) return;
            $entries = self::entries($old, time());
            if ($entries == $old['entries']) return;
            $next = $old; $next['entries'] = $entries;
            if (self::swap($old, $next)) return;
        }
    }

    public function save_settings() {
        if (!current_user_can('manage_options')) wp_die('权限不足', '', ['response'=>403]);
        check_admin_referer('vela_seo_404_settings');
        $enabled = isset($_POST['enabled']) && is_string($_POST['enabled']) ? wp_unslash($_POST['enabled']) : '';
        if (!in_array($enabled, ['0','1'], true)) wp_die('表单不完整，请重新打开设置。', '', ['back_link'=>true]);
        $next = ['enabled'=>$enabled === '1'];
        if (get_option(self::SETTINGS, []) !== $next && !update_option(self::SETTINGS, $next, false)) wp_die('设置保存失败，原设置保留。', '', ['back_link'=>true]);
        self::schedule();
        wp_safe_redirect(add_query_arg(['page'=>'vela-seo','tab'=>'404','log_saved'=>'1'], admin_url('admin.php'))); exit;
    }

    public static function render() {
        if (!current_user_can('manage_options')) return;
        $entries = self::entries(get_option(self::OPTION, false), time());
        $query = isset($_GET['q']) && is_string($_GET['q']) ? sanitize_text_field(wp_unslash($_GET['q'])) : '';
        $query = substr($query, 0, 120);
        if ($query !== '') $entries = array_filter($entries, function ($row) use ($query) { return stripos($row['path'], $query) !== false || stripos(rawurldecode($row['path']), $query) !== false; });
        $rules = Vela_SEO_Redirects::validate_rules(Vela_SEO_Redirects::state()['rules'] ?? []); $map = [];
        if (!is_wp_error($rules)) foreach ($rules as $rule) $map[$rule['source']] = $rule;
        if (isset($_GET['log_saved'])) echo '<div role="status" class="ss-notice ss-notice--success" role="status"><p>404 记录设置已保存。</p></div>';
        ?>
        <style>.vela-404-row{display:flex;justify-content:space-between;align-items:center;gap:16px;padding:18px 0;border-bottom:1px solid #e2e8f0}.vela-404-path{min-width:0;overflow-wrap:anywhere}.vela-404-actions{flex-shrink:0}.vela-404-search{display:flex;gap:8px;flex-wrap:wrap}.vela-404-search input{min-width:0;max-width:100%}@media(max-width:782px){.vela-404-row{flex-direction:column;align-items:flex-start}}</style>
        <div class="ss-card bg-white border border-slate-200 rounded-2xl mb-5" style="padding:24px">
            <h2 style="margin-top:0">404 访问记录</h2>
            <p>查看实际返回 404 的公开 GET 路径，找出仍被访问的旧网址。次数为已记录请求数，包含爬虫与重复访问。</p>
            <p>仅保存路径、次数、首次及最近时间，不保存查询参数、IP、访客信息或来源网址。最多保留 <?php echo (int) self::LIMIT; ?> 个最近路径，每分钟最多记录 <?php echo (int) self::PER_MINUTE; ?> 次，最近访问超过 <?php echo (int) self::DAYS; ?> 天的记录定期清理。</p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="vela_seo_404_settings"><?php wp_nonce_field('vela_seo_404_settings'); ?>
                <?php Vela_Admin_UI::toggle('enabled','启用 404 访问记录',self::enabled(),'vela-404-enabled'); ?>
                <button type="submit" class="button button-primary">保存记录设置</button>
            </form>
            <p class="description">关闭后停止新增，已有记录继续保留至过期。后台、API、预览、搜索、订阅、表单、授权请求和已跳转响应不计入。服务器 / CDN 未进入 WordPress 的 404 无法记录。</p>
        </div>
        <div class="ss-card bg-white border border-slate-200 rounded-2xl" style="padding:24px">
            <h2 style="margin-top:0">最近路径（<?php echo count($entries); ?>）</h2>
            <form class="vela-404-search" method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>"><input type="hidden" name="page" value="vela-seo"><input type="hidden" name="tab" value="404"><label class="screen-reader-text" for="vela-404-q">搜索 404 路径</label><input type="search" id="vela-404-q" name="q" maxlength="120" placeholder="搜索路径" value="<?php echo esc_attr($query); ?>"><button class="button" type="submit">搜索路径</button></form>
            <?php if (!$entries) echo '<p>暂无匹配记录。开启后，真实的公开 404 请求会在这里汇总。</p>'; ?>
            <?php foreach ($entries as $row) : $rule = $map[$row['path']] ?? null;
                $args = $rule ? ['edit'=>$rule['id']] : ['source'=>$row['path']];
                $url = add_query_arg(array_merge(['page'=>'vela-seo','tab'=>'redirects'], $args), admin_url('admin.php')); ?>
                <div class="vela-404-row"><div class="vela-404-path"><strong><?php echo esc_html(rawurldecode($row['path'])); ?></strong><p><?php echo (int) $row['hits']; ?> 次 · <?php echo $rule ? ($rule['enabled'] ? '已配置启用规则' : '已配置停用规则') : '尚未配置重定向'; ?></p><p class="description">首次：<?php echo esc_html(wp_date('Y-m-d H:i:s', $row['first'])); ?><br>最近：<?php echo esc_html(wp_date('Y-m-d H:i:s', $row['last'])); ?></p></div><div class="vela-404-actions"><a class="button" href="<?php echo esc_url($url); ?>"><?php echo $rule ? '编辑重定向' : '建立重定向'; ?></a></div></div>
            <?php endforeach; ?>
            <p class="description">建立重定向只会打开表单并预填来源，填写目标并保存后才生效。已建立规则的历史 404 次数不会自动清零。</p>
        </div>
        <?php
    }
}
