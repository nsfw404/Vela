<?php
if (!defined('ABSPATH')) exit;

/** Published code only. Content-addressed files keep old HTML and rollbacks usable. */
final class Vela_Static_Assets {
    const OPTION = 'vela_static_assets_settings';
    const JOB = 'vela_static_assets_cleanup';
    const MAX_BYTES = 2097152;
    const MAX_FILES = 2000;
    const MAX_STORAGE = 67108864;
    const RETENTION = 2592000; // 30 days since last rendered use; HTML cache TTL <= 1 hour.

    public function __construct() {
        add_action('admin_post_vela_assets_save', [$this, 'save']);
        add_action(self::JOB, [__CLASS__, 'cleanup']);
        add_action('init', [__CLASS__, 'schedule']);
    }

    public static function settings() {
        return wp_parse_args((array) get_option(self::OPTION, []), ['enabled'=>false, 'css'=>true, 'js'=>false]);
    }

    public static function sanitize($input) {
        if (!is_array($input)) return new WP_Error('assets', '静态资源开关格式无效。');
        $settings = self::settings();
        foreach (['enabled','css','js'] as $key) {
            if (!array_key_exists($key, $input)) continue;
            if (!is_string($input[$key]) || !in_array($input[$key], ['0','1'], true)) return new WP_Error('assets', '静态资源开关须为 0 或 1。');
            $settings[$key] = $input[$key] === '1';
        }
        return $settings;
    }

    public function save() {
        if (!current_user_can('manage_options')) wp_die('权限不足', '', ['response'=>403]);
        check_admin_referer('vela_assets_save');
        $settings = self::sanitize(wp_unslash($_POST['assets'] ?? null));
        if (is_wp_error($settings)) wp_die(esc_html($settings->get_error_message()), '', ['response'=>400]);
        if (get_option(self::OPTION) !== $settings && !update_option(self::OPTION, $settings, false)) wp_die('保存失败，原设置保留。', '', ['response'=>500]);
        Vela_Page_Cache::invalidate('static-assets-settings');
        self::schedule();
        wp_safe_redirect(admin_url('admin.php?page=vela-cache&tab=assets&assets_updated=1'));
        exit;
    }

    public static function schedule() {
        if (!self::settings()['enabled']) { Vela_Queue::clear(self::JOB); return; }
        if (!Vela_Queue::next_scheduled(self::JOB)) Vela_Queue::recurring(time() + DAY_IN_SECONDS, DAY_IN_SECONDS, self::JOB);
    }

    /** No request-controlled directory or filename. Refuse symlinked subdirectories. */
    public static function location($create = false) {
        $uploads = wp_upload_dir(null, false);
        if (!empty($uploads['error']) || empty($uploads['basedir']) || empty($uploads['baseurl'])) return false;
        $root = rtrim($uploads['basedir'], '/\\');
        $folder = '/vela-assets';
        $namespace = '/v1-' . substr(hash('sha256', home_url('/')), 0, 16);
        if (is_link($root . $folder) || is_link($root . $folder . $namespace)) return false;
        $dir = $root . $folder . $namespace;
        if ($create && !is_dir($dir) && !wp_mkdir_p($dir)) return false;
        if (is_dir($dir)) {
            $base = realpath($root); $resolved = realpath($dir);
            if (!$base || !$resolved || strpos($resolved . DIRECTORY_SEPARATOR, $base . DIRECTORY_SEPARATOR) !== 0) return false;
        }
        $url = rtrim($uploads['baseurl'], '/') . $folder . $namespace . '/';
        if (!preg_match('~^https?://~i', $url)) return false;
        return ['dir'=>$dir, 'url'=>$url];
    }

    private static function reason($type, $resource, $code) {
        $s = self::settings();
        if (empty($s['enabled'])) return 'disabled';
        if (empty($s[$type])) return 'type-disabled';
        if (get_stylesheet() !== 'vela-shell') return 'theme';
        if (is_admin() || is_preview() || isset($_GET['vela_preview']) || (defined('DONOTCACHEPAGE') && DONOTCACHEPAGE)) return 'preview-or-opt-out';
        if (strlen($code) > self::MAX_BYTES) return 'oversize';
        if ($resource !== 'site') {
            if (!preg_match('/^page_([1-9][0-9]*)$/D', $resource, $match)) return 'resource';
            $post = get_post((int) $match[1]);
            if (!$post || $post->post_type !== 'page' || $post->post_status !== 'publish' || $post->post_password !== '') return 'protected';
        }
        // Callers must supply the actual live value, never arbitrary runtime / draft code.
        $live = Vela_Code_Releases::data($resource, Vela_Code_Releases::fallback($resource), false);
        if (($live[$type] ?? '') !== $code) return 'not-live';
        // Keep URL resolution at the document when CSS references are not absolute.
        // Escape syntax is conservatively kept inline rather than partially parsing CSS.
        if ($type === 'css') {
            if (strpos($code, '\\') !== false) return 'css-escape';
            if (preg_match('~(?:image-set\s*\(|@namespace)~i', $code)) return 'css-relative-url';
            if (preg_match_all('~url\s*\(\s*([\'"]?)(.*?)\1\s*\)|@import\s+([\'"])(.*?)\3~is', $code, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $match) {
                    $url = trim(($match[3] ?? '') !== '' ? ($match[4] ?? '') : $match[2]);
                    if ($url === '' || !preg_match('~^(?:https?://|//|data:)~i', $url)) return 'css-relative-url';
                }
            }
            if (stripos($code, 'sourceMappingURL') !== false || stripos($code, '<!--') !== false || stripos($code, '@charset') !== false) return 'inline-semantics';
        }
        if ($type === 'js' && preg_match('~currentScript|document\s*\.\s*write|\bimport\s*\(|sourceMappingURL|<!--|-->~i', $code)) return 'inline-semantics';
        if (apply_filters('vela_static_assets_bypass', false, $resource, $type, $code)) return 'extension';
        return '';
    }

