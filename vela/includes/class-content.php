<?php
if (!defined('ABSPATH')) exit;

/** Native WordPress content types and typed metadata; never executes user code. */
final class Vela_Content {
    const OPTION = 'vela_content_types';
    const BUILTIN_OPTION = 'vela_content_builtin_fields';
    const EDITOR_META = '_vela_editor_mode';
    const META_PREFIX = '_vela_field_';
    const MAX_FIELDS = 40;
    const MAX_ITEMS = 100;

    public function __construct() {
        add_action('init', [$this, 'register'], 8);
        add_filter('use_block_editor_for_post_type', [$this, 'block_editor'], 1000, 2);
        add_filter('use_block_editor_for_post', [$this, 'post_editor'], 1000, 2);
        add_action('add_meta_boxes', [$this, 'meta_boxes'], 10, 2);
        add_action('save_post', [$this, 'save_fields'], 20, 2);
        add_filter('wp_insert_post_data', [$this, 'validate_publish'], 20, 2);
        add_action('admin_notices', [$this, 'field_notice']);
    }

    public static function definitions() {
        return (array) get_option(self::OPTION, []) + (array) get_option(self::BUILTIN_OPTION, []);
    }

    public static function builtin($key) { return in_array($key, ['__post','__page'], true); }
    public static function builtin_defaults($key) {
        return ['key'=>$key,'label'=>$key === '__post' ? '文章' : '页面','slug'=>'','enabled'=>true,
            'classification'=>false,'fields'=>[],'single_template'=>'','archive_template'=>'','card_template'=>''];
    }
    public static function post_type($key) { return self::builtin($key) ? substr($key, 2) : 'vela_' . $key; }
    public static function taxonomy($key) { return self::post_type($key) . '_cat'; }
    public static function definition($post_type) {
        foreach (self::definitions() as $key => $definition) {
            if (self::post_type($key) === $post_type) return $definition;
        }
        return null;
    }
    public static function revision($definition) { return hash('sha256', wp_json_encode($definition)); }

    public static function field_types() {
        return ['text'=>'单行文本', 'textarea'=>'多行文本', 'number'=>'数字', 'url'=>'网址',
            'select'=>'下拉选择', 'checkbox'=>'开关', 'image'=>'图片', 'gallery'=>'图库',
            'file'=>'文件', 'specs'=>'规格表（名称 / 值）'];
    }

    private static function error($message) { return new WP_Error('vela_content_invalid', $message, ['status'=>400]); }
    private static function scalar($value) { return is_scalar($value) ? (string) $value : ''; }

    public static function field_variable_conflicts(array $fields) {
        $owners = []; $conflicts = [];
        foreach ($fields as $field) {
            $name = 'field_' . $field['key']; $names = [$name];
            if (in_array($field['type'], ['image','file'], true)) $names[] = $name . '_html';
            if ($field['type'] === 'select') $names[] = $name . '_value';
            foreach ($names as $variable) {
                if (isset($owners[$variable])) $conflicts[$variable] = [$owners[$variable], $field['label']];
                else $owners[$variable] = $field['label'];
            }
        }
        return $conflicts;
    }

    public static function field_conflict_message(array $fields) {
        $conflicts = self::field_variable_conflicts($fields);
        if (!$conflicts) return '';
        $variable = array_key_first($conflicts);
        return '字段“' . implode('”和“', $conflicts[$variable]) . '”的模板变量 {{' . $variable . '}} 冲突，请使用不同的字段标识。已有字段资料会保留。';
    }

