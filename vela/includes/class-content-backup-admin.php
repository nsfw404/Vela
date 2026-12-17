<?php
if (!defined('ABSPATH')) exit;

/** Download and read-only multipart preflight. There is no content import endpoint. */
final class Vela_Content_Backup_Admin {
    public function __construct() {
        add_action('admin_post_vela_content_backup_export', [$this, 'export_action']);
        add_action('admin_post_vela_content_backup_check', [$this, 'check_action']);
    }

    private function guard($action) {
        if (!Vela_Content_Backup::allowed()) wp_die('仅拥有原始 HTML 权限的站点管理员可管理内容备份。', '', ['response' => 403]);
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') wp_die('请通过内容备份页面表单提交。', '', ['response' => 405]);
        check_admin_referer('vela_content_backup_' . $action);
        nocache_headers();
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
        header('X-Robots-Tag: noindex, nofollow, noarchive');
        header('Cache-Control: private, no-store, no-cache, must-revalidate', true);
    }

    public function export_action() {
        $this->guard('export');
        if (headers_sent()) wp_die('响应已开始，下载已停止；请检查其他插件的提前输出。', '', ['response' => 500]);
        $backup = Vela_Content_Backup::capture();
        if (is_wp_error($backup)) wp_die(esc_html($backup->get_error_message()), '', ['response' => 409, 'back_link' => true]);
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="vela-content-backup-' . gmdate('Ymd\THis\Z') . '.json"');
        header('Content-Length: ' . strlen($backup['json']));
        echo $backup['json'];
        exit;
    }

