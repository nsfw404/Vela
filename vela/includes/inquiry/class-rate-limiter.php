<?php
if (!defined('ABSPATH')) exit;

/** Database-authoritative, connection-fenced submission allowances. */
final class Vela_Inquiry_Rate_Limiter {
    const PREFIX = 'vela_inquiry_rate_v1_';
    const IP_PREFIX = self::PREFIX . 'ip_';
    const CAPACITY = 4096;
    const CLEANUP_BATCH = 100;
    const LOCK_WAIT = 2;

    public function __construct() {
        add_action('vela_cleanup', [$this, 'cleanup']);
    }

    public static function consume($ip, array $settings) {
        if (!is_string($ip) || !filter_var($ip, FILTER_VALIDATE_IP)) return self::invalid_ip();
        $ip = inet_ntop(inet_pton($ip));
        $window = max(60, (int) ($settings['rate_window'] ?? 600));
        $limit = max(1, (int) ($settings['rate_limit'] ?? 5));
        $key = self::IP_PREFIX . hash('sha256', $ip);
        return self::locked('ip|' . $ip, function ($lock) use ($ip, $key, $window, $limit) {
            $raw = self::read_option($key, $lock);
            if ($raw !== null) return self::reserve($key, $raw, $window, $limit, $lock);
            return self::locked('create', function ($creation) use ($ip, $key, $window, $limit, $lock) {
                self::assert_held($lock);
                return self::create($ip, $key, $window, $limit, $creation);
            });
        });
    }

    public static function invalid_ip() {
        return new WP_Error('invalid_client_ip', '无法识别有效的客户端地址。', ['status'=>400]);
    }

    private static function unavailable() {
        return new WP_Error('rate_unavailable', '提交限流服务暂不可用，请稍后重试。', ['status'=>503]);
    }

    private static function exceeded() {
        return new WP_Error('rate_limited', '提交过于频繁，请稍后再试。', ['status'=>429]);
    }

    private static function locked($scope, callable $operation) {
        $lock = null;
        $result = self::unavailable();
        try {
            $lock = self::acquire($scope);
            $result = $operation($lock);
            self::assert_held($lock);
        } catch (Throwable $error) {
            $result = self::unavailable();
        } finally {
            if ($lock !== null && !self::release($lock)) $result = self::unavailable();
        }
        return $result;
    }

    private static function acquire($scope) {
        global $wpdb;
        $name = 'vela_rate_' . substr(hash('sha256', (defined('DB_NAME') ? DB_NAME : '') . '|' . $wpdb->options . '|' . $scope), 0, 48);
        $connection = (int) self::scalar('SELECT CONNECTION_ID()');
        if ($connection < 1) throw new RuntimeException('rate connection');
        $lock = ['name'=>$name, 'connection'=>$connection];
        try {
            // Capture the connection before GET_LOCK. A reconnect cannot acquire the lock
            // because the statement is conditional on that captured connection ID.
            $acquired = self::scalar($wpdb->prepare(
                'SELECT IF(CONNECTION_ID() = %d, GET_LOCK(%s, %d), NULL)',
                $connection,
                $name,
                self::LOCK_WAIT
            ));
            if ((string) $acquired !== '1') throw new RuntimeException('rate lock');
            self::assert_held($lock);
            if ((string) self::scalar('SELECT @@SESSION.autocommit') !== '1') throw new RuntimeException('rate autocommit');
            // MySQL rejects this inside an existing transaction. Do not commit a caller's work.
            self::query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            self::assert_held($lock);
            return $lock;
        } catch (Throwable $error) {
            self::release($lock);
            throw $error;
        }
    }

    private static function fence(array $lock) {
        global $wpdb;
        return $wpdb->prepare('CONNECTION_ID() = %d AND IS_USED_LOCK(%s) = %d', $lock['connection'], $lock['name'], $lock['connection']);
    }

    private static function assert_held(array $lock) {
        if ($lock['connection'] < 1 || (string) self::scalar('SELECT ' . self::fence($lock)) !== '1') throw new RuntimeException('rate connection');
    }