    /** Validate a complete definition before any setting is written. */
    public static function validate_definition($input, $original = '') {
        if (!is_array($input)) return self::error('内容配置无效。');
        $key = self::scalar($input['key'] ?? '');
        $builtin = self::builtin($key);
        if (!$builtin && !preg_match('/^[a-z][a-z0-9_]{0,14}$/D', $key)) return self::error('内容标识须为 1–15 位小写英文字母、数字或下划线，并以字母开头。');
        if ($original !== '' && $key !== $original) return self::error('已创建的内容标识不能修改。');
        $all = self::definitions();
        $previous = $original !== '' ? ($all[$original] ?? ($builtin ? self::builtin_defaults($key) : null)) : null;
        if ($original !== '' && !$previous) return self::error('原内容配置不存在，请刷新页面。');
        if ($builtin && $original !== $key) return self::error('请从文章或页面字段入口编辑。');
        if (!$builtin && $original === '' && (isset($all[$key]) || post_type_exists(self::post_type($key)) || taxonomy_exists(self::taxonomy($key)))) return self::error('该内容标识已被使用。');
        if (!$builtin && $original === '' && count((array) get_option(self::OPTION, [])) >= 20) return self::error('最多创建 20 种内容类型。');
        $label = sanitize_text_field(self::scalar($input['label'] ?? ''));
        $slug = self::scalar($input['slug'] ?? '');
        if ($label === '' || strlen($label) > 150) return self::error('请填写内容名称（最多 50 个汉字）。');
        if (!$builtin) {
        if (!preg_match('/^[a-z][a-z0-9-]{0,59}$/D', $slug)) return self::error('网址前缀须为小写英文字母、数字或短横线，并以字母开头。');
        $reserved = ['wp-admin','wp-json','wp-content','wp-includes','feed','page','author','category','tag','search','attachment','embed','sitemap','robots','wp-sitemap'];
        if (in_array($slug, $reserved, true)) return self::error('该网址前缀由 WordPress 使用，请换一个。');
        foreach ($all as $other_key => $other) {
            if ($other_key === $original || self::builtin($other_key)) continue;
            if (array_intersect([$slug, $slug . '-category'], [$other['slug'], $other['slug'] . '-category'])) return self::error('网址前缀与另一种内容或分类冲突。');
        }
        // Existing pages and other plugins must keep their routes.
        if (!$previous || $previous['slug'] !== $slug) {
            foreach ([$slug, $slug . '-category'] as $route) {
                if (get_page_by_path($route, OBJECT, 'page')) return self::error('网址前缀与已有页面冲突：' . $route);
                foreach (array_merge(array_values(get_post_types([], 'objects')), array_values(get_taxonomies([], 'objects'))) as $object) {
                    if (in_array($object->name, [self::post_type($key), self::taxonomy($key)], true)) continue;
                    $base = !empty($object->rewrite['slug']) ? trim($object->rewrite['slug'], '/') : '';
                    if ($base === $route || (!empty($object->has_archive) && $object->has_archive === $route)) return self::error('网址前缀与已注册栏目冲突：' . $route);
                }
            }
        }
        }
        $fields = $input['fields'] ?? [];
        if (!is_array($fields) || count($fields) > self::MAX_FIELDS) return self::error('每种内容最多添加 ' . self::MAX_FIELDS . ' 个字段。');
        $clean = []; $old_fields = [];
        foreach ($previous['fields'] ?? [] as $field) $old_fields[$field['key']] = $field;
        foreach ($fields as $field) {
            if (!is_array($field)) return self::error('字段配置无效。');
            $field_key = self::scalar($field['key'] ?? '');
            $field_label = sanitize_text_field(self::scalar($field['label'] ?? ''));
            $type = self::scalar($field['type'] ?? '');
            if (!preg_match('/^[a-z][a-z0-9_]{0,39}$/D', $field_key) || isset($clean[$field_key])) return self::error('字段标识须唯一，使用 1–40 位小写字母、数字或下划线，并以字母开头。');
            if ($field_label === '' || strlen($field_label) > 150 || !isset(self::field_types()[$type])) return self::error('请填写有效的字段名称和字段类型。');
            if (isset($old_fields[$field_key]) && $old_fields[$field_key]['type'] !== $type) return self::error('已有字段不能改变数据类型；请添加新字段。');
            $choices = [];
            if ($type === 'select') {
                $raw_choices = self::scalar($field['choices'] ?? '');
                foreach (preg_split('/\r\n|\r|\n/', $raw_choices) as $line) {
                    if (trim($line) === '') continue;
                    $pair = explode('|', $line, 2);
                    $value = sanitize_text_field(trim($pair[0]));
                    $caption = sanitize_text_field(trim($pair[1] ?? $pair[0]));
                    if ($value === '' || $caption === '' || isset($choices[$value]) || strlen($value) > 120) return self::error('下拉选项须使用唯一的非空值。');
                    $choices[$value] = $caption;
                }
                if (!$choices || count($choices) > 100) return self::error('下拉字段须设置 1–100 个选项。');
            }
            $group = sanitize_text_field(self::scalar($field['group'] ?? ''));
            if (strlen($group) > 150) return self::error('字段分组名称最多 50 个汉字。');
            $clean[$field_key] = ['key'=>$field_key, 'label'=>$field_label, 'type'=>$type, 'group'=>$group,
                'required'=>!empty($field['required']), 'help'=>sanitize_textarea_field(self::scalar($field['help'] ?? '')), 'choices'=>$choices];
        }
        $conflict = self::field_conflict_message(array_values($clean));
        if ($conflict !== '') return self::error($conflict);
        $templates = [];
        foreach (['single_template','archive_template','card_template'] as $name) {
            if (isset($input[$name]) && !is_string($input[$name])) return self::error('模板须为文本。');
            $html = $input[$name] ?? '';
            if (strlen($html) > 1048576) return self::error('单个模板不能超过 1 MB。');
            $templates[$name] = current_user_can('unfiltered_html') ? $html : wp_kses_post($html);
        }
        if ($builtin) return array_merge(self::builtin_defaults($key), ['fields'=>array_values($clean)]);
        return ['key'=>$key, 'label'=>$label, 'slug'=>$slug, 'enabled'=>!empty($input['enabled']),
            'classification'=>!empty($input['classification']), 'fields'=>array_values($clean)] + $templates;
    }

