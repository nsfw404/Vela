<?php
if (!defined('ABSPATH')) exit;

final class Vela_Inquiry_Crypto {

    public static function encrypt($value) {
        $value = (string) $value;
        if ($value === '') return '';
        if (!function_exists('openssl_encrypt')) return 'plain:' . base64_encode($value);

        $key = hash('sha256', wp_salt('auth'), true);
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($value, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false) return 'plain:' . base64_encode($value);
        return 'v1:' . base64_encode($iv) . ':' . base64_encode($tag) . ':' . base64_encode($cipher);
    }

    public static function decrypt($stored) {
        $stored = (string) $stored;
        if ($stored === '') return '';
        if (strpos($stored, 'plain:') === 0) return base64_decode(substr($stored, 6), true) ?: '';

        $parts = explode(':', $stored, 4);
        if (count($parts) !== 4 || $parts[0] !== 'v1') return $stored;
        $iv = base64_decode($parts[1], true);
        $tag = base64_decode($parts[2], true);
        $cipher = base64_decode($parts[3], true);
        if ($iv === false || $tag === false || $cipher === false) return '';
        $plain = openssl_decrypt($cipher, 'aes-256-gcm', hash('sha256', wp_salt('auth'), true), OPENSSL_RAW_DATA, $iv, $tag);
        return $plain === false ? '' : $plain;
    }

    public static function is_encrypted($stored) {
        return is_string($stored) && (strpos($stored, 'v1:') === 0 || strpos($stored, 'plain:') === 0);
    }
}
