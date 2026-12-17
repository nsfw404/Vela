<?php
if (!defined('ABSPATH')) exit;

/** Bounded, read-only dependency evidence for an already validated content archive. */
final class Vela_Content_Dependencies {
    const MAX_REFS = 2000;
    const MAX_LINKS = 2000;
    const MAX_MENUS = 500;
    const MAX_DEPTH = 32;
    const MAX_DETAILS = 100;

    private static function error($text) { return new WP_Error('content_dependencies', $text); }
    private static function rows($sql, $limit = self::MAX_REFS) {
        global $wpdb;
        $rows = $wpdb->get_results($sql, ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error !== '') return self::error('内容依赖数据库读取失败，预检查已停止。');
        if (count($rows) > $limit) return self::error('内容依赖超过本次检查上限，预检查已停止；不会省略依赖后报告通过。');
        return $rows;
    }
    private static function in_ids(array $ids) {
        global $wpdb;
        return $wpdb->prepare('(' . implode(',', array_fill(0, count($ids), '%d')) . ')', array_values($ids));
    }
    private static function issue(array &$report, array &$seen, $kind, $id, $level, $message) {
        $key = $kind . '|' . $id . '|' . $level . '|' . $message;
        if (isset($seen[$key])) return;
        $seen[$key] = true; $report[$level]++;
        if (count($report['details']) < self::MAX_DETAILS) $report['details'][] = ['kind'=>$kind,'id'=>$id,'level'=>$level,'message'=>$message];
    }
    private static function number($raw) {
        if (!is_string($raw) || !preg_match('/^[0-9]{1,19}$/D', $raw)) return false;
        $normalized = ltrim($raw, '0'); if ($normalized === '') return 0;
        $id = (int) $normalized; return $id > 0 && (string) $id === $normalized ? $id : false;
    }

    /** Parse only the primitive numeric-list grammar Vela stores for galleries. No unserialize. */
    private static function gallery($raw) {
        if ($raw === '') return [];
        if (!preg_match('/^a:([0-9]{1,3}):\{(.*)\}$/Ds', $raw, $parts) || (int) $parts[1] > 100) return false;
        $offset = 0; $ids = [];
        for ($index = 0; $index < (int) $parts[1]; $index++) {
            if (!preg_match('/\Gi:' . $index . ';(?:i:([0-9]{1,19});|s:([0-9]{1,2}):"([0-9]{1,19})";)/', $parts[2], $item, 0, $offset)) return false;
            $value = $item[1] !== '' ? $item[1] : ($item[3] ?? '');
            if (isset($item[3]) && (int) $item[2] !== strlen($item[3])) return false;
            $id = self::number($value); if ($id === false) return false;
            if ($id) $ids[] = $id;
            $offset += strlen($item[0]);
        }
        return $offset === strlen($parts[2]) ? $ids : false;
    }

