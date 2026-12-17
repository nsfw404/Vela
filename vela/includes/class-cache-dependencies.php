<?php
if (!defined('ABSPATH')) exit;

/** Content-type epochs cover result membership, including empty queries and future posts. */
final class Vela_Cache_Dependencies {
    const PREFIX = 'vela_cache_content_';
    const LIMIT = 32;
    const SCOPE_LIMIT = 65;
    private static $tokens = [];
    private static $posts = [];
    private static $queries = [];
    private static $reasons = [];
    private static $contract = false;
    private static $error = false;
    private static $active = false;
    private static $navigation = 0;
    private static $bypass = '';
    private static $observed_filters = [];
    private static $short_circuit = false;

    /** Filters can change the data source without changing the declared post_type. */
    public static function query_filter_hooks() {
        return ['posts_pre_query', 'posts_search', 'posts_search_orderby', 'posts_where', 'posts_join',
            'posts_where_paged', 'posts_groupby', 'posts_join_paged', 'posts_orderby', 'posts_distinct',
            'post_limits', 'posts_fields', 'posts_clauses', 'posts_where_request', 'posts_groupby_request',
            'posts_join_request', 'posts_orderby_request', 'posts_distinct_request', 'posts_fields_request',
            'post_limits_request', 'posts_clauses_request', 'posts_selection', 'posts_request', 'posts_request_ids',
            'split_the_query', 'posts_results', 'the_posts', 'found_posts_query', 'found_posts'];
    }

    public function __construct() {
        add_action('pre_get_posts', [__CLASS__, 'observe_query'], -9999);
        add_action('pre_get_posts', [__CLASS__, 'verify_query'], PHP_INT_MAX);
        add_filter('posts_pre_query', [__CLASS__, 'query_result'], PHP_INT_MAX, 2);
        add_filter('posts_request', [__CLASS__, 'query_sql'], PHP_INT_MAX, 2);
        add_filter('posts_request_ids', [__CLASS__, 'query_sql'], PHP_INT_MAX, 2);
        add_filter('the_posts', [__CLASS__, 'query_posts'], PHP_INT_MAX, 2);
        add_filter('wp_nav_menu_objects', [__CLASS__, 'menu_objects'], PHP_INT_MAX, 2);
        add_filter('wp_nav_menu_args', [__CLASS__, 'menu_args'], PHP_INT_MAX);
        add_action('post_updated', [__CLASS__, 'post_updated'], 10, 3);
        add_action('deleted_post', [__CLASS__, 'deleted_post'], 10, 2);
        // User names and URLs can appear in templates and structured data.
        add_action('profile_update', ['Vela_Page_Cache', 'invalidate']);
        add_action('deleted_user', ['Vela_Page_Cache', 'invalidate']);
    }

    private static function active() {
        if (self::$active) return true;
        if (empty(Vela_Page_Cache::settings()['enabled']) || (class_exists('Vela_Features') && !Vela_Features::on('page_cache')) || is_admin() || wp_doing_ajax() || wp_doing_cron() || is_user_logged_in()) return false;
        self::$active = true;
        self::remember('all');
        return true;
    }

    /** Legacy broad API. Must run before consuming the post, its fields or its metadata. */
    public static function depend_on_post($id) {
        if (!self::active()) return;
        if (!is_int($id) || $id < 1) { self::conservative('invalid-post'); return; }
        // Missing IDs can become real posts later; never drop the dependency.
        $post = get_post($id);
        if (!$post) { self::conservative('missing-post'); return; }
        if (count(self::$posts) >= self::LIMIT && !isset(self::$posts[$id])) { self::conservative('graph-limit'); return; }
        self::$posts[$id] = true;
        self::depend_on_query([$post->post_type]);
    }