    public function register() {
        foreach (self::definitions() as $key => $definition) {
            $type = self::post_type($key); $enabled = !empty($definition['enabled']);
            if (!self::builtin($key)) {
            register_post_type($type, [
                'labels'=>['name'=>$definition['label'], 'singular_name'=>$definition['label'], 'menu_name'=>$definition['label'],
                    'add_new'=>'添加内容', 'add_new_item'=>'添加' . $definition['label'], 'edit_item'=>'编辑' . $definition['label'],
                    'all_items'=>'全部' . $definition['label'], 'search_items'=>'搜索' . $definition['label'], 'not_found'=>'没有找到内容'],
                'public'=>$enabled, 'publicly_queryable'=>$enabled, 'show_ui'=>true, 'show_in_menu'=>true,
                'show_in_rest'=>$enabled, 'exclude_from_search'=>!$enabled, 'show_in_nav_menus'=>$enabled,
                'has_archive'=>$enabled ? $definition['slug'] : false,
                'rewrite'=>$enabled ? ['slug'=>$definition['slug'], 'with_front'=>false] : false,
                'menu_icon'=>'dashicons-portfolio', 'supports'=>['title','editor','excerpt','thumbnail','revisions','custom-fields'],
                'capability_type'=>'post', 'map_meta_cap'=>true,
            ]);
            if (!empty($definition['classification'])) {
                register_taxonomy(self::taxonomy($key), [$type], [
                    'labels'=>['name'=>$definition['label'] . '分类', 'singular_name'=>$definition['label'] . '分类'],
                    'hierarchical'=>true, 'public'=>$enabled, 'show_ui'=>true, 'show_admin_column'=>true,
                    'show_in_rest'=>$enabled, 'rewrite'=>$enabled ? ['slug'=>$definition['slug'] . '-category', 'with_front'=>false] : false,
                ]);
            }
            } elseif (function_exists('add_post_type_support') && $definition['fields']) {
                add_post_type_support($type, 'custom-fields');
            }
            foreach ($definition['fields'] as $field) {
                $schema = ['type'=>'string'];
                if ($field['type'] === 'number') $schema = ['type'=>'string']; // Empty and zero are distinct.
                if (in_array($field['type'], ['image','file'], true)) $schema = ['type'=>'integer'];
                if ($field['type'] === 'checkbox') $schema = ['type'=>'boolean'];
                if ($field['type'] === 'gallery') $schema = ['type'=>'array','items'=>['type'=>'integer'],'maxItems'=>self::MAX_ITEMS];
                if ($field['type'] === 'specs') $schema = ['type'=>'array','maxItems'=>self::MAX_ITEMS,'items'=>[
                    'type'=>'object','properties'=>['name'=>['type'=>'string'],'value'=>['type'=>'string']], 'required'=>['name','value'], 'additionalProperties'=>false]];
                register_post_meta($type, self::META_PREFIX . $field['key'], [
                    'single'=>true, 'type'=>$schema['type'], 'show_in_rest'=>['schema'=>$schema],
                    'auth_callback'=>function ($allowed, $meta_key, $post_id) { return current_user_can('edit_post', $post_id); },
                ]);
            }
            add_filter('rest_pre_insert_' . $type, [$this, 'validate_rest'], 10, 2);
            add_filter('rest_prepare_' . $type, [$this, 'protect_rest_meta'], 10, 3);
        }
        if (get_option('vela_content_flush')) {
            delete_option('vela_content_flush');
            flush_rewrite_rules(false);
        }
    }

