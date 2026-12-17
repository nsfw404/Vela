<?php
if (!defined('ABSPATH')) exit;

/** Explicit two-upload confirmation; uploaded source code is never persisted for review. */
final class Vela_Code_Restore_Admin {
    public function __construct() {
        add_action('admin_post_vela_code_restore_review',[$this,'review_action']);
        add_action('admin_post_vela_code_restore_commit',[$this,'commit_action']);
        add_action('admin_post_vela_code_restore_download',[$this,'download_action']);
        add_action('admin_post_vela_code_restore_delete',[$this,'delete_action']);
    }
    private function guard($action) {
        if(!Vela_Code_Backup::allowed()) wp_die('仅站点管理员可恢复正式代码。','',['response'=>403]);
        if(($_SERVER['REQUEST_METHOD']??'')!=='POST') wp_die('请通过恢复页面表单提交。','',['response'=>405]);
        check_admin_referer($action);
        nocache_headers(); header('Cache-Control: private, no-store, no-cache, must-revalidate',true);
        header('X-Content-Type-Options: nosniff'); header('X-Robots-Tag: noindex, nofollow, noarchive'); header('Referrer-Policy: same-origin');
    }
    private function upload() {
        $file=$_FILES['vela_restore_file']??null;
        if(!is_array($file) || ($file['error']??null)!==UPLOAD_ERR_OK || !is_string($file['name']??null)
            || strtolower(pathinfo($file['name'],PATHINFO_EXTENSION))!=='json' || !is_string($file['tmp_name']??null)
            || !is_uploaded_file($file['tmp_name'])) return new WP_Error('restore_upload','请选择有效的原始 JSON 文件，核对 PHP 上传限制，不要裁剪备份。');
        $stream=@fopen($file['tmp_name'],'rb'); if(!$stream) return new WP_Error('restore_upload','无法读取上传文件。');
        try { return stream_get_contents($stream,Vela_Code_Backup::MAX_BYTES+1); } finally { fclose($stream); }
    }
    private static function file_input() {
        echo '<input type="hidden" name="MAX_FILE_SIZE" value="'.Vela_Code_Backup::MAX_BYTES.'"><p><label for="vela-restore-file">选择原始代码备份 JSON（最多 16 MiB）</label></p><p><input id="vela-restore-file" name="vela_restore_file" type="file" accept=".json,application/json" required></p>';
    }
    private static function form_start($action) {
        echo '<form method="post" enctype="multipart/form-data" action="'.esc_url(admin_url('admin-post.php')).'">';
        wp_nonce_field($action); echo '<input type="hidden" name="action" value="'.esc_attr($action).'">';
    }
    public static function render_panel() {
        if(!Vela_Code_Backup::allowed()) return;
        echo '<section class="ss-card vela-release-card"><h2>受控恢复正式代码</h2><p>仅支持同站、已有联合发布且组内资源相同的正式代码恢复。当前草稿、编辑器历史、进入基线及 WordPress 数据保持；不导入备份中的草稿或旧发布链。</p><p>先上传查看代码差异，再重新选择同一个原始文件并明确确认。确认有效期 15 分钟，绑定当前账号、站点、文件和代码状态；任一状态变化须重新核对。SHA256 不证明来源可信或代码安全。</p><p>提交时自动保存当前完整代码备份到非自动加载的私有数据库分块，校验成功后才切换。恢复快照会写入不可变代码存储；若后续校验或切换失败，未引用快照可能保留且不会自动清理。最多保留 10 份检查点、200 条操作摘要；旧备份须下载另存后明确移除，不自动裁剪。数据库和媒体的整站备份仍由运维负责。</p>';
        self::form_start('vela_code_restore_review'); self::file_input();
        echo '<button class="ss-button" type="submit">核对正式代码恢复差异</button></form></section>';
        self::render_jobs();
    }
    public static function render_jobs() {
        $jobs=Vela_Code_Restore::jobs();
        echo '<section class="ss-card vela-release-card"><h2>恢复记录与恢复前备份</h2>';
        if(is_wp_error($jobs)) { echo '<p role="alert">'.esc_html($jobs->get_error_message()).'</p></section>'; return; }
        $retained=0; $bytes=0; foreach($jobs as $job) if(!$job['backup_deleted']) { $retained++; $bytes+=$job['bytes']; }
        echo '<p>保留检查点 '.esc_html((string)$retained).' / 10 份，声明 JSON 总量 '.esc_html((string)$bytes).' 字节；不计入原代码版本存储概览。失败的分块可能不完整，请下载校验后另存。操作摘要 '.esc_html((string)count($jobs)).' / 200 条。</p>';
        if(!$jobs) echo '<p>尚无受控恢复操作。</p>';
        $labels=['preparing'=>'备份准备中 / 需复核','ready'=>'已建立备份 / 提交结果待复核','committed'=>'已提交','committed_warning'=>'已提交，后续通知需核对','failed'=>'提交前失败','uncertain'=>'结果待核对'];
        foreach(array_reverse($jobs) as $job) {
            echo '<div class="vela-release-history"><h3>'.esc_html($job['created_at']).' · '.esc_html($labels[$job['status']]??'状态待核对').'</h3><p>操作 <code>'.esc_html($job['id']).'</code> · 用户 '.esc_html((string)$job['user_id']).'</p><p>恢复前 <code>'.esc_html(substr($job['before_head'],0,8)).'</code> → 计划 Release <code>'.esc_html(substr($job['release'],0,8)).'</code> · 来源 <code>'.esc_html(substr($job['archive_head'],0,8)).'</code></p><p>来源文件校验值 <code class="vela-backup-hash">'.esc_html($job['archive_checksum']).'</code></p>';
            if(in_array($job['status'],['ready','preparing','uncertain'],true)) echo '<p role="alert">请求可能中断；状态标签不是提交凭证。请核对发布历史中的计划 Release，勿直接重复执行。</p>';
            echo '<p><a class="ss-button" href="'.esc_url(add_query_arg(['page'=>Vela_Site_Releases::SLUG],admin_url('admin.php'))).'">从发布历史核对或回滚</a></p>';
            if(empty($job['backup_deleted'])) {
                echo '<p>恢复前备份 '.esc_html((string)$job['bytes']).' 字节；不含数据库全站数据。</p>';
                self::form_start('vela_code_restore_download'); echo '<input type="hidden" name="restore_job" value="'.esc_attr($job['id']).'"><button class="ss-button" type="submit">下载恢复前备份</button></form>';
                self::form_start('vela_code_restore_delete'); echo '<input type="hidden" name="restore_job" value="'.esc_attr($job['id']).'"><p><label><input type="checkbox" name="delete_ack" value="1" required> 我已另存并确认移除此检查点；操作摘要与正式代码保留。</label></p><button class="ss-button" type="submit">移除此恢复前备份</button></form>';
            } else echo '<p>恢复前备份已由管理员明确移除，操作摘要保留。</p>';
            echo '</div>';
        }
        echo '</section>';
    }
    public static function render_review($review) {
        if(is_wp_error($review)) { echo '<p role="alert">'.esc_html($review->get_error_message()).'</p><p>未执行恢复。</p>'; return; }
        echo '<section class="ss-card vela-release-card"><h2>正式代码恢复差异确认</h2><p>当前 Release <code>'.esc_html(substr($review['before']['id'],0,8)).'</code>，备份正式版本 <code>'.esc_html(substr($review['target']['id'],0,8)).'</code>；'.esc_html((string)count($review['changed'])).' 项代码内容变化。当前草稿保持。差异显示有长度限制，截断处须结合可信原文件核对。</p><p>此步骤没有保存上传内容，也没有切换正式代码；确认后才自动建立恢复前备份。</p></section>';
        foreach($review['changed'] as $resource) {
            $old=$review['current']['payload']['snapshots'][$review['before']['refs'][$resource]]['data'];
            $new=$review['source']['payload']['snapshots'][$review['target']['refs'][$resource]]['data'];
            Vela_Site_Releases::render_item_diff($resource,$old,$new);
        }
        echo '<section class="ss-card vela-release-card"><h2>重新选择原文件并确认</h2>';
        self::form_start('vela_code_restore_commit');
        echo '<input type="hidden" name="restore_ticket" value="'.esc_attr($review['ticket']).'">'; self::file_input();
        echo '<p><label><input type="checkbox" name="restore_ack" value="1" required> 我信任文件来源并已核对差异，确认仅恢复正式代码，保留当前草稿；提交前自动保存恢复前代码备份。</label></p><button type="submit" class="ss-button ss-button-primary">确认恢复正式代码</button></form></section>';
    }
    private function page($title, callable $body, $status=200) {
        status_header($status); header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.esc_html($title).'</title>';
        Vela_Admin_UI::styles(); echo '<link rel="stylesheet" href="'.esc_url(VELA_URL.'assets/site-releases.css?ver='.VELA_VERSION).'"></head><body class="vela-backup-report">';
        Vela_Admin_UI::open(); Vela_Admin_UI::page_header($title,'仅管理定义范围内正式代码，当前草稿保持。'); Vela_Admin_UI::content_open('vela-release-shell');
        $body(); echo '<p><a class="ss-button" href="'.esc_url(add_query_arg(['page'=>Vela_Site_Releases::SLUG,'tab'=>'backup'],admin_url('admin.php'))).'">返回代码备份</a></p>';
        Vela_Admin_UI::content_close(); Vela_Admin_UI::close(); echo '</body></html>'; exit;
    }
    public function review_action() {
        $this->guard('vela_code_restore_review'); $json=$this->upload();
        $review=is_wp_error($json)?$json:Vela_Code_Restore::review($json);
        $this->page('正式代码恢复差异',function()use($review){self::render_review($review);},is_wp_error($review)?409:200);
    }
    public function commit_action() {
        $this->guard('vela_code_restore_commit'); $json=$this->upload();
        $ticket=isset($_POST['restore_ticket']) && is_string($_POST['restore_ticket'])?wp_unslash($_POST['restore_ticket']):'';
        $result=is_wp_error($json)?$json:Vela_Code_Restore::commit($json,$ticket,($_POST['restore_ack']??'')==='1');
        $this->page('正式代码恢复结果',function()use($result){
            if(is_wp_error($result)) echo '<p role="alert">'.esc_html($result->get_error_message()).'</p>';
            else {
                echo '<section class="ss-card vela-release-card"><h2>正式代码已恢复</h2><p>新 Release <code>'.esc_html(substr($result['release'],0,8)).'</code>，当前草稿保持。恢复前备份与操作记录如下。需要撤销时，从发布历史选择恢复前 Release 核对并回滚。</p>';
                if($result['status']!=='committed' || $result['audit_warning']) echo '<p role="alert">代码已切换，但后续通知或状态写入未完全确认。请核对当前 Release、缓存与操作记录，不要重复提交。</p>';
                echo '</section>';
            }
            self::render_jobs();
        },is_wp_error($result)?409:200);
    }
    public function download_action() {
        $this->guard('vela_code_restore_download');
        $id=isset($_POST['restore_job']) && is_string($_POST['restore_job'])?wp_unslash($_POST['restore_job']):'';
        $checkpoint=Vela_Code_Restore::checkpoint($id);
        if(is_wp_error($checkpoint)) wp_die(esc_html($checkpoint->get_error_message()),'',['response'=>409]);
        if(headers_sent()) wp_die('响应已经开始，已停止下载。','',['response'=>500]);
        header('Content-Type: application/json; charset=utf-8'); header('Content-Disposition: attachment; filename="vela-before-restore-'.$id.'.json"');
        header('Content-Length: '.strlen($checkpoint['json'])); echo $checkpoint['json']; exit;
    }
    public function delete_action() {
        $this->guard('vela_code_restore_delete');
        $id=isset($_POST['restore_job']) && is_string($_POST['restore_job'])?wp_unslash($_POST['restore_job']):'';
        $result=Vela_Code_Restore::delete_checkpoint($id,($_POST['delete_ack']??'')==='1');
        $this->page('恢复前备份移除结果',function()use($result){
            echo '<p role="'.(is_wp_error($result)?'alert':'status').'">'.esc_html(is_wp_error($result)?$result->get_error_message():'恢复前备份已移除，操作摘要与正式代码保留。').'</p>'; self::render_jobs();
        },is_wp_error($result)?409:200);
    }
}
