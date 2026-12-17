<?php
if (!defined('ABSPATH')) exit;

/** Optional Cloudflare purge integration; independent of Vela's local HTML cache. */
final class Vela_Edge_Cache {
    const OPTION = 'vela_edge_cache_settings';
    const STATUS = 'vela_edge_cache_status';
    const PENDING = 'vela_edge_cache_pending_purge';
    const JOB = 'vela_edge_cache_purge';
    const API = 'https://api.cloudflare.com/client/v4';
    const MAX_TARGETS = 30;

    public function __construct() {
        add_action('admin_post_vela_edge_cache_save', [$this, 'save']);
        add_action('admin_post_vela_edge_cache_probe', [$this, 'probe']);
        add_action('admin_post_vela_edge_cache_purge', [$this, 'purge']);
        add_action('vela_page_cache_invalidated', [$this, 'queue_purge'], 10, 2);
        add_action(self::JOB, [$this, 'dispatch']);
    }

    public static function settings() {
        $stored = (array) get_option(self::OPTION, []);
        return [
            'enabled' => !empty($stored['enabled']) && !empty($stored['confirmed_full_zone']),
            'zone_id' => is_string($stored['zone_id'] ?? null) ? $stored['zone_id'] : '',
            'zone_name' => self::valid_hostname($stored['zone_name'] ?? '') ? strtolower($stored['zone_name']) : '',
            'token' => '',
            'has_token' => is_string($stored['token'] ?? null) && strpos($stored['token'], 'v1:') === 0,
            'confirmed_full_zone' => !empty($stored['confirmed_full_zone']),
        ];
    }

    private static function token() {
        $stored = get_option(self::OPTION, []);
        $stored = is_array($stored) ? ($stored['token'] ?? '') : '';
        if (!is_string($stored) || strpos($stored, 'v1:') !== 0 || !class_exists('Vela_Inquiry_Crypto')) return '';
        return Vela_Inquiry_Crypto::decrypt($stored);
    }

    private function guard($action) {
        if (!current_user_can('manage_options')) wp_die('权限不足');
        check_admin_referer($action);
    }

    private function finish($args = []) {
        wp_safe_redirect(add_query_arg(array_merge($args, ['page'=>'vela-cache', 'tab'=>'edge']), admin_url('admin.php')));
        exit;
    }

