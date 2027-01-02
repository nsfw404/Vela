<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/class-schema.php';
require_once dirname(__DIR__) . '/class-admin-ui.php';

/** SEO fields are content data, independent of code drafts and snapshots. */
final class Vela_SEO_Metadata {
    const META_KEY = '_vela_seo_metadata';
    const OPTION = 'vela_seo_metadata_settings';
    private $head_level = 0;

    public function __construct() {
        add_action('save_post', [$this, 'save_post'], 12, 2);
        add_action('admin_post_vela_seo_metadata_save', [$this, 'save_settings']);
        add_action('admin_enqueue_scripts', [$this, 'editor_assets']);
        add_action('admin_init', [$this, 'migrate_static_home']);
        add_filter('post_row_actions', [$this, 'row_actions'], 10, 2);
        add_filter('page_row_actions', [$this, 'row_actions'], 10, 2);
        add_filter('pre_get_document_title', [$this, 'document_title'], 20);
        add_filter('wp_robots', [$this, 'robots'], 20);
        add_action('wp_head', [$this, 'begin_head'], -9999);
        add_action('wp_head', [$this, 'output_head'], 5);
        add_action('wp_head', [$this, 'end_head'], PHP_INT_MAX);
    }

    public static function defaults() {
        return ['enabled'=>true, 'social_enabled'=>true, 'schema_enabled'=>true,
            'title_enabled'=>true, 'description_enabled'=>true, 'canonical_enabled'=>true, 'custom_schema_enabled'=>true,
            'robots_enabled'=>true, 'og_enabled'=>true, 'twitter_enabled'=>true,
            'home_title'=>'', 'home_description'=>'', 'default_image'=>'', 'templates'=>[]];
    }

    public static function settings() {
        return wp_parse_args((array) get_option(self::OPTION, []), self::defaults());
    }

    public static function fields() {
        return ['title'=>'', 'description'=>'', 'canonical'=>'', 'og_title'=>'',
            'og_description'=>'', 'og_image'=>'', 'twitter_title'=>'',
            'twitter_description'=>'', 'twitter_image'=>'', 'twitter_card'=>'summary_large_image',
            'nofollow'=>false, 'schema'=>''] + Vela_SEO_Schema::defaults();
    }

    public static function values($id) {
        return wp_parse_args((array) get_post_meta($id, self::META_KEY, true), self::fields());
    }

    public static function static_home_id() {
        return get_option('show_on_front') === 'page' ? (int) get_option('page_on_front') : 0;
    }

    /** Migrate 0.9.1 fallback fields once; never overwrite a page override. */
    public function migrate_static_home() {
        if (!current_user_can('manage_options') || get_option('vela_seo_static_home_migrated')) return;
        $id = self::static_home_id();
        $post = $id ? get_post($id) : null;
        if (!$post || $post->post_type !== 'page' || !current_user_can('edit_post', $id)) return;
        $old = self::values($id);
        $values = $old;
        $settings = self::settings();
        foreach (['title', 'description'] as $field) {
            if ($values[$field] === '') $values[$field] = $settings['home_' . $field];
        }
        if ($values !== $old && !update_post_meta($id, self::META_KEY, wp_slash($values))) return;
        update_option('vela_seo_static_home_migrated', $id, false);
    }

    public function row_actions($actions, $post) {
        if ($post->post_type !== 'attachment' && post_type_supports($post->post_type, 'editor') && current_user_can('edit_post', $post->ID)) {
            $actions['vela_seo'] = '<a href="' . esc_url(get_edit_post_link($post->ID, 'raw') . '#vela_seo') . '">SEO 设置</a>';
        }
        return $actions;
    }

    public static function context_id() {
        if (is_singular()) return get_queried_object_id();
        return is_home() && get_option('show_on_front') === 'page' ? (int) get_option('page_for_posts') : 0;
    }

    public function editor_assets($hook) {
        if (!in_array($hook, ['post.php','post-new.php'], true)) return;
        $screen = get_current_screen();
        if (!$screen || $screen->post_type === 'attachment') return;
        wp_enqueue_style('vela-seo-panel', VELA_URL . 'assets/seo-panel.css', [], VELA_VERSION);
        wp_enqueue_script('vela-seo-panel', VELA_URL . 'assets/seo-panel.js', [], VELA_VERSION, true);
        $dependencies = method_exists($screen, 'is_block_editor') && $screen->is_block_editor() ? ['wp-data', 'wp-notices'] : [];
        wp_enqueue_script('vela-seo-editor', VELA_URL . 'assets/seo-editor.js', $dependencies, VELA_VERSION, true);
        wp_enqueue_script('vela-seo-preview', VELA_URL . 'assets/seo-preview.js', $dependencies, VELA_VERSION, true);
        wp_enqueue_script('vela-seo-schema-editor', VELA_URL . 'assets/seo-schema-editor.js', [], VELA_VERSION, true);
    }

    /** Known providers own their complete metadata output; filter covers others. */
    public static function external_provider() {
        $providers = [];
        foreach (['WPSEO_VERSION'=>'Yoast SEO', 'RANK_MATH_VERSION'=>'Rank Math',
            'AIOSEO_VERSION'=>'All in One SEO', 'SEOPRESS_VERSION'=>'SEOPress',
            'THE_SEO_FRAMEWORK_VERSION'=>'The SEO Framework'] as $constant => $label) {
            if (defined($constant)) $providers[] = $label;
        }
        $provider = implode('、', $providers);
        return apply_filters('vela_seo_metadata_external_provider', $provider);
    }

