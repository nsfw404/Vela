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

        $ip = $this->client_ip();
        if ($ip === '') return Vela_Inquiry_Rate_Limiter::invalid_ip();
        if (!$this->ip_allowed($settings, $ip)) {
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

        // Apply the local IP quota before making an external provider request.
        $rate = $this->check_rate($settings, $ip);
        if (is_wp_error($rate)) return $rate;
        if ($rate !== true) return new WP_Error('rate_unavailable', '提交限流服务暂不可用，请稍后重试。', ['status'=>503]);

        $captcha = Vela_Inquiry_Antispam::verify($payload, $settings);
        if (is_wp_error($captcha)) return $captcha;

        $screen = Vela_Inquiry_Antispam::inspect($payload, $settings);
        unset($payload[Vela_Inquiry_Antispam::TOKEN_FIELD], $payload[Vela_Inquiry_Antispam::HONEYPOT_FIELD]);
        foreach (['turnstile','hcaptcha','recaptcha'] as $provider) unset($payload[Vela_Inquiry_Antispam::token_field($provider)]);

        $payload['email'] = strtolower($payload['email']);
        $product_id = $this->product_id($payload['product_id'] ?? 0);
        if (is_wp_error($product_id)) return $product_id;
        $payload['product_id'] = $product_id;
        $hash = hash('sha256', wp_json_encode([
            $payload['name'], $payload['email'], $payload['phone'], $payload['company'], $payload['country'],
            $payload['website'], $payload['subject'], $payload['message'], $product_id,
        ], JSON_UNESCAPED_UNICODE));
        if ($this->is_duplicate($hash, (int) $settings['dedupe_window'])) {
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
            'status' => !empty($screen['reasons']) ? 'review' : 'pending',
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
            'product_id' => $product_id,
            'ip' => $ip,
            'user_agent' => isset($_SERVER['HTTP_USER_AGENT']) ? substr($_SERVER['HTTP_USER_AGENT'], 0, 512) : '',
            'content_hash' => $hash,
            'grade' => !empty($screen['reasons']) ? 'review' : '',
            'reason' => !empty($screen['reasons']) ? '规则预筛：' . implode('；', $screen['reasons']) : '',
        ]);

        if (!$inserted) {
            foreach ($attachments as $file) if (is_array($file)) Vela_Inquiry_Attachments::delete($file);
            return new WP_Error('storage_failed', '询盘保存失败。', ['status' => 500]);
        }

        $id = (int) $wpdb->insert_id;
        if (!empty($screen['reasons'])) {
            self::log($id, 'prescreen', '规则预筛命中，已暂存待复核；未启动 AI、分配或邮件。', ['signals'=>$screen['reasons']]);
        } else {
            self::log($id, 'received', '询盘已接收', ['source' => $payload['source'] ?? 'form']);
            if (!class_exists('Vela_Features') || Vela_Features::on('auto_analyze', true)) Vela_Queue::schedule('vela_inquiry_analyze', [$id]);
        }
        return $id;
    }

    private function product_id($value) {
        $id = is_scalar($value) ? absint($value) : 0;
        if (!$id) return 0;
        if (!function_exists('get_post') || !function_exists('get_post_status') || !class_exists('Vela_Content')) {
            return new WP_Error('invalid_product', '产品关联暂不可验证，请刷新页面后重试。', ['status'=>400]);
        }
        $post = get_post($id);
        $definition = $post ? Vela_Content::definition($post->post_type) : null;
        if (!$post || get_post_status($id) !== 'publish' || !$definition || ($definition['key'] ?? '') !== 'product') {
            return new WP_Error('invalid_product', '所选产品不存在或当前不可用，请刷新页面后重试。', ['status'=>400]);
        }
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

    private function ip_allowed(array $settings, $ip = null) {
        $list = preg_split('/\s*[,\n]\s*/u', (string) $settings['ip_whitelist']);
        $list = array_values(array_filter($list));
        if (!$list) return true;
        $list = array_map([__CLASS__, 'normalize_ip'], $list);
        if ($ip === null) $ip = $this->client_ip();
        return $ip !== '' && in_array($ip, $list, true);
    }

    private function check_rate(array $settings, $ip = null) {
        if ($ip === null) $ip = $this->client_ip();
        return Vela_Inquiry_Rate_Limiter::consume($ip, $settings);
    }

    private function is_duplicate($hash, $window_minutes) {
        if ($window_minutes <= 0) return false;
        global $wpdb;
        $time = gmdate('Y-m-d H:i:s', time() - $window_minutes * MINUTE_IN_SECONDS);
        $exists = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}vela_inquiries WHERE content_hash = %s AND created_at >= %s LIMIT 1",
            $hash,
            $time
        ));
        return (bool) $exists;
    }

    public static function handle_files(array $settings) {
        if (empty($_FILES) || !is_array($_FILES)) return [];
        $allowed = self::allowed_extensions($settings['allowed_types'] ?? '');
        $max_bytes = max(1, (int) $settings['upload_max_mb']) * MB_IN_BYTES;
        $max_files = max(1, (int) $settings['upload_max_files']);
        $files = [];

        // Reject the entire selection before moving any file when the count is over the limit.
        $count = 0;
        foreach ($_FILES as $group) {
            $errors = is_array($group) ? ($group['error'] ?? []) : [];
            foreach ((array) $errors as $error) {
                if ((int) $error !== UPLOAD_ERR_NO_FILE && ++$count > $max_files) {
                    return new WP_Error('upload_count', '附件数量超出限制。', ['status' => 400]);
                }
            }
        }
        foreach ($_FILES as $field => $group) {
            if (!is_array($group) || !array_key_exists('name', $group)) continue;
            $names = is_array($group['name']) ? $group['name'] : [$group['name']];
            foreach ($names as $index => $name) {
                $error = (int) self::file_value($group, 'error', $index, UPLOAD_ERR_NO_FILE);
                if ($error === UPLOAD_ERR_NO_FILE) continue;
                if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                    self::cleanup_files($files);
                    return new WP_Error('upload_too_large', '附件超出大小限制。', ['status' => 400]);
                }
                if ($error !== UPLOAD_ERR_OK) {
                    self::cleanup_files($files);
                    return new WP_Error('upload_error', '附件上传失败。', ['status' => 400]);
                }
                $tmp = self::file_value($group, 'tmp_name', $index, '');
                $size = is_string($tmp) && is_file($tmp) ? (int) filesize($tmp) : 0;
                $reported_size = (int) self::file_value($group, 'size', $index, 0);
                if (!is_string($name) || !is_string($tmp) || $tmp === '' || !is_uploaded_file($tmp) || $reported_size !== $size) {
                    self::cleanup_files($files);
                    return new WP_Error('upload_error', '附件上传数据无效。', ['status' => 400]);
                }
                if ($size <= 0 || $size > $max_bytes) {
                    self::cleanup_files($files);
                    return new WP_Error('upload_too_large', '附件超出大小限制。', ['status' => 400]);
                }
                $ext = strtolower(pathinfo((string) $name, PATHINFO_EXTENSION));
                if (!in_array($ext, $allowed, true)) {
                    self::cleanup_files($files);
                    return new WP_Error('upload_type', '附件类型不允许。', ['status' => 400]);
                }

                $mime = self::validate_attachment_content($tmp, $ext);
                if (is_wp_error($mime)) {
                    self::cleanup_files($files);
                    return $mime;
                }
                $upload = [
                    'file' => $tmp,
                    'type' => $mime,
                    'uploaded' => true,
                ];
                $stored = Vela_Inquiry_Attachments::store($upload, $name, $size);
                if (is_wp_error($stored)) {
                    self::cleanup_files($files);
                    return $stored;
                }
                if (!is_array($stored)) {
                    self::cleanup_files($files);
                    return new WP_Error('upload_type', '附件内容与允许的文件类型不符。', ['status' => 400]);
                }
                $files[] = $stored;
            }
        }
        return $files;
    }

    private static function file_value(array $group, $key, $index, $default) {
        if (!array_key_exists($key, $group)) return $default;
        return is_array($group[$key]) ? ($group[$key][$index] ?? $default) : $group[$key];
    }

    private static function cleanup_files(array $files) {
        foreach ($files as $file) if (is_array($file)) Vela_Inquiry_Attachments::delete($file);
    }

    /** Verify content independently of the browser-provided MIME type and filename. */
    private static function validate_attachment_content($path, $ext) {
        if (!class_exists('finfo')) return new WP_Error('upload_type', '无法安全识别附件类型。', ['status' => 400]);
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = strtolower((string) $finfo->file($path));
        if (self::has_active_markup($path)) return new WP_Error('upload_type', '附件包含不允许的活动内容。', ['status' => 400]);
        $validators = [
            'doc'=>'validate_ole', 'xls'=>'validate_ole', 'pdf'=>'validate_pdf',
            'jpg'=>'validate_image', 'jpeg'=>'validate_image', 'png'=>'validate_image', 'webp'=>'validate_image',
            'docx'=>'validate_zip', 'xlsx'=>'validate_zip', 'zip'=>'validate_zip',
            'csv'=>'validate_text', 'txt'=>'validate_text',
        ];
        if (!isset($validators[$ext])) return new WP_Error('upload_type', '不支持安全验证此附件类型。', ['status' => 400]);
        return call_user_func([__CLASS__, $validators[$ext]], $path, $ext, $mime);
    }

    private static function validate_ole($path, $ext, $mime) {
        $expected = ['doc'=>'application/msword','xls'=>'application/vnd.ms-excel'][$ext];
        $header = file_get_contents($path, false, null, 0, 8);
        return $header === "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" && $mime === $expected ? $expected : new WP_Error('upload_type', '附件内容与允许的文件类型不符。', ['status' => 400]);
    }

    private static function validate_pdf($path, $ext, $mime) {
        $header = file_get_contents($path, false, null, 0, 16);
        $tail = file_get_contents($path, false, null, max(0, filesize($path) - 2048));
        $valid = $mime === 'application/pdf' && preg_match('/^%PDF-[12]\.\d[\r\n]/', (string) $header) && preg_match('/%%EOF\s*$/D', (string) $tail);
        return $valid ? 'application/pdf' : new WP_Error('upload_type', 'PDF 附件格式无效。', ['status' => 400]);
    }

    private static function validate_image($path, $ext, $mime) {
        $image = @getimagesize($path);
        $expected = ['jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','webp'=>'image/webp'][$ext];
        return $image && ($image['mime'] ?? '') === $expected && $mime === $expected
            ? $expected
            : new WP_Error('upload_type', '图片内容与允许的文件类型不符。', ['status' => 400]);
    }

    private static function validate_zip($path, $ext, $mime) {
        if (!class_exists('ZipArchive')) return new WP_Error('upload_type', '当前服务器无法安全验证 ZIP 附件。', ['status' => 400]);
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CHECKCONS) !== true) return new WP_Error('upload_type', '附件不是有效的 ZIP 容器。', ['status' => 400]);
        try {
            $entries = self::validate_zip_entries($zip);
            if (is_wp_error($entries)) return $entries;
            $mimes = ['docx'=>'application/vnd.openxmlformats-officedocument.wordprocessingml.document','xlsx'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','zip'=>'application/zip'];
            if ($ext === 'zip') $valid = $mime === 'application/zip';
            else $valid = in_array($mime, array_merge(array_values($mimes), ['application/x-zip']), true) && self::valid_office_container($zip, $ext);
            return $valid ? $mimes[$ext] : new WP_Error('upload_type', '附件容器结构与文件扩展名不符。', ['status' => 400]);
        } finally {
            $zip->close();
        }
    }

    private static function validate_zip_entries(ZipArchive $zip) {
        if ($zip->numFiles > 4096) return new WP_Error('upload_type', 'ZIP 附件条目过多。', ['status' => 400]);
        $names = [];
        $expanded = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = $zip->getNameIndex($i);
            $stat = $zip->statIndex($i);
            $expanded += (int) ($stat['size'] ?? 0);
            if ($expanded > 64 * MB_IN_BYTES || !empty($stat['encryption_method'])) return new WP_Error('upload_type', 'ZIP 附件过大或已加密。', ['status' => 400]);
            if (!is_string($entry) || strpos($entry, '\\') !== false || preg_match('~(^/|(^|/)\.\.(/|$))~', $entry)) return new WP_Error('upload_type', 'ZIP 附件包含无效路径。', ['status' => 400]);
            if (in_array($entry, $names, true)) return new WP_Error('upload_type', 'ZIP 附件包含重复条目。', ['status' => 400]);
            $names[] = $entry;
            if (preg_match('/\.(php[0-9]?|phtml|phar|html?|xhtml|svg|js|vbs|hta|exe|dll|bat|cmd|sh)$/i', $entry) || preg_match('/vbaProject\.bin$/i', $entry)) return new WP_Error('upload_type', 'ZIP 附件包含不允许的活动内容。', ['status' => 400]);
        }
        return true;
    }

    private static function validate_text($path, $ext, $mime) {
        if (!in_array($mime, ['text/plain','text/csv','application/csv'], true)) return new WP_Error('upload_type', '文本附件内容与允许的文件类型不符。', ['status' => 400]);
        $sample = file_get_contents($path, false, null, 0, min(65536, filesize($path)));
        if ($sample === false || strpos($sample, "\0") !== false) return new WP_Error('upload_type', '文本附件包含不允许的二进制内容。', ['status' => 400]);
        return $ext === 'csv' && in_array($mime, ['text/csv','application/csv'], true) ? 'text/csv' : 'text/plain';
    }

    /** Reject recognizable embedded script/HTML; this is not a general polyglot detector. */
    private static function has_active_markup($path) {
        $handle = fopen($path, 'rb');
        if (!$handle) return true;
        $overlap = '';
        while (!feof($handle)) {
            $chunk = fread($handle, 65536);
            if ($chunk === false) { fclose($handle); return true; }
            $text = $overlap . $chunk;
            if (preg_match('/<\?(php|=)|<\s*(!doctype\s+html|html|script|svg|iframe|object|embed)\b/i', $text)) { fclose($handle); return true; }
            $overlap = substr($text, -128);
        }
        fclose($handle);
        return false;
    }

    private static function valid_office_container(ZipArchive $zip, $ext) {
        $part = $ext === 'docx' ? 'word/document.xml' : 'xl/workbook.xml';
        $content_type = $ext === 'docx' ? 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml';
        $types = self::zip_xml($zip, '[Content_Types].xml', MB_IN_BYTES);
        $document = self::zip_xml($zip, $part, 16 * MB_IN_BYTES);
        if (!$types || !$document || $types->documentElement->localName !== 'Types' || $types->documentElement->namespaceURI !== 'http://schemas.openxmlformats.org/package/2006/content-types') return false;
        $matched = false;
        foreach ($types->documentElement->childNodes as $node) {
            if (!($node instanceof DOMElement)) continue;
            $type = $node->getAttribute('ContentType');
            if (stripos($type, 'macroEnabled') !== false || stripos($type, 'vbaProject') !== false) return false;
            if ($node->localName === 'Override' && $node->getAttribute('PartName') === '/' . $part && $type === $content_type) $matched = true;
        }
        $root = $document->documentElement;
        $namespace = $ext === 'docx' ? 'wordprocessingml' : 'spreadsheetml';
        return $matched && $root->localName === ($ext === 'docx' ? 'document' : 'workbook') && in_array($root->namespaceURI, ['http://schemas.openxmlformats.org/' . $namespace . '/2006/main', 'http://purl.oclc.org/ooxml/' . $namespace . '/main'], true);
    }

    private static function zip_xml(ZipArchive $zip, $name, $limit) {
        if (!class_exists('DOMDocument')) return false;
        $stat = $zip->statName($name);
        if (!$stat || $stat['size'] <= 0 || $stat['size'] > $limit) return false;
        $xml = $zip->getFromName($name);
        if (!is_string($xml) || stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) return false;
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            return $document->loadXML($xml, LIBXML_NONET) && $document->documentElement ? $document : false;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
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