    public function save() {
        $this->guard('vela_edge_cache_save');
        $input = wp_unslash($_POST['edge_cache'] ?? []);
        if (!is_array($input)) $this->finish(['edge_error'=>'设置格式不正确，原设置保留。']);
        foreach (['enabled','clear_token','confirm_full_zone'] as $flag) {
            if (array_key_exists($flag, $input) && (!is_string($input[$flag]) || !in_array($input[$flag], ['0','1'], true))) $this->finish(['edge_error'=>'开关格式不正确，原设置保留。']);
        }
        $enabled = ($input['enabled'] ?? '0') === '1';
        $clear_token = ($input['clear_token'] ?? '0') === '1';
        $zone_id = $input['zone_id'] ?? '';
        $new_token = $input['token'] ?? '';
        if (!is_string($zone_id) || !is_string($new_token)) $this->finish(['edge_error'=>'Zone ID 或令牌格式不正确，原设置保留。']);
        $zone_id = trim($zone_id);
        $new_token = trim($new_token);
        if ($zone_id !== '' && !preg_match('/^[a-f0-9]{32}$/iD', $zone_id)) $this->finish(['edge_error'=>'Cloudflare Zone ID 须为 32 位十六进制字符。']);
        if ($new_token !== '' && !preg_match('/^[A-Za-z0-9._-]{16,256}$/D', $new_token)) $this->finish(['edge_error'=>'API Token 格式不正确；请仅粘贴令牌本身。']);

        $old = (array) get_option(self::OPTION, []);
        $confirmed = array_key_exists('confirm_full_zone', $input) ? $input['confirm_full_zone'] === '1' : !empty($old['confirmed_full_zone'] ?? false);
        $stored_token = $clear_token ? '' : (is_string($old['token'] ?? null) ? $old['token'] : '');
        if ($stored_token !== '' && Vela_Inquiry_Crypto::is_legacy_plaintext($stored_token)) {
            $legacy = Vela_Inquiry_Crypto::decrypt($stored_token);
            try { $encrypted = $legacy === '' ? new WP_Error('credential_encryption_failed', 'empty') : Vela_Inquiry_Crypto::encrypt($legacy); }
            catch (Throwable $error) { $encrypted = new WP_Error('credential_encryption_failed', 'failed'); }
            if (is_wp_error($encrypted) || !is_string($encrypted) || strpos($encrypted, 'v1:') !== 0) $this->finish(['edge_error'=>'旧版 API Token 迁移失败，原设置保留。']);
            $stored_token = $encrypted;
        }
        if ($stored_token !== '' && (!is_string($stored_token) || strpos($stored_token, 'v1:') !== 0)) $this->finish(['edge_error'=>'已保存的 API Token 格式无效；请重新录入后保存。']);
        if ($new_token !== '') {
            if (!class_exists('Vela_Inquiry_Crypto')) $this->finish(['edge_error'=>'加密组件不可用，原设置保留。']);
            try { $encrypted = Vela_Inquiry_Crypto::encrypt($new_token); }
            catch (Throwable $error) { $encrypted = ''; }
            // The edge token is never stored in clear text, including on hosts without OpenSSL.
            if (!is_string($encrypted) || strpos($encrypted, 'v1:') !== 0) $this->finish(['edge_error'=>'服务器未能安全加密 API Token；请启用 OpenSSL 后重试。']);
            $stored_token = $encrypted;
        }
        if ($enabled && ($zone_id === '' || $stored_token === '')) $this->finish(['edge_error'=>'启用前须填写 Zone ID 和 API Token。']);
        if ($enabled && !$confirmed) $this->finish(['edge_error'=>'启用前须单独确认自动清理会清除目标 Zone 的全部缓存对象。']);
        $old_zone = is_string($old['zone_id'] ?? null) ? $old['zone_id'] : '';
        $zone_name = $zone_id === $old_zone && self::valid_hostname($old['zone_name'] ?? '') ? strtolower($old['zone_name']) : '';
        $settings = ['enabled'=>$enabled, 'zone_id'=>$zone_id, 'zone_name'=>$zone_name, 'token'=>$stored_token, 'confirmed_full_zone'=>$confirmed];
        if (get_option(self::OPTION) !== $settings && !update_option(self::OPTION, $settings, false)) $this->finish(['edge_error'=>'保存失败，原设置保留。']);
        if (!$enabled) delete_option(self::PENDING);
        if ($stored_token === '') self::record_status(['state'=>'not_configured', 'time'=>current_time('mysql'), 'http_status'=>0]);
        $this->finish(['edge_saved'=>1]);
    }

    public function probe() {
        $this->guard('vela_edge_cache_probe');
        $settings = self::settings();
        $token = self::token();
        if ($settings['zone_id'] === '' || $token === '') {
            self::record_status(['state'=>'not_configured', 'time'=>current_time('mysql'), 'http_status'=>0]);
            $this->finish(['edge_error'=>'请先保存有效的 Zone ID 和加密 API Token。']);
        }
        $response = wp_safe_remote_get(self::API . '/zones/' . rawurlencode($settings['zone_id']), [
            'timeout'=>8, 'redirection'=>0, 'headers'=>['Authorization'=>'Bearer ' . $token, 'Accept'=>'application/json'],
            'limit_response_size'=>32768,
        ]);
        $status = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
        $json = is_wp_error($response) ? null : json_decode(wp_remote_retrieve_body($response), true);
        $ok = is_array($json) && !empty($json['success']) && $status >= 200 && $status < 300;
        if ($ok) {
            $stored = get_option(self::OPTION, []);
            if (!is_array($stored)) $stored = [];
            $zone_name = $json['result']['name'] ?? '';
            $stored['zone_name'] = self::valid_hostname($zone_name) ? strtolower($zone_name) : '';
            update_option(self::OPTION, $stored, false);
        }
        self::record_status(['state'=>$ok ? 'connected' : 'probe_failed', 'time'=>current_time('mysql'), 'http_status'=>$status]);
        $this->finish($ok ? ['edge_probed'=>1] : ['edge_error'=>'Cloudflare 未通过连接校验，请核对 Zone ID、Token 权限及服务器出站 HTTPS。']);
    }

