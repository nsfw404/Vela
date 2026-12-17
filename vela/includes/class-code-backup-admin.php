<?php
if (!defined('ABSPATH')) exit;

/** Code backup download and read-only preflight; restoration is handled separately. */
final class Vela_Code_Backup_Admin {
    public function __construct() {
        add_action('admin_post_vela_code_backup_export', [$this, 'export_action']);
        add_action('admin_post_vela_code_backup_check', [$this, 'check_action']);
    }

    private function guard($action) {
        if (!Vela_Code_Backup::allowed()) wp_die('仅站点管理员可管理代码备份。', '', ['response'=>403]);
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') wp_die('请通过备份页面表单提交。', '', ['response'=>405]);
        check_admin_referer('vela_code_backup_' . $action);
        nocache_headers();
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
        header('X-Robots-Tag: noindex, nofollow, noarchive');
    }

    public function export_action() {
        $this->guard('export');
        if (headers_sent()) wp_die('响应已开始，下载已停止；请检查其他插件的提前输出。', '', ['response'=>500]);
        $backup = Vela_Code_Backup::capture();
        if (is_wp_error($backup)) wp_die(esc_html($backup->get_error_message()), '', ['response'=>409,'back_link'=>true]);
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="vela-code-backup-' . gmdate('Ymd\THis\Z') . '.json"');
        header('Cache-Control: private, no-store, no-cache, must-revalidate', true);
        header('Content-Length: ' . strlen($backup['json']));
        echo $backup['json'];
        exit;
    }

