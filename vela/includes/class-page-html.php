<?php
if (!defined('ABSPATH')) exit;

/**
 * Page code is uploaded independently of the WordPress post form.
 * A verified bundle becomes a versioned draft before publication.
 */
final class Vela_Page_HTML {

    const META_KEY = '_vela_page_html';
    const BACKUP_KEY = '_vela_page_html_backup';
    const SAVE_INFO_KEY = '_vela_page_html_save_info';
    const CHUNK_BYTES = 196608;
    const MAX_BYTES = 12582912;
    const MAX_CHUNKS = 80;

    public function __construct() {
        // New pages have an auto-draft object but no post ID in the URL.
        add_action('add_meta_boxes', [$this, 'add_meta_box'], 10, 2);
        add_action('admin_enqueue_scripts', [$this, 'editor_assets']);
        add_filter('manage_page_posts_columns', [$this, 'page_columns']);
        add_action('manage_pages_custom_column', [$this, 'page_column'], 10, 2);
        add_action('admin_notices', [$this, 'paste_contract_notice']);
        add_action('save_post_page', [$this, 'legacy_save'], 10, 2);
        add_filter('the_content', [$this, 'render'], 1);
        add_action('template_redirect', [$this, 'disable_wpautop_for_custom_pages']);

        add_action('wp_ajax_vela_safe_html_refresh_nonce', [$this, 'ajax_refresh_nonce']);
        add_action('wp_ajax_vela_safe_html_init', [$this, 'ajax_init']);
        add_action('wp_ajax_vela_safe_html_chunk', [$this, 'ajax_chunk']);
        add_action('wp_ajax_vela_safe_html_commit', [$this, 'ajax_commit']);
        add_action('wp_ajax_vela_safe_html_restore', [$this, 'ajax_restore']);
        add_action('wp_ajax_vela_safe_html_publish', [$this, 'ajax_publish']);
        add_action('wp_ajax_vela_safe_html_preview', [$this, 'ajax_preview']);
        add_action('wp_head', [$this, 'output_css'], 100);
        add_action('wp_footer', [$this, 'output_js'], 100);
    }

    /**
     * Only render the editor where saving is actually allowed.
     * A visible but unusable editor is what produced "看得见、存不了" 403s.
     */
    public function add_meta_box($post_type = '', $post = null) {
        $post_id = is_object($post) ? (int) $post->ID : (is_scalar($_GET['post'] ?? null) ? absint($_GET['post']) : 0);
        if (!$post_id || get_post_type($post_id) !== 'page') return;
        if (!current_user_can('edit_post', $post_id) || !current_user_can('unfiltered_html')) return;
        add_meta_box(
            'vela_page_html',
            'Vela · 页面渲染引擎',
            [$this, 'render_meta_box'],
            'page',
            'normal',
            'high'
        );
    }

    public function editor_assets($hook) {
        if (!in_array($hook, ['post.php', 'post-new.php'], true)) return;
        $screen = get_current_screen();
        if (!$screen || $screen->post_type !== 'page' || !current_user_can('unfiltered_html')) return;
        wp_enqueue_style('vela-page-editor', VELA_URL . 'assets/page-editor.css', [], VELA_VERSION);
        $modes = [];
        foreach (['vela_raw_html'=>'text/html', 'vela_page_css'=>'text/css', 'vela_page_js'=>'text/javascript'] as $id=>$type) {
            $settings = wp_enqueue_code_editor(['type'=>$type, 'codemirror'=>['lint'=>false]]);
            if ($settings) $modes[$id] = $settings;
        }
        $dependencies = $modes ? ['code-editor'] : [];
        if ($screen->is_block_editor()) $dependencies[] = 'wp-data';
        wp_enqueue_script('vela-page-editor', VELA_URL . 'assets/page-editor.js', $dependencies, VELA_VERSION, true);
        wp_add_inline_script('vela-page-editor', 'window.velaPageModes = ' . wp_json_encode($modes, JSON_HEX_TAG) . ';', 'before');
    }

    public function page_columns($columns) {
        if (current_user_can('unfiltered_html')) $columns['vela_code'] = 'Vela · 正文与代码';
        return $columns;
    }

    private static function source_label(array $status, array $fallback) {
        if (!self::theme_ready()) return 'WordPress 正文（主题未启用）';
        if ($status['live'] !== '' && !is_string($status['live_snapshot']['data']['html'] ?? null)) return '正式版本待检查';
        $html = $status['live_snapshot']['data']['html'] ?? $fallback['html'];
        return trim($html) !== '' ? 'Vela HTML' : 'WordPress 正文';
    }

