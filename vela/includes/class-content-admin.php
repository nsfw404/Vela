<?php
if (!defined('ABSPATH')) exit;

final class Vela_Content_Admin {
    const SLUG = 'vela-content';
    private static $saved_code_revision = '';

    public function __construct() {
        add_action('admin_menu', [$this, 'menu'], 11);
        add_action('admin_post_vela_content_save', [$this, 'save']);
        add_action('admin_enqueue_scripts', [$this, 'assets']);
        add_action('enqueue_block_editor_assets', [$this, 'block_assets']);
    }

    public function block_assets() {
        $screen = get_current_screen();
        $definition = $screen ? Vela_Content::definition($screen->post_type ?? '') : null;
        if (!$definition || !$definition['fields']) return;
        wp_enqueue_media();
        wp_enqueue_script('vela-content-block', VELA_URL . 'assets/content-block.js', ['wp-plugins','wp-editor','wp-edit-post','wp-element','wp-components','wp-data','wp-block-editor'], VELA_VERSION, true);
        wp_localize_script('vela-content-block', 'velaContentFields', ['groups'=>Vela_Content::groups($definition)]);
    }

    public function menu() { add_submenu_page('vela', '内容管理', '内容管理', 'manage_options', self::SLUG, [$this,'render']); }
    public function assets() {
        $screen = get_current_screen();
        if (!$screen || ($screen->id !== 'vela_page_' . self::SLUG && !Vela_Content::definition($screen->post_type ?? ''))) return;
        wp_enqueue_media();
        wp_enqueue_style('vela-content', VELA_URL . 'assets/content-admin.css', [], VELA_VERSION);
        wp_enqueue_script('vela-content', VELA_URL . 'assets/content-admin.js', ['jquery','media-views'], VELA_VERSION, true);
    }

    public static function presets() {
        $field = function ($key, $label, $type = 'text') { return ['key'=>$key,'label'=>$label,'type'=>$type,'required'=>false,'help'=>'','choices'=>[]]; };
        $single = '<article class="ss-shell ss-single"><div class="ss-breadcrumb-wrap">{{breadcrumb}}</div><h1>{{title}}</h1>{{featured_image}}<div class="ss-content">{{content}}</div>{{#if field_gallery}}{{field_gallery}}{{/if}}{{#if field_specs}}{{field_specs}}{{/if}}{{#if field_download}}<p>{{field_download_html}}</p>{{/if}}</article>';
        $card = '<article class="ss-card"><a href="{{permalink}}">{{thumbnail}}<h2>{{title}}</h2></a><p>{{excerpt}}</p></article>';
        $archive = '<section class="ss-shell ss-archive"><h1>{{archive_title}}</h1><div class="ss-loop">{{loop}}</div><nav class="ss-pagination">{{pagination}}</nav></section>';
        $base = ['enabled'=>true,'classification'=>true,'single_template'=>$single,'archive_template'=>$archive,'card_template'=>$card];
        return [
            'product'=>['key'=>'product','label'=>'产品','slug'=>'products','fields'=>[$field('model','型号'),$field('material','材质'),$field('gallery','产品图库','gallery'),$field('specs','产品规格','specs'),$field('download','资料下载','file')],
                'single_template'=>str_replace('{{featured_image}}', '{{featured_image}}<dl>{{#if field_model}}<dt>型号</dt><dd>{{field_model}}</dd>{{/if}}{{#if field_material}}<dt>材质</dt><dd>{{field_material}}</dd>{{/if}}</dl>', $single)] + $base,
            'case'=>['key'=>'case','label'=>'案例','slug'=>'cases','fields'=>[$field('client','客户'),$field('location','项目地点'),$field('gallery','项目图库','gallery')],
                'single_template'=>str_replace('{{featured_image}}', '{{featured_image}}<p>{{field_client}} {{field_location}}</p>', $single)] + $base,
            'service'=>['key'=>'service','label'=>'服务','slug'=>'services','fields'=>[$field('scope','服务范围','textarea'),$field('gallery','服务图库','gallery')],
                'single_template'=>str_replace('{{featured_image}}', '{{featured_image}}<p>{{field_scope}}</p>', $single)] + $base,
            'custom'=>['key'=>'','label'=>'','slug'=>'','fields'=>[]] + $base,
        ];
    }

