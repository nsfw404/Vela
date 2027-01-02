<?php
if (!defined('ABSPATH')) exit;

/** Resumable public crawl; bounded batches and compare-and-swap persistence. */
final class Vela_SEO_Crawler {
    const OPTION='vela_seo_crawl'; const LOCK='vela_seo_crawl_lock'; const JOB='vela_seo_crawl_batch';
    public function __construct() {
        add_action(self::JOB,[$this,'tick']);
        foreach(['start','control','export'] as $action)add_action('admin_post_vela_seo_crawl_'.$action,[$this,$action]);
    }
    public static function state() { return get_option(self::OPTION,[]); }
    public static function page_url($url) {
        if(!is_string($url)||strlen($url)>2048||!Vela_SEO_Audit::safe_url($url))return '';
        $path=wp_parse_url($url,PHP_URL_PATH)?:'/';
        if(preg_match('~\.(?:xml|txt|css|js|json|jpe?g|png|gif|webp|avif|svg|ico|woff2?|ttf|otf|mp[34]|webm|mov|docx?|xlsx?|pptx?|rar|gz|tar|csv)$~i',$path)||preg_match('~/(?:feed|trackback|embed)(?:/|$)~i',$path))return '';
        return Vela_SEO_Audit::normalize_url($url);
    }
    public static function enqueue(&$s,$url,$kind='page') {
        $url=$kind==='map'?(is_string($url)&&strlen($url)<=2048&&Vela_SEO_Audit::safe_url($url)?Vela_SEO_Audit::normalize_url($url):''):self::page_url($url);
        if(!$url||isset($s['seen'][$url]))return;
        if(count($s['seen'])>=$s['limit']){$s['capped']=true;return;}
        $s['seen'][$url]=true;$s['pending'][$url]=$kind;
    }
    private static function cas($old,$new,$option=self::OPTION) {
        global $wpdb;
        $ok=$wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value=%s WHERE option_name=%s AND option_value=%s",maybe_serialize($new),$option,maybe_serialize($old)))===1;
        if($ok)wp_cache_delete($option,'options');return $ok;
    }
    private function guard($action) {if(!current_user_can('manage_options'))wp_die('权限不足');check_admin_referer('vela_seo_crawl_'.$action);}
    private function finish($args=[]) {wp_safe_redirect(add_query_arg(array_merge(['page'=>'vela-seo','tab'=>'crawl'],$args),admin_url('admin.php')));exit;}
    public function start() {
        $this->guard('start');$old=self::state();if(($old['status']??'')==='running')$this->finish(['crawl_error'=>'已有爬取正在进行，请先暂停或取消。']);
        $input=$_POST['crawl_limit']??1000;if(!is_scalar($input)||!ctype_digit((string)$input)||(int)$input<10||(int)$input>10000)$this->finish(['crawl_error'=>'网址上限须为 10–10000。']);
        $s=['id'=>wp_generate_uuid4(),'status'=>'running','time'=>current_time('mysql'),'updated'=>current_time('mysql'),'limit'=>(int)$input,'owner'=>get_current_user_id(),'seen'=>[],'pending'=>[],'results'=>[],'maps'=>[],'capped'=>false,'seed_complete'=>false,'seed_offset'=>0];
        self::enqueue($s,home_url('/'));$settings=(array)get_option('vela_seo_settings',[]);$map=Vela_SEO_Audit::resolve_url($settings['sitemap_path']??'wp-sitemap.xml',home_url('/'));
        if($map&&preg_match('/\.xml$/i',wp_parse_url($map,PHP_URL_PATH)?:''))self::enqueue($s,$map,'map');
        if(!($old?self::cas($old,$s):add_option(self::OPTION,$s,'',false)))$this->finish(['crawl_error'=>'任务保存失败，请刷新后重试。']);
        self::schedule();$this->finish(['crawl_started'=>1]);
    }
    private static function schedule() {if(!Vela_Queue::next_scheduled(self::JOB))Vela_Queue::schedule(self::JOB,[],5);}
    private static function lock() {
        $value=['token'=>wp_generate_uuid4(),'expires'=>time()+120];if(add_option(self::LOCK,$value,'',false))return $value;
        $old=get_option(self::LOCK);return is_array($old)&&($old['expires']??PHP_INT_MAX)<time()&&self::cas($old,$value,self::LOCK)?$value:false;
    }
    private static function unlock($value) {
        global $wpdb;$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name=%s AND option_value=%s",self::LOCK,maybe_serialize($value)));wp_cache_delete(self::LOCK,'options');
    }
    /** Count URL/map requests that could not be fully checked, not SEO recommendations. */
    public static function failure_count($s) {
        $failed=0;
        foreach((array)($s['maps']??[]) as $map) if(is_array($map)&&empty($map['ok']))$failed++;
        $codes=['unchecked','http_incomplete','http_status','html_incomplete','not_html'];
        foreach((array)($s['results']??[]) as $result) {
            foreach((array)($result['findings']??[]) as $finding) if(in_array($finding['code']??'',$codes,true)) {$failed++;break;}
        }
        return $failed;
    }
    public function tick() {
        $lock=self::lock();if(!$lock){self::schedule();return;}
        try {
            wp_cache_delete(self::OPTION,'options');$old=self::state();$s=$old;if(($s['status']??'')!=='running')return;
            $original=get_current_user_id();wp_set_current_user($s['owner']);$can=current_user_can('manage_options');wp_set_current_user($original);
            if(!$can){$s['status']='paused';self::cas($old,$s);return;}
            if(!$s['seed_complete']) {
                $types=array_diff(array_keys(get_post_types(['public'=>true],'names')),['attachment']);
                $query=new WP_Query(['post_type'=>$types,'post_status'=>'publish','has_password'=>false,'posts_per_page'=>100,'offset'=>$s['seed_offset'],'orderby'=>'ID','order'=>'ASC','fields'=>'ids','no_found_rows'=>true]);
                foreach($query->posts as $id)self::enqueue($s,get_permalink($id));$s['seed_offset']+=count($query->posts);$s['seed_complete']=count($query->posts)<100||$s['capped'];
            }
            $begin=microtime(true);$count=0;
            foreach($s['pending'] as $url=>$kind) {
                if($count>=3||microtime(true)-$begin>15)break;$count++;unset($s['pending'][$url]);$audit=new Vela_SEO_Audit();
                if($kind==='map') {
                    $trace=$audit->trace_url($url);$map=isset($trace['response'])&&($trace['status']??0)===200?Vela_SEO_Audit::xml_map(wp_remote_retrieve_body($trace['response'])):new WP_Error('map','站点地图未成功读取。');
                    if(is_wp_error($map))$s['maps'][$url]=['ok'=>false,'message'=>$map->get_error_message()];
                    else {
                        $excluded=0;
                        foreach($map['locs'] as $loc) {
                            if($map['kind']==='sitemapindex') {
                                if(!is_string($loc)||!Vela_SEO_Audit::safe_url($loc)||!preg_match('/\.xml$/i',wp_parse_url($loc,PHP_URL_PATH)?:'')){$excluded++;continue;}
                                self::enqueue($s,$loc,'map');
                            } else {
                                if(!self::page_url($loc)){$excluded++;continue;}
                                self::enqueue($s,$loc,'page');
                            }
                        }
                        $s['maps'][$url]=['ok'=>true,'kind'=>$map['kind'],'urls'=>count($map['locs']),'excluded'=>$excluded];
                    }
                } else {
                    $id=function_exists('url_to_postid')?url_to_postid($url):0;$post=$id?get_post($id):null;if($post&&($post->post_status!=='publish'||!empty($post->post_password)))continue;
                    $user=get_current_user_id();wp_set_current_user($s['owner']);try{$report=$audit->audit_url($url,$id,false,false);}finally{wp_set_current_user($user);}
                    if(is_wp_error($report)){$s['results'][$url]=['metrics'=>[],'findings'=>[['severity'=>'warning','code'=>'unchecked','message'=>$report->get_error_message()]],'chain'=>[]];continue;}
                    foreach($report['discovered_links']??[] as $href){$resolved=Vela_SEO_Audit::resolve_url($href,$url);if($resolved)self::enqueue($s,$resolved);}
                    unset($report['discovered_links'],$report['links']);$report['findings']=array_slice($report['findings'],0,40);$s['results'][$url]=$report;
                }
            }
            $s['updated']=current_time('mysql');if(!$s['pending']&&$s['seed_complete'])$s['status']=$s['capped']?'limited':(self::failure_count($s)>0?'completed_with_errors':'completed');
            if(self::cas($old,$s)) {
                if($s['status']==='running')self::schedule();
            } else {
                // The consumed WP-Cron tick may not be the last chance to retry a transient CAS / DB failure.
                wp_cache_delete(self::OPTION,'options');$current=self::state();
                if(($current['status']??'')==='running')self::schedule();
            }
        } finally {self::unlock($lock);}
    }
    public function control() {
        $this->guard('control');$old=self::state();$s=$old;$action=sanitize_key($_POST['crawl_control']??'');
        if($action==='continue') {
            if(($s['status']??'')==='paused'){$s['status']='running';if(!self::cas($old,$s))$this->finish(['crawl_error'=>'任务已变化，请刷新。']);}
            if(($s['status']??'')==='running'){$this->tick();$this->finish();}
        }
        if($action==='pause'&&($s['status']??'')==='running')$s['status']='paused';
        elseif($action==='cancel'&&in_array($s['status']??'',['running','paused'],true))$s['status']='cancelled';else $this->finish(['crawl_error'=>'任务状态已变化，请刷新。']);
        if(!self::cas($old,$s))$this->finish(['crawl_error'=>'任务已变化，请刷新。']);Vela_Queue::clear(self::JOB);$this->finish();
    }
    public static function duplicates($s) {
        $groups=[];foreach($s['results']??[] as $url=>$row)foreach(['title','description'] as $key){$value=trim($row['metrics'][$key]??'');if($value!=='')$groups[$key][$value][]=$url;}
        foreach($groups as $key=>$values)$groups[$key]=array_filter($values,function($urls){return count($urls)>1;});return $groups;
    }
    public function export() {
        $this->guard('export');$s=self::state();header('Content-Type: text/csv; charset=utf-8');header('Content-Disposition: attachment; filename="vela-seo-crawl.csv"');header('Cache-Control: private, no-store');
        $out=fopen('php://output','w');fwrite($out,"\xEF\xBB\xBF");fputcsv($out,['URL','HTTP','Title','Description','Canonical','noindex','Findings']);
        foreach($s['results']??[] as $url=>$row){$chain=$row['chain']??[];$last=$chain?end($chain):[];$m=$row['metrics']??[];$cells=[$url,$last['status']??'',$m['title']??'',$m['description']??'',$m['canonical']??'',!empty($m['noindex'])?'yes':'no',implode(' | ',array_column($row['findings']??[],'message'))];foreach($cells as &$cell)if(preg_match('/^[=+\-@\t\r]/',(string)$cell))$cell="'".$cell;unset($cell);fputcsv($out,$cells);}fclose($out);exit;
    }
    private static function form($action,$label,$value='') {
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="display:inline-block;margin:8px"><input type="hidden" name="action" value="vela_seo_crawl_'.$action.'"><input type="hidden" name="crawl_control" value="'.esc_attr($value).'">';wp_nonce_field('vela_seo_crawl_'.$action);echo '<button class="ss-button" type="submit">'.esc_html($label).'</button></form>';
    }
    public static function render() {
        $s=self::state();$labels=['running'=>'正在爬取','paused'=>'已暂停','cancelled'=>'已取消','completed'=>'发现的网址已全部处理且检查完成','completed_with_errors'=>'队列已处理完成，但部分网址或站点地图检查失败','limited'=>'达到网址上限，覆盖不完整'];
        echo '<div class="ss-card"><div class="ss-card-header"><h2>全站 SEO 爬取</h2><p>从首页、全部已发布无密码内容和站点地图发现网址，再沿本站公开链接爬取。后台每批最多 3 个网址；支持暂停继续，保留最近一次结果。</p></div><div class="ss-card-body">';
        if(isset($_GET['crawl_error']))echo '<p role="alert">'.esc_html(sanitize_text_field(wp_unslash($_GET['crawl_error']))).'</p>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="vela_seo_crawl_start">';wp_nonce_field('vela_seo_crawl_start');echo '<p><label for="vela-crawl-limit">本次网址上限（10–10000，包含站点地图）</label><br><input id="vela-crawl-limit" type="number" min="10" max="10000" name="crawl_limit" value="1000"></p><button class="ss-button ss-button-primary" type="submit">开始新的全站爬取</button></form>';
        if($s){
            echo '<h3>'.esc_html($labels[$s['status']]??$s['status']).'</h3><p>已发现 '.count($s['seen']).' 个，已处理页面 '.count($s['results']).' 个，待处理 '.count($s['pending']).' 个，失败项目 '.self::failure_count($s).' 个。最近更新：'.esc_html($s['updated']).'。队列：'.esc_html(Vela_Queue::engine()).'。</p>';
            if(in_array($s['status'],['running','paused'],true)){self::form('control','继续处理一批','continue');if($s['status']==='running')self::form('control','暂停爬取','pause');self::form('control','取消爬取','cancel');}self::form('export','导出爬取 CSV');
            $page=max(1,absint($_GET['crawl_page']??1));$total=count($s['results']);
            foreach(array_slice($s['results'],($page-1)*30,30,true) as $url=>$row){echo '<details style="margin:12px 0"><summary style="overflow-wrap:anywhere">'.esc_html($url).' · '.count(array_filter($row['findings'],function($f){return $f['severity']!=='info';})).' 项提示</summary><ul>';foreach($row['findings'] as $f)echo '<li>'.esc_html($f['message']).'</li>';echo '</ul></details>';}
            foreach(['上一页'=>$page-1,'下一页'=>$page+1] as $label=>$target)if($target>0&&($target-1)*30<$total)echo '<a class="ss-button" href="'.esc_url(add_query_arg(['page'=>'vela-seo','tab'=>'crawl','crawl_page'=>$target],admin_url('admin.php'))).'">'.$label.'</a> ';
            echo '<h3>跨页面重复摘要</h3>';foreach(self::duplicates($s) as $key=>$groups)foreach($groups as $value=>$urls)echo '<details><summary>'.esc_html(($key==='title'?'标题':'描述').' · '.count($urls).' 页 · '.$value).'</summary><p style="overflow-wrap:anywhere">'.esc_html(implode(' | ',$urls)).'</p></details>';
            foreach($s['maps'] as $url=>$map){$status=$map['message']??('已读取 '.$map['urls'].' 个条目'.(!empty($map['excluded'])?'；范围外 / 不可用条目 '.(int)$map['excluded'].' 个':''));echo '<p style="overflow-wrap:anywhere">'.esc_html($url).' · '.esc_html($status).'</p>';}
        }
        echo '<p>完成表示本次发现的网址已处理。无法发现的孤立外部页面、登录页面、站外路径和脚本运行后才出现的链接不在范围内；失败响应和上限会明确记录。测试站 noindex 保持。WP-Cron 依赖访问触发，亦可手动逐批继续。</p></div></div>';
    }
}