    public function page_column($column, $id) {
        if ($column !== 'vela_code') return;
        $resource = 'page_' . (int) $id;
        if (!Vela_Code_Releases::allowed($resource)) { echo '—'; return; }
        $fallback = Vela_Code_Releases::fallback($resource);
        $status = Vela_Code_Releases::release_status($resource, $fallback, true);
        $label = $status['invalid'] ? '快照待检查' : ($status['changed'] ? '草稿待发布' : ($status['state']['draft'] === '' ? '无代码草稿' : '草稿与正式版一致'));
        echo '<strong>' . esc_html(self::source_label($status, $fallback)) . '</strong><br>';
        echo ($status['managed'] ? '联合发布' : '独立发布') . ' · ' . ($status['live'] ? '<code>' . esc_html(substr($status['live'], 0, 8)) . '</code>' : '未建版本');
        echo '<br>' . esc_html($label);
    }

    public static function page_summary($id, array $status, array $fallback) {
        $post = get_post($id);
        $key = get_post_status($id);
        $label = get_post_status_object($key)->label ?? $key;
        if ($key === 'publish' && !empty($post->post_password)) $label = '密码保护';
        $draft_html = $status['draft_snapshot']['data']['html'] ?? $fallback['html'];
        $html = '<p data-vela-draft-ref="' . esc_attr(substr($status['state']['draft'], 0, 8)) . '" data-vela-empty="' . (trim($draft_html) === '' ? '1' : '0') . '">WordPress 页面 · <strong data-vela-post-status>' . esc_html($label) . '</strong>　正文来源 · <strong>'
            . esc_html(self::source_label($status, $fallback)) . '</strong></p>';
        if ($key === 'auto-draft') $html .= '<p data-vela-new-page>请先在 WordPress 保存页面草稿，再进行统一预览和发布。单独保存代码不会保留自动草稿页面。</p>';
        return $html;
    }

