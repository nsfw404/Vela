<?php
if (!defined('ABSPATH')) exit;

/** Low-cost server-side screening for Vela inquiry forms; no external service or AI. */
final class Vela_Inquiry_Antispam {
    const TOKEN_FIELD = 'vela_form_token';
    const HONEYPOT_FIELD = 'vela_contact_time';
    const PROVIDERS = [
        'turnstile'=>['field'=>'cf-turnstile-response','endpoint'=>'https://challenges.cloudflare.com/turnstile/v0/siteverify'],
        'hcaptcha'=>['field'=>'h-captcha-response','endpoint'=>'https://api.hcaptcha.com/siteverify'],
        'recaptcha'=>['field'=>'g-recaptcha-response','endpoint'=>'https://www.google.com/recaptcha/api/siteverify'],
    ];

    public static function provider(array $settings) {
        $provider = strtolower(preg_replace('/[^a-z0-9_-]/i', '', (string) ($settings['prescreen_provider'] ?? '')));
        return isset(self::PROVIDERS[$provider]) ? $provider : '';
    }

    public static function token_field($provider) {
        return self::PROVIDERS[$provider]['field'] ?? '';
    }

    /** Preserve encrypted credentials on blank input; clear only on explicit request. */
    public static function save_secret($stored, $submitted, $clear = false) {
        if ($clear) return '';
        $submitted = trim((string) $submitted);
        if ($submitted === '') return (string) $stored;
        $encrypted = Vela_Inquiry_Crypto::encrypt($submitted);
        if (is_wp_error($encrypted) || !is_string($encrypted) || strpos($encrypted, 'v1:') !== 0) {
            return new WP_Error('captcha_secret_encryption_failed', '人机验证密钥加密失败，原设置保留。');
        }
        return $encrypted;
    }

    /** Verify the selected provider token server-side; external failures fail closed. */
    public static function verify(array $payload, array $settings) {
        $provider = self::provider($settings);
        if ($provider === '') return true;
        $field = self::token_field($provider);
        $token = $payload[$field] ?? '';
        if (!is_string($token) || trim($token) === '') {
            return new WP_Error('captcha_required', '请先完成人机验证，再提交询盘。', ['status'=>403]);
        }
        $site_key = trim((string) ($settings['prescreen_site_key'] ?? ''));
        $stored_secret = (string) ($settings['prescreen_secret'] ?? '');
        $secret = Vela_Inquiry_Crypto::decrypt($stored_secret);
        if ($site_key === '' || $secret === '' || is_wp_error($secret)) {
            return new WP_Error('captcha_unconfigured', '人机验证尚未正确配置，请联系网站管理员。', ['status'=>503]);
        }
        $response = wp_remote_post(self::PROVIDERS[$provider]['endpoint'], [
            'timeout'=>8,
            'redirection'=>0,
            'sslverify'=>true,
            'limit_response_size'=>4096,
            'headers'=>['Content-Type'=>'application/x-www-form-urlencoded'],
            'body'=>['secret'=>$secret,'response'=>trim($token)],
        ]);
        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
            return new WP_Error('captcha_unavailable', '人机验证服务暂时不可用，请稍后重试。', ['status'=>503]);
        }
        $result = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($result) || !array_key_exists('success', $result)) {
            return new WP_Error('captcha_unavailable', '人机验证服务暂时不可用，请稍后重试。', ['status'=>503]);
        }
        if ($result['success'] !== true) {
            return new WP_Error('captcha_invalid', '人机验证未通过或已过期，请重新验证。', ['status'=>403]);
        }
        return true;
    }

    public static function token() {
        $issued = time();
        $nonce = wp_generate_password(16, false, false);
        $body = $issued . '.' . $nonce;
        return $body . '.' . hash_hmac('sha256', 'vela-inquiry|' . $body, wp_salt('auth'));
    }

    /** Return a signed issue time, or null for invalid tokens and legacy/API clients. */
    private static function issued_at($token) {
        if (!is_string($token) || !preg_match('/^(\d{10})\.([a-zA-Z0-9]{16})\.([a-f0-9]{64})$/D', $token, $match)) return null;
        $body = $match[1] . '.' . $match[2];
        $expected = hash_hmac('sha256', 'vela-inquiry|' . $body, wp_salt('auth'));
        if (!hash_equals($expected, $match[3])) return null;
        $issued = (int) $match[1];
        if ($issued > time() + 60 || $issued < time() - 2 * DAY_IN_SECONDS) return null;
        return $issued;
    }

    /** Suspicious submissions are retained for review, not automatically deleted. */
    public static function inspect(array $payload, array $settings) {
        if (array_key_exists('prescreen_enabled', $settings) && empty($settings['prescreen_enabled'])) return ['blocked'=>false, 'score'=>0, 'reasons'=>[]];
        $trap = $payload[self::HONEYPOT_FIELD] ?? '';
        if (!is_string($trap) || trim($trap) !== '') return ['blocked'=>false, 'score'=>3, 'reasons'=>['隐藏字段被填写或格式异常']];

        $score = 0; $reasons = [];
        if (!array_key_exists(self::TOKEN_FIELD, $payload)) {
            $score++; $reasons[] = '未提供表单时效凭证（可能是旧表单或 API）';
        } else {
            $issued = self::issued_at($payload[self::TOKEN_FIELD]);
            if ($issued === null) { $score++; $reasons[] = '表单时效凭证无效'; }
            else {
                $elapsed = time() - $issued;
                $minimum = max(0, min(30, (int) ($settings['prescreen_min_seconds'] ?? 3)));
                if ($elapsed < $minimum) { $score++; $reasons[] = '提交速度异常'; }
            }
        }

        $text = strtolower((string) ($payload['subject'] ?? '') . "\n" . (string) ($payload['message'] ?? ''));
        preg_match_all('~https?://(?:www\.)?|(?<![a-z0-9])www\.~i', $text, $urls);
        if (count($urls[0]) >= 3) { $score++; $reasons[] = '正文包含多个外链'; }
        foreach ([
            'seo services', 'guest post', 'backlinks', 'link building', 'rank your website',
            'crypto investment', 'casino bonus', '博彩推广', '代发外链', 'SEO优化服务',
        ] as $phrase) {
            if (strpos($text, strtolower($phrase)) !== false) { $score++; $reasons[] = '命中常见推广垃圾内容特征'; break; }
        }
        $threshold = max(1, min(3, (int) ($settings['prescreen_review_score'] ?? 2)));
        return ['blocked'=>false, 'score'=>$score, 'reasons'=>$score >= $threshold ? array_values(array_unique($reasons)) : []];
    }
}