    /** Return markup at its original position; no defer/async/minification or bundling. */
    public static function markup($type, $resource, $code, $id) {
        if (!in_array($type, ['css','js'], true) || !is_string($code) || trim($code) === '') return '';
        $reason = self::reason($type, $resource, $code);
        if ($reason === '') {
            $url = self::store($type, $code);
            if ($url) {
                $attributes = ' id="' . esc_attr($id) . '" data-vela-asset="static"';
                return $type === 'css' ? '<link rel="stylesheet"' . $attributes . ' href="' . esc_url($url) . '">' : '<script' . $attributes . ' src="' . esc_url($url) . '"></script>';
            }
            $reason = 'storage';
        }
        $attributes = ' id="' . esc_attr($id) . '" data-vela-asset="inline" data-vela-asset-reason="' . esc_attr($reason) . '"';
        return $type === 'css' ? '<style' . $attributes . '>' . $code . '</style>' : '<script' . $attributes . '>' . $code . '</script>';
    }

    private static function store($type, $code) {
        $location = self::location(true);
        if (!$location) return false;
        $hash = hash('sha256', $code); $name = $hash . '.' . $type;
        $file = $location['dir'] . '/' . $name;
        if (is_link($file)) return false;
        if (is_file($file)) {
            if (@hash_file('sha256', $file) !== $hash) return false;
            // Live HTML cache re-renders within one hour; keep used files beyond retention.
            if ((int) @filemtime($file) < time() - DAY_IN_SECONDS) @touch($file);
            return $location['url'] . $name;
        }
        $usage = self::usage($location);
        if ($usage['files'] >= self::MAX_FILES || $usage['bytes'] + strlen($code) > self::MAX_STORAGE) return false;
        $temp = @tempnam($location['dir'], '.vela-');
        if (!$temp || dirname($temp) !== realpath($location['dir'])) { if ($temp) @unlink($temp); return false; }
        $written = @file_put_contents($temp, $code, LOCK_EX);
        $ok = $written === strlen($code) && @chmod($temp, 0644) && @rename($temp, $file);
        if (!$ok) { @unlink($temp); return false; }
        return $location['url'] . $name;
    }

    public static function usage($location = null) {
        $location = $location ?: self::location(); $stats = ['files'=>0, 'bytes'=>0];
        if (!$location || !is_dir($location['dir']) || !is_readable($location['dir'])) return $stats;
        try {
            foreach (new DirectoryIterator($location['dir']) as $entry) {
                if (!$entry->isLink() && $entry->isFile() && preg_match('/^[a-f0-9]{64}\.(css|js)$/D', $entry->getFilename())) {
                    $stats['files']++; $stats['bytes'] += $entry->getSize();
                }
            }
        } catch (UnexpectedValueException $error) { /* No filesystem details in the UI. */ }
        return $stats;
    }

    /** Only our direct, hashed files; never recurse or follow a symlink. */
    public static function cleanup() {
        $location = self::location(); $deleted = 0;
        if (!$location || !is_dir($location['dir']) || !is_readable($location['dir'])) return 0;
        try {
            $seen = 0;
            foreach (new DirectoryIterator($location['dir']) as $entry) {
                if (++$seen > self::MAX_FILES + 200) break;
                if ($entry->isLink() || !$entry->isFile()) continue;
                $name = $entry->getFilename();
                $old = preg_match('/^[a-f0-9]{64}\.(css|js)$/D', $name) && $entry->getMTime() < time() - self::RETENTION;
                $temp = strpos($name, '.vela-') === 0 && $entry->getMTime() < time() - DAY_IN_SECONDS;
                if (($old || $temp) && @unlink($entry->getPathname())) $deleted++;
            }
        } catch (UnexpectedValueException $error) { /* A failed cleanup does not affect rendering. */ }
        return $deleted;
    }