    private static function release(array $lock) {
        global $wpdb;
        try {
            self::assert_held($lock);
            $sql = $wpdb->prepare('SELECT RELEASE_LOCK(%s) WHERE ', $lock['name']) . self::fence($lock);
            return (string) self::scalar($sql) === '1';
        } catch (Throwable $error) {
            return false;
        }
    }

    private static function query($sql) {
        global $wpdb;
        $result = $wpdb->query($sql);
        if ($result === false || $wpdb->last_error !== '') throw new RuntimeException('rate storage');
        return $result;
    }

    private static function scalar($sql) {
        global $wpdb;
        $value = $wpdb->get_var($sql);
        if ($wpdb->last_error !== '' || $value === null) throw new RuntimeException('rate read');
        return $value;
    }

    private static function rows($sql, array $lock) {
        global $wpdb;
        self::assert_held($lock);
        $rows = $wpdb->get_results($sql, ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error !== '') throw new RuntimeException('rate rows');
        self::assert_held($lock);
        return $rows;
    }

    private static function read_option($key, array $lock) {
        global $wpdb;
        $rows = self::rows($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $key), $lock);
        return $rows ? (string) $rows[0]['option_value'] : null;
    }

    private static function put_option($key, $old, array $value, array $lock) {
        global $wpdb;
        $json = wp_json_encode($value);
        if (!is_string($json)) throw new RuntimeException('rate encoding');
        self::assert_held($lock);
        if ($old === null) {
            $sql = $wpdb->prepare("INSERT INTO {$wpdb->options} (option_name, option_value, autoload) SELECT %s, %s, 'no' WHERE ", $key, $json) . self::fence($lock);
        } else {
            $sql = $wpdb->prepare("UPDATE {$wpdb->options} SET option_value = %s, autoload = 'no' WHERE option_name = %s AND BINARY option_value = %s AND ", $json, $key, $old) . self::fence($lock);
        }
        if (self::query($sql) !== 1) throw new RuntimeException('rate compare');
        self::assert_held($lock);
    }

    private static function now(array $lock) {
        self::assert_held($lock);
        $now = (int) self::scalar('SELECT UNIX_TIMESTAMP()');
        self::assert_held($lock);
        if ($now < 1) throw new RuntimeException('rate clock');
        return $now;
    }

    private static function state($raw) {
        $state = json_decode($raw, true);
        if (!is_array($state) || ($state['schema'] ?? null) !== 1 || !is_int($state['count'] ?? null) || $state['count'] < 0 || !is_int($state['expires'] ?? null) || $state['expires'] < 1) throw new RuntimeException('rate state');
        return $state;
    }

    private static function reserve($key, $raw, $window, $limit, array $lock) {
        $state = self::state($raw);
        $now = self::now($lock);
        if ($state['expires'] <= $now) $state['count'] = 0;
        if ($state['count'] >= $limit) return self::exceeded();
        $state['count']++;
        $state['expires'] = self::expires($now, $window);
        self::put_option($key, $raw, $state, $lock);
        return true;
    }

    private static function create($ip, $key, $window, $limit, array $lock) {
        $raw = self::read_option($key, $lock);
        if ($raw !== null) return self::reserve($key, $raw, $window, $limit, $lock);
        $now = self::now($lock);
        $migration = self::migration($window, $now, $lock);
        if ($migration['cache_until'] > $now) return self::unavailable();
        self::cleanup_batch($lock);
        self::capacity($lock);
        $state = $migration['cache_until'] > 0 ? ['schema'=>1,'count'=>0,'expires'=>self::expires($now, $window)] : self::legacy($ip, $now, $window, $lock);
        $grant = $state['count'] < $limit;
        if ($grant) {
            $state['count']++;
            $state['expires'] = self::expires($now, $window);
        }
        self::put_option($key, null, $state, $lock);
        return $grant ? true : self::exceeded();
    }

    /** External caches expose neither reliable old TTLs nor a portable miss/error distinction. */
    private static function migration($window, $now, array $lock) {
        $key = self::PREFIX . 'migration';
        $raw = self::read_option($key, $lock);
        $state = $raw === null ? ['schema'=>1,'cache_until'=>0] : json_decode($raw, true);
        if (!is_array($state) || ($state['schema'] ?? null) !== 1 || !is_int($state['cache_until'] ?? null) || $state['cache_until'] < 0) throw new RuntimeException('rate migration');
        if ($state['cache_until'] === 0 && wp_using_ext_object_cache()) {
            $state['cache_until'] = self::expires($now, $window);
            self::put_option($key, $raw, $state, $lock);
        } elseif ($raw === null) {
            self::put_option($key, null, $state, $lock);
        }
        return $state;
    }

    private static function legacy($ip, $now, $window, array $lock) {
        $key = 'vela_rate_' . md5($ip);
        $count = self::read_option('_transient_' . $key, $lock);
        $expiry = self::read_option('_transient_timeout_' . $key, $lock);
        if ($count === null && $expiry === null) return ['schema'=>1,'count'=>0,'expires'=>self::expires($now, $window)];
        $count = self::integer($count);
        $expires = self::integer($expiry);
        if ($expires <= $now) return ['schema'=>1,'count'=>0,'expires'=>self::expires($now, $window)];
        return ['schema'=>1,'count'=>$count,'expires'=>$expires];
    }

    private static function expires($now, $window) {
        $expires = $now + $window;
        if (!is_int($expires)) throw new RuntimeException('rate overflow');
        return $expires;
    }

    private static function integer($value) {
        if (!is_string($value) || !preg_match('/^(0|[1-9][0-9]*)$/D', $value) || strlen($value) > strlen((string) PHP_INT_MAX)) throw new RuntimeException('rate integer');
        $integer = (int) $value;
        if ((string) $integer !== $value) throw new RuntimeException('rate integer overflow');
        return $integer;
    }

    private static function capacity(array $lock) {
        global $wpdb;
        $like = $wpdb->esc_like(self::IP_PREFIX) . '%';
        $sql = $wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name LIMIT %d", $like, self::CAPACITY + 1);
        if (count(self::rows($sql, $lock)) >= self::CAPACITY) throw new RuntimeException('rate capacity');
    }

    public function cleanup() {
        return self::locked('create', function ($lock) { self::cleanup_batch($lock); return true; });
    }

    /** A bounded index walk and byte CAS cannot erase an allowance renewed concurrently. */
    private static function cleanup_batch(array $lock) {
        global $wpdb;
        $key = self::PREFIX . 'cursor';
        $old = self::read_option($key, $lock);
        $cursor = $old === null ? ['schema'=>1,'after'=>''] : json_decode($old, true);
        if (!is_array($cursor) || ($cursor['schema'] ?? null) !== 1 || !is_string($cursor['after'] ?? null)) throw new RuntimeException('rate cursor');
        if ($cursor['after'] !== '' && !preg_match('/^' . preg_quote(self::IP_PREFIX, '/') . '[a-f0-9]{64}$/D', $cursor['after'])) throw new RuntimeException('rate cursor key');
        $sql = $wpdb->prepare("SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name > %s ORDER BY option_name LIMIT %d", $wpdb->esc_like(self::IP_PREFIX) . '%', $cursor['after'], self::CLEANUP_BATCH);
        $rows = self::rows($sql, $lock);
        $now = self::now($lock);
        foreach ($rows as $row) self::remove_expired($row, $now, $lock);
        $cursor['after'] = count($rows) === self::CLEANUP_BATCH ? (string) end($rows)['option_name'] : '';
        $encoded = wp_json_encode($cursor);
        if ($old !== $encoded) self::put_option($key, $old, $cursor, $lock);
    }

    private static function remove_expired(array $row, $now, array $lock) {
        global $wpdb;
        $state = self::state((string) $row['option_value']);
        if ($state['expires'] > $now) return;
        $sql = $wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND BINARY option_value = %s AND ", $row['option_name'], $row['option_value']) . self::fence($lock);
        self::assert_held($lock);
        $result = self::query($sql);
        if ($result !== 0 && $result !== 1) throw new RuntimeException('rate cleanup');
        self::assert_held($lock);
    }
}