    public function render_meta_box($post) {
        $resource = 'page_' . $post->ID;
        $fallback = Vela_Code_Releases::fallback($resource);
        $draft = Vela_Code_Releases::data($resource, $fallback, true);
        $state = Vela_Code_Releases::state($resource, $fallback);
        if (class_exists('Vela_Site_Releases')) $state['live'] = Vela_Site_Releases::live_ref($resource, $state['live']);
        $html = $draft['html'];
        $base_hash = hash('sha256', $html);
        $has_backup = metadata_exists('post', $post->ID, self::BACKUP_KEY);
        Vela_Admin_UI::styles();
        wp_nonce_field('vela_save_page_html', 'vela_page_html_nonce');
        ?>
        <div id="vela-safe-html-editor"
             class="ss-admin ss-embedded"
             data-post-id="<?php echo esc_attr($post->ID); ?>"
             data-chunk-bytes="<?php echo (int) self::CHUNK_BYTES; ?>"
             data-max-bytes="<?php echo (int) self::MAX_BYTES; ?>"
             data-base-hash="<?php echo esc_attr($base_hash); ?>"
             data-revision="<?php echo esc_attr($state['revision']); ?>"
             data-ajax-url="<?php echo esc_url(admin_url('admin-ajax.php')); ?>"
             data-refresh-action="vela_safe_html_refresh_nonce">
            <div class="ss-card vela-code-controls">
                <div id="vela-page-code-status"><?php echo Vela_Code_Releases::status_html($resource, $fallback); ?></div>
                <p id="vela-page-seo-state" role="status">SEO 随 WordPress 页面更新保存，独立于代码版本。</p>
                <a href="#vela-page-history-panel">查看历史版本与导出</a>
            </div>
            <p id="vela-live-save">编辑器正在载入。若此提示持续显示，请刷新后再编辑。</p>
            <p>
                粘贴该页面的原生 HTML 片段。页眉、页脚、文章模板和全局弹窗由「站点模板」统一管理，此处只写正文区域。
                跨页链接请写为 <code>{{home_url}}contact/</code>（首页地址自带末尾斜杠），跳到其他页面的锚点可写为 <code>{{home_url}}test/#quote</code>；本页锚点使用 <code>#quote</code>。<code>contact/</code> 会按当前页面目录拼接。
            </p>
            <div class="vela-editor-tools">
                <button type="button" class="ss-button" id="vela-highlight" aria-pressed="false" hidden>开启代码高亮</button>
                <label for="vela-find-code">查找代码</label>
                <input id="vela-find-code" type="search" autocomplete="off" placeholder="区分大小写">
                <button type="button" class="ss-button" id="vela-find-next">查找下一个</button>
                <span id="vela-editor-help" role="status"></span>
            </div>
            <label for="vela_raw_html">页面 HTML</label>
            <textarea id="vela_raw_html" spellcheck="false" class="ss-editor"
                      placeholder="在此粘贴页面 HTML..."><?php echo esc_textarea($html); ?></textarea>
            <label for="vela_page_css">页面 CSS</label>
            <textarea id="vela_page_css" spellcheck="false" class="ss-editor" rows="6" placeholder="填写 CSS，不含 style 标签"><?php echo esc_textarea($draft['css'] ?? ''); ?></textarea>
            <label for="vela_page_js">页面 JavaScript</label>
            <textarea id="vela_page_js" spellcheck="false" class="ss-editor" rows="6" placeholder="填写 JavaScript，不含 script 标签"><?php echo esc_textarea($draft['js'] ?? ''); ?></textarea>
            <input type="hidden" name="vela_raw_html_b64" id="vela_raw_html_b64" value="">
            <div class="ss-embedded-toolbar">
                <button type="button" class="ss-button" id="vela-safe-html-save">保存代码草稿</button>
                <button type="button" class="ss-button" id="vela-safe-html-preview">预览代码草稿</button>
                <?php if (current_user_can('publish_pages')) : ?>
                    <?php if (class_exists('Vela_Site_Releases') && Vela_Site_Releases::manages('page_' . (int)$post->ID)) : ?>
                        <p class="ss-notice ss-notice--info" role="status">此页面由当前 Site Release 管理，请到 <a href="<?php echo esc_url(admin_url('admin.php?page=vela-releases')); ?>">联合发布</a>发布或回滚。</p>
                    <?php else : ?><button type="button" class="ss-button ss-button-primary" id="vela-safe-html-publish">发布页面代码</button><?php endif; ?>
                <?php endif; ?>
                <?php if ($has_backup) : ?>
                    <button type="button" class="ss-button" id="vela-safe-html-restore">载入旧备份为草稿</button>
                <?php endif; ?>
                <span id="vela-safe-html-size" style="color:#64748b;font-size:12px;"></span>
                <span id="vela-safe-html-status" role="status" aria-live="polite" style="font-weight:600;color:#2563eb;">代码已载入</span>
            </div>
            <p class="ss-editor-caption">
                自动保存只更新代码草稿。HTML、CSS、JS 一起预览和发布；发布代码不改变 WordPress 页面的发布状态。页面 CSS 在全局 CSS 之后输出，JS 在页面末尾输出；CSS 仍需自行限定选择器范围。
            </p>
            <?php Vela_Page_Preview::controls(); ?>
            <div id="vela-paste-contract" class="ss-notice ss-notice--warning" role="status" aria-live="polite" style="white-space:pre-line" hidden></div>
            <div id="vela-page-history-panel" class="ss-card vela-code-controls" tabindex="-1">
            <h3>历史版本与导出</h3>
            <?php $history_available = false; ?>
            <?php if (!class_exists('Vela_Site_Releases') || !Vela_Site_Releases::manages($resource)) : ?>
            <label>正式版本 <select id="vela-page-history" style="width:100%;max-width:100%">
                <?php foreach (array_unique(array_merge([$state['live']], $state['history'])) as $ref) : $snapshot = Vela_Code_Releases::snapshot($ref); if (!$snapshot) continue; $history_available = true; ?>
                    <option value="<?php echo esc_attr($ref); ?>"><?php echo esc_html(Vela_Code_Releases::version_label($ref, $state['live'])); ?></option>
                <?php endforeach; ?>
            </select></label>
            <button type="button" class="ss-button" id="vela-page-history-restore" <?php disabled(!$history_available); ?>>载入版本为草稿</button>
            <?php endif; ?>
            <div class="vela-page-export">
                <?php if (class_exists('Vela_Site_Releases') && Vela_Site_Releases::manages($resource)) : ?>
                    <p class="ss-field-help">此页面由当前联合发布管理，单页导出不包含发布链。请到
                        <a href="<?php echo esc_url(admin_url('admin.php?page=vela-releases&tab=backup')); ?>">联合发布 → 代码备份</a>
                        导出整组代码。</p>
                <?php else : ?>
                    <?php $export_url = admin_url('admin-post.php?action=vela_page_html_export&post_id=' . (int) $post->ID
                        . '&_wpnonce=' . rawurlencode(wp_create_nonce('vela_page_html_export_' . $post->ID))); ?>
                    <a class="ss-button" href="<?php echo esc_url($export_url); ?>">下载页面代码导出（JSON）</a>
                    <p class="ss-field-help">导出正式版、草稿、最近 10 个版本和逐项校验值；只含本页 HTML / CSS / JS，
                        不含 WordPress 正文、字段、媒体、SEO、站点模板或发布链。只读，不改变当前版本；
                        无导入、无跨站映射；超过 16 MiB 或快照缺失时停止，不会截断。</p>
                <?php endif; ?>
            </div>
            </div>
            <div id="vela-code-confirmation" hidden role="region" aria-labelledby="vela-code-confirmation-title" class="ss-card" style="padding:16px;margin-top:16px">
                <h3 id="vela-code-confirmation-title">代码操作确认</h3>
                <p id="vela-code-confirmation-message"></p>
                <button type="button" class="ss-button" id="vela-code-confirm-cancel" aria-describedby="vela-code-confirmation-message">取消操作</button>
                <button type="button" class="ss-button ss-button-primary" id="vela-code-confirm-accept" aria-describedby="vela-code-confirmation-message">确认继续</button>
            </div>
        </div>
        <?php
    }
    private function nonce_action($post_id) {
        return 'vela_safe_html_save_' . absint($post_id);
    }

    private function error($message, $status = 400, $code = 'save_failed') {
        wp_send_json_error(['message' => $message, 'code' => $code], $status);
    }