    /** Optimistic conflict detection avoids replacing a configuration opened in another tab. */
    public static function store($input, $original, $revision, $code_revision = '') {
        self::$saved_code_revision = '';
        $option = Vela_Content::builtin($original) ? Vela_Content::BUILTIN_OPTION : Vela_Content::OPTION;
        $all = (array) get_option($option, []);
        if (Vela_Content::builtin($original) && !isset($all[$original])) $all[$original] = Vela_Content::builtin_defaults($original);
        if ($original !== '' && (!isset($all[$original]) || !hash_equals(Vela_Content::revision($all[$original]), $revision))) return new WP_Error('vela_content_conflict', '配置已被其他窗口修改，请刷新后重新编辑。');
        $definition = Vela_Content::validate_definition($input, $original);
        if (is_wp_error($definition)) return $definition;
        $templates = []; $fallback = [];
        if (!Vela_Content::builtin($definition['key'])) {
            foreach (['single_template','archive_template','card_template'] as $name) {
                $templates[$name] = $definition[$name];
                $fallback[$name] = $all[$definition['key']][$name] ?? '';
                $definition[$name] = $fallback[$name];
            }
            $resource = 'content_' . $definition['key'];
            $state = Vela_Code_Releases::state($resource, $fallback);
            if ($original === '') $code_revision = $state['revision'];
            if (!hash_equals($state['revision'], $code_revision)) return new WP_Error('vela_content_conflict', '模板已在其他窗口更新，请保留修改并重新加载。');
            if (!current_user_can('unfiltered_html')) return new WP_Error('vela_content_forbidden', '当前账号没有编辑完整模板代码的权限。');
        }
        $all[$definition['key']] = $definition;
        if (!update_option($option, $all, false) && (array) get_option($option, []) !== $all) return new WP_Error('vela_content_save_failed', '数据库保存失败，请重试。');
        if ($option === Vela_Content::OPTION) update_option('vela_content_flush', '1', false);
        if ($templates) {
            $saved = Vela_Code_Releases::save_draft($resource, $fallback, $templates, $code_revision);
            if (is_wp_error($saved)) return $saved;
            self::$saved_code_revision = $saved['revision'];
        }
        return $definition;
    }

    public function save() {
        if (!current_user_can('manage_options')) wp_die('权限不足');
        check_admin_referer('vela_content_save');
        if (empty($_POST['vela_content_complete'])) wp_die('配置提交不完整，请返回重新保存。', '', ['back_link'=>true]);
        $input = isset($_POST['content']) && is_array($_POST['content']) ? wp_unslash($_POST['content']) : [];
        $original = isset($_POST['original']) && is_string($_POST['original']) ? sanitize_key(wp_unslash($_POST['original'])) : '';
        $revision = isset($_POST['revision']) && is_string($_POST['revision']) ? wp_unslash($_POST['revision']) : '';
        $code_revision = is_string($_POST['code_revision'] ?? null) ? wp_unslash($_POST['code_revision']) : '';
        $intent = is_string($_POST['code_intent'] ?? null) ? wp_unslash($_POST['code_intent']) : 'draft';
        $result = self::store($input, $original, $revision, $code_revision);
        $args = ['page'=>self::SLUG];
        if (is_wp_error($result)) {
            set_transient('vela_content_draft_' . get_current_user_id(), ['input'=>$input,'original'=>$original,'revision'=>$revision,'code_revision'=>$code_revision,'message'=>$result->get_error_message()], 1800);
            $args['key'] = $original; $args['draft'] = '1';
        } else {
            $args['key'] = $result['key']; $args['updated'] = '1';
            if (!Vela_Content::builtin($result['key'])) {
                $resource = 'content_' . $result['key']; $fallback = Vela_Code_Releases::fallback($resource);
                if ($intent === 'publish') {
                    $published = Vela_Code_Releases::publish($resource, $fallback, self::$saved_code_revision);
                    if (is_wp_error($published)) wp_die(esc_html($published->get_error_message()), '', ['back_link'=>true]);
                    $args['code_published'] = '1';
                } elseif ($intent === 'preview') {
                    if (!hash_equals(Vela_Code_Releases::state($resource, $fallback)['revision'], self::$saved_code_revision)) wp_die('草稿已在其他窗口更新，请重新加载后预览。', '', ['back_link'=>true]);
                    $target = Vela_Code_Releases::safe_preview_target(wp_unslash($_POST['preview_target'] ?? ''), get_post_type_archive_link(Vela_Content::post_type($result['key'])) ?: home_url('/'));
                    wp_safe_redirect(Vela_Code_Releases::preview_url($resource, $fallback, $target)); exit;
                }
            }
        }
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit;
    }

