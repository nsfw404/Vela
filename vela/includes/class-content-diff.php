<?php
if (!defined('ABSPATH')) exit;

/** Read-only, bounded presentation of the exact values a content restore would replace. */
final class Vela_Content_Diff {
    const MAX_HTML_BYTES = 65536;
    const MAX_ITEMS_PER_GROUP = 8;
    const MAX_VALUE_BYTES = 2048;

    private static function labels() {
        return [
            'content'=>'正文与字段', 'extra'=>'菜单与导航', 'menu_meta'=>'菜单属性',
            'terms'=>'分类条目', 'taxonomies'=>'分类层级与描述',
            'relations'=>'内容分类关系', 'environment'=>'菜单位置与环境',
        ];
    }

    private static function item($label, $old_exists, $old, $new_exists, $new) {
        return ['label'=>$label, 'old_exists'=>$old_exists, 'old'=>$old,
            'new_exists'=>$new_exists, 'new'=>$new,
            'kind'=>!$old_exists?'新增':(!$new_exists?'移除':'修改')];
    }

    private static function field_label($key) {
        $labels = ['title'=>'标题','post_title'=>'标题','content'=>'正文','post_content'=>'导航 / 区块正文',
            'excerpt'=>'摘要','post_excerpt'=>'摘要','status'=>'状态','post_status'=>'状态',
            'author'=>'作者ID','post_author'=>'作者ID','parent'=>'父级ID','post_parent'=>'父级ID',
            'slug'=>'网址别名','post_name'=>'网址别名','name'=>'名称','description'=>'描述',
            'menu_order'=>'显示顺序','term_order'=>'关联顺序','term_group'=>'分类组',
            'date'=>'发布时间','post_date'=>'发布时间','date_gmt'=>'发布时间（UTC）',
            'post_date_gmt'=>'发布时间（UTC）','modified'=>'修改时间','post_modified'=>'修改时间',
            'modified_gmt'=>'修改时间（UTC）','post_modified_gmt'=>'修改时间（UTC）',
            'comment_status'=>'评论状态','ping_status'=>'引用通知状态','password_protected'=>'密码保护标记',
            '_thumbnail_id'=>'特色图片ID','_vela_seo_metadata'=>'SEO资料','_vela_noindex'=>'搜索索引设置',
            '_vela_keep_full_url'=>'网址设置','_vela_editor_mode'=>'编辑器选择',
            '_menu_item_type'=>'链接类型','_menu_item_menu_item_parent'=>'父菜单ID',
            '_menu_item_object_id'=>'目标ID','_menu_item_object'=>'目标类型',
            '_menu_item_target'=>'打开方式','_menu_item_classes'=>'菜单样式类',
            '_menu_item_xfn'=>'链接关系（XFN）','_menu_item_url'=>'链接地址'];
        return $labels[$key] ?? $key;
    }