    private function validate_post($require_nonce = true) {
        $post_id = absint($_POST['post_id'] ?? 0);
        if (!$post_id || get_post_type($post_id) !== 'page') $this->error('页面编号无效。', 400, 'invalid_post');
        if (!current_user_can('edit_post', $post_id) || !current_user_can('unfiltered_html')) {
            $this->error('当前账号没有保存完整页面代码的权限。', 403, 'forbidden');
        }
        if ($require_nonce) {
            $nonce = sanitize_text_field(wp_unslash($_POST['nonce'] ?? ''));
            if (!$nonce || !wp_verify_nonce($nonce, $this->nonce_action($post_id))) {
                $this->error('保存凭证已过期，请重新登录或刷新编辑页面。', 403, 'nonce_expired');
            }
        }
        return $post_id;
    }

    private function upload_meta_key($upload_id) {
        return 'vela_shm_' . md5((string) $upload_id);
    }

    private function upload_chunk_key($upload_id, $index) {
        return 'vela_shc_' . md5((string) $upload_id . ':' . absint($index));
    }

    private function cleanup_upload($upload_id, $known_total = 0) {
        $meta_key = $this->upload_meta_key($upload_id);
        $meta = get_transient($meta_key);
        $total = $known_total ?: (is_array($meta) ? absint($meta['total_chunks'] ?? 0) : 0);
        if (!$total) $total = self::MAX_CHUNKS;
        $total = min(max($total, 0), self::MAX_CHUNKS);
        for ($i = 0; $i < $total; $i++) delete_transient($this->upload_chunk_key($upload_id, $i));
        delete_transient($meta_key);
    }

    public function ajax_refresh_nonce() {
        $post_id = $this->validate_post(false);
        $referer = wp_get_referer();
        $origin = sanitize_text_field(wp_unslash($_SERVER['HTTP_ORIGIN'] ?? ''));
        $source_url = $origin ?: $referer;
        $referer_host = $source_url ? strtolower((string) wp_parse_url($source_url, PHP_URL_HOST)) : '';
        $admin_host = strtolower((string) wp_parse_url(admin_url(), PHP_URL_HOST));
        $fetch_site = strtolower(sanitize_text_field($_SERVER['HTTP_SEC_FETCH_SITE'] ?? ''));
        if (!$referer_host || !$admin_host || !hash_equals($admin_host, $referer_host)) {
            $this->error('保存请求来源验证失败，请刷新编辑页面。', 403, 'bad_origin');
        }
        if ($fetch_site && !in_array($fetch_site, ['same-origin', 'same-site', 'none'], true)) {
            $this->error('跨站保存请求已被拒绝。', 403, 'bad_origin');
        }
        wp_send_json_success(['nonce' => wp_create_nonce($this->nonce_action($post_id))]);
    }

    public function ajax_init() {
        $post_id = $this->validate_post(true);
        $expected_bytes = absint($_POST['expected_bytes'] ?? 0);
        $total_chunks = absint($_POST['total_chunks'] ?? 0);
        $base_hash = strtolower(sanitize_text_field(wp_unslash($_POST['base_hash'] ?? '')));
        $input_hash = strtolower(sanitize_text_field(wp_unslash($_POST['input_hash'] ?? '')));
        if ($expected_bytes > self::MAX_BYTES || $total_chunks < 1 || $total_chunks > self::MAX_CHUNKS) {
            $this->error('页面代码超过安全保存上限。', 413, 'too_large');
        }
        if (!preg_match('/^[a-f0-9]{64}$/', $base_hash) || !preg_match('/^[a-f0-9]{64}$/', $input_hash)) {
            $this->error('页面代码校验信息无效。', 400, 'bad_hash');
        }

        $fallback = Vela_Code_Releases::fallback('page_' . $post_id);
        $state = Vela_Code_Releases::state('page_' . $post_id, $fallback);
        $base_revision = is_string($_POST['base_revision'] ?? null) ? wp_unslash($_POST['base_revision']) : '';
        if (!hash_equals($state['revision'], $base_revision) || ($_POST['payload_type'] ?? '') !== 'bundle-v1')
            $this->error('编辑器版本已过期，请保留当前代码后刷新页面。', 409, 'conflict');
        $current = Vela_Code_Releases::data('page_' . $post_id, $fallback, true)['html'];
        if (!hash_equals(hash('sha256', $current), $base_hash)) {
            $this->error('该页面已在其他窗口或设备更新。请先复制当前编辑框代码，再刷新页面后重新修改。', 409, 'conflict');
        }

        $user_id = get_current_user_id();
        $user_upload_key = 'vela_safe_html_upload_' . $post_id;
        $old_upload_id = (string) get_user_meta($user_id, $user_upload_key, true);
        if ($old_upload_id) $this->cleanup_upload($old_upload_id);

        $upload_id = str_replace('-', '', wp_generate_uuid4());
        $meta = [
            'post_id' => $post_id,
            'user_id' => $user_id,
            'expected_bytes' => $expected_bytes,
            'total_chunks' => $total_chunks,
            'base_hash' => $base_hash,
            'base_revision' => $base_revision,
            'input_hash' => $input_hash,
            'created_at' => time(),
        ];
        set_transient($this->upload_meta_key($upload_id), $meta, 30 * MINUTE_IN_SECONDS);
        update_user_meta($user_id, $user_upload_key, $upload_id);
        wp_send_json_success(['upload_id' => $upload_id]);
    }