    public static function editor_modes() {
        return ['default'=>'沿用现有设置', 'classic'=>'经典编辑器', 'block'=>'区块编辑器'];
    }

    public static function editor_mode($post_id) {
        $mode = get_post_meta($post_id, self::EDITOR_META, true);
        return is_string($mode) && isset(self::editor_modes()[$mode]) ? $mode : 'default';
    }

    public static function editor_supported($post_type) {
        return in_array($post_type, ['post','page'], true) || (bool) self::definition($post_type);
    }

    public static function block_available($post_type) {
        $type = get_post_type_object($post_type);
        return $type && !empty($type->show_in_rest) && post_type_supports($post_type, 'editor');
    }

    public function block_editor($use, $post_type) {
        $custom = !in_array($post_type, ['post','page'], true) && self::definition($post_type);
        if (!self::editor_supported($post_type)) return $use;
        // Core can return before its per-post filter when the type filter says false.
        // Resolve only the current edit target here, never a site-wide preference.
        global $post;
        $target = is_object($post) && isset($post->ID, $post->post_type) ? $post : null;
        if (!$target && isset($_GET['post']) && is_scalar($_GET['post'])) $target = get_post(absint($_GET['post']));
        $mode = $target && $target->post_type === $post_type ? self::editor_mode($target->ID) : 'default';
        if ($mode === 'classic') return false;
        if ($mode === 'block') return self::block_available($post_type);
        return $custom ? false : $use;
    }

    public function post_editor($use, $post) {
        if (!self::editor_supported($post->post_type)) return $use;
        $mode = self::editor_mode($post->ID);
        if ($mode === 'classic') return false;
        if ($mode === 'block') return self::block_available($post->post_type);
        return in_array($post->post_type, ['post','page'], true) ? $use : false;
    }

    public function meta_boxes($post_type = '', $post = null) {
        foreach (self::definitions() as $key => $definition) {
            if ($post && $post->post_type === self::post_type($key) && function_exists('use_block_editor_for_post') && use_block_editor_for_post($post)) continue;
            remove_meta_box('postcustom', self::post_type($key), 'normal');
            if ($definition['fields']) add_meta_box('vela-content-fields', 'Vela · ' . $definition['label'] . '资料', ['Vela_Content_Admin','render_fields'], self::post_type($key), 'normal', 'high');
        }
    }

    public static function empty_value($field) {
        if (in_array($field['type'], ['gallery','specs'], true)) return [];
        if (in_array($field['type'], ['image','file'], true)) return 0;
        if ($field['type'] === 'checkbox') return false;
        return '';
    }