    public static function active() {
        return !empty(self::settings()['enabled']) && !self::external_provider();
    }

    private static function text($value) {
        return is_string($value) ? sanitize_text_field($value) : '';
    }

    private static function http_url($value) {
        if (!is_string($value) || trim($value) === '') return '';
        $url = esc_url_raw(trim($value), ['http', 'https']);
        $parts = wp_parse_url($url);
        if (!$url || !is_array($parts) || empty($parts['host']) || !empty($parts['user']) || !empty($parts['pass'])
            || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            return new WP_Error('vela_seo_url', '网址须为完整的 http:// 或 https:// 地址，且不包含账号密码。');
        }
        return $url;
    }

    /** Validate everything before writing; raw JSON never becomes executable HTML. */
    public static function sanitize_fields($input) {
        if (!is_array($input)) return new WP_Error('vela_seo_input', 'SEO 字段格式不正确。');
        $values = self::fields();
        foreach (['title','description','og_title','og_description','twitter_title','twitter_description'] as $key) {
            if (isset($input[$key]) && !is_string($input[$key])) return new WP_Error('vela_seo_input', 'SEO 文本字段格式不正确。');
            $values[$key] = self::text($input[$key] ?? '');
        }
        foreach (['canonical','og_image','twitter_image'] as $key) {
            $url = self::http_url($input[$key] ?? '');
            if (is_wp_error($url)) return $url;
            if (isset($input[$key]) && !is_string($input[$key])) return new WP_Error('vela_seo_url', 'SEO 网址格式不正确。');
            $values[$key] = $url;
        }
        $values['nofollow'] = !empty($input['nofollow']);
        $values['twitter_card'] = ($input['twitter_card'] ?? '') === 'summary' ? 'summary' : 'summary_large_image';
        $raw = $input['schema'] ?? '';
        if (!is_string($raw) || strlen($raw) > 65536) return new WP_Error('vela_seo_schema', 'Schema 须为 JSON 文本，最多 64KB。');
        if (trim($raw) !== '') {
            $schema = json_decode($raw);
            $valid = is_object($schema);
            if (is_array($schema) && count($schema)) {
                $valid = true;
                foreach ($schema as $node) if (!is_object($node)) $valid = false;
            }
            if (json_last_error() !== JSON_ERROR_NONE || !$valid) return new WP_Error('vela_seo_schema', 'Schema 须为有效的 JSON 对象或对象数组。');
            $values['schema'] = wp_json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $config=Vela_SEO_Schema::sanitize($input, $values['schema']!=='');
        return is_wp_error($config) ? $config : array_merge($values,$config);
    }

    public static function content_types() {
        if (!function_exists('get_post_types')) return ['post'=>'文章','page'=>'页面'];
        $types=[];foreach(get_post_types(['public'=>true],'objects') as $key=>$object) if ($key!=='attachment') $types[$key]=$object->labels->singular_name;
        return $types;
    }

    public static function template_text($pattern,$post,$excerpt) {
        if (!$post || !is_string($pattern)) return '';
        $types=self::content_types();$id=(int)$post->ID;$title=get_the_title($id);$site=get_bloginfo('name');
        $type=$types[$post->post_type]??$post->post_type;
        $date=function_exists('get_the_date')?get_the_date('', $post):'';
        $modified=function_exists('get_the_modified_date')?get_the_modified_date('', $post):'';
        $authorId=(int)($post->post_author??0);
        $author=$authorId&&function_exists('get_the_author_meta')?get_the_author_meta('display_name',$authorId):'';
        $user=$authorId&&function_exists('get_userdata')?get_userdata($authorId):false;
        $variables=[
            '{title}'=>$title,'{site}'=>$site,'{excerpt}'=>$excerpt,'{type}'=>$type,
            '%title%'=>$title,'%%title%%'=>$title,
            '%sitename%'=>$site,'%%sitename%%'=>$site,
            '%excerpt%'=>$excerpt,'%%excerpt%%'=>$excerpt,
            '%pt_single%'=>$type,'%%pt_single%%'=>$type,
            '%sitedesc%'=>get_bloginfo('description'),'%%sitedesc%%'=>get_bloginfo('description'),
            '%date%'=>$date,'%%date%%'=>$date,
            '%modified%'=>$modified,'%%modified%%'=>$modified,
            '%id%'=>(string)$id,'%%id%%'=>(string)$id,
            '%author%'=>$author,'%%author%%'=>$author,
            '%%name%%'=>is_object($user)?(string)($user->user_nicename??''):$author,
        ];
        $separator=function_exists('apply_filters')?apply_filters('document_title_separator','-'):'-';
        $variables['%sep%']=(string)$separator;$variables['%%sep%%']=(string)$separator;
        return trim(strtr($pattern,$variables));
    }

    public static function template_for($post) {
        $templates=self::settings()['templates'];$entry=$post && is_array($templates)?($templates[$post->post_type]??[]):[];
        return wp_parse_args(is_array($entry)?$entry:[],['title'=>'','description'=>'']);
    }

    public static function sanitize_settings($input) {
        if (!is_array($input)) return new WP_Error('vela_seo_input', 'SEO 设置格式不正确。');
        $settings = self::defaults();
        foreach (['enabled','social_enabled','schema_enabled'] as $key) $settings[$key] = !empty($input[$key]);
        if (!empty($input['output_controls_present'])) foreach (['title_enabled','description_enabled','canonical_enabled','custom_schema_enabled'] as $key) {
            if (!isset($input[$key]) || !is_string($input[$key]) || !in_array($input[$key], ['0','1'], true)) return new WP_Error('vela_seo_input', 'SEO 输出开关表单不完整，请重新加载。');
            $settings[$key] = $input[$key] === '1';
        }
        foreach (['robots_enabled','og_enabled','twitter_enabled'] as $key) {
            // Older open forms may not yet include the new child switches.
            if (isset($input[$key]) && (!is_string($input[$key]) || !in_array($input[$key], ['0','1'], true))) return new WP_Error('vela_seo_input', 'SEO 子开关参数无效，请重新载入。');
            $settings[$key] = isset($input[$key]) ? $input[$key] === '1' : self::settings()[$key];
        }
        foreach (['home_title','home_description'] as $key) {
            if (isset($input[$key]) && !is_string($input[$key])) return new WP_Error('vela_seo_input', '首页文本格式不正确。');
            $settings[$key] = self::text($input[$key] ?? '');
        }
        $settings['default_image'] = self::http_url($input['default_image'] ?? '');
        if (is_wp_error($settings['default_image'])) return $settings['default_image'];
        if (isset($input['default_image']) && !is_string($input['default_image'])) return new WP_Error('vela_seo_url', '默认分享图片格式不正确。');
        $templates=$input['templates']??[];
        if (!is_array($templates) || count($templates)>50) return new WP_Error('seo_template','标题模板格式不正确。');
        foreach($templates as $type=>$entry) {
            if (!is_string($type) || !preg_match('/^[a-z0-9_-]+$/',$type) || $type==='attachment' || !is_array($entry)) return new WP_Error('seo_template','内容类型模板格式不正确。');
            $settings['templates'][$type]=[];
            foreach(['title'=>200,'description'=>1000] as $key=>$limit) {
                $pattern=$entry[$key]??'';
                if (!is_string($pattern) || strlen($pattern)>$limit*4 || preg_match_all('/./us',$pattern,$unused)>$limit || preg_match('/[{}]/',str_replace(['{title}','{site}','{excerpt}','{type}'],'',$pattern))) return new WP_Error('seo_template','模板仅支持 {title}、{site}、{excerpt}、{type}，标题最多 200 字符，描述最多 1000 字符。');
                $settings['templates'][$type][$key]=self::text($pattern);
            }
        }
        return $settings;
    }

    public function save_post($id, $post) {
        if (!isset($_POST['vela_seo_metadata_nonce'], $_POST['vela_seo_metadata']) || !is_string($_POST['vela_seo_metadata_nonce'])) return;
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['vela_seo_metadata_nonce'])), 'vela_seo_metadata_' . $id)) return;
        if ((defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) || wp_is_post_revision($id) || wp_is_post_autosave($id)) return;
        if (!$post || $post->post_type === 'attachment' || !current_user_can('edit_post', $id)) return;
        $input=wp_unslash($_POST['vela_seo_metadata']);
        if (is_array($input) && empty($input['schema_config_present'])) foreach(Vela_SEO_Schema::defaults() as $key=>$default) $input[$key]=self::values($id)[$key];
        if (is_array($input) && empty($input['product_config_present'])) foreach(Vela_SEO_Product_Schema::defaults() as $key=>$default) $input[$key]=self::values($id)[$key];
        $values = self::sanitize_fields($input);
        if (is_wp_error($values)) {
            set_transient('vela_seo_error_' . get_current_user_id() . '_' . $id, $values->get_error_message(), 60);
            return;
        }
        // update_post_meta unslashes; JSON and literal paths must survive that.
        $old = get_post_meta($id, self::META_KEY, true);
        if ($old !== $values && !update_post_meta($id, self::META_KEY, wp_slash($values))) {
            set_transient('vela_seo_error_' . get_current_user_id() . '_' . $id, 'SEO 保存失败，原有 SEO 字段已保留。', 60);
        } else {
            delete_transient('vela_seo_error_' . get_current_user_id() . '_' . $id);
        }
    }

    public function save_settings() {
        if (!current_user_can('manage_options')) wp_die('权限不足');
        check_admin_referer('vela_seo_metadata_save');
        $settings = self::sanitize_settings(wp_unslash($_POST['metadata'] ?? []));
        if (!is_wp_error($settings) && empty($_POST['metadata']['output_controls_present'])) foreach (['title_enabled','description_enabled','canonical_enabled','custom_schema_enabled'] as $key) $settings[$key] = self::settings()[$key];
        if (!is_wp_error($settings) && empty($_POST['metadata']['templates_present'])) $settings['templates']=self::settings()['templates'];
        elseif (!is_wp_error($settings)) $settings['templates']=array_merge(array_diff_key((array)self::settings()['templates'],self::content_types()),$settings['templates']);
        if (!is_wp_error($settings) && self::static_home_id()) {
            // Static-home SEO is saved on that page, even if an old form submits.
            $previous = self::settings();
            foreach (['home_title', 'home_description'] as $key) $settings[$key] = $previous[$key];
        }
        $args = ['page'=>'vela-seo', 'tab'=>'metadata'];
        if (is_wp_error($settings)) $args['seo_error'] = rawurlencode($settings->get_error_message());
        elseif (get_option(self::OPTION, []) !== $settings && !update_option(self::OPTION, $settings, false)) $args['seo_error'] = rawurlencode('SEO 设置保存失败，原设置已保留。');
        else $args['seo_updated'] = '1';
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit;
    }

    private static function input($name, $label, $value, $type = 'text', $help = '') {
        $id = 'vela-seo-' . sanitize_key(str_replace(['[',']'], '-', $name));
        echo '<div style="margin:0 0 14px"><label for="' . esc_attr($id) . '" style="display:block;font-weight:600;margin-bottom:8px">' . esc_html($label) . '</label>';
        if ($type === 'textarea' || $type === 'json') {
            echo '<textarea id="' . esc_attr($id) . '" name="' . esc_attr($name) . '" rows="' . ($type === 'json' ? '6' : '3') . '" style="width:100%;box-sizing:border-box"' . ($type === 'json' ? ' spellcheck="false"' : '') . '>' . esc_textarea($value) . '</textarea>';
        } else {
            echo '<input id="' . esc_attr($id) . '" type="' . esc_attr($type) . '" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '" style="width:100%;min-width:0;box-sizing:border-box">';
        }
        if ($help !== '') echo '<p style="font-size:12px;color:#64748b;line-height:1.7;margin:7px 0 0">' . esc_html($help) . '</p>';
        echo '</div>';
    }

    public static function render_fields($post) {
        $values = self::values($post->ID);
        wp_nonce_field('vela_seo_metadata_' . $post->ID, 'vela_seo_metadata_nonce');
        $error_key = 'vela_seo_error_' . get_current_user_id() . '_' . $post->ID;
        $error = get_transient($error_key);
        if ($error) { echo '<p role="alert" style="color:#b91c1c">' . esc_html($error) . '</p>'; delete_transient($error_key); }
        echo '<hr style="margin:14px 0;border:0;border-top:1px solid #e2e8f0"><div class="vela-seo-fields"><p class="vela-seo-editor-error" role="alert" hidden style="color:#b91c1c;font-size:12px"></p>';
        $provider = self::external_provider();
        if ($provider) echo '<p style="color:#64748b;font-size:12px">' . esc_html(is_string($provider) ? $provider : '其他 SEO 插件') . ' 正在管理元数据；以下字段保留，暂不输出。</p>';
        elseif (!self::active()) echo '<p style="color:#64748b;font-size:12px">Vela 元数据输出已关闭，以下字段仍可保存。</p>';
        $off = [];
        foreach (['title_enabled'=>'标题','description_enabled'=>'描述','canonical_enabled'=>'Canonical','robots_enabled'=>'单页 robots','social_enabled'=>'社交标签','og_enabled'=>'Open Graph','twitter_enabled'=>'Twitter Card','schema_enabled'=>'自动结构化数据','custom_schema_enabled'=>'自定义 JSON-LD'] as $flag=>$label) if (empty(self::settings()[$flag])) $off[] = $label;
        if ($off && !$provider) echo '<p style="color:#64748b">站点已关闭这些 Vela 输出：' . esc_html(implode('、',$off)) . '。字段与摘要预览仍保留。<a href="' . esc_url(admin_url('admin.php?page=vela-seo&tab=metadata')) . '">管理 SEO 输出开关</a></p>';
        echo '<p style="margin-top:0">设置当前内容的搜索摘要、社交分享与规范网址。</p>';
        self::render_preview($post, $values);
        if ($post->ID === self::static_home_id()) echo '<p><strong>这是站点首页。首页 SEO 在此设置。</strong></p>';
        elseif (get_option('show_on_front') === 'page' && $post->ID === (int) get_option('page_for_posts')) echo '<p><strong>这是文章列表页。列表页 SEO 在此设置。</strong></p>';
        self::input('vela_seo_metadata[title]', 'SEO 标题', $values['title'], 'text', '留空优先使用该内容类型的标题模板，再沿用 WordPress 标题。');
        self::input('vela_seo_metadata[description]', 'Meta Description', $values['description'], 'textarea', '留空优先使用该内容类型的描述模板，再使用摘要或原生正文纯文本。');
        echo '<details><summary style="cursor:pointer;font-weight:600;margin:12px 0">社交分享</summary>';
        self::input('vela_seo_metadata[og_title]', 'Open Graph 标题', $values['og_title']);
        self::input('vela_seo_metadata[og_description]', 'Open Graph 描述', $values['og_description'], 'textarea');
        self::input('vela_seo_metadata[og_image]', '分享图片网址', $values['og_image'], 'url', '留空使用特色图片或站点默认分享图；填写完整 http / https 网址。');
        self::input('vela_seo_metadata[twitter_title]', 'Twitter 标题', $values['twitter_title'], 'text', 'Twitter 字段留空时沿用 Open Graph。');
        self::input('vela_seo_metadata[twitter_description]', 'Twitter 描述', $values['twitter_description'], 'textarea');
        self::input('vela_seo_metadata[twitter_image]', 'Twitter 图片网址', $values['twitter_image'], 'url');
        echo '<label for="vela-seo-twitter-card">Twitter Card</label><select id="vela-seo-twitter-card" name="vela_seo_metadata[twitter_card]" style="width:100%;margin:5px 0 14px">';
        foreach (['summary_large_image'=>'大图卡片','summary'=>'摘要卡片'] as $value=>$label) echo '<option value="' . esc_attr($value) . '" ' . selected($values['twitter_card'], $value, false) . '>' . esc_html($label) . '</option>';
        echo '</select></details><details><summary style="cursor:pointer;font-weight:600;margin:12px 0">规范网址与结构化数据</summary>';
        self::input('vela_seo_metadata[canonical]', 'Canonical URL', $values['canonical'], 'url', '留空使用 WordPress 规范网址。此处不会改变页面地址或建立重定向。');
        echo '<label style="display:flex;gap:8px;margin:0 0 14px"><input type="checkbox" role="switch" name="vela_seo_metadata[nofollow]" value="1" ' . checked(!empty($values['nofollow']), true, false) . '>nofollow（搜索引擎不跟踪此页面链接）</label>';
        Vela_SEO_Schema::render($values);
        self::input('vela_seo_metadata[schema]', 'Schema.org JSON-LD', $values['schema'], 'json', '自定义 JSON-LD 优先；填写 JSON 对象或对象数组，不填 script 标签，留空使用上方类型。');
        echo '</details><p style="font-size:12px;color:#64748b">随 WordPress 更新保存，独立于页面代码发布和历史恢复。</p></div>';
    }

    private static function render_preview($post, $values) {
        $text = $post->post_excerpt ?: $post->post_content;
        $text = preg_replace('~<(script|style)\b[^>]*>[\s\S]*?</\1\s*>~i', '', $text);
        $description = trim(wp_html_excerpt(wp_strip_all_tags(strip_shortcodes($text)), 160, ''));
        $templates=self::template_for($post);$types=self::content_types();
        $title = self::template_text($templates['title'],$post,$description) ?: get_the_title($post->ID) . ' – ' . get_bloginfo('name');
        $auto_description=self::template_text($templates['description'],$post,$description) ?: $description;
        echo '<div class="vela-seo-preview" data-title-template="'.esc_attr($templates['title']).'" data-description-template="'.esc_attr($templates['description']).'" data-type="'.esc_attr($types[$post->post_type]??$post->post_type).'" data-site="' . esc_attr(get_bloginfo('name')) . '" data-title="' . esc_attr(get_the_title($post->ID)) . '" data-description="' . esc_attr($description) . '" data-url="' . esc_attr(get_permalink($post->ID)) . '" style="padding:16px;background:#f8fafc;border:1px solid #dbe3ee;border-radius:8px;margin:0 0 18px;overflow-wrap:anywhere">';
        echo '<strong>Vela 搜索摘要预览（非实际输出）</strong><p class="vela-seo-preview-url" style="color:#475569;margin:10px 0 4px;font-size:12px">' . esc_html(get_permalink($post->ID)) . '</p><div class="vela-seo-preview-title" style="color:#1a0dab;font-size:19px;line-height:1.4">' . esc_html($values['title'] ?: $title) . '</div><p class="vela-seo-preview-description" style="color:#475569;margin:6px 0;line-height:1.6">' . esc_html($values['description'] ?: $auto_description) . '</p><p class="vela-seo-preview-counts" style="font-size:12px;color:#64748b;margin:8px 0"></p>';
        echo '<p style="font-size:12px;color:#64748b;margin:0">此处根据当前表单和 Vela 模板模拟，不读取公开页面。搜索引擎可能改写或截断摘要；长度提示不会阻止保存。</p>';
        if ($post->post_status==='publish' && empty($post->post_password) && current_user_can('manage_options') && is_post_type_viewable($post->post_type)) {
            echo '<p><a href="' . esc_url(admin_url('admin.php?page=vela-seo&tab=health&post_id=' . (int)$post->ID)) . '">打开此内容的实际输出检查</a>（若有未保存的编辑，请先保存。）</p>';
        }
        echo '</div>';
    }

    public static function render_settings() {
        $settings = self::settings();
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="vela_seo_metadata_save">';
        wp_nonce_field('vela_seo_metadata_save');
        echo '<div class="ss-card"><div class="ss-card-header"><h2 style="margin:0">站点 SEO 默认值</h2><p>先管理全站输出控制与默认值；单页、文章和产品的专属 SEO 字段可在对应编辑页的「Vela · SEO」面板设置。</p></div><div class="ss-card-body">';
        echo '<p><a class="ss-button" href="' . esc_url(admin_url('edit.php?post_type=page')) . '">前往页面列表</a> <a class="ss-button" href="' . esc_url(admin_url('edit.php')) . '">前往文章列表</a></p>';
        $provider = self::external_provider();
        if ($provider) echo '<p class="ss-notice ss-notice--info" role="status">已检测到 ' . esc_html(is_string($provider) ? $provider : '其他 SEO 插件') . '。Vela 暂停输出 SEO 元数据和单页 robots 指令，已保存字段仍会保留。请在接管插件中核对单页 noindex 设置。</p>';
        echo '<section aria-labelledby="vela-seo-output-heading" style="border-top:1px solid #e2e8f0;margin-top:20px;padding-top:18px"><h3 id="vela-seo-output-heading" style="margin:0 0 6px">输出控制</h3><p class="ss-field-help">这些开关只控制 Vela 的输出，不会清除已保存的内容字段。总开关关闭时，子功能选项仍会保留。</p><input type="hidden" name="metadata[output_controls_present]" value="1">';
        if (class_exists('Vela_Features')) Vela_Features::notice('seo_output');
        Vela_Admin_UI::toggle('metadata[enabled]', '启用 Vela SEO 输出', !empty($settings['enabled']));
        echo '<div class="vela-feature-children"><h4 style="margin:14px 0 8px">标签与结构化数据</h4>';
        foreach (['title_enabled'=>'SEO 标题', 'description_enabled'=>'Meta Description', 'canonical_enabled'=>'Canonical', 'robots_enabled'=>'单页 noindex / nofollow', 'social_enabled'=>'社交标签总开关', 'og_enabled'=>'Open Graph', 'twitter_enabled'=>'Twitter Card', 'schema_enabled'=>'自动与所选 Schema 类型', 'custom_schema_enabled'=>'自定义 JSON-LD'] as $key=>$label) Vela_Admin_UI::toggle('metadata[' . $key . ']', $label, !empty($settings[$key]));
        echo '</div>';
        echo '<p class="ss-field-help">外部 SEO 插件接管时，Vela 的输出开关不生效、已保存字段保留。社交总开关同时控制 Open Graph 与 Twitter Card；WordPress 全站禁止索引仍独立生效。</p></section>';
        $home_id = self::static_home_id();
        echo '<section aria-labelledby="vela-seo-home-heading" style="border-top:1px solid #e2e8f0;margin-top:20px;padding-top:18px"><h3 id="vela-seo-home-heading" style="margin:0 0 6px">首页默认值</h3>';
        if ($home_id) {
            echo '<p><strong>当前静态首页：</strong>' . esc_html(get_the_title($home_id)) . ' <a class="ss-button" href="' . esc_url(get_edit_post_link($home_id, 'raw') . '#vela_seo') . '">打开首页 SEO 面板</a></p>';
            if (!get_option('vela_seo_static_home_migrated')) echo '<p role="alert">旧首页默认值尚未迁入页面，暂时继续作为回退；请检查首页编辑权限与数据库写入。</p>';
            $blog_id = (int) get_option('page_for_posts');
            if ($blog_id) echo '<p><strong>文章列表页：</strong>' . esc_html(get_the_title($blog_id)) . ' <a class="ss-button" href="' . esc_url(get_edit_post_link($blog_id, 'raw') . '#vela_seo') . '">打开文章列表页 SEO 面板</a></p>';
        } else {
            echo '<p class="ss-field-help">当前首页显示最新文章。在这里设置首页第一页的搜索标题与描述，不影响各篇文章。</p>';
            self::input('metadata[home_title]', '最新文章首页 SEO 标题', $settings['home_title'], 'text', '仅首页第一页。');
            self::input('metadata[home_description]', '最新文章首页 Meta Description', $settings['home_description'], 'textarea', '留空沿用站点副标题。');
        }
        echo '</section><section aria-labelledby="vela-seo-social-default-heading" style="border-top:1px solid #e2e8f0;margin-top:20px;padding-top:18px"><h3 id="vela-seo-social-default-heading" style="margin:0 0 6px">分享图片默认值</h3>';
        self::input('metadata[default_image]', '默认分享图片网址', $settings['default_image'], 'url', '页面分享图片优先，其次特色图片，最后回退到此图。');
        echo '</section><section aria-labelledby="vela-seo-template-heading" style="border-top:1px solid #e2e8f0;margin-top:20px;padding-top:18px"><h3 id="vela-seo-template-heading" style="margin:0 0 6px">按内容类型设置搜索外观默认值</h3><p class="ss-field-help">每种公开内容类型各有一组 SEO 标题与 Meta Description 模板，统一为该类型的内容提供默认值。单条内容已填写的 SEO 字段优先；字段留空时才使用对应类型的模板，模板也留空则沿用 Vela 现有回退。模板不会写入每条内容。</p><p class="ss-field-help"><strong>Vela 写法：</strong><code>{title}</code> 内容标题　<code>{site}</code> 站点名称　<code>{excerpt}</code> 摘要或正文纯文本　<code>{type}</code> 内容类型名称</p><p class="ss-field-help"><strong>常见兼容别名：</strong><code>%title%</code> / <code>%%title%%</code>、<code>%sitename%</code> / <code>%%sitename%%</code>、<code>%excerpt%</code> / <code>%%excerpt%%</code>、<code>%pt_single%</code> / <code>%%pt_single%%</code>；另支持 <code>%sitedesc%</code>、<code>%date%</code>、<code>%modified%</code>、<code>%id%</code>、<code>%author%</code>、<code>%%name%%</code> 和 <code>%sep%</code> 及其双百分号形式。</p><p class="ss-field-help">仅列出的变量会替换；分类 / 标签、分页或自定义字段等高级变量尚未支持，不会静默删除。Yoast / Rank Math 的模板语法不代表整套设置或所有变量完全互通。</p><input type="hidden" name="metadata[templates_present]" value="1">';
        foreach(self::content_types() as $type=>$label) {
            $entry=wp_parse_args($settings['templates'][$type]??[],['title'=>'','description'=>'']);
            echo '<details style="margin:12px 0;border:1px solid #dbe3ee;border-radius:10px;padding:12px 14px"><summary style="cursor:pointer;font-weight:600;display:flex;align-items:center;gap:8px"><span>'.esc_html($label).'</span><code style="font-size:12px;font-weight:400;color:#64748b">'.esc_html($type).'</code></summary><div style="padding-top:12px">';
            self::input('metadata[templates]['.$type.'][title]',$label.' SEO 标题模板',$entry['title'],'text','例如：{title} | {site}');
            self::input('metadata[templates]['.$type.'][description]',$label.' Meta Description 模板',$entry['description'],'textarea','例如：{excerpt}');echo '</div></details>';
        }
        echo '<p class="ss-field-help" style="margin-top:18px">搜索摘要预览根据当前内容字段和 Vela 模板模拟；搜索引擎可能自行改写或截断。Vela 的回退输出会让位于已有手写标签；本页保存不会创建重定向或向搜索引擎提交 URL。</p></section>';
        echo '</div></div><div style="display:flex;justify-content:flex-end;margin:20px 0"><button class="ss-button ss-button-primary" type="submit">保存 SEO 默认值</button></div></form>';
    }

    private static function preview() {
        return is_preview() || isset($_GET['vela_preview']);
    }

    /** Do not extract or publish protected/private/draft content into metadata. */
    private static function context() {
        if (!self::active() || self::preview() || is_feed() || is_404()) return null;
        $id = self::context_id();
        $post = $id ? get_post($id) : null;
        if ($id && (!$post || $post->post_status !== 'publish' || !empty($post->post_password))) return null;
        $home = is_front_page() && (int) get_query_var('paged') < 2 && (int) get_query_var('page') < 2;
        if (!$post && !$home) return null;
        $values = $id ? self::values($id) : self::fields();
        $settings = self::settings();
        $home_defaults = $home && (!self::static_home_id() || !get_option('vela_seo_static_home_migrated'));
        $excerpt='';
        if ($post) {
            $text=$post->post_excerpt ?: $post->post_content;
            $text=preg_replace('~<(script|style)\b[^>]*>[\s\S]*?</\1\s*>~i','',$text);
            $excerpt=trim(wp_html_excerpt(wp_strip_all_tags(strip_shortcodes($text)),160,''));
        }
        $templates=self::template_for($post);
        $custom_title = $values['title'] ?: ($home_defaults ? $settings['home_title'] : '');
        $custom_description = $values['description'] ?: ($home_defaults ? $settings['home_description'] : '');
        if ($custom_title==='') $custom_title=self::template_text($templates['title'],$post,$excerpt);
        if ($custom_description==='') $custom_description=self::template_text($templates['description'],$post,$excerpt);
        $title = $custom_title ?: ($post ? get_the_title($id) : get_bloginfo('name'));
        $description = $custom_description;
        if ($description === '' && $post) {
            $text = $post->post_excerpt ?: $post->post_content;
            // Remove executable text before stripping tags, even on older WP.
            $text = preg_replace('~<(script|style)\b[^>]*>[\s\S]*?</\1\s*>~i', '', $text);
            $description = trim(wp_html_excerpt(wp_strip_all_tags(strip_shortcodes($text)), 160, ''));
        }
        if ($description === '' && $home) $description = get_bloginfo('description');
        $page = max((int) get_query_var('page'), (int) get_query_var('paged'));
        $canonical = $values['canonical'] ?: ($post ? (is_singular() ? wp_get_canonical_url($id) : ($page > 1 ? get_pagenum_link($page) : get_permalink($id))) : home_url('/'));
        $canonical = remove_query_arg(['vela_preview','vela_revision','vela_preview_nonce','preview','preview_id','preview_nonce'], $canonical);
        $image = $values['og_image'] ?: ($post ? get_the_post_thumbnail_url($id, 'full') : '');
        if (!$image) $image = $settings['default_image'];
        return compact('id','post','home','values','settings','custom_title','custom_description','title','description','canonical','image');
    }

    public function document_title($title) {
        if (empty(self::settings()['title_enabled'])) return $title;
        $context = self::context();
        if (!$context || $context['custom_title'] === '') return $title;
        $page = max((int) get_query_var('page'), (int) get_query_var('paged'));
        return $context['custom_title'] . ($page > 1 ? ' – ' . sprintf(__('Page %s'), $page) : '');
    }

    public function robots($robots) {
        if (!self::active() || empty(self::settings()['robots_enabled']) || !self::context_id()) return $robots;
        if (!empty(self::values(self::context_id())['nofollow'])) { $robots['nofollow'] = true; unset($robots['follow']); }
        return $robots;
    }

    public function begin_head() {
        if (!self::active()) return;
        ob_start([__CLASS__, 'reconcile_head']);
        $this->head_level = ob_get_level();
    }

    public function end_head() {
        if ($this->head_level && ob_get_level() === $this->head_level) ob_end_flush();
        $this->head_level = 0;
    }

    private static function meta_tag($key, $value, $override = false) {
        if (!is_string($value) || $value === '') return '';
        return '<meta ' . (strpos($key, 'og:') === 0 ? 'property' : 'name') . '="' . esc_attr($key) . '" content="' . esc_attr($value) . '" data-vela-seo="' . esc_attr($key) . '" data-vela-priority="' . ($override ? 'override' : 'fallback') . '">' . "\n";
    }

    public function output_head() {
        $context = self::context();
        if (!$context) return;
        extract($context, EXTR_SKIP);
        if (!empty($settings['description_enabled'])) echo self::meta_tag('description', $description, $custom_description !== '');
        if (!empty($settings['canonical_enabled']) && $canonical) echo '<link rel="canonical" href="' . esc_url($canonical) . '" data-vela-seo="canonical" data-vela-priority="' . ($values['canonical'] !== '' ? 'override' : 'fallback') . '">' . "\n";
        if (!empty($settings['social_enabled'])) {
            $og_title = $values['og_title'] ?: $title;
            $og_description = $values['og_description'] ?: $description;
            if (!empty($settings['og_enabled'])) {
            echo self::meta_tag('og:type', 'website');
            echo self::meta_tag('og:site_name', get_bloginfo('name'));
            echo self::meta_tag('og:title', $og_title, $values['og_title'] !== '' || $custom_title !== '');
            echo self::meta_tag('og:description', $og_description, $values['og_description'] !== '' || $custom_description !== '');
            echo self::meta_tag('og:url', $canonical, $values['canonical'] !== '');
            echo self::meta_tag('og:image', $image, $values['og_image'] !== '');
            }
            if (!empty($settings['twitter_enabled'])) {
            $twitter_image = $values['twitter_image'] ?: $image;
            echo self::meta_tag('twitter:card', $twitter_image ? $values['twitter_card'] : 'summary');
            echo self::meta_tag('twitter:title', $values['twitter_title'] ?: $og_title, $values['twitter_title'] !== '' || $values['og_title'] !== '' || $custom_title !== '');
            echo self::meta_tag('twitter:description', $values['twitter_description'] ?: $og_description, $values['twitter_description'] !== '' || $values['og_description'] !== '' || $custom_description !== '');
            echo self::meta_tag('twitter:image', $twitter_image, $values['twitter_image'] !== '' || $values['og_image'] !== '');
            }
        }
        $schema = !empty($settings['custom_schema_enabled']) && $values['schema'] !== '' ? json_decode($values['schema']) : null;
        $custom_schema = $schema !== null;
        if (!$custom_schema && !empty($settings['schema_enabled'])) {
            foreach(Vela_SEO_Schema::build($context) as $entry) echo '<script type="application/ld+json" data-vela-seo="'.esc_attr($entry['key']).'" data-vela-priority="'.esc_attr($entry['priority']).'">'.wp_json_encode($entry['node'],JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).'</script>' . "\n";
        }
        if ($schema) echo '<script type="application/ld+json" data-vela-seo="schema" data-vela-priority="' . ($custom_schema ? 'override' : 'fallback') . '">' . wp_json_encode($schema, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . '</script>' . "\n";
    }

    private static function tokens() {
        return '~<!--[\s\S]*?-->|<(script|style|textarea|title)\b(?:[^\'"<>]|"[^"]*"|\'[^\']*\')*>[\s\S]*?</\1\s*>|</?[a-z][a-z0-9:-]*\b(?:[^\'"<>]|"[^"]*"|\'[^\']*\')*>~i';
    }

    private static function attribute($tag, $name) {
        $attributes=preg_replace('~^<[a-z][a-z0-9:-]*\b~i','',$tag);
        preg_match_all('~\s+([^\s=/>]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+)))?~',$attributes,$matches,PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        foreach($matches as $match) if(strtolower($match[1])===strtolower($name)) return html_entity_decode($match[2]??$match[3]??$match[4]??'',ENT_QUOTES,'UTF-8');
        return '';
    }

    /** Explicit fields win; defaults yield to hand-written/core tags. */
    public static function reconcile_head($head) {
        preg_match_all(self::tokens(), $head, $matches, PREG_OFFSET_CAPTURE);
        $groups = []; $other_schema = false; $auto_schema = [];
        foreach ($matches[0] as $index => $match) {
            $token = $match[0]; preg_match('~^<[a-z][a-z0-9:-]*\b(?:[^\'"<>]|"[^"]*"|\'[^\']*\')*>~i',$token,$opener);$opening=$opener[0]??''; $key = '';
            if (preg_match('~^<title\b~i', $token)) $key = 'title';
            elseif (preg_match('~^<meta\b~i', $token)) {
                $name = strtolower(self::attribute($opening, 'name') ?: self::attribute($opening, 'property'));
                if ($name === 'description' || strpos($name, 'og:') === 0 || strpos($name, 'twitter:') === 0) $key = $name;
            } elseif (preg_match('~^<link\b~i', $token) && in_array('canonical', preg_split('/\s+/', strtolower(self::attribute($opening, 'rel'))), true)) $key = 'canonical';
            elseif (preg_match('~^<script\b~i', $token) && strtolower(self::attribute($opening, 'type')) === 'application/ld+json') {
                if (self::attribute($opening, 'data-vela-seo') === 'schema' && self::attribute($opening, 'data-vela-priority') === 'fallback') $auto_schema[] = $index;
                elseif (self::attribute($opening,'data-vela-seo') !== 'breadcrumbs') $other_schema = true;
            }
            $flag = $key === 'title' ? 'title_enabled' : ($key === 'description' ? 'description_enabled' : ($key === 'canonical' ? 'canonical_enabled' : 'social_enabled'));
            $child_on = strpos($key, 'og:') === 0 ? !empty(self::settings()['og_enabled']) : (strpos($key, 'twitter:') === 0 ? !empty(self::settings()['twitter_enabled']) : true);
            if ($key !== '' && $child_on && !empty(self::settings()[$flag])) $groups[$key][] = ['index'=>$index, 'own'=>self::attribute($opening, 'data-vela-seo') !== '', 'override'=>self::attribute($opening, 'data-vela-priority') === 'override'];
        }
        $remove = [];
        foreach ($groups as $items) {
            $keep = $items[0]['index'];
            foreach ($items as $item) if (!$item['own']) { $keep = $item['index']; break; }
            foreach ($items as $item) if ($item['own'] && $item['override']) { $keep = $item['index']; break; }
            foreach ($items as $item) if ($item['index'] !== $keep) $remove[$item['index']] = true;
        }
        if ($other_schema) foreach ($auto_schema as $index) $remove[$index] = true;
        // Offsets, not matched text, distinguish identical tags safely.
        krsort($remove);
        foreach ($remove as $index => $unused) $head = substr_replace($head, '', $matches[0][$index][1], strlen($matches[0][$index][0]));
        return $head;
    }

    public static function reconcile_document($html) {
        if (!self::active()) return $html;
        $start = null; $end = null;
        preg_match_all(self::tokens(), $html, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as $match) {
            if ($start === null && preg_match('~^<head\b~i', $match[0])) $start = $match[1] + strlen($match[0]);
            elseif ($start !== null && preg_match('~^</head\s*>~i', $match[0])) { $end = $match[1]; break; }
        }
        return $start !== null && $end !== null ? substr_replace($html, self::reconcile_head(substr($html, $start, $end - $start)), $start, $end - $start) : $html;
    }
}