    public function purge() {
        $this->guard('vela_edge_cache_purge');
        $settings = self::settings();
        if (!$settings['enabled'] || $settings['zone_id'] === '' || self::token() === '') $this->finish(['edge_error'=>'请先启用并保存 Cloudflare 配置。']);
        $ok = self::send_purge(['mode'=>'full', 'items'=>[]]);
        $this->finish($ok ? ['edge_purged'=>1] : ['edge_error'=>'Cloudflare 未接受清理请求；请查看状态并检查令牌权限或服务器出站 HTTPS。']);
    }

    /** Queue a complete, opt-in exact plan; unknown or conflicting plans become a full-zone purge. */
    public function queue_purge($reason = '', $scope = []) {
        $settings = self::settings();
        if (!$settings['enabled'] || $settings['zone_id'] === '' || self::token() === '') return;
        $candidate = apply_filters('vela_edge_cache_purge_plan', null, $reason, $scope);
        $plan = self::normalize_plan($candidate, $settings['zone_name']);
        $scheduled = false;
        if (class_exists('Vela_Queue')) $scheduled = (bool) Vela_Queue::next_scheduled(self::JOB);
        else $scheduled = (bool) wp_next_scheduled(self::JOB);
        $existing = get_option(self::PENDING, false);
        if ($existing === false) {
            // A legacy scheduled job predates the plan store and must retain full-zone semantics.
            $merged = $scheduled ? self::full_plan() : $plan;
        } else {
            $stored = self::normalize_plan($existing, $settings['zone_name']);
            $merged = self::merge_plans($stored ?: self::full_plan(), $plan);
        }
        update_option(self::PENDING, $merged, false);
        if (class_exists('Vela_Queue')) {
            if (!$scheduled) {
                $scheduled = Vela_Queue::schedule(self::JOB, [], 20);
                if ($scheduled === false || is_wp_error($scheduled)) { self::record_status(['state'=>'queue_failed', 'time'=>current_time('mysql'), 'http_status'=>0]); return; }
            }
        } elseif (!$scheduled) {
            $scheduled = wp_schedule_single_event(time() + 20, self::JOB);
            if ($scheduled === false || is_wp_error($scheduled)) { self::record_status(['state'=>'queue_failed', 'time'=>current_time('mysql'), 'http_status'=>0]); return; }
        }
        self::record_status(['state'=>'queued', 'scope'=>$merged['mode'], 'time'=>current_time('mysql'), 'http_status'=>0]);
    }

    public function dispatch() {
        $settings = self::settings();
        if (!$settings['enabled'] || $settings['zone_id'] === '' || self::token() === '') { delete_option(self::PENDING); return; }
        $lock = 'vela_edge_cache_purge_lock';
        if (!add_option($lock, time(), '', false)) {
            $held = (int) get_option($lock, 0);
            if ($held > 0 && time() - $held < 90) return;
            delete_option($lock);
            if (!add_option($lock, time(), '', false)) return;
        }
        try {
            $stored = get_option(self::PENDING, false);
            $plan = $stored === false ? self::full_plan() : (self::normalize_plan($stored, $settings['zone_name']) ?: self::full_plan());
            // Remove the consumed plan before the network call so concurrent invalidations can queue a new one.
            delete_option(self::PENDING);
            self::send_purge($plan);
        }
        finally { delete_option($lock); }
    }

