<?php
if (!defined('ABSPATH')) exit;

/** Bootstrap-level HTML cache, deliberately separate from host/CDN caches. */
final class Vela_Page_Cache {
    const OPTION = 'vela_page_cache_settings';
    const GENERATION = 'vela_page_cache_generation';
    const MAX_BYTES = 1048576;
    const SCHEMA = 5;
    const MAX_DEPENDENCIES = 32;
    private static $dirty = false;
    private static $invalidated = false;
    private static $dependencies = [];
    private static $dependency_error = '';
    private $key = '';
    private $generation = '';
    private $streamed = false;
    private $started = 0;
    private $queries = 0;
    private $miss_reason = '';

    public static function normalize_path($path) {
        // Percent-encoded UTF-8 hex casing is equivalent; never decode separators.
        return preg_replace_callback('/%[a-f0-9]{2}/i', function ($match) { return strtoupper($match[0]); }, $path);
    }

    public function __construct() {
        // Outer buffer captures the final HTML compatibility / SEO output.
        add_action('template_redirect', [$this, 'start'], -100);
        add_action('admin_menu', [$this, 'menu'], 14);
        add_action('admin_post_vela_cache_save', [$this, 'save']);
        add_action('admin_post_vela_cache_purge', [$this, 'purge']);
        add_action('admin_post_vela_cache_probe', [$this, 'probe']);
        add_action('admin_post_vela_cache_baseline', [$this, 'baseline']);
        add_action('vela_code_published', [__CLASS__, 'code_published']);
        add_action('save_post', [$this, 'post_changed'], 99, 2);
        add_action('transition_post_status', [$this, 'status_changed'], 10, 3);
        foreach (['before_delete_post', 'comment_post', 'edit_comment', 'transition_comment_status', 'delete_comment'] as $hook) add_action($hook, [__CLASS__, 'invalidate']);
        foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $hook) add_action($hook, [$this, 'meta_changed'], 10, 4);
        foreach (['created_term', 'edited_term', 'delete_term', 'set_object_terms', 'wp_update_nav_menu', 'switch_theme'] as $hook) add_action($hook, [__CLASS__, 'invalidate']);
        add_action('updated_option', [$this, 'option_changed'], 10, 3);
        add_action('added_option', [$this, 'option_changed'], 10, 2);
        add_action('deleted_option', [$this, 'option_changed']);
        add_action('upgrader_process_complete', [__CLASS__, 'invalidate']);
    }

    public static function settings() {
        return wp_parse_args((array) get_option(self::OPTION, []), ['enabled'=>false, 'code_dependencies'=>false, 'content_dependencies'=>false, 'reference_dependencies'=>false, 'ttl'=>300, 'bypass_paths'=>'']);
    }

    public static function detected_page_caches() {
        if (class_exists('Vela_Features')) return Vela_Features::cache_providers();
        $active = (array) get_option('active_plugins', []);
        if (function_exists('get_site_option')) $active = array_merge($active, array_keys((array) get_site_option('active_sitewide_plugins', [])));
        $known = ['wp-rocket/wp-rocket.php'=>'WP Rocket','litespeed-cache/litespeed-cache.php'=>'LiteSpeed Cache','wp-super-cache/wp-cache.php'=>'WP Super Cache','w3-total-cache/w3-total-cache.php'=>'W3 Total Cache','wp-fastest-cache/wpFastestCache.php'=>'WP Fastest Cache','cache-enabler/cache-enabler.php'=>'Cache Enabler'];
        return array_values(array_unique(array_intersect_key($known, array_flip($active))));
    }

    public static function invalidate($reason = '') {
        self::$dirty = true;
        if (self::$invalidated) return;
        self::$invalidated = true;
        update_option(self::GENERATION, wp_generate_uuid4(), false);
        // External caches can subscribe; Vela does not claim to purge them.
        do_action('vela_page_cache_invalidated', is_string($reason) ? $reason : 'content');
    }

    public static function code_published($resource) {
        if (empty(self::settings()['code_dependencies']) || $resource === 'site'
            || !Vela_Code_Releases::resource_valid($resource)) { self::invalidate('code-publish'); return; }
        // Each entry checks actual live data before HIT; no reverse index or extra generation writes.
        self::$dirty = true;
        do_action('vela_page_cache_resources_invalidated', [$resource]);
        // Keep the existing external-cache notification; its optional second argument describes scope.
        do_action('vela_page_cache_invalidated', 'code-publish', [$resource]);
    }

    public static function content_changed($reason, $type) {
        self::$dirty = true;
        do_action('vela_page_cache_resources_invalidated', ['query_' . $type]);
        do_action('vela_page_cache_invalidated', $reason, ['query_' . $type]);
    }

    /** Called for every live read, including reads before template_redirect and cross-page reads. */
    public static function track_code($resource, array $data) {
        if (!Vela_Code_Releases::resource_valid($resource)) { self::$dependency_error = 'dependency-invalid'; return; }
        $json = wp_json_encode($data);
        self::remember($resource, is_string($json) ? hash('sha256', $json) : false);
    }

    private static function remember($resource, $fingerprint) {
        if (!is_string($fingerprint)) { self::$dependency_error = 'dependency-unavailable'; return; }
        if (isset(self::$dependencies[$resource]) && self::$dependencies[$resource] !== $fingerprint) self::$dependency_error = 'changed-during-render';
        if (!isset(self::$dependencies[$resource]) && count(self::$dependencies) >= self::MAX_DEPENDENCIES) { self::$dependency_error = 'dependency-limit'; return; }
        self::$dependencies[$resource] = $fingerprint;
    }

    private static function dependencies_match($dependencies, $fresh = false) {
        if (!is_array($dependencies) || !isset($dependencies['site']) || count($dependencies) > self::MAX_DEPENDENCIES) return false;
        foreach ($dependencies as $resource => $fingerprint) {
            if (!Vela_Code_Releases::resource_valid($resource) || !is_string($fingerprint) || !preg_match('/^[a-f0-9]{64}$/D', $fingerprint)) return false;
        }
        $current = $fresh ? Vela_Code_Releases::live_fingerprints(array_keys($dependencies)) : [];
        if ($current === false) return false;
        foreach ($dependencies as $resource=>$fingerprint) if (($fresh ? ($current[$resource] ?? false) : Vela_Code_Releases::live_fingerprint($resource)) !== $fingerprint) return false;
        return true;
    }

    private static function dependency_headers($dependencies, $content = []) {
        if (!headers_sent()) {
            header('X-Vela-Cache-Dependency-Mode: ' . (empty(self::settings()['code_dependencies']) ? 'conservative' : 'code'));
            header('X-Vela-Cache-Dependencies: ' . implode(',', array_keys($dependencies)));
            if ($content) {
                header('X-Vela-Content-Mode: ' . $content['mode']);
                header('X-Vela-Content-Scopes: ' . implode(',', array_keys($content['tokens'])));
                header('X-Vela-Content-Posts: ' . implode(',', $content['posts']));
                header('X-Vela-Content-Queries: ' . implode(',', $content['queries']));
                header('X-Vela-Content-Fallback: ' . implode(',', $content['reasons']));
            }
        }
    }

    public function post_changed($id, $post) {
        if ($post && ($post->post_status === 'publish' || $post->post_type === 'attachment') && !wp_is_post_revision($id)) self::changed_post($post, 'post');
    }

    public function status_changed($new, $old, $post) {
        if ($new !== $old && ($new === 'publish' || $old === 'publish')) self::changed_post($post, 'visibility');
    }

    public function meta_changed($meta_id, $id, $key, $value) {
        if (in_array($key, ['_edit_lock', '_edit_last', '_vela_page_html_backup'], true)) return;
        $post = get_post($id);
        if ($post && ($post->post_status === 'publish' || $post->post_type === 'attachment')) self::changed_post($post, 'metadata');
    }

    private static function changed_post($post, $reason) {
        // Attachments may be referenced by any content type. Keep their changes broad.
        if ($post->post_type === 'attachment' || !class_exists('Vela_Cache_Dependencies')) self::invalidate($reason);
        else Vela_Cache_Dependencies::changed($post, $reason);
    }

    public function option_changed($name, $old = null, $new = null) {
        $names = ['blogname','blogdescription','blog_public','site_icon','home','siteurl','show_on_front','page_on_front','page_for_posts',
            'permalink_structure','posts_per_page','timezone_string','gmt_offset','active_plugins',self::OPTION,'vela_redis_cache_settings',
            'vela_site_settings','vela_content_types','vela_content_builtin_fields','vela_categories_enabled','vela_static_assets_settings','vela_inquiry_settings',
            'vela_comments_enabled','vela_seo_settings','vela_seo_metadata_settings','vela_seo_static_home_migrated','vela_seo_redirects','vela_seo_redirects_enabled','vela_feature_controls'];
        $names = apply_filters('vela_page_cache_invalidation_options', $names);
        if (in_array($name, $names, true) || preg_match('/^(?:theme_mods_|widget_|wpseo|rank-math|aioseo|seopress)/', $name)) self::invalidate('settings');
    }

    /** One generation per request; refresh before committing to detect concurrent edits. */
    private static function generation($fresh = false) {
        if ($fresh) wp_cache_delete(self::GENERATION, 'options');
        $value = get_option(self::GENERATION, 'initial');
        return is_string($value) ? $value : 'initial';
    }

    private static function owner_reason(array $settings) {
        if (empty($settings['enabled'])) return 'disabled';
        if (class_exists('Vela_Features') && !Vela_Features::on('page_cache')) return 'external-provider';
        return get_stylesheet() !== 'vela-shell' ? 'theme' : '';
    }

    private static function visitor_reason() {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') return 'method';
        if ($_POST) return 'request-body';
        if (!empty($_SERVER['QUERY_STRING']) || $_GET) return 'query';
        if ((defined('DONOTCACHEPAGE') && DONOTCACHEPAGE) || is_preview()) return 'preview-or-opt-out';
        if (is_user_logged_in()) return 'logged-in';
        if ($_COOKIE || !empty($_SERVER['HTTP_COOKIE'])) return 'cookie';
        if (!empty($_SERVER['HTTP_AUTHORIZATION']) || !empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) return 'authorization';
        if (is_admin() || wp_doing_ajax() || wp_doing_cron() || (defined('REST_REQUEST') && REST_REQUEST)) return 'special-request';
        if (is_feed() || is_robots() || is_trackback() || is_404() || is_search() || is_embed() || is_paged()) return 'route';
        if (get_query_var('page') > 1) return 'pagination';
        return '';
    }

    private static function route_reason() {
        return !is_singular() && !is_front_page() && !is_home() ? 'route' : '';
    }

    private static function content_reason() {
        $id = is_singular() ? get_queried_object_id() : 0;
        $post = $id ? get_post($id) : null;
        if ($id && (!$post || $post->post_status !== 'publish' || $post->post_password !== '' || $post->post_type === 'attachment')) return 'protected';
        return '';
    }

    private static function origin_reason($id) {
        $home = wp_parse_url(home_url('/'));
        $host = strtolower($_SERVER['HTTP_HOST'] ?? '');
        $expected = strtolower($home['host'] ?? '') . (isset($home['port']) ? ':' . $home['port'] : '');
        if ($host !== $expected || (is_ssl() ? 'https' : 'http') !== ($home['scheme'] ?? '')) return 'origin';
        return '';
    }

    private static function path_reason(array $settings, $id) {
        $uri = $_SERVER['REQUEST_URI'] ?? '';
        $canonical = $id ? get_permalink($id) : (is_home() && !is_front_page() ? get_permalink((int) get_option('page_for_posts')) : home_url('/'));
        $path = wp_parse_url($canonical, PHP_URL_PATH);
        // Only the canonical path can create an entry; aliases cannot fill storage.
        if (!$path || self::normalize_path($uri) !== self::normalize_path($path) || strpos($uri, '?') !== false) return 'noncanonical';
        foreach (preg_split('/\r?\n/', $settings['bypass_paths']) as $prefix) {
            if ($prefix !== '' && strpos(self::normalize_path($path), self::normalize_path($prefix)) === 0) return 'excluded-path';
        }
        if (apply_filters('vela_page_cache_bypass', false, $id, $path)) return 'extension';
        if (class_exists('Vela_Cache_Dependencies') && ($reason = Vela_Cache_Dependencies::request_bypass()) !== '') return $reason;
        return '';
    }

    public static function request_reason() {
        $settings = self::settings();
        $reason = self::owner_reason($settings) ?: self::visitor_reason() ?: self::route_reason() ?: self::content_reason();
        if ($reason !== '') return $reason;
        $id = is_singular() ? get_queried_object_id() : 0;
        return self::origin_reason($id) ?: self::path_reason($settings, $id);
    }

    public function start() {
        $this->started = microtime(true);
        $this->queries = function_exists('get_num_queries') ? get_num_queries() : 0;
        $reason = self::request_reason();
        if ($reason !== '') { self::diagnostic('BYPASS', $reason); return; }
        if (class_exists('Vela_Cache_Dependencies')) Vela_Cache_Dependencies::begin();
        $this->generation = self::generation();
        $required = array_filter(['site', is_singular() && get_post(get_queried_object_id())->post_type === 'page' ? 'page_' . get_queried_object_id() : '']);
        $this->key = 'vela_html_' . hash('sha256', home_url('/') . '|' . VELA_VERSION . '|' . self::SCHEMA . '|' . $this->generation . '|' . self::normalize_path($_SERVER['REQUEST_URI']));
        $entry = class_exists('Vela_Redis_Cache') ? Vela_Redis_Cache::get($this->key) : get_transient($this->key);
        $valid_entry = is_array($entry) && ($entry['schema'] ?? null) === self::SCHEMA && is_string($entry['html'] ?? null)
            && strlen($entry['html']) <= self::MAX_BYTES && is_int($entry['time'] ?? null) && $entry['time'] <= time()
            && time() - $entry['time'] < (int) self::settings()['ttl'];
        if ($valid_entry && (!self::dependencies_match($entry['dependencies'] ?? null, true)
            || array_diff($required, array_keys($entry['dependencies'] ?? []))
            || array_diff_assoc(self::$dependencies, $entry['dependencies'] ?? []) || self::$dependency_error !== ''
            || (class_exists('Vela_Cache_Dependencies') && !Vela_Cache_Dependencies::query_matches($entry['query_dependencies'] ?? null))
            || (class_exists('Vela_Cache_Dependencies') && !Vela_Cache_Dependencies::matches($entry['content_dependencies'] ?? null))
            || self::$dirty || self::generation(true) !== $this->generation)) { $valid_entry = false; $this->miss_reason = 'dependency-changed'; }
        if ($valid_entry) {
            // Respect earlier response headers, including cookies / private responses.
            $reason = self::response_reason('', false);
            if ($reason !== '') { self::diagnostic('BYPASS', $reason); return; }
            self::diagnostic('HIT');
            self::dependency_headers($entry['dependencies'], $entry['content_dependencies'] ?? []);
            $this->timing();
            self::private_response();
            header('X-Vela-Cache-Age: ' . max(0, time() - $entry['time']));
            header('X-Vela-Cache-HTML-SHA256: ' . hash('sha256', $entry['html']));
            header('Content-Type: text/html; charset=' . get_bloginfo('charset'));
            echo $entry['html'];
            exit;
        }
        // HIT only verifies persisted data. MISS records the bytes that rendering will consume.
        foreach ($required as $resource) self::remember($resource, Vela_Code_Releases::live_fingerprint($resource));
        self::diagnostic('MISS', $this->miss_reason);
        ob_start([$this, 'capture']);
    }

    private static function diagnostic($state, $reason = '') {
        if (!headers_sent()) {
            if ($state === 'BYPASS' && in_array($reason, ['external-data','query-extension','query-short-circuit','query-random'], true)) header('Cache-Control: private, no-store, max-age=0');
            header('X-Vela-Cache: ' . $state . ($reason !== '' ? '; ' . $reason : ''));
            header('X-Vela-Cache-Generation: ' . substr(hash('sha256', self::generation()), 0, 12));
            if (class_exists('Vela_Redis_Cache')) header('X-Vela-Cache-Storage: ' . Vela_Redis_Cache::backend());
        }
    }

    private static function private_response() {
        if (!headers_sent()) header('Cache-Control: private, no-cache, max-age=0, must-revalidate');
    }

    /** Server work from cache lookup to response; excludes WordPress bootstrap and network. */
    private function timing() {
        if (!headers_sent() && $this->started > 0) {
            header('X-Vela-Cache-Work-Ms: ' . number_format((microtime(true) - $this->started) * 1000, 2, '.', ''));
            header('X-Vela-PHP-Peak-Bytes: ' . memory_get_peak_usage(true));
            if (function_exists('get_num_queries')) header('X-Vela-Cache-Work-Queries: ' . max(0, get_num_queries() - $this->queries));
            $request_start = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
            if (is_numeric($request_start) && $request_start > 0 && $request_start <= $this->started) {
                header('X-Vela-Before-Cache-Ms: ' . number_format(($this->started - $request_start) * 1000, 2, '.', ''));
                header('X-Vela-Request-Ms: ' . number_format((microtime(true) - $request_start) * 1000, 2, '.', ''));
            }
            header('X-Vela-Before-Cache-Queries: ' . $this->queries);
        }
    }

    public static function response_reason($html, $check_html = true) {
        if (empty(self::settings()['enabled'])) return 'disabled';
        if (class_exists('Vela_Features') && !Vela_Features::on('page_cache')) return 'external-provider';
        $status = http_response_code();
        if ($status && $status !== 200) return 'status';
        if (defined('DONOTCACHEPAGE') && DONOTCACHEPAGE) return 'late-opt-out';
        if (class_exists('Vela_Cache_Dependencies') && ($reason = Vela_Cache_Dependencies::request_bypass()) !== '') return $reason;
        foreach (headers_list() as $header) {
            if (preg_match('/^Set-Cookie:/i', $header)) return 'set-cookie';
            if (preg_match('/^Cache-Control:.*(?:private|no-store|no-cache)/i', $header) || preg_match('/^Pragma:.*no-cache/i', $header)) return 'private-response';
            if (preg_match('/^Content-Type:/i', $header) && !preg_match('/^Content-Type:\s*text\/html(?:;|$)/i', $header)) return 'content-type';
            if (preg_match('/^(?:Location|Content-Disposition):/i', $header)) return 'redirect-or-download';
            if (preg_match('/^(?:Vary|Content-Security-Policy):/i', $header)) return 'vary-or-csp';
        }
        if (!$check_html) return '';
        if (strlen($html) > self::MAX_BYTES) return 'oversize';
        if (!preg_match('/<!doctype\s+html\b/i', $html) || !preg_match('~</html>\s*$~i', $html)) return 'incomplete-html';
        if (preg_match('/(?:_wpnonce|_ajax_nonce|wpApiSettings|wp_rest|["\']nonce["\']\s*:|\snonce\s*=|name\s*=\s*["\'][^"\']*(?:nonce|csrf|token))/i', $html)) return 'dynamic-token';
        if (preg_match('~\bname\s*=\s*[^\s"\'<>]*(?:nonce|csrf|token)[^\s"\'<>]*|\b(?:nonce|csrfToken)\s*:~i', $html)) return 'dynamic-token';
        // Search forms may be cached. Other forms must render afresh.
        preg_match_all('~<form\b(?:[^\'"<>]|"[^"]*"|\'[^\']*\')*>~i', $html, $forms);
        foreach ($forms[0] as $form) if (!preg_match('~\smethod\s*=\s*(?:"get"|\'get\'|get(?=[\s>]))~i', $form)) return 'dynamic-form';
        if (apply_filters('vela_page_cache_response_bypass', false, $html)) return 'response-extension';
        return '';
    }

    public function capture($html, $phase) {
        // Never cache partial output from flush/clean or concatenate streamed chunks.
        if (!($phase & PHP_OUTPUT_HANDLER_FINAL) || ($phase & PHP_OUTPUT_HANDLER_CLEAN)) { $this->streamed = true; return $html; }
        $reason = $this->streamed || headers_sent() ? 'streamed' : self::response_reason($html);
        if ($reason === '') $reason = self::$dependency_error;
        $content = class_exists('Vela_Cache_Dependencies') ? Vela_Cache_Dependencies::manifest() : [];
        if ($reason === '' && $content && !Vela_Cache_Dependencies::matches($content)) $reason = 'content-dependency-changed';
        if ($reason === '' && (self::$dirty || !self::dependencies_match(self::$dependencies, true)
            || self::generation(true) !== $this->generation)) $reason = 'changed-during-render';
        if ($reason !== '') { self::diagnostic('BYPASS', $reason); $this->timing(); return $html; }
        $entry = ['schema'=>self::SCHEMA, 'dependencies'=>self::$dependencies, 'content_dependencies'=>$content,
            'query_dependencies'=>class_exists('Vela_Cache_Dependencies') ? Vela_Cache_Dependencies::query_manifest() : [], 'html'=>$html, 'time'=>time()]; $ttl = (int)self::settings()['ttl'];
        $stored = class_exists('Vela_Redis_Cache') ? Vela_Redis_Cache::set($this->key,$entry,$ttl) : set_transient($this->key,$entry,$ttl);
        self::diagnostic($stored ? 'MISS' : 'BYPASS', $stored ? $this->miss_reason : 'storage');
        self::dependency_headers(self::$dependencies, $content);
        $this->timing();
        if ($stored && !headers_sent()) header('X-Vela-Cache-HTML-SHA256: ' . hash('sha256', $html));
        self::private_response();
        return $html;
    }

    public function menu() {
        add_submenu_page('vela', '性能与缓存', '性能与缓存', 'manage_options', 'vela-cache', [$this, 'render']);
    }

    private function guard($action) {
        if (!current_user_can('manage_options')) wp_die('权限不足');
        check_admin_referer($action);
    }

    private function finish($args, $tab = 'page-cache') {
        wp_safe_redirect(add_query_arg(array_merge($args, ['page'=>'vela-cache', 'tab'=>$tab]), admin_url('admin.php')));
        exit;
    }

    public function save() {
        $this->guard('vela_cache_save');
        $input = wp_unslash($_POST['cache'] ?? []);
        if (!is_array($input) || !is_string($input['bypass_paths'] ?? '')) $this->finish(['cache_error'=>'路径格式不正确。']);
        foreach (['enabled','code_dependencies','content_dependencies','reference_dependencies'] as $flag) {
            if (array_key_exists($flag,$input) && (!is_string($input[$flag]) || !in_array($input[$flag], ['0','1'], true))) $this->finish(['cache_error'=>'开关格式不正确，原设置保留。']);
        }
        $paths = [];
        foreach (preg_split('/\r?\n/', $input['bypass_paths'] ?? '') as $path) {
            $path = trim($path);
            if ($path === '') continue;
            if (strlen($path) > 500 || $path[0] !== '/' || preg_match('/[\x00-\x20?#]/', $path) || count($paths) >= 100) $this->finish(['cache_error'=>'每行填写一个以 / 开头的路径前缀，最多 100 行，不含空格、查询参数或锚点。']);
            $paths[] = $path;
        }
        $ttl = $input['ttl'] ?? 300;
        if (!is_scalar($ttl) || !ctype_digit((string) $ttl)) $this->finish(['cache_error'=>'缓存有效期须为整数。']);
        $controls = null;
        if (isset($_POST['feature_controls'])) {
            $controls = wp_unslash($_POST['feature_controls']);
            // This form owns only the cache policy, never mail or inquiry choices.
            if (!is_array($controls) || array_keys($controls) !== ['cache_policy'] || !class_exists('Vela_Features') || !Vela_Features::save_fields($controls, false)) $this->finish(['cache_error'=>'接管方式无效，原设置保留。']);
        }
        $old = get_option(self::OPTION, []);
        $settings = ['enabled'=>!empty($input['enabled']), 'code_dependencies'=>!empty($input['code_dependencies']), 'content_dependencies'=>array_key_exists('content_dependencies',$input) ? $input['content_dependencies']==='1' : !empty($old['content_dependencies']), 'reference_dependencies'=>array_key_exists('reference_dependencies',$input) ? $input['reference_dependencies']==='1' : !empty($old['reference_dependencies']), 'ttl'=>max(60, min(3600, (int) $ttl)), 'bypass_paths'=>implode("\n", array_unique($paths))];
        if (get_option(self::OPTION) !== $settings && !update_option(self::OPTION, $settings, false)) $this->finish(['cache_error'=>'保存失败，原设置保留。']);
        if ($controls !== null && !Vela_Features::save_fields($controls)) {
            update_option(self::OPTION, $old, false);
            self::invalidate('settings-save-failed');
            $this->finish(['cache_error'=>'接管方式保存失败，请重新核对设置。']);
        }
        self::invalidate('settings');
        $this->finish(['cache_updated'=>1]);
    }

    public function purge() {
        $this->guard('vela_cache_purge');
        self::invalidate('manual');
        $this->finish(['cache_purged'=>1], 'diagnostics');
    }

    /** Two anonymous, same-origin requests; never accepts arbitrary URLs/cookies. */
    public function probe() {
        $this->guard('vela_cache_probe');
        $this->run_probe(2);
    }

    public function baseline() {
        $this->guard('vela_cache_baseline');
        $this->run_probe(5);
    }

    private function run_probe($count) {
        $id = absint($_POST['cache_post_id'] ?? 0);
        $post = $id ? get_post($id) : null;
        if ($id && (!$post || $post->post_status !== 'publish' || $post->post_password !== '' || !is_post_type_viewable($post->post_type) || !current_user_can('edit_post', $id))) $this->finish(['cache_error'=>'请选择可编辑、已发布且无密码的公开内容。'], 'diagnostics');
        $url = $id ? get_permalink($id) : home_url('/');
        $origin = wp_parse_url(home_url('/'));
        $target = wp_parse_url($url);
        if (!$target || ($target['scheme'] ?? '') !== ($origin['scheme'] ?? '') || ($target['host'] ?? '') !== ($origin['host'] ?? '') || ($target['port'] ?? null) !== ($origin['port'] ?? null) || isset($target['user']) || isset($target['pass']) || !empty($target['query'])) $this->finish(['cache_error'=>'只能诊断本站规范网址；查询式固定链接暂不缓存。'], 'diagnostics');
        $samples = []; $bodies = []; $asset_urls = [];
        for ($i=0; $i<$count; $i++) {
            $begin = microtime(true);
            $response = wp_safe_remote_get($url, ['timeout'=>$count === 5 ? 5 : 12, 'redirection'=>0, 'cookies'=>[], 'limit_response_size'=>self::MAX_BYTES + 1]);
            if (is_wp_error($response)) { $samples[] = ['error'=>'匿名请求未成功，请检查主机回环访问。']; continue; }
            $body = wp_remote_retrieve_body($response);
            if ($i < 2) $bodies[] = $body;
            $assets = class_exists('Vela_Static_Assets') ? Vela_Static_Assets::inspect($body) : [];
            $asset_urls = array_merge($asset_urls, $assets['urls'] ?? []);
            $edge_headers = self::external_cache_headers($response);
            $samples[] = ['status'=>wp_remote_retrieve_response_code($response), 'cache'=>(string) wp_remote_retrieve_header($response, 'x-vela-cache'),
                'origin_hash'=>(string) wp_remote_retrieve_header($response, 'x-vela-cache-html-sha256'),
                'generation'=>(string) wp_remote_retrieve_header($response, 'x-vela-cache-generation'), 'age'=>(string) wp_remote_retrieve_header($response, 'x-vela-cache-age'),
                'storage'=>(string)wp_remote_retrieve_header($response,'x-vela-cache-storage'),
                'work_ms'=>(string)wp_remote_retrieve_header($response,'x-vela-cache-work-ms'),
                'work_queries'=>(string)wp_remote_retrieve_header($response,'x-vela-cache-work-queries'),
                'before_ms'=>(string)wp_remote_retrieve_header($response,'x-vela-before-cache-ms'),
                'request_ms'=>(string)wp_remote_retrieve_header($response,'x-vela-request-ms'),
                'before_queries'=>(string)wp_remote_retrieve_header($response,'x-vela-before-cache-queries'),
                'dependency_mode'=>(string)wp_remote_retrieve_header($response,'x-vela-cache-dependency-mode'),
                'dependencies'=>(string)wp_remote_retrieve_header($response,'x-vela-cache-dependencies'),
                'content_mode'=>(string)wp_remote_retrieve_header($response,'x-vela-content-mode'),
                'content_scopes'=>(string)wp_remote_retrieve_header($response,'x-vela-content-scopes'),
                'content_posts'=>(string)wp_remote_retrieve_header($response,'x-vela-content-posts'),
                'content_queries'=>(string)wp_remote_retrieve_header($response,'x-vela-content-queries'),
                'content_fallback'=>(string)wp_remote_retrieve_header($response,'x-vela-content-fallback'),
                'peak_bytes'=>(int)wp_remote_retrieve_header($response,'x-vela-php-peak-bytes'), 'assets'=>$assets, 'edge_headers'=>$edge_headers,
                'ms'=>(int) round((microtime(true)-$begin)*1000), 'bytes'=>strlen($body), 'hash'=>hash('sha256', $body),
                'noindex'=>(bool) preg_match('/<meta\b[^>]*name=["\']robots["\'][^>]*content=["\'][^"\']*noindex/i', $body)];
        }
        $key = 'vela_cache_probe_' . get_current_user_id();
        $history = get_transient($key);
        if (!is_array($history)) $history = [];
        $diff = [];
        if (count($bodies) === 2 && $bodies[0] !== $bodies[1]) {
            $limit = min(strlen($bodies[0]), strlen($bodies[1])); $offset = 0;
            while ($offset < $limit && $bodies[0][$offset] === $bodies[1][$offset]) $offset++;
            $diff = ['offset'=>$offset, 'a'=>substr($bodies[0], max(0,$offset-40), 140), 'b'=>substr($bodies[1], max(0,$offset-40), 140)];
        }
        $asset_checks = $count === 2 && class_exists('Vela_Static_Assets') ? Vela_Static_Assets::probe($asset_urls) : [];
        array_unshift($history, ['url'=>$url, 'time'=>current_time('mysql'), 'kind'=>$count === 5 ? 'baseline' : 'probe',
            'environment'=>['vela'=>VELA_VERSION, 'php'=>PHP_VERSION, 'wordpress'=>get_bloginfo('version'), 'ttl'=>(int)self::settings()['ttl'], 'dependencies'=>!empty(self::settings()['code_dependencies'])],
            'samples'=>$samples, 'diff'=>$diff, 'asset_checks'=>$asset_checks]);
        set_transient($key, array_slice($history, 0, 5), DAY_IN_SECONDS);
        $this->finish(['cache_probed'=>1], 'diagnostics');
    }

    /** Show a bounded set of common proxy/cache headers as raw hints, not proof of a HIT. */
    public static function external_cache_headers($response) {
        $names=['cf-cache-status','x-cache','x-cache-status','x-proxy-cache','x-fastcgi-cache','x-litespeed-cache',
            'x-wp-super-cache','x-cdn-cache-status','cdn-cache-status','age','via','cache-control','cdn-cache-control','surrogate-control'];
        $headers=[];
        foreach ($names as $name) {
            $header=wp_remote_retrieve_header($response,$name);
            $values=is_array($header) ? array_slice($header,0,4) : [$header];
            $parts=[];
            foreach ($values as $value) {
                if (!is_scalar($value)) continue;
                $value=trim(preg_replace('/[\x00-\x1f\x7f]+/',' ',(string)$value));
                if ($value==='') continue;
                $parts[]=substr($value,0,200);
            }
            if ($parts) $headers[$name]=implode(', ',$parts);
        }
        return $headers;
    }

    /** Missing headers stay unavailable; never convert them to a zero millisecond sample. */
    public static function sample_summary(array $samples) {
        $groups = [];
        foreach ($samples as $sample) {
            if (!is_array($sample) || (int)($sample['status'] ?? 0) !== 200 || !empty($sample['error'])) continue;
            $state = strtok((string)($sample['cache'] ?? ''), ';');
            if (!in_array($state, ['HIT','MISS','BYPASS'], true)) continue;
            if (!isset($groups[$state])) $groups[$state] = ['count'=>0, 'metrics'=>[]];
            $groups[$state]['count']++;
            foreach (['ms','before_ms','work_ms','request_ms','before_queries','work_queries'] as $metric) {
                $value = $sample[$metric] ?? null;
                if ($value !== null && $value !== '' && is_numeric($value) && is_finite((float)$value) && $value >= 0) $groups[$state]['metrics'][$metric][] = (float)$value;
            }
        }
        foreach ($groups as &$group) foreach ($group['metrics'] as &$values) {
            sort($values, SORT_NUMERIC); $n = count($values); $middle = (int)floor($n / 2);
            $values = ['n'=>$n, 'median'=>$n % 2 ? $values[$middle] : ($values[$middle-1] + $values[$middle]) / 2, 'min'=>$values[0], 'max'=>$values[$n-1]];
        }
        unset($group, $values);
        return $groups;
    }

    public function render() {
        if (!current_user_can('manage_options')) wp_die('权限不足');
        $tabs = [
            'page-cache'=>['页面缓存', 'dashicons-performance'],
            'edge'=>['服务器 / CDN', 'dashicons-cloud'],
            'assets'=>['静态资源', 'dashicons-media-code'],
            'redis'=>['Redis 缓存', 'dashicons-database'],
            'diagnostics'=>['缓存诊断', 'dashicons-chart-line'],
        ];
        $tab = isset($_GET['tab']) && is_string($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'page-cache';
        if (!isset($tabs[$tab])) $tab = 'page-cache';
        Vela_Admin_UI::head(); Vela_Admin_UI::open();
        Vela_Admin_UI::page_header('性能与缓存', '页面缓存 · 服务器 / CDN · 静态资源 · Redis 缓存 · 缓存诊断');
        echo '<div class="' . esc_attr(Vela_Admin_UI::WIDTH) . '">';
        echo '<nav aria-label="性能与缓存功能" class="ss-card ss-hub-nav">';
        foreach ($tabs as $id=>$meta) {
            echo '<a href="' . esc_url(admin_url('admin.php?page=vela-cache&tab=' . $id)) . '"' . ($tab === $id ? ' aria-current="page"' : '') . '><span class="dashicons ' . esc_attr($meta[1]) . '" aria-hidden="true"></span>' . esc_html($meta[0]) . '</a>';
        }
        echo '</nav>';
        // Keep the selected item visible on narrow screens without moving the page.
        echo '<script>(function(){const nav=document.currentScript.previousElementSibling;const active=nav.querySelector("[aria-current=page]");function align(){if(active&&nav.scrollWidth>nav.clientWidth){nav.scrollLeft+=active.getBoundingClientRect().left-nav.getBoundingClientRect().left-(nav.clientWidth-active.offsetWidth)/2;}}if(document.readyState==="loading"){document.addEventListener("DOMContentLoaded",align,{once:true});}else{align();}window.addEventListener("resize",align);})();</script>';
        foreach (['cache_updated'=>'缓存设置已保存。','cache_purged'=>'Vela 缓存已全部失效；下一次匿名请求重新生成。','cache_probed'=>'匿名检查完成。', 'edge_saved'=>'Cloudflare 设置已保存。','edge_probed'=>'Cloudflare 连接校验通过。','edge_purged'=>'Cloudflare 已接受全区清理请求。'] as $key=>$message) if (isset($_GET[$key])) echo '<div class="ss-notice ss-notice--info" role="status"><p>' . esc_html($message) . '</p></div>';
        if (isset($_GET['cache_error'])) echo '<p role="alert">' . esc_html(sanitize_text_field(wp_unslash($_GET['cache_error']))) . '</p>';
        if (isset($_GET['edge_error'])) echo '<p role="alert">' . esc_html(sanitize_text_field(wp_unslash($_GET['edge_error']))) . '</p>';
        if ($tab === 'assets') {
            if (class_exists('Vela_Static_Assets')) Vela_Static_Assets::render();
        } elseif ($tab === 'edge') {
            if (class_exists('Vela_Edge_Cache')) Vela_Edge_Cache::render();
        } elseif ($tab === 'redis') {
            if (class_exists('Vela_Redis_Cache')) Vela_Redis_Cache::render();
        } elseif ($tab === 'diagnostics') {
            $this->render_diagnostics();
        } else {
            $this->render_settings();
        }
        echo '</div>';
        Vela_Admin_UI::close();
    }

    private function render_settings() {
        $settings = self::settings();
        $other_caches = self::detected_page_caches();
        if ($other_caches) echo '<p role="status">检测到外部页面缓存提供方：' . esc_html(implode('、',$other_caches)) . '。自动协调模式会暂停 Vela 页面缓存及其 Redis 存储，保留已有设置；手动选择 Vela 时请确认缓存分工。各插件与 CDN 的清理需分别管理。</p>';
        echo '<div class="ss-card"><div class="ss-card-header"><h2>页面缓存</h2><p>缓存公开页面、文章和产品的最终 HTML。首次访问生成，后续匿名访问复用；WordPress 仍会启动。默认关闭。</p></div><div class="ss-card-body"><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="vela_cache_save">';
        wp_nonce_field('vela_cache_save');
        if (class_exists('Vela_Features')) { Vela_Features::notice('page_cache'); Vela_Features::policy_field('page_cache', 'feature_controls[cache_policy]'); }
        echo '<p><label><input type="checkbox" role="switch" name="cache[enabled]" value="1" ' . checked($settings['enabled'], true, false) . '> 启用 Vela 页面缓存</label></p><p><label for="vela-cache-ttl">有效期（秒，60–3600）</label><br><input id="vela-cache-ttl" type="number" min="60" max="3600" name="cache[ttl]" value="' . esc_attr($settings['ttl']) . '"></p>';
        echo '<fieldset class="vela-feature-children"><legend>依赖范围开关</legend><p><label><input type="checkbox" role="switch" name="cache[code_dependencies]" value="1" ' . checked($settings['code_dependencies'], true, false) . '> 按实际代码依赖失效</label></p><p>默认关闭，代码发布清除全部 Vela 页面缓存。开启后，单页代码与栏目模板发布只重新生成读取过该资源的页面；全局模板、媒体、菜单等变更仍清除全部。关闭页面缓存时保留此选择。</p><p><label><input type="hidden" name="cache[content_dependencies]" value="0"><input type="checkbox" role="switch" name="cache[content_dependencies]" value="1" ' . checked($settings['content_dependencies'], true, false) . '> 启用已审计的内容依赖声明</label></p><p>默认关闭。开启后，只有扩展明确返回完整内容依赖时才按内容类型缩小失效范围；未声明和未知查询仍保守全量；第三方过滤器需审计，外部数据应绕过缓存。关闭时忽略完整性声明，保留配置供后续审计。</p><p><label><input type="hidden" name="cache[reference_dependencies]" value="0"><input type="checkbox" role="switch" name="cache[reference_dependencies]" value="1" ' . checked($settings['reference_dependencies'], true, false) . '> 允许固定内容 ID 的精确依赖</label></p><p>这是内容依赖的子开关，默认关闭。开启后，已审计的固定内容读取可按单个内容 ID复核；列表查询仍必须声明完整内容类型。内容依赖总开关关闭时本项不会生效。</p><p>扩展应通过 Vela 依赖 API 声明读取。直接读取版本存储、自定义外部数据或无法确认依赖的输出，请关闭对应开关并使用排除路径 / 绕过接口。</p></fieldset>';
        echo '<details><summary>第三方查询与外部数据</summary><p>插件通过短代码、模板和 WP_Query 读取分类、产品或其他数据时，需要声明完整查询范围。检测到 SQL / 查询结果过滤器时，若页面尚未通过查询审计契约，Vela 会绕过整页缓存并在诊断显示原因；随机排序与 posts_pre_query 短路结果也会绕过。该检测按已注册钩子保守处理，不能证明某个过滤器没有改变输出。</p><p>站点开发者审计当前网址上的所有查询回调后，才可通过 <code>vela_page_cache_query_contract</code> 对该页面返回严格的 true。查询过滤器在渲染期间注册时，响应阶段会再次检查。外部 API、登录状态、用户分群、时钟敏感或个性化数据应继续通过 <code>Vela_Cache_Dependencies::bypass()</code>、既有绕过过滤器或排除路径处理。</p></details>';
        echo '<details><summary>内容与查询关联</summary><p>缓存诊断记录当前内容、固定关联、列表涉及的内容类型和保守回退原因。内容变更默认仍影响全部页面；已完成依赖声明的扩展可按内容类型失效。同类型的新内容、字段变化和上下架都会影响相关列表，包括原来为空的列表。</p><p>菜单、未声明的查询和未知关联继续保守处理。固定内容 ID 的声明不会替代列表类型声明；外部服务、个性化数据和第三方缓存仍应绕过或由对应工具接管。开发者接入方式见插件 CACHE_DEPENDENCIES.md；无需为现有页面额外配置。</p></details>';
        echo '<p><label for="vela-cache-paths">不缓存的路径前缀（每行一个）</label><br><textarea id="vela-cache-paths" name="cache[bypass_paths]" rows="4" style="width:100%;box-sizing:border-box" placeholder="/contact/">' . esc_textarea($settings['bypass_paths']) . '</textarea></p><p>登录用户、任意 Cookie / 查询参数、预览、密码内容、分页、非 GET、动态令牌和非 GET 表单自动绕过。会员、购物车、货币或个性化页面请加入排除路径；扩展可以声明绕过。</p><div class="ss-form-actions"><button class="ss-button ss-button-primary" type="submit">保存缓存设置</button></div></form></div></div>';
    }

    private function render_diagnostic_actions() {
        foreach (['vela_cache_purge'=>'使全部 Vela 缓存失效', 'vela_cache_probe'=>'检查两次匿名访问', 'vela_cache_baseline'=>'采集 5 次性能基线'] as $action=>$label) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin-bottom:16px"><input type="hidden" name="action" value="' . esc_attr($action) . '">'; wp_nonce_field($action);
            if ($action !== 'vela_cache_purge') {
                $field_id = $action === 'vela_cache_probe' ? 'vela-cache-post-id' : 'vela-baseline-post-id';
                echo '<p><label for="' . esc_attr($field_id) . '">' . ($action === 'vela_cache_probe' ? '内容 ID（留空或 0 检查首页）' : '基线内容 ID（留空或 0 检查首页）') . '</label><br><input id="' . esc_attr($field_id) . '" type="number" min="0" name="cache_post_id" value="0"></p>';
            }
            echo '<button type="submit" class="ss-button">' . esc_html($label) . '</button></form>';
        }
    }

    private function render_sample_table(array $samples) {
        echo '<div style="overflow-x:auto"><table class="widefat striped"><thead><tr><th>请求</th><th>HTTP</th><th>Vela 缓存</th><th>外部缓存头</th><th>耗时 ms</th><th>HTML 字节</th><th>noindex</th></tr></thead><tbody>';
        foreach ($samples as $i=>$sample) {
            if (!empty($sample['storage'])) $sample['cache'] .= ' · ' . $sample['storage'];
            $edge_summary=[];
            foreach (($sample['edge_headers'] ?? []) as $name=>$value) $edge_summary[]=$name . ': ' . $value;
            echo '<tr><td>' . ($i+1) . '</td><td>' . esc_html($sample['status'] ?? '—') . '</td><td>' . esc_html($sample['error'] ?? ($sample['cache'] ?: '无 Vela 头（可能由主机 / CDN 接管）')) . '</td><td style="overflow-wrap:anywhere">' . esc_html($edge_summary ? implode(' · ',$edge_summary) : '未返回常见外部缓存头') . '</td><td>' . esc_html($sample['ms'] ?? '—') . '</td><td>' . esc_html($sample['bytes'] ?? '—') . '</td><td>' . (!empty($sample['noindex']) ? '是' : '—') . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }

    private static function render_baseline_summary(array $report) {
        $environment=$report['environment'] ?? [];
        echo '<p>性能基线 · Vela ' . esc_html($environment['vela'] ?? '—') . ' · PHP ' . esc_html($environment['php'] ?? '—') . ' · WordPress ' . esc_html($environment['wordpress'] ?? '—') . ' · TTL ' . (int)($environment['ttl'] ?? 0) . ' 秒 · ' . (!empty($environment['dependencies']) ? '按代码依赖' : '保守全量') . '。</p>';
        echo '<div style="overflow-x:auto"><table class="widefat striped"><thead><tr><th>状态 / 次数</th><th>回环 ms</th><th>请求前段 ms</th><th>缓存阶段 ms</th><th>PHP 请求 ms</th><th>缓存阶段查询</th></tr></thead><tbody>';
        $summaries=self::sample_summary($report['samples']);
        if (!$summaries) echo '<tr><td colspan="6">本次没有可统计的有效样本，请检查 HTTP 状态与回环访问。</td></tr>';
        foreach ($summaries as $state=>$summary) {
            echo '<tr><td>' . esc_html($state) . ' / ' . (int)$summary['count'] . '</td>';
            foreach (['ms','before_ms','work_ms','request_ms','work_queries'] as $metric) {
                $stat=$summary['metrics'][$metric] ?? null;
                echo '<td>' . ($stat ? esc_html(number_format($stat['median'],2)) . '<br><small>' . esc_html(number_format($stat['min'],2) . '–' . number_format($stat['max'],2)) . ' · n=' . (int)$stat['n'] . '</small>' : '—') . '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table></div><p class="ss-field-help">上表为中位数，下方为最小–最大及有效样本数；失败请求不参与统计。空白响应头表示未采集，不能按零计。该基线不等于浏览器 TTFB 或 PageSpeed。</p><details><summary>查看每次请求的性能与依赖</summary>';
    }

    private static function render_sample_detail(array $sample, $index) {
        $number=$index+1;
        $query_label=self::query_bypass_label($sample['cache'] ?? '');
        if ($query_label!=='') echo '<p>请求 ' . $number . '：查询保护 · ' . esc_html($query_label) . '。</p>';
        if (isset($sample['before_ms']) && $sample['before_ms']!=='') echo '<p>请求 ' . $number . '：缓存前 ' . esc_html($sample['before_ms']) . ' ms / ' . esc_html($sample['before_queries']) . ' 次查询；PHP 请求 ' . esc_html($sample['request_ms']) . ' ms。</p>';
        if (isset($sample['work_ms']) && $sample['work_ms']!=='') echo '<p>请求 ' . $number . '：Vela 缓存阶段 ' . esc_html($sample['work_ms']) . ' ms；PHP 峰值内存 ' . esc_html(number_format(($sample['peak_bytes'] ?? 0)/1048576,2)) . ' MiB。</p>';
        if (isset($sample['work_queries']) && $sample['work_queries']!=='') echo '<p>请求 ' . $number . '：缓存阶段数据库查询 ' . esc_html($sample['work_queries']) . ' 次（包含依赖复核，不含此前 WordPress 启动）。</p>';
        if (!empty($sample['dependency_mode'])) echo '<p style="overflow-wrap:anywhere">请求 ' . $number . '：失效模式 ' . esc_html($sample['dependency_mode']==='code' ? '按代码依赖' : '保守全量') . '；读取资源：' . esc_html($sample['dependencies'] ?: '未记录') . '。</p>';
        self::render_content_detail($sample,$number);
        self::render_asset_detail($sample,$number);
    }

    private static function render_content_detail(array $sample, $number) {
        if (empty($sample['content_mode'])) return;
        echo '<p style="overflow-wrap:anywhere">请求 ' . $number . '：内容关联 ' . esc_html($sample['content_mode']==='declared' ? '已声明，按实际内容范围失效' : '保守全量') . '；范围：' . esc_html($sample['content_scopes'] ?? '—') . '；内容 ID：' . esc_html(($sample['content_posts'] ?? '') ?: '无') . '；查询类型：' . esc_html(($sample['content_queries'] ?? '') ?: '无') . '。</p>';
        if (!empty($sample['content_fallback'])) echo '<p>保守原因：' . esc_html(self::content_reasons($sample['content_fallback'])) . '。</p>';
    }

    private static function render_asset_detail(array $sample, $number) {
        if (empty($sample['assets'])) return;
        $assets=$sample['assets'];
        echo '<p>请求 ' . $number . '：Vela 静态文件 ' . (int)$assets['static'] . ' 项；保留内联 ' . (int)$assets['inline'] . ' 项 / ' . (int)$assets['inline_bytes'] . ' 字节' . (!empty($assets['reasons']) ? '（' . esc_html(implode('、',$assets['reasons'])) . '）' : '') . '。</p>';
    }

    private static function render_sample_details(array $samples) {
        foreach ($samples as $index=>$sample) if (is_array($sample)) self::render_sample_detail($sample,$index);
    }

    private static function render_asset_checks(array $checks) {
        if (!$checks) return;
        echo '<details><summary>静态文件访问检查（最多 4 项）</summary>';
        foreach ($checks as $asset) echo '<p style="overflow-wrap:anywhere">' . esc_html($asset['name']) . ' · HTTP ' . (int)$asset['status'] . ' · ' . esc_html($asset['type']) . ' · ' . ($asset['matches'] ? '与发布代码字节一致' : '未确认字节一致，请检查主机 / CDN') . (empty($asset['usable']) ? '；状态 / MIME / 字节未全部通过，请检查资源分发设置' : '；状态与 MIME 通过') . '</p>';
        echo '</details>';
    }

    private static function render_diagnostic_report(array $report) {
        echo '<h3>' . esc_html($report['time']) . '</h3><p style="overflow-wrap:anywhere">' . esc_html($report['url']) . '</p>';
        self::render_sample_table($report['samples']);
        $baseline=($report['kind'] ?? '')==='baseline';
        if ($baseline) self::render_baseline_summary($report);
        self::render_sample_details($report['samples']);
        if ($baseline) echo '</details>';
        self::render_asset_checks($report['asset_checks'] ?? []);
        $a=$report['samples'][0] ?? []; $b=$report['samples'][1] ?? [];
        if (isset($a['hash'],$b['hash'])) echo '<p>两次 HTML：' . ($a['hash']===$b['hash'] ? '一致' : '不同') . '；缓存代次：' . esc_html($a['generation']) . ' / ' . esc_html($b['generation']) . '。</p>';
        if (!empty($a['origin_hash']) && !empty($b['origin_hash'])) echo '<p>Vela 原始缓存 HTML：' . ($a['origin_hash']===$b['origin_hash'] ? '一致' : '不同') . '。网络返回的 HTML 还可能经过其他输出层或 CDN 改写。</p>';
        if (!empty($report['diff'])) echo '<details><summary>查看首次网络响应差异（字节 ' . (int)$report['diff']['offset'] . '）</summary><pre style="white-space:pre-wrap;overflow-wrap:anywhere">' . esc_html($report['diff']['a'] . "\n→\n" . $report['diff']['b']) . '</pre></details>';
    }

    private function render_diagnostics() {
        echo '<div class="ss-card"><div class="ss-card-header"><h2>缓存诊断</h2><p>连续请求两次公开网址，不携带后台登录 Cookie。查看 MISS → HIT；含动态表单等页面会显示 BYPASS 及原因。耗时包含主机回环网络，不能等同 PageSpeed 分数或浏览器 TTFB。</p></div><div class="ss-card-body">';
        $this->render_diagnostic_actions();
        echo '<p class="ss-field-help">基线连续访问同一网址 5 次，按 Vela 实际 HIT / MISS / BYPASS 分组统计中位数，不主动清理缓存。需要观察首次生成时，可先手动使 Vela 缓存失效。请求前段包含 WordPress 启动、插件与主查询；PHP 请求耗时不含回环网络。跨版本比较应使用相同网址、配置和缓存状态。</p>';
        echo '<p class="ss-field-help">外部缓存栏只显示有限名单中的常见 HTTP 头（含 LiteSpeed、WP Super Cache、FastCGI、CDN / 代理提示），按原始值展示，不据此单独判定 HIT / MISS。没有返回已知头不代表不存在外层缓存；CDN 可改名、移除或不暴露状态头。Vela 的清理按钮只使 Vela 缓存失效，外部清理需由对应提供方处理。</p>';
        $history=get_transient('vela_cache_probe_' . get_current_user_id());
        if (!is_array($history)) $history=[];
        echo '<h3>最近检查</h3><p>保留当前管理员最近 5 份报告，24 小时后过期。</p>';
        if (!$history) echo '<p class="ss-field-help">还没有检查报告。选择公开内容后点击“检查两次匿名访问”。</p>';
        foreach ($history as $report) if (is_array($report) && isset($report['samples'],$report['url'],$report['time'])) self::render_diagnostic_report($report);
        echo '<details><summary>指标与缓存失效说明</summary><p>回环耗时从后台发起匿名请求到收到响应，包含回环网络。请求前段从 PHP 请求开始到 Vela 缓存入口，包含 WordPress 启动、插件与主查询；缓存阶段从该入口到取回缓存或渲染完成采样点。PHP 请求耗时为前两段合计，不含网络及采样点后的 shutdown 等处理，不能当作服务器完整响应时间。查询数按缓存入口分段；PHP 峰值覆盖整个请求，不能与浏览器内存混用。缺少响应头表示该指标未取得。静态项只统计 Vela 专用字段，不代表整页全部资源。</p><p>基线每次 5 个匿名请求，单次最多等待 5 秒，不额外请求静态文件；两次检查保留静态文件访问核对。只有 HTTP 200 且具有 HIT / MISS / BYPASS 状态的有效样本参与分组统计，各指标缺失时分别排除。少量样本用于本站重复比较，不等于浏览器 TTFB 或 PageSpeed。</p><p>内容变更默认通过整体内容代次使页面失效；内容依赖开关与扩展完整声明同时生效后可按内容类型验证；固定引用子开关允许已声明的单个内容 ID 复核。原生导航已登记依赖，自定义导航和未知查询仍保守。媒体、分类 / 菜单、主题或全局模板等继续使结构代次整体失效。普通内容变化时结构代次摘要可以保持不变。按代码依赖模式独立缩小单页代码与栏目模板发布的范围；MISS; dependency-changed 表示已检测到依赖改变。草稿保存与历史载入保持正式数据指纹，不清除正式缓存。每次命中与写入前复核依赖。代码超过 32 项或依赖读取失败则绕过；内容图超过 32 个 ID / 类型时回退全部内容覆盖。旧条目按有效期过期，由 WordPress 清理；主机、CDN 与其他缓存插件须分别清理。命中响应要求浏览器重新验证，不对 CDN 发出共享缓存授权。每项最多 1 MiB。</p></details></div></div>';
    }

    private static function query_bypass_label($state) {
        if (!is_string($state) || !preg_match('/^BYPASS;\s*([a-z-]+)(?:$|\s)/D', $state, $match)) return '';
        $labels = ['external-data'=>'扩展声明了外部或动态数据', 'query-extension'=>'查询过滤器尚未通过此页面的审计契约',
            'query-short-circuit'=>'查询被短路且未声明审计完整', 'query-random'=>'查询包含随机排序'];
        return $labels[$match[1]] ?? '';
    }

    private static function content_reasons($reasons) {
        $labels = ['undeclared'=>'尚未声明全部关联', 'navigation'=>'菜单及页面导航', 'untracked-query'=>'未声明的动态查询',
            'unknown-query'=>'未知查询类型', 'invalid-query'=>'查询声明无效', 'invalid-post'=>'内容声明无效', 'missing-post'=>'关联内容不存在',
            'graph-limit'=>'关联数量超出上限', 'extension'=>'扩展要求保守处理'];
        return implode('、', array_map(function ($reason) use ($labels) { return $labels[$reason] ?? $reason; }, explode(',', $reasons)));
    }
}