    /** Describe actual HTML, including cached responses, rather than saved switches. */
    public static function inspect($html) {
        $result = ['static'=>0, 'inline'=>0, 'inline_bytes'=>0, 'reasons'=>[], 'urls'=>[]];
        preg_match_all('~<(?:link|style|script)\b[^>]*\bdata-vela-asset="(static|inline)"[^>]*>~i', $html, $tags, PREG_SET_ORDER);
        foreach ($tags as $tag) {
            $result[strtolower($tag[1])]++;
            if (preg_match('~\bdata-vela-asset-reason="([a-z-]+)"~', $tag[0], $reason)) $result['reasons'][] = $reason[1];
            if ($tag[1] === 'static' && preg_match('~\b(?:href|src)="([^"]+)"~', $tag[0], $url)) $result['urls'][] = html_entity_decode($url[1], ENT_QUOTES, 'UTF-8');
        }
        preg_match_all('~<(style|script)\b[^>]*data-vela-asset="inline"[^>]*>(.*?)</\1\s*>~is', $html, $blocks, PREG_SET_ORDER);
        foreach ($blocks as $block) $result['inline_bytes'] += strlen($block[2]);
        $result['reasons'] = array_values(array_unique($result['reasons']));
        $result['urls'] = array_values(array_unique($result['urls']));
        return $result;
    }

    /** At most four generated URLs from our upload namespace; never a posted target. */
    public static function probe($urls) {
        $location = self::location(); $results = [];
        if (!$location) return $results;
        foreach (array_slice(array_unique($urls), 0, 4) as $url) {
            if (strpos($url, $location['url']) !== 0 || !preg_match('/^([a-f0-9]{64})\.(css|js)$/D', substr($url, strlen($location['url'])), $match)) continue;
            $response = wp_safe_remote_get($url, ['timeout'=>5, 'redirection'=>0, 'cookies'=>[], 'limit_response_size'=>self::MAX_BYTES + 1]);
            $row = ['name'=>$match[0], 'status'=>0, 'type'=>'', 'matches'=>false, 'usable'=>false];
            if (!is_wp_error($response)) {
                $row['status'] = wp_remote_retrieve_response_code($response);
                $row['type'] = (string) wp_remote_retrieve_header($response, 'content-type');
                $row['matches'] = $row['status'] === 200 && hash('sha256', wp_remote_retrieve_body($response)) === $match[1];
                $row['usable'] = $row['matches'] && (bool) preg_match($match[2] === 'css' ? '~^text/css(?:\s*;|$)~i' : '~^(?:application|text)/(?:javascript|ecmascript|x-javascript)(?:\s*;|$)~i', $row['type']);
            }
            $results[] = $row;
        }
        return $results;
    }

    public static function render() {
        $s = self::settings(); $usage = self::usage();
        echo '<div class="ss-card" id="vela-static-assets"><div class="ss-card-header"><h2>静态资源</h2><p>将已发布的全局和页面 CSS / JS 输出为独立文件，供浏览器跨页面复用。与页面 HTML 缓存独立，默认关闭。</p></div><div class="ss-card-body">';
        if (isset($_GET['assets_updated'])) echo '<p role="status">静态资源设置已保存，HTML 缓存已失效。</p>';
        if (class_exists('Vela_Features')) Vela_Features::notice('static_assets');
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="vela_assets_save">'; wp_nonce_field('vela_assets_save');
        Vela_Admin_UI::toggle('assets[enabled]', '静态资源总开关', $s['enabled']);
        echo '<div class="vela-feature-children"><h3>子功能（关闭总开关仍保留选择）</h3>';
        Vela_Admin_UI::toggle('assets[css]', 'CSS 输出为静态文件', $s['css']);
        Vela_Admin_UI::toggle('assets[js]', 'JavaScript 输出为静态文件', $s['js']);
        echo '</div><p>保留原代码字节和执行顺序，不合并、不压缩、不添加延迟执行。CSS 相对地址 / 片段引用、转义语法，以及依赖内联位置的已知脚本保留内联；草稿预览、未发布或密码页面也保持内联。JS 默认关闭，请按页面交互验证后启用。</p><p>文件写入上传目录，以内容 SHA256 命名；生成失败或空间额度不足会回退内联，不阻止发布。现存 ' . (int) $usage['files'] . ' 个文件，' . esc_html(number_format($usage['bytes'] / 1048576, 2)) . ' MiB（额度 2000 个 / 64 MiB，单项 2 MiB）。启用期间每天清理 30 天未使用的旧文件；关闭不立即删除，可重新开启或随代码恢复重新生成。</p><button class="ss-button ss-button-primary" type="submit">保存静态资源设置</button></form><p class="ss-field-help">仅处理 Vela 专用 CSS / JS 字段，HTML 内手写的 style / script 和第三方资源保持原样。文件按公开资源分发；浏览器缓存时长由主机 / CDN 响应头决定。长期外部 HTML 缓存需与资源保留期协调，可前往<a href="' . esc_url(admin_url('admin.php?page=vela-cache&tab=diagnostics')) . '">缓存诊断</a>验证实际文件 HTTP 与字节。</p></div></div>';
    }
}
