<?php
if (!defined('ABSPATH')) exit;

final class Vela_Inquiry_Submission {

    public function __construct() {
        add_action('rest_api_init', [$this, 'register_rest']);
        add_action('admin_post_nopriv_vela_inquiry', [$this, 'handle_admin_post']);
        add_action('admin_post_vela_inquiry', [$this, 'handle_admin_post']);
        add_action('wp_ajax_nopriv_vela_inquiry', [$this, 'handle_ajax']);
        add_action('wp_ajax_vela_inquiry', [$this, 'handle_ajax']);
    }

    public function register_rest() {
        register_rest_route('vela/v1', '/submit', [
            'methods' => 'POST',
            'callback' => [$this, 'handle_rest'],
            'permission_callback' => '__return_true',
        ]);
    }

    public function handle_rest(WP_REST_Request $request) {
        $payload = $request->get_json_params();
        if (!is_array($payload)) $payload = $request->get_params();
        $result = $this->process($payload);
        if (is_wp_error($result)) {
            return new WP_REST_Response([
                'success' => false,
                'code' => $result->get_error_code(),
                'message' => $result->get_error_message(),
            ], $result->get_error_data()['status'] ?? 400);
        }
        return new WP_REST_Response(['success' => true, 'data' => ['inquiry_id' => $result]], 201);
    }

    public function handle_admin_post() {
        $result = $this->process(wp_unslash($_POST));
        $back = Vela_Inquiry_Form_Renderer::return_url(wp_get_referer());
        $args = is_wp_error($result) ? ['vela_inquiry' => $result->get_error_code()] : ['vela_inquiry' => 'received'];
        wp_safe_redirect(add_query_arg($args, $back));
        exit;
    }

    public function handle_ajax() {
        $result = $this->process(wp_unslash($_POST));
        if (is_wp_error($result)) {
            wp_send_json_error(['code' => $result->get_error_code(), 'message' => $result->get_error_message()], $result->get_error_data()['status'] ?? 400);
        }
        wp_send_json_success(['inquiry_id' => $result]);
    }

    private function settings() {
        $saved = (array) get_option('vela_inquiry_settings', []);
        $saved['secret'] = Vela_Inquiry_Form_Renderer::submission_value($saved);
        return wp_parse_args($saved, Vela_Inquiry_Schema::inquiry_defaults());
    }