    public function check_action() {
        $this->guard('check');
        $file = $_FILES['vela_backup_file'] ?? null;
        if (!is_array($file) || !isset($file['error']) || !is_int($file['error']) || $file['error'] !== UPLOAD_ERR_OK
            || !is_string($file['name'] ?? null) || strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)) !== 'json'
            || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
            $result = new WP_Error('backup_upload', '请选择有效的 JSON 上传文件；请核对 PHP 上传限制与网络后重试，不要截断或编辑备份。');
        } else {
            $stream = @fopen($file['tmp_name'], 'rb');
            if (!$stream) $result = new WP_Error('backup_upload', '无法读取上传文件。');
            else {
                try { $json = stream_get_contents($stream, Vela_Code_Backup::MAX_BYTES+1); }
                finally { fclose($stream); }
                $result = Vela_Code_Backup::preflight($json);
                unset($json);
            }
        }
        // PHP discards its request upload; never move it into a web-accessible directory.
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: private, no-store, no-cache, must-revalidate', true);
        if (is_wp_error($result)) status_header(400);
        else status_header(200);
        echo '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Vela 代码备份预检查</title>';
        Vela_Admin_UI::styles();
        echo '<link rel="stylesheet" href="' . esc_url(VELA_URL . 'assets/site-releases.css?ver=' . VELA_VERSION) . '"></head><body class="vela-backup-report">';
        Vela_Admin_UI::open(); Vela_Admin_UI::page_header('代码备份预检查', '本次请求只核对文件和目标状态，不执行恢复。');
        Vela_Admin_UI::content_open('vela-release-shell');
        self::render_report($result);
        echo '<p><a class="ss-button" href="' . esc_url(add_query_arg(['page'=>Vela_Site_Releases::SLUG,'tab'=>'backup'],admin_url('admin.php'))) . '">返回代码备份</a></p>';
        Vela_Admin_UI::content_close(); Vela_Admin_UI::close();
        echo '</body></html>';
        exit;
    }

    public static function render_panel() {
        if (!Vela_Code_Backup::allowed()) { echo '<p role="alert">仅站点管理员可管理代码备份。</p>'; return; }
        echo '<section class="ss-card vela-release-card"><h2>联合发布代码备份</h2>';
        echo '<p>导出当前正式 Release 到最初基线的完整发布链，以及组内资源的正式 / 草稿 / 编辑器历史和全部引用代码快照。未纳入联合发布的资源不在范围内。</p>';
        echo '<p>本版不包含 WordPress 正文、字段、菜单、媒体、SEO、询盘、插件设置或外部服务凭据，不等于整站备份。代码可能含内嵌密钥、外链和内部标识，请安全保管下载文件。</p>';
        echo '<p>上限：完整 JSON 文件 16 MiB、发布记录 200 条、引用快照 1024 项、组内资源 32 项。达到任一上限或引用缺失时停止，不会生成截断备份。导出期间短暂占用代码写入锁。</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('vela_code_backup_export');
        echo '<input type="hidden" name="action" value="vela_code_backup_export"><button type="submit" class="ss-button ss-button-primary">下载代码备份 JSON</button></form></section>';
        echo '<section class="ss-card vela-release-card"><h2>恢复前预检查</h2>';
        echo '<p>上传原始 JSON 检查文件完整性、完整引用链、资源权限、来源站点、ID 冲突和目标版本差异。SHA256 不证明来源可信，也不审计代码安全。这是只读预检查；实际恢复请使用下方「受控恢复正式代码」，重新上传原文件并核对差异后确认。上传内容不会保存到媒体库、选项或可公开访问的目录。</p>';
        echo '<form method="post" enctype="multipart/form-data" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('vela_code_backup_check');
        echo '<input type="hidden" name="action" value="vela_code_backup_check"><input type="hidden" name="MAX_FILE_SIZE" value="' . Vela_Code_Backup::MAX_BYTES . '">';
        echo '<p><label for="vela-backup-file">选择代码备份 JSON（最多 16 MiB，PHP 上传限制可能更低）</label></p><p><input id="vela-backup-file" name="vela_backup_file" type="file" accept=".json,application/json" required></p>';
        echo '<button type="submit" class="ss-button">仅检查备份文件</button></form></section>';
        Vela_Code_Restore_Admin::render_panel();
    }

    public static function render_report($report) {
        echo '<section class="ss-card vela-release-card"><h2>预检查结果</h2>';
        if (is_wp_error($report)) { echo '<p role="alert">' . esc_html($report->get_error_message()) . '</p><p>没有执行恢复或写入代码。</p></section>'; return; }
        echo '<p><strong>文件格式与完整性校验通过；' . ($report['blockers'] ? '存在目标兼容性阻碍。' : '未发现本轮已检查的目标兼容性阻碍。') . '</strong></p>';
        echo '<p>导出时间（UTC）：' . esc_html($report['exported_at']) . ' · Vela ' . esc_html($report['version']) . ' · ' . esc_html((string)$report['bytes']) . ' 字节</p>';
        echo '<p>' . esc_html((string)count($report['items'])) . ' 个资源 · ' . esc_html((string)$report['records']) . ' 条发布记录 · ' . esc_html((string)$report['snapshots']) . ' 份快照</p>';
        echo '<p>备份正式版本：<code>' . esc_html(substr($report['archive_head'],0,8)) . '</code> · 目标当前版本：<code>' . esc_html($report['target_head'] === '' ? '无' : substr($report['target_head'],0,8)) . '</code></p>';
        echo '<p>文件校验值：<code class="vela-backup-hash">' . esc_html($report['checksum']) . '</code></p>';
        if ($report['blockers']) {
            echo '<div role="alert"><h3>需要先处理</h3><ul>';
            foreach ($report['blockers'] as $item) echo '<li>' . esc_html($item) . '</li>';
            echo '</ul></div>';
        }
        echo '<div class="vela-release-table" tabindex="0" role="region" aria-label="备份目标比较"><table class="widefat striped"><thead><tr><th scope="col">资源</th><th scope="col">正式代码</th><th scope="col">草稿指针</th><th scope="col">资源权限</th></tr></thead><tbody>';
        foreach ($report['items'] as $item) echo '<tr><th scope="row">' . esc_html($item['resource']) . '</th><td>' . ($item['formal_same'] ? '相同' : '不同或无版本记录') . '</td><td>' . ($item['draft_same'] ? '相同' : '不同或无版本记录') . '</td><td>' . ($item['permitted'] ? '当前可发布' : '不存在或无权发布') . '</td></tr>';
        echo '</tbody></table></div><ul>';
        foreach ($report['warnings'] as $warning) echo '<li>' . esc_html($warning) . '</li>';
        echo '</ul><p><strong>此报告仅记录检查时状态，不构成恢复许可；本次请求没有导入、发布或排队任务。需要恢复时，请返回代码备份页使用独立的受控恢复流程。</strong></p></section>';
    }
}