    private function get_upload($post_id, $upload_id) {
        if (!preg_match('/^[a-f0-9]{32}$/', $upload_id)) $this->error('上传编号无效。', 400, 'bad_upload');
        $meta = get_transient($this->upload_meta_key($upload_id));
        if (!is_array($meta) || empty($meta['base_revision']) || absint($meta['post_id'] ?? 0) !== $post_id || absint($meta['user_id'] ?? 0) !== get_current_user_id()) {
            $this->error('本次上传已失效，请重新保存。', 410, 'upload_expired');
        }
        return $meta;
    }

    public function ajax_chunk() {
        $post_id = $this->validate_post(true);
        $upload_id = strtolower(sanitize_text_field(wp_unslash($_POST['upload_id'] ?? '')));
        $meta = $this->get_upload($post_id, $upload_id);
        $index = absint($_POST['chunk_index'] ?? 0);
        if ($index >= absint($meta['total_chunks'])) $this->error('分块顺序无效。', 400, 'bad_chunk');
        $chunk_b64 = wp_unslash($_POST['chunk'] ?? '');
        $chunk = base64_decode($chunk_b64, true);
        if ($chunk === false || strlen($chunk) > self::CHUNK_BYTES) {
            $this->error('页面代码分块损坏或过大。', 400, 'bad_chunk');
        }
        // Store ASCII Base64 in transients so a UTF-8 database boundary never cuts a multibyte character.
        set_transient($this->upload_chunk_key($upload_id, $index), $chunk_b64, 30 * MINUTE_IN_SECONDS);
        wp_send_json_success(['chunk_index' => $index]);
    }
    public function ajax_commit() {
        $post_id = $this->validate_post(true);
        $upload_id = strtolower(sanitize_text_field(wp_unslash($_POST['upload_id'] ?? '')));
        $meta = $this->get_upload($post_id, $upload_id);

        $resource = 'page_' . $post_id;
        $fallback = Vela_Code_Releases::fallback($resource);
        $current = Vela_Code_Releases::data($resource, $fallback, true)['html'];
        if (!hash_equals(hash('sha256', $current), (string) $meta['base_hash'])) {
            $this->cleanup_upload($upload_id, absint($meta['total_chunks']));
            $this->error('保存期间页面已被其他窗口更新，本次未覆盖数据库。', 409, 'conflict');
        }

        $html = '';
        $total = absint($meta['total_chunks']);
        for ($i = 0; $i < $total; $i++) {
            $chunk_b64 = get_transient($this->upload_chunk_key($upload_id, $i));
            if ($chunk_b64 === false) {
                $this->cleanup_upload($upload_id, $total);
                $this->error('页面代码分块不完整，请重新保存。', 400, 'missing_chunk');
            }
            $chunk = base64_decode($chunk_b64, true);
            if ($chunk === false || strlen($chunk) > self::CHUNK_BYTES) {
                $this->cleanup_upload($upload_id, $total);
                $this->error('页面代码分块校验失败，原页面没有被覆盖。', 400, 'bad_chunk');
            }
            $html .= $chunk;
            if (strlen($html) > self::MAX_BYTES) {
                $this->cleanup_upload($upload_id, $total);
                $this->error('组装后的页面代码超过安全上限。', 413, 'too_large');
            }
        }

        if (strlen($html) !== absint($meta['expected_bytes']) || !hash_equals(hash('sha256', $html), (string) $meta['input_hash'])) {
            $this->cleanup_upload($upload_id, $total);
            $this->error('页面代码完整性校验失败，原页面没有被覆盖。', 400, 'checksum_failed');
        }

        $bundle = json_decode($html, true);
        if (!is_array($bundle) || array_keys($bundle) !== ['html','css','js']
            || count(array_filter($bundle, 'is_string')) !== 3) {
            $this->cleanup_upload($upload_id, $total);
            $this->error('页面代码草稿格式无效。', 400, 'invalid_bundle');
        }
        // Report the shell rewrite from the original bytes; saving is never blocked by it.
        $paste_contract = self::paste_report_message(self::paste_report($bundle['html']));
        $bundle['html'] = wp_unslash($this->prepare_for_storage($bundle['html'], true));
        // Raw CSS/JS are inserted in raw-text tags; closing tags are not allowed.
        if (preg_match('~</style\b~i', $bundle['css']) || preg_match('~</script\b~i', $bundle['js'])) {
            $this->cleanup_upload($upload_id, $total);
            $this->error('CSS / JS 请填写纯代码，结束标签需要转义。', 400, 'invalid_bundle');
        }
        $result = Vela_Code_Releases::save_draft($resource, $fallback, $bundle, $meta['base_revision']);
        $this->cleanup_upload($upload_id, $total);
        if (is_wp_error($result)) $this->error($result->get_error_message(), 409, $result->get_error_code());
        delete_user_meta(get_current_user_id(), 'vela_safe_html_upload_' . $post_id);
        wp_send_json_success(array_merge($this->code_status_response($resource, $fallback), ['stored_hash'=>hash('sha256', $bundle['html']), 'stored_bytes'=>strlen(wp_json_encode($bundle)), 'revision'=>$result['revision'], 'paste_contract'=>$paste_contract]));
    }

