<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/class-backup-json.php';
require_once __DIR__ . '/class-content-dependencies.php';

/** Read-only content archive, deliberately separate from code release recovery. */
final class Vela_Content_Backup {
    const FORMAT = 'vela-content-data';
    const SCHEMA = 1;
    const MAX_BYTES = 16777216;
    const MAX_POSTS = 500;
    const MAX_META = 25000;
    const MAX_JSON_TOKENS = 500000;
    const FIXED_META = ['_vela_editor_mode', '_vela_seo_metadata', '_vela_noindex', '_vela_keep_full_url', '_thumbnail_id'];
    const POST_STRINGS = ['type', 'status', 'slug', 'title', 'content', 'excerpt', 'date', 'date_gmt', 'modified', 'modified_gmt', 'comment_status', 'ping_status'];

    public static function allowed() { return current_user_can('manage_options') && current_user_can('unfiltered_html'); }
    private static function error($text) { return new WP_Error('content_backup', $text); }
    // WordPress's encoder may repair invalid UTF-8; a byte-preserving archive must reject it.
    private static function json($value) { return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); }
    private static function keys(array $value, array $keys) {
        $actual = array_keys($value); sort($actual); sort($keys); return $actual === $keys;
    }
    private static function listed(array $value) { return !$value || array_keys($value) === range(0, count($value) - 1); }
    private static function digest(array $archive) {
        unset($archive['checksum']); $json = self::json($archive); return is_string($json) ? hash('sha256', $json) : '';
    }

    /** No option cache, object cache, query filters, serialized objects or uploaded data are consulted. */
    private static function rows($sql) {
        global $wpdb;
        $rows = $wpdb->get_results($sql, ARRAY_A);
        return !is_array($rows) || $wpdb->last_error !== '' ? self::error('内容备份数据库读取失败，未生成文件或继续目标检查。') : $rows;
    }

    private static function valid_definitions($definitions) {
        if (!is_array($definitions) || count($definitions) > 22) return false;
        foreach ($definitions as $key => $def) {
            if (!is_string($key) || !preg_match('/^(?:__post|__page|[a-z][a-z0-9_]{0,14})$/D', $key)
                || !is_array($def) || !self::keys($def, ['key','label','slug','enabled','classification','fields'])
                || $def['key'] !== $key || !is_string($def['label']) || !is_string($def['slug'])
                || !is_bool($def['enabled']) || !is_bool($def['classification'])
                || !is_array($def['fields']) || !self::listed($def['fields']) || count($def['fields']) > 40) return false;
            $seen = [];
            foreach ($def['fields'] as $field) {
                if (!is_array($field) || !self::keys($field, ['key','label','type','group','required','help','choices'])
                    || !is_string($field['key']) || !preg_match('/^[a-z][a-z0-9_]{0,39}$/D', $field['key']) || isset($seen[$field['key']])
                    || !is_string($field['label']) || !is_string($field['type']) || !isset(Vela_Content::field_types()[$field['type']])
                    || !is_string($field['group']) || !is_bool($field['required']) || !is_string($field['help'])
                    || !is_array($field['choices']) || count($field['choices']) > 100) return false;
                foreach ($field['choices'] as $value => $label) if ((!is_string($value) && !is_int($value)) || !is_string($label)) return false;
                $seen[$field['key']] = true;
            }
        }
        return true;
    }

    private static function definitions() {
        global $wpdb;
        $where = $wpdb->prepare('option_name IN (%s,%s)', Vela_Content::OPTION, Vela_Content::BUILTIN_OPTION);
        $sizes = self::rows('SELECT option_name, OCTET_LENGTH(option_value) AS bytes FROM ' . $wpdb->options . ' WHERE ' . $where . ' ORDER BY option_name');
        if (is_wp_error($sizes)) return $sizes;
        $total = 0;
        foreach ($sizes as $row) { $total += (int) ($row['bytes'] ?? self::MAX_BYTES + 1); if ($total > self::MAX_BYTES) return self::error('内容字段配置超过 16 MiB，未读取完整配置或生成截断备份。'); }
        $gate = '(SELECT COALESCE(SUM(OCTET_LENGTH(option_value)),0) FROM ' . $wpdb->options . ' WHERE ' . $where . ') <= ' . self::MAX_BYTES;
        $rows = self::rows('SELECT option_name, LEFT(option_value, ' . (self::MAX_BYTES + 1) . ') AS option_value FROM ' . $wpdb->options . ' WHERE ' . $where . ' AND ' . $gate . ' ORDER BY option_name');
        if (is_wp_error($rows)) return $rows;
        if (count($rows) !== count($sizes)) return self::error('读取期间内容字段配置变化，请暂停编辑后重试。');
        $definitions = []; $bytes = 0; $seen = [];
        foreach ($rows as $row) {
            if (!isset($row['option_name'], $row['option_value']) || !is_string($row['option_value'])
                || !in_array($row['option_name'], [Vela_Content::OPTION, Vela_Content::BUILTIN_OPTION], true) || isset($seen[$row['option_name']])) return self::error('内容字段配置读取异常。');
            $seen[$row['option_name']] = true; $bytes += strlen($row['option_value']);
            if ($bytes > self::MAX_BYTES) return self::error('内容字段配置超过 16 MiB，未生成截断备份。');
            // Stored definitions are trusted only as plain data; never instantiate a class.
            $value = @unserialize($row['option_value'], ['allowed_classes' => false, 'max_depth' => 12]);
            if (!is_array($value) || count($value) > 22) return self::error('内容字段配置缺失或损坏。');
            foreach ($value as $key => $definition) {
                $builtin = in_array($key, ['__post','__page'], true);
                if (($row['option_name'] === Vela_Content::BUILTIN_OPTION) !== $builtin || isset($definitions[$key]) || !is_array($definition)) return self::error('内容类型配置标识无效或重复。');
                // Template code and unknown extension settings are outside this format.
                $definitions[$key] = array_intersect_key($definition, array_flip(['key','label','slug','enabled','classification','fields']));
            }
        }
        ksort($definitions);
        return self::valid_definitions($definitions) ? $definitions : self::error('内容字段定义不完整或格式无效。');
    }

    private static function types(array $definitions) {
        $types = ['page', 'post'];
        foreach ($definitions as $key => $unused) $types[] = Vela_Content::post_type($key);
        $types = array_values(array_unique($types)); sort($types); return $types;
    }

    private static function meta_keys($type, array $definitions) {
        $keys = self::FIXED_META;
        foreach ($definitions as $key => $definition) if (Vela_Content::post_type($key) === $type) {
            foreach ($definition['fields'] as $field) $keys[] = Vela_Content::META_PREFIX . $field['key'];
        }
        return $keys;
    }

    private static function post_columns() {
        return 'ID AS id, post_type AS type, post_status AS status, post_author AS author, post_parent AS parent, '
            . 'post_name AS slug, post_title AS title, post_content AS content, post_excerpt AS excerpt, '
            . 'post_date AS date, post_date_gmt AS date_gmt, post_modified AS modified, post_modified_gmt AS modified_gmt, '
            . 'menu_order, comment_status, ping_status, (post_password <> \'\') AS password_protected';
    }

    /** Two independent bounded scans catch observed changes; this is not a SQL transaction snapshot. */
    private static function snapshot() {
        global $wpdb;
        $definitions = self::definitions(); if (is_wp_error($definitions)) return $definitions;
        $types = self::types($definitions);
        $where = $wpdb->prepare('post_type IN (' . implode(',', array_fill(0, count($types), '%s')) . ") AND post_status <> 'auto-draft'", $types);
        $sizes = self::rows('SELECT ID AS id, OCTET_LENGTH(post_content) + OCTET_LENGTH(post_excerpt) + OCTET_LENGTH(post_title) + OCTET_LENGTH(post_name) AS bytes FROM ' . $wpdb->posts . ' WHERE ' . $where . ' ORDER BY ID LIMIT ' . (self::MAX_POSTS + 1));
        if (is_wp_error($sizes)) return $sizes;
        if (count($sizes) > self::MAX_POSTS) return self::error('内容超过 500 项，未生成截断备份；请另行安排数据库备份。');
        $bytes = 0;
        foreach ($sizes as $row) {
            $bytes += (int) ($row['bytes'] ?? self::MAX_BYTES + 1);
            if ($bytes > self::MAX_BYTES) return self::error('正文数据超过 16 MiB，未读取完整正文或生成截断备份。');
        }
        // LEFT also bounds a row that grows between the size query and the data query.
        $columns = str_replace(['post_content AS content','post_excerpt AS excerpt','post_title AS title'],
            ['LEFT(post_content, ' . (self::MAX_BYTES + 1) . ') AS content','LEFT(post_excerpt, ' . (self::MAX_BYTES + 1) . ') AS excerpt','LEFT(post_title, ' . (self::MAX_BYTES + 1) . ') AS title'], self::post_columns());
        $byte_gate = '(SELECT COALESCE(SUM(OCTET_LENGTH(post_content) + OCTET_LENGTH(post_excerpt) + OCTET_LENGTH(post_title) + OCTET_LENGTH(post_name)),0) FROM ' . $wpdb->posts . ' WHERE ' . $where . ') <= ' . self::MAX_BYTES;
        $rows = self::rows('SELECT ' . $columns . ' FROM ' . $wpdb->posts . ' WHERE ' . $where . ' AND ' . $byte_gate . ' ORDER BY ID LIMIT ' . (self::MAX_POSTS + 1));
        if (is_wp_error($rows)) return $rows;
        if (count($rows) !== count($sizes)) return self::error('读取期间内容集合变化，请暂停编辑后重试。');
        $posts = []; $ids = []; $allowed = []; $bytes = 0;
        foreach ($rows as $index => $row) {
            foreach (['id','author','parent','menu_order'] as $field) $row[$field] = (int) $row[$field];
            $row['password_protected'] = (bool) $row['password_protected'];
            if ($row['id'] !== (int) $sizes[$index]['id'] || !current_user_can('read_post', $row['id']) || !current_user_can('edit_post', $row['id'])) return self::error('内容集合变化或当前账号无权读取 / 编辑其中一项，已停止。');
            $encoded = self::json($row); if (!is_string($encoded)) return self::error('正文不是有效 UTF-8，已停止。');
            $bytes += strlen($encoded); if ($bytes > self::MAX_BYTES) return self::error('完整内容数据超过 16 MiB，已停止。');
            $posts[] = $row; $ids[] = $row['id']; $allowed[$row['id']] = self::meta_keys($row['type'], $definitions);
        }
        $metadata = [];
        if ($ids) {
            $keys = array_values(array_unique(array_merge(...array_values($allowed))));
            $meta_where = $wpdb->prepare('post_id IN (' . implode(',', array_fill(0, count($ids), '%d')) . ') AND meta_key IN (' . implode(',', array_fill(0, count($keys), '%s')) . ')', array_merge($ids, $keys));
            $sizes = self::rows('SELECT meta_id, OCTET_LENGTH(meta_value) AS bytes FROM ' . $wpdb->postmeta . ' WHERE ' . $meta_where . ' ORDER BY meta_id LIMIT ' . (self::MAX_META + 1));
            if (is_wp_error($sizes)) return $sizes;
            if (count($sizes) > self::MAX_META) return self::error('字段记录超过 25000 条，已停止，不会省略字段。');
            $remaining = self::MAX_BYTES - $bytes;
            foreach ($sizes as $row) { $bytes += (int) ($row['bytes'] ?? self::MAX_BYTES + 1); if ($bytes > self::MAX_BYTES) return self::error('正文与字段数据超过 16 MiB，已停止。'); }
            $byte_gate = '(SELECT COALESCE(SUM(OCTET_LENGTH(meta_value)),0) FROM ' . $wpdb->postmeta . ' WHERE ' . $meta_where . ') <= ' . $remaining;
            $rows = self::rows('SELECT meta_id, post_id, meta_key AS `key`, LEFT(meta_value, ' . (self::MAX_BYTES + 1) . ') AS value FROM ' . $wpdb->postmeta . ' WHERE ' . $meta_where . ' AND ' . $byte_gate . ' ORDER BY meta_id LIMIT ' . (self::MAX_META + 1));
            if (is_wp_error($rows)) return $rows;
            if (count($rows) !== count($sizes)) return self::error('读取期间字段集合变化，请暂停编辑后重试。');
            foreach ($rows as $index => $row) {
                $id = (int) $row['post_id'];
                if ((string) $row['meta_id'] !== (string) $sizes[$index]['meta_id'] || !isset($allowed[$id])) return self::error('读取期间字段引用变化，请重试。');
                if (!in_array($row['key'], $allowed[$id], true)) continue;
                $metadata[] = ['post_id' => $id, 'key' => $row['key'], 'value' => $row['value']];
            }
        }
        $payload = ['definitions' => $definitions, 'posts' => $posts, 'metadata' => $metadata];
        $encoded = self::json($payload);
        if (!is_string($encoded) || strlen($encoded) > self::MAX_BYTES) return self::error('完整内容数据超过 16 MiB 或无法编码为 UTF-8，已停止。');
        return $payload;
    }

    private static function stable_snapshot($source = null) {
        $first = self::snapshot(); if (is_wp_error($first)) return $first;
        $first_dependencies = $source === null ? null : Vela_Content_Dependencies::scan($source, $first);
        if (is_wp_error($first_dependencies)) return $first_dependencies;
        $fingerprint = hash('sha256', self::json([$first, $first_dependencies])); unset($first, $first_dependencies);
        $second = self::snapshot(); if (is_wp_error($second)) return $second;
        $dependencies = $source === null ? null : Vela_Content_Dependencies::scan($source, $second);
        if (is_wp_error($dependencies)) return $dependencies;
        if (!hash_equals($fingerprint, hash('sha256', self::json([$second, $dependencies])))) return self::error('两次读取之间正文、字段、SEO、定义或当前依赖发生变化；请暂停编辑后重新操作。');
        return $source === null ? $second : ['payload'=>$second, 'dependencies'=>$dependencies];
    }

    public static function capture() {
        if (!self::allowed()) return self::error('仅拥有原始 HTML 权限的站点管理员可导出内容备份。');
        $payload = self::stable_snapshot(); if (is_wp_error($payload)) return $payload;
        $archive = ['format' => self::FORMAT, 'schema' => self::SCHEMA, 'exported_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'vela_version' => VELA_VERSION, 'source' => hash('sha256', home_url('/')), 'payload' => $payload];
        $archive['checksum'] = self::digest($archive); $json = self::json($archive);
        $checked = self::decode($json); if (is_wp_error($checked)) return $checked;
        return ['json' => $json, 'bytes' => strlen($json), 'checksum' => $archive['checksum'], 'posts' => count($payload['posts']), 'metadata' => count($payload['metadata'])];
    }

    /** Metadata is opaque raw WordPress storage text. Never unserialize uploaded values. */
    public static function decode($json) {
        if (!is_string($json) || $json === '' || strlen($json) > self::MAX_BYTES) return self::error('内容备份须为不超过 16 MiB 的 JSON 文件。');
        if (!Vela_Backup_JSON::shape($json, self::MAX_JSON_TOKENS)) return self::error('JSON 结构过深、过多、重复键或格式无效。');
        $archive = json_decode($json, true, 16);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($archive)
            || !self::keys($archive, ['format','schema','exported_at','vela_version','source','payload','checksum'])
            || $archive['format'] !== self::FORMAT || $archive['schema'] !== self::SCHEMA
            || !is_string($archive['exported_at']) || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$/D', $archive['exported_at'])
            || !is_string($archive['vela_version']) || !preg_match('/^[0-9]{1,4}\.[0-9]{1,4}\.[0-9]{1,4}(?:-rc[1-9][0-9]*)?$/D', $archive['vela_version'])
            || !is_string($archive['source']) || !preg_match('/^[a-f0-9]{64}$/D', $archive['source'])
            || !is_string($archive['checksum']) || !preg_match('/^[a-f0-9]{64}$/D', $archive['checksum']) || !is_array($archive['payload'])) return self::error('内容备份格式或版本不支持。');
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $archive['exported_at'], new DateTimeZone('UTC'));
        if (!$date || $date->format('Y-m-d\TH:i:s\Z') !== $archive['exported_at'] || !hash_equals(self::digest($archive), $archive['checksum'])) return self::error('内容备份时间或 SHA256 完整性校验失败。');
        $payload = $archive['payload'];
        if (!self::keys($payload, ['definitions','posts','metadata']) || !self::valid_definitions($payload['definitions'])
            || !is_array($payload['posts']) || !self::listed($payload['posts']) || count($payload['posts']) > self::MAX_POSTS
            || !is_array($payload['metadata']) || !self::listed($payload['metadata']) || count($payload['metadata']) > self::MAX_META) return self::error('内容备份集合格式或容量无效。');
        $types = self::types($payload['definitions']); $posts = []; $last = 0;
        $post_keys = array_merge(self::POST_STRINGS, ['id','author','parent','menu_order','password_protected']);
        foreach ($payload['posts'] as $post) {
            if (!is_array($post) || !self::keys($post, $post_keys) || !is_int($post['id']) || $post['id'] <= $last
                || !is_int($post['author']) || $post['author'] < 0 || !is_int($post['parent']) || $post['parent'] < 0
                || $post['parent'] === $post['id'] || !is_int($post['menu_order']) || !is_bool($post['password_protected'])) return self::error('内容条目标识、父级或字段格式无效。');
            foreach (self::POST_STRINGS as $field) if (!is_string($post[$field])) return self::error('内容文本字段格式无效。');
            if (!in_array($post['type'], $types, true) || !preg_match('/^[a-z0-9_-]{1,20}$/D', $post['status']) || $post['status'] === 'auto-draft'
                || !in_array($post['comment_status'], ['open','closed'], true) || !in_array($post['ping_status'], ['open','closed'], true)) return self::error('内容类型、状态或评论设置无效。');
            foreach (['date','date_gmt','modified','modified_gmt'] as $field) if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D', $post[$field])) return self::error('内容日期格式无效。');
            $posts[$post['id']] = $post; $last = $post['id'];
        }
        foreach ($payload['metadata'] as $row) {
            if (!is_array($row) || !self::keys($row, ['post_id','key','value']) || !is_int($row['post_id']) || !isset($posts[$row['post_id']])
                || !is_string($row['key']) || !in_array($row['key'], self::meta_keys($posts[$row['post_id']]['type'], $payload['definitions']), true)
                || !is_string($row['value'])) return self::error('字段存在未知键、无效值或缺失内容引用。');
        }
        return $archive;
    }

    public static function preflight($json) {
        if (!self::allowed()) return self::error('仅拥有原始 HTML 权限的站点管理员可检查内容备份。');
        $archive = self::decode($json); if (is_wp_error($archive)) return $archive;
        $checked = self::stable_snapshot($archive['payload']); if (is_wp_error($checked)) return $checked;
        $target = $checked['payload']; $dependencies = $checked['dependencies'];
        $blockers = [];
        if (!hash_equals(hash('sha256', home_url('/')), $archive['source'])) $blockers[] = '来源站点不一致；本阶段没有跨站 ID 映射或导入。';
        if (version_compare($archive['vela_version'], VELA_VERSION, '>')) $blockers[] = '文件来自更高的 Vela 版本。';
        if ($archive['payload']['definitions'] !== $target['definitions']) $blockers[] = '内容类型或字段定义不同；需要先核对定义依赖。';
        $current = []; $meta = []; $old_meta = [];
        foreach ($target['posts'] as $post) $current[$post['id']] = $post;
        foreach ($target['metadata'] as $row) $meta[$row['post_id']][] = $row;
        foreach ($archive['payload']['metadata'] as $row) $old_meta[$row['post_id']][] = $row;
        $items = []; $missing = 0; $conflicts = 0; $parents = 0; $protected = 0;
        $archive_ids = array_column($archive['payload']['posts'], 'id');
        foreach ($archive['payload']['posts'] as $post) {
            $id = $post['id']; $present = $current[$id] ?? null;
            // Read a minimal row to distinguish a missing ID from an existing out-of-scope type.
            if (!$present) {
                global $wpdb;
                $outside = self::rows($wpdb->prepare('SELECT ID AS id, post_type AS type FROM ' . $wpdb->posts . ' WHERE ID = %d LIMIT 1', $id));
                if (is_wp_error($outside)) return $outside;
                if ($outside) { $conflicts++; $state = 'ID 被其他类型或自动草稿占用'; } else { $missing++; $state = '目标缺失'; }
            } elseif ($present['type'] !== $post['type']) { $conflicts++; $state = '内容类型冲突'; }
            else $state = $present === $post && ($meta[$id] ?? []) === ($old_meta[$id] ?? []) ? '相同' : '正文或字段不同';
            if ($post['parent'] && !in_array($post['parent'], $archive_ids, true)) $parents++;
            if ($post['password_protected']) $protected++;
            preg_match('/^.{0,120}/us', $post['title'], $title);
            $items[] = ['id' => $id, 'type' => $post['type'], 'title' => $title[0] ?? '', 'state' => $state];
        }
        if ($missing) $blockers[] = $missing . ' 项目标内容缺失；本阶段不会创建内容。';
        if ($conflicts) $blockers[] = $conflicts . ' 项 ID / 类型冲突。';
        if ($dependencies['blocked']) $blockers[] = '依赖检查发现 ' . $dependencies['blocked'] . ' 项阻碍，请核对下方清单；本阶段不会自动修复或恢复。';
        $warnings = ['本次仅检查格式与当前内容差异，没有导入、恢复、发布、缓存失效或排队任务。',
            '媒体仅保留原字段 / 缩略图中的引用 ID；没有媒体文件、附件映射或正文外链完整性验证。',
            '分类与关系、菜单、用户、访问密码、全局 SEO / 站点设置、代码版本、询盘和服务凭据不在范围内。',
            '两次读取一致不等于数据库事务快照；请暂停编辑后导出，并单独备份数据库与媒体。'];
        if ($parents) $warnings[] = $parents . ' 项父级位于文件范围之外，需要独立核对。';
        if ($protected) $warnings[] = $protected . ' 项内容有访问密码；仅记录保护标记，密码没有导出。';
        return ['exported_at' => $archive['exported_at'], 'version' => $archive['vela_version'], 'bytes' => strlen($json), 'checksum' => $archive['checksum'],
            'definitions' => count($archive['payload']['definitions']), 'metadata' => count($archive['payload']['metadata']), 'items' => $items, 'blockers' => $blockers, 'warnings' => $warnings, 'dependencies' => $dependencies];
    }
}
