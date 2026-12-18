<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/class-backup-json.php';

/** Portable, bounded archive of one complete Site Release ancestry and its editor state. */
final class Vela_Code_Backup {
    const FORMAT = 'vela-site-release-code';
    const SCHEMA = 1;
    const MAX_BYTES = 16777216;
    const MAX_RECORDS = 200;
    const MAX_SNAPSHOTS = 1024;
    const MAX_JSON_TOKENS = 150000;

    public static function allowed() { return current_user_can('manage_options') && current_user_can('unfiltered_html'); }
    private static function error($text) { return new WP_Error('code_backup', $text); }
    private static function id($value) { return is_string($value) && preg_match('/^[a-f0-9]{32}$/D', $value); }
    private static function keys(array $value, array $keys) {
        $actual = array_keys($value); sort($actual); sort($keys); return $actual === $keys;
    }
    private static function list_array(array $value) { return !$value || array_keys($value) === range(0, count($value)-1); }
    private static function json($value) { return wp_json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); }
    private static function digest(array $archive) { unset($archive['checksum']); $json = self::json($archive); return is_string($json) ? hash('sha256', $json) : ''; }
    private static function origin() { return hash('sha256', home_url('/')); }
    private static function fresh_option($key, $default = false) {
        wp_cache_delete($key, 'options'); wp_cache_delete('notoptions', 'options'); return get_option($key, $default);
    }
    private static function mysql_date($value) {
        if (!is_string($value) || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D', $value)) return false;
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
        return $date && $date->format('Y-m-d H:i:s') === $value;
    }

    /** Read-only logical checkpoint under the same mutex used by all Vela code writers. */
    public static function capture() {
        if (!self::allowed()) return self::error('仅站点管理员可导出代码备份。');
        return Vela_Code_Releases::with_write_lock(function () {
            $head = self::fresh_option(Vela_Site_Releases::HEAD_OPTION, '');
            if (!self::id($head)) return self::error('尚无有效的正式联合发布，请先完成联合发布；本版不导出未纳入组的代码。');
            $records = []; $snapshots = []; $resources = []; $required = []; $cursor = $head;
            while ($cursor !== '') {
                if (isset($records[$cursor])) return self::error('发布历史链存在循环，未生成备份。');
                if (count($records) >= self::MAX_RECORDS) return self::error('完整发布链超过 200 条，未生成备份；请先安排数据库备份，不会截断导出。');
                self::fresh_option(Vela_Site_Releases::RECORD_PREFIX . $cursor);
                $record = Vela_Site_Releases::record($cursor);
                if (!$record) return self::error('发布历史缺失或损坏，未生成备份。');
                $records[$cursor] = $record;
                foreach ($record['refs'] as $resource=>$ref) { $required[$ref] = true; $required[$record['baselines'][$resource]] = true; }
                $cursor = $record['parent'];
            }
            foreach ($records[$head]['refs'] as $resource=>$ref) {
                if (!Vela_Code_Releases::allowed($resource, true)) return self::error('当前账号无权备份其中一项，未生成备份。');
                $state = self::fresh_option(Vela_Code_Releases::PREFIX . $resource);
                if (!is_array($state) || !self::valid_state($state)) return self::error('组内编辑器版本状态缺失或损坏，未生成备份。');
                $resources[$resource] = $state;
                foreach (array_merge([$state['live'], $state['draft']], $state['history']) as $ref) if ($ref !== '') $required[$ref] = true;
            }
            if (count($required) > self::MAX_SNAPSHOTS) return self::error('引用快照超过 1024 项，未生成备份。');
            $bytes = 0;
            foreach ($required as $ref=>$unused) {
                $snapshot = self::fresh_option(Vela_Code_Releases::PREFIX . 'snapshot_' . $ref);
                if (!is_array($snapshot)) return self::error('引用的代码快照缺失，未生成备份。');
                $encoded = self::json($snapshot);
                if (!is_string($encoded)) return self::error('快照无法编码为 UTF-8 JSON，未生成备份。');
                $bytes += strlen($encoded);
                if ($bytes > self::MAX_BYTES) return self::error('完整代码备份超过 16 MiB，未生成备份；不会省略版本或快照。');
                $snapshots[$ref] = $snapshot;
            }
            $archive = ['format'=>self::FORMAT, 'schema'=>self::SCHEMA, 'exported_at'=>gmdate('Y-m-d\TH:i:s\Z'),
                'vela_version'=>VELA_VERSION, 'source'=>self::origin(),
                'payload'=>['head'=>$head, 'records'=>$records, 'resources'=>$resources, 'snapshots'=>$snapshots]];
            $archive['checksum'] = self::digest($archive);
            $json = self::json($archive);
            if (!is_string($json) || strlen($json) > self::MAX_BYTES) return self::error('完整备份文件超过 16 MiB 或编码失败，未生成备份。');
            $checked = self::decode($json);
            if (is_wp_error($checked)) return self::error('备份自检失败：' . $checked->get_error_message());
            if (!Vela_Code_Releases::write_lock_held() || self::fresh_option(Vela_Site_Releases::HEAD_OPTION, '') !== $head) return self::error('导出期间锁或正式版本变化，未生成备份。');
            foreach ($resources as $resource=>$state) if (self::fresh_option(Vela_Code_Releases::PREFIX . $resource) !== $state) return self::error('导出期间草稿发生变化，未生成备份。');
            return ['json'=>$json, 'checksum'=>$archive['checksum'], 'head'=>$head, 'resources'=>count($resources), 'records'=>count($records), 'snapshots'=>count($snapshots), 'bytes'=>strlen($json)];
        });
    }

    private static function valid_state(array $state) {
        if (!self::keys($state, ['revision','draft','live','history']) || !self::id($state['revision'])
            || !is_string($state['draft']) || ($state['draft'] !== '' && !self::id($state['draft']))
            || !self::id($state['live']) || !is_array($state['history']) || !self::list_array($state['history'])
            || count($state['history']) > Vela_Code_Releases::HISTORY_LIMIT) return false;
        foreach ($state['history'] as $ref) if (!self::id($ref)) return false;
        return count(array_unique($state['history'])) === count($state['history']);
    }

    /** Bound structure before json_decode; also reject duplicate / escaped-equivalent keys. */
    private static function json_shape($json) {
        return Vela_Backup_JSON::shape($json, self::MAX_JSON_TOKENS);
    }

    /** Checks bytes, schema and the complete reference graph. Does not execute or store code. */
    public static function decode($json) {
        if (!is_string($json) || $json === '' || strlen($json) > self::MAX_BYTES) return self::error('备份须为不超过 16 MiB 的 JSON 文件。');
        if (!self::json_shape($json)) return self::error('JSON 结构过深、过多、重复键或格式无效。');
        $archive = json_decode($json, true, 16);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($archive)
            || !self::keys($archive, ['format','schema','exported_at','vela_version','source','payload','checksum'])
            || $archive['format'] !== self::FORMAT || $archive['schema'] !== self::SCHEMA
            || !is_string($archive['exported_at']) || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$/D', $archive['exported_at'])
            || !self::mysql_date(str_replace(['T','Z'], [' ',''], $archive['exported_at']))
            || !is_string($archive['vela_version']) || !preg_match('/^[0-9]{1,4}\.[0-9]{1,4}\.[0-9]{1,4}(?:-rc[1-9][0-9]*)?$/D', $archive['vela_version'])
            || !is_string($archive['source']) || !preg_match('/^[a-f0-9]{64}$/D', $archive['source'])
            || !is_string($archive['checksum']) || !preg_match('/^[a-f0-9]{64}$/D', $archive['checksum'])
            || !is_array($archive['payload'])) return self::error('备份格式或版本不支持，未读取为恢复数据。');
        if (!hash_equals(self::digest($archive), $archive['checksum'])) return self::error('备份 SHA256 完整性校验失败。');
        $payload = $archive['payload'];
        if (!self::keys($payload, ['head','records','resources','snapshots']) || !self::id($payload['head'])
            || !is_array($payload['records']) || !$payload['records'] || count($payload['records']) > self::MAX_RECORDS
            || !is_array($payload['resources']) || !$payload['resources'] || count($payload['resources']) > Vela_Site_Releases::RESOURCE_LIMIT
            || !is_array($payload['snapshots']) || !$payload['snapshots'] || count($payload['snapshots']) > self::MAX_SNAPSHOTS) return self::error('备份清单、资源或快照数量无效。');
        $used = []; $cursor = $payload['head']; $seen = []; $child = false;
        while ($cursor !== '') {
            if (isset($seen[$cursor]) || !isset($payload['records'][$cursor]) || !is_array($payload['records'][$cursor])) return self::error('发布链存在循环或缺失记录。');
            $record = $payload['records'][$cursor]; $seen[$cursor] = count($seen);
            if (!self::valid_record($record, $cursor)) return self::error('发布清单校验值或结构无效。');
            if ($child) foreach ($record['baselines'] as $resource=>$ref) if (($child['baselines'][$resource] ?? '') !== $ref) return self::error('历史资源与进入基线不一致。');
            foreach ($record['refs'] as $resource=>$ref) {
                if (!isset($payload['resources'][$resource])) return self::error('历史引用了备份范围外的资源。');
                $used[$ref][$resource] = true; $used[$record['baselines'][$resource]][$resource] = true;
            }
            $child = $record; $cursor = $record['parent'];
        }
        if (count($seen) !== count($payload['records']) || $child['kind'] !== 'baseline' || $child['refs'] !== $child['baselines']) return self::error('备份不是一条从正式版本到原始基线的完整发布链。');
        $head = $payload['records'][$payload['head']];
        if (!self::keys($payload['resources'], array_keys($head['refs']))) return self::error('组内资源与正式清单不一致。');
        foreach ($payload['records'] as $record) if ($record['kind'] === 'rollback'
            && (!isset($seen[$record['rollback_of']]) || $seen[$record['rollback_of']] <= $seen[$record['id']])) return self::error('回滚目标不是该记录的已归档祖先。');
        foreach ($payload['resources'] as $resource=>$state) {
            if (!Vela_Code_Releases::resource_valid($resource) || !is_array($state) || !self::valid_state($state)) return self::error('编辑器指针或历史状态无效。');
            foreach (array_merge([$state['live'],$state['draft']], $state['history']) as $ref) if ($ref !== '') $used[$ref][$resource] = true;
        }
        if (!self::keys($payload['snapshots'], array_keys($used))) return self::error('代码快照缺失或包含未引用的数据。');
        foreach ($payload['snapshots'] as $ref=>$snapshot) {
            if (!self::id($ref) || !is_array($snapshot) || !self::keys($snapshot, ['data','saved_at','user_id'])
                || !is_array($snapshot['data']) || !self::mysql_date($snapshot['saved_at']) || !is_int($snapshot['user_id']) || $snapshot['user_id'] < 1) return self::error('代码快照结构无效。');
            foreach ($used[$ref] as $resource=>$unused) {
                $fields = $resource === 'site' ? array_keys(Vela_Site_Templates::defaults()) : (strpos($resource, 'page_') === 0 ? ['html','css','js'] : ['single_template','archive_template','card_template']);
                if (!$snapshot['data'] || array_diff(array_keys($snapshot['data']), $fields)) return self::error('快照包含范围外字段。');
                foreach ($snapshot['data'] as $value) if (!is_string($value)) return self::error('代码字段必须是 UTF-8 文本。');
                if (strpos($resource, 'page_') === 0 && !isset($snapshot['data']['html'])) return self::error('页面快照缺少 HTML 字段。');
            }
        }
        return $archive;
    }

    private static function valid_record(array $record, $id) {
        $keys = ['schema','id','parent','kind','resources','refs','baselines','dependencies','created_at','user_id','checksum'];
        if (($record['kind'] ?? '') === 'rollback') $keys[] = 'rollback_of';
        if (!self::keys($record, $keys) || $record['schema'] !== 1 || $record['id'] !== $id
            || !is_string($record['parent']) || ($record['parent'] !== '' && !self::id($record['parent']))
            || !in_array($record['kind'], ['baseline','group','rollback'], true) || !self::mysql_date($record['created_at'])
            || !is_int($record['user_id']) || $record['user_id'] < 1 || !is_array($record['refs']) || !$record['refs']
            || count($record['refs']) > Vela_Site_Releases::RESOURCE_LIMIT || !is_array($record['baselines'])
            || array_keys($record['refs']) !== array_keys($record['baselines']) || !is_array($record['resources'])
            || !self::list_array($record['resources']) || count($record['resources']) > Vela_Site_Releases::RESOURCE_LIMIT
            || !is_array($record['dependencies']) || count($record['dependencies']) > 32 || !is_string($record['checksum'])) return false;
        if ($record['kind'] === 'rollback' && !self::id($record['rollback_of'])) return false;
        if (($record['kind'] === 'baseline') !== ($record['parent'] === '') || ($record['kind'] === 'group' && !$record['resources'])) return false;
        $unsigned = $record; unset($unsigned['checksum']);
        if (!hash_equals(hash('sha256', wp_json_encode($unsigned)), $record['checksum'])) return false;
        foreach ($record['refs'] as $resource=>$ref) if (!Vela_Code_Releases::resource_valid($resource) || !self::id($ref) || !self::id($record['baselines'][$resource])) return false;
        $seen = [];
        foreach ($record['resources'] as $resource) {
            if (!is_string($resource) || !isset($record['refs'][$resource]) || isset($seen[$resource])) return false;
            $seen[$resource] = true;
        }
        foreach ($record['dependencies'] as $key=>$label) if (!is_string($key) || !preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $key) || !is_string($label) || strlen($label) > 500) return false;
        return true;
    }

    /** Advisory target comparison only. It never imports, stages, schedules or restores code. */
    public static function preflight($json) {
        if (!self::allowed()) return self::error('仅站点管理员可进行恢复预检查。');
        $archive = self::decode($json); if (is_wp_error($archive)) return $archive;
        $payload = $archive['payload']; $blockers = []; $warnings = []; $items = [];
        if ($archive['source'] !== self::origin()) $blockers[] = '来源站点不一致；本阶段不支持跨站资源 ID 映射。';
        if (version_compare($archive['vela_version'], VELA_VERSION, '>')) $blockers[] = '备份来自更高版本 Vela，请先升级并重新检查。';
        $head = self::fresh_option(Vela_Site_Releases::HEAD_OPTION, '');
        $active = self::id($head) ? Vela_Site_Releases::record($head) : false;
        if ($head !== '' && !$active) $blockers[] = '目标站点正式 Release 指针或清单损坏。';
        if ($active && array_diff(array_keys($active['refs']), array_keys($payload['resources']))) $blockers[] = '目标站点已有额外组内资源，本备份不能覆盖这些资源。';
        $states = []; $refs = $payload['records'][$payload['head']]['refs'];
        foreach ($payload['resources'] as $resource=>$state) {
            $permitted = Vela_Code_Releases::allowed($resource, true);
            if (!$permitted) $blockers[] = '资源不存在或当前账号无权发布：' . $resource;
            $current = self::fresh_option(Vela_Code_Releases::PREFIX . $resource);
            $states[$resource] = $current;
            $current_ref = $active['refs'][$resource] ?? (is_array($current) ? ($current['live'] ?? '') : '');
            $snapshot = self::id($current_ref) ? self::fresh_option(Vela_Code_Releases::PREFIX . 'snapshot_' . $current_ref) : false;
            $same = is_array($snapshot) && is_array($snapshot['data'] ?? null) && $snapshot['data'] === $payload['snapshots'][$refs[$resource]]['data'];
            if ($current_ref !== '' && (!$snapshot || !is_array($snapshot['data'] ?? null))) $blockers[] = '目标正式快照不可读：' . $resource;
            if (($current !== false && (!is_array($current) || !self::valid_state($current))) || ($current === false && isset($active['refs'][$resource]))) $blockers[] = '目标编辑器状态缺失或损坏：' . $resource;
            $items[] = ['resource'=>$resource, 'formal_same'=>$same, 'draft_same'=>is_array($current) && ($current['draft'] ?? '') === $state['draft'], 'permitted'=>$permitted];
        }
        foreach ($payload['records'] as $id=>$record) {
            $local = self::fresh_option(Vela_Site_Releases::RECORD_PREFIX . $id);
            if ($local !== false && $local !== $record) { $blockers[] = '目标站点存在同 ID 但内容不同的发布清单。'; break; }
        }
        foreach ($payload['snapshots'] as $ref=>$snapshot) {
            $local = self::fresh_option(Vela_Code_Releases::PREFIX . 'snapshot_' . $ref);
            if ($local !== false && $local !== $snapshot) { $blockers[] = '目标站点存在同 ID 但内容不同的代码快照。'; break; }
        }
        if (self::fresh_option(Vela_Site_Releases::HEAD_OPTION, '') !== $head) $blockers[] = '检查期间目标正式版本变化，请重新检查。';
        foreach ($states as $resource=>$state) if (self::fresh_option(Vela_Code_Releases::PREFIX . $resource) !== $state) { $blockers[] = '检查期间目标草稿变化，请重新检查。'; break; }
        $warnings[] = 'SHA256 仅检查完整性，不证明文件来源可信或代码安全。';
        $warnings[] = '本报告仅为检查时快照；本次请求不执行恢复，也不保存上传的备份。';
        $warnings[] = '正文、字段、菜单、媒体、SEO、询盘、设置和外部凭据不在备份内，代码中的外链与内嵌敏感信息需自行核对。';
        return ['valid'=>true, 'restore_available'=>false, 'checksum'=>$archive['checksum'], 'archive_head'=>$payload['head'], 'target_head'=>is_string($head) ? $head : '',
            'exported_at'=>$archive['exported_at'], 'version'=>$archive['vela_version'], 'bytes'=>strlen($json), 'records'=>count($payload['records']), 'snapshots'=>count($payload['snapshots']),
            'items'=>$items, 'blockers'=>array_values(array_unique($blockers)), 'warnings'=>$warnings];
    }
}