    private static function fields($label, array $old, array $new) {
        foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $key) {
            $has_old = array_key_exists($key, $old); $has_new = array_key_exists($key, $new);
            if ($has_old && $has_new && $old[$key] === $new[$key]) continue;
            yield self::item($label.' · '.self::field_label($key), $has_old, $old[$key] ?? null, $has_new, $new[$key] ?? null);
        }
    }

    private static function records(array $old, array $new, callable $key, callable $label) {
        $left=[]; $right=[];
        foreach ($old as $row) $left[$key($row)]=$row;
        foreach ($new as $row) $right[$key($row)]=$row;
        foreach (array_unique(array_merge(array_keys($left), array_keys($right))) as $id) {
            $has_old=array_key_exists($id,$left); $has_new=array_key_exists($id,$right);
            if ($has_old && $has_new && $left[$id] === $right[$id]) continue;
            $name=$label($has_new?$right[$id]:$left[$id]);
            if (!$has_old || !$has_new) yield self::item($name,$has_old,$left[$id]??null,$has_new,$right[$id]??null);
            else yield from self::fields($name,$left[$id],$right[$id]);
        }
    }

    private static function metadata(array $old, array $new, $post_key, $name_key, $value_key, array $field_labels=[]) {
        $left=[]; $right=[]; $names=[]; $old_order=[]; $new_order=[];
        foreach ($old as $row) {
            $key=$row[$post_key].':'.$row[$name_key]; $left[$key][]=$row[$value_key];
            $names[$key]='内容 #'.$row[$post_key].' · '.($field_labels[$row[$post_key]][$row[$name_key]]??self::field_label($row[$name_key]));
            $old_order[]=$key;
        }
        foreach ($new as $row) {
            $key=$row[$post_key].':'.$row[$name_key]; $right[$key][]=$row[$value_key];
            $names[$key]='内容 #'.$row[$post_key].' · '.($field_labels[$row[$post_key]][$row[$name_key]]??self::field_label($row[$name_key]));
            $new_order[]=$key;
        }
        foreach (array_unique(array_merge(array_keys($left),array_keys($right))) as $key) {
            $has_old=array_key_exists($key,$left); $has_new=array_key_exists($key,$right);
            if ($has_old && $has_new && $left[$key] === $right[$key]) continue;
            yield self::item($names[$key],$has_old,$left[$key]??null,$has_new,$right[$key]??null);
        }
        if ($old_order !== $new_order) yield self::item('字段记录顺序',true,$old_order,true,$new_order);
    }

    private static function changes($section, array $old, array $new) {
        if ($section === 'content') {
            yield from self::records($old['posts'],$new['posts'],function($r){return $r['id'];},function($r){return '内容 #'.$r['id'];});
            $labels=[]; $types=[];
            foreach ($new['definitions'] as $key=>$definition) foreach ($definition['fields'] as $field)
                $types[Vela_Content::post_type($key)][Vela_Content::META_PREFIX.$field['key']]=$field['label'].'（'.$field['key'].'）';
            foreach ($new['posts'] as $post) $labels[$post['id']]=$types[$post['type']]??[];
            yield from self::metadata($old['metadata'],$new['metadata'],'post_id','key','value',$labels);
            if ($old['definitions'] !== $new['definitions']) yield self::item('内容与字段定义',true,$old['definitions'],true,$new['definitions']);
        } elseif ($section === 'menu_meta') {
            yield from self::metadata($old,$new,'post_id','meta_key','meta_value');
        } elseif ($section === 'environment') {
            yield from self::fields('菜单位置',$old['locations'],$new['locations']);
            yield from self::records($old['options'],$new['options'],function($r){return $r['option_name'];},function($r){return '环境 · '.$r['option_name'];});
        } elseif ($section === 'relations') {
            yield from self::records($old,$new,function($r){return $r['object_id'].':'.$r['term_taxonomy_id'];},function($r){return '内容 #'.$r['object_id'].' → 分类关联 #'.$r['term_taxonomy_id'];});
        } else {
            $keys=['extra'=>'ID','terms'=>'term_id','taxonomies'=>'term_taxonomy_id'];
            $labels=['extra'=>'菜单 / 导航 #','terms'=>'分类条目 #','taxonomies'=>'分类定义 #'];
            $id=$keys[$section]; $label=$labels[$section];
            yield from self::records($old,$new,function($r)use($id){return $r[$id];},function($r)use($id,$label){return $label.$r[$id];});
        }
    }

    public static function groups(array $old, array $new, array $sections) {
        $groups=[];
        foreach (self::labels() as $section=>$label) {
            if (!in_array($section,$sections,true)) continue;
            $group=['key'=>$section,'label'=>$label,'total'=>0,'items'=>[]];
            foreach (self::changes($section,$old[$section],$new[$section]) as $item) {
                $group['total']++;
                if (count($group['items']) < self::MAX_ITEMS_PER_GROUP) $group['items'][]=$item;
            }
            // Keep an explicit indication even for a representation-only change in array order.
            if (!$group['total'] && $old[$section] !== $new[$section]) {
                $group['total']=1;
                $group['items'][]=self::item('记录或字段排列顺序',true,$old[$section],true,$new[$section]);
            }
            if ($group['total']) $groups[]=$group;
        }
        return $groups;
    }

    private static function utf8_clip($text, $limit) {
        $cut=substr($text,0,max(0,$limit));
        while ($cut !== '' && !preg_match('//u',$cut)) $cut=substr($cut,0,-1);
        return $cut;
    }

    private static function common_prefix($old, $new) {
        $size=min(strlen($old),strlen($new)); $at=0;
        while ($at < $size) {
            $count=min(4096,$size-$at);
            if (substr($old,$at,$count) === substr($new,$at,$count)) { $at+=$count; continue; }
            while ($at < $size && $old[$at] === $new[$at]) $at++;
            break;
        }
        return $at;
    }

    /** Budget measures escaped HTML bytes; never cut inside an entity or a UTF-8 character. */
    private static function escaped_window($text, $start, $budget) {
        $start=min($start,strlen($text));
        while ($start > 0 && $start < strlen($text) && (ord($text[$start]) & 0xc0) === 0x80) $start--;
        $prefix=$start>0?"…[前文已省略]\n":''; $suffix="\n…[后文已省略]";
        $remaining=substr($text,$start,self::MAX_VALUE_BYTES+4);
        $reserve=strlen(esc_html($prefix.$suffix));
        $low=0; $high=min(strlen($remaining),self::MAX_VALUE_BYTES,max(0,$budget-$reserve));
        while ($low < $high) {
            $middle=(int)ceil(($low+$high)/2);
            $cut=self::utf8_clip($remaining,$middle);
            if (strlen(esc_html($cut)) <= $budget-$reserve) $low=$middle; else $high=$middle-1;
        }
        $cut=self::utf8_clip($remaining,$low);
        return esc_html($prefix.$cut.($start+strlen($cut)<strlen($text)?$suffix:''));
    }

    private static function render_item(array $item, $budget, $open) {
        $label=self::escaped_window($item['label'],0,180);
        $start='<details class="vela-content-change"'.($open?' open':'').'><summary><b>'.esc_html($item['kind']).'</b> '.$label.'</summary><div class="vela-change-values"><div><h4>当前值</h4><pre tabindex="0"><del>';
        $middle='</del></pre></div><div><h4>恢复后</h4><pre tabindex="0"><ins>';
        $end='</ins></pre></div></div></details>';
        $available=max(0,(int)(($budget-strlen($start.$middle.$end))/2));
        $old=$item['old_exists']?Vela_Content_Bundle::json($item['old']):'（无此项）';
        $new=$item['new_exists']?Vela_Content_Bundle::json($item['new']):'（无此项）';
        $offset=max(0,self::common_prefix($old,$new)-min(96,(int)floor($available/24)));
        return $start.self::escaped_window($old,$offset,$available).$middle.self::escaped_window($new,$offset,$available).$end;
    }

    public static function render(array $old, array $new, array $sections) {
        $groups=self::groups($old,$new,$sections); if (!$groups) return '';
        $group_budget=(int)floor(self::MAX_HTML_BYTES/count($groups)); $html='';
        foreach ($groups as $group) {
            $shown=count($group['items']); $omitted=$group['total']-$shown;
            $part='<section class="vela-diff-group" data-vela-diff-group="'.esc_attr($group['key']).'"><h3>'.esc_html($group['label']).'</h3><p>共 '.$group['total'].' 项变化，显示 '.$shown.' 项。';
            if ($omitted) $part.='另有 '.$omitted.' 项未展开，请核对原始文件。';
            $part.='</p>';
            $item_budget=(int)floor(($group_budget-strlen($part)-strlen('</section>'))/$shown);
            foreach ($group['items'] as $item) $part.=self::render_item($item,$item_budget,$shown<=3);
            $html.=$part.'</section>';
        }
        return $html;
    }
}