    /** A fixed ID read only. Lists must separately declare their entire query candidate set. */
    public static function depend_on_reference($id) {
        if (!self::active()) return;
        if (!is_int($id) || $id < 1) { self::conservative('invalid-post'); return; }
        $settings = Vela_Page_Cache::settings();
        if (empty($settings['content_dependencies']) || empty($settings['reference_dependencies'])) { self::depend_on_post($id); return; }
        if (count(self::$posts) >= self::LIMIT && !isset(self::$posts[$id])) { self::conservative('graph-limit'); return; }
        self::$posts[$id] = true;
        // Even a missing fixed ID is covered: insertion/deletion rotates this ID's epoch.
        self::remember('post_' . $id);
    }

    /** Declare the entire candidate set BEFORE a query, not only the returned IDs. */
    public static function depend_on_query($types) {
        if (!self::active()) return;
        if (is_string($types)) $types = [$types];
        if (!is_array($types) || !$types || count($types) > self::LIMIT) { self::conservative('invalid-query'); return; }
        foreach ($types as $type) {
            if (!is_string($type) || !preg_match('/^[a-z0-9_-]{1,20}$/D', $type) || !post_type_exists($type)) {
                self::conservative('unknown-query'); return;
            }
            if (count(self::$queries) >= self::LIMIT && !isset(self::$queries[$type])) { self::conservative('graph-limit'); return; }
            self::$queries[$type] = true;
            self::remember('type_' . $type);
        }
    }

    /** Unknown relationships widen this request permanently; later declarations cannot undo it. */
    public static function conservative($reason = 'extension') {
        if (!self::active()) return;
        $allowed = ['extension','invalid-post','missing-post','invalid-query','unknown-query','untracked-query','navigation','graph-limit'];
        $reason = in_array($reason, $allowed, true) ? $reason : 'extension';
        self::$reasons[$reason] = true;
    }

    /** External/time-sensitive data must bypass, rather than merely widening content epochs. */
    public static function bypass($reason = 'external-data') {
        if (!self::active() || self::$bypass !== '') return;
        self::$bypass = in_array($reason, ['external-data','query-short-circuit','query-extension','query-random'], true) ? $reason : 'external-data';
    }

    /** Presence is deliberately conservative: a registered filter may be a no-op for this route. */
    private static function query_extensions() {
        global $wp_filter;
        $found = [];
        foreach (self::query_filter_hooks() as $hook) {
            if (has_filter($hook) === false) continue;
            $callbacks = isset($wp_filter[$hook]) && is_object($wp_filter[$hook]) ? ($wp_filter[$hook]->callbacks ?? null) : null;
            // Unknown registries are never treated as an empty list.
            if (!is_array($callbacks)) { $found[] = $hook; continue; }
            foreach ($callbacks as $priority) {
                if (!is_array($priority)) { $found[] = $hook; break; }
                foreach ($priority as $callback) {
                    $function = is_array($callback) ? ($callback['function'] ?? null) : null;
                    $own = ($hook === 'posts_pre_query' && $function === [__CLASS__, 'query_result'])
                        || (in_array($hook, ['posts_request','posts_request_ids'], true) && $function === [__CLASS__, 'query_sql'])
                        || ($hook === 'the_posts' && $function === [__CLASS__, 'query_posts']);
                    if (!$own) { $found[] = $hook; break 2; }
                }
            }
        }
        return $found;
    }

    /** Separate from the content graph: audit all listed SQL/result providers for this route. */
    private static function query_contract(array $hooks) {
        return apply_filters('vela_page_cache_query_contract', false, (int) get_queried_object_id(), $hooks) === true;
    }

    private static function observe_filters() {
        self::$observed_filters = array_values(array_unique(array_merge(self::$observed_filters, self::query_extensions())));
    }

    /** Recheck at lookup and response, including callbacks registered during rendering. */
    public static function request_bypass() {
        if (self::$bypass !== '') return self::$bypass;
        $hooks = self::query_manifest()['hooks'];
        if ($hooks && !self::query_contract($hooks)) {
            $reason = self::$short_circuit ? 'query-short-circuit' : 'query-extension';
            self::bypass($reason);
            return $reason;
        }
        return '';
    }

    /** Persist providers encountered only during rendering: they will not run again on HIT. */
    public static function query_manifest() {
        return ['hooks'=>array_values(array_unique(array_merge(self::$observed_filters, self::query_extensions(), self::$short_circuit ? ['posts_pre_query'] : []))),
            'short_circuit'=>self::$short_circuit];
    }

