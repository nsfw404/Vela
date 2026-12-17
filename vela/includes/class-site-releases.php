<?php
if (!defined('ABSPATH')) exit;

/** Atomic, multi-resource publications for Vela code snapshots. */
final class Vela_Site_Releases {
    const SLUG = 'vela-releases';
    const HEAD_OPTION = 'vela_site_release_head';
    const RECORD_PREFIX = 'vela_site_release_';
    const PREVIEW_PREFIX = 'vela_site_release_preview_';
    const PIN_PREFIX = 'vela_site_release_snapshot_';
    const HISTORY_LIMIT = 20;
    const RESOURCE_LIMIT = 32;
    const MAX_PREVIEW_BYTES = 33554432;
    const PREVIEW_TTL = 3600;
    private static $active_loaded = false;
    private static $active_head = '';
    private static $active_record_cache = false;
    private static $preview_refs = [];

    public function __construct() {
        if (isset($_GET['vela_release_preview']) && !defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
        add_action('template_redirect', [$this, 'preview'], -110);
        add_filter('redirect_canonical', [$this, 'preview_canonical']);
        add_filter('wp_robots', [$this, 'preview_robots']);
        add_action('admin_enqueue_scripts', [$this, 'assets']);
        add_action('admin_menu', [$this, 'menu'], 15);
        add_action('admin_post_vela_site_release_prepare', [$this, 'prepare_action']);
        add_action('admin_post_vela_site_release_publish', [$this, 'publish_action']);
        add_action('admin_post_vela_site_release_rollback', [$this, 'rollback_action']);
        add_action('admin_post_vela_site_release_delete', [$this, 'delete_action']);
        add_action('admin_post_vela_site_release_clear', [$this, 'clear_action']);
    }

    public function menu() {
        add_submenu_page('vela', '联合发布', '联合发布', 'unfiltered_html', self::SLUG, [$this, 'render']);
    }

    public function assets($hook) {
        if ($hook === 'vela_page_' . self::SLUG) wp_enqueue_style('vela-site-releases', VELA_URL . 'assets/site-releases.css', [], VELA_VERSION);
    }

    public static function head_id($fresh = false) {
        if ($fresh) {
            wp_cache_delete(self::HEAD_OPTION, 'options');
            wp_cache_delete('notoptions', 'options');
        }
        $id = get_option(self::HEAD_OPTION, '');
        if ($id === '' || $id === false) return '';
        if (is_string($id) && preg_match('/^[a-f0-9]{32}$/D', $id)) return $id;
        wp_die('Vela Site Release 指针损坏，已停止渲染与发布。', '', ['response'=>500]);
        return '';
    }

    private static function record_key($id) { return self::RECORD_PREFIX . $id; }

    private static function checksum(array $record) {
        unset($record['checksum']);
        return hash('sha256', wp_json_encode($record));
    }

    public static function record($id) {
        if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)) return false;
        $record = get_option(self::record_key($id), false);
        if (!is_array($record) || ($record['id'] ?? '') !== $id || ($record['schema'] ?? null) !== 1
            || !is_array($record['refs'] ?? null) || !is_array($record['resources'] ?? null)
            || !$record['refs'] || count($record['refs']) > self::RESOURCE_LIMIT
            || !is_array($record['baselines'] ?? null) || array_keys($record['refs']) !== array_keys($record['baselines'])
            || !is_string($record['parent'] ?? null) || ($record['parent'] !== '' && !preg_match('/^[a-f0-9]{32}$/D', $record['parent']))
            || !in_array($record['kind'] ?? '', ['baseline','group','rollback'], true)
            || !is_string($record['checksum'] ?? null)
            || !hash_equals(self::checksum($record), $record['checksum'])) return false;
        foreach ($record['refs'] as $resource => $ref) {
            if (!Vela_Code_Releases::resource_valid($resource) || !is_string($ref)
                || !preg_match('/^[a-f0-9]{32}$/D', $ref) || !is_string($record['baselines'][$resource])
                || !preg_match('/^[a-f0-9]{32}$/D', $record['baselines'][$resource])) return false;
        }
        foreach ($record['resources'] as $resource) if (!is_string($resource) || !isset($record['refs'][$resource])) return false;
        return $record;
    }

    /** Pin one manifest for the entire render, including the pre-release empty state. */
    public static function active_record($fresh = false) {
        if (!$fresh && self::$active_loaded) return self::$active_record_cache;
        $head = self::head_id($fresh);
        $record = $head === '' ? false : self::record($head);
        if ($head !== '' && !$record) wp_die('Vela Site Release 校验失败，已停止渲染与发布。', '', ['response'=>500]);
        if (!$fresh) {
            self::$active_loaded = true;
            self::$active_head = $head;
            self::$active_record_cache = $record;
        }
        return $record;
    }

    private static function refs_valid(array $refs) {
        foreach ($refs as $resource=>$ref) {
            if (!Vela_Code_Releases::resource_valid($resource) || !is_string($ref)
                || !preg_match('/^[a-f0-9]{32}$/D', $ref)) return false;
            $snapshot = Vela_Code_Releases::snapshot($ref);
            if (!is_array($snapshot) || !is_array($snapshot['data'] ?? null)) return false;
        }
        return true;
    }

    /** Group releases override live code only for resources named in their manifest. */
    public static function live_ref($resource, $fallback = '') {
        $refs = self::live_refs();
        return $refs[$resource] ?? $fallback;
    }

    public static function live_refs($fresh = false) {
        $record = self::active_record($fresh);
        return $record ? $record['refs'] : [];
    }

    public static function render_ref($resource, $fallback = '') {
        return self::$preview_refs[$resource] ?? self::live_ref($resource, $fallback);
    }

    public static function manages($resource) {
        $record = self::active_record();
        return $record && array_key_exists($resource, $record['refs']);
    }

    /** Group publication must not ship page code that the front end cannot render. */
    private static function theme_ready() {
        return class_exists('Vela_Site_Admin') ? Vela_Site_Admin::theme_active() : get_stylesheet() === 'vela-shell';
    }

    private static function theme_error($resource) {
        if (strpos($resource, 'page_') !== 0 || self::theme_ready()) return false;
        return new WP_Error('release_theme_required', 'Vela Theme 未启用：页面代码不会在前台输出，联合发布不接受页面资源。请先到「站点模板」安装并启用 Vela Theme，再重新生成预览；本次没有发布任何代码。');
    }

    public static function snapshot_in_use($ref) {
        if (!is_string($ref) || $ref === '') return false;
        if (get_option(self::PIN_PREFIX . $ref, false) === '1') return true;
        $head = self::head_id(true); $seen = [];
        for ($i = 0; $head !== '' && $i < self::HISTORY_LIMIT; $i++) {
            if (isset($seen[$head])) break;
            $seen[$head] = true;
            $record = self::record($head);
            if (!$record) return true; // Preserve snapshots when the retention chain needs repair.
            if (in_array($ref, $record['refs'], true) || in_array($ref, $record['baselines'], true)) return true;
            $head = is_string($record['parent'] ?? null) ? $record['parent'] : '';
        }
        return false;
    }

    private static function atomic_head($expected, $next) {
        if (!Vela_Code_Releases::write_lock_held()) return false;
        if (!is_string($expected) || !is_string($next) || !preg_match('/^[a-f0-9]{32}$/D', $next)) return false;
        $key = self::HEAD_OPTION;
        $ok = Vela_Code_Releases::compare_option($key, $expected, $next, $expected === '');
        self::$active_loaded = false;
        self::$active_record_cache = false;
        return $ok && get_option($key, false) === $next;
    }

    private static function save_record(array $record) {
        // Release snapshots outlive editor history and response pins, even beyond the UI window.
        foreach (array_unique(array_merge(array_values($record['refs']), array_values($record['baselines']))) as $ref) {
            $pin = self::PIN_PREFIX . $ref;
            if (!add_option($pin, '1', '', false) && get_option($pin, false) !== '1') return false;
        }
        $record['checksum'] = self::checksum($record);
        $key = self::record_key($record['id']);
        if (!add_option($key, $record, '', false)) return false;
        if (get_option($key, false) !== $record) {
            delete_option($key);
            return false;
        }
        return $record;
    }

    /** Switch all resources with one compare-and-swap of the active release ID. */
    public static function publish_group(array $draft) {
        return Vela_Code_Releases::with_write_lock(function () use ($draft) { return self::publish_locked($draft); });
    }

    private static function publish_locked(array $draft) {
        $head = self::head_id(true);
        if (($draft['head'] ?? null) !== $head) return new WP_Error('release_conflict', '站点 Release 已在其他窗口变化，请重新生成预览。');
        $items = $draft['items'] ?? null;
        if (!is_array($items) || !$items || count($items) > self::RESOURCE_LIMIT) return new WP_Error('release_limit', '发布组为空或超过 32 项上限。');

        $active = $head === '' ? false : self::record($head);
        if ($head !== '' && !$active) return new WP_Error('release_integrity', '当前站点 Release 校验失败，已停止发布。');
        if ($active && !self::refs_valid($active['refs'])) return new WP_Error('release_integrity', '当前 Release 引用的代码快照缺失，已停止发布。');
        $refs = $active ? $active['refs'] : [];
        $baselines = $active ? $active['baselines'] : [];
        $resources = []; $total_bytes = 0;
        foreach ($items as $resource => $item) {
            if (!Vela_Code_Releases::allowed($resource, true)) return new WP_Error('release_permission', '您已无权发布其中一项，未进行任何更改。');
            $theme_blocked = self::theme_error($resource);
            if (is_wp_error($theme_blocked)) return $theme_blocked;
            $fallback = Vela_Code_Releases::fallback($resource);
            wp_cache_delete(Vela_Code_Releases::PREFIX . $resource, 'options');
            wp_cache_delete('notoptions', 'options');
            $state = Vela_Code_Releases::state($resource, $fallback);
            $snapshot = is_array($item) ? Vela_Code_Releases::snapshot($item['draft_ref'] ?? '') : false;
            if (!is_array($item) || !is_string($item['revision'] ?? null)
                || !hash_equals((string)($state['revision'] ?? ''), $item['revision'])
                || !is_string($item['draft_ref'] ?? null) || ($state['draft'] ?? '') !== $item['draft_ref']
                || !is_array($snapshot) || !is_array($snapshot['data'] ?? null)) {
                return new WP_Error('release_stale_draft', '发布组中的草稿已变化或缺失，请重新生成预览。');
            }
            $before_ref = $refs[$resource] ?? ($state['live'] ?? '');
            if (!self::refs_valid([$resource=>$before_ref])) return new WP_Error('release_integrity', '发布前的正式代码快照缺失，已停止发布。');
            if (isset($item['live_ref']) && $item['live_ref'] !== $before_ref) return new WP_Error('release_conflict', '正式代码已在其他窗口发布，请重新生成 Diff。');
            if (!isset($baselines[$resource])) $baselines[$resource] = $before_ref;
            $encoded = wp_json_encode($snapshot['data']);
            if (!is_string($encoded) || strlen($encoded) > 16 * MB_IN_BYTES) return new WP_Error('release_size', '发布项超过资源代码大小限制。');
            $total_bytes += strlen($encoded);
            if ($total_bytes > self::MAX_PREVIEW_BYTES) return new WP_Error('release_size', '预览组超过 32 MiB 总量上限，请拆分发布组。');
            $refs[$resource] = $item['draft_ref'];
            $resources[] = $resource;
        }
        if (count($refs) > self::RESOURCE_LIMIT) return new WP_Error('release_limit', '本阶段联合发布累计支持 32 个资源，当前选择将超过上限。');
        if (!self::refs_valid($baselines)) return new WP_Error('release_integrity', '发布前基线快照缺失，已停止发布。');
        $dependencies = self::dependency_check($items);
        $validation = apply_filters('vela_site_release_validate', [], $items, $refs, $dependencies);
        if (is_wp_error($validation)) return $validation;
        foreach ($items as $resource=>$item) {
            wp_cache_delete(Vela_Code_Releases::PREFIX . $resource, 'options');
            $current = Vela_Code_Releases::state($resource, Vela_Code_Releases::fallback($resource));
            if (($current['revision'] ?? '') !== $item['revision'] || ($current['draft'] ?? '') !== $item['draft_ref']) return new WP_Error('release_stale_draft', '依赖检查期间草稿已变化，请重新生成预览。');
        }
        if (!self::refs_valid($refs) || !self::refs_valid($baselines)) return new WP_Error('release_integrity', '发布快照校验失败，正式版本未改变。');

        // The first publication also records the original live code as a rollback target.
        $baseline = false;
        if ($head === '') {
            $baseline = self::save_record([
                'schema'=>1, 'id'=>str_replace('-', '', wp_generate_uuid4()), 'parent'=>'', 'kind'=>'baseline',
                'resources'=>array_keys($baselines), 'refs'=>$baselines, 'baselines'=>$baselines,
                'dependencies'=>[], 'created_at'=>current_time('mysql'), 'user_id'=>get_current_user_id(),
            ]);
            if (!$baseline) return new WP_Error('release_write_failed', '发布前基线写入失败，正式版本未改变。');
        }
        $id = str_replace('-', '', wp_generate_uuid4());
        $record = [
            'schema'=>1, 'id'=>$id, 'parent'=>$baseline ? $baseline['id'] : $head, 'kind'=>'group', 'resources'=>array_values($resources),
            'refs'=>$refs, 'baselines'=>$baselines, 'dependencies'=>$dependencies, 'created_at'=>current_time('mysql'),
            'user_id'=>get_current_user_id(),
        ];
        $saved = self::save_record($record);
        if (!$saved) return new WP_Error('release_write_failed', 'Release 清单写入失败，当前正式版本未改变。');
        if (!self::atomic_head($head, $id)) return new WP_Error('release_conflict', '正式版本指针未切换；请刷新后确认当前 Release。');
        self::notify_switch($resources, $id);
        return $saved;
    }

    public static function rollback($target, $expected_head = null, $review = '') {
        return Vela_Code_Releases::with_write_lock(function () use ($target, $expected_head, $review) { return self::rollback_locked($target, $expected_head, $review); });
    }

    private static function rollback_locked($target, $expected_head, $review) {
        $head = self::head_id(true);
        if ($expected_head !== null && $expected_head !== $head) return new WP_Error('release_conflict', '正式 Release 已变化，请刷新后重新确认回滚。');
        if ($head === '' || !is_string($target) || $target === $head) return new WP_Error('release_target', '请选择一个有效的旧版 Site Release。');
        $target_record = self::record($target);
        $current = self::record($head);
        if (!$target_record || !$current) return new WP_Error('release_integrity', '所选 Release 不存在或校验失败。');
        if (!self::refs_valid($current['refs']) || !self::refs_valid($target_record['refs'])) return new WP_Error('release_integrity', 'Release 引用的代码快照缺失，已停止回滚。');
        if (Vela_Release_History::review_for($target, $review, $head) === '') return new WP_Error('release_target', '请从当前发布历史重新打开回滚差异；旧版本须通过历史翻页选择。');
        // Resources introduced after the target return to their immutable entry baseline.
        $target_refs = $current['baselines'];
        foreach ($target_record['refs'] as $resource=>$ref) $target_refs[$resource] = $ref;
        if (!self::refs_valid($target_refs)) return new WP_Error('release_integrity', '目标版本或进入联合发布前的快照缺失，已停止回滚。');
        $resources = array_unique(array_merge(array_keys($current['refs']), array_keys($target_record['refs'])));
        foreach ($resources as $resource) if (!Vela_Code_Releases::allowed($resource, true)) return new WP_Error('release_permission', '您已无权回滚其中一项，正式版本未改变。');
        $changed = [];
        foreach ($resources as $resource) if (($current['refs'][$resource] ?? '') !== ($target_refs[$resource] ?? '')) $changed[] = $resource;
        $id = str_replace('-', '', wp_generate_uuid4());
        $rollback_record = [
            'schema'=>1, 'id'=>$id, 'parent'=>$head, 'kind'=>'rollback', 'rollback_of'=>$target,
            'resources'=>$changed, 'refs'=>$target_refs, 'baselines'=>$current['baselines'], 'dependencies'=>$target_record['dependencies'] ?? [],
            'created_at'=>current_time('mysql'), 'user_id'=>get_current_user_id(),
        ];
        $saved = self::save_record($rollback_record);
        if (!$saved) return new WP_Error('release_write_failed', '回滚记录写入失败，正式版本未改变。');
        if (!self::atomic_head($head, $id)) return new WP_Error('release_conflict', '正式版本在回滚期间发生变化，请重新加载。');
        self::notify_switch($changed, $id);
        return $saved;
    }

    /** Called only after the restore service has durably verified its before-checkpoint. */
    public static function restore_manifest(array $record, $expected) {
        if (!Vela_Code_Backup::allowed() || !Vela_Code_Releases::write_lock_held()) return new WP_Error('restore_guard','恢复提交缺少权限或代码写入锁。');
        $head=self::head_id(true); $current=$head!==''?self::record($head):false;
        if ($head!==$expected || !$current || ($record['parent']??null)!==$head || ($record['kind']??'')!=='group'
            || !is_string($record['id']??null) || !preg_match('/^[a-f0-9]{32}$/D',$record['id'])
            || !is_array($record['refs']??null) || array_keys($record['refs'])!==array_keys($current['refs'])
            || ($record['baselines']??null)!==$current['baselines'] || !is_array($record['resources']??null)
            || !$record['resources'] || !self::refs_valid($record['refs']) || !self::refs_valid($current['baselines'])) return new WP_Error('restore_conflict','恢复目标或正式版本已变化。');
        $changed=[];
        foreach($record['refs'] as $resource=>$ref) {
            if(!Vela_Code_Releases::allowed($resource,true)) return new WP_Error('restore_permission','其中一项已失去发布权限。');
            if($current['refs'][$resource]!==$ref) $changed[]=$resource;
        }
        if($changed!==$record['resources']) return new WP_Error('restore_integrity','恢复变更清单不一致。');
        $saved=self::save_record($record);
        if(!$saved || !self::atomic_head($head,$record['id'])) return new WP_Error('restore_switch','未能确认正式版本切换。');
        $warning=false;
        try { self::notify_switch($changed,$record['id']); } catch(Throwable $error) { $warning=true; }
        return ['record'=>$saved,'notification_warning'=>$warning];
    }

    private static function notify_switch(array $resources, $release_id) {
        // One conservative generation switch also covers resources omitted from old cache entries.
        if (class_exists('Vela_Page_Cache')) Vela_Page_Cache::invalidate('site-release');
        foreach ($resources as $resource) {
            if (strpos($resource, 'page_') === 0) clean_post_cache((int) substr($resource, 5));
            do_action('vela_code_published', $resource, $release_id);
        }
        do_action('vela_site_release_published', $release_id, $resources);
    }

    public static function dependency_check(array $items) {
        $known = [];
        foreach ($items as $item) {
            $snapshot = Vela_Code_Releases::snapshot($item['draft_ref'] ?? '');
            if (!is_array($snapshot) || !is_array($snapshot['data'] ?? null)) continue;
            foreach ($snapshot['data'] as $value) {
                if (!is_string($value)) continue;
                $vars = Vela_Template_Engine::scan($value);
                if (array_intersect($vars, ['nav','footer_nav'])) $known['menus'] = 'WordPress 导航菜单配置不随模板代码发布。';
                if (array_intersect($vars, ['content','loop','related','adjacent','title'])
                    || preg_match('/\{\{field_[a-z0-9_]+/', $value)) $known['content'] = '正文、查询结果与内容字段数据不随模板代码发布。';
                if (preg_match('~\b(?:src|href)\s*=\s*["\']https?://|url\(\s*["\']?https?://~i', $value)) $known['external_assets'] = '检测到代码引用绝对网址；发布前请确认目标地址可访问。';
            }
        }
        $provided = apply_filters('vela_site_release_dependencies', [], $items);
        if (is_array($provided)) foreach ($provided as $key=>$label) {
            if (count($known) >= 32) break;
            if (is_string($key) && preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $key) && is_string($label) && $label !== '') $known[$key] = self::safe_excerpt(sanitize_text_field($label), 500);
        }
        return $known;
    }

    private static function resource_label($resource) {
        if ($resource === 'site') return '全局站点模板';
        if (strpos($resource, 'page_') === 0) {
            $id = (int) substr($resource, 5); $post = get_post($id); $title = $post ? get_the_title($id) : '';
            return '页面 ' . $id . ($title ? ' · ' . $title : '');
        }
        $key = substr($resource, 8); $definition = Vela_Content::definitions()[$key] ?? [];
        return '内容模板 · ' . ($definition['label'] ?? $key);
    }

    private static function candidates($page = 1, &$has_more = false) {
        $resources = ['site'];
        foreach (Vela_Content::definitions() as $key => $definition) $resources[] = 'content_' . $key;
        $pages = get_posts(['post_type'=>'page','post_status'=>'any','numberposts'=>51,'offset'=>(max(1, $page)-1)*50,'orderby'=>'ID','order'=>'ASC','fields'=>'ids']);
        $has_more = count($pages) > 50;
        $pages = array_slice($pages, 0, 50);
        foreach ((array) $pages as $page) {
            $id = is_object($page) ? (int) ($page->ID ?? 0) : (int) $page;
            if ($id > 0) $resources[] = 'page_' . $id;
        }
        $drafts = [];
        foreach (array_unique($resources) as $resource) {
            if (!Vela_Code_Releases::allowed($resource, true)) continue;
            $fallback = Vela_Code_Releases::fallback($resource); $state = Vela_Code_Releases::state($resource, $fallback);
            $snapshot = Vela_Code_Releases::snapshot($state['draft'] ?? '');
            if (!is_array($snapshot) || !is_array($snapshot['data'] ?? null)) continue;
            $live_ref = self::live_ref($resource, $state['live'] ?? '');
            $live_snapshot = $live_ref !== '' ? Vela_Code_Releases::snapshot($live_ref) : false;
            $live = is_array($live_snapshot) ? ($live_snapshot['data'] ?? $fallback) : $fallback;
            if ($snapshot['data'] === $live) continue;
            $drafts[$resource] = ['label'=>self::resource_label($resource),'revision'=>$state['revision'],
                'draft_ref'=>$state['draft'],'live_ref'=>$live_ref];
        }
        return $drafts;
    }

    private static function user_key() { return get_current_user_id(); }
    private static function preview_key($page_preview = false) {
        return self::PREVIEW_PREFIX . ($page_preview ? 'page_' : '') . self::user_key();
    }
    private static function token(array $draft) { return hash_hmac('sha256', wp_json_encode($draft), wp_salt('auth')); }

    /** Freeze the manifest reviewed by this user; later autosaves cannot replace it. */
    public static function prepare_group(array $selected) {
        return self::prepare_preview($selected);
    }

    /** A page preview has its own signed targets and can never replace the publishable manifest. */
    public static function page_preview_url($page_id, $revision, $sample_id) {
        $page = 'page_' . $page_id;
        if (!Vela_Code_Releases::allowed($page) || !Vela_Code_Releases::allowed('site')) {
            return new WP_Error('release_permission', '您无权预览页面或站点模板。');
        }
        $targets = Vela_Page_Preview::targets($page_id, $sample_id);
        if (is_wp_error($targets)) return $targets;
        $draft = self::prepare_preview(array_keys($targets), $targets);
        if (is_wp_error($draft)) return $draft;
        if ($draft['items'][$page]['revision'] !== $revision) return new WP_Error('conflict', '页面草稿已变化，请重新加载。');
        $key = self::preview_key(true);
        set_transient($key, $draft, self::PREVIEW_TTL);
        if (get_transient($key) !== $draft) return new WP_Error('release_preview_failed', '统一预览保存失败，请重试。');
        return add_query_arg('vela_release_view', 'overview', self::preview_url($draft, $targets[$page]['url']));
    }

    private static function prepare_preview(array $selected, array $targets = []) {
        foreach ($selected as $resource) if (!Vela_Code_Releases::resource_valid($resource)) return new WP_Error('release_resource', '发布项格式无效。');
        $selected = array_values(array_unique($selected));
        if (!$selected || count($selected) > self::RESOURCE_LIMIT) return new WP_Error('release_limit', '请选择 1–32 项待发布资源。');
        $head = self::head_id(true); $refs = self::live_refs(true); $items = []; $bytes = 0;
        foreach ($selected as $resource) {
            if (!Vela_Code_Releases::allowed($resource, !$targets)) return new WP_Error('release_permission', $targets ? '您无权预览其中一项。' : '您无权发布其中一项。');
            $theme_blocked = self::theme_error($resource);
            if (is_wp_error($theme_blocked)) return $theme_blocked;
            $fallback = Vela_Code_Releases::fallback($resource);
            $state = Vela_Code_Releases::state($resource, $fallback);
            // An unchanged, never-versioned template has no snapshot. Bind its legacy
            // revision without creating a draft or loosening the publish path.
            $snapshot = $targets && self::legacy_preview($state, $fallback, $refs[$resource] ?? '')
                ? ['data'=>$fallback] : Vela_Code_Releases::snapshot($state['draft'] ?? '');
            if (!is_array($snapshot) || !is_array($snapshot['data'] ?? null)) return new WP_Error('release_stale_draft', '其中一项没有有效代码草稿，请先保存草稿。');
            $json = wp_json_encode($snapshot['data']);
            if (!is_string($json) || strlen($json) > 16 * MB_IN_BYTES) return new WP_Error('release_size', '其中一项代码超过大小限制。');
            $bytes += strlen($json);
            if ($bytes > self::MAX_PREVIEW_BYTES) return new WP_Error('release_size', '预览组超过 32 MiB，请拆分发布组。');
            $label = self::resource_label($resource);
            if ($targets && strpos($resource, 'content_') === 0) {
                $id = $targets[$resource]['id'];
                $label .= ' · ' . (get_the_title($id) ?: '无标题') . ' (#' . $id . ')';
            }
            $items[$resource] = ['label'=>$label, 'revision'=>$state['revision'],
                'draft_ref'=>$state['draft'], 'live_ref'=>$refs[$resource] ?? ($state['live'] ?? '')];
        }
        $draft = ['head'=>$head,'items'=>$items,'prepared_at'=>time(),'user_id'=>self::user_key()];
        if ($targets) $draft['targets'] = $targets;
        $draft['token'] = self::token($draft);
        return $draft;
    }

    private static function legacy_preview(array $state, array $fallback, $managed_ref) {
        return $managed_ref === '' && ($state['draft'] ?? null) === '' && ($state['live'] ?? null) === ''
            && ($state['revision'] ?? '') === 'legacy_' . hash('sha256', wp_json_encode($fallback));
    }

    private static function checked_preview($token, $page_preview = false) {
        $draft = get_transient(self::preview_key($page_preview));
        if (!is_array($draft) || !is_string($token) || !is_string($draft['token'] ?? null)
            || isset($draft['targets']) !== $page_preview
            || !hash_equals($draft['token'], $token) || ($draft['user_id'] ?? null) !== self::user_key()
            || !is_int($draft['prepared_at'] ?? null) || $draft['prepared_at'] > time()
            || time() - $draft['prepared_at'] >= self::PREVIEW_TTL) return new WP_Error('release_preview_expired', '预览已过期，请重新生成。');
        $unsigned = $draft; unset($unsigned['token']);
        if (!hash_equals(self::token($unsigned), $token)) return new WP_Error('release_preview_integrity', '预览清单校验失败，请重新生成。');
        if ($draft['head'] !== self::head_id(true)) return new WP_Error('release_conflict', '正式 Release 已变化，请重新生成预览。');
        foreach ($draft['items'] as $resource=>$item) {
            if (!Vela_Code_Releases::allowed($resource, !$page_preview)) return new WP_Error('release_permission', '您已无权预览或发布其中一项。');
            wp_cache_delete(Vela_Code_Releases::PREFIX . $resource, 'options');
            $fallback = Vela_Code_Releases::fallback($resource);
            $state = Vela_Code_Releases::state($resource, $fallback);
            $legacy = $page_preview && self::legacy_preview($state, $fallback, self::live_ref($resource));
            if (($state['revision'] ?? '') !== $item['revision'] || ($state['draft'] ?? '') !== $item['draft_ref']
                || (!$legacy && !self::refs_valid([$resource=>$item['draft_ref']]))
                || self::live_ref($resource, $state['live'] ?? '') !== $item['live_ref']) return new WP_Error('release_stale_draft', '正式代码或草稿已变化，请重新生成预览。');
        }
        return $draft;
    }

    public function preview() {
        self::$preview_refs = [];
        if (!isset($_GET['vela_release_preview'])) return;
        nocache_headers();
        if (!headers_sent()) {
            header('Cache-Control: private, no-store, no-cache, must-revalidate', true);
            header('X-Robots-Tag: noindex, nofollow', true);
            header('Referrer-Policy: same-origin', true);
        }
        $token = is_string($_GET['vela_release_preview']) ? wp_unslash($_GET['vela_release_preview']) : '';
        $nonce = isset($_GET['vela_release_nonce']) && is_string($_GET['vela_release_nonce']) ? wp_unslash($_GET['vela_release_nonce']) : '';
        if (isset($_GET['vela_preview']) || !is_user_logged_in() || !current_user_can('unfiltered_html')
            || !wp_verify_nonce($nonce, 'vela_release_preview_' . $token)) wp_die('此预览仅供有权限的登录用户查看。', '', ['response'=>403]);
        $page_preview = isset($_GET['vela_release_view']);
        $draft = self::checked_preview($token, $page_preview);
        if (is_wp_error($draft)) wp_die(esc_html($draft->get_error_message()), '', ['response'=>409]);
        if ($page_preview) {
            $view = is_string($_GET['vela_release_view']) ? wp_unslash($_GET['vela_release_view']) : '';
            $targets = Vela_Page_Preview::checked_targets($draft['targets'], $view);
            if (is_wp_error($targets)) wp_die(esc_html($targets->get_error_message()), '', ['response'=>409]);
            if ($view === 'overview') {
                $frames = [];
                foreach ($targets as $resource=>$target) {
                    if ($resource === 'site') continue;
                    $frames[$resource] = add_query_arg('vela_release_view', $resource, self::preview_url($draft, $target['url']));
                }
                Vela_Page_Preview::overview($draft['items'], $frames);
                exit;
            }
        }
        self::$preview_refs = self::live_refs();
        foreach ($draft['items'] as $resource=>$item) self::$preview_refs[$resource] = $item['draft_ref'];
        if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
    }

    public function preview_canonical($redirect) { return self::$preview_refs ? false : $redirect; }
    public function preview_robots($robots) {
        if (self::$preview_refs) { $robots['noindex'] = true; $robots['nofollow'] = true; unset($robots['index'], $robots['follow']); }
        return $robots;
    }

    private static function preview_url(array $draft, $target) {
        return add_query_arg(['vela_release_preview'=>$draft['token'],
            'vela_release_nonce'=>wp_create_nonce('vela_release_preview_' . $draft['token'])],
            Vela_Code_Releases::safe_preview_target($target, home_url('/')));
    }

    public function prepare_action() {
        if (!current_user_can('unfiltered_html')) wp_die('权限不足。', '', ['response'=>403]);
        check_admin_referer('vela_site_release_prepare');
        $raw = isset($_POST['resources']) ? wp_unslash($_POST['resources']) : [];
        if (!is_array($raw)) $raw = [];
        $selected = array_values(array_unique(array_filter($raw, function ($resource) {
            return is_string($resource) && Vela_Code_Releases::resource_valid($resource);
        })));
        if (!$selected || count($selected) > self::RESOURCE_LIMIT) wp_die('请选择 1–32 项待发布资源。', '', ['response'=>400]);
        $draft = self::prepare_group($selected);
        if (is_wp_error($draft)) wp_die(esc_html($draft->get_error_message()), '', ['response'=>409]);
        set_transient(self::preview_key(), $draft, self::PREVIEW_TTL);
        if (get_transient(self::preview_key()) !== $draft) wp_die('预览保存失败，正式版本未改变，请重试。', '', ['response'=>500]);
        wp_safe_redirect(add_query_arg(['page'=>self::SLUG,'preview'=>'1'], admin_url('admin.php'))); exit;
    }

    public function publish_action() {
        if (!current_user_can('unfiltered_html')) wp_die('权限不足。', '', ['response'=>403]);
        $token = isset($_POST['preview_token']) && is_string($_POST['preview_token']) ? wp_unslash($_POST['preview_token']) : '';
        check_admin_referer('vela_site_release_publish_' . $token);
        $draft = self::checked_preview($token);
        if (is_wp_error($draft)) wp_die(esc_html($draft->get_error_message()), '', ['response'=>409]);
        $published = self::publish_group($draft);
        if (is_wp_error($published)) wp_die(esc_html($published->get_error_message()), '', ['response'=>409,'back_link'=>true]);
        delete_transient(self::preview_key());
        wp_safe_redirect(add_query_arg(['page'=>self::SLUG,'published'=>$published['id']], admin_url('admin.php'))); exit;
    }

    public function rollback_action() {
        if (!current_user_can('unfiltered_html')) wp_die('权限不足。', '', ['response'=>403]);
        $target = isset($_POST['release_id']) && is_string($_POST['release_id']) ? wp_unslash($_POST['release_id']) : '';
        $expected = isset($_POST['expected_head']) && is_string($_POST['expected_head']) ? wp_unslash($_POST['expected_head']) : '';
        $review = isset($_POST['history_review']) && is_string($_POST['history_review']) ? wp_unslash($_POST['history_review']) : (isset($_POST['history_review']) ? 'invalid' : '');
        check_admin_referer('vela_site_release_rollback_' . $target . '_' . $expected);
        $rolled = self::rollback($target, $expected, $review);
        if (is_wp_error($rolled)) wp_die(esc_html($rolled->get_error_message()), '', ['response'=>409,'back_link'=>true]);
        delete_transient(self::preview_key());
        wp_safe_redirect(add_query_arg(['page'=>self::SLUG,'rolled_back'=>$rolled['id']], admin_url('admin.php'))); exit;
    }

    public function delete_action() {
        if (!current_user_can('unfiltered_html') || !current_user_can('manage_options')) wp_die('权限不足。', '', ['response'=>403]);
        $target = isset($_POST['release_id']) && is_string($_POST['release_id']) ? wp_unslash($_POST['release_id']) : '';
        $expected = isset($_POST['expected_head']) && is_string($_POST['expected_head']) ? wp_unslash($_POST['expected_head']) : '';
        check_admin_referer('vela_site_release_delete_' . $target . '_' . $expected);
        $deleted = self::delete_record($target, $expected);
        if (is_wp_error($deleted)) wp_die(esc_html($deleted->get_error_message()), '', ['response'=>409,'back_link'=>true]);
        wp_safe_redirect(add_query_arg(['page'=>self::SLUG,'deleted'=>'1'], admin_url('admin.php'))); exit;
    }

    public function clear_action() {
        if (!current_user_can('unfiltered_html')) wp_die('权限不足。', '', ['response'=>403]);
        check_admin_referer('vela_site_release_clear');
        delete_transient(self::preview_key());
        wp_safe_redirect(add_query_arg('page', self::SLUG, admin_url('admin.php'))); exit;
    }

    /** Remove one old manifest, reconnect its child, and clean only unreferenced snapshots. */
    public static function delete_record($target, $expected_head = null) {
        return Vela_Code_Releases::with_write_lock(function () use ($target, $expected_head) {
            return self::delete_locked($target, $expected_head);
        });
    }

    private static function delete_locked($target, $expected_head) {
        if (!current_user_can('unfiltered_html') || !current_user_can('manage_options')) {
            return new WP_Error('release_permission', '您无权删除发布历史。');
        }
        $head = self::head_id(true);
        if ($expected_head !== null && $expected_head !== $head) {
            return new WP_Error('release_conflict', '正式 Release 已变化，请刷新后重新确认删除。');
        }
        if (!is_string($target) || !preg_match('/^[a-f0-9]{32}$/D', $target)) {
            return new WP_Error('release_target', '请选择一条有效的发布历史。');
        }
        if ($target === $head) return new WP_Error('release_target', '当前正式版本不能删除。');

        $cursor = $head; $child = ''; $seen = []; $target_record = false;
        while ($cursor !== '') {
            if (isset($seen[$cursor])) return new WP_Error('release_integrity', '发布历史链存在循环，已停止删除。');
            $seen[$cursor] = true;
            $record = self::record($cursor);
            if (!$record) return new WP_Error('release_integrity', '发布历史链缺失或校验失败，已停止删除。');
            if ($cursor === $target) { $target_record = $record; break; }
            $child = $cursor;
            $cursor = is_string($record['parent'] ?? null) ? $record['parent'] : '';
        }
        if (!$target_record) return new WP_Error('release_target', '所选发布历史不在当前链中。');
        if (($target_record['kind'] ?? '') === 'baseline') {
            return new WP_Error('release_target', '发布前基线不可删除；它保留着回滚到联合发布前代码的基准。');
        }

        $child_record = false; $updated_child = false;
        if ($child !== '') {
            $child_record = self::record($child);
            if (!$child_record || ($child_record['parent'] ?? null) !== $target) {
                return new WP_Error('release_integrity', '发布历史链不一致，已停止删除。');
            }
            $updated_child = $child_record;
            $updated_child['parent'] = is_string($target_record['parent'] ?? null) ? $target_record['parent'] : '';
            $updated_child['checksum'] = self::checksum($updated_child);
            if (!Vela_Code_Releases::compare_option(self::record_key($child), $child_record, $updated_child, false)) {
                return new WP_Error('release_write_failed', '发布历史连接更新失败，未删除记录。');
            }
        }

        $target_key = self::record_key($target);
        if (get_option($target_key, false) !== $target_record) {
            if ($updated_child) Vela_Code_Releases::compare_option(self::record_key($child), $updated_child, $child_record, false);
            return new WP_Error('release_conflict', '发布历史已变化，请刷新后重试。');
        }
        delete_option($target_key);
        if (get_option($target_key, false) !== false) {
            if ($updated_child) Vela_Code_Releases::compare_option(self::record_key($child), $updated_child, $child_record, false);
            return new WP_Error('release_write_failed', '发布历史删除失败，未改变正式版本。');
        }

        self::$active_loaded = false;
        self::$active_record_cache = false;
        self::cleanup_deleted_record($target_record);
        return true;
    }

    private static function cleanup_deleted_record(array $record) {
        $used = []; $cursor = self::head_id(true); $seen = [];
        for ($i = 0; $cursor !== '' && $i < 10000; $i++) {
            if (isset($seen[$cursor])) break;
            $seen[$cursor] = true;
            $current = self::record($cursor);
            if (!$current) break;
            foreach (array_merge(array_values($current['refs']), array_values($current['baselines'])) as $ref) {
                if (is_string($ref) && $ref !== '') $used[$ref] = true;
            }
            $cursor = is_string($current['parent'] ?? null) ? $current['parent'] : '';
        }
        if (class_exists('Vela_Code_Restore')) {
            $checkpoint_refs = Vela_Code_Restore::referenced_snapshots();
            if (!is_wp_error($checkpoint_refs)) foreach (array_keys($checkpoint_refs) as $ref) $used[$ref] = true;
        }
        $refs = array_unique(array_merge(array_values($record['refs']), array_values($record['baselines'])));
        foreach ($refs as $ref) {
            if (!is_string($ref) || $ref === '' || isset($used[$ref])) continue;
            if (self::resource_state_uses($record, $ref)) continue;
            $pin_key = self::PIN_PREFIX . $ref;
            if (get_option($pin_key, false) === '1') delete_option($pin_key);
            $snapshot_key = Vela_Code_Releases::PREFIX . 'snapshot_' . $ref;
            $snapshot = get_option($snapshot_key, false);
            if (is_array($snapshot)) delete_option($snapshot_key);
        }
    }

    private static function resource_state_uses(array $record, $ref) {
        $resources = array_unique(array_merge(array_keys($record['refs']), array_keys($record['baselines'])));
        foreach ($resources as $resource) {
            if (!Vela_Code_Releases::resource_valid($resource)) continue;
            $state = Vela_Code_Releases::state($resource, Vela_Code_Releases::fallback($resource));
            $refs = array_merge([$state['draft'] ?? '', $state['live'] ?? ''], is_array($state['history'] ?? null) ? $state['history'] : []);
            if (in_array($ref, $refs, true)) return true;
        }
        return false;
    }

    private static function safe_excerpt($value, $limit) {
        if (strlen($value) <= $limit) return $value;
        $value = substr($value, 0, $limit);
        while ($value !== '' && !preg_match('//u', $value)) $value = substr($value, 0, -1);
        return $value;
    }

    /** Single-span byte diff with bounded, escaped output. */
    private static function diff_html($before, $after) {
        $before = (string) $before; $after = (string) $after;
        if ($before === $after) return '<em>无变化</em>';
        $a = strlen($before); $b = strlen($after); $prefix = 0;
        while ($prefix < min($a, $b) && $before[$prefix] === $after[$prefix]) $prefix++;
        while ($prefix > 0 && (($prefix < $a && (ord($before[$prefix]) & 0xc0) === 0x80)
            || ($prefix < $b && (ord($after[$prefix]) & 0xc0) === 0x80))) $prefix--;
        $suffix = 0; $overlap = min($a - $prefix, $b - $prefix);
        while ($suffix < $overlap && $before[$a - $suffix - 1] === $after[$b - $suffix - 1]) $suffix++;
        while ($suffix > 0 && (((ord($before[$a - $suffix]) & 0xc0) === 0x80)
            || ((ord($after[$b - $suffix]) & 0xc0) === 0x80))) $suffix--;
        $context = max(0, $prefix - 240);
        while ($context > 0 && (ord($before[$context]) & 0xc0) === 0x80) $context--;
        $start = substr($before, $context, $prefix - $context);
        $old = self::safe_excerpt(substr($before, $prefix, max(0, $a - $prefix - $suffix)), 2048);
        $new = self::safe_excerpt(substr($after, $prefix, max(0, $b - $prefix - $suffix)), 2048);
        $end = $suffix ? self::safe_excerpt(substr($before, $a - $suffix, min(240, $suffix)), 240) : '';
        $html = '<pre class="vela-diff"><code>' . esc_html($start);
        if ($a - $prefix - $suffix) $html .= '<del>' . esc_html($old) . (strlen($old) < $a - $prefix - $suffix ? ' …[截断]' : '') . '</del>';
        if ($b - $prefix - $suffix) $html .= '<ins>' . esc_html($new) . (strlen($new) < $b - $prefix - $suffix ? ' …[截断]' : '') . '</ins>';
        return $html . esc_html($end) . '</code></pre>';
    }

    private static function render_preview(array $draft) {
        echo '<div class="ss-notice ss-notice--warning" role="status"><p><strong>预览与依赖检查</strong>：发布只会切换清单中的代码引用；正文、WordPress 菜单、媒体、SEO 数据与服务端设置不在组内。</p></div>';
        echo '<p>基于 Release ' . esc_html($draft['head'] ?: '首次发布') . ' 创建。发布时会再次校验修订号和草稿快照。</p>';
        $dependencies = self::dependency_check($draft['items']);
        if ($dependencies) {
            echo '<div class="ss-notice ss-notice--info" role="status"><p><strong>依赖检查</strong></p><ul>';
            foreach ($dependencies as $label) echo '<li>' . esc_html($label) . '</li>';
            echo '</ul></div>';
        } else echo '<p>未识别到需额外核对的模板数据、菜单或绝对外链变量；主题和 WordPress 内容仍独立于本组。</p>';

        echo '<div class="vela-release-actions"><a class="button" target="_blank" rel="noopener noreferrer" href="' . esc_url(self::preview_url($draft, home_url('/'))) . '">整组预览首页</a>';
        foreach ($draft['items'] as $resource=>$item) {
            $url = strpos($resource, 'page_') === 0 ? get_preview_post_link((int) substr($resource, 5))
                : (strpos($resource, 'content_') === 0 ? get_post_type_archive_link(Vela_Content::post_type(substr($resource, 8))) : '');
            if ($url) echo '<a class="button" target="_blank" rel="noopener noreferrer" href="' . esc_url(self::preview_url($draft, $url)) . '">预览 ' . esc_html(self::resource_label($resource)) . '</a>';
        }
        echo '</div><p class="ss-field-help">每个预览网址都会同时应用本组草稿。仅当前登录账号可查看，有效期一小时；正文、菜单和媒体仍读取当前数据。</p>';
        foreach ($draft['items'] as $resource => $item) {
            $fallback = Vela_Code_Releases::fallback($resource);
            $old_ref = self::live_ref($resource, $item['live_ref']);
            $old_snapshot = $old_ref !== '' ? Vela_Code_Releases::snapshot($old_ref) : false;
            $new_snapshot = Vela_Code_Releases::snapshot($item['draft_ref']);
            $before = is_array($old_snapshot['data'] ?? null) ? $old_snapshot['data'] : $fallback;
            $after = is_array($new_snapshot['data'] ?? null) ? $new_snapshot['data'] : [];
            self::render_item_diff(self::resource_label($resource), $before, $after);
        }
        $token = $draft['token'];
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('vela_site_release_publish_' . $token);
        echo '<input type="hidden" name="action" value="vela_site_release_publish"><input type="hidden" name="preview_token" value="' . esc_attr($token) . '">';
        submit_button('发布此组代码'); echo '</form> ';
        echo '<form style="display:inline" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('vela_site_release_clear'); echo '<input type="hidden" name="action" value="vela_site_release_clear">';
        echo '<button class="button">取消预览</button></form>';
    }

    public static function render_item_diff($label, array $before, array $after) {
        echo '<section class="ss-card vela-release-card"><h3>' . esc_html($label) . '</h3>';
        $changed = false;
        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $field) {
            $old = $before[$field] ?? ''; $new = $after[$field] ?? '';
            if (!is_string($old) || !is_string($new) || $old === $new) continue;
            $changed = true;
            echo '<h4>' . esc_html($field) . ' · ' . esc_html((string)strlen($old)) . ' → ' . esc_html((string)strlen($new)) . ' 字节</h4>';
            echo self::diff_html($old, $new);
        }
        if (!$changed) echo '<p>代码与当前正式版本一致。</p>';
        echo '</section>';
    }

    private static function render_rollback($target, $review = '') {
        $current = self::active_record(); $record = self::record($target);
        $review = $current && $record ? Vela_Release_History::review_for($target, $review, $current['id']) : '';
        if ($review === '') {
            echo '<div class="ss-notice ss-notice--error" role="alert"><p>回滚目标不可用，请从当前历史中重新选择。</p></div>'; return;
        }
        $refs = $current['baselines'];
        foreach ($record['refs'] as $resource=>$ref) $refs[$resource] = $ref;
        if (!self::refs_valid($refs) || !self::refs_valid($current['refs'])) {
            echo '<div class="ss-notice ss-notice--error" role="alert"><p>回滚所需快照缺失，已停止操作。</p></div>'; return;
        }
        foreach ($refs as $resource=>$ref) if (!Vela_Code_Releases::allowed($resource, true)) {
            echo '<div class="ss-notice ss-notice--error" role="alert"><p>当前账号无权回滚组内所有资源。</p></div>'; return;
        }
        echo '<section class="ss-card vela-release-card"><h2>回滚差异确认</h2><p>以下代码将恢复到所选版本。此后才加入联合发布的资源恢复到加入前的代码；现有草稿保留。</p>';
        foreach ($refs as $resource=>$ref) {
            $before = Vela_Code_Releases::snapshot($current['refs'][$resource]);
            $after = Vela_Code_Releases::snapshot($ref);
            if ($before['data'] !== $after['data']) self::render_item_diff(self::resource_label($resource), $before['data'], $after['data']);
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('vela_site_release_rollback_' . $target . '_' . $current['id']);
        echo '<input type="hidden" name="action" value="vela_site_release_rollback"><input type="hidden" name="release_id" value="' . esc_attr($target) . '"><input type="hidden" name="expected_head" value="' . esc_attr($current['id']) . '">';
        echo '<input type="hidden" name="history_review" value="' . esc_attr($review) . '">';
        echo '<div class="vela-release-actions"><button class="ss-button-danger">确认整组回滚</button><a class="button" href="' . esc_url(add_query_arg(['page'=>self::SLUG], admin_url('admin.php'))) . '">取消回滚</a></div></form></section>';
    }

    private static function history() {
        $records = []; $cursor = self::head_id(); $seen = [];
        for ($i = 0; $cursor !== '' && $i < self::HISTORY_LIMIT; $i++) {
            if (isset($seen[$cursor])) break;
            $seen[$cursor] = true; $record = self::record($cursor);
            if (!$record) break;
            $records[] = $record;
            $cursor = is_string($record['parent'] ?? null) ? $record['parent'] : '';
        }
        return $records;
    }

    public function render() {
        if (!current_user_can('unfiltered_html')) wp_die('权限不足。', '', ['response'=>403]);
        Vela_Admin_UI::head(); Vela_Admin_UI::open();
        Vela_Admin_UI::page_header('联合发布', '把页面与模板代码作为一组预览、发布和回滚。');
        Vela_Admin_UI::content_open('vela-release-shell');
        $storage = isset($_GET['tab']) && $_GET['tab'] === 'storage';
        $backup = isset($_GET['tab']) && $_GET['tab'] === 'backup';
        $content_backup = isset($_GET['tab']) && $_GET['tab'] === 'content-backup';
        echo '<nav class="vela-release-actions" aria-label="联合发布栏目"><a class="button"' . (!$storage && !$backup && !$content_backup ? ' aria-current="page"' : '') . ' href="' . esc_url(add_query_arg(['page'=>self::SLUG], admin_url('admin.php'))) . '">发布与历史</a>';
        if (current_user_can('manage_options')) echo '<a class="button"' . ($storage ? ' aria-current="page"' : '') . ' href="' . esc_url(add_query_arg(['page'=>self::SLUG,'tab'=>'storage'], admin_url('admin.php'))) . '">存储概览</a>';
        if (current_user_can('manage_options')) echo '<a class="button"' . ($backup ? ' aria-current="page"' : '') . ' href="' . esc_url(add_query_arg(['page'=>self::SLUG,'tab'=>'backup'], admin_url('admin.php'))) . '">代码备份</a>';
        if (current_user_can('manage_options')) echo '<a class="button"' . ($content_backup ? ' aria-current="page"' : '') . ' href="' . esc_url(add_query_arg(['page'=>self::SLUG,'tab'=>'content-backup'], admin_url('admin.php'))) . '">内容备份</a>';
        echo '</nav>';
        if ($storage) { Vela_Release_History::render_storage(); Vela_Admin_UI::content_close(); Vela_Admin_UI::close(); return; }
        if ($backup) { Vela_Code_Backup_Admin::render_panel(); Vela_Admin_UI::content_close(); Vela_Admin_UI::close(); return; }
        if ($content_backup) { Vela_Content_Backup_Admin::render_panel(); Vela_Admin_UI::content_close(); Vela_Admin_UI::close(); return; }
        if (!empty($_GET['published'])) echo '<div class="ss-notice ss-notice--success" role="status"><p>Site Release 已发布。</p></div>';
        if (!empty($_GET['rolled_back'])) echo '<div class="ss-notice ss-notice--success" role="status"><p>Site Release 已回滚。</p></div>';
        if (!empty($_GET['deleted'])) echo '<div class="ss-notice ss-notice--success" role="status"><p>发布历史已删除；当前正式版本和代码未改变。</p></div>';
        $head = self::head_id(); $active = $head !== '' ? self::record($head) : false;
        echo '<section class="ss-card vela-release-card"><h2>当前正式 Release</h2>';
        echo $active ? '<p>' . esc_html($active['created_at'] . ' · 管理 ' . count($active['refs']) . ' 项代码 · ' . substr($head,0,8)) . '</p>' : '<p>尚无联合发布记录。当前网站使用各资源自己的正式版本。</p>';
        echo '<p>选择已有代码草稿可建立预览清单；发布时以单次原子指针切换整组代码。正文、菜单、媒体、SEO 和站点设置不纳入本功能。</p>';

        $preview = get_transient(self::preview_key()); $show_candidates = true;
        if (isset($_GET['preview'])) {
            $checked = self::checked_preview(is_array($preview) ? ($preview['token'] ?? '') : '');
            if (is_wp_error($checked)) echo '<div class="ss-notice ss-notice--warning" role="status"><p>' . esc_html($checked->get_error_message()) . '</p></div>';
            else { self::render_preview($checked); $show_candidates = false; }
        }
        if ($show_candidates) {
            $page = isset($_GET['resource_page']) && is_scalar($_GET['resource_page']) ? max(1, min(100000, (int) $_GET['resource_page'])) : 1;
            $has_more = false; $candidates = self::candidates($page, $has_more);
            if (!$candidates) echo '<p>当前没有可发布的代码草稿。先到页面、站点模板或内容模板编辑器保存草稿。</p>';
            else {
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'; wp_nonce_field('vela_site_release_prepare');
                echo '<input type="hidden" name="action" value="vela_site_release_prepare"><div class="vela-release-table" tabindex="0" role="region" aria-label="待发布代码草稿"><table class="widefat striped"><thead><tr><th>选择</th><th>资源</th><th>草稿版本</th></tr></thead><tbody>';
                foreach ($candidates as $resource=>$item) {
                    echo '<tr><td><input type="checkbox" name="resources[]" aria-label="选择 ' . esc_attr($item['label']) . '" value="' . esc_attr($resource) . '"></td><td>' . esc_html($item['label']) . '</td>';
                    echo '<td>' . esc_html(Vela_Code_Releases::version_label($item['draft_ref'])) . '</td></tr>';
                }
                echo '</tbody></table></div><p>最多选择 ' . self::RESOURCE_LIMIT . ' 项，先在各编辑器保存代码草稿。</p>'; submit_button('生成组预览与 Diff'); echo '</form>';
            }
            if ($page > 1 || $has_more) echo '<nav class="vela-release-actions" aria-label="页面资源翻页">';
            if ($page > 1) echo '<a class="button" href="' . esc_url(add_query_arg(['page'=>self::SLUG,'resource_page'=>$page-1], admin_url('admin.php'))) . '">上一批页面</a>';
            if ($page > 1 || $has_more) echo '<span>页面每批 50 项 · 第 ' . esc_html((string)$page) . ' 批</span>';
            if ($has_more) echo '<a class="button" href="' . esc_url(add_query_arg(['page'=>self::SLUG,'resource_page'=>$page+1], admin_url('admin.php'))) . '">下一批页面</a>';
            if ($page > 1 || $has_more) echo '</nav>';
        }
        echo '</section>';
        if (isset($_GET['rollback']) && is_string($_GET['rollback'])) self::render_rollback(wp_unslash($_GET['rollback']), isset($_GET['history_review']) && is_string($_GET['history_review']) ? wp_unslash($_GET['history_review']) : (isset($_GET['history_review']) ? 'invalid' : ''));
        echo '<section id="vela-release-history" class="ss-card vela-release-card"><h2>Release 历史与整组回滚</h2>';
        $history_page = Vela_Release_History::page(isset($_GET['history_cursor']) && is_string($_GET['history_cursor']) ? wp_unslash($_GET['history_cursor']) : (isset($_GET['history_cursor']) ? 'invalid' : ''));
        if (is_wp_error($history_page)) {
            echo '<p role="alert">' . esc_html($history_page->get_error_message()) . '</p><p><a class="button" href="' . esc_url(add_query_arg(['page'=>self::SLUG], admin_url('admin.php'))) . '">返回最近记录</a></p>';
            echo '</section>'; Vela_Admin_UI::content_close(); Vela_Admin_UI::close(); return;
        }
        $history = $history_page['records'];
        if (!$history) echo '<p>联合发布成功后，Release 会在这里每页显示 20 条。</p>';
        else echo '<p>第 ' . esc_html((string)($history_page['offset']+1)) . '–' . esc_html((string)($history_page['offset']+count($history))) . ' 条 · 每页 20 条。历史默认完整保留；可删除单条旧记录，当前正式版本和发布前基线不可删除。</p>';
        $can_delete = current_user_can('manage_options');
        foreach ($history as $record) {
            $kind = ['baseline'=>'发布前基线','group'=>'联合发布','rollback'=>'整组回滚'][$record['kind']];
            echo '<div class="vela-release-history"><strong>' . esc_html($kind . ' · ' . $record['created_at'] . ' · ' . count($record['resources']) . ' 项变更') . '</strong> <code>' . esc_html(substr($record['id'],0,8)) . '</code>';
            echo '<p>' . esc_html(implode('、', array_map([self::class,'resource_label'], $record['resources']))) . '</p>';
            echo '<div class="vela-release-actions">';
            if ($record['id'] !== $history_page['head']) {
                echo '<a class="button" href="' . esc_url(add_query_arg(['page'=>self::SLUG,'rollback'=>$record['id'],'history_review'=>$history_page['reviews'][$record['id']]], admin_url('admin.php'))) . '">查看回滚差异</a>';
            } else echo '<span>当前正式版本</span>';
            if ($can_delete && $record['id'] !== $history_page['head'] && $record['kind'] !== 'baseline') {
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" onsubmit="return confirm(\'删除这条发布历史？当前正式版本和代码不会改变；仅清理此记录及不再被引用的快照。\')">';
                echo '<input type="hidden" name="action" value="vela_site_release_delete"><input type="hidden" name="release_id" value="' . esc_attr($record['id']) . '"><input type="hidden" name="expected_head" value="' . esc_attr($history_page['head']) . '">';
                wp_nonce_field('vela_site_release_delete_' . $record['id'] . '_' . $history_page['head']);
                echo '<button class="button button-link-delete" type="submit">删除</button></form>';
            }
            if ($record['kind'] === 'baseline') echo '<span class="ss-field-help">发布前基线不可删除</span>';
            echo '</div>';
            echo '</div>';
        }
        if ($history_page['warning'] !== '') echo '<p role="alert">' . esc_html($history_page['warning']) . '</p>';
        if ($history_page['offset'] > 0 || $history_page['next'] !== '') {
            echo '<nav class="vela-release-actions" aria-label="发布历史翻页">';
            if ($history_page['offset'] > 0) echo '<a class="button" href="' . esc_url(add_query_arg(['page'=>self::SLUG], admin_url('admin.php'))) . '">返回最近记录</a>';
            if ($history_page['next'] !== '') echo '<a class="button" href="' . esc_url(add_query_arg(['page'=>self::SLUG,'history_cursor'=>$history_page['next']], admin_url('admin.php'))) . '">更早 20 条</a>';
            echo '</nav>';
        }
        echo '</section>'; Vela_Admin_UI::content_close(); Vela_Admin_UI::close();
    }
}
