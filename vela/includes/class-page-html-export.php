<?php
if (!defined('ABSPATH')) exit;

/**
 * Read-only export of one page's code history.
 *
 * The archive contains the live/draft pointers, the recent history and every
 * referenced snapshot. It never imports, never prunes pointers and never
 * rewrites the Site Release chain. Pages that belong to a Site Release are
 * refused: their export belongs to the group code backup.
 */
final class Vela_Page_HTML_Export {
    const FORMAT = 'vela-page-html';
    const SCHEMA = 1;
    const MAX_BYTES = 16777216;
    const MAX_SNAPSHOTS = 1024;
    const MAX_JSON_TOKENS = 150000;

    public function __construct() {
        add_action('admin_post_vela_page_html_export', [$this, 'export_action']);
    }

    public static function allowed($post_id) {
        $post_id = absint($post_id);
        return $post_id > 0 && get_post_type($post_id) === 'page'
            && current_user_can('edit_post', $post_id)
            && current_user_can('unfiltered_html');
    }

    private static function error($message, $code = 'page_export') {
        return new WP_Error($code, $message);
    }

    private static function json($value) {
        return wp_json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function id($value) {
        return is_string($value) && preg_match('/^[a-f0-9]{32}$/D', $value);
    }

    /** Hash the archive without its own checksum field. */
    private static function digest(array $archive) {
        unset($archive['checksum']);
        $json = self::json($archive);
        return is_string($json) ? hash('sha256', $json) : '';
    }

    /** Snapshots carry no persistent checksum; recompute it when exporting. */
    private static function data_digest(array $data) {
        $json = self::json($data);
        return is_string($json) ? hash('sha256', $json) : '';
    }

    private static function source() {
        return hash('sha256', home_url('/'));
    }

    private static function fresh_option($key, $default = false) {
        wp_cache_delete($key, 'options');
        wp_cache_delete('notoptions', 'options');
        return get_option($key, $default);
    }

    private static function mysql_date($value) {
        if (!is_string($value) || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D', $value)) return false;
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
        return $date && $date->format('Y-m-d H:i:s') === $value;
    }

    private static function keys(array $value, array $keys) {
        $actual = array_keys($value);
        sort($actual);
        sort($keys);
        return $actual === $keys;
    }

    private static function list_array(array $value) {
        return !$value || array_keys($value) === range(0, count($value) - 1);
    }

    private static function valid_state(array $state, $legacy) {
        if (!self::keys($state, ['revision', 'draft', 'live', 'history'])) return false;
        if ($legacy) {
            if (!is_string($state['revision']) || !preg_match('/^legacy_[a-f0-9]{64}$/D', $state['revision'])) return false;
            if ($state['draft'] !== '' || $state['live'] !== '' || !is_array($state['history'])) return false;
            return $state['history'] === [];
        }
        if (!self::id($state['revision']) || !is_string($state['draft']) || !is_string($state['live'])) return false;
        if (($state['draft'] !== '' && !self::id($state['draft'])) || ($state['live'] !== '' && !self::id($state['live']))) return false;
        if (!is_array($state['history']) || !self::list_array($state['history'])) return false;
        if (count($state['history']) > Vela_Code_Releases::HISTORY_LIMIT) return false;
        foreach ($state['history'] as $ref) if (!self::id($ref)) return false;
        return count(array_unique($state['history'])) === count($state['history']);
    }

    private static function valid_data(array $data) {
        if (!$data || array_diff(array_keys($data), ['html', 'css', 'js'])) return false;
        if (!isset($data['html']) || !is_string($data['html'])) return false;
        foreach ($data as $value) if (!is_string($value)) return false;
        return true;
    }

    /**
     * Build one self-checked export under the same mutex used by code writers.
     * The lock is read-only here: no option or pointer is created or removed.
     */
    public static function capture($post_id) {
        $post_id = absint($post_id);
        if (!self::allowed($post_id)) return self::error('当前账号没有导出此页面代码的权限。', 'forbidden');
        $resource = 'page_' . $post_id;
        if (class_exists('Vela_Site_Releases') && Vela_Site_Releases::manages($resource)) {
            return self::error('此页面由当前联合发布管理，单页导出不包含发布链。请到「联合发布 → 代码备份」导出整组代码。', 'group_managed');
        }
        if (!class_exists('Vela_Code_Releases')) return self::error('代码版本模块未加载，无法导出。');

        return Vela_Code_Releases::with_write_lock(function () use ($post_id, $resource) {
            $fallback = Vela_Code_Releases::fallback($resource);
            if (!is_array($fallback) || !self::valid_data($fallback)) return self::error('页面代码字段结构无效，未生成导出。');
            $raw = self::fresh_option(Vela_Code_Releases::PREFIX . $resource, false);
            $legacy = !is_array($raw);
            if ($legacy) {
                $state = ['revision' => 'legacy_' . hash('sha256', (string) wp_json_encode($fallback)), 'draft' => '', 'live' => '', 'history' => []];
            } else {
                $state = $raw;
                if (!self::valid_state($state, false)) return self::error('页面代码版本状态缺失或损坏，未生成导出。');
            }
            $refs = array_values(array_unique(array_merge([$state['live'], $state['draft']], $state['history'])));
            $refs = array_values(array_filter($refs, function ($ref) { return $ref !== ''; }));
            if (count($refs) > self::MAX_SNAPSHOTS) return self::error('引用快照超过 1024 项，未生成导出；不会截断版本。', 'too_many_snapshots');

            $snapshots = [];
            $bytes = strlen((string) self::json($fallback));
            foreach ($refs as $ref) {
                $snapshot = self::fresh_option(Vela_Code_Releases::PREFIX . 'snapshot_' . $ref);
                if (!is_array($snapshot) || !isset($snapshot['data']) || !is_array($snapshot['data'])
                    || !self::valid_data($snapshot['data']) || !self::mysql_date($snapshot['saved_at'] ?? null)
                    || !is_int($snapshot['user_id'] ?? null) || $snapshot['user_id'] < 1) {
                    return self::error('引用的代码快照缺失或结构无效，未生成导出；不会省略版本。', 'missing_snapshot');
                }
                $checksum = self::data_digest($snapshot['data']);
                if ($checksum === '') return self::error('代码快照无法编码为 UTF-8 JSON，未生成导出。');
                $bytes += strlen((string) self::json($snapshot['data']));
                if ($bytes > self::MAX_BYTES) return self::error('页面代码版本超过 16 MiB，未生成导出；不会截断版本。', 'too_large');
                $snapshots[$ref] = ['data' => $snapshot['data'], 'saved_at' => $snapshot['saved_at'], 'user_id' => $snapshot['user_id'], 'checksum' => $checksum];
            }

            $payload = [
                'resource' => $resource,
                'post_id' => $post_id,
                'title' => (string) get_post_field('post_title', $post_id),
                'legacy' => $legacy,
                'state' => ['revision' => $state['revision'], 'draft' => $state['draft'], 'live' => $state['live'], 'history' => array_values($state['history'])],
                'fallback' => $fallback,
                'snapshots' => $snapshots,
            ];
            $archive = ['format' => self::FORMAT, 'schema' => self::SCHEMA, 'exported_at' => gmdate('Y-m-d\TH:i:s\Z'),
                'vela_version' => VELA_VERSION, 'source' => self::source(), 'payload' => $payload];
            $archive['checksum'] = self::digest($archive);
            $json = self::json($archive);
            if (!is_string($json) || $json === '' || strlen($json) > self::MAX_BYTES) return self::error('导出文件超过 16 MiB 或编码失败，未生成导出。');
            $checked = self::decode($json);
            if (is_wp_error($checked)) return self::error('导出自检失败：' . $checked->get_error_message());

            // Read-only proof: the state and page meta must not move during capture.
            if (self::fresh_option(Vela_Code_Releases::PREFIX . $resource, false) !== $raw) {
                return self::error('导出期间版本状态发生变化，未生成导出。', 'changed');
            }
            if ((string) get_post_meta($post_id, Vela_Page_HTML::META_KEY, true) !== (string) $fallback['html']) {
                return self::error('导出期间页面代码发生变化，未生成导出。', 'changed');
            }
            return ['json' => $json, 'checksum' => $archive['checksum'], 'bytes' => strlen($json),
                'snapshots' => count($snapshots), 'legacy' => $legacy];
        });
    }

    /** Validate bytes, schema, checksums and the complete page reference graph. */
    public static function decode($json) {
        if (!is_string($json) || $json === '' || strlen($json) > self::MAX_BYTES) return self::error('导出须为不超过 16 MiB 的 JSON 文件。');
        if (!class_exists('Vela_Backup_JSON') || !Vela_Backup_JSON::shape($json, self::MAX_JSON_TOKENS))
            return self::error('JSON 结构过深、过多、重复键或格式无效。');
        $archive = json_decode($json, true, 16);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($archive)
            || !self::keys($archive, ['format', 'schema', 'exported_at', 'vela_version', 'source', 'payload', 'checksum'])
            || $archive['format'] !== self::FORMAT || $archive['schema'] !== self::SCHEMA
            || !is_string($archive['exported_at']) || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$/D', $archive['exported_at'])
            || !self::mysql_date(str_replace(['T', 'Z'], [' ', ''], $archive['exported_at']))
            || !is_string($archive['vela_version']) || !preg_match('/^[0-9]{1,4}\.[0-9]{1,4}\.[0-9]{1,4}(?:-rc[1-9][0-9]*)?$/D', $archive['vela_version'])
            || !is_string($archive['source']) || !preg_match('/^[a-f0-9]{64}$/D', $archive['source'])
            || !is_string($archive['checksum']) || !preg_match('/^[a-f0-9]{64}$/D', $archive['checksum'])
            || !is_array($archive['payload'])) return self::error('导出格式或版本不支持。');
        if (!hash_equals(self::digest($archive), $archive['checksum'])) return self::error('导出 SHA256 完整性校验失败。');

        $payload = $archive['payload'];
        if (!self::keys($payload, ['resource', 'post_id', 'title', 'legacy', 'state', 'fallback', 'snapshots'])
            || !is_string($payload['resource']) || !preg_match('/^page_[1-9][0-9]*$/D', $payload['resource'])
            || !is_int($payload['post_id']) || $payload['post_id'] < 1 || $payload['resource'] !== 'page_' . $payload['post_id']
            || !is_string($payload['title']) || !is_bool($payload['legacy'])
            || !is_array($payload['state']) || !self::valid_state($payload['state'], $payload['legacy'])
            || !is_array($payload['fallback']) || !self::valid_data($payload['fallback'])
            || !is_array($payload['snapshots']) || count($payload['snapshots']) > self::MAX_SNAPSHOTS) return self::error('导出清单、状态或快照数量无效。');

        $refs = array_values(array_unique(array_merge([$payload['state']['live'], $payload['state']['draft']], $payload['state']['history'])));
        $refs = array_values(array_filter($refs, function ($ref) { return $ref !== ''; }));
        if ($payload['legacy'] && $refs) return self::error('旧版页面导出不应包含版本快照。');
        $expected = $refs; sort($expected);
        $actual = array_keys($payload['snapshots']); sort($actual);
        if ($expected !== $actual) return self::error('代码快照缺失或包含未引用的数据。');
        foreach ($payload['snapshots'] as $ref => $snapshot) {
            if (!self::id($ref) || !is_array($snapshot)
                || !self::keys($snapshot, ['data', 'saved_at', 'user_id', 'checksum'])
                || !is_array($snapshot['data']) || !self::valid_data($snapshot['data'])
                || !self::mysql_date($snapshot['saved_at']) || !is_int($snapshot['user_id']) || $snapshot['user_id'] < 1
                || !is_string($snapshot['checksum']) || !preg_match('/^[a-f0-9]{64}$/D', $snapshot['checksum'])
                || !hash_equals(self::data_digest($snapshot['data']), $snapshot['checksum'])) return self::error('代码快照结构或校验值无效。');
        }
        return $archive;
    }

    public function export_action() {
        $post_id = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;
        if (!$post_id && isset($_GET['post_id'])) $post_id = absint($_GET['post_id']);
        if (!self::allowed($post_id)) wp_die('仅能编辑该页面的账号可导出页面代码。', '', ['response' => 403]);
        check_admin_referer('vela_page_html_export_' . $post_id);
        nocache_headers();
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
        header('X-Robots-Tag: noindex, nofollow, noarchive');
        if (headers_sent()) wp_die('响应已开始，下载已停止；请检查其他插件的提前输出。', '', ['response' => 500]);
        $export = self::capture($post_id);
        if (is_wp_error($export)) wp_die(esc_html($export->get_error_message()), '', ['response' => 409, 'back_link' => true]);
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="vela-page-' . $post_id . '-' . gmdate('Ymd\THis\Z') . '.json"');
        header('Cache-Control: private, no-store, no-cache, must-revalidate', true);
        header('Content-Length: ' . strlen($export['json']));
        echo $export['json'];
        exit;
    }
}