    /** Strict validation keeps malformed values from replacing good metadata. */
    public static function clean_value($field, $value, $require = false) {
        $type = $field['type'];
        if ($type === 'gallery') {
            if (!is_array($value) || count($value) > self::MAX_ITEMS) return self::error('图库数据无效或图片过多。');
            $result = [];
            foreach ($value as $id) {
                $item = self::clean_value(['type'=>'image','label'=>$field['label'],'required'=>false], $id);
                if (is_wp_error($item)) return $item;
                if ($item) $result[] = $item;
            }
            $value = array_values(array_unique($result));
        } elseif ($type === 'specs') {
            if (!is_array($value) || count($value) > self::MAX_ITEMS) return self::error('规格表数据无效或行数过多。');
            $result = [];
            foreach ($value as $row) {
                if (!is_array($row) || !isset($row['name'], $row['value']) || !is_scalar($row['name']) || !is_scalar($row['value'])) return self::error('规格行格式无效。');
                $name = sanitize_text_field((string) $row['name']); $text = sanitize_text_field((string) $row['value']);
                if ($name === '' && $text === '') continue;
                if ($name === '' || $text === '') return self::error('规格名称和规格值须同时填写。');
                $result[] = ['name'=>$name,'value'=>$text];
            }
            $value = $result;
        } elseif (in_array($type, ['image','file'], true)) {
            if (!is_scalar($value) || !preg_match('/^\d*$/D', (string) $value)) return self::error('媒体文件标识无效。');
            $value = (int) $value;
            if ($value && (get_post_type($value) !== 'attachment' || ($type === 'image' && !wp_attachment_is_image($value)))) return self::error('请选择媒体库中的有效' . ($type === 'image' ? '图片。' : '文件。'));
        } elseif ($type === 'checkbox') {
            if (!in_array($value, [true,false,0,1,'0','1',''], true)) return self::error('开关值无效。');
            $value = in_array($value, [true,1,'1'], true);
        } else {
            if (!is_scalar($value)) return self::error('字段内容须为文本。');
            $value = (string) $value;
            if ($type === 'number') {
                $value = trim($value);
                if ($value !== '' && (!is_numeric($value) || !is_finite((float) $value))) return self::error('请填写有效数字。');
            } elseif ($type === 'select') {
                if ($value !== '' && !array_key_exists($value, $field['choices'])) return self::error('请选择有效的下拉选项。');
            } elseif ($type === 'url') {
                $value = trim($value);
                if ($value !== '' && (!filter_var($value, FILTER_VALIDATE_URL) || !in_array(strtolower((string) wp_parse_url($value, PHP_URL_SCHEME)), ['http','https'], true))) return self::error('请填写以 http:// 或 https:// 开头的网址。');
                $value = esc_url_raw($value);
            } else {
                $value = $type === 'textarea' ? sanitize_textarea_field($value) : sanitize_text_field($value);
            }
        }
        if ($require && !empty($field['required']) && ($value === '' || $value === 0 || $value === false || $value === [])) return self::error('请填写必填字段。');
        return $value;
    }

    public static function clean_values($definition, $input, $require) {
        if (!is_array($input)) return self::error('字段提交格式无效。');
        $clean = [];
        foreach ($definition['fields'] as $field) {
            $value = self::clean_value($field, $input[$field['key']] ?? self::empty_value($field), $require);
            if (is_wp_error($value)) return self::error($field['label'] . '：' . $value->get_error_message());
            $clean[$field['key']] = $value;
        }
        return $clean;
    }

    private function posted_fields($post_type) {
        if (!isset($_POST['vela_fields_nonce']) || !is_string($_POST['vela_fields_nonce']) || !wp_verify_nonce(wp_unslash($_POST['vela_fields_nonce']), 'vela_fields_' . $post_type)) return null;
        if (empty($_POST['vela_fields_complete'])) return self::error('字段提交不完整，请重新保存。');
        return isset($_POST['vela_fields']) && is_array($_POST['vela_fields']) ? wp_unslash($_POST['vela_fields']) : [];
    }

    private function notice($message) { set_transient('vela_content_error_' . get_current_user_id(), $message, 120); }
    public function field_notice() {
        $key = 'vela_content_error_' . get_current_user_id(); $message = get_transient($key);
        if ($message) {
            delete_transient($key);
            echo '<div class="ss-notice ss-notice--error" role="alert"><p>' . esc_html($message) . '</p></div>';
        }
    }

