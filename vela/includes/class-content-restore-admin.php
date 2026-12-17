<?php
if(!defined('ABSPATH'))exit;
require_once __DIR__.'/class-content-diff.php';

final class Vela_Content_Restore_Admin {
    public function __construct(){foreach(['export','check','review','commit','download','remove','recheck'] as $action)add_action('admin_post_vela_content_bundle_'.$action,[$this,$action.'_action']);}
    private function guard($action){
        if(!Vela_Content_Backup::allowed())wp_die('仅站点管理员可管理完整内容恢复。','',['response'=>403]);
        if(($_SERVER['REQUEST_METHOD']??'')!=='POST')wp_die('请使用完整内容备份表单提交。','',['response'=>405]);check_admin_referer('vela_content_bundle_'.$action);
        nocache_headers();header('Cache-Control: private, no-store, no-cache, must-revalidate',true);header('X-Content-Type-Options: nosniff');header('X-Robots-Tag: noindex, nofollow, noarchive');header('Referrer-Policy: same-origin');
    }
    private function upload(){
        $f=$_FILES['vela_bundle_file']??null;if(!is_array($f)||($f['error']??null)!==UPLOAD_ERR_OK||!is_string($f['tmp_name']??null)||!is_uploaded_file($f['tmp_name'])||!is_string($f['name']??null)||strtolower(pathinfo($f['name'],PATHINFO_EXTENSION))!=='json')return new WP_Error('bundle_upload','请选择原始完整内容包JSON；检查PHP上传限制，不要截断文件。');
        $s=@fopen($f['tmp_name'],'rb');if(!$s)return new WP_Error('bundle_upload','无法读取上传文件。');try{return stream_get_contents($s,Vela_Content_Bundle::MAX_BYTES+1);}finally{fclose($s);}
    }
    private static function form($action,$upload=false){echo '<form method="post"'.($upload?' enctype="multipart/form-data"':'').' action="'.esc_url(admin_url('admin-post.php')).'">';wp_nonce_field('vela_content_bundle_'.$action);echo '<input type="hidden" name="action" value="vela_content_bundle_'.esc_attr($action).'">';}
    private static function file($suffix,$label,$help=''){echo '<div class="vela-file-field"><input type="hidden" name="MAX_FILE_SIZE" value="'.Vela_Content_Bundle::MAX_BYTES.'"><label for="vela-bundle-'.esc_attr($suffix).'">'.esc_html($label).'</label><input class="vela-bundle-file" id="vela-bundle-'.esc_attr($suffix).'" type="file" name="vela_bundle_file" accept=".json,application/json" required><p class="ss-field-help">'.esc_html($help).'</p></div>';}
    public static function panel(){
        if(!Vela_Content_Backup::allowed())return;
        echo '<section class="ss-card vela-release-card"><h2>完整内容包与受控恢复</h2><p>包含正文、当前字段与SEO、完整分类树与关系、传统菜单及位置、区块导航、可复用区块、作者身份指纹和附件文件清单。媒体只校验uploads内原始及派生文件，不包含二进制；代码、询盘、访问密码、全局配置和凭据不在范围内。</p><p>同站同ID、相同资源集合与字段定义才能恢复，不自动创建、删除或跨站映射。恢复要求相关表均为InnoDB；自动建立私有恢复前备份，正文、字段、分类关系与菜单在同一事务中提交，失败整体回滚。请先暂停编辑，并另存数据库和媒体备份。</p>';
        echo '<div class="vela-restore-step"><h3>1. 导出当前内容</h3><p>下载当前站点的完整内容包，作为后续检查或恢复的可信原文件。</p>';
        self::form('export');echo '<button class="ss-button ss-button-primary" type="submit">下载完整内容包</button></form></div>';
        echo '<div class="vela-restore-step"><h3>2. 只读检查</h3><p>检查格式、完整性、来源、版本和目标依赖，不写入内容。</p>';
        self::form('check',true);self::file('check','选择用于只读检查的内容包 JSON','最多 32 MiB；若 PHP 上传限制更低，请先在主机调整。');echo '<button class="ss-button" type="submit">仅检查完整内容包</button></form></div>';
        echo '<div class="vela-restore-step"><h3>3. 核对恢复差异</h3><p>先选择原文件查看实际差异并取得确认票据；真正提交时还需再次选择同一文件并明确确认。</p>';
        self::form('review',true);self::file('review','选择用于核对差异的内容包 JSON','本步骤只生成差异与确认票据，不写入内容。');echo '<button class="ss-button" type="submit">核对内容恢复差异</button></form></div></section>';self::jobs();
    }
    public static function jobs(){
        $jobs=Vela_Content_Restore::jobs();echo '<section class="ss-card vela-release-card"><h2>内容恢复记录与检查点</h2>';
        if(is_wp_error($jobs)){echo '<p role="alert">'.esc_html($jobs->get_error_message()).'</p></section>';return;}
        $retained=0;foreach($jobs as $job)if(!$job['deleted'])$retained++;
        echo '<p>保留检查点 '.esc_html((string)$retained).' / 10 份，操作摘要 '.esc_html((string)count($jobs)).' / 200 条；按操作创建顺序显示，最新在前，不自动清理。检查点应安全另存；需要撤销时，用下载的检查点重新核对差异并确认恢复。结果待核对时先刷新本页，再点“核对提交结果”；核对只检查记录与当前内容，并重试缓存通知，不重复恢复内容。待核对操作解决前暂停新的恢复。</p>';
        echo '<p>移除检查点只释放检查点名额，不减少操作摘要。容量在生成确认票据前及提交时复核；达到摘要上限后，本版本暂停新增恢复，现有检查点仍可下载。</p>';
        $capacity=Vela_Content_Restore::capacity($jobs);if(is_wp_error($capacity))echo '<p role="alert">'.esc_html($capacity->get_error_message()).'</p>';
        if(!$jobs)echo '<p>尚无内容恢复操作。</p>';
        $labels=['preparing'=>'检查点准备中，需核对','ready'=>'检查点就绪，提交状态需核对','committed_pending'=>'数据库已提交，缓存通知待核对','committed'=>'数据库已提交','warning'=>'已提交，通知或当前内容需核对','failed'=>'已确认未提交 / 已回滚','uncertain'=>'结果不确定，勿重复提交'];
        foreach(array_reverse($jobs) as $j){echo '<div class="vela-release-history"><h3>'.esc_html($j['created_at']).' · '.esc_html($labels[$j['status']]).'</h3><p>操作 <code class="vela-backup-hash">'.esc_html($j['id']).'</code> · 用户 '.esc_html((string)$j['user']).' · '.esc_html((string)$j['bytes']).' 字节</p>';
            if(in_array($j['status'],['preparing','ready','committed_pending','uncertain','warning'],true)){self::form('recheck');echo '<input type="hidden" name="restore_job" value="'.esc_attr($j['id']).'"><button class="ss-button" type="submit">核对提交结果</button></form>';}
            self::warnings_html($j);
            if(!$j['deleted']){self::form('download');echo '<input type="hidden" name="restore_job" value="'.esc_attr($j['id']).'"><button class="ss-button" type="submit">下载内容恢复前备份</button></form>';
                $incomplete=is_array($j['warnings']??[])&&in_array('checkpoint_incomplete',$j['warnings']??[],true)&&$j['status']==='failed';
                self::form('remove');echo '<input type="hidden" name="restore_job" value="'.esc_attr($j['id']).'"><p><label><input type="checkbox" name="remove_ack" value="1" required> '.($incomplete?'我已核对未提交结果，确认移除此不完整检查点；它不能作为恢复备份，操作摘要保留。':'我已下载另存并确认移除此检查点，操作摘要保留。').'</label></p><button class="ss-button" type="submit">移除此内容检查点</button></form>';
            }else echo '<p>检查点已由管理员明确移除，摘要保留。</p>';echo '</div>';
        }echo '</section>';
    }
    private static function warnings_html(array $job){
        if(empty($job['warnings'])||!is_array($job['warnings']))return;
        $labels=['post_cache'=>'部分内容缓存清理未完成','post_meta_cache'=>'部分字段缓存清理未完成','term_cache'=>'部分分类缓存清理未完成','term_count'=>'部分分类计数未完成','theme_cache'=>'菜单位置缓存清理未完成','option_cache'=>'选项缓存清理未完成','page_cache'=>'页面缓存或外部缓存通知未完成','restore_hook'=>'扩展恢复通知未完成','audit_write'=>'通知结果未能写入操作摘要','commit_response'=>'提交响应曾异常，已通过事务结束后的记录确认提交','current_state_changed'=>'当前内容已不同于恢复目标，可能存在后续编辑；本次核对保留当前内容','checkpoint_incomplete'=>'恢复前检查点不完整或已损坏，不能用作恢复备份；当前完整内容与恢复前状态一致，已确认未提交，可明确移除残留检查点'];
        echo '<ul role="status">';foreach(array_unique($job['warnings']) as $code)if(is_string($code)&&isset($labels[$code]))echo '<li>'.esc_html($labels[$code]).'</li>';echo '</ul>';
    }
    public static function result_html($r,$recheck=false){
        if(is_wp_error($r)){self::error_html($r);return;}
        $title=$r['committed']?'内容与关系已提交':'已确认未提交内容恢复';
        echo '<section class="ss-card vela-release-card"><h2>'.esc_html($title).'</h2><p>操作 '.esc_html($r['job']['id']).'。'.($recheck?'本次只核对提交证据与当前状态，没有重新恢复内容。':'请核对前台及缓存；需要撤销时下载恢复前检查点，再走差异确认恢复。').'</p>';
        self::warnings_html($r['job']);echo '</section>';
    }
    private function page($title,callable $body,$status=200){
        status_header($status);header('Content-Type: text/html; charset=utf-8');echo '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.esc_html($title).'</title>';Vela_Admin_UI::styles();echo '<link rel="stylesheet" href="'.esc_url(VELA_URL.'assets/site-releases.css?ver='.VELA_VERSION).'"></head><body class="vela-backup-report">';Vela_Admin_UI::open();Vela_Admin_UI::page_header($title,'同站内容、分类与菜单的受控恢复。');Vela_Admin_UI::content_open('vela-release-shell');$body();echo '<p><a class="ss-button" href="'.esc_url(add_query_arg(['page'=>Vela_Site_Releases::SLUG,'tab'=>'content-backup'],admin_url('admin.php'))).'">返回内容备份</a></p>';Vela_Admin_UI::content_close();Vela_Admin_UI::close();echo '</body></html>';exit;
    }
    private static function error_html($error){echo '<p role="alert">'.esc_html($error->get_error_message()).'</p><p>请核对当前内容与操作记录；不要直接重复提交。</p>';}
    public static function report($r){
        if(is_wp_error($r)){self::error_html($r);return;}$p=$r['archive']['payload'];echo '<section class="ss-card vela-release-card"><h2>完整内容包检查</h2><p>格式与完整性通过；'.count($p['content']['posts']).'项正文、'.count($p['extra']).'项菜单/导航/区块、'.count($p['taxonomies']).'项分类、'.count($p['relations']).'条关系、'.count($p['media']).'项附件身份清单。</p><p>文件校验值 <code class="vela-backup-hash">'.esc_html($r['archive']['checksum']).'</code></p>';
        if($r['blockers']){echo '<div role="alert"><h3>恢复阻碍</h3><ul>';foreach($r['blockers'] as $b)echo '<li>'.esc_html($b).'</li>';echo '</ul></div>';}else echo '<p>已检查范围内未发现恢复阻碍。</p>';
        echo '<p>变化分组：'.esc_html(implode('、',$r['changes'])?:'无变化').'。附件清单只验证本机现有文件；外链、第三方动态内容不由本功能恢复。此报告没有写入或恢复。</p></section>';
    }
    public static function review_html($r){
        if(is_wp_error($r)){self::error_html($r);return;}self::report($r);
        echo '<section class="ss-card vela-release-card"><h2>恢复差异</h2><p>按内容ID和字段列出实际变化；点击每项可核对当前值与恢复后值。每组最多显示8项，所有变化组均保留数量摘要。长值优先显示差异附近文本，省略处有标记；字段值中的引号、空字符串和重复记录按原值显示。差异展示总量最多64 KiB，请结合可信原文件核对未展示内容。确认票据15分钟有效，绑定账号、站点、文件与完整状态。</p>';
        echo Vela_Content_Diff::render($r['capture']['archive']['payload'],$r['archive']['payload'],$r['changes']);
        echo '</section><section class="ss-card vela-release-card"><h2>重新选择原文件并确认</h2><p>恢复前会再次核对文件与当前状态；确认后先建立恢复前备份，再提交内容。</p>';self::form('commit',true);self::file('commit','再次选择同一内容包以确认恢复','请选择刚才核对使用的原始文件，不要编辑或重新保存 JSON。');echo '<input type="hidden" name="restore_ticket" value="'.esc_attr($r['ticket']).'"><p><label><input type="checkbox" name="restore_ack" value="1" required> 我信任文件来源，已核对差异并暂停编辑，确认恢复正文、字段、分类关系、菜单与导航；系统先保存恢复前备份。媒体文件、账号、代码和凭据保持。</label></p><button class="ss-button ss-button-primary" type="submit">确认恢复内容与关系</button></form></section>';
    }
    public function export_action(){$this->guard('export');$r=Vela_Content_Bundle::capture();if(is_wp_error($r))wp_die(esc_html($r->get_error_message()),'',['response'=>409]);$this->download($r['json'],'vela-content-bundle-'.gmdate('Ymd\THis\Z').'.json');}
    private function inspect_upload($review){$json=$this->upload();if(is_wp_error($json))return $json;try{return $review?Vela_Content_Restore::review($json):Vela_Content_Restore::inspect($json);}catch(Throwable $e){return new WP_Error('bundle_check',$e->getMessage());}}
    public function check_action(){$this->guard('check');$r=$this->inspect_upload(false);$this->page('完整内容包预检查',function()use($r){self::report($r);},is_wp_error($r)?400:200);}
    public function review_action(){$this->guard('review');$r=$this->inspect_upload(true);$this->page('内容恢复差异',function()use($r){self::review_html($r);},is_wp_error($r)?409:200);}
    public function commit_action(){$this->guard('commit');$json=$this->upload();$ticket=is_string($_POST['restore_ticket']??null)?wp_unslash($_POST['restore_ticket']):'';$r=is_wp_error($json)?$json:Vela_Content_Restore::commit($json,$ticket,($_POST['restore_ack']??'')==='1');$this->page('内容恢复结果',function()use($r){self::result_html($r);self::jobs();},is_wp_error($r)?409:200);}
    public function recheck_action(){$this->guard('recheck');$r=Vela_Content_Restore::recheck($this->job_id());$this->page('内容恢复结果核对',function()use($r){self::result_html($r,true);self::jobs();},is_wp_error($r)?409:200);}
    private function job_id(){return is_string($_POST['restore_job']??null)?wp_unslash($_POST['restore_job']):'';}
    private function download($json,$filename){if(headers_sent())wp_die('下载响应已经开始，已停止。','',['response'=>500]);header('Content-Type: application/json; charset=utf-8');header('Content-Disposition: attachment; filename="'.$filename.'"');header('Content-Length: '.strlen($json));echo $json;exit;}
    public function download_action(){$this->guard('download');$id=$this->job_id();$r=Vela_Content_Restore::checkpoint($id);if(is_wp_error($r))wp_die(esc_html($r->get_error_message()),'',['response'=>409]);$this->download($r['json'],'vela-content-before-'.$id.'.json');}
    public function remove_action(){$this->guard('remove');$r=Vela_Content_Restore::remove($this->job_id(),($_POST['remove_ack']??'')==='1');$this->page('内容检查点移除',function()use($r){if(is_wp_error($r))self::error_html($r);else echo '<p role="status">检查点已移除，操作摘要保留。</p>';self::jobs();},is_wp_error($r)?409:200);}
}
