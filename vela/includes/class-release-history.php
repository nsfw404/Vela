<?php
if (!defined('ABSPATH')) exit;

/** Bounded history reads and signed, head-bound evidence of chain membership. */
final class Vela_Release_History {
    const PAGE_SIZE = 20;
    const MAX_DEPTH = 10000;
    const TOKEN_TTL = 3600;

    private static function seal($purpose, array $data) {
        global $wpdb;
        $payload = ['purpose'=>$purpose, 'user'=>get_current_user_id(), 'site'=>$wpdb->options, 'issued'=>time(), 'data'=>$data];
        $encoded = rtrim(strtr(base64_encode(wp_json_encode($payload)), '+/', '-_'), '=');
        return $encoded . '.' . hash_hmac('sha256', 'vela-release-history|' . $encoded, wp_salt('auth'));
    }

    private static function open($token, $purpose) {
        global $wpdb;
        if (!is_string($token) || strlen($token) > 2048 || !preg_match('/^([A-Za-z0-9_-]+)\.([a-f0-9]{64})$/D', $token, $parts)) return false;
        if (!hash_equals(hash_hmac('sha256', 'vela-release-history|' . $parts[1], wp_salt('auth')), $parts[2])) return false;
        $json = base64_decode(strtr($parts[1], '-_', '+/'), true);
        if (!is_string($json)) return false;
        $payload = json_decode($json, true, 8);
        if (!is_array($payload) || ($payload['purpose'] ?? '') !== $purpose
            || ($payload['user'] ?? null) !== get_current_user_id() || get_current_user_id() < 1
            || ($payload['site'] ?? '') !== $wpdb->options || !is_int($payload['issued'] ?? null)
            || $payload['issued'] > time() || time() - $payload['issued'] >= self::TOKEN_TTL
            || !is_array($payload['data'] ?? null)) return false;
        return $payload['data'];
    }

    /** At most 21 manifests per page; no snapshots, mutations, or growing OFFSET query. */
    public static function page($cursor = '') {
        if (!current_user_can('unfiltered_html')) return new WP_Error('history_permission', '您无权查看发布历史。');
        $head = Vela_Site_Releases::head_id(true); $start = $head; $offset = 0; $anchor = false;
        if ($cursor !== '') {
            $data = self::open($cursor, 'page');
            if (!$data || ($data['head'] ?? null) !== $head || !is_int($data['offset'] ?? null)
                || $data['offset'] < self::PAGE_SIZE || $data['offset'] >= self::MAX_DEPTH
                || $data['offset'] % self::PAGE_SIZE !== 0 || !is_string($data['start'] ?? null)) {
                return new WP_Error('history_cursor', '历史链接已失效或正式 Release 已变化，请返回最近记录。');
            }
            $anchor = Vela_Site_Releases::record($data['start']);
            if (!$anchor || ($data['checksum'] ?? '') !== $anchor['checksum']) return new WP_Error('history_integrity', '历史清单校验失败，已停止翻页。');
            $start = $data['start']; $offset = $data['offset'];
        }
        $records = []; $reviews = []; $seen = []; $next = ''; $warning = '';
        for ($i = 0; $start !== '' && $i <= self::PAGE_SIZE; $i++) {
            if (isset($seen[$start])) { $warning = '发布历史链存在循环，已停止翻页。'; break; }
            $seen[$start] = true;
            $record = $i === 0 && $anchor ? $anchor : Vela_Site_Releases::record($start);
            if (!$record) { $warning = '发布历史链缺失或校验失败，已停止翻页。'; break; }
            if ($i === self::PAGE_SIZE) {
                if ($offset + self::PAGE_SIZE >= self::MAX_DEPTH) $warning = '本次历史浏览已达到 10000 条安全边界；更早记录仍保留，请通过数据库备份核查。';
                else $next = self::seal('page', ['head'=>$head, 'start'=>$start, 'checksum'=>$record['checksum'], 'offset'=>$offset+self::PAGE_SIZE]);
                break;
            }
            $records[] = $record;
            if ($record['id'] !== $head) $reviews[$record['id']] = self::seal('review', ['head'=>$head, 'target'=>$record['id'], 'checksum'=>$record['checksum']]);
            $start = $record['parent'];
        }
        // Do not hand out evidence from a page whose head changed while it was read.
        if (Vela_Site_Releases::head_id(true) !== $head) return new WP_Error('history_cursor', '正式 Release 已变化，请返回最近记录。');
        return ['head'=>$head, 'records'=>$records, 'reviews'=>$reviews, 'offset'=>$offset, 'next'=>$next, 'warning'=>$warning];
    }

    /** This is chain evidence, never a substitute for nonce or per-resource capabilities. */
    public static function verify_review($proof, array $record, $head) {
        if (!current_user_can('unfiltered_html')) return false;
        $data = self::open($proof, 'review');
        return $data && ($data['head'] ?? null) === $head && ($data['target'] ?? null) === $record['id']
            && ($data['checksum'] ?? null) === $record['checksum'] && $record['id'] !== $head;
    }