    public function ajax_restore() {
        $post_id = $this->validate_post(true);
        $resource = 'page_' . $post_id; $fallback = Vela_Code_Releases::fallback($resource);
        $revision = is_string($_POST['base_revision'] ?? null) ? wp_unslash($_POST['base_revision']) : '';
        $ref = is_string($_POST['snapshot'] ?? null) ? wp_unslash($_POST['snapshot']) : '';
        if ($ref !== '') $result = Vela_Code_Releases::restore($resource, $fallback, $revision, $ref);
        else {
            if (!metadata_exists('post', $post_id, self::BACKUP_KEY)) $this->error('没有旧版代码备份。', 404, 'no_backup');
            $draft = Vela_Code_Releases::data($resource, $fallback, true);
            $draft['html'] = (string) get_post_meta($post_id, self::BACKUP_KEY, true);
            $result = Vela_Code_Releases::save_draft($resource, $fallback, $draft, $revision);
        }
        if (is_wp_error($result)) $this->error($result->get_error_message(), 409, $result->get_error_code());
        // Return the selected snapshot so a code restore never reloads unsaved post/SEO fields.
        $restored = $result['draft'] === '' ? $fallback : (Vela_Code_Releases::snapshot($result['draft'])['data'] ?? null);
        if (!is_array($restored) || !is_string($restored['html'] ?? null)) {
            $this->error('草稿已切换，无法读取快照。请保留输入并重新打开页面核对。', 409, 'conflict');
        }
        wp_send_json_success(array_merge($this->code_status_response($resource, $fallback), [
            'revision'=>$result['revision'], 'restored'=>$restored, 'stored_hash'=>hash('sha256', $restored['html'])
        ]));
    }

    public function ajax_publish() {
        $post_id = $this->validate_post(true);
        if (!current_user_can('publish_pages')) $this->error('当前账号没有发布页面代码的权限。', 403, 'forbidden');
        if (!self::theme_ready()) $this->error('当前站点没有启用 Vela Theme，页面代码不会在前台输出，因此不能发布。请先到「Vela → 站点模板」安装并启用 Vela Theme，再发布页面代码；WordPress 页面正文不受影响。', 409, 'theme_required');
        $resource = 'page_' . $post_id; $fallback = Vela_Code_Releases::fallback($resource);
        $revision = is_string($_POST['base_revision'] ?? null) ? wp_unslash($_POST['base_revision']) : '';
        $result = Vela_Code_Releases::publish($resource, $fallback, $revision);
        if (is_wp_error($result)) $this->error($result->get_error_message(), 409, $result->get_error_code());
        wp_send_json_success(array_merge($this->code_status_response($resource, $fallback), ['revision'=>$result['revision']]));
    }

    private function code_status_response($resource, array $fallback) {
        $state = Vela_Code_Releases::state($resource, $fallback);
        if (class_exists('Vela_Site_Releases')) $state['live'] = Vela_Site_Releases::live_ref($resource, $state['live']);
        $history = [];
        foreach (array_unique(array_merge([$state['live']], $state['history'])) as $ref) {
            $snapshot = Vela_Code_Releases::snapshot($ref); if (!$snapshot) continue;
            $history[] = ['ref'=>$ref, 'label'=>Vela_Code_Releases::version_label($ref, $state['live'])];
        }
        return ['status_html'=>Vela_Code_Releases::status_html($resource, $fallback), 'history'=>$history];
    }

    public function ajax_preview() {
        $post_id = $this->validate_post(true);
        $resource = 'page_' . $post_id; $fallback = Vela_Code_Releases::fallback($resource);
        $revision = is_string($_POST['base_revision'] ?? null) ? wp_unslash($_POST['base_revision']) : '';
        $state = Vela_Code_Releases::state($resource, $fallback);
        if (!hash_equals($state['revision'], $revision)) $this->error('草稿已更新，请重新加载。', 409, 'conflict');
        if (isset($_POST['unified'])) {
            if (!Vela_Code_Releases::allowed('site')) $this->error('当前账号无权预览站点模板。', 403, 'forbidden');
            $sample = $_POST['sample_id'] ?? '';
            if ($_POST['unified'] !== '1' || !is_string($sample) || !preg_match('/^(0|[1-9][0-9]*)$/D', $sample) || (string) (int) $sample !== $sample) {
                $this->error('请选择有效的样例内容。', 400, 'invalid_sample');
            }
            $url = Vela_Site_Releases::page_preview_url($post_id, $revision, (int) $sample);
            if (is_wp_error($url)) $this->error($url->get_error_message(), 409, $url->get_error_code());
            wp_send_json_success(['url'=>$url]);
        }
        wp_send_json_success(['url'=>Vela_Code_Releases::preview_url($resource, $fallback, get_preview_post_link($post_id))]);
    }

