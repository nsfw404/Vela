<?php
if (!defined('ABSPATH')) exit;

/** One read-only preview of two real WordPress routes, sharing the same code revisions. */
final class Vela_Page_Preview {
    private static function sample_type($post) {
        if (!$post || $post->post_status !== 'publish' || $post->post_password !== ''
            || !current_user_can('read_post', $post->ID)) return false;
        $type = Vela_Content::definition($post->post_type);
        if (!$type || Vela_Content::builtin($type['key']) || empty($type['enabled'])
            || !is_post_type_viewable($post->post_type) || !Vela_Code_Releases::allowed('content_' . $type['key'])) return false;
        return $type;
    }

    private static function samples() {
        $types = [];
        foreach (Vela_Content::definitions() as $key=>$type) {
            if (!Vela_Content::builtin($key) && !empty($type['enabled'])) $types[] = Vela_Content::post_type($key);
        }
        if (!$types) return [];
        $posts = get_posts(['post_type'=>$types, 'post_status'=>'publish', 'has_password'=>false,
            'numberposts'=>50, 'orderby'=>'modified', 'order'=>'DESC', 'update_post_meta_cache'=>false, 'update_post_term_cache'=>false]);
        $samples = [];
        foreach ($posts as $post) {
            $type = self::sample_type($post);
            if ($type) $samples[$post->ID] = $type['label'] . ' · ' . ($post->post_title ?: '无标题') . ' (#' . $post->ID . ')';
        }
        return $samples;
    }

    public static function controls() {
        if (!Vela_Code_Releases::allowed('site') || !Vela_Page_HTML::theme_ready()) return;
        $samples = self::samples();
        ?>
        <div class="ss-embedded-toolbar">
            <label for="vela-page-sample">样例内容</label>
            <select id="vela-page-sample" aria-describedby="vela-page-preview-help" style="max-width:100%" <?php disabled(!$samples); ?>>
                <option value="0">仅当前页面与站点模板</option>
                <?php foreach ($samples as $id=>$label) : ?>
                    <option value="<?php echo (int) $id; ?>"><?php echo esc_html($label); ?></option>
                <?php endforeach; ?>
            </select>
            <button type="button" class="ss-button" id="vela-page-unified-preview" aria-describedby="vela-page-preview-help">统一预览草稿</button>
        </div>
        <p class="ss-editor-caption" id="vela-page-preview-help">
            先保存本页代码草稿，再用已保存的站点模板预览。选中样例可同时查看内容模板的详情页。其他编辑窗口请先保存草稿。
            <?php echo $samples ? '最多列出最近更新的 50 条公开、无密码的自定义内容。' : '暂无公开、无密码的自定义内容，仍可预览页面与站点模板。'; ?>
            仅当前账号可看，有效期一小时。此操作不会发布代码或加入联合发布。
        </p>
        <?php
    }

    /** Only local core preview URLs, never a submitted URL. The site template applies to both views. */
    public static function targets($page_id, $sample_id) {
        $page = get_post($page_id);
        if (!Vela_Page_HTML::theme_ready() || !$page || $page->post_type !== 'page'
            || !in_array($page->post_status, ['draft','pending','future','publish','private'], true)) {
            return new WP_Error('preview_page', '请确认 Vela Theme 已启用，并先将 WordPress 页面保存为草稿或发布。');
        }
        $targets = ['page_' . $page_id=>['id'=>$page_id]];
        if ($sample_id) {
            $type = self::sample_type(get_post($sample_id));
            if (!$type) return new WP_Error('preview_sample', '样例不可用，请重新选择公开且无密码的样例。');
            $targets['content_' . $type['key']] = ['id'=>$sample_id];
        }
        foreach ($targets as $resource=>$target) {
            $url = Vela_Code_Releases::safe_preview_target(get_preview_post_link($target['id']), '');
            if (!$url) return new WP_Error('preview_url', '无法生成本站预览网址，请检查页面或样例的固定链接。');
            $targets[$resource]['url'] = $url;
        }
        $targets['site'] = [];
        return $targets;
    }

    public static function checked_targets(array $targets, $view) {
        $page = array_key_first($targets);
        $page_id = $targets[$page]['id'];
        $sample_id = 0;
        foreach ($targets as $key=>$target) {
            if (strpos($key, 'content_') === 0) $sample_id = $target['id'];
        }
        $current = self::targets($page_id, $sample_id);
        if (is_wp_error($current)) return $current;
        $route = $view === 'overview' ? $page : $view;
        if (array_keys($current) !== array_keys($targets) || !isset($targets[$route]['id'])
            || !is_singular() || is_feed() || is_embed() || is_trackback() || is_404()
            || (int) get_queried_object_id() !== $targets[$route]['id'] || post_password_required($targets[$route]['id'])) {
            return new WP_Error('preview_target', '页面或样例不匹配、受密码保护或已变化，请返回编辑器重新预览。');
        }
        return $current;
    }

    private static function version(array $item) {
        return $item['draft_ref'] === '' ? '沿用原始配置' : '已保存草稿 ' . substr($item['draft_ref'], 0, 8);
    }

    /** Keep the page and single-post queries intact, including their own header, CSS and scripts. */
    public static function overview(array $items, array $frames) {
        header('Content-Type: text/html; charset=UTF-8');
        ?>
        <!doctype html>
        <html lang="zh-CN">
        <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <meta name="robots" content="noindex,nofollow">
            <title>统一预览草稿 · Vela</title>
            <style>
                *{box-sizing:border-box}body{margin:0;background:#f1f5f9;color:#172033;font:15px/1.5 system-ui,sans-serif}
                header{padding:14px 18px;background:#132941;color:white}h1,h2,p{margin:0}h1{font-size:18px}p{margin-top:4px;font-size:13px}
                main{display:grid;grid-auto-flow:column;grid-auto-columns:minmax(0,1fr);gap:12px;padding:12px}
                section{border:1px solid #ccd6e2;border-radius:8px;overflow:hidden;background:white}
                h2{font-size:15px;overflow-wrap:anywhere}div{padding:10px 12px}a{color:#1457b6;margin-left:10px}
                iframe{display:block;width:100%;border:0;border-top:1px solid #ccd6e2;height:max(420px,calc(100vh - 200px))}
                @media(max-width:780px){main{grid-auto-flow:row}iframe{height:70vh}}
            </style>
        </head>
        <body>
            <header>
                <h1>统一预览草稿 · 站点模板 · <?php echo esc_html(self::version($items['site'])); ?></h1>
                <p>仅当前账号可见。正文和字段使用当前数据，空详情模板沿用站点模板。浏览普通链接会离开草稿预览。</p>
            </header>
            <main>
                <?php foreach ($frames as $resource=>$url) : $item = $items[$resource]; ?>
                    <section>
                        <div>
                            <h2><?php echo esc_html($item['label']); ?></h2>
                            <p><?php echo esc_html(self::version($item)); ?><a href="<?php echo esc_url($url); ?>" target="_blank" rel="noopener noreferrer">在新窗口查看</a></p>
                        </div>
                        <iframe title="<?php echo esc_attr($item['label']); ?>" src="<?php echo esc_url($url); ?>"></iframe>
                    </section>
                <?php endforeach; ?>
            </main>
        </body>
        </html>
        <?php
    }
}