    public static function query_matches($manifest) {
        if (self::$bypass !== '' || !is_array($manifest) || count($manifest) !== 2
            || !isset($manifest['hooks'], $manifest['short_circuit']) || !is_array($manifest['hooks']) || !is_bool($manifest['short_circuit'])
            || count($manifest['hooks']) > count(self::query_filter_hooks())) return false;
        $seen = [];
        foreach ($manifest['hooks'] as $key=>$hook) {
            if (!is_int($key) || $key !== count($seen) || !is_string($hook) || !in_array($hook, self::query_filter_hooks(), true) || isset($seen[$hook])) return false;
            $seen[$hook] = true;
        }
        if ($manifest['short_circuit'] && !isset($seen['posts_pre_query'])) return false;
        $hooks = array_values(array_unique(array_merge($manifest['hooks'], self::query_manifest()['hooks'])));
        return !$hooks || self::query_contract($hooks);
    }

    /** A non-null result, even an empty array, replaces WordPress's normal data source. */
    public static function query_result($posts, $query) {
        if (self::active() && $posts !== null) {
            self::$short_circuit = true;
            self::observe_filters();
        }
        self::verify_query($query);
        if (isset($query->request)) self::query_sql($query->request, $query);
        return $posts;
    }

    /** Check the completed query too, without changing any result or enabling suppressed filters. */
    public static function query_posts($posts, $query) {
        self::verify_query($query);
        if (isset($query->request)) self::query_sql($query->request, $query);
        return $posts;
    }

    /** Inspect final SQL too: an SQL filter may introduce randomness after pre_get_posts. */
    public static function query_sql($sql, $query) {
        if (self::active()) {
            self::observe_filters();
            if (is_string($sql) && preg_match('/\bRAND\s*(?:\/\*[\s\S]*?\*\/\s*)*\(/i', $sql)) self::bypass('query-random');
        }
        return $sql;
    }

    private static function random_query($query) {
        $orderby = $query->get('orderby');
        $parts = is_array($orderby) ? array_keys($orderby) : [$orderby];
        foreach ($parts as $part) if (is_string($part) && preg_match('/\brand(?:\s*\(|\s|,|$)/i', $part)) { self::bypass('query-random'); return; }
    }

    public static function observe_query($query) {
        if (!self::active()) return;
        self::random_query($query);
        // Main-query membership and any filters are covered by the default broad epoch.
        // A complete contract also accepts responsibility for its main-query customizations.
        if ($query->is_main_query()) return;
        // Explicit opt-in is separate from post_type: arbitrary SQL filters may join other data.
        $types = $query->get('vela_cache_dependency_types');
        // Only core navigation candidate types are adopted within our synchronous renderer.
        // An unrelated query started by a filter still forces the normal broad fallback.
        if (!$types && self::$navigation && in_array($query->get('post_type'), ['page', 'nav_menu_item'], true)) {
            $types = [$query->get('post_type')];
            $query->set('vela_cache_dependency_types', $types);
        }
        if ($types) self::depend_on_query($types);
        else self::conservative('untracked-query');
    }

    public static function begin() {
        if (!self::active()) return;
        self::$contract = !empty(Vela_Page_Cache::settings()['content_dependencies']) && apply_filters('vela_page_cache_content_contract', false, get_queried_object_id()) === true;
        if (is_singular()) self::depend_on_reference((int) get_queried_object_id());
        else {
            global $wp_query;
            $types = is_object($wp_query) && method_exists($wp_query, 'get') ? $wp_query->get('post_type') : '';
            self::depend_on_query($types ?: 'post');
            $blog_id = is_home() ? (int) get_option('page_for_posts') : 0;
            if ($blog_id > 0) self::depend_on_post($blog_id);
        }
    }

    /** Internal native renderer: always include fallback page membership, even if empty. */
    public static function navigation(callable $render, $menu = true) {
        if (!self::active()) return $render();
        self::depend_on_query($menu ? ['page', 'nav_menu_item'] : ['page']);
        self::$navigation++;
        try { return $render(); }
        finally { self::$navigation--; }
    }

