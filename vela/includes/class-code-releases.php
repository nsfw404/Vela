<?php
if (!defined('ABSPATH')) exit;

/** Immutable code snapshots and one atomic draft/live pointer per resource. */
final class Vela_Code_Releases {
    const PREFIX = 'vela_code_';
    const HISTORY_LIMIT = 10;
    private static $preview_resource = '';
    private static $write_lock = '';

    /** Connection-scoped mutex; a crashed PHP request cannot leave a stale lock. */
    public static function with_write_lock(callable $operation) {
        global $wpdb;
        if (self::$write_lock !== '') return $operation();
        $name = 'vela_code_' . substr(hash('sha256', (defined('DB_NAME') ? DB_NAME : '') . '|' . $wpdb->options), 0, 48);
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $name)) !== '1') {
            return self::error('release_busy', '代码正在其他窗口保存或发布，请稍后重试。数据库须支持 GET_LOCK。');
        }
        self::$write_lock = $name;
        try { return $operation(); }
        finally {
            self::$write_lock = '';
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
        }
    }

    public static function write_lock_held() {
        global $wpdb;
        return self::$write_lock !== '' && (string) $wpdb->get_var($wpdb->prepare(
            'SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', self::$write_lock
        )) === '1';
    }

    /** Fence the SQL write itself against a dropped/reconnected database session. */
    public static function compare_option($key, $expected, $next, $insert = false) {
        global $wpdb;
        if (!self::write_lock_held()) return false;
        if ($insert) {
            $query = $wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) SELECT %s, %s, 'no' WHERE IS_USED_LOCK(%s) = CONNECTION_ID()",
                $key, maybe_serialize($next), self::$write_lock);
        } else {
            $query = $wpdb->prepare("UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND BINARY option_value = %s AND IS_USED_LOCK(%s) = CONNECTION_ID()",
                maybe_serialize($next), $key, maybe_serialize($expected), self::$write_lock);
        }
        $ok = $wpdb->query($query) === 1;
        wp_cache_delete($key, 'options');
        wp_cache_delete('notoptions', 'options');
        return $ok;
    }

    /** Delete one private option only if this request still owns the SQL mutex. */
    public static function delete_option_locked($key, $expected) {
        global $wpdb;
        if (!self::write_lock_held()) return false;
        $query = $wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND BINARY option_value = %s AND IS_USED_LOCK(%s) = CONNECTION_ID()",
            $key, maybe_serialize($expected), self::$write_lock);
        $ok = $wpdb->query($query) === 1;
        wp_cache_delete($key, 'options');
        wp_cache_delete('notoptions', 'options');
        return $ok;
    }

    public function __construct() {
        if (isset($_GET['vela_preview']) && !defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
        add_action('template_redirect', [$this, 'preview'], -100);
        add_filter('redirect_canonical', [$this, 'preview_canonical']);
        add_filter('wp_robots', [$this, 'preview_robots']);
        add_action('admin_post_vela_code_restore', [$this, 'restore_action']);
    }

    public static function resource_valid($resource) {
        return is_string($resource) && preg_match('/^(site|page_[1-9][0-9]*|content_[a-z][a-z0-9_]{0,14})$/D', $resource);
    }

    public static function allowed($resource, $publish = false) {
        if (!self::resource_valid($resource) || !current_user_can('unfiltered_html')) return false;
        if (strpos($resource, 'page_') === 0) {
            $id = (int) substr($resource, 5);
            return get_post_type($id) === 'page' && current_user_can('edit_post', $id)
                && (!$publish || current_user_can('publish_pages'));
        }
        if (!current_user_can('manage_options')) return false;
        return $resource === 'site' || isset(Vela_Content::definitions()[substr($resource, 8)]);
    }

    public static function fallback($resource) {
        if ($resource === 'site') return wp_parse_args((array) get_option(Vela_Site_Templates::OPTION, []), Vela_Site_Templates::defaults());
        if (strpos($resource, 'page_') === 0) return ['html'=>(string) get_post_meta((int) substr($resource, 5), Vela_Page_HTML::META_KEY, true), 'css'=>'', 'js'=>''];
        $definition = Vela_Content::definitions()[substr($resource, 8)] ?? [];
        return array_intersect_key($definition, array_flip(['single_template','archive_template','card_template']));
    }

    public static function state($resource, array $fallback) {
        $state = get_option(self::PREFIX . $resource, false);
        if (is_array($state)) return $state;
        return ['revision'=>'legacy_' . hash('sha256', wp_json_encode($fallback)), 'draft'=>'', 'live'=>'', 'history'=>[]];
    }

    public static function snapshot($ref) {
        if (!is_string($ref) || !preg_match('/^[a-f0-9]{32}$/D', $ref)) return false;
        return get_option(self::PREFIX . 'snapshot_' . $ref, false);
    }

    public static function data($resource, array $fallback, $draft = false) {
        $state = self::state($resource, $fallback);
        $using_draft = $draft || self::$preview_resource === $resource;
        $ref = $state[$using_draft ? 'draft' : 'live'];
        if (!$using_draft && class_exists('Vela_Site_Releases')) {
            $ref = Vela_Site_Releases::render_ref($resource, $ref);
        }
        $data = $fallback;
        if ($ref !== '') {
            $snapshot = self::snapshot($ref);
            // Missing snapshots must never fall back to an unpublished draft.
            if (!is_array($snapshot) || !isset($snapshot['data']) || !is_array($snapshot['data'])) {
                wp_die('Vela 代码版本读取失败，请联系管理员恢复版本记录。', '', ['response'=>500]);
            }
            $data = $snapshot['data'];
        }
        if (!$using_draft && class_exists('Vela_Page_Cache')) Vela_Page_Cache::track_code($resource, $data);
        return $data;
    }

    /** Hash live bytes, not the draft revision or snapshot ID (first draft freezes legacy live). */
    public static function live_fingerprint($resource, $fresh = false, $release_refs = null) {
        if (!self::resource_valid($resource)) return false;
        if ($fresh) {
            wp_cache_delete(self::PREFIX . $resource, 'options');
            wp_cache_delete('notoptions', 'options');
        }
        $state = get_option(self::PREFIX . $resource, false);
        if (!is_array($state)) $state = ['live'=>''];
        if (!is_string($state['live'] ?? null)) return false;
        if (class_exists('Vela_Site_Releases')) {
            $refs = is_array($release_refs) ? $release_refs : Vela_Site_Releases::live_refs($fresh);
            $state['live'] = $refs[$resource] ?? $state['live'];
        }
        $data = null;
        if ($state['live'] !== '') {
            if ($fresh) wp_cache_delete(self::PREFIX . 'snapshot_' . $state['live'], 'options');
            $snapshot = self::snapshot($state['live']);
            if (!is_array($snapshot) || !is_array($snapshot['data'] ?? null)) return false;
            $data = $snapshot['data'];
        }
        if ($data === null) $data = self::fallback($resource);
        $json = wp_json_encode($data);
        return is_string($json) ? hash('sha256', $json) : false;
    }

    /** Two bounded code reads after resolving the current Site Release manifest. */
    public static function live_fingerprints(array $resources) {
        global $wpdb;
        foreach ($resources as $resource) if (!self::resource_valid($resource)) return false;
        $resources = array_values(array_unique($resources));
        if (!$resources || count($resources) > 32) return false;
        $release_refs = class_exists('Vela_Site_Releases') ? Vela_Site_Releases::live_refs(true) : [];
        $names = array_map(function ($resource) { return self::PREFIX . $resource; }, $resources);
        // Runtime option providers must retain get_option() semantics.
        foreach ($names as $name) if (self::option_filtered($name)) return self::individual_fingerprints($resources, $release_refs);
        $states = self::read_options($names);
        if ($states === false) return false;
        $snapshots = []; $legacy = [];
        foreach ($resources as $resource) {
            $name = self::PREFIX . $resource;
            if (isset($release_refs[$resource])) {
                $snapshots[$resource] = self::PREFIX . 'snapshot_' . $release_refs[$resource];
                continue;
            }
            if (!array_key_exists($name, $states)) { $legacy[] = $resource; continue; }
            $state = $states[$name];
            if (!is_array($state) || !is_string($state['live'] ?? null)) return false;
            if ($state['live'] === '') { $legacy[] = $resource; continue; }
            if (!preg_match('/^[a-f0-9]{32}$/D', $state['live'])) return false;
            $snapshots[$resource] = self::PREFIX . 'snapshot_' . $state['live'];
        }
        foreach ($snapshots as $name) if (self::option_filtered($name)) return self::individual_fingerprints($resources, $release_refs);
        $values = $snapshots ? self::read_options(array_values(array_unique($snapshots))) : [];
        if ($values === false) return false;
        $result = [];
        foreach ($snapshots as $resource=>$name) {
            if (!is_array($values[$name] ?? null) || !is_array($values[$name]['data'] ?? null)) return false;
            $json = wp_json_encode($values[$name]['data']);
            if (!is_string($json)) return false;
            $result[$resource] = hash('sha256', $json);
        }
        // Legacy resources have no immutable snapshot; use the existing option/meta APIs.
        foreach ($legacy as $resource) {
            $result[$resource] = self::live_fingerprint($resource, true, $release_refs);
            if (!is_string($result[$resource])) return false;
        }
        return $result;
    }

    private static function option_filtered($name) {
        return has_filter('pre_option') !== false || has_filter('pre_option_' . $name) !== false
            || has_filter('option_' . $name) !== false || has_filter('default_option_' . $name) !== false;
    }

    private static function individual_fingerprints(array $resources, array $release_refs = []) {
        $result = [];
        foreach ($resources as $resource) {
            $result[$resource] = self::live_fingerprint($resource, true, $release_refs);
            if (!is_string($result[$resource])) return false;
        }
        return $result;
    }

    private static function read_options(array $names) {
        global $wpdb;
        $sql = 'SELECT option_name, option_value FROM ' . $wpdb->options . ' WHERE option_name IN (' . implode(',', array_fill(0, count($names), '%s')) . ')';
        $rows = $wpdb->get_results($wpdb->prepare($sql, $names), ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error !== '') return false;
        $values = [];
        foreach ($rows as $row) $values[$row['option_name']] = maybe_unserialize($row['option_value']);
        return $values;
    }

    private static function error($code, $message) { return new WP_Error($code, $message); }

    private static function create_snapshot(array $data) {
        $ref = str_replace('-', '', wp_generate_uuid4());
        $snapshot = ['data'=>$data, 'saved_at'=>current_time('mysql'), 'user_id'=>get_current_user_id()];
        if (!add_option(self::PREFIX . 'snapshot_' . $ref, $snapshot, '', false)
            || self::snapshot($ref) !== $snapshot) {
            delete_option(self::PREFIX . 'snapshot_' . $ref);
            return self::error('write_failed', '版本写入失败，正式版本未改变，请重试。');
        }
        return $ref;
    }

    /** Compare the serialized pointer in SQL so concurrent requests cannot both win. */
    private static function swap($resource, array $old, array $next) {
        if (!self::write_lock_held()) return self::error('release_lock_lost', '数据库连接锁已丢失，版本指针未切换，请重新加载后重试。');
        $key = self::PREFIX . $resource;
        $next['revision'] = str_replace('-', '', wp_generate_uuid4());
        $ok = self::compare_option($key, $old, $next, strpos($old['revision'], 'legacy_') === 0);
        if (!$ok) return self::error('conflict', '版本已在其他窗口更新，或数据库写入失败。请保留当前修改，重新加载后再试。');
        if (get_option($key, false) !== $next) return self::error('write_verify_failed', '版本指针读取校验失败，请重新加载确认当前状态。');
        self::prune($old, $next);
        return $next;
    }

    private static function prune(array $old, array $next) {
        $old_refs = array_unique(array_merge([$old['draft'], $old['live']], $old['history']));
        $keep = array_merge([$next['draft'], $next['live']], $next['history']);
        foreach (array_diff($old_refs, $keep) as $ref) {
            if ($ref === '' || (class_exists('Vela_Site_Releases') && Vela_Site_Releases::snapshot_in_use($ref))) continue;
            delete_option(self::PREFIX . 'snapshot_' . $ref);
        }
    }

    private static function check_revision($resource, array $fallback, $revision) {
        $state = self::state($resource, $fallback);
        if (!is_string($revision) || !hash_equals($state['revision'], $revision))
            return self::error('conflict', '版本已在其他窗口更新，请保留当前修改并重新加载。');
        return $state;
    }

    public static function save_draft($resource, array $fallback, array $data, $revision) {
        return self::with_write_lock(function () use ($resource, $fallback, $data, $revision) {
            return self::save_draft_locked($resource, $fallback, $data, $revision);
        });
    }

    private static function save_draft_locked($resource, array $fallback, array $data, $revision) {
        wp_cache_delete(self::PREFIX . $resource, 'options');
        wp_cache_delete('notoptions', 'options');
        $old = self::check_revision($resource, $fallback, $revision);
        if (is_wp_error($old)) return $old;
        if (self::data($resource, $fallback, true) === $data) return $old;
        $ref = self::create_snapshot($data);
        if (is_wp_error($ref)) return $ref;
        $next = $old; $next['draft'] = $ref;
        if ($old['live'] === '') {
            $live = self::create_snapshot($fallback);
            if (is_wp_error($live)) { delete_option(self::PREFIX . 'snapshot_' . $ref); return $live; }
            $next['live'] = $live;
        }
        $result = self::swap($resource, $old, $next);
        if (is_wp_error($result) && $result->get_error_code() !== 'write_verify_failed') {
            delete_option(self::PREFIX . 'snapshot_' . $ref);
            if ($old['live'] === '') delete_option(self::PREFIX . 'snapshot_' . $next['live']);
        }
        return $result;
    }

    public static function publish($resource, array $fallback, $revision) {
        return self::with_write_lock(function () use ($resource, $fallback, $revision) {
            return self::publish_locked($resource, $fallback, $revision);
        });
    }

    private static function publish_locked($resource, array $fallback, $revision) {
        wp_cache_delete(self::PREFIX . $resource, 'options');
        wp_cache_delete('notoptions', 'options');
        if (class_exists('Vela_Site_Releases') && array_key_exists($resource, Vela_Site_Releases::live_refs(true))) {
            return self::error('group_release_required', '此资源由当前 Site Release 管理，请在「联合发布」中预览并发布该资源。');
        }
        $old = self::check_revision($resource, $fallback, $revision);
        if (is_wp_error($old)) return $old;
        if ($old['draft'] === '' || $old['draft'] === $old['live']) return $old;
        if (!self::snapshot($old['draft'])) return self::error('missing_snapshot', '草稿版本缺失，发布已停止。');
        $next = $old; $next['live'] = $old['draft'];
        $next['history'] = array_slice(array_values(array_unique(array_merge([$old['live']], $old['history']))), 0, self::HISTORY_LIMIT);
        $result = self::swap($resource, $old, $next);
        if (!is_wp_error($result)) {
            if (strpos($resource, 'page_') === 0) clean_post_cache((int) substr($resource, 5));
            do_action('vela_code_published', $resource, $result['revision']);
        }
        return $result;
    }

    public static function restore($resource, array $fallback, $revision, $ref) {
        return self::with_write_lock(function () use ($resource, $fallback, $revision, $ref) {
            return self::restore_locked($resource, $fallback, $revision, $ref);
        });
    }

    private static function restore_locked($resource, array $fallback, $revision, $ref) {
        wp_cache_delete(self::PREFIX . $resource, 'options');
        wp_cache_delete('notoptions', 'options');
        $old = self::check_revision($resource, $fallback, $revision);
        if (is_wp_error($old)) return $old;
        $release_refs = class_exists('Vela_Site_Releases') ? Vela_Site_Releases::live_refs(true) : [];
        $effective_live = $release_refs[$resource] ?? $old['live'];
        if (!in_array($ref, array_merge([$effective_live, $old['live']], $old['history']), true) || !self::snapshot($ref))
            return self::error('missing_snapshot', '所选正式版本不存在，恢复已停止。');
        $next = $old; $next['draft'] = $ref;
        return self::swap($resource, $old, $next);
    }

    public static function preview_url($resource, array $fallback, $url) {
        $state = self::state($resource, $fallback);
        return add_query_arg(['vela_preview'=>$resource, 'vela_revision'=>$state['revision'],
            'vela_preview_nonce'=>wp_create_nonce('vela_preview_' . $resource . '_' . $state['revision'])], $url);
    }

    public function preview() {
        self::$preview_resource = '';
        if (!isset($_GET['vela_preview'])) return;
        nocache_headers();
        $resource = is_string($_GET['vela_preview']) ? wp_unslash($_GET['vela_preview']) : '';
        $revision = isset($_GET['vela_revision']) && is_string($_GET['vela_revision']) ? wp_unslash($_GET['vela_revision']) : '';
        $nonce = isset($_GET['vela_preview_nonce']) && is_string($_GET['vela_preview_nonce']) ? wp_unslash($_GET['vela_preview_nonce']) : '';
        if (!self::allowed($resource) || !wp_verify_nonce($nonce, 'vela_preview_' . $resource . '_' . $revision))
            wp_die('此预览仅供有权限的登录用户查看，链接可能已过期。', '', ['response'=>403]);
        $state = self::check_revision($resource, self::fallback($resource), $revision);
        if (is_wp_error($state)) wp_die('草稿已更新，请从编辑界面重新打开预览。', '', ['response'=>409]);
        self::$preview_resource = $resource;
        if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
        nocache_headers();
        header('X-Robots-Tag: noindex, nofollow', true);
        header('Referrer-Policy: same-origin', true);
    }

    public function preview_canonical($redirect) { return self::$preview_resource !== '' ? false : $redirect; }
    public function preview_robots($robots) {
        if (self::$preview_resource !== '') { $robots['noindex'] = true; $robots['nofollow'] = true; unset($robots['index'], $robots['follow']); }
        return $robots;
    }

    public static function safe_preview_target($url, $default) {
        if (!is_string($url) || $url === '') return $default;
        $parts = wp_parse_url($url); $base = wp_parse_url(home_url('/'));
        if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['http','https'], true)
            || ($parts['scheme'] ?? '') !== ($base['scheme'] ?? '')
            || strtolower($parts['host'] ?? '') !== strtolower($base['host'] ?? '')
            || ($parts['port'] ?? null) !== ($base['port'] ?? null) || isset($parts['user']) || isset($parts['pass'])) return $default;
        return remove_query_arg(['vela_preview','vela_revision','vela_preview_nonce','vela_release_preview','vela_release_nonce','vela_release_view'], $url);
    }

    public static function version_label($ref, $live = '') {
        $snapshot = self::snapshot($ref); if (!$snapshot) return '';
        $user = get_userdata($snapshot['user_id']);
        return ($ref === $live ? '当前正式版 · ' : '') . $snapshot['saved_at'] . ' · '
            . ($user ? $user->display_name : '用户 ' . $snapshot['user_id']) . ' · ' . substr($ref, 0, 8);
    }

    /** Both admin views use the effective group pointer and compare content, not IDs. */
    public static function release_status($resource, array $fallback, $list = false) {
        $state = self::state($resource, $fallback);
        $group = class_exists('Vela_Site_Releases') ? Vela_Site_Releases::active_record() : false;
        $managed = $group && isset($group['refs'][$resource]);
        $live = $managed ? $group['refs'][$resource] : $state['live'];
        // Avoid holding every page's full HTML/CSS/JS in the options cache on edit.php.
        $names = [];
        foreach (array_unique([$live, $state['draft']]) as $ref) {
            if ($ref !== '') $names[$ref] = self::PREFIX . 'snapshot_' . $ref;
        }
        if ($list && $names && !array_filter($names, [self::class, 'option_filtered'])) {
            $rows = self::read_options(array_values($names));
            $live_snapshot = $rows[$names[$live] ?? ''] ?? false;
            $draft_snapshot = $rows[$names[$state['draft']] ?? ''] ?? false;
        } else {
            $live_snapshot = $live !== '' ? self::snapshot($live) : false;
            $draft_snapshot = $state['draft'] !== '' ? self::snapshot($state['draft']) : false;
        }
        $invalid = ($live !== '' && !is_array($live_snapshot['data'] ?? null))
            || ($state['draft'] !== '' && !is_array($draft_snapshot['data'] ?? null));
        $changed = !$invalid && ($draft_snapshot['data'] ?? $fallback) !== ($live_snapshot['data'] ?? $fallback);
        return compact('state', 'group', 'managed', 'live', 'live_snapshot', 'draft_snapshot', 'invalid', 'changed');
    }

    public static function status_html($resource, array $fallback) {
        $status = self::release_status($resource, $fallback);
        ['state'=>$state, 'group'=>$group, 'managed'=>$managed, 'live'=>$live, 'live_snapshot'=>$live_snapshot,
            'draft_snapshot'=>$draft_snapshot, 'invalid'=>$invalid, 'changed'=>$changed] = $status;
        $summary = $invalid ? '版本记录缺失，无法判断草稿差异，请先检查版本记录'
            : ($changed ? '有已保存的待发布草稿' : ($state['draft'] === '' ? '无独立代码草稿' : '已保存草稿与正式版一致'));
        $html = '<section class="vela-code-status" aria-label="代码发布状态" data-resource="' . esc_attr($resource) . '">';
        $html .= '<h3>代码发布状态</h3><p><strong>' . esc_html($summary) . '</strong></p><dl>';
        $html .= '<div><dt>代码正式版</dt><dd>' . self::snapshot_status($live, $live_snapshot, '旧版代码，保存信息未记录') . '</dd></div>';
        $html .= '<div><dt>已保存草稿</dt><dd>' . self::snapshot_status($state['draft'], $draft_snapshot, '尚无独立草稿') . '</dd></div></dl>';
        $html .= '<p class="ss-field-help">时间为站点时区（' . esc_html(wp_timezone_string()) . '）的快照保存时间；保存者不一定是发布者。旧代码首次纳入版本管理时，记录的是基线冻结时间与操作者。</p>';
        if ($managed) {
            $user = get_userdata((int) ($group['user_id'] ?? 0));
            $author = $user ? $user->display_name : '用户 ' . (int) ($group['user_id'] ?? 0);
            $html .= '<p>由联合发布 <code>' . esc_html(substr($group['id'], 0, 8)) . '</code> 管理 · 切换时间：' . esc_html($group['created_at'] ?? '未记录') . ' · 操作者：' . esc_html($author) . '</p>';
            $html .= '<p><a class="ss-button" href="' . esc_url(admin_url('admin.php?page=vela-releases#vela-release-history')) . '">查看整组回滚历史与差异</a></p><p class="ss-field-help">回滚影响整组代码，现有草稿保留；请在历史中选择目标并确认差异。</p>';
        } else {
            $has_previous = false;
            foreach ($state['history'] as $ref) {
                if ($ref !== $live && is_array(self::snapshot($ref)['data'] ?? null)) { $has_previous = true; break; }
            }
            $html .= '<p>独立发布资源</p><p class="ss-field-help">' . ($has_previous
                ? '可在下方选择历史正式版载入草稿。此操作替换当前草稿；预览并发布后，正式代码才恢复。'
                : '暂无可用的上一正式版。当前正式版如有快照，仍可载入为草稿。') . '</p>';
        }
        $theme_active = class_exists('Vela_Site_Admin') && Vela_Site_Admin::theme_active();
        if (!$theme_active) $html .= '<p class="ss-notice ss-notice--warning">Vela Theme 未启用：这些模板或页面代码当前不输出，页面使用 WordPress 正文。</p>';
        if (strpos($resource, 'page_') === 0) $html .= Vela_Page_HTML::page_summary((int) substr($resource, 5), $status, $fallback);
        $html .= '<details class="vela-recovery"><summary>该用哪种恢复方式？</summary>';
        $html .= '<p><strong>独立代码</strong> · 从正式版本载入草稿，核对预览后再发布。载入会替换现有草稿。</p>';
        $html .= '<p><strong>联合发布</strong> · 在发布历史中查看差异，确认后整组切换正式代码，保留草稿和组内归属。</p>';
        $html .= '<p><strong>正文、字段、SEO 和菜单</strong> · 代码回滚不涉及这些数据。完整内容恢复处于 Beta，先备份，再检查同站内容包与差异。询盘、全局设置与媒体文件需另行处理。</p>';
        if (current_user_can('manage_options')) {
            $html .= '<a href="' . esc_url(admin_url('admin.php?page=vela-releases#vela-release-history')) . '">联合发布历史</a> · ';
            $html .= '<a href="' . esc_url(admin_url('admin.php?page=vela-releases&tab=content-backup')) . '">内容备份与检查</a>';
        }
        $html .= '</details>';
        return $html . '</section>';
    }

    private static function snapshot_status($ref, $snapshot, $empty) {
        if ($ref === '') return esc_html($empty);
        $html = '<code>' . esc_html(substr($ref, 0, 8)) . '</code>';
        if (!is_array($snapshot['data'] ?? null)) return $html . ' · 版本快照缺失';
        $user_id = (int) ($snapshot['user_id'] ?? 0);
        $user = $user_id ? get_userdata($user_id) : false;
        $author = $user ? $user->display_name : ($user_id ? '用户 ' . $user_id : '未记录');
        return $html . '<br>保存时间：' . esc_html($snapshot['saved_at'] ?? '未记录') . '<br>保存者：' . esc_html($author);
    }

    public static function controls($resource, array $fallback, $return_url) {
        $state = self::state($resource, $fallback);
        if (class_exists('Vela_Site_Releases')) $state['live'] = Vela_Site_Releases::live_ref($resource, $state['live']);
        $group_managed = class_exists('Vela_Site_Releases') && Vela_Site_Releases::manages($resource);
        echo '<div class="ss-card vela-code-controls">' . self::status_html($resource, $fallback);
        if ($group_managed) { echo '</div>'; return; }
        echo '<form class="vela-code-restore" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('vela_code_restore_' . $resource);
        foreach (['action'=>'vela_code_restore','resource'=>$resource,'revision'=>$state['revision'],'return_url'=>$return_url] as $name=>$value)
            echo '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '">';
        $has_snapshot = false;
        echo '<label>恢复版本 <select name="snapshot">';
        foreach (array_unique(array_merge([$state['live']], $state['history'])) as $ref) {
            $snapshot = self::snapshot($ref); if (!$snapshot) continue;
            $has_snapshot = true;
            $label = self::version_label($ref, $state['live']);
            echo '<option value="' . esc_attr($ref) . '">' . esc_html($label) . '</option>';
        }
        echo '</select></label><div class="vela-code-restore-action"><button class="ss-button" type="submit"' . (!$has_snapshot ? ' disabled' : '') . '>载入为草稿</button></div></form></div>';
    }

    public function restore_action() {
        $resource = isset($_POST['resource']) && is_string($_POST['resource']) ? wp_unslash($_POST['resource']) : '';
        if (!self::allowed($resource)) wp_die('权限不足', '', ['response'=>403]);
        check_admin_referer('vela_code_restore_' . $resource);
        $revision = isset($_POST['revision']) && is_string($_POST['revision']) ? wp_unslash($_POST['revision']) : '';
        $ref = isset($_POST['snapshot']) && is_string($_POST['snapshot']) ? wp_unslash($_POST['snapshot']) : '';
        $result = self::restore($resource, self::fallback($resource), $revision, $ref);
        if (is_wp_error($result)) wp_die(esc_html($result->get_error_message()), '', ['back_link'=>true]);
        $url = isset($_POST['return_url']) && is_string($_POST['return_url']) ? wp_unslash($_POST['return_url']) : admin_url();
        wp_safe_redirect(add_query_arg('code_restored', '1', $url)); exit;
    }
}
