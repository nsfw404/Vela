<?php
if (!defined('ABSPATH')) exit;

/** Low-cost server-side screening for Vela inquiry forms; no external service or AI. */
final class Vela_Inquiry_Antispam {
    const TOKEN_FIELD = 'vela_form_token';
    const HONEYPOT_FIELD = 'vela_contact_time';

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