    private static function send_purge(array $plan = []) {
        $settings = self::settings();
        $token = self::token();
        if (!$settings['enabled'] || $settings['zone_id'] === '' || $token === '') return false;
        $plan = self::normalize_plan($plan, $settings['zone_name']) ?: self::full_plan();
        $payload = self::payload($plan);
        $response = wp_safe_remote_post(self::API . '/zones/' . rawurlencode($settings['zone_id']) . '/purge_cache', [
            'timeout'=>8, 'redirection'=>0, 'headers'=>['Authorization'=>'Bearer ' . $token, 'Accept'=>'application/json', 'Content-Type'=>'application/json'],
            'body'=>wp_json_encode($payload), 'limit_response_size'=>32768,
        ]);
        $status = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
        $json = is_wp_error($response) ? null : json_decode(wp_remote_retrieve_body($response), true);
        $ok = is_array($json) && !empty($json['success']) && $status >= 200 && $status < 300;
        self::record_status(['state'=>$ok ? 'purge_accepted' : 'purge_failed', 'scope'=>$plan['mode'], 'time'=>current_time('mysql'), 'http_status'=>$status]);
        return $ok;
    }

    private static function full_plan() {
        return ['mode'=>'full', 'items'=>[]];
    }

    private static function normalize_plan($plan, $zone_name = '') {
        if (!is_array($plan) || !isset($plan['mode']) || !is_string($plan['mode'])) return self::full_plan();
        if ($plan['mode'] === 'full' && count($plan) === 1) return self::full_plan();
        if (!in_array($plan['mode'], ['files','tags'], true) || count($plan) !== 2 || !array_key_exists('items', $plan) || !is_array($plan['items']) || !$plan['items']) return self::full_plan();
        if (count($plan['items']) > self::MAX_TARGETS) return self::full_plan();
        $items = [];
        foreach ($plan['items'] as $item) {
            if (!is_string($item)) return self::full_plan();
            if ($plan['mode'] === 'files') {
                $item = self::normalize_file_url($item, $zone_name);
            } else {
                $item = trim($item);
                if (!preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D', $item)) return self::full_plan();
            }
            if ($item === false || $item === '') return self::full_plan();
            $items[$item] = $item;
        }
        if (!$items || count($items) > self::MAX_TARGETS) return self::full_plan();
        return ['mode'=>$plan['mode'], 'items'=>array_values($items)];
    }

    private static function normalize_file_url($url, $zone_name) {
        if (!is_string($zone_name) || !self::valid_hostname($zone_name) || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f#]/', $url)) return false;
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) return false;
        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        if (!in_array($scheme, ['http','https'], true) || $host !== strtolower($zone_name) || !self::valid_hostname($host)) return false;
        if (isset($parts['port']) && ($parts['port'] < 1 || $parts['port'] > 65535)) return false;
        $normalized = $scheme . '://' . $host;
        if (isset($parts['port'])) $normalized .= ':' . (int)$parts['port'];
        $normalized .= $parts['path'] ?? '/';
        if (array_key_exists('query', $parts)) $normalized .= '?' . $parts['query'];
        return $normalized;
    }

    private static function valid_hostname($host) {
        if (!is_string($host) || strlen($host) < 1 || strlen($host) > 253) return false;
        return (bool) preg_match('/^(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)(?:\.(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?))*$/D', $host);
    }

    private static function merge_plans(array $left, array $right) {
        if (($left['mode'] ?? 'full') === 'full' || ($right['mode'] ?? 'full') === 'full' || ($left['mode'] ?? '') !== ($right['mode'] ?? '')) return self::full_plan();
        $items = array_values(array_unique(array_merge((array)($left['items'] ?? []), (array)($right['items'] ?? []))));
        if (!$items || count($items) > self::MAX_TARGETS) return self::full_plan();
        return ['mode'=>$left['mode'], 'items'=>$items];
    }

    private static function payload(array $plan) {
        if ($plan['mode'] === 'files') return ['files'=>$plan['items']];
        if ($plan['mode'] === 'tags') return ['tags'=>$plan['items']];
        return ['purge_everything'=>true];
    }

    private static function record_status(array $status) {
        update_option(self::STATUS, $status, false);
    }

    public static function render() {
        $settings = self::settings();
        $status = get_option(self::STATUS, []);
        if (!is_array($status)) $status = [];
        $labels = ['queued'=>'缓存清理已排队','connected'=>'Zone 只读校验通过（未验证清理权限）','probe_failed'=>'只读连接校验失败','purge_accepted'=>'Cloudflare 已接受缓存清理请求','purge_failed'=>'Cloudflare 缓存清理未成功','queue_failed'=>'清理任务未能排队','not_configured'=>'尚未配置'];
        $scopes = ['full'=>'全区','files'=>'URL','tags'=>'Tag'];
        echo '<div class="ss-card"><div class="ss-card-header"><h2>服务器 / CDN 协同</h2><p>与 Vela 本地 HTML 缓存分开管理。Cloudflare 清理默认关闭；Vela 失效事件延迟合并。未提供完整的精确 URL / Tag 清单时执行全区清理。</p></div><div class="ss-card-body">';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="vela_edge_cache_save">';
        wp_nonce_field('vela_edge_cache_save');
        echo '<p><label><input type="checkbox" role="switch" name="edge_cache[enabled]" value="1" ' . checked($settings['enabled'], true, false) . '> 启用 Cloudflare 全区缓存协调</label></p>';
        echo '<p><label><input type="hidden" name="edge_cache[confirm_full_zone]" value="0"><input type="checkbox" name="edge_cache[confirm_full_zone]" value="1" ' . checked($settings['confirmed_full_zone'], true, false) . '> 我确认自动清理会删除目标 Zone 的全部缓存对象</label></p>';
        echo '<p><label for="vela-edge-zone">Zone ID</label><br><input id="vela-edge-zone" type="text" name="edge_cache[zone_id]" value="' . esc_attr($settings['zone_id']) . '" maxlength="32" autocomplete="off" spellcheck="false"></p>';
        echo '<p><label for="vela-edge-token">API Token</label><br><input id="vela-edge-token" type="password" name="edge_cache[token]" value="" maxlength="256" autocomplete="new-password" spellcheck="false"><br><span class="description">' . ($settings['has_token'] ? '已保存加密令牌；留空保留现有值。' : '令牌仅写入服务器端加密设置，不会回显。') . '建议仅授予目标 Zone 的 Zone Read 与 Cache Purge 权限。</span></p>';
        echo '<p><label><input type="checkbox" name="edge_cache[clear_token]" value="1"> 清除已保存的 Token</label></p><p><button class="ss-button ss-button-primary" type="submit">保存 Cloudflare 设置</button></p></form>';
        echo '<p><strong>最近状态：</strong>' . esc_html($labels[$status['state'] ?? ''] ?? '暂无记录');
        if (!empty($scopes[$status['scope'] ?? ''])) echo ' · ' . esc_html($scopes[$status['scope']]);
        if (!empty($status['time'])) echo ' · ' . esc_html($status['time']);
        if (!empty($status['http_status'])) echo ' · HTTP ' . (int)$status['http_status'];
        echo '</p>';
        foreach ([['vela_edge_cache_probe','只读验证 Zone 与 Token'], ['vela_edge_cache_purge','立即清理 Cloudflare 全区缓存']] as [$action,$label]) {
            $confirm = $action === 'vela_edge_cache_purge' ? ' onsubmit="return window.confirm(&quot;这会清除目标 Zone 的全部缓存对象，确定继续？&quot;)"' : '';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"' . $confirm . ' style="display:inline-block;margin:0 8px 8px 0"><input type="hidden" name="action" value="' . esc_attr($action) . '">';
            wp_nonce_field($action);
            echo '<button class="ss-button" type="submit">' . esc_html($label) . '</button></form>';
        }
        echo '<p class="ss-field-help">只读验证仅确认 Zone 可读取，不会测试 Cache Purge 权限。默认和手动操作使用全区清理；扩展可通过 vela_edge_cache_purge_plan 提供经过完整性审计的 URL 或 Cache Tag 清单。同一队列的清单会合并；类型冲突、格式错误、超限或未提供清单都会升级为全区清理。全区清理会清除目标 Zone 全部缓存对象。先在测试 Zone 验证 Zone Read 与 Cache Purge 权限。缓存诊断会显示常见 Age / Via / CDN 缓存状态头；缺少这些头不能证明没有中间层。</p>';
        echo '<p><a href="' . esc_url(plugins_url('SERVER_CDN_CACHE.md', dirname(__DIR__) . '/vela.php')) . '">查看服务器 / CDN 接入边界与操作说明</a></p>';
        echo '</div></div>';
    }
}