    /** Menu assignment/taxonomy edits use structural invalidation; linked posts need type edges. */
    public static function menu_args($args) {
        if (!self::$navigation || !self::active()) return $args;
        $walker = $args['walker'] ?? null;
        if ($walker && (!is_object($walker) || get_class($walker) !== 'Walker_Nav_Menu')) self::conservative('navigation');
        if (!empty($args['fallback_cb']) && $args['fallback_cb'] !== 'wp_page_menu') self::conservative('navigation');
        return $args;
    }

    public static function menu_objects($items, $args) {
        if (!self::$navigation || !self::active()) return $items;
        if (!empty($args->walker) && (!is_object($args->walker) || get_class($args->walker) !== 'Walker_Nav_Menu')) self::conservative('navigation');
        if (!is_array($items)) { self::conservative('navigation'); return $items; }
        foreach ($items as $item) {
            if (!is_object($item) || !isset($item->type)) { self::conservative('navigation'); continue; }
            if ($item->type === 'post_type') self::depend_on_post((int) ($item->object_id ?? 0));
            elseif ($item->type === 'post_type_archive') self::depend_on_query($item->object ?? '');
            elseif (!in_array($item->type, ['custom', 'taxonomy'], true)) self::conservative('navigation');
        }
        return $items;
    }

    public static function verify_query($query) {
        if (!self::active()) return;
        self::random_query($query);
        self::observe_filters();
        if ($query->is_main_query()) return;
        $declared = $query->get('vela_cache_dependency_types');
        $actual = $query->get('post_type');
        if (!$declared || !$actual || (!is_array($declared) && !is_string($declared))
            || (!is_array($actual) && !is_string($actual))) { self::conservative('untracked-query'); return; }
        foreach (array_merge((array) $declared, (array) $actual) as $type) if (!is_string($type)) { self::conservative('invalid-query'); return; }
        if (array_diff((array) $actual, (array) $declared)) self::conservative('untracked-query');
        else self::depend_on_query($declared);
    }

    private static function remember($scope) {
        if (array_key_exists($scope, self::$tokens)) return;
        if (count(self::$tokens) >= self::SCOPE_LIMIT) { self::conservative('graph-limit'); return; }
        $values = self::read([$scope]);
        if ($values === false) { self::$error = true; return; }
        self::$tokens[$scope] = $values[$scope];
    }

    /** Fresh SQL avoids stale persistent object caches and negative option-cache entries. */
    private static function read(array $scopes) {
        global $wpdb;
        if (!$scopes || count($scopes) > self::SCOPE_LIMIT) return false;
        $names = [];
        foreach ($scopes as $scope) {
            if (!is_string($scope) || !preg_match('/^(?:all|type_[a-z0-9_-]{1,20}|post_[1-9][0-9]{0,18})$/D', $scope)) return false;
            $name = self::PREFIX . $scope;
            // Internal epochs must not be supplied by runtime option filters.
            foreach (['pre_option', 'pre_option_' . $name, 'option_' . $name, 'default_option_' . $name] as $hook) if (has_filter($hook) !== false) return false;
            $names[$scope] = $name;
        }
        $sql = 'SELECT option_name, option_value FROM ' . $wpdb->options . ' WHERE option_name IN (' . implode(',', array_fill(0, count($names), '%s')) . ')';
        $rows = $wpdb->get_results($wpdb->prepare($sql, array_values($names)), ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error !== '') return false;
        $values = array_fill_keys($scopes, '0');
        foreach ($rows as $row) {
            $scope = array_search($row['option_name'], $names, true);
            if ($scope === false || !is_string($row['option_value']) || !preg_match('/^[a-f0-9]{64}$/D', $row['option_value'])) return false;
            $values[$scope] = $row['option_value'];
        }
        return $values;
    }