    public function check_action() {
        $this->guard('check');
        $file = $_FILES['vela_content_backup_file'] ?? null;
        if (!is_array($file) || ($file['error'] ?? null) !== UPLOAD_ERR_OK
            || !is_string($file['name'] ?? null) || strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)) !== 'json'
            || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
            $result = new WP_Error('content_upload', '请选择有效的 JSON 上传文件；请核对 PHP 上传限制与网络，不要截断或编辑备份。');
        } else {
            $stream = @fopen($file['tmp_name'], 'rb');
            if (!$stream) $result = new WP_Error('content_upload', '无法读取上传文件。');
            else {
                try { $json = stream_get_contents($stream, Vela_Content_Backup::MAX_BYTES + 1); }
                finally { fclose($stream); }
                $result = Vela_Content_Backup::preflight($json);
                unset($json);
            }
        }
        header('Content-Type: text/html; charset=utf-8');
        status_header(is_wp_error($result) ? 400 : 200);
        echo '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Vela 内容备份预检查</title>';
        Vela_Admin_UI::styles();
        echo '<link rel="stylesheet" href="' . esc_url(VELA_URL . 'assets/site-releases.css?ver=' . VELA_VERSION) . '"></head><body class="vela-backup-report">';
        Vela_Admin_UI::open(); Vela_Admin_UI::page_header('内容备份预检查', '检查正文、字段与 SEO 文件及当前目标差异。');
        Vela_Admin_UI::content_open('vela-release-shell'); self::render_report($result);
        echo '<p><a class="ss-button" href="' . esc_url(add_query_arg(['page' => Vela_Site_Releases::SLUG, 'tab' => 'content-backup'], admin_url('admin.php'))) . '">返回内容备份</a></p>';
        Vela_Admin_UI::content_close(); Vela_Admin_UI::close();
        echo '</body></html>';
        exit;
    }

    public static function render_panel() {
        if (!Vela_Content_Backup::allowed()) { echo '<p role="alert">仅拥有原始 HTML 权限的站点管理员可管理内容备份。</p>'; return; }
        Vela_Content_Restore_Admin::panel();
        echo '<section class="ss-card vela-release-card"><h2>内容数据备份</h2>';
        echo '<p>导出文章、页面及当前已配置的 Vela 栏目（含停用栏目）的正文、摘要、标题、状态、时间、作者 / 父级 ID，字段定义、已定义的 Vela 字段、单页 SEO、noindex、链接结构、编辑器选择及缩略图引用。包含草稿、私密和回收站内容；排除自动草稿。</p>';
        echo '<p>这是独立的内容数据文件，不等于整站备份，也不进入代码恢复流程。本阶段提供导出与只读预检查，没有内容导入 / 恢复功能。</p>';
        echo '<p>分类与关系、菜单、媒体文件、用户资料、访问密码、栏目模板代码和代码历史、全局 SEO / 站点设置、询盘及服务凭据不在范围内。已删除字段与其他插件的字段不导出。受密码保护的内容只记录保护标记。正文、字段和 SEO 可能含个人资料或内嵌密钥，请安全保管文件。</p>';
        echo '<p>上限：完整 JSON 16 MiB、内容 500 项、字段记录 25000 条。超限或读取失败整体停止，不截断。导出前请暂停编辑；两次读取一致不代表数据库事务快照，仍须独立备份数据库和媒体。</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'; wp_nonce_field('vela_content_backup_export');
        echo '<input type="hidden" name="action" value="vela_content_backup_export"><button type="submit" class="ss-button ss-button-primary">下载内容备份 JSON</button></form></section>';
        echo '<section class="ss-card vela-release-card"><h2>内容文件预检查</h2><p>核对格式、完整性、来源 / 版本及目标差异，并检查作者、父级、已识别的附件引用和当前目标分类 / 传统菜单关联。URL 仅统计候选，不访问网址。依赖核对不代表这些资料已包含在文件中；SHA256 不证明来源可信。上传内容仅用于本次检查，不写入媒体库、选项或公开目录。</p>';
        echo '<form method="post" enctype="multipart/form-data" action="' . esc_url(admin_url('admin-post.php')) . '">'; wp_nonce_field('vela_content_backup_check');
        echo '<input type="hidden" name="action" value="vela_content_backup_check"><input type="hidden" name="MAX_FILE_SIZE" value="' . Vela_Content_Backup::MAX_BYTES . '">';
        echo '<p><label for="vela-content-backup-file">选择内容备份 JSON（最多 16 MiB，PHP 上传限制可能更低）</label></p><p><input id="vela-content-backup-file" name="vela_content_backup_file" type="file" accept=".json,application/json" required></p>';
        echo '<button type="submit" class="ss-button">仅检查内容文件</button></form></section>';
    }

    public static function render_report($report) {
        echo '<section class="ss-card vela-release-card"><h2>内容备份检查结果</h2>';
        if (is_wp_error($report)) { echo '<p role="alert">' . esc_html($report->get_error_message()) . '</p><p>没有导入、恢复或写入内容。</p></section>'; return; }
        echo '<p><strong>格式与完整性通过；' . ($report['blockers'] ? '存在目标依赖或兼容性阻碍。' : '本轮已检查项目未发现目标兼容性阻碍。') . '</strong></p>';
        echo '<p>导出时间（UTC）：' . esc_html($report['exported_at']) . ' · Vela ' . esc_html($report['version']) . ' · ' . esc_html((string) $report['bytes']) . ' 字节</p>';
        echo '<p>' . esc_html((string) count($report['items'])) . ' 项内容 · ' . esc_html((string) $report['metadata']) . ' 条字段记录 · ' . esc_html((string) $report['definitions']) . ' 份类型 / 字段定义</p>';
        echo '<p>文件校验值：<code class="vela-backup-hash">' . esc_html($report['checksum']) . '</code></p>';
        if ($report['blockers']) { echo '<div role="alert"><h3>需要核对</h3><ul>'; foreach ($report['blockers'] as $item) echo '<li>' . esc_html($item) . '</li>'; echo '</ul></div>'; }
        echo '<div class="vela-release-table" tabindex="0" role="region" aria-label="内容备份目标差异"><table class="widefat striped"><thead><tr><th scope="col">内容 ID</th><th scope="col">类型 / 标题</th><th scope="col">当前目标</th></tr></thead><tbody>';
        foreach ($report['items'] as $item) echo '<tr><th scope="row">' . esc_html((string) $item['id']) . '</th><td>' . esc_html($item['type'] . ' · ' . $item['title']) . '</td><td>' . esc_html($item['state']) . '</td></tr>';
        echo '</tbody></table></div>';
        if (isset($report['dependencies'])) self::render_dependencies($report['dependencies']);
        echo '<ul>'; foreach ($report['warnings'] as $warning) echo '<li>' . esc_html($warning) . '</li>';
        echo '</ul><p><strong>本阶段没有内容恢复功能；兼容性检查通过不构成恢复许可。</strong></p></section>';
    }

    private static function render_dependencies(array $report) {
        echo '<section class="vela-release-history" aria-labelledby="vela-dependency-title"><h3 id="vela-dependency-title">数据依赖核对</h3>';
        echo '<p>核对文件引用及当前目标状态，不扩大备份范围。分类和菜单反映本次检查时的目标关联，无法还原文件导出时的关联。</p>';
        $labels = ['authors'=>'作者 ID','parent_links'=>'内容父级引用','attachments'=>'附件引用（按内容去重）','taxonomy_links'=>'当前分类关联','menu_items'=>'当前传统菜单项','urls'=>'URL 属性 / 字段候选'];
        echo '<div class="vela-release-table" tabindex="0" role="region" aria-label="依赖核对数量"><table class="widefat striped"><thead><tr><th scope="col">核对范围</th><th scope="col">数量</th></tr></thead><tbody>';
        foreach ($labels as $key=>$label) echo '<tr><th scope="row">' . esc_html($label) . '</th><td>' . esc_html((string)$report['counts'][$key]) . '</td></tr>';
        echo '</tbody></table></div><p><strong>' . esc_html((string)$report['blocked']) . ' 项阻碍 · ' . esc_html((string)$report['warning']) . ' 项提醒</strong>。';
        if (!$report['blocked'] && !$report['warning']) echo '本次已识别的引用范围内未发现阻碍；下方未覆盖项仍须核对。';
        echo '</p>';
        if ($report['details']) {
            echo '<p>显示 ' . esc_html((string)count($report['details'])) . ' / ' . esc_html((string)$report['total_details']) . ' 条问题；数量汇总包含全部已发现问题。</p>';
            echo '<div class="vela-release-table" tabindex="0" role="region" aria-label="依赖问题清单"><table class="widefat striped"><thead><tr><th scope="col">依赖 / ID</th><th scope="col">状态</th><th scope="col">需要核对</th></tr></thead><tbody>';
            foreach ($report['details'] as $item) echo '<tr><th scope="row">' . esc_html($item['kind'] . ' / ' . $item['id']) . '</th><td>' . ($item['level'] === 'blocked' ? '阻碍' : '提醒') . '</td><td>' . esc_html($item['message']) . '</td></tr>';
            echo '</tbody></table></div>';
        }
        echo '<p>URL 候选：本站绝对地址 ' . esc_html((string)$report['urls']['local']) . ' · 外部绝对地址 ' . esc_html((string)$report['urls']['external']) . ' · 相对地址 ' . esc_html((string)$report['urls']['relative']) . ' · 锚点 ' . esc_html((string)$report['urls']['fragment']) . ' · 其他 / 待人工解析 ' . esc_html((string)$report['urls']['other']) . '。未发送网络请求。</p><ul>';
        foreach ($report['notes'] as $note) echo '<li>' . esc_html($note) . '</li>';
        echo '</ul></section>';
    }
}