    public function validate_publish($data, $postarr) {
        $definition = self::definition($data['post_type'] ?? '');
        if (!$definition || !in_array($data['post_status'] ?? '', ['publish','future','private'], true) || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE)) return $data;
        $id = (int) ($postarr['ID'] ?? 0);
        if (!current_user_can($id ? 'edit_post' : 'edit_posts', $id)) return $data;
        $posted = $this->posted_fields($data['post_type']);
        if ($posted === null) {
            if (defined('REST_REQUEST') && REST_REQUEST) return $data; // REST includes metadata in a separate part of its request.
            $posted = [];
            foreach ($definition['fields'] as $field) {
                $value = $id ? get_post_meta($id, self::META_PREFIX . $field['key'], true) : '';
                $posted[$field['key']] = $value === '' ? self::empty_value($field) : $value;
            }
        }
        $clean = is_wp_error($posted) ? $posted : self::clean_values($definition, $posted, true);
        if (is_wp_error($clean)) {
            $data['post_status'] = 'draft';
            $this->notice('内容已保存为草稿，未发布。' . $clean->get_error_message());
        }
        return $data;
    }

    public function save_fields($id, $post) {
        $definition = self::definition($post->post_type ?? '');
        if (!$definition || !current_user_can('edit_post', $id) || wp_is_post_revision($id) || wp_is_post_autosave($id) || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE)) return;
        $posted = $this->posted_fields($post->post_type);
        if ($posted === null) return;
        $clean = is_wp_error($posted) ? $posted : self::clean_values($definition, $posted, false);
        if (is_wp_error($clean)) { $this->notice('字段未保存，原有资料已保留。' . $clean->get_error_message()); return; }
        // Compensate for WordPress metadata's wp_unslash, including nested specification rows.
        foreach ($clean as $key => $value) update_post_meta($id, self::META_PREFIX . $key, wp_slash($value));
    }

    public function validate_rest($prepared, $request) {
        if (is_wp_error($prepared)) return $prepared;
        $definition = self::definition($prepared->post_type ?? '');
        if (!$definition) return $prepared;
        $id = (int) $request->get_param('id');
        $status = $request->get_param('status') ?: ($id && get_post($id) ? get_post($id)->post_status : 'draft');
        $require = in_array($status, ['publish','future','private'], true);
        $meta = $request->get_param('meta') ?? [];
        if (!is_array($meta)) return self::error('字段提交格式无效。');
        foreach ($definition['fields'] as $field) {
            $key = self::META_PREFIX . $field['key'];
            $present = array_key_exists($key, $meta);
            if (!$present && !$require) continue;
            $raw = $present ? $meta[$key] : ($id ? get_post_meta($id, $key, true) : self::empty_value($field));
            if ($raw === '') $raw = self::empty_value($field);
            $value = self::clean_value($field, $raw, $require);
            if (is_wp_error($value)) return self::error($field['label'] . '：' . $value->get_error_message());
            if ($present) $meta[$key] = $value;
        }
        $request->set_param('meta', $meta);
        return $prepared;
    }

    /** Core protects post content, but registered REST metadata needs its own password gate. */
    public function protect_rest_meta($response, $post, $request) {
        if (empty($post->post_password) || current_user_can('edit_post', $post->ID) || !post_password_required($post)) return $response;
        $password = $request->get_param('password');
        if (is_string($password) && hash_equals($post->post_password, $password)) return $response;
        $definition = self::definition($post->post_type);
        if (!$definition) return $response;
        $data = $response->get_data();
        if (isset($data['meta']) && is_array($data['meta'])) {
            foreach ($definition['fields'] as $field) unset($data['meta'][self::META_PREFIX . $field['key']]);
            $response->set_data($data);
        }
        return $response;
    }

    /** Escaped display variables. Media uses IDs in storage and URLs/HTML in templates. */
    public static function template_vars($id) {
        if (class_exists('Vela_Cache_Dependencies')) Vela_Cache_Dependencies::depend_on_reference((int) $id);
        $definition = self::definition(get_post_type($id)); $vars = [];
        if (!$definition || post_password_required($id)) return $vars;
        foreach ($definition['fields'] as $field) {
            $name = 'field_' . $field['key']; $raw = get_post_meta($id, self::META_PREFIX . $field['key'], true);
            // Render stale/invalid metadata as empty instead of leaking unsafe attributes.
            if ($raw === '') $raw = self::empty_value($field);
            $value = self::clean_value($field, $raw, false);
            if (is_wp_error($value)) $value = self::empty_value($field);
            $type = $field['type'];
            if ($type === 'image' || $type === 'file') {
                $vars[$name] = $value ? esc_url((string) wp_get_attachment_url($value)) : '';
                $vars[$name . '_html'] = '';
                if ($value && $type === 'image') $vars[$name . '_html'] = wp_get_attachment_image($value, 'large', false, ['loading'=>'lazy']);
                if ($value && $type === 'file') $vars[$name . '_html'] = '<a href="' . $vars[$name] . '">' . esc_html(get_the_title($value)) . '</a>';
            } elseif ($type === 'gallery') {
                $html = '';
                foreach ($value as $image) $html .= wp_get_attachment_image($image, 'large', false, ['loading'=>'lazy']);
                $vars[$name] = $html === '' ? '' : '<div class="vela-gallery">' . $html . '</div>';
            } elseif ($type === 'specs') {
                $html = '';
                foreach ($value as $row) $html .= '<tr><th scope="row">' . esc_html($row['name']) . '</th><td>' . esc_html($row['value']) . '</td></tr>';
                $vars[$name] = $html === '' ? '' : '<table class="vela-specs"><tbody>' . $html . '</tbody></table>';
            } elseif ($type === 'checkbox') {
                $vars[$name] = $value ? '1' : '';
            } elseif ($type === 'select') {
                $vars[$name] = esc_html($value === '' ? '' : $field['choices'][$value]);
                $vars[$name . '_value'] = esc_html($value);
            } elseif ($type === 'textarea') {
                $vars[$name] = nl2br(esc_html($value));
            } else {
                $vars[$name] = $type === 'url' ? esc_url($value) : esc_html($value);
            }
        }
        // Old conflicting definitions retain storage, but ambiguous variables never show the wrong field.
        foreach (self::field_variable_conflicts($definition['fields']) as $variable => $owners) unset($vars[$variable]);
        return $vars;
    }

    public static function template($post_type, $name, $fallback) {
        $definition = self::definition($post_type);
        if (!$definition || self::builtin($definition['key'])) return $fallback;
        $resource = 'content_' . $definition['key'];
        $templates = Vela_Code_Releases::data($resource, Vela_Code_Releases::fallback($resource));
        return trim($templates[$name] ?? '') !== '' ? $templates[$name] : $fallback;
    }

    /** Group labels are presentation only; field keys and stored values stay stable. */
    public static function groups($definition) {
        $groups = [];
        foreach ($definition['fields'] as $field) {
            $label = $field['group'] ?? '';
            $groups[$label === '' ? '基本资料' : $label][] = $field;
        }
        return $groups;
    }

    /** Page HTML opts into only field tokens; unrelated {{…}} syntax stays intact. */
    public static function render_page_fields($html, $id) {
        $definition = self::definition('page');
        if (!$definition || !$definition['fields']) return $html;
        $vars = self::template_vars($id);
        $html = Vela_Template_Engine::render_conditionals($html, $vars, 'field_');
        return preg_replace_callback('/\{\{\s*(field_[a-z0-9_]+)\s*\}\}/i', function ($match) use ($vars) { return $vars[$match[1]] ?? ''; }, $html);
    }

    public static function archive_type() {
        if (is_post_type_archive()) {
            $type = get_query_var('post_type');
            if (is_string($type) && self::definition($type)) return $type;
        }
        if (is_tax()) {
            $object = get_queried_object();
            foreach (self::definitions() as $key => $definition) if (($object->taxonomy ?? '') === self::taxonomy($key)) return self::post_type($key);
        }
        return '';
    }
}