    private static function url($key = '') { return add_query_arg(['page'=>self::SLUG,'key'=>$key], admin_url('admin.php')); }

    public function render() {
        if (!current_user_can('manage_options')) wp_die('权限不足');
        $all = Vela_Content::definitions();
        foreach (['__post','__page'] as $builtin_key) if (!isset($all[$builtin_key])) $all[$builtin_key] = Vela_Content::builtin_defaults($builtin_key);
        $key = isset($_GET['key']) && is_string($_GET['key']) ? sanitize_key(wp_unslash($_GET['key'])) : '';
        $builtin = Vela_Content::builtin($key);
        if ($key !== '' && !isset($all[$key])) wp_die('内容配置不存在。');
        $preset = isset($_GET['preset']) && is_string($_GET['preset']) ? sanitize_key(wp_unslash($_GET['preset'])) : 'custom';
        $definition = $key !== '' ? $all[$key] : (self::presets()[$preset] ?? self::presets()['custom']);
        $revision = $key !== '' ? Vela_Content::revision($definition) : '';
        $code_revision = '';
        if ($key !== '' && !$builtin) {
            $resource = 'content_' . $key; $fallback = Vela_Code_Releases::fallback($resource);
            $code_revision = Vela_Code_Releases::state($resource, $fallback)['revision'];
            $definition = array_replace($definition, Vela_Code_Releases::data($resource, $fallback, true));
        }
        $message = '';
        if (!empty($_GET['draft'])) {
            $draft = get_transient('vela_content_draft_' . get_current_user_id());
            if ($draft && $draft['original'] === $key) {
                $definition = self::display_definition($draft['input']); $message = $draft['message']; $revision = $draft['revision']; $code_revision = $draft['code_revision'] ?? '';
            }
        }
        Vela_Admin_UI::head(); Vela_Admin_UI::open();
        Vela_Admin_UI::page_header('内容管理', '为文章、页面和产品等栏目配置资料字段、分组和网页模板。');
        Vela_Admin_UI::content_open('vela-content');
        if ($message !== '') echo '<div class="ss-notice ss-notice--error" role="alert"><p>' . esc_html($message) . ' <a href="' . esc_url(self::url($key)) . '">重新加载已保存配置</a></p></div>';
        $conflict = Vela_Content::field_conflict_message($definition['fields']);
        if ($conflict !== '' && $conflict !== $message) echo '<div class="ss-notice ss-notice--error" role="alert"><p>' . esc_html($conflict) . '</p></div>';
        if (!empty($_GET['updated'])) echo '<div class="ss-notice ss-notice--success" role="status"><p>' . (!empty($_GET['code_published']) ? '栏目配置已保存，网页模板已发布。' : '栏目配置已保存。网页模板先保存为草稿，发布后前台更新。') . '</p></div>';
        if (!empty($_GET['code_restored'])) echo '<div class="ss-notice ss-notice--success" role="status"><p>模板版本已载入草稿，请预览后发布。</p></div>';
        ?>
        <div class="vela-mobile-save-dock" role="group" aria-label="内容配置快速保存">
            <button type="submit" form="vela-content-form" name="code_intent" value="draft" class="ss-button"><?php echo $builtin ? '保存字段' : '保存草稿'; ?></button>
            <?php if (!$builtin) : ?>
                <button type="submit" form="vela-content-form" name="code_intent" value="preview" class="ss-button">预览</button>
                <?php if (!(class_exists('Vela_Site_Releases') && Vela_Site_Releases::manages('content_' . $key))) : ?>
                    <button type="submit" form="vela-content-form" name="code_intent" value="publish" class="ss-button ss-button-primary">发布</button>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <div class="vela-content-layout">
            <aside class="ss-card vela-content-sidebar">
                <h2>内容类型</h2>
                <nav aria-label="内容类型">
                <?php foreach ($all as $item_key => $item) : ?>
                    <a href="<?php echo esc_url(self::url($item_key)); ?>" <?php if ($key === $item_key) echo 'aria-current="page"'; ?>><?php echo esc_html($item['label']); ?><small><?php echo Vela_Content::builtin($item_key) ? 'WordPress 原有内容 · 自定义字段' : (!empty($item['enabled']) ? '/' . esc_html($item['slug']) . '/' : '已停用公开访问'); ?></small></a>
                <?php endforeach; ?>
                    <a href="<?php echo esc_url(self::url()); ?>" <?php if ($key === '') echo 'aria-current="page"'; ?>>＋ 创建内容类型</a>
                </nav>
                <p class="ss-field-help">创建后，左侧 WordPress 菜单会出现对应栏目。关闭公开访问会保留内容和后台录入。</p>
            </aside>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" id="vela-content-form" class="vela-content-form">
                <input type="hidden" name="action" value="vela_content_save">
                <input type="hidden" name="original" value="<?php echo esc_attr($key); ?>">
                <input type="hidden" name="revision" value="<?php echo esc_attr($revision); ?>">
                <input type="hidden" name="code_revision" value="<?php echo esc_attr($code_revision); ?>">
                <?php wp_nonce_field('vela_content_save'); ?>
                <div class="vela-content-toolbar"><h2><?php echo $key === '' ? '创建内容类型' : '编辑' . esc_html($definition['label']); ?></h2>
                    <?php if ($key !== '') : ?><a class="ss-button" href="<?php echo esc_url(admin_url('edit.php?post_type=' . Vela_Content::post_type($key))); ?>">管理内容</a><a class="ss-button" href="<?php echo esc_url(admin_url('post-new.php?post_type=' . Vela_Content::post_type($key))); ?>">添加内容</a><?php endif; ?>
                </div>
                <?php if ($key === '') : ?><div class="vela-content-presets"><span>从预设开始</span><?php foreach (['product'=>'产品','case'=>'案例','service'=>'服务','custom'=>'空白'] as $id=>$label) : ?><a class="ss-button" href="<?php echo esc_url(add_query_arg(['preset'=>$id], self::url())); ?>"><?php echo esc_html($label); ?></a><?php endforeach; ?></div><?php endif; ?>
                <?php if ($builtin) : ?>
                <input type="hidden" name="content[key]" value="<?php echo esc_attr($key); ?>"><input type="hidden" name="content[label]" value="<?php echo esc_attr($definition['label']); ?>">
                <section class="ss-card"><div class="ss-card-body"><p>字段用于所有<?php echo esc_html($definition['label']); ?>。保留现有编辑器、分类和网址；区块编辑器在右侧设置栏按分组录入，经典编辑器在正文下方录入。</p></div></section>
                <?php else : ?>
                <section class="ss-card"><div class="ss-card-header"><h2>栏目设置</h2></div><div class="ss-card-body vela-content-grid">
                    <div><label for="vela-content-label">内容名称</label><input id="vela-content-label" name="content[label]" value="<?php echo esc_attr($definition['label']); ?>" required maxlength="50" placeholder="例如：产品"></div>
                    <div><label for="vela-content-key">内容标识</label><input id="vela-content-key" name="content[key]" value="<?php echo esc_attr($definition['key']); ?>" required pattern="[a-z][a-z0-9_]{0,14}" maxlength="15" <?php if ($key !== '') echo 'readonly'; ?> placeholder="例如：product"><p class="ss-field-help">创建后固定，用于识别这类内容。</p></div>
                    <div><label for="vela-content-slug">网址前缀</label><input id="vela-content-slug" name="content[slug]" value="<?php echo esc_attr($definition['slug']); ?>" required pattern="[a-z][a-z0-9-]{0,59}" placeholder="例如：products"><p class="ss-field-help">列表 /products/，详情 /products/内容名称/。修改后旧网址需要另设重定向。</p></div>
                    <div class="vela-content-switches"><label><input type="checkbox" role="switch" name="content[enabled]" value="1" <?php checked(!empty($definition['enabled'])); ?>> 允许公开访问</label><label><input type="checkbox" role="switch" name="content[classification]" value="1" <?php checked(!empty($definition['classification'])); ?>> 启用独立分类</label><p class="ss-field-help">独立分类不受“文章分类”开关影响。</p></div>
                </div></section>
                <?php endif; ?>
                <section class="ss-card"><div class="ss-card-header vela-content-toolbar"><h2>资料字段</h2><button type="button" data-add-field>＋ 添加字段</button></div><div class="ss-card-body">
                    <p class="ss-field-help">填写相同的分组名称可将字段归在一起，留空则进入“基本资料”。字段和分组按首次出现的顺序显示。删除字段配置会保留已有值，使用同一标识重新添加可恢复。</p>
                    <div id="vela-field-definitions" data-next-index="<?php echo count($definition['fields']); ?>">
                    <?php $index = 0; foreach ($definition['fields'] as $field) self::field_definition($field, $index++, $key !== '' && isset(array_column($all[$key]['fields'], null, 'key')[$field['key']])); ?>
                    </div>
                    <p class="vela-fields-empty">点击“添加字段”，或使用上方预设创建常用字段。</p>
                </div></section>
                <section class="ss-card"><div class="ss-card-header"><h2>网页模板</h2></div><div class="ss-card-body">
                    <p class="ss-field-help"><?php echo $builtin ? ($key === '__page' ? '在“页面渲染”的 HTML 中使用以下字段占位符，也可在普通页面正文的自定义 HTML 区块中使用。通过 Vela Theme 渲染时生效。' : '在“站点模板”的文章详情或列表卡片中使用以下字段占位符，通过 Vela Theme 渲染时生效。') : '使用 Vela Theme 时生效，页眉、页脚和全局 CSS 仍在“站点模板”中设置。模板留空则沿用文章模板。'; ?></p>
                    <div class="vela-content-vars">详情 / 卡片：<code>{{title}}</code> <code>{{content}}</code> <code>{{excerpt}}</code> <code>{{featured_image}}</code> <code>{{thumbnail}}</code> <code>{{permalink}}</code> <code>{{categories}}</code> <code>{{breadcrumb}}</code><br>列表：<code>{{archive_title}}</code> <code>{{archive_description}}</code> <code>{{loop}}</code> <code>{{pagination}}</code> <code>{{result_count}}</code></div>
                    <div id="vela-field-variables" class="vela-content-vars" aria-live="polite"></div>
                    <?php foreach ($builtin ? [] : ['single_template'=>'详情页模板','card_template'=>'列表卡片模板','archive_template'=>'列表页模板'] as $name=>$label) : ?>
                        <label class="vela-template-label" for="<?php echo esc_attr($name); ?>"><?php echo esc_html($label); ?></label><textarea class="ss-editor" id="<?php echo esc_attr($name); ?>" name="content[<?php echo esc_attr($name); ?>]" rows="10" spellcheck="false"><?php echo esc_textarea($definition[$name]); ?></textarea>
                    <?php endforeach; ?>
                </div></section>
                <input type="hidden" name="vela_content_complete" value="1">
                <div class="ss-form-actions"><span>保存后生效；模板需发布。</span><button class="ss-button" type="submit" name="code_intent" value="draft"><?php echo $builtin ? '保存字段配置' : '保存配置与模板草稿'; ?></button>
                    <?php if (!$builtin) : ?>
                        <label>预览网址<input type="url" name="preview_target" value="<?php echo esc_url($key !== '' ? (get_post_type_archive_link(Vela_Content::post_type($key)) ?: home_url('/')) : home_url('/')); ?>"></label>
                        <button class="ss-button" type="submit" name="code_intent" value="preview">保存并预览模板</button>
                        <?php if (class_exists('Vela_Site_Releases') && Vela_Site_Releases::manages('content_' . $key)) : ?>
                            <p class="ss-notice ss-notice--info" role="status">此内容模板由当前 Site Release 管理，请到<a href="<?php echo esc_url(admin_url('admin.php?page=vela-releases')); ?>">联合发布</a>操作。</p>
                        <?php else : ?><button class="ss-button-primary" type="submit" name="code_intent" value="publish">保存并发布模板</button><?php endif; ?>
                    <?php endif; ?>
                </div>
            </form>
        </div>
        <?php if ($key !== '' && !$builtin) Vela_Code_Releases::controls('content_' . $key, Vela_Code_Releases::fallback('content_' . $key), self::url($key)); ?>
        <template id="vela-field-template"><?php self::field_definition(['key'=>'','label'=>'','type'=>'text','required'=>false,'help'=>'','choices'=>[]], '__INDEX__', false); ?></template>
        <?php Vela_Admin_UI::content_close(); Vela_Admin_UI::close();
    }

