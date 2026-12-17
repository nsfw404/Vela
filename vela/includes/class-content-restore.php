<?php
if (!defined('ABSPATH')) exit;

/** InnoDB same-site restore with a private before-image, signed review and fenced writes. */
final class Vela_Content_Restore {
    const PREFIX='vela_content_restore_'; const CHUNK=262144; const MAX_JOBS=200; const MAX_CHECKPOINTS=10;
    private static $lock=''; private static $connection=0; private static $uncertain=false;
    public static function error($message){return new WP_Error('content_restore',$message);}
    public static function locked(callable $operation){
        global $wpdb;if(self::$uncertain)return self::error('本请求的数据库事务状态未确认。请刷新页面后核对提交结果，勿重复恢复。');
        if(self::$lock!=='')return self::error('内容恢复不允许嵌套操作。');
        $name='vela_data_'.substr(hash('sha256',$wpdb->options),0,48);
        try{
            if((string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$name))!=='1'||$wpdb->last_error!=='')return self::error('另一窗口正在处理内容恢复，请稍后重试；数据库须支持GET_LOCK。');
            self::$lock=$name;self::$connection=(int)$wpdb->get_var('SELECT CONNECTION_ID()');
            if(self::$connection<1||!self::held())throw new RuntimeException('无法确认恢复数据库连接锁。');
            return $operation();
        }catch(Throwable $e){return self::error($e->getMessage());}
        finally{
            // An unresolved transaction keeps its lock until the request connection closes.
            if(self::$lock!==''&&!self::$uncertain){try{$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$name));}catch(Throwable $ignored){}}
            self::$lock='';self::$connection=0;
        }
    }
    private static function fence(){global $wpdb;return $wpdb->prepare('IS_USED_LOCK(%s) = CONNECTION_ID() AND CONNECTION_ID() = %d',self::$lock,self::$connection);}
    private static function held(){global $wpdb;return self::$lock!==''&&self::$connection>0&&(string)$wpdb->get_var('SELECT '.self::fence())==='1'&&$wpdb->last_error==='';}
    private static function query($sql){global $wpdb;if(!self::held())throw new RuntimeException('恢复数据库连接锁丢失。');$result=$wpdb->query($sql);if($result===false||$wpdb->last_error!=='')throw new RuntimeException('恢复数据库写入失败。');if(!self::held())throw new RuntimeException('恢复数据库连接在查询期间发生变化。');return $result;}
    private static function independent(){
        global $wpdb;if((string)$wpdb->get_var('SELECT @@SESSION.autocommit')!=='1'||$wpdb->last_error!=='')throw new RuntimeException('内容恢复要求独立的自动提交数据库会话。');
        // MySQL/MariaDB refuse this statement inside an existing transaction; never START over it.
        self::query('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
    }
    public static function option($name){global $wpdb;$rows=Vela_Content_Bundle::rows($wpdb->prepare('SELECT option_value FROM '.$wpdb->options.' WHERE option_name=%s LIMIT 1',$name),1);return $rows?$rows[0]['option_value']:null;}
    private static function put($name,$data,$insert=false){
        global $wpdb;$value=Vela_Content_Bundle::json($data);if(!is_string($value))throw new RuntimeException('恢复记录编码失败。');
        $sql=$insert?$wpdb->prepare("INSERT INTO {$wpdb->options} (option_name,option_value,autoload) SELECT %s,%s,'no' WHERE ",$name,$value).self::fence():$wpdb->prepare('UPDATE '.$wpdb->options.' SET option_value=%s WHERE option_name=%s AND ',$value,$name).self::fence();
        if(self::query($sql)!==1&&self::option($name)!==$value)throw new RuntimeException('恢复记录无法可靠写入。');wp_cache_delete($name,'options');wp_cache_delete('notoptions','options');
    }
    public static function jobs(){
        if(!Vela_Content_Backup::allowed())return self::error('仅站点管理员可读取恢复记录。');
        if(self::$uncertain)return self::error('本请求的事务状态未确认，请刷新页面后核对提交结果；当前请求不读取可能尚未提交的记录。');
        try{global $wpdb;$rows=Vela_Content_Bundle::rows($wpdb->prepare('SELECT option_name,option_value FROM '.$wpdb->options.' WHERE option_name LIKE %s ORDER BY option_id LIMIT 201',self::PREFIX.'job_%'),200);$jobs=[];
            foreach($rows as $row){$j=json_decode($row['option_value'],true);if(!self::valid_job($j)||$row['option_name']!==self::PREFIX.'job_'.$j['id'])throw new RuntimeException('恢复操作记录损坏，请联系运维。');$jobs[]=$j;}return $jobs;
        }catch(Throwable $e){return self::error($e->getMessage());}
    }
    private static function valid_job($j){return is_array($j)&&preg_match('/^[a-f0-9]{32}$/D',$j['id']??'')&&is_string($j['created_at']??null)&&is_int($j['user']??null)&&is_int($j['bytes']??null)&&$j['bytes']>0&&$j['bytes']<=Vela_Content_Bundle::MAX_BYTES&&is_int($j['chunks']??null)&&$j['chunks']===(int)ceil($j['bytes']/self::CHUNK)&&is_bool($j['deleted']??null)&&in_array($j['status']??'', ['preparing','ready','committed_pending','committed','warning','failed','uncertain'],true)&&preg_match('/^[a-f0-9]{64}$/D',$j['file_hash']??'')&&preg_match('/^[a-f0-9]{64}$/D',$j['before']??'')&&preg_match('/^[a-f0-9]{64}$/D',$j['after']??'');}
    public static function capacity(array $jobs){
        if(count($jobs)>=self::MAX_JOBS)return self::error('已达到200条内容恢复操作摘要上限。移除检查点不会减少摘要数量；本版本不提供摘要清理，请联系运维另行处理后再恢复。');
        $retained=0;foreach($jobs as $job)if(!$job['deleted'])$retained++;
        if($retained>=self::MAX_CHECKPOINTS)return self::error('已达到10份内容恢复前检查点上限，请先下载另存并明确移除已结案检查点，再重新核对差异。操作摘要继续保留。');
        return true;
    }
    private static function checkpoint_save(array $capture,array $review,$confirmation){
        $jobs=self::jobs();if(is_wp_error($jobs))throw new RuntimeException($jobs->get_error_message());
        $capacity=self::capacity($jobs);if(is_wp_error($capacity))throw new RuntimeException($capacity->get_error_message());
        $json=$capture['json'];$id=str_replace('-','',wp_generate_uuid4());
        $job=['id'=>$id,'created_at'=>gmdate('Y-m-d H:i:s'),'user'=>get_current_user_id(),'bytes'=>strlen($json),'chunks'=>(int)ceil(strlen($json)/self::CHUNK),'deleted'=>false,'file_hash'=>hash('sha256',$json),'before'=>Vela_Content_Bundle::hash($capture['archive']['payload']),'after'=>Vela_Content_Bundle::hash($review['archive']['payload']),'status'=>'preparing','confirmation'=>$confirmation];
        self::put(self::PREFIX.'job_'.$id,$job,true);
        try{
            foreach(str_split($json,self::CHUNK) as $i=>$part)self::put(self::PREFIX.'part_'.$id.'_'.$i,base64_encode($part),true);
            $checked=self::checkpoint_read($id);if(is_wp_error($checked))throw new RuntimeException($checked->get_error_message());
            $job['status']='ready';self::put(self::PREFIX.'job_'.$id,$job);return $job;
        }catch(Throwable $e){$job['status']='failed';try{self::put(self::PREFIX.'job_'.$id,$job);}catch(Throwable $ignored){}throw $e;}
    }
    private static function checkpoint_read($id){
        if(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id))return self::error('检查点编号无效。');
        $job=json_decode(self::option(self::PREFIX.'job_'.$id)??'',true);if(!self::valid_job($job)||$job['id']!==$id||$job['deleted'])return self::error('恢复前备份缺失或已移除。');
        $json='';for($i=0;$i<$job['chunks'];$i++){
            if(!self::held())return self::error('读取检查点时数据库锁丢失。');$value=self::option(self::PREFIX.'part_'.$id.'_'.$i);$encoded=is_string($value)?json_decode($value,true):null;
            if(!is_string($encoded)||strlen($encoded)>self::CHUNK*2)return self::error('检查点分块损坏。');$part=base64_decode($encoded,true);if(!is_string($part)||strlen($part)>self::CHUNK)return self::error('检查点分块校验失败。');$json.=$part;
        }
        $a=Vela_Content_Bundle::decode($json);if(strlen($json)!==$job['bytes']||!hash_equals($job['file_hash'],hash('sha256',$json))||is_wp_error($a)||Vela_Content_Bundle::hash($a['payload'])!==$job['before'])return self::error('检查点完整性校验失败。');return ['json'=>$json,'job'=>$job];
    }
    public static function checkpoint($id){if(!Vela_Content_Backup::allowed())return self::error('仅站点管理员可下载检查点。');return self::locked(function()use($id){return self::checkpoint_read($id);});}
    public static function remove($id,$ack=false){
        if(!Vela_Content_Backup::allowed()||$ack!==true)return self::error('请先下载另存并明确确认移除检查点。');
        return self::locked(function()use($id){global $wpdb;if(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id))return self::error('检查点编号无效。');$job=json_decode(self::option(self::PREFIX.'job_'.$id)??'',true);if(!self::valid_job($job))return self::error('恢复记录损坏。');
            if(in_array($job['status'],['preparing','ready','committed_pending','uncertain'],true))return self::error('提交结果尚未核对，暂不能移除此检查点。');
            for($i=0;$i<$job['chunks'];$i++)self::query($wpdb->prepare('DELETE FROM '.$wpdb->options.' WHERE option_name=%s AND ',self::PREFIX.'part_'.$id.'_'.$i).self::fence());$job['deleted']=true;self::put(self::PREFIX.'job_'.$id,$job);return true;
        });
    }
    private static function seal(array $binding){$text=rtrim(strtr(base64_encode(Vela_Content_Bundle::json(['user'=>get_current_user_id(),'site'=>hash('sha256',home_url('/')),'time'=>time(),'nonce'=>wp_generate_uuid4(),'data'=>$binding])),'+/','-_'),'=');return $text.'.'.hash_hmac('sha256','vela-content|'.$text,wp_salt('auth'));}
    private static function open($ticket){
        if(!is_string($ticket)||strlen($ticket)>2048||!preg_match('/^([A-Za-z0-9_-]+)\.([a-f0-9]{64})$/D',$ticket,$m)||!hash_equals(hash_hmac('sha256','vela-content|'.$m[1],wp_salt('auth')),$m[2]))return false;
        $d=json_decode(base64_decode(strtr($m[1],'-_','+/'),true),true);return is_array($d)&&($d['user']??0)===get_current_user_id()&&get_current_user_id()>0&&($d['site']??'')===hash('sha256',home_url('/'))&&is_int($d['time']??null)&&$d['time']<=time()&&time()-$d['time']<900?($d['data']??false):false;
    }
    private static function indexed(array $rows,$key){$r=[];foreach($rows as $row)$r[$row[$key]]=$row;return $r;}
    private static function taxonomy_state(array $p,$name){
        $taxonomies=array_values(array_filter($p['taxonomies'],function($row)use($name){return $row['taxonomy']===$name;}));
        $terms=array_fill_keys(array_column($taxonomies,'term_id'),true);$ids=array_fill_keys(array_column($taxonomies,'term_taxonomy_id'),true);
        return ['taxonomies'=>$taxonomies,'terms'=>array_values(array_filter($p['terms'],function($row)use($terms){return isset($terms[$row['term_id']]);})),
            'relations'=>array_values(array_filter($p['relations'],function($row)use($ids){return isset($ids[$row['term_taxonomy_id']]);}))];
    }
    private static function changed_taxonomies(array $a,array $b){
        $changed=[];foreach(array_unique(array_merge(array_column($a['taxonomies'],'taxonomy'),array_column($b['taxonomies'],'taxonomy'))) as $name)
            if(self::taxonomy_state($a,$name)!==self::taxonomy_state($b,$name))$changed[]=$name;return $changed;
    }
    public static function inspect($json){
        if(!Vela_Content_Backup::allowed())return self::error('仅站点管理员可检查完整内容恢复。');
        $archive=Vela_Content_Bundle::decode($json);if(is_wp_error($archive))return $archive;
        $capture=Vela_Content_Bundle::capture();if(is_wp_error($capture))return $capture;$a=$archive['payload'];$b=$capture['archive']['payload'];$block=[];
        if($archive['source']!==hash('sha256',home_url('/'))) $block[]='来源站点不一致，不提供跨站ID映射。';
        if(version_compare($archive['vela_version'],VELA_VERSION,'>'))$block[]='文件来自更高版本。';
        if($a['content']['definitions']!==$b['content']['definitions'])$block[]='字段或栏目定义不同，不能覆盖定义。';
        if($a['environment']['options']!==$b['environment']['options'])$block[]='主题、URL结构或首页环境不同。';
        if($a['media']!==$b['media'])$block[]='附件身份、原始/派生文件校验或媒体集合不同。请先用独立媒体备份还原。';
        foreach([['content','id'],['extra','ID'],['terms','term_id'],['taxonomies','term_taxonomy_id']] as $spec){$left=$spec[0]==='content'?$a['content']['posts']:$a[$spec[0]];$right=$spec[0]==='content'?$b['content']['posts']:$b[$spec[0]];if(array_column($left,$spec[1])!==array_column($right,$spec[1]))$block[]=$spec[0].'资源集合变化，不自动创建或删除资源。';}
        $current=self::indexed($b['content']['posts'],'id');
        if(!current_user_can('edit_theme_options'))$block[]='缺少菜单与主题位置管理权限。';
        foreach(self::changed_taxonomies($a,$b) as $name){$object=get_taxonomy($name);if(!$object||!current_user_can($object->cap->manage_terms)){$block[]='分类 '.$name.' 存在变化，但功能已关闭、缺少管理权限或taxonomy未注册。';break;}}
        foreach($a['extra'] as $row){$object=get_post_type_object($row['post_type']);if(!$object||!current_user_can('edit_post',$row['ID'])||!current_user_can('read_post',$row['ID'])||!current_user_can($object->cap->publish_posts)){$block[]='缺少导航/区块读取、编辑或发布权限。';break;}}
        foreach($a['content']['posts'] as $post){$now=$current[$post['id']]??null;if(!$now||$now['type']!==$post['type']||$now['password_protected']!==$post['password_protected']){$block[]='内容类型或访问保护标记冲突。';break;}
            $object=get_post_type_object($post['type']);if(!$object||!current_user_can($object->cap->publish_posts)||!current_user_can('edit_post',$post['id'])||!current_user_can('read_post',$post['id'])){$block[]='当前账号缺少内容读取、编辑或发布权限。';break;}}
        foreach(['extra','taxonomies'] as $section){$key=$section==='extra'?'ID':'term_taxonomy_id';$rows=self::indexed($b[$section],$key);foreach($a[$section] as $row){$type=$section==='extra'?'post_type':'taxonomy';if(!isset($rows[$row[$key]])||$rows[$row[$key]][$type]!==$row[$type]){$block[]='导航或分类ID的类型发生变化。';break;}}}
        // Bind author identity to the source IDs even when the current content uses other authors.
        global $wpdb;$users=[];foreach(Vela_Content_Bundle::table($wpdb->users,['ID','user_login','user_email','user_registered'],'ID IN '.Vela_Content_Bundle::ids(array_column($a['authors'],'id')),'ID',1000) as $u)$users[(int)$u['ID']]=hash_hmac('sha256',Vela_Content_Bundle::json($u),wp_salt('auth'));
        foreach($a['authors'] as $u)if(($users[$u['id']]??'')!==$u['identity']){$block[]='作者账号身份已变化或缺失；不创建账号。';break;}
        $proposed=$a['content'];$dependency=Vela_Content_Dependencies::scan($proposed,$b['content']);if(is_wp_error($dependency))$block[]=$dependency->get_error_message();elseif($dependency['blocked']){
            // Source relations are restored together, so only file references are readiness blockers.
            foreach($dependency['details'] as $detail)if(in_array($detail['kind'],['作者','父级','附件'],true)&&$detail['level']==='blocked'){$block[]='父级、账号或媒体依赖存在阻碍。';break;}
        }
        // Shared terms cannot be overwritten if a taxonomy outside the package uses the same term ID.
        $outside=Vela_Content_Bundle::rows('SELECT term_id FROM '.$wpdb->term_taxonomy.' WHERE term_id IN '.Vela_Content_Bundle::ids(array_column($a['terms'],'term_id')).' AND term_taxonomy_id NOT IN '.Vela_Content_Bundle::ids(array_column($a['taxonomies'],'term_taxonomy_id')).' LIMIT 2001',2000);
        if($outside)$block[]='分类项与包外taxonomy共享，不能安全覆盖。';
        $changes=[];foreach(['content','extra','menu_meta','terms','taxonomies','relations','environment'] as $section)if($a[$section]!==$b[$section])$changes[]=$section;
        return ['archive'=>$archive,'capture'=>$capture,'blockers'=>array_values(array_unique($block)),'changes'=>$changes,'binding'=>['file'=>hash('sha256',$json),'state'=>Vela_Content_Bundle::hash($b),'authors'=>Vela_Content_Bundle::hash($users)],'dependencies'=>is_wp_error($dependency)?null:$dependency];
    }
    private static function settled(array $jobs){foreach($jobs as $job)if(in_array($job['status'],['preparing','ready','committed_pending','uncertain'],true))throw new RuntimeException('存在尚未核对的内容恢复操作，请先在恢复记录中核对提交结果，勿重复恢复。');}
    public static function review($json){try{$r=self::inspect($json);if(is_wp_error($r))return $r;$jobs=self::jobs();if(is_wp_error($jobs))return $jobs;self::settled($jobs);if($r['blockers'])return self::error(implode(' ',$r['blockers']));if(!$r['changes'])return self::error('内容及关系与文件一致，无须恢复。');$capacity=self::capacity($jobs);if(is_wp_error($capacity))return $capacity;$r['ticket']=self::seal($r['binding']);return $r;}catch(Throwable $e){return self::error($e->getMessage());}}
    private static function engines(){global $wpdb;$tables=[$wpdb->posts,$wpdb->postmeta,$wpdb->terms,$wpdb->term_taxonomy,$wpdb->term_relationships,$wpdb->options,$wpdb->users];$rows=Vela_Content_Bundle::rows('SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN '.Vela_Content_Bundle::ids($tables,true),10);if(count($rows)!==count($tables))throw new RuntimeException('无法验证数据库事务引擎。');foreach($rows as $row)if(strtoupper($row['ENGINE'])!=='INNODB')throw new RuntimeException('内容恢复要求全部相关表为InnoDB。');}
    private static function update($table,array $data,$where){if(!$data)return;global $wpdb;$sets=[];$values=[];foreach($data as $key=>$value){$sets[]=$key.'=%s';$values[]=(string)$value;}self::query($wpdb->prepare('UPDATE '.$table.' SET '.implode(',',$sets).' WHERE '.$where.' AND ',$values).self::fence());}
    private static function insert($table,array $data){global $wpdb;$sql=$wpdb->prepare('INSERT INTO '.$table.' ('.implode(',',array_keys($data)).') SELECT '.implode(',',array_fill(0,count($data),'%s')).' WHERE ',array_map('strval',array_values($data)));if(self::query($sql.self::fence())!==1)throw new RuntimeException('恢复记录写入围栏未通过。');}
    /** Preserve existing row IDs while the ordered post/key sequence is unchanged. */
    private static function write_metadata(array $target,array $before,$menu=false){
        if($target===$before)return;global $wpdb;$key=$menu?'meta_key':'key';$value=$menu?'meta_value':'value';$groups=[];
        foreach($before as $row)$groups[$row['post_id']][$row[$key]]=true;
        $where=[];foreach($groups as $id=>$keys)$where[]='(post_id='.(int)$id.' AND meta_key IN '.Vela_Content_Bundle::ids(array_keys($keys),true).')';
        $rows=$where?Vela_Content_Bundle::numeric(Vela_Content_Bundle::table($wpdb->postmeta,['meta_id','post_id','meta_key','meta_value'],'('.implode(' OR ',$where).')','meta_id',$menu?4000:Vela_Content_Backup::MAX_META),['meta_id','post_id']):[];
        $plain=[];foreach($rows as $row)$plain[]=['post_id'=>$row['post_id'],$key=>$row['meta_key'],$value=>$row['meta_value']];
        if($plain!==$before)throw new RuntimeException('字段记录在事务内发生变化，未恢复。');
        $prefix=0;$limit=min(count($before),count($target));
        while($prefix<$limit&&$before[$prefix]['post_id']===$target[$prefix]['post_id']&&$before[$prefix][$key]===$target[$prefix][$key]){
            if($before[$prefix][$value]!==$target[$prefix][$value])self::update($wpdb->postmeta,['meta_value'=>$target[$prefix][$value]],'meta_id='.(int)$rows[$prefix]['meta_id']);$prefix++;
        }
        // Metadata is ordered by meta_id; rebuild only a divergent suffix so
        // additions, deletions and duplicate keys keep the exact selected order.
        $remove=array_column(array_slice($rows,$prefix),'meta_id');
        if($remove)self::query('DELETE FROM '.$wpdb->postmeta.' WHERE meta_id IN '.Vela_Content_Bundle::ids($remove).' AND '.self::fence());
        foreach(array_slice($target,$prefix) as $row)self::insert($wpdb->postmeta,['post_id'=>$row['post_id'],'meta_key'=>$row[$key],'meta_value'=>$row[$value]]);
    }
    private static function write(array $p,array $before){
        global $wpdb;
        $posts=self::indexed($before['content']['posts'],'id');
        foreach($p['content']['posts'] as $post){$data=[];foreach(['type'=>'post_type','status'=>'post_status','author'=>'post_author','parent'=>'post_parent','slug'=>'post_name','title'=>'post_title','content'=>'post_content','excerpt'=>'post_excerpt','date'=>'post_date','date_gmt'=>'post_date_gmt','modified'=>'post_modified','modified_gmt'=>'post_modified_gmt','menu_order'=>'menu_order','comment_status'=>'comment_status','ping_status'=>'ping_status'] as $from=>$to)if($post[$from]!==$posts[$post['id']][$from])$data[$to]=$post[$from];self::update($wpdb->posts,$data,'ID='.(int)$post['id']);}
        self::write_metadata($p['content']['metadata'],$before['content']['metadata']);
        $extras=self::indexed($before['extra'],'ID');
        foreach($p['extra'] as $row){$id=$row['ID'];$data=[];foreach($row as $key=>$value)if($key!=='ID'&&$value!==$extras[$id][$key])$data[$key]=$value;self::update($wpdb->posts,$data,'ID='.(int)$id);}
        self::write_metadata($p['menu_meta'],$before['menu_meta'],true);
        // Leave unchanged taxonomies and their relationships untouched, including disabled categories.
        $terms=self::indexed($before['terms'],'term_id');foreach($p['terms'] as $row){$id=$row['term_id'];if(($terms[$id]??null)===$row)continue;unset($row['term_id']);self::update($wpdb->terms,$row,'term_id='.(int)$id);}
        $taxonomies=self::indexed($before['taxonomies'],'term_taxonomy_id');foreach($p['taxonomies'] as $row){$id=$row['term_taxonomy_id'];if(($taxonomies[$id]??null)===$row)continue;unset($row['term_taxonomy_id']);self::update($wpdb->term_taxonomy,$row,'term_taxonomy_id='.(int)$id);}
        $relations=[];$prior=[];foreach($p['relations'] as $row)$relations[$row['object_id'].':'.$row['term_taxonomy_id']]=$row;foreach($before['relations'] as $row)$prior[$row['object_id'].':'.$row['term_taxonomy_id']]=$row;
        foreach($prior as $key=>$row)if(!isset($relations[$key]))self::query('DELETE FROM '.$wpdb->term_relationships.' WHERE object_id='.(int)$row['object_id'].' AND term_taxonomy_id='.(int)$row['term_taxonomy_id'].' AND '.self::fence());
        foreach($relations as $key=>$row){if(!isset($prior[$key]))self::insert($wpdb->term_relationships,$row);elseif($row!==$prior[$key])self::update($wpdb->term_relationships,['term_order'=>$row['term_order']],'object_id='.(int)$row['object_id'].' AND term_taxonomy_id='.(int)$row['term_taxonomy_id']);}
        if($p['environment']['locations']===$before['environment']['locations'])return;
        $theme='';foreach($p['environment']['options'] as $row)if($row['option_name']==='stylesheet')$theme=$row['option_value'];$name='theme_mods_'.$theme;$raw=self::option($name);$data=$raw===null?[]:Vela_Backup_Data::read($raw);if(is_wp_error($data)||!is_array($data))throw new RuntimeException('主题选项损坏。');$data['nav_menu_locations']=$p['environment']['locations'];
        if($raw===null)self::insert($wpdb->options,['option_name'=>$name,'option_value'=>serialize($data),'autoload'=>'no']);else self::update($wpdb->options,['option_value'=>serialize($data)],$wpdb->prepare('option_name=%s',$name));
    }
    public static function commit($json,$ticket,$ack=false){
        if(!Vela_Content_Backup::allowed()||$ack!==true)return self::error('请先核对差异并明确确认内容与关系恢复。');$binding=self::open($ticket);if(!$binding)return self::error('确认票据已失效，请重新核对。');
        return self::locked(function()use($json,$binding,$ticket){global $wpdb;$transaction=false;$job=null;
            try{self::engines();self::independent();$jobs=self::jobs();if(is_wp_error($jobs))throw new RuntimeException($jobs->get_error_message());self::settled($jobs);foreach($jobs as $prior)if(($prior['confirmation']??'')===hash('sha256',$ticket))throw new RuntimeException('该确认票据已被使用，请核对恢复记录后重新查看差异。');
                $r=self::inspect($json);if(is_wp_error($r)||$r['blockers']||$r['binding']!==$binding)throw new RuntimeException('文件、目标状态或依赖变化，请重新核对差异。');
                $job=self::checkpoint_save($r['capture'],$r,hash('sha256',$ticket));
                self::independent();$transaction=true;self::query('START TRANSACTION');
                $fresh=self::inspect($json);if(is_wp_error($fresh)||$fresh['blockers']||$fresh['binding']!==$binding)throw new RuntimeException('事务内状态变化，未恢复。');
                self::write($r['archive']['payload'],$fresh['capture']['archive']['payload']);
                $actual=Vela_Content_Bundle::snapshot();if(Vela_Content_Bundle::hash($actual)!==$job['after'])throw new RuntimeException('恢复后逐项校验失败。');
                $job['status']='committed_pending';self::put(self::PREFIX.'job_'.$job['id'],$job);self::query('COMMIT');$transaction=false;
                return self::completed($job,$r['archive']['payload']);
            }catch(Throwable $e){
                $ended=!$transaction;
                if($transaction){try{self::query('ROLLBACK');$ended=true;}catch(Throwable $ignored){}}
                if($job){
                    // A marker visible in an active transaction proves nothing about durability.
                    if(!$ended||!self::held()){self::$uncertain=true;return self::error('提交结果未能确认。请刷新页面后在恢复记录中核对提交结果，勿重复恢复；恢复前备份保留。');}
                    try{
                        $stored=json_decode(self::option(self::PREFIX.'job_'.$job['id'])??'',true);
                        if(!self::valid_job($stored))throw new RuntimeException('恢复记录损坏。');
                        if(in_array($stored['status'],['committed_pending','committed','warning'],true))return self::completed($stored,$r['archive']['payload'],['commit_response']);
                        $job=$stored;$job['status']='failed';$job['reason']='transaction_rolled_back';self::put(self::PREFIX.'job_'.$job['id'],$job);
                    }catch(Throwable $ignored){self::$uncertain=true;return self::error('提交结果未能确认。请刷新页面后核对恢复记录，勿重复恢复。');}
                }
                return self::error($e->getMessage().' 未恢复内容；恢复前备份（如已建立）保留。');
            }
        });
    }
    /** Reconcile durable evidence without repeating any scoped content writes. */
    public static function recheck($id){
        if(!Vela_Content_Backup::allowed())return self::error('仅站点管理员可核对内容恢复。');
        if(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id))return self::error('检查点编号无效。');
        return self::locked(function()use($id){
            self::independent();$job=json_decode(self::option(self::PREFIX.'job_'.$id)??'',true);
            if(!self::valid_job($job)||$job['id']!==$id)return self::error('恢复操作记录缺失或损坏。');
            $checkpoint_error=null;
            if(!$job['deleted']){$checkpoint=self::checkpoint_read($id);if(is_wp_error($checkpoint))$checkpoint_error=$checkpoint;}
            $capture=Vela_Content_Bundle::capture();if(is_wp_error($capture))return $capture;
            if(!self::held())return self::error('核对期间数据库连接锁丢失，请刷新后重试核对。');
            $payload=$capture['archive']['payload'];$hash=Vela_Content_Bundle::hash($payload);
            // A durable in-transaction marker establishes commit even if later edits changed data.
            if(in_array($job['status'],['committed_pending','committed','warning'],true)){
                if($checkpoint_error)return $checkpoint_error;
                return self::completed($job,$payload,$hash===$job['after']?[]:['current_state_changed']);
            }
            if($hash===$job['before']){
                // A request can stop between the durable preparing record and its chunks.
                // Matching the before-image settles the outcome even without a usable checkpoint.
                $job['status']='failed';$job['reason']='rechecked_before';$job['warnings']=$checkpoint_error?['checkpoint_incomplete']:[];self::put(self::PREFIX.'job_'.$id,$job);
                return ['job'=>$job,'committed'=>false];
            }
            $job['status']='uncertain';$job['reason']='recheck_conflict';self::put(self::PREFIX.'job_'.$id,$job);
            return self::error('当前内容与恢复前状态不同，且缺少可确认的提交标记。已保留结果不确定状态和检查点，请人工核对；本次没有重写内容，勿重复恢复。');
        });
    }
    private static function completed(array $job,array $payload,array $warnings=[]){
        $job['warnings']=array_values(array_unique(array_merge($warnings,self::notify($payload))));
        $job['status']=$job['warnings']?'warning':'committed';$job['reason']=$job['warnings']?'notification_or_response':'confirmed';
        try{self::put(self::PREFIX.'job_'.$job['id'],$job);}catch(Throwable $ignored){$job['status']='warning';$job['warnings'][]='audit_write';}
        return ['job'=>$job,'committed'=>true];
    }
    private static function attempt(array &$warnings,$code,callable $operation){try{if($operation()===false)$warnings[]=$code;}catch(Throwable $ignored){$warnings[]=$code;}}
    private static function notify(array $p){
        $warnings=[];
        foreach(array_merge(array_column($p['content']['posts'],'id'),array_column($p['extra'],'ID')) as $id){
            self::attempt($warnings,'post_cache',function()use($id){clean_post_cache($id);});
            self::attempt($warnings,'post_meta_cache',function()use($id){wp_cache_delete($id,'post_meta');});
        }
        $tax=[];foreach($p['taxonomies'] as $row)$tax[$row['taxonomy']][]=$row['term_id'];
        foreach($tax as $name=>$ids){
            self::attempt($warnings,'term_cache',function()use($ids,$name){clean_term_cache($ids,$name);});
            self::attempt($warnings,'term_count',function()use($p,$name){$object=get_taxonomy($name);if($object&&!empty($object->object_type))return wp_update_term_count_now(array_column(array_filter($p['taxonomies'],function($t)use($name){return $t['taxonomy']===$name;}),'term_taxonomy_id'),$name);});
        }
        foreach($p['environment']['options'] as $row)if($row['option_name']==='stylesheet')self::attempt($warnings,'theme_cache',function()use($row){wp_cache_delete('theme_mods_'.$row['option_value'],'options');});
        foreach(['alloptions','notoptions'] as $key)self::attempt($warnings,'option_cache',function()use($key){wp_cache_delete($key,'options');});
        self::attempt($warnings,'page_cache',function(){Vela_Page_Cache::invalidate('content_restore');});
        self::attempt($warnings,'restore_hook',function()use($p){do_action('vela_content_restored',array_column($p['content']['posts'],'id'));});
        return array_values(array_unique($warnings));
    }
}