    /** Old bookmarks remain valid for the recent page; supplied invalid proofs fail closed. */
    public static function review_for($target, $proof, $head) {
        $record = Vela_Site_Releases::record($target);
        if (!$record) return '';
        if ($proof !== '') return self::verify_review($proof, $record, $head) ? $proof : '';
        $page = self::page();
        return !is_wp_error($page) && $page['head'] === $head ? ($page['reviews'][$target] ?? '') : '';
    }

    /** Aggregate serialized option values in SQL, without returning code or credentials. */
    public static function storage() {
        global $wpdb;
        if (!current_user_can('unfiltered_html') || !current_user_can('manage_options')) return new WP_Error('history_permission', '存储概览仅供站点管理员查看。');
        $buckets = [
            'snapshots'=>['label'=>'代码快照', 'count'=>0, 'bytes'=>0],
            'resources'=>['label'=>'单资源指针与历史', 'count'=>0, 'bytes'=>0],
            'releases'=>['label'=>'Release 清单与指针', 'count'=>0, 'bytes'=>0],
            'pins'=>['label'=>'快照保护标记', 'count'=>0, 'bytes'=>0],
        ];
        $snapshot = $wpdb->esc_like(Vela_Code_Releases::PREFIX . 'snapshot_') . '%';
        $pin = $wpdb->esc_like(Vela_Site_Releases::PIN_PREFIX) . '%';
        $release = $wpdb->esc_like(Vela_Site_Releases::RECORD_PREFIX) . '%';
        $code = $wpdb->esc_like(Vela_Code_Releases::PREFIX) . '%';
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT CASE WHEN option_name LIKE %s THEN 'snapshots' WHEN option_name LIKE %s THEN 'pins' WHEN option_name LIKE %s THEN 'releases' ELSE 'resources' END AS bucket, COUNT(*) AS item_count, COALESCE(SUM(OCTET_LENGTH(option_value)), 0) AS stored_bytes FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s GROUP BY bucket",
            $snapshot, $pin, $release, $code, $release
        ), ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error !== '') return new WP_Error('history_storage', '存储统计读取失败，请稍后重试。');
        $seen = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['bucket'] ?? null) || !isset($buckets[$row['bucket']]) || isset($seen[$row['bucket']])
                || !is_scalar($row['item_count'] ?? null) || !is_scalar($row['stored_bytes'] ?? null)
                || !preg_match('/^[0-9]{1,15}$/D', (string)($row['item_count'] ?? ''))
                || !preg_match('/^[0-9]{1,15}$/D', (string)($row['stored_bytes'] ?? ''))) return new WP_Error('history_storage', '存储统计结果不可用，请稍后重试。');
            $seen[$row['bucket']] = true;
            $buckets[$row['bucket']]['count'] = (int)$row['item_count'];
            $buckets[$row['bucket']]['bytes'] = (int)$row['stored_bytes'];
        }
        return $buckets;
    }

    public static function render_storage() {
        $storage = self::storage();
        echo '<section class="ss-card vela-release-card"><h2>代码版本存储概览</h2>';
        if (is_wp_error($storage)) echo '<p role="alert">' . esc_html($storage->get_error_message()) . '</p>';
        else {
            echo '<p>仅统计本站代码版本相关 options 的序列化值字节，不读取代码正文，也不代表数据库磁盘占用。</p>';
            echo '<div class="vela-release-table" tabindex="0" role="region" aria-label="代码版本存储用量"><table class="widefat striped"><thead><tr><th scope="col">类别</th><th scope="col">记录数</th><th scope="col">序列化值大小</th></tr></thead><tbody>';
            $total = 0;
            foreach ($storage as $bucket) {
                $total += $bucket['bytes'];
                echo '<tr><th scope="row">' . esc_html($bucket['label']) . '</th><td>' . esc_html((string)$bucket['count']) . '</td><td>' . esc_html(number_format($bucket['bytes']/MB_IN_BYTES, 2) . ' MiB · ' . $bucket['bytes'] . ' 字节') . '</td></tr>';
            }
            echo '</tbody></table></div><p><strong>合计：' . esc_html(number_format($total/MB_IN_BYTES, 2) . ' MiB · ' . $total . ' 字节') . '</strong></p>';
            echo '<p>统计包含保留的旧版本、未激活清单和保护标记，不包含临时预览、缓存、正文、媒体、询盘或外部凭据。结果为查询时快照，发布或保存后请刷新。</p>';
        }
        $active = Vela_Site_Releases::active_record();
        echo '<h3>当前容量边界</h3><ul><li>累计纳入联合发布：' . esc_html((string)($active ? count($active['refs']) : 0)) . ' / 32 项；回滚不会释放资源名额。</li><li>每组所选代码 JSON 合计最多 32 MiB，单项最多 16 MiB；各编辑器原有限制继续生效。</li><li>历史每页 20 条，一次浏览最多 10000 条。清单、基线及保护快照不自动删除；可在「发布与历史」删除单条旧记录，当前正式版本和基线除外。</li></ul>';
        echo '<p>本页只读，不清理历史、不修改正式代码。单条删除在「发布与历史」中执行；代码历史不等于完整站点备份，长期高频发布前应安排数据库备份。</p></section>';
    }
}
