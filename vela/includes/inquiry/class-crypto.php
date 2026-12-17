<?php
if (!defined('ABSPATH')) exit;

final class Vela_Inquiry_Crypto {

    public static function encrypt($value) {
        $value = (string) $value;
        if ($value === '') return '';
        if (!function_exists('openssl_encrypt') || !function_exists('random_bytes')) {
            return new WP_Error('credential_encryption_failed', '服务器无法安全加密凭据；请启用 OpenSSL 与安全随机数后重试。');
        }
        try {
            $key = hash('sha256', wp_salt('auth'), true);
            $iv = random_bytes(12);
            $tag = '';
            $cipher = openssl_encrypt($value, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
            if (!is_string($cipher) || $cipher === '' || !is_string($tag) || strlen($tag) !== 16 || strlen($iv) !== 12) {
                return new WP_Error('credential_encryption_failed', '服务器未能安全加密凭据；原设置保留。');
            }
            return 'v1:' . base64_encode($iv) . ':' . base64_encode($tag) . ':' . base64_encode($cipher);
        } catch (Throwable $error) {
            return new WP_Error('credential_encryption_failed', '服务器未能安全加密凭据；原设置保留。');
        }
    }

    public static function decrypt($stored) {
        $stored = (string) $stored;
        if ($stored === '') return '';
        if (strpos($stored, 'plain:') === 0) {
            $legacy = base64_decode(substr($stored, 6), true);
            return is_string($legacy) ? $legacy : '';
        }

        $parts = explode(':', $stored, 4);
        if (count($parts) !== 4 || $parts[0] !== 'v1') return $stored;
        $iv = base64_decode($parts[1], true);
        $tag = base64_decode($parts[2], true);
        $cipher = base64_decode($parts[3], true);
        if ($iv === false || $tag === false || $cipher === false) return '';
        if (!function_exists('openssl_decrypt')) return '';
        try {
            $plain = openssl_decrypt($cipher, 'aes-256-gcm', hash('sha256', wp_salt('auth'), true), OPENSSL_RAW_DATA, $iv, $tag);
            return is_string($plain) ? $plain : '';
        } catch (Throwable $error) {
            return '';
        }
    }

    public static function is_encrypted($stored) {
        return is_string($stored) && (strpos($stored, 'v1:') === 0 || strpos($stored, 'plain:') === 0);
    }

    public static function is_legacy_plaintext($stored) {
        return is_string($stored) && strpos($stored, 'plain:') === 0;
    }
}