    public function legacy_save($post_id, $post) {
        if (!isset($_POST['vela_page_html_nonce']) || !is_string($_POST['vela_page_html_nonce'])) return;
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['vela_page_html_nonce'])), 'vela_save_page_html')) return;
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) return;
        if (!current_user_can('edit_post', $post_id) || !current_user_can('unfiltered_html')) return;
        if (empty($_POST['vela_raw_html_b64'])) return;

        $decoded = base64_decode(wp_unslash($_POST['vela_raw_html_b64']), true);
        if ($decoded === false || strlen($decoded) > self::CHUNK_BYTES) return;
        // Old editor windows must not bypass the new draft/publish workflow. The
        // same paste contract is still reported, so an outdated window is not silent.
        $report = self::paste_report($decoded);
        if ($report['stripped'] || $report['kept']) set_transient(self::paste_notice_key($post_id), $report, 5 * MINUTE_IN_SECONDS);
        return;
    }

    private static function paste_notice_key($post_id) {
        return 'vela_paste_contract_' . get_current_user_id() . '_' . absint($post_id);
    }

    /** One-shot admin notice for the legacy form path; the AJAX path reports inline. */
    public function paste_contract_notice() {
        if (!function_exists('get_current_screen')) return;
        $screen = get_current_screen();
        if (!$screen || $screen->base !== 'post' || $screen->post_type !== 'page') return;
        $post_id = is_scalar($_GET['post'] ?? null) ? absint($_GET['post']) : 0;
        if (!$post_id || get_post_type($post_id) !== 'page' || !current_user_can('edit_post', $post_id)) return;
        $report = get_transient(self::paste_notice_key($post_id));
        if (!is_array($report)) return;
        delete_transient(self::paste_notice_key($post_id));
        $message = self::paste_report_message($report, true);
        if ($message === '') return;
        echo '<div class="ss-notice ss-notice--warning" role="status"><p>' . nl2br(esc_html($message)) . '</p></div>';
    }

    /** The page renderer, its CSS/JS and code publishing all require the bundled theme. */
    public static function theme_ready() {
        return class_exists('Vela_Site_Admin') ? Vela_Site_Admin::theme_active() : get_stylesheet() === 'vela-shell';
    }

    /**
     * Describe the rewrite prepare_for_storage() is about to perform.
     * Detection runs on the original bytes, before any shell element is removed.
     */
    public static function paste_report($html) {
        $html = (string) $html;
        $report = ['stripped' => [], 'kept' => []];
        // Mirror prepare_for_storage(): each pattern below removes exactly one shell token.
        foreach ([
            ['/^\s*<!doctype\s+html[^>]*>/is', '<!doctype html>'],
            ['/<html\b[^>]*>/is', '<html> 开始标签'],
            ['/<\/html\s*>/is', '</html> 结束标签'],
            ['/<body\b[^>]*>/is', '<body> 开始标签'],
            ['/<\/body\s*>/is', '</body> 结束标签'],
        ] as $rule) if (preg_match($rule[0], $html)) $report['stripped'][] = $rule[1];
        $has_head = preg_match('/<head\b[^>]*>(.*?)<\/head>/is', $html, $head) === 1;
        $head_html = $has_head ? (string) $head[1] : '';
        if ($has_head) {
            $detail = [];
            $titles = preg_match_all('/<title\b[^>]*>.*?<\/title\s*>/is', $head_html);
            $metas = preg_match_all('/<meta\b[^>]*>/is', $head_html);
            if ($titles) $detail[] = '<title> ' . (int) $titles . ' 个';
            if ($metas) $detail[] = '<meta> ' . (int) $metas . ' 个';
            $report['stripped'][] = '<head> / </head> 外壳' . ($detail ? '（含 ' . implode('、', $detail) . '）' : '');
        }
        foreach (self::head_assets($head_html) as $asset) $report['kept'][] = self::asset_label($asset);
        return $report;
    }

    /** One readable message shared by the editor status area and the legacy notice. */
    public static function paste_report_message(array $report, $legacy = false) {
        if (empty($report['stripped']) && empty($report['kept'])) return '';
        $lines = [$legacy
            ? '旧表单提交的完整文档没有保存（旧保存路径已停用）；用新编辑器保存时会这样处理：'
            : '本次粘贴含完整 HTML 文档，已按「站点壳 + 正文片段」保存：'];
        if (!empty($report['stripped'])) $lines[] = '已剥离：' . implode('；', $report['stripped']);
        $lines[] = empty($report['kept'])
            ? '已保留：无 head 内的 link / style / script。'
            : '已保留（原样放在正文片段最前）：' . implode('；', $report['kept']);
        $lines[] = 'title、meta description 与 Open Graph 不随正文保存，请点击编辑器顶栏「SEO」补充。';
        return implode("\n", $lines);
    }

    private function prepare_for_storage($html, $is_base64_transport = false) {
        if ($html === '' || $html === null) return '';
        if (!$is_base64_transport) $html = wp_unslash($html);

        // Vela renders the document shell, header and footer. A pasted full
        // HTML document is normalized to a fragment, but its head assets are kept.
        // Keep this pattern list in sync with paste_report(), which describes it.
        $head_html = '';
        if (preg_match('/<head\b[^>]*>(.*?)<\/head>/is', $html, $head_matches)) $head_html = (string) $head_matches[1];
        $head_assets = self::head_assets($head_html);

        $html = preg_replace('/^\s*<!doctype\s+html[^>]*>/is', '', (string) $html);
        $html = preg_replace('/<head\b[^>]*>.*?<\/head>/is', '', $html);
        $html = preg_replace('/<\/?html\b[^>]*>/is', '', $html);
        $html = preg_replace('/<\/?body\b[^>]*>/is', '', $html);
        $html = trim($html);
        if ($head_assets) {
            $html = implode("\n", $head_assets) . "\n" . $html;
        }

        return wp_slash($html);
    }

    /** Preserved head assets: link / style / script blocks inside the pasted <head>. */
    private static function head_assets($head_html) {
        if ($head_html === '') return [];
        if (!preg_match_all('/<(?:link\b[^>]*>|style\b[^>]*>.*?<\/style>|script\b[^>]*>.*?<\/script>)/is', $head_html, $asset_matches)) return [];
        return array_map('trim', $asset_matches[0]);
    }

    /** Short label for one preserved asset, bounded so the notice stays readable. */
    private static function asset_label($asset) {
        $label = preg_match('/^<([a-z]+)/i', $asset, $tag) ? '<' . strtolower($tag[1]) . '>' : '资源';
        $detail = '';
        foreach (['href', 'src', 'id'] as $name) {
            if (preg_match('/\s' . $name . '\s*=\s*(["\'])(.*?)\1/is', $asset, $found)) { $detail = $found[2]; break; }
        }
        if ($detail === '' && strpos($label, 'style') !== false) $detail = strlen($asset) . ' 字节';
        $value = $detail === '' ? $label : $label . ' ' . $detail;
        if (strlen($value) > 160) {
            $value = substr($value, 0, 160);
            while ($value !== '' && !preg_match('//u', $value)) $value = substr($value, 0, -1);
            $value .= '…';
        }
        return $value;
    }

    public function disable_wpautop_for_custom_pages() {
        if (!self::theme_ready()) return;
        if (is_singular('page') && !post_password_required(get_the_ID()) && self::get_custom_html(get_the_ID()) !== '') {
            remove_filter('the_content', 'wpautop');
            remove_filter('the_content', 'wptexturize');
        }
    }

    public static function get_custom_html($post_id) {
        $resource = 'page_' . $post_id;
        $html = Vela_Code_Releases::data($resource, Vela_Code_Releases::fallback($resource))['html'];
        return trim($html) === '' ? '' : $html;
    }

    /** Resolve the explicit site-home token without consuming other template syntax. */
    public static function render_home_url($html) {
        if (strpos($html, '{{') === false) return $html;
        return preg_replace_callback('/\{\{\s*home_url\s*\}\}/', function () {
            return esc_url(home_url('/'));
        }, $html);
    }

    public function output_css() {
        if (!self::theme_ready()) return;
        if (!is_singular('page')) return;
        $id = get_queried_object_id(); if (!$id || post_password_required($id)) return;
        $resource = 'page_' . $id;
        $data = Vela_Code_Releases::data($resource, Vela_Code_Releases::fallback($resource));
        if (trim($data['css'] ?? '') !== '') echo Vela_Static_Assets::markup('css', $resource, $data['css'], 'vela-page-css');
    }

    public function output_js() {
        if (!self::theme_ready()) return;
        if (!is_singular('page')) return;
        $id = get_queried_object_id(); if (!$id || post_password_required($id)) return;
        $resource = 'page_' . $id;
        $data = Vela_Code_Releases::data($resource, Vela_Code_Releases::fallback($resource));
        if (trim($data['js'] ?? '') !== '') echo Vela_Static_Assets::markup('js', $resource, $data['js'], 'vela-page-js');
    }

    public function render($content) {
        // Without the bundled theme the Vela fragment would sit inside another
        // theme's shell: fall back to the WordPress body instead of a mixed page.
        if (!self::theme_ready()) return $content;
        $post_id = get_the_ID();
        if (!$post_id || !is_singular('page') || post_password_required($post_id)) return $content;
        $html = self::get_custom_html($post_id);
        return self::render_home_url($html === '' ? $content : $html);
    }
}