    private static function add_media(array &$media, $owner, $id, $image) {
        if (!$id) return true;
        $key = $owner . ':' . $id;
        if (!isset($media[$key])) $media[$key] = ['owner'=>$owner,'id'=>$id,'image'=>$image];
        else $media[$key]['image'] = $media[$key]['image'] || $image;
        return count($media) <= self::MAX_REFS;
    }
    private static function url(array &$report, $raw) {
        $raw = trim(html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($raw === '') return true;
        if (++$report['counts']['urls'] > self::MAX_LINKS) return false;
        $category = 'other';
        if ($raw[0] === '#') $category = 'fragment';
        elseif (strpos($raw, '//') === 0 || preg_match('/^https?:\/\//i', $raw)) {
            $url = parse_url(strpos($raw, '//') === 0 ? 'https:' . $raw : $raw); $home = parse_url(home_url('/'));
            if (is_array($url) && !empty($url['host'])) $category = strtolower($url['host']) === strtolower($home['host'] ?? '') && ($url['port'] ?? null) === ($home['port'] ?? null) ? 'local' : 'external';
        } elseif (!preg_match('/^[a-z][a-z0-9+.-]*:/i', $raw) && strpos($raw, '{{') === false) $category = 'relative';
        $report['urls'][$category]++;
        return true;
    }

    private static function media_refs(array $source, array &$report, array &$issues) {
        $types = []; $fields = []; $media = [];
        foreach ($source['posts'] as $post) $types[$post['id']] = $post['type'];
        foreach ($source['definitions'] as $key=>$definition) foreach ($definition['fields'] as $field) {
            $fields[Vela_Content::post_type($key)][Vela_Content::META_PREFIX . $field['key']] = $field['type'];
        }
        foreach ($source['metadata'] as $row) {
            $type = $row['key'] === '_thumbnail_id' ? 'image' : ($fields[$types[$row['post_id']]][$row['key']] ?? '');
            if ($type === 'url' && !self::url($report, $row['value'])) return self::error('URL 候选超过 2000 项，依赖预检查已停止。');
            if (!in_array($type, ['image','file','gallery'], true)) continue;
            $ids = $type === 'gallery' ? self::gallery($row['value']) : ($row['value'] === '' ? [] : [self::number($row['value'])]);
            if ($ids === false || in_array(false, $ids, true)) { self::issue($report, $issues, '附件', $row['post_id'], 'blocked', '字段 ' . $row['key'] . ' 的媒体引用格式无法核对。'); continue; }
            foreach ($ids as $id) if (!self::add_media($media, $row['post_id'], $id, $type !== 'file')) return self::error('媒体引用超过 2000 项，依赖预检查已停止。');
        }
        foreach ($source['posts'] as $post) {
            foreach (['content','excerpt'] as $field) {
                $offset = 0; $text = $post[$field];
                while (preg_match('/<img\b[^>]{0,8192}>/is', $text, $tag, PREG_OFFSET_CAPTURE, $offset)) {
                    $offset = $tag[0][1] + strlen($tag[0][0]);
                    if (preg_match('/\bclass\s*=\s*([\'"])(.*?)\1/is', $tag[0][0], $class)
                        && preg_match_all('/\bwp-image-([0-9]{1,19})\b/', $class[2], $found)) {
                        foreach ($found[1] as $value) { $id = self::number($value); if ($id && !self::add_media($media, $post['id'], $id, true)) return self::error('媒体引用超过 2000 项，依赖预检查已停止。'); }
                    }
                }
                if (preg_last_error() !== PREG_NO_ERROR) return self::error('正文媒体标记超过本次解析预算，依赖预检查已停止。');
                $offset = 0;
                while (preg_match('/\b(?:href|src|poster)\s*=\s*([\'"])(.*?)\1/is', $text, $match, PREG_OFFSET_CAPTURE, $offset)) {
                    $offset = $match[0][1] + strlen($match[0][0]);
                    if (!self::url($report, $match[2][0])) return self::error('URL 候选超过 2000 项，依赖预检查已停止。');
                }
                if (preg_last_error() !== PREG_NO_ERROR) return self::error('正文 URL 候选超过本次解析预算，依赖预检查已停止。');
            }
        }
        return $media;
    }

    /** @internal Inputs have already passed the content archive validator. */
    public static function scan(array $source, array $target) {
        if (!Vela_Content_Backup::allowed()) return self::error('仅站点管理员可核对内容依赖。');
        global $wpdb;
        $report = ['counts'=>['authors'=>0,'parent_links'=>0,'attachments'=>0,'taxonomy_links'=>0,'menu_items'=>0,'urls'=>0],
            'urls'=>['local'=>0,'external'=>0,'relative'=>0,'fragment'=>0,'other'=>0], 'blocked'=>0,'warning'=>0,'details'=>[]];
        $issues = []; $evidence = []; $posts = []; $current = []; $authors = [];
        foreach ($source['posts'] as $post) { $posts[$post['id']] = $post; $authors[$post['author']] = $post['author']; if ($post['parent']) $report['counts']['parent_links']++; }
        foreach ($target['posts'] as $post) $current[$post['id']] = $post;
        $report['counts']['authors'] = count($authors);
        if ($authors) {
            $rows = self::rows('SELECT ID AS id FROM ' . $wpdb->users . ' WHERE ID IN ' . self::in_ids($authors) . ' ORDER BY ID LIMIT ' . (self::MAX_REFS + 1));
            if (is_wp_error($rows)) return $rows;
            $evidence['users'] = $rows; $existing = array_map('intval', array_column($rows, 'id'));
            foreach ($authors as $id) if (!$id || !in_array($id, $existing, true)) self::issue($report, $issues, '作者', $id, 'blocked', '备份引用的作者不存在，需要明确的账号映射；不会创建账号。');
        }

        // Traverse the proposed parent graph: archived nodes plus minimal external target rows.
        $graph = $posts; $pending = [];
        foreach ($posts as $post) if ($post['parent'] && !isset($graph[$post['parent']])) $pending[$post['parent']] = $post['parent'];
        $visited = [];
        for ($depth = 0; $pending; $depth++) {
            if ($depth >= self::MAX_DEPTH || count($visited) + count($pending) > self::MAX_REFS) return self::error('外部父级链超过 32 层或 2000 项，依赖预检查已停止。');
            $rows = self::rows('SELECT ID AS id, post_type AS type, post_parent AS parent, post_status AS status FROM ' . $wpdb->posts . ' WHERE ID IN ' . self::in_ids($pending) . ' ORDER BY ID LIMIT ' . (self::MAX_REFS + 1));
            if (is_wp_error($rows)) return $rows;
            $evidence['parents'][] = $rows;
            foreach ($pending as $id) $visited[$id] = true;
            $pending = [];
            foreach ($rows as $row) {
                $id = (int) $row['id']; $row['parent'] = (int) $row['parent']; $graph[$id] = $row;
                if ($row['parent'] && !isset($graph[$row['parent']]) && !isset($visited[$row['parent']])) $pending[$row['parent']] = $row['parent'];
            }
            foreach ($pending as $id) if (isset($graph[$id]) || isset($visited[$id])) unset($pending[$id]);
        }
        foreach ($posts as $post) {
            $cursor = $post['parent']; $seen = [$post['id']=>true]; $depth = 0;
            while ($cursor) {
                if (isset($seen[$cursor])) { self::issue($report, $issues, '父级', $post['id'], 'blocked', '备份与当前目标组合后的父级链存在循环。'); break; }
                if (++$depth > self::MAX_DEPTH) { self::issue($report, $issues, '父级', $post['id'], 'blocked', '父级链超过 32 层，不能确认依赖。'); break; }
                $seen[$cursor] = true; $parent = $graph[$cursor] ?? null;
                if (!$parent) { self::issue($report, $issues, '父级', $post['id'], 'blocked', '父级 ID ' . $cursor . ' 在备份和当前目标中均不存在。'); break; }
                if ($parent['type'] !== $post['type'] || in_array($parent['status'], ['trash','auto-draft'], true)) { self::issue($report, $issues, '父级', $post['id'], 'blocked', '父级 ID ' . $cursor . ' 类型不一致或已进入回收站 / 自动草稿。'); break; }
                if (!current_user_can('read_post', $cursor)) { self::issue($report, $issues, '父级', $post['id'], 'blocked', '当前账号无权读取父级 ID ' . $cursor . '。'); break; }
                $cursor = $parent['parent'];
            }
        }

        $media = self::media_refs($source, $report, $issues); if (is_wp_error($media)) return $media;
        $report['counts']['attachments'] = count($media);
        if ($media) {
            $ids = array_unique(array_column($media, 'id'));
            $rows = self::rows('SELECT ID AS id, post_type AS type, post_status AS status, post_mime_type AS mime FROM ' . $wpdb->posts . ' WHERE ID IN ' . self::in_ids($ids) . ' ORDER BY ID LIMIT ' . (self::MAX_REFS + 1));
            if (is_wp_error($rows)) return $rows;
            $evidence['media'] = $rows; $attachments = [];
            foreach ($rows as $row) $attachments[(int) $row['id']] = $row;
            foreach ($media as $ref) {
                $attachment = $attachments[$ref['id']] ?? null;
                if (!$attachment || $attachment['type'] !== 'attachment' || in_array($attachment['status'], ['trash','auto-draft'], true)) self::issue($report, $issues, '附件', $ref['owner'], 'blocked', '附件 ID ' . $ref['id'] . ' 缺失、类型不符或不可用。');
                elseif (!current_user_can('read_post', $ref['id'])) self::issue($report, $issues, '附件', $ref['owner'], 'blocked', '当前账号无权读取附件 ID ' . $ref['id'] . '。');
                elseif ($ref['image'] && stripos($attachment['mime'], 'image/') !== 0) self::issue($report, $issues, '附件', $ref['owner'], 'blocked', '图片引用 ID ' . $ref['id'] . ' 的附件 MIME 不是图片。');
            }
        }

        if ($posts) {
            $source_ids = array_keys($posts);
            $menu_values = $wpdb->prepare('(' . implode(',', array_fill(0, count($source_ids), '%s')) . ')', array_map('strval', $source_ids));
            $menus = self::rows('SELECT p.ID AS id, LEFT(m.meta_value, 32) AS object_id, LEFT(o.meta_value, 64) AS object_type, LEFT(k.meta_value, 32) AS item_type FROM ' . $wpdb->posts . ' p INNER JOIN ' . $wpdb->postmeta . " m ON m.post_id=p.ID AND m.meta_key='_menu_item_object_id' LEFT JOIN " . $wpdb->postmeta . " o ON o.post_id=p.ID AND o.meta_key='_menu_item_object' LEFT JOIN " . $wpdb->postmeta . " k ON k.post_id=p.ID AND k.meta_key='_menu_item_type' WHERE p.post_type='nav_menu_item' AND p.post_status <> 'trash' AND m.meta_value IN " . $menu_values . ' ORDER BY p.ID, m.meta_id, o.meta_id, k.meta_id LIMIT ' . (self::MAX_MENUS + 1), self::MAX_MENUS);
            if (is_wp_error($menus)) return $menus;
            $evidence['menus'] = $menus; $menu_ids = [];
            foreach ($menus as $menu) {
                // Taxonomy/custom menu targets are outside this content-reference check.
                if (in_array($menu['item_type'], ['taxonomy','custom'], true)) continue;
                $id = (int) $menu['id']; $object = self::number($menu['object_id']);
                if (isset($menu_ids[$id])) self::issue($report, $issues, '菜单', $id, 'blocked', '当前菜单项存在重复的目标资料，需要先人工核对。');
                $menu_ids[$id] = $id;
                if (!$object || !isset($posts[$object], $current[$object]) || $menu['object_type'] !== $posts[$object]['type']) self::issue($report, $issues, '菜单', $id, 'blocked', '当前菜单项的目标内容缺失或类型不一致。');
                if ($menu['item_type'] !== 'post_type') self::issue($report, $issues, '菜单', $id, 'blocked', '当前菜单项缺少有效的目标类型资料。');
            }
            $report['counts']['menu_items'] = count($menu_ids);
            $relationship_ids = array_values(array_unique(array_merge($source_ids, array_values($menu_ids))));
            $relations = self::rows('SELECT r.object_id, r.term_taxonomy_id, t.term_id, t.taxonomy, t.parent, x.term_id AS existing_term, px.term_id AS existing_parent FROM ' . $wpdb->term_relationships . ' r LEFT JOIN ' . $wpdb->term_taxonomy . ' t ON t.term_taxonomy_id=r.term_taxonomy_id LEFT JOIN ' . $wpdb->terms . ' x ON x.term_id=t.term_id LEFT JOIN ' . $wpdb->term_taxonomy . ' p ON p.term_id=t.parent AND p.taxonomy=t.taxonomy LEFT JOIN ' . $wpdb->terms . ' px ON px.term_id=p.term_id WHERE r.object_id IN ' . self::in_ids($relationship_ids) . ' ORDER BY r.object_id, r.term_taxonomy_id LIMIT ' . (self::MAX_REFS + 1));
            if (is_wp_error($relations)) return $relations;
            $evidence['relations'] = $relations; $assigned_menus = [];
            foreach ($relations as $row) {
                $id = (int) $row['object_id']; $is_menu = isset($menu_ids[$id]);
                if (!$is_menu) $report['counts']['taxonomy_links']++;
                if (!$row['term_id'] || !$row['existing_term'] || ((int) $row['parent'] > 0 && (!$row['existing_parent'] || (int) $row['parent'] === (int) $row['term_id']))) self::issue($report, $issues, $is_menu ? '菜单' : '分类', $id, 'blocked', '当前分类 / 菜单关联缺失分类项、父级或存在自引用，关系 ID ' . (int) $row['term_taxonomy_id'] . '。');
                elseif ($is_menu && $row['taxonomy'] === 'nav_menu') $assigned_menus[$id] = true;
            }
            foreach ($menu_ids as $id) if (!isset($assigned_menus[$id])) self::issue($report, $issues, '菜单', $id, 'warning', '引用内容的当前菜单项未关联有效的传统导航菜单。');
        }
        $report['total_details'] = count($issues);
        $encoded = json_encode($evidence);
        if (!is_string($encoded)) return self::error('当前依赖资料无法编码为有效 UTF-8，预检查已停止。');
        $report['fingerprint'] = hash('sha256', $encoded);
        $report['notes'] = ['作者只检查当前账号 ID 是否存在，不导出账号资料，也不证明同 ID 的账号身份一致。',
            '父级与附件依据文件引用核对当前数据库；图片只检查附件 MIME，不读取磁盘文件或验证外部存储。',
            '分类与菜单仅检查当前目标的内容关联和传统导航菜单，不代表文件包含导出时的关系，不覆盖区块导航、主题位置、taxonomy / custom 菜单目标或全部分类层级。',
            '媒体识别当前图片 / 文件 / 图库字段、缩略图与 img 带引号 class 中的 wp-image-ID 标记；SEO 序列化值、区块数据、短代码、CSS / JS 及任意 HTML 引用仍需人工核对。',
            'URL 只统计正文 / 摘要中带引号的 href / src / poster 属性候选和 URL 字段，不请求网址、不检查 404、不展开参数，也不回显地址。'];
        return $report;
    }
}
