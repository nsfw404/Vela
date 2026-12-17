<?php
if (!defined('ABSPATH')) exit;

/** Search Analytics reports from GSC; blank/not configured is distinct from zero. */
final class Vela_SEO_Performance {
    const OPTION='vela_seo_performance'; const JOB='vela_seo_performance_batch'; const LOCK='vela_seo_performance_lock';
    public function __construct() {
        foreach(['refresh','diagnose','export','continue_report'] as $action)add_action('admin_post_vela_seo_performance_'.$action,[$this,$action]);
        add_action(self::JOB,[$this,'tick']);
    }
    public static function dates($start,$end) {
        foreach([$start,$end] as $date) {if(!is_string($date)||!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/',$date,$m)||!checkdate((int)$m[2],(int)$m[3],(int)$m[1]))return new WP_Error('dates','请填写有效的起止日期。');}
        $days=(strtotime($end)-strtotime($start))/86400;
        if($days<0||$days>92||$end>current_datetime()->format('Y-m-d')||$start<current_datetime()->modify('-16 months')->format('Y-m-d'))return new WP_Error('dates','日期范围最多 93 天，且在最近 16 个月内，不含未来日期。');
        return [$start,$end];
    }
    public static function rows($response,$dimension='') {
        if(!is_array($response)||!is_array($response['rows']??[]))return new WP_Error('rows','Google 搜索表现响应格式不正确。');
        $rows=[];
        foreach($response['rows']??[] as $row) {
            if(!is_array($row))return new WP_Error('rows','搜索表现行格式不正确。');
            foreach(['clicks','impressions','ctr','position'] as $key)if(!isset($row[$key])||!is_numeric($row[$key])||!is_finite((float)$row[$key])||(float)$row[$key]<0)return new WP_Error('rows','搜索表现包含无效指标。');
            if((float)$row['ctr']>1)return new WP_Error('rows','搜索表现点击率无效。');
            $label=$dimension!==''?($row['keys'][0]??null):'合计';if(!is_string($label)||strlen($label)>4096)return new WP_Error('rows','搜索表现维度格式不正确。');
            $rows[]=['label'=>$label,'clicks'=>(float)$row['clicks'],'impressions'=>(float)$row['impressions'],'ctr'=>(float)$row['ctr'],'position'=>(float)$row['position']];
        }
        return $rows;
    }
    private function guard($action) {if(!current_user_can('manage_options'))wp_die('权限不足');check_admin_referer('vela_seo_performance_'.$action);}
    private function finish($args=[]) {wp_safe_redirect(add_query_arg(array_merge(['page'=>'vela-seo','tab'=>'performance'],$args),admin_url('admin.php')));exit;}
    private static function schedule() {if(!Vela_Queue::next_scheduled(self::JOB))Vela_Queue::schedule(self::JOB,[],5);}
    private static function cas($old,$new,$option=self::OPTION) {
        global $wpdb;$ok=$wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value=%s WHERE option_name=%s AND option_value=%s",maybe_serialize($new),$option,maybe_serialize($old)))===1;if($ok)wp_cache_delete($option,'options');return $ok;
    }
    public function refresh() {
        $this->guard('refresh');$dates=self::dates(wp_unslash($_POST['start_date']??''),wp_unslash($_POST['end_date']??''));
        if(is_wp_error($dates))$this->finish(['performance_error'=>$dates->get_error_message()]);
        if(!Vela_SEO_GSC::enabled())$this->finish(['performance_error'=>'请先在 SEO 设置中配置 GSC 资源和服务账号。']);
        $old=get_option(self::OPTION,[]);if(($old['status']??'')==='running')$this->finish(['performance_error'=>'已有报表正在读取，请继续该报表。']);
        $state=['id'=>wp_generate_uuid4(),'site'=>Vela_SEO_GSC::settings()['gsc_site_url'],'start'=>$dates[0],'end'=>$dates[1],'status'=>'running','pending'=>['total','date','page','query'],'data'=>[],'errors'=>[],'time'=>current_time('mysql')];
        if(!($old?self::cas($old,$state):add_option(self::OPTION,$state,'',false)))$this->finish(['performance_error'=>'报表保存失败。']);self::schedule();$this->finish();
    }
    public function tick() {
        $lock=['token'=>wp_generate_uuid4(),'expires'=>time()+120];
        if(!add_option(self::LOCK,$lock,'',false)){$old_lock=get_option(self::LOCK);if(!is_array($old_lock)||($old_lock['expires']??PHP_INT_MAX)>=time()||!self::cas($old_lock,$lock,self::LOCK)){self::schedule();return;}}
        try {$this->batch();}finally{global $wpdb;$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name=%s AND option_value=%s",self::LOCK,maybe_serialize($lock)));wp_cache_delete(self::LOCK,'options');}
    }
    private function batch() {
        wp_cache_delete(self::OPTION,'options');$old=get_option(self::OPTION,[]);if(($old['status']??'')!=='running'||empty($old['pending']))return;
        $s=$old;
        if($s['site']!==Vela_SEO_GSC::settings()['gsc_site_url']){$s['status']='error';$s['errors'][]='GSC 资源已改变，请重新读取报表。';self::cas($old,$s);return;}
        $kind=array_shift($s['pending']);$response=Vela_SEO_GSC::analytics($s['start'],$s['end'],$kind==='total'?[]:[$kind]);
        $rows=is_wp_error($response)?$response:self::rows($response,$kind==='total'?'':$kind);
        if(is_wp_error($rows)){$s['errors'][$kind]=$rows->get_error_message();$s['status']='error';}
        else {$s['data'][$kind]=$rows;if(!$s['pending'])$s['status']='completed';}
        $s['time']=current_time('mysql');if(self::cas($old,$s)&&$s['status']==='running')self::schedule();
    }
    public function continue_report() {$this->guard('continue_report');$this->tick();$this->finish();}
    public function diagnose() {
        $this->guard('diagnose');$provider=sanitize_key($_POST['provider']??'');
        $result=$provider==='gsc'?Vela_SEO_GSC::connection_test():($provider==='indexnow'?Vela_SEO_IndexNow::diagnose():new WP_Error('provider','不支持的服务。'));
        $message=is_wp_error($result)?$result->get_error_message():($provider==='gsc'?'GSC 已连接；资源权限：'.$result['permission']:'IndexNow Key 已通过本站匿名读取检查；此操作没有向搜索引擎提交 URL。');
        set_transient('vela_seo_service_test_'.get_current_user_id(),['time'=>current_time('mysql'),'message'=>$message,'ok'=>!is_wp_error($result)],DAY_IN_SECONDS);$this->finish();
    }
    public function export() {
        $this->guard('export');$s=get_option(self::OPTION,[]);header('Content-Type: text/csv; charset=utf-8');header('Content-Disposition: attachment; filename="vela-search-performance.csv"');header('Cache-Control: private, no-store');
        $out=fopen('php://output','w');fwrite($out,"\xEF\xBB\xBF");fputcsv($out,['Resource','Start','End','Dimension','Value','Clicks','Impressions','CTR','Position']);
        foreach($s['data']??[] as $kind=>$rows)foreach($rows as $row){$cells=[$s['site'],$s['start'],$s['end'],$kind,$row['label'],$row['clicks'],$row['impressions'],$row['ctr'],$row['position']];foreach($cells as &$cell)if(preg_match('/^[=+\-@\t\r]/',(string)$cell))$cell="'".$cell;unset($cell);fputcsv($out,$cells);}fclose($out);exit;
    }
    private static function table($title,$rows) {
        echo '<h3>'.esc_html($title).'</h3><div style="overflow-x:auto"><table class="widefat striped"><thead><tr><th>项目</th><th>点击</th><th>展示</th><th>CTR</th><th>平均排名</th></tr></thead><tbody>';
        foreach($rows as $row)echo '<tr><td style="overflow-wrap:anywhere;max-width:450px">'.esc_html($row['label']).'</td><td>'.esc_html($row['clicks']).'</td><td>'.esc_html($row['impressions']).'</td><td>'.esc_html(round($row['ctr']*100,2)).'%</td><td>'.esc_html(round($row['position'],2)).'</td></tr>';
        if(!$rows)echo '<tr><td colspan="5">Google 在此日期与维度下没有返回数据。</td></tr>';echo '</tbody></table></div>';
    }
    public static function render() {
        $s=get_option(self::OPTION,[]);$end=current_datetime()->modify('-3 days');$start=(clone $end)->modify('-27 days');
        echo '<div class="ss-card"><div class="ss-card-header"><h2>搜索表现与服务诊断</h2><p>读取 Google Search Console 的实际点击、展示、点击率与平均排名，按日期、页面和搜索词查看。每批读取一个维度，保留最近一份报表。</p></div><div class="ss-card-body">';
        if(isset($_GET['performance_error']))echo '<p role="alert">'.esc_html(sanitize_text_field(wp_unslash($_GET['performance_error']))).'</p>';
        $report=get_transient('vela_seo_service_test_'.get_current_user_id());if(is_array($report))echo '<p role="status">'.esc_html($report['time'].' · '.$report['message']).'</p>';
        foreach(['gsc'=>'测试 GSC 连接','indexnow'=>'检查 IndexNow 验证文件'] as $provider=>$label){echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="display:inline-block;margin:8px"><input type="hidden" name="action" value="vela_seo_performance_diagnose"><input type="hidden" name="provider" value="'.$provider.'">';wp_nonce_field('vela_seo_performance_diagnose');echo '<button class="ss-button">'.$label.'</button></form>';}
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="vela_seo_performance_refresh">';wp_nonce_field('vela_seo_performance_refresh');echo '<p><label>开始日期 <input type="date" name="start_date" value="'.$start->format('Y-m-d').'"></label> <label>结束日期 <input type="date" name="end_date" value="'.$end->format('Y-m-d').'"></label></p><button class="ss-button ss-button-primary">读取搜索表现</button></form>';
        if(!Vela_SEO_GSC::enabled())echo '<p>GSC 尚未配置，当前没有搜索表现数据；请先完成服务账号与资源设置。</p>';
        if($s){echo '<p>资源：'.esc_html($s['site']).' · '.esc_html($s['start'].' → '.$s['end']).' · '.esc_html(['running'=>'读取中','completed'=>'已完成','error'=>'未完成'][$s['status']]??$s['status']).' · '.esc_html($s['time']).'</p>';foreach($s['errors'] as $error)echo '<p role="alert">'.esc_html($error).'</p>';
            foreach(['total'=>'资源合计','date'=>'每日趋势','page'=>'页面','query'=>'搜索词'] as $kind=>$title)if(isset($s['data'][$kind]))self::table($title,array_slice($s['data'][$kind],0,50));
            foreach(['continue_report'=>'继续读取一批','export'=>'导出搜索表现 CSV'] as $action=>$label){if($action==='continue_report'&&$s['status']!=='running')continue;echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="display:inline-block;margin:8px"><input type="hidden" name="action" value="vela_seo_performance_'.$action.'">';wp_nonce_field('vela_seo_performance_'.$action);echo '<button class="ss-button">'.$label.'</button></form>';}
        }
        echo '<p>Web 搜索、最终数据；默认结束日期为三天前。每个维度最多读取 Google 返回的 1000 行，页面展示前 50 行，CSV 导出全部已读取行。资源合计直接向 Google 查询，不从搜索词行求和；匿名搜索词与 Google 行数限制会使明细不等于合计。测试站禁止索引时通常没有搜索数据，不能据此推测真实站点排名。</p></div></div>';
    }
}