    private static function field_definition($field, $index, $locked) {
        $prefix = 'content[fields][' . $index . ']';
        $choices = $field['choices'] ?? [];
        if (is_array($choices)) { $lines = []; foreach ($choices as $value=>$label) $lines[] = $value . '|' . $label; $choices = implode("\n", $lines); }
        ?>
        <div class="vela-field-definition" data-field-definition>
            <div class="vela-content-toolbar"><strong data-field-title><?php echo esc_html($field['label'] ?: '新字段'); ?></strong><div><button type="button" data-field-up aria-label="字段上移">↑</button><button type="button" data-field-down aria-label="字段下移">↓</button><button type="button" class="ss-button-danger" data-remove-field>移除字段</button></div></div>
            <div class="vela-content-grid">
                <div><label>字段名称<input name="<?php echo esc_attr($prefix); ?>[label]" data-field-label value="<?php echo esc_attr($field['label']); ?>" placeholder="例如：型号" required maxlength="50"></label></div>
                <div><label>字段标识<input name="<?php echo esc_attr($prefix); ?>[key]" data-field-key value="<?php echo esc_attr($field['key']); ?>" placeholder="例如：model" pattern="[a-z][a-z0-9_]{0,39}" required <?php if ($locked) echo 'readonly'; ?>></label></div>
                <div><label>字段类型<select name="<?php echo esc_attr($prefix); ?>[type]" data-field-type <?php if ($locked) echo 'disabled'; ?>><?php foreach (Vela_Content::field_types() as $type=>$label) : ?><option value="<?php echo esc_attr($type); ?>" <?php selected($field['type'], $type); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?></select></label><?php if ($locked) : ?><input type="hidden" name="<?php echo esc_attr($prefix); ?>[type]" value="<?php echo esc_attr($field['type']); ?>"><?php endif; ?></div>
                <div><label>填写说明<input name="<?php echo esc_attr($prefix); ?>[help]" value="<?php echo esc_attr($field['help'] ?? ''); ?>" placeholder="显示在录入字段下方"></label></div>
                <div><label>字段分组<input name="<?php echo esc_attr($prefix); ?>[group]" data-field-group value="<?php echo esc_attr($field['group'] ?? ''); ?>" maxlength="50" placeholder="例如：基本资料、技术参数"></label><p class="ss-field-help">相同名称归入同一组，留空为基本资料。</p></div>
                <div class="vela-field-choices" <?php if ($field['type'] !== 'select') echo 'hidden'; ?>><label>下拉选项<textarea name="<?php echo esc_attr($prefix); ?>[choices]" rows="4" placeholder="每行一个：值|显示名称&#10;6063|6063 铝合金"><?php echo esc_textarea($choices); ?></textarea></label></div>
                <div><label class="vela-content-checkbox"><input type="checkbox" name="<?php echo esc_attr($prefix); ?>[required]" value="1" <?php checked(!empty($field['required'])); ?>> 发布时必填</label><p class="ss-field-help">草稿可以暂缺；已有字段标识和类型固定。</p></div>
            </div>
        </div>
        <?php
    }

