<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/class-backup-data.php';

/** Complete bounded same-site content package. Code and credentials stay separate. */
final class Vela_Content_Bundle {
    const FORMAT = 'vela-content-bundle';
    const MAX_BYTES = 33554432;
    const MAX_ROWS = 5000;
    const MENU_KEYS = ['_menu_item_type','_menu_item_menu_item_parent','_menu_item_object_id','_menu_item_object','_menu_item_target','_menu_item_classes','_menu_item_xfn','_menu_item_url'];
    public static function error($text) { return new WP_Error('content_bundle',$text); }
    public static function json($value) { return json_encode($value,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE); }
    public static function hash($value) { $text=self::json($value); return is_string($text)?hash('sha256',$text):''; }
    public static function keys($value, array $expected) { if(!is_array($value))return false;$keys=array_keys($value);sort($keys);sort($expected);return $keys===$expected; }
    public static function ids(array $ids, $string=false) {
        global $wpdb; if(!$ids)return '(NULL)';
        return $wpdb->prepare('('.implode(',',array_fill(0,count($ids),$string?'%s':'%d')).')',array_values($ids));
    }
    public static function rows($sql,$limit=self::MAX_ROWS) {
        global $wpdb; $rows=$wpdb->get_results($sql,ARRAY_A);
        if(!is_array($rows)||$wpdb->last_error!=='')throw new RuntimeException('数据库读取失败。');
        if(count($rows)>$limit)throw new RuntimeException('完整内容包超过记录上限，未截断。');
        return $rows;
    }
    /** A size gate in the data SELECT prevents concurrent growth from yielding an unbounded result. */
    public static function table($table,array $columns,$where,$order,$limit=self::MAX_ROWS) {
        $sum=implode(' + ',array_map(function($name){return 'COALESCE(OCTET_LENGTH('.$name.'),0)';},$columns));
        $sizes=self::rows('SELECT '.$order.', '.$sum.' AS bundle_bytes FROM '.$table.' WHERE '.$where.' ORDER BY '.$order.' LIMIT '.($limit+1),$limit);
        $bytes=0;foreach($sizes as $size){$bytes+=(int)$size['bundle_bytes'];if($bytes>self::MAX_BYTES)throw new RuntimeException('完整内容包超过32 MiB读取预算。');}
        $gate='(SELECT COALESCE(SUM('.$sum.'),0) FROM '.$table.' WHERE '.$where.') <= '.self::MAX_BYTES;
        $rows=self::rows('SELECT '.implode(',',$columns).' FROM '.$table.' WHERE '.$where.' AND '.$gate.' ORDER BY '.$order.' LIMIT '.($limit+1),$limit);
        if(count($rows)!==count($sizes))throw new RuntimeException('读取期间资源集合变化，请暂停编辑后重试。');
        return $rows;
    }
    public static function numeric(array $rows,array $columns) {
        foreach($rows as &$row)foreach($columns as $key){if(!isset($row[$key])||!is_numeric($row[$key]))throw new RuntimeException('数据库整数列损坏。');$row[$key]=(int)$row[$key];}return $rows;
    }
    public static function legacy(array $payload) {
        $a=['format'=>Vela_Content_Backup::FORMAT,'schema'=>1,'exported_at'=>'2026-12-07T00:00:00Z','vela_version'=>VELA_VERSION,'source'=>hash('sha256',home_url('/')),'payload'=>$payload];
        $a['checksum']=self::hash($a);return self::json($a);
    }
    private static function extras() {
        global $wpdb;
        $rows=self::table($wpdb->posts,['ID','post_type','post_status','post_author','post_parent','post_name','post_title','post_content','post_excerpt','post_date','post_date_gmt','post_modified','post_modified_gmt','menu_order','comment_status','ping_status'],"post_type IN ('nav_menu_item','wp_navigation','wp_block') AND post_status <> 'auto-draft'",'ID',500);
        $rows=self::numeric($rows,['ID','post_author','post_parent','menu_order']);
        foreach($rows as $row)if(!current_user_can('read_post',$row['ID'])||!current_user_can('edit_post',$row['ID']))throw new RuntimeException('无权读取或编辑部分菜单 / 导航 / 可复用区块。');
        return $rows;
    }
    public static function raw_options(array $names) {
        global $wpdb;
        return self::table($wpdb->options,['option_name','option_value'],'option_name IN '.self::ids($names,true),'option_name',30);
    }
    /** Only theme menu assignments are included; other theme mods never enter the archive. */
    private static function environment() {
        $names=['stylesheet','template','permalink_structure','show_on_front','page_on_front','page_for_posts'];$options=self::raw_options($names);$map=[];
        foreach($options as $row)$map[$row['option_name']]=$row['option_value'];
        $theme=$map['stylesheet']??'';if(!preg_match('/^[A-Za-z0-9_\/-]{1,150}$/D',$theme))throw new RuntimeException('主题标识不可用。');
        $mods=self::raw_options(['theme_mods_'.$theme]);$locations=[];
        if($mods){$data=Vela_Backup_Data::read($mods[0]['option_value']);if(is_wp_error($data)||!is_array($data))throw new RuntimeException('主题位置设置不是可校验的纯数据。');$locations=$data['nav_menu_locations']??[];}
        if(!is_array($locations)||count($locations)>100)throw new RuntimeException('导航位置超过上限。');
        foreach($locations as $key=>$value)if(!is_string($key)||!is_int($value)||$value<0)throw new RuntimeException('导航位置设置损坏。');
        ksort($locations);return ['options'=>$options,'locations'=>$locations];
    }
    private static function media(array $content,array $extras) {
        global $wpdb;
        // All existing attachment identities are included so opaque same-site references retain their IDs.
        $rows=self::table($wpdb->posts,['ID','post_type','post_status','post_mime_type'],"post_type='attachment'",'ID',2000);$rows=self::numeric($rows,['ID']);
        $ids=array_column($rows,'ID');$meta=self::table($wpdb->postmeta,['meta_id','post_id','meta_key','meta_value'],'post_id IN '.self::ids($ids)." AND meta_key IN ('_wp_attached_file','_wp_attachment_metadata')",'meta_id',4000);
        $by=[];foreach($meta as $item){if(isset($by[$item['post_id']][$item['meta_key']]))throw new RuntimeException('附件文件资料有重复行。');$by[$item['post_id']][$item['meta_key']]=$item['meta_value'];}
        $upload=wp_upload_dir();if(!empty($upload['error']))throw new RuntimeException('无法读取媒体目录。');$base=realpath($upload['basedir']);if(!$base)throw new RuntimeException('媒体目录不可用。');
        $total=0;$result=[];
        foreach($rows as $row){
            $id=$row['ID'];$path=$by[$id]['_wp_attached_file']??'';$files=[$path];$metadata=$by[$id]['_wp_attachment_metadata']??'';
            if($metadata!==''){$data=Vela_Backup_Data::read($metadata);if(is_wp_error($data)||!is_array($data))throw new RuntimeException('附件派生文件清单损坏。');
                $dir=dirname($path);$dir=$dir==='.'?'':$dir.'/';foreach($data['sizes']??[] as $size){if(!is_array($size)||!is_string($size['file']??null))throw new RuntimeException('附件尺寸清单无效。');$files[]=$dir.$size['file'];}if(!empty($data['original_image']))$files[]=$dir.$data['original_image'];}
            $proof=[];foreach(array_values(array_unique($files)) as $file){
                $normalized=is_string($file)?str_replace('\\','/',$file):'';
                if($normalized===''||strpos($normalized,"\0")!==false||preg_match('~^(?:/|[a-z]+:)~i',$normalized)||preg_match('~(?:^|/)\.\.(?:/|$)~',$normalized))throw new RuntimeException('附件路径不是uploads内的相对路径。');
                $absolute=realpath($base.DIRECTORY_SEPARATOR.$file);$prefix=rtrim(str_replace('\\','/',$base),'/').'/';
                if(!$absolute||strpos(str_replace('\\','/',$absolute),$prefix)!==0||!is_file($absolute))throw new RuntimeException('附件文件缺失或越过媒体目录；不会联网下载。');
                $size=filesize($absolute);if($size===false||$size>134217728||($total+=$size)>536870912)throw new RuntimeException('媒体清单校验超过单文件128 MiB / 总量512 MiB预算。');
                $hash=hash_file('sha256',$absolute);if(!is_string($hash))throw new RuntimeException('附件文件校验失败。');$proof[]=['path'=>$file,'bytes'=>$size,'sha256'=>$hash];
            }
            $result[]=['id'=>$id,'status'=>$row['post_status'],'mime'=>$row['post_mime_type'],'metadata_hash'=>hash('sha256',$metadata),'files'=>$proof];
        }return $result;
    }
    public static function snapshot() {
        global $wpdb;
        $legacy=Vela_Content_Backup::capture();if(is_wp_error($legacy))throw new RuntimeException($legacy->get_error_message());
        $content=Vela_Content_Backup::decode($legacy['json'])['payload'];$extra=self::extras();$extra_ids=array_column($extra,'ID');
        $menu_meta=self::table($wpdb->postmeta,['meta_id','post_id','meta_key','meta_value'],'post_id IN '.self::ids($extra_ids).' AND meta_key IN '.self::ids(self::MENU_KEYS,true),'meta_id',4000);
        $menu_meta=self::numeric($menu_meta,['meta_id','post_id']);foreach($menu_meta as &$m)unset($m['meta_id']);unset($m);
        $taxonomies=['category','post_tag','nav_menu'];foreach($content['definitions'] as $key=>$def)if(!Vela_Content::builtin($key))$taxonomies[]=Vela_Content::taxonomy($key);
        $tt=self::numeric(self::table($wpdb->term_taxonomy,['term_taxonomy_id','term_id','taxonomy','description','parent'],'taxonomy IN '.self::ids($taxonomies,true),'term_taxonomy_id',2000),['term_taxonomy_id','term_id','parent']);
        $terms=self::numeric(self::table($wpdb->terms,['term_id','name','slug','term_group'],'term_id IN '.self::ids(array_unique(array_column($tt,'term_id'))),'term_id',2000),['term_id','term_group']);
        $objects=array_merge(array_column($content['posts'],'id'),$extra_ids);
        $relations=self::numeric(self::table($wpdb->term_relationships,['object_id','term_taxonomy_id','term_order'],'object_id IN '.self::ids($objects),'object_id,term_taxonomy_id',5000),['object_id','term_taxonomy_id','term_order']);
        $authors=array_unique(array_merge(array_column($content['posts'],'author'),array_column($extra,'post_author')));$users=[];
        foreach(self::table($wpdb->users,['ID','user_login','user_email','user_registered'],'ID IN '.self::ids($authors),'ID',1000) as $user){$users[]=['id'=>(int)$user['ID'],'identity'=>hash_hmac('sha256',self::json($user),wp_salt('auth'))];}
        $payload=['content'=>$content,'extra'=>$extra,'menu_meta'=>$menu_meta,'terms'=>$terms,'taxonomies'=>$tt,'relations'=>$relations,'environment'=>self::environment(),'authors'=>$users,'media'=>self::media($content,$extra)];
        if(strlen(self::json($payload)?:str_repeat('x',self::MAX_BYTES+1))>self::MAX_BYTES)throw new RuntimeException('完整内容包超过32 MiB或包含无效UTF-8。');
        return $payload;
    }
    public static function capture() {
        if(!Vela_Content_Backup::allowed())return self::error('仅站点管理员可导出完整内容包。');
        try{$first=self::snapshot();$second=self::snapshot();if(self::hash($first)!==self::hash($second))throw new RuntimeException('两次完整内容读取不一致，请暂停编辑后重试。');
            $a=['format'=>self::FORMAT,'schema'=>1,'exported_at'=>gmdate('Y-m-d\TH:i:s\Z'),'vela_version'=>VELA_VERSION,'source'=>hash('sha256',home_url('/')),'payload'=>$second];$a['checksum']=self::hash($a);$json=self::json($a);
            $checked=self::decode($json);if(is_wp_error($checked))return $checked;return ['json'=>$json,'archive'=>$a,'bytes'=>strlen($json)];
        }catch(Throwable $e){return self::error($e->getMessage());}
    }
    private static function list_rows($rows,array $keys,array $integers,$limit) {
        if(!is_array($rows)||count($rows)>$limit||($rows&&array_keys($rows)!==range(0,count($rows)-1)))throw new RuntimeException('完整内容包集合无效。');
        foreach($rows as $row){if(!self::keys($row,$keys))throw new RuntimeException('完整内容包含未知列。');foreach($row as $key=>$value)if(in_array($key,$integers,true)?!is_int($value):!is_string($value))throw new RuntimeException('完整内容包列类型无效。');}return $rows;
    }
    public static function validate(array $p) {
        if(!self::keys($p,['content','extra','menu_meta','terms','taxonomies','relations','environment','authors','media']))throw new RuntimeException('完整内容包范围标识无效。');
        if(is_wp_error(Vela_Content_Backup::decode(self::legacy($p['content']))))throw new RuntimeException('正文 / 字段结构无效。');
        $cols=['ID','post_type','post_status','post_author','post_parent','post_name','post_title','post_content','post_excerpt','post_date','post_date_gmt','post_modified','post_modified_gmt','menu_order','comment_status','ping_status'];
        self::list_rows($p['extra'],$cols,['ID','post_author','post_parent','menu_order'],500);
        $objects=[];$parents=[];$authors=[];foreach($p['content']['posts'] as $post){$objects[$post['id']]=$post['type'];$parents[$post['id']]=$post['parent'];$authors[$post['author']]=true;}
        // Core-created navigation can have no author (0). It is a sentinel, not a user identity.
        $last=0;foreach($p['extra'] as $row){if($row['ID']<=$last||isset($objects[$row['ID']])||!in_array($row['post_type'],['nav_menu_item','wp_navigation','wp_block'],true))throw new RuntimeException('导航资源ID或类型无效。');$last=$row['ID'];$objects[$row['ID']]=$row['post_type'];$parents[$row['ID']]=$row['post_parent'];if($row['post_author']>0)$authors[$row['post_author']]=true;}
        foreach($p['extra'] as $row){if(!preg_match('/^[a-z0-9_-]{1,20}$/D',$row['post_status'])||$row['post_status']==='auto-draft'||$row['post_author']<0||$row['post_parent']<0||!in_array($row['comment_status'],['open','closed'],true)||!in_array($row['ping_status'],['open','closed'],true))throw new RuntimeException('导航状态或属性无效。');foreach(['post_date','post_date_gmt','post_modified','post_modified_gmt'] as $date)if(!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D',$row[$date]))throw new RuntimeException('导航时间无效。');}
        self::list_rows($p['menu_meta'],['post_id','meta_key','meta_value'],['post_id'],4000);$seen=[];
        foreach($p['menu_meta'] as $m){if(($objects[$m['post_id']]??'')!=='nav_menu_item'||!in_array($m['meta_key'],self::MENU_KEYS,true)||isset($seen[$m['post_id']][$m['meta_key']]))throw new RuntimeException('菜单元数据重复或引用无效。');$seen[$m['post_id']][$m['meta_key']]=$m['meta_value'];}
        $menu_parents=[];
        foreach($p['extra'] as $row)if($row['post_type']==='nav_menu_item'){
            $m=$seen[$row['ID']]??[];foreach(['_menu_item_type','_menu_item_object_id','_menu_item_object','_menu_item_menu_item_parent'] as $key)if(!isset($m[$key]))throw new RuntimeException('菜单目标资料不完整。');
            if(!in_array($m['_menu_item_type'],['post_type','post_type_archive','taxonomy','custom'],true)||!preg_match('/^[0-9]{1,18}$/D',$m['_menu_item_menu_item_parent']))throw new RuntimeException('菜单类型或父级无效。');$menu_parents[$row['ID']]=(int)$m['_menu_item_menu_item_parent'];
        }
        self::list_rows($p['terms'],['term_id','name','slug','term_group'],['term_id','term_group'],2000);$terms=[];$last=0;foreach($p['terms'] as $row){if($row['term_id']<=$last)throw new RuntimeException('分类项ID重复或无序。');$last=$row['term_id'];$terms[$last]=true;}
        self::list_rows($p['taxonomies'],['term_taxonomy_id','term_id','taxonomy','description','parent'],['term_taxonomy_id','term_id','parent'],2000);$tt=[];$tree=[];$last=0;$allowed=['category','post_tag','nav_menu'];foreach($p['content']['definitions'] as $key=>$unused)if(!Vela_Content::builtin($key))$allowed[]=Vela_Content::taxonomy($key);
        foreach($p['taxonomies'] as $row){if($row['term_taxonomy_id']<=$last||!isset($terms[$row['term_id']])||!in_array($row['taxonomy'],$allowed,true)||isset($tree[$row['taxonomy']][$row['term_id']]))throw new RuntimeException('分类定义冲突。');$last=$row['term_taxonomy_id'];$tt[$last]=$row;$tree[$row['taxonomy']][$row['term_id']]=$row['parent'];}
        self::list_rows($p['relations'],['object_id','term_taxonomy_id','term_order'],['object_id','term_taxonomy_id','term_order'],5000);$seen=[];
        foreach($p['relations'] as $row){$key=$row['object_id'].':'.$row['term_taxonomy_id'];if(!isset($objects[$row['object_id']],$tt[$row['term_taxonomy_id']])||isset($seen[$key]))throw new RuntimeException('分类关系缺失或重复。');$seen[$key]=true;}
        foreach($tree as $map)self::acyclic($map,true);self::acyclic($parents,false);self::acyclic($menu_parents,true);
        if(!self::keys($p['environment'],['options','locations'])||!is_array($p['environment']['locations'])||count($p['environment']['locations'])>100)throw new RuntimeException('环境信息无效。');
        self::list_rows($p['environment']['options'],['option_name','option_value'],[],6);$names=[];foreach($p['environment']['options'] as $row){if(!in_array($row['option_name'],['stylesheet','template','permalink_structure','show_on_front','page_on_front','page_for_posts'],true)||isset($names[$row['option_name']]))throw new RuntimeException('环境选项白名单无效。');$names[$row['option_name']]=true;}
        foreach($p['environment']['locations'] as $key=>$id)if(!is_string($key)||!is_int($id)||($id&&!isset($tree['nav_menu'][$id])))throw new RuntimeException('菜单位置指向缺失菜单。');
        self::list_rows($p['authors'],['id','identity'],['id'],1000);$seen=[];foreach($p['authors'] as $row){if($row['id']<1||isset($seen[$row['id']])||!isset($authors[$row['id']])||!preg_match('/^[a-f0-9]{64}$/D',$row['identity']))throw new RuntimeException('作者清单无效。');$seen[$row['id']]=true;}if(count($seen)!==count($authors))throw new RuntimeException('作者清单不完整。');
        if(!is_array($p['media'])||count($p['media'])>2000)throw new RuntimeException('附件清单超限。');$last=0;
        foreach($p['media'] as $m){if(!self::keys($m,['id','status','mime','metadata_hash','files'])||!is_int($m['id'])||$m['id']<=$last||!is_string($m['status'])||!is_string($m['mime'])||!is_string($m['metadata_hash'])||!preg_match('/^[a-f0-9]{64}$/D',$m['metadata_hash']))throw new RuntimeException('附件身份清单无效。');$last=$m['id'];self::list_rows($m['files'],['path','bytes','sha256'],['bytes'],100);if(!$m['files'])throw new RuntimeException('附件文件清单为空。');foreach($m['files'] as $file)if($file['bytes']<0||!preg_match('/^[a-f0-9]{64}$/D',$file['sha256'])||$file['path']===''||strpos($file['path'],"\0")!==false)throw new RuntimeException('附件文件校验值无效。');}
        // Every traditional target is explicit; no guessing based on numeric IDs.
        foreach($p['menu_meta'] as $m)if($m['meta_key']==='_menu_item_object_id'){
            $values=[];foreach($p['menu_meta'] as $v)if($v['post_id']===$m['post_id'])$values[$v['meta_key']]=$v['meta_value'];$kind=$values['_menu_item_type'];$id=(int)$m['meta_value'];
            if(in_array($kind,['post_type','taxonomy'],true)&&!preg_match('/^[1-9][0-9]{0,17}$/D',$m['meta_value']))throw new RuntimeException('菜单目标ID格式无效。');
            if($kind==='post_type'&&($objects[$id]??'')!==$values['_menu_item_object'])throw new RuntimeException('菜单内容目标不在完整内容包中。');
            if($kind==='taxonomy'&&!isset($tree[$values['_menu_item_object']][$id]))throw new RuntimeException('菜单分类目标缺失。');
        }
    }
    public static function acyclic(array $parents,$closed) {
        foreach($parents as $id=>$unused){$seen=[];$cursor=$id;for($depth=0;$cursor;$depth++){
            if(isset($seen[$cursor])||$depth>100)throw new RuntimeException('关系存在循环或超过100层。');$seen[$cursor]=true;
            if(!array_key_exists($cursor,$parents)){if($closed)throw new RuntimeException('关系父级未包含在清单中。');break;}$cursor=$parents[$cursor];
        }}
    }
    public static function references(array $p){
        $objects=[];$types=[];$media=[];$blocks=[];$edges=[];$nodes=0;
        foreach($p['content']['posts'] as $row){$objects[$row['id']]=$row['type'];$blocks[$row['id']]=$row['content'];$types[$row['id']]=$row['type'];}
        foreach($p['extra'] as $row){$objects[$row['ID']]=$row['post_type'];$blocks[$row['ID']]=$row['post_content'];$types[$row['ID']]=$row['post_type'];}
        foreach($p['media'] as $row)$media[$row['id']]=$row;
        $fields=[];foreach($p['content']['definitions'] as $key=>$d)foreach($d['fields'] as $f)$fields[Vela_Content::post_type($key)][Vela_Content::META_PREFIX.$f['key']]=$f['type'];
        foreach($p['content']['metadata'] as $row){$kind=$row['key']==='_thumbnail_id'?'image':($fields[$types[$row['post_id']]][$row['key']]??'');if(!in_array($kind,['image','file','gallery'],true))continue;
            $values=$kind==='gallery'?Vela_Backup_Data::read($row['value']):[$row['value']];if($row['value']==='')$values=[];
            if(is_wp_error($values)||!is_array($values)||count($values)>100)throw new RuntimeException('媒体字段不是可校验的ID清单。');foreach($values as $id){if(!is_int($id)&&(!is_string($id)||!preg_match('/^[0-9]{1,18}$/D',$id)))throw new RuntimeException('媒体ID格式无效。');$id=(int)$id;if($id&&(!isset($media[$id])||($kind!=='file'&&stripos($media[$id]['mime'],'image/')!==0)))throw new RuntimeException('媒体字段引用缺失或不是图片。');}
        }
        $terms=[];foreach($p['taxonomies'] as $row)$terms[$row['taxonomy']][$row['term_id']]=true;
        $visit=function(array $list,$owner,$depth)use(&$visit,&$nodes,&$edges,$objects,$media,$terms){
            if($depth>50)throw new RuntimeException('区块嵌套超过50层。');foreach($list as $block){if(++$nodes>10000)throw new RuntimeException('区块数量超过10000。');$name=$block['blockName']??null;$attrs=$block['attrs']??[];
                if(in_array($name,['core/navigation','core/block'],true)&&!empty($attrs['ref'])){$ref=(int)$attrs['ref'];$wanted=$name==='core/navigation'?'wp_navigation':'wp_block';if(($objects[$ref]??'')!==$wanted)throw new RuntimeException('导航或可复用区块引用缺失。');$edges[$owner][]=$ref;}
                if(in_array($name,['core/image','core/file','core/cover','core/media-text','core/video','core/audio'],true))foreach(['id','mediaId'] as $key)if(!empty($attrs[$key])&&!isset($media[(int)$attrs[$key]]))throw new RuntimeException('区块媒体ID未出现在附件清单。');
                if($name==='core/gallery')foreach($attrs['ids']??[] as $id)if(!isset($media[(int)$id]))throw new RuntimeException('图库区块引用缺失附件。');
                if(in_array($name,['core/navigation-link','core/navigation-submenu'],true)&&!empty($attrs['id'])){$id=(int)$attrs['id'];$type=$attrs['type']??'';$kind=$attrs['kind']??'';if($kind==='post-type'&&($objects[$id]??'')!==$type)throw new RuntimeException('区块导航内容目标缺失。');if($kind==='taxonomy'&&!isset($terms[$type][$id]))throw new RuntimeException('区块导航分类目标缺失。');}
                $visit($block['innerBlocks']??[],$owner,$depth+1);
            }
        };
        foreach($blocks as $owner=>$text){if(!function_exists('parse_blocks'))throw new RuntimeException('WordPress区块解析器不可用。');$visit(parse_blocks($text),$owner,0);
            if(preg_match_all('/\bwp-image-([0-9]{1,18})\b/',$text,$m))foreach($m[1] as $id)if(!isset($media[(int)$id]))throw new RuntimeException('正文图片标记引用缺失附件。');
        }
        $done=[];$active=[];$walk=function($id,$depth)use(&$walk,&$done,&$active,$edges){if($depth>100||isset($active[$id]))throw new RuntimeException('导航或可复用区块存在引用循环。');if(isset($done[$id]))return;$active[$id]=true;foreach($edges[$id]??[] as $next)$walk($next,$depth+1);unset($active[$id]);$done[$id]=true;};foreach(array_keys($blocks) as $id)$walk($id,0);
        return ['blocks'=>$nodes,'referenced_resources'=>count($edges)];
    }
    public static function decode($json) {
        try{if(!is_string($json)||strlen($json)>self::MAX_BYTES||!Vela_Backup_JSON::shape($json,1000000,16))throw new RuntimeException('完整内容包JSON超限、重复键或结构无效。');$a=json_decode($json,true,20);
            if(!self::keys($a,['format','schema','exported_at','vela_version','source','payload','checksum'])||$a['format']!==self::FORMAT||$a['schema']!==1||!is_string($a['checksum'])||!is_string($a['source'])||!preg_match('/^[a-f0-9]{64}$/D',$a['source'])||!is_string($a['vela_version'])||!preg_match('/^[0-9]{1,4}\.[0-9]{1,4}\.[0-9]{1,4}(?:-rc[1-9][0-9]*)?$/D',$a['vela_version'])||!is_string($a['exported_at']))throw new RuntimeException('完整内容包格式不支持。');
            $date=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z',$a['exported_at'],new DateTimeZone('UTC'));if(!$date||$date->format('Y-m-d\TH:i:s\Z')!==$a['exported_at'])throw new RuntimeException('导出时间无效。');$copy=$a;unset($copy['checksum']);if(!hash_equals(self::hash($copy),$a['checksum']))throw new RuntimeException('完整内容包SHA256校验失败。');self::validate($a['payload']);self::references($a['payload']);return $a;
        }catch(Throwable $e){return self::error($e->getMessage());}
    }
}