    public static function manifest() {
        $enabled = !empty(Vela_Page_Cache::settings()['content_dependencies']);
        $broad = !$enabled || !self::$contract || self::$reasons;
        return ['mode'=>$broad ? 'conservative' : 'declared',
            'tokens'=>$broad ? array_intersect_key(self::$tokens, ['all'=>true]) : array_diff_key(self::$tokens, ['all'=>true]),
            'posts'=>array_keys(self::$posts), 'queries'=>array_keys(self::$queries),
            'reasons'=>array_merge($enabled && self::$contract ? [] : ['undeclared'], array_keys(self::$reasons))];
    }

    public static function matches($manifest) {
        if (self::$error || !is_array($manifest) || !isset($manifest['mode'], $manifest['tokens'], $manifest['posts'], $manifest['queries'], $manifest['reasons'])) return false;
        if (!in_array($manifest['mode'], ['conservative','declared'], true) || !is_array($manifest['tokens']) || !$manifest['tokens'] || count($manifest['tokens']) >= self::SCOPE_LIMIT) return false;
        foreach (['posts','queries','reasons'] as $field) if (!is_array($manifest[$field]) || count($manifest[$field]) > self::LIMIT) return false;
        foreach ($manifest['posts'] as $id) if (!is_int($id) || $id < 1) return false;
        foreach (array_merge($manifest['queries'], $manifest['reasons']) as $value) if (!is_string($value) || !preg_match('/^[a-z0-9_-]{1,32}$/D', $value)) return false;
        $broad = $manifest['mode'] === 'conservative';
        if ($broad ? array_keys($manifest['tokens']) !== ['all'] : isset($manifest['tokens']['all'])) return false;
        foreach ($manifest['tokens'] as $value) if (!is_string($value) || !preg_match('/^(?:0|[a-f0-9]{64})$/D', $value)) return false;
        $needed = self::manifest();
        if (!$broad && empty(Vela_Page_Cache::settings()['reference_dependencies'])) foreach (array_keys($manifest['tokens']) as $scope) if (strpos($scope, 'post_') === 0) return false;
        if (!$broad && ($needed['mode'] !== 'declared' || array_diff_assoc($needed['tokens'], $manifest['tokens']))) return false;
        // Keep the bootstrap-to-output guard even for explicit scopes: no mixed-state render.
        $check = $manifest['tokens'];
        if (isset(self::$tokens['all'])) $check['all'] = self::$tokens['all'];
        $fresh = self::read(array_keys($check));
        if ($fresh === false || array_diff_assoc($check, $fresh)) return false;
        // Broad entries must compare their persisted all-epoch too, not just this request's guard.
        if ($broad && $manifest['tokens']['all'] !== ($fresh['all'] ?? null)) return false;
        return true;
    }

    /** Each hook writes a new epoch; no request coalescing across multiple content mutations. */
    public static function changed($post, $reason = 'content') {
        if (!$post || !is_string($post->post_type) || !preg_match('/^[a-z0-9_-]{1,20}$/D', $post->post_type)) {
            Vela_Page_Cache::invalidate($reason); return;
        }
        $scopes = ['all', 'type_' . $post->post_type];
        // Always rotate the ID epoch, including when a concurrent request has older settings.
        $id = isset($post->ID) && is_numeric($post->ID) ? (int) $post->ID : 0;
        if ($id > 0) $scopes[] = 'post_' . $id;
        foreach ($scopes as $scope) {
            if (!update_option(self::PREFIX . $scope, hash('sha256', wp_generate_uuid4()), false)) {
                self::$error = true;
                Vela_Page_Cache::invalidate('content-epoch-write');
                return;
            }
        }
        if ($id < 1) Vela_Page_Cache::invalidate('content-id-missing');
        Vela_Page_Cache::content_changed($reason, $post->post_type);
    }

    public static function post_updated($id, $after, $before) {
        if ($after->post_type !== $before->post_type) {
            // Old and new type memberships, including dynamic navigation, must both expire.
            Vela_Page_Cache::invalidate('post-type');
        }
    }

    public static function deleted_post($id, $post) {
        // Also expire after deletion: requests may have rendered between before_delete_post and DELETE.
        self::changed($post, 'deleted-post');
    }
}