    /** Accept raw values; REST decodes them, form handlers remove WordPress slashes once. */
    public function process(array $payload) {
        if (class_exists('Vela_Features') && !Vela_Features::on('inquiries', true)) return new WP_Error('inquiries_paused', '询盘接收暂时关闭，请稍后重试。', ['status'=>503]);
        $settings = $this->settings();

        $secret = isset($payload['secret']) && is_string($payload['secret']) ? trim($payload['secret']) : '';
        if ($settings['secret'] === '' || !hash_equals($settings['secret'], $secret)) {
            return new WP_Error('invalid_secret', '提交密钥无效。', ['status' => 403]);
        }

        if (!$this->ip_allowed($settings)) {
            return new WP_Error('ip_blocked', '当前 IP 不允许提交询盘。', ['status' => 403]);
        }

        unset($payload['secret'], $payload['_wp_http_referer']);
        $this->normalize($payload);
        $required = ['name', 'email', 'message'];
        foreach ($required as $field) {
            if (empty($payload[$field])) {
                return new WP_Error('missing_field', '请完整填写姓名、邮箱和需求内容。', ['status' => 400]);
            }
        }
        if (!is_email($payload['email'])) {
            return new WP_Error('invalid_email', '邮箱格式无效。', ['status' => 400]);
        }

        if (!$this->check_rate($settings)) {
            return new WP_Error('rate_limited', '提交过于频繁，请稍后再试。', ['status' => 429]);
        }

        $hash = hash('sha256', wp_json_encode([$payload['name'], $payload['email'], $payload['message'], $payload['subject']], JSON_UNESCAPED_UNICODE));
        if ($this->is_duplicate($payload['email'], $hash, (int) $settings['dedupe_window'])) {
            return new WP_Error('duplicate_inquiry', '相同询盘已收到，请勿重复提交。', ['status' => 409]);
        }

        $attachments = self::handle_files($settings);
        if (is_wp_error($attachments)) return $attachments;

        global $wpdb;
        $now = current_time('mysql');
        $inserted = $wpdb->insert($wpdb->prefix . 'vela_inquiries', [
            'created_at' => $now,
            'updated_at' => $now,
            'source' => !empty($payload['source']) ? substr($payload['source'], 0, 32) : 'form',
            'status' => 'pending',
            'name' => $payload['name'],
            'email' => $payload['email'],
            'phone' => $payload['phone'] ?? '',
            'company' => $payload['company'] ?? '',
            'country' => $payload['country'] ?? '',
            'website' => $payload['website'] ?? '',
            'subject' => $payload['subject'] ?? '',
            'message' => $payload['message'],
            'raw' => wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'attachments' => wp_json_encode($attachments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'page_url' => $payload['page_url'] ?? '',
            'ip' => $this->client_ip(),
            'user_agent' => isset($_SERVER['HTTP_USER_AGENT']) ? substr($_SERVER['HTTP_USER_AGENT'], 0, 512) : '',
            'content_hash' => $hash,
        ], ['%s','%s','%s','%s','%s','%s','%s','%s','%s','%s','%s','%s','%s','%s','%s','%s','%s','%s','%s']);

        if (!$inserted) {
            return new WP_Error('storage_failed', '询盘保存失败。', ['status' => 500]);
        }

        $id = (int) $wpdb->insert_id;
        self::log($id, 'received', '询盘已接收', ['source' => $payload['source'] ?? 'form']);
        if (!class_exists('Vela_Features') || Vela_Features::on('auto_analyze', true)) Vela_Queue::schedule('vela_inquiry_analyze', [$id]);
        return $id;
    }

    private function normalize(array &$payload) {
        $text_fields = ['name','email','phone','company','country','website','subject','source'];
        foreach ($text_fields as $field) {
            $payload[$field] = isset($payload[$field]) && is_scalar($payload[$field]) ? sanitize_text_field((string) $payload[$field]) : '';
        }
        $payload['message'] = isset($payload['message']) && is_scalar($payload['message']) ? sanitize_textarea_field((string) $payload['message']) : '';
        $payload['page_url'] = isset($payload['page_url']) && is_string($payload['page_url']) ? esc_url_raw($payload['page_url']) : '';
        if ($payload['page_url'] === '') $payload['page_url'] = isset($_SERVER['HTTP_REFERER']) ? esc_url_raw($_SERVER['HTTP_REFERER']) : '';
    }

    private function client_ip() {
        $remote = self::normalize_ip($_SERVER['REMOTE_ADDR'] ?? '');
        if ($remote === '' || !self::trusted_proxy($remote)) return $remote;
        // Only peel explicitly trusted hops from the right. Ignore standalone CF headers.
        $forwarded = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
        if (!is_string($forwarded) || trim($forwarded) === '') return $remote;
        $chain = explode(',', $forwarded);
        if (count($chain) > 32) return $remote;
        foreach ($chain as &$hop) {
            $hop = self::normalize_ip($hop);
            if ($hop === '') return $remote;
        }
        unset($hop);
        $ip = $remote;
        for ($index = count($chain)-1; $index >= 0 && self::trusted_proxy($ip); $index--) $ip = $chain[$index];
        return $ip;
    }

    private static function normalize_ip($value) {
        if (!is_string($value) || !filter_var(trim($value), FILTER_VALIDATE_IP)) return '';
        return inet_ntop(inet_pton(trim($value)));
    }

    private static function trusted_proxy($ip) {
        if (!defined('VELA_TRUSTED_PROXIES') || !is_array(VELA_TRUSTED_PROXIES)) return false;
        $address = inet_pton($ip);
        foreach (VELA_TRUSTED_PROXIES as $range) {
            if (!is_string($range)) continue;
            $parts = explode('/', trim($range), 2);
            $network = self::normalize_ip($parts[0]);
            if ($network === '') continue;
            $network = inet_pton($network);
            if (strlen($network) !== strlen($address)) continue;
            if (isset($parts[1]) && !preg_match('/^\d{1,3}$/D', $parts[1])) continue;
            $bits = isset($parts[1]) ? (int) $parts[1] : strlen($network) * 8;
            if ($bits > strlen($network) * 8) continue;
            $bytes = intdiv($bits, 8); $remainder = $bits % 8;
            if (substr($address, 0, $bytes) !== substr($network, 0, $bytes)) continue;
            if (!$remainder || ((ord($address[$bytes]) ^ ord($network[$bytes])) & (0xff << (8 - $remainder))) === 0) return true;
        }
        return false;
    }

    private function ip_allowed(array $settings) {
        $list = preg_split('/\s*[,\n]\s*/u', (string) $settings['ip_whitelist']);
        $list = array_values(array_filter($list));
        if (!$list) return true;
        $list = array_map([__CLASS__, 'normalize_ip'], $list);
        $ip = $this->client_ip();
        return $ip !== '' && in_array($ip, $list, true);
    }

    private function check_rate(array $settings) {
        $ip = $this->client_ip();
        if (!$ip) return true;
        $key = 'vela_rate_' . md5($ip);
        $window = max(60, (int) $settings['rate_window']);
        $limit = max(1, (int) $settings['rate_limit']);
        $count = (int) get_transient($key);
        if ($count >= $limit) return false;
        set_transient($key, $count + 1, $window);
        return true;
    }

    private function is_duplicate($email, $hash, $window_minutes) {
        global $wpdb;
        if ($window_minutes > 0) {
            $time = gmdate('Y-m-d H:i:s', time() - $window_minutes * MINUTE_IN_SECONDS);
            $exists = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$wpdb->prefix}vela_inquiries WHERE email = %s AND created_at >= %s LIMIT 1",
                $email,
                $time
            ));
            if ($exists) return true;
        }
        $exists = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}vela_inquiries WHERE content_hash = %s LIMIT 1",
            $hash
        ));
        return (bool) $exists;
    }

    public static function handle_files(array $settings) {
        if (empty($_FILES) || !is_array($_FILES)) return [];
        $allowed = self::allowed_extensions($settings['allowed_types'] ?? '');
        $max_bytes = max(1, (int) $settings['upload_max_mb']) * MB_IN_BYTES;
        $max_files = max(1, (int) $settings['upload_max_files']);
        $files = [];
        require_once ABSPATH . 'wp-admin/includes/file.php';

        // Reject the entire selection before moving any file when the count is over the limit.
        $count = 0;
        foreach ($_FILES as $group) {
            foreach ((array) ($group['error'] ?? []) as $error) {
                if ((int) $error !== UPLOAD_ERR_NO_FILE && ++$count > $max_files) {
                    return new WP_Error('upload_count', '附件数量超出限制。', ['status' => 400]);
                }
            }
        }
        foreach ($_FILES as $field => $group) {
            if (!is_array($group) || empty($group['name'])) continue;
            if (!is_array($group['name'])) $group = [
                'name' => [$group['name']],
                'type' => [$group['type']],
                'tmp_name' => [$group['tmp_name']],
                'error' => [$group['error']],
                'size' => [$group['size']],
            ];
            foreach ((array) $group['name'] as $index => $name) {
                $error = (int) $group['error'][$index];
                if ($error === UPLOAD_ERR_NO_FILE) continue;
                if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                    return new WP_Error('upload_too_large', '附件超出大小限制。', ['status' => 400]);
                }
                if ($error !== UPLOAD_ERR_OK) {
                    return new WP_Error('upload_error', '附件上传失败。', ['status' => 400]);
                }
                $size = (int) $group['size'][$index];
                if ($size <= 0 || $size > $max_bytes) {
                    return new WP_Error('upload_too_large', '附件超出大小限制。', ['status' => 400]);
                }
                $ext = strtolower(pathinfo((string) $name, PATHINFO_EXTENSION));
                if (!in_array($ext, $allowed, true)) {
                    return new WP_Error('upload_type', '附件类型不允许。', ['status' => 400]);
                }

                $upload = wp_handle_upload([
                    'name' => sanitize_file_name((string) $name),
                    'type' => $group['type'][$index],
                    'tmp_name' => $group['tmp_name'][$index],
                    'error' => $error,
                    'size' => $size,
                ], ['action' => 'vela_inquiry', 'test_form' => false]);

                if (!empty($upload['error'])) {
                    return new WP_Error('upload_error', $upload['error'], ['status' => 400]);
                }
                $files[] = [
                    'path' => $upload['file'],
                    'url' => $upload['url'],
                    'name' => sanitize_file_name((string) $name),
                    'size' => $size,
                ];
            }
        }
        return $files;
    }

    private static function allowed_extensions($value) {
        $items = preg_split('/\s*[,\n]\s*/u', (string) $value);
        $allowed = [];
        foreach ((array) $items as $item) {
            $item = strtolower(preg_replace('/[^a-z0-9]/i', '', $item));
            if ($item !== '') $allowed[] = $item;
        }
        return $allowed;
    }

    public static function log($inquiry_id, $type, $message, $context = []) {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'vela_logs', [
            'type' => substr($type, 0, 32),
            'ref_id' => (int) $inquiry_id,
            'message' => $message,
            'context' => wp_json_encode($context, JSON_UNESCAPED_UNICODE),
            'created_at' => current_time('mysql'),
        ], ['%s','%d','%s','%s','%s']);
    }
}




