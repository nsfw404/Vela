<?php
if (!defined('ABSPATH')) exit;

/** Each document owns its editor preference; switching never writes its content. */
final class Vela_Editor_Controller {
    public function __construct() {
        add_action('add_meta_boxes', [$this, 'meta_box'], 20, 2);
        add_action('admin_enqueue_scripts', [$this, 'assets']);
        add_action('wp_ajax_vela_editor_switch', [$this, 'switch_editor']);
    }

    public function meta_box($post_type, $post) {
        if (!$post || !Vela_Content::editor_supported($post_type) || !current_user_can('edit_post', $post->ID)) return;
        if (use_block_editor_for_post($post)) return;
        add_meta_box('vela-editor-switch', 'Vela · 编辑器切换', [$this, 'render_box'], $post_type, 'side', 'high');
    }

    public function render_box($post) {
        ?>
        <div id="vela-editor-switch-control">
            <p><label for="vela-document-editor">当前内容的编辑器</label></p>
            <select id="vela-document-editor" style="width:100%">
                <?php foreach (Vela_Content::editor_modes() as $mode => $label) : ?>
                <option value="<?php echo esc_attr($mode); ?>" <?php selected(Vela_Content::editor_mode($post->ID), $mode); ?> <?php echo $mode === 'block' && !Vela_Content::block_available($post->post_type) ? 'disabled' : ''; ?>><?php echo esc_html($label); ?></option>
                <?php endforeach; ?>
            </select>
            <p>仅应用于当前内容。请先保存修改，再切换；页面 HTML 和自定义字段保留。</p>
            <button type="button" class="button" id="vela-document-editor-apply">切换编辑器</button>
            <p id="vela-document-editor-status" role="status" aria-live="polite"></p>
        </div>
        <?php
    }

    public function assets($hook = '') {
        if (!in_array($hook, ['post.php','post-new.php'], true)) return;
        global $post;
        if (!$post || !Vela_Content::editor_supported($post->post_type) || !current_user_can('edit_post', $post->ID)) return;
        $block = use_block_editor_for_post($post);
        wp_enqueue_script('vela-editor-switch', VELA_URL . 'assets/editor-switch.js', $block ? ['wp-plugins','wp-edit-post','wp-element','wp-components','wp-data'] : [], VELA_VERSION, true);
        wp_localize_script('vela-editor-switch', 'velaEditorSwitch', [
            'postId'=>$post->ID, 'mode'=>Vela_Content::editor_mode($post->ID),
            'modes'=>Vela_Content::editor_modes(), 'block'=>$block,
            'blockAvailable'=>Vela_Content::block_available($post->post_type),
            'ajaxUrl'=>admin_url('admin-ajax.php'), 'nonce'=>wp_create_nonce('vela_editor_' . $post->ID),
        ]);
    }

    public function switch_editor() {
        $raw_id = $_POST['post_id'] ?? null;
        $id = is_scalar($raw_id) ? absint($raw_id) : 0;
        $post = $id ? get_post($id) : null;
        if (!$post || !Vela_Content::editor_supported($post->post_type)) wp_send_json_error(['message'=>'内容不存在或不支持编辑器切换。'], 400);
        if (!current_user_can('edit_post', $id)) wp_send_json_error(['message'=>'没有权限编辑此内容。'], 403);
        $nonce = $_POST['nonce'] ?? '';
        if (!is_string($nonce) || !wp_verify_nonce(wp_unslash($nonce), 'vela_editor_' . $id)) wp_send_json_error(['message'=>'切换凭证已过期，请刷新编辑页面。'], 403);
        $mode = $_POST['editor_mode'] ?? null;
        if (!is_string($mode) || !isset(Vela_Content::editor_modes()[$mode])) wp_send_json_error(['message'=>'请选择有效的编辑器。'], 400);
        if ($mode === 'block' && !Vela_Content::block_available($post->post_type)) wp_send_json_error(['message'=>'此内容类型暂不支持区块编辑器。'], 400);
        // Store only a document preference. No publishing or content conversion happens here.
        update_post_meta($id, Vela_Content::EDITOR_META, $mode);
        if (Vela_Content::editor_mode($id) !== $mode) wp_send_json_error(['message'=>'编辑器设置保存失败，请重试。'], 500);
        wp_send_json_success(['mode'=>$mode, 'editUrl'=>admin_url('post.php?post=' . $id . '&action=edit')]);
    }
}