    /** Invalid form drafts still need scalar, escapable values in every control. */
    private static function display_definition($input) {
        $definition = self::presets()['custom'];
        foreach (['key','label','slug','single_template','archive_template','card_template'] as $name) $definition[$name] = isset($input[$name]) && is_scalar($input[$name]) ? (string) $input[$name] : '';
        $definition['enabled'] = !empty($input['enabled']);
        $definition['classification'] = !empty($input['classification']);
        foreach (is_array($input['fields'] ?? null) ? $input['fields'] : [] as $row) {
            if (!is_array($row)) continue;
            $field = ['required'=>!empty($row['required'])];
            foreach (['key','label','type','help','choices','group'] as $name) $field[$name] = isset($row[$name]) && is_scalar($row[$name]) ? (string) $row[$name] : '';
            if (!isset(Vela_Content::field_types()[$field['type']])) $field['type'] = 'text';
            $definition['fields'][] = $field;
        }
        return $definition;
    }

    public static function render_fields($post) {
        $definition = Vela_Content::definition($post->post_type);
        if (!$definition) return;
        Vela_Admin_UI::styles();
        echo '<div class="ss-admin ss-embedded vela-content vela-entry-fields">';
        wp_nonce_field('vela_fields_' . $post->post_type, 'vela_fields_nonce');
        foreach (Vela_Content::groups($definition) as $group => $group_fields) {
        echo '<section class="vela-entry-group"><h3>' . esc_html((string) $group) . '</h3>';
        foreach ($group_fields as $field) {
            $value = get_post_meta($post->ID, Vela_Content::META_PREFIX . $field['key'], true);
            if ($value === '') $value = Vela_Content::empty_value($field);
            $id = 'vela-entry-' . $field['key']; $name = 'vela_fields[' . $field['key'] . ']';
            echo '<div class="vela-entry-field"><label for="' . esc_attr($id) . '">' . esc_html($field['label']) . (!empty($field['required']) ? ' <span class="vela-required">*</span>' : '') . '</label>';
            if ($field['type'] === 'textarea') {
                echo '<textarea id="' . esc_attr($id) . '" name="' . esc_attr($name) . '" rows="4">' . esc_textarea(is_scalar($value) ? $value : '') . '</textarea>';
            } elseif ($field['type'] === 'select') {
                echo '<select id="' . esc_attr($id) . '" name="' . esc_attr($name) . '"><option value="">请选择</option>';
                foreach ($field['choices'] as $choice=>$label) echo '<option value="' . esc_attr($choice) . '" ' . selected($value, $choice, false) . '>' . esc_html($label) . '</option>';
                echo '</select>';
            } elseif ($field['type'] === 'checkbox') {
                echo '<input id="' . esc_attr($id) . '" name="' . esc_attr($name) . '" type="checkbox" value="1" ' . checked($value, true, false) . '>';
            } elseif (in_array($field['type'], ['image','gallery','file'], true)) {
                $ids = $field['type'] === 'gallery' ? (is_array($value) ? array_map('absint', $value) : []) : [(int) $value];
                echo '<div class="vela-media-field" data-media-kind="' . esc_attr($field['type']) . '" data-input-name="' . esc_attr($name) . '"><div data-media-preview class="vela-media-preview">';
                foreach ($ids as $attachment) {
                    if (!$attachment || get_post_type($attachment) !== 'attachment') continue;
                    echo '<div class="vela-media-item" data-attachment-id="' . $attachment . '">';
                    if ($field['type'] !== 'file') echo wp_get_attachment_image($attachment, 'thumbnail');
                    echo '<span>' . esc_html(get_the_title($attachment)) . '</span><button type="button" data-remove-media aria-label="移除此文件">×</button>';
                    echo '<input type="hidden" name="' . esc_attr($name . ($field['type'] === 'gallery' ? '[]' : '')) . '" value="' . $attachment . '"></div>';
                }
                echo '</div><button type="button" data-select-media>' . ($field['type'] === 'file' ? '选择文件' : '选择图片') . '</button></div>';
            } elseif ($field['type'] === 'specs') {
                echo '<div class="vela-spec-editor" data-input-name="' . esc_attr($name) . '"><div data-spec-rows>';
                $rows = is_array($value) ? $value : []; $index = 0;
                foreach ($rows as $row) {
                    if (!is_array($row)) continue;
                    self::spec_row($name, $index++, $row['name'] ?? '', $row['value'] ?? '');
                }
                echo '</div><button type="button" data-add-spec>＋ 添加规格</button><template data-spec-template>';
                self::spec_row($name, '__INDEX__', '', '');
                echo '</template></div>';
            } else {
                $type = in_array($field['type'], ['number','url'], true) ? $field['type'] : 'text';
                echo '<input id="' . esc_attr($id) . '" type="' . $type . '" ' . ($type === 'number' ? 'step="any" ' : '') . 'name="' . esc_attr($name) . '" value="' . esc_attr(is_scalar($value) ? $value : '') . '">';
            }
            if (!empty($field['help'])) echo '<p class="ss-field-help">' . esc_html($field['help']) . '</p>';
            echo '</div>';
        }
        echo '</section>';
        }
        echo '<input type="hidden" name="vela_fields_complete" value="1"><p class="ss-field-help">资料随右侧“发布 / 更新 / 保存草稿”一起保存。星号字段在发布时必填。</p></div>';
    }

    private static function spec_row($name, $index, $label, $value) {
        echo '<div class="vela-spec-row"><input aria-label="规格名称" name="' . esc_attr($name . '[' . $index . '][name]') . '" value="' . esc_attr($label) . '" placeholder="规格名称，例如：壁厚"><input aria-label="规格值" name="' . esc_attr($name . '[' . $index . '][value]') . '" value="' . esc_attr($value) . '" placeholder="规格值，例如：2 mm"><button type="button" data-remove-spec aria-label="移除此规格">×</button></div>';
    }
}
