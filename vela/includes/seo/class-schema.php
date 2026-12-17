<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/class-product-schema.php';
require_once __DIR__ . '/class-search-config.php';

/** Explicit, factual schema configuration; never infer prices/ratings/FAQ. */
final class Vela_SEO_Schema {
    public static function install() { Vela_SEO_Search_Config::install(); }
    public static function seed_defaults() { update_option('vela_seo_settings', Vela_SEO_Search_Config::defaults(), false); }
    public static function defaults() {
        return ['schema_type'=>'auto','schema_name'=>'','article_author'=>'','product_sku'=>'','product_brand'=>'','product_price'=>'','product_currency'=>'','product_availability'=>'','faq'=>[],'breadcrumbs'=>false] + Vela_SEO_Product_Schema::defaults();
    }
    public static function types() { return ['auto'=>'沿用基础 WebPage','none'=>'不生成','WebPage'=>'WebPage 页面','Article'=>'Article 文章','Product'=>'Product 产品','FAQPage'=>'FAQPage 常见问题']; }
    public static function currencies() { return ['USD','CNY','EUR','GBP','JPY','CAD','AUD','HKD','SGD','CHF','NZD','INR','KRW','AED','SAR']; }
    public static function availability() { return [''=>'不声明','InStock'=>'有货','OutOfStock'=>'缺货','PreOrder'=>'预订','BackOrder'=>'延期交货','Discontinued'=>'停产']; }
    public static function sanitize($input, $custom=false) {
        $data=self::defaults();
        foreach (['schema_type','schema_name','article_author','product_sku','product_brand','product_price','product_currency','product_availability'] as $key) {
            if (isset($input[$key]) && !is_string($input[$key])) return new WP_Error('schema_input','结构化数据字段格式不正确。');
            if (isset($input[$key])) $data[$key]=sanitize_text_field($input[$key]);
            if (strlen($data[$key])>1000) return new WP_Error('schema_input','结构化数据文本字段过长。');
        }
        if (!isset(self::types()[$data['schema_type']])) return new WP_Error('schema_type','请选择有效的结构化数据类型。');
        if ($data['product_price']!=='' && !preg_match('/^[0-9]{1,12}(?:\.[0-9]{1,6})?$/',$data['product_price'])) return new WP_Error('schema_price','产品价格须为非负数字，最多 12 位整数和 6 位小数。');
        if ($data['product_currency']!=='' && !in_array($data['product_currency'],self::currencies(),true)) return new WP_Error('schema_currency','请选择支持的产品报价货币。');
        if (!array_key_exists($data['product_availability'],self::availability())) return new WP_Error('schema_stock','请选择有效的库存状态。');
        if (!$custom && $data['schema_type']==='Product' && (($data['product_price']==='')!==($data['product_currency']===''))) return new WP_Error('schema_offer','产品报价须同时填写价格和货币；询价产品可两项都留空。');
        $faq=$input['faq']??[];
        if (!is_array($faq) || count($faq)>10) return new WP_Error('schema_faq','FAQ 最多 10 组问题和回答。');
        foreach ($faq as $row) {
            if (!is_array($row) || (isset($row['question']) && !is_string($row['question'])) || (isset($row['answer']) && !is_string($row['answer']))) return new WP_Error('schema_faq','FAQ 格式不正确。');
            $q=sanitize_text_field($row['question']??'');$a=trim(wp_strip_all_tags($row['answer']??''));
            if (strlen($q)>1000 || strlen($a)>8000) return new WP_Error('schema_faq','FAQ 问题或回答过长。');
            if ($q==='' && $a==='') continue;
            if (!$custom && $data['schema_type']==='FAQPage' && ($q==='' || $a==='')) return new WP_Error('schema_faq','每组 FAQ 须同时填写问题和回答。');
            $data['faq'][]=['question'=>$q,'answer'=>$a];
        }
        if (!$custom && $data['schema_type']==='FAQPage' && !$data['faq']) return new WP_Error('schema_faq','FAQPage 至少需要一组页面中可见的问题和回答。');
        $data['breadcrumbs']=!empty($input['breadcrumbs']);
        $product=Vela_SEO_Product_Schema::sanitize(array_replace($input,['product_price'=>$data['product_price'],'product_currency'=>$data['product_currency']]), !$custom && $data['schema_type']==='Product');
        return is_wp_error($product)?$product:array_merge($data,$product);
    }

    public static function build($context) {
        $v=$context['values'];$post=$context['post'];$url=$context['canonical'];$type=$v['schema_type'];$nodes=[];
        if (!$url) return $nodes;
        $name=$v['schema_name'] ?: ($post?get_the_title($post->ID):$context['title']);
        if ($type!=='none') {
            $actual=$type==='auto'?'WebPage':$type;
            $node=['@context'=>'https://schema.org','@type'=>$actual,'@id'=>$url.'#'.strtolower($actual),'url'=>$url];
            $node[$actual==='Article'?'headline':'name']=$name;
            if ($context['description']!=='') $node['description']=$context['description'];
            $image=$context['image'];
            if (in_array($actual,['Product','Article'],true)) $image=$v['og_image'] ?: ($post?get_the_post_thumbnail_url($post->ID,'full'):'');
            if (is_string($image) && $image!=='') $node['image']=$image;
            if ($actual==='Article') {
                if ($v['article_author']!=='') $node['author']=['@type'=>'Person','name'=>$v['article_author']];
                if ($post && function_exists('get_post_time')) {
                    $published=get_post_time('c',true,$post);$modified=get_post_modified_time('c',true,$post);
                    if ($published) $node['datePublished']=$published;
                    if ($modified) $node['dateModified']=$modified;
                }
                $node['mainEntityOfPage']=['@type'=>'WebPage','@id'=>$url];
            } elseif ($actual==='Product') {
                if ($v['product_sku']!=='') $node['sku']=$v['product_sku'];
                if ($v['product_brand']!=='') $node['brand']=['@type'=>'Brand','name'=>$v['product_brand']];
                if ($v['product_price']!=='' && $v['product_currency']!=='') {
                    $node['offers']=['@type'=>'Offer','url'=>$url,'price'=>$v['product_price'],'priceCurrency'=>$v['product_currency']];
                    if ($v['product_availability']!=='') $node['offers']['availability']='https://schema.org/'.$v['product_availability'];
                }
                $node=Vela_SEO_Product_Schema::extend($node,$v);
            } elseif ($actual==='FAQPage') {
                $node['mainEntity']=[];
                foreach ($v['faq'] as $row) if ($row['question']!=='' && $row['answer']!=='') $node['mainEntity'][]=['@type'=>'Question','name'=>$row['question'],'acceptedAnswer'=>['@type'=>'Answer','text'=>$row['answer']]];
                if (!$node['mainEntity']) $node=null;
            }
            if ($node) $nodes[]=['node'=>$node,'key'=>'schema','priority'=>$type==='auto'?'fallback':'override'];
        }
        if ($v['breadcrumbs'] && $post && function_exists('get_post_ancestors')) {
            $parents=get_post_ancestors($post);$items=[];$seen=[$post->ID=>true];$valid=count($parents)<=10;
            foreach (array_reverse($parents) as $parent_id) {
                $parent=get_post($parent_id);
                if (isset($seen[$parent_id]) || !$parent || $parent->post_status!=='publish' || !empty($parent->post_password) || (function_exists('is_post_type_viewable') && !is_post_type_viewable($parent->post_type))) { $valid=false;break; }
                $seen[$parent_id]=true;$items[]=['name'=>get_the_title($parent_id),'item'=>get_permalink($parent_id)];
            }
            if ($valid) {
                $home=home_url('/');if ($url!==$home) array_unshift($items,['name'=>get_bloginfo('name'),'item'=>$home]);
                $items[]=['name'=>get_the_title($post->ID),'item'=>$url];
                $dedup=[];foreach($items as $item) if (!isset($dedup[$item['item']])) $dedup[$item['item']]=$item;
                $list=[];foreach($dedup as $item) $list[]=['@type'=>'ListItem','position'=>count($list)+1]+$item;
                $nodes[]=['node'=>['@context'=>'https://schema.org','@type'=>'BreadcrumbList','@id'=>$url.'#breadcrumb','itemListElement'=>$list],'key'=>'breadcrumbs','priority'=>'override'];
            }
        }
        return $nodes;
    }

    private static function field($key,$label,$value,$textarea=false) {
        $id='vela-schema-'.$key;echo '<p><label for="'.esc_attr($id).'">'.esc_html($label).'</label><br>';
        if ($textarea) echo '<textarea id="'.esc_attr($id).'" name="vela_seo_metadata['.esc_attr($key).']" style="width:100%">'.esc_textarea($value).'</textarea>';
        else echo '<input id="'.esc_attr($id).'" name="vela_seo_metadata['.esc_attr($key).']" value="'.esc_attr($value).'" style="width:100%;box-sizing:border-box">';
        echo '</p>';
    }
    private static function row($index,$row) {
        echo '<div class="vela-faq-row" style="border:1px solid #dbe3ee;padding:12px;margin:12px 0"><label>问题<input name="vela_seo_metadata[faq]['.(int)$index.'][question]" value="'.esc_attr($row['question']).'" style="width:100%;box-sizing:border-box"></label><label>回答<textarea name="vela_seo_metadata[faq]['.(int)$index.'][answer]" style="width:100%;box-sizing:border-box">'.esc_textarea($row['answer']).'</textarea></label><button type="button" class="button vela-faq-remove">移除此问答</button></div>';
    }
    public static function render($v) {
        echo '<div class="vela-schema-builder"><input type="hidden" name="vela_seo_metadata[schema_config_present]" value="1"><p><label for="vela-schema-type">结构化数据类型</label><br><select id="vela-schema-type" name="vela_seo_metadata[schema_type]" style="width:100%">';
        foreach(self::types() as $key=>$label) echo '<option value="'.esc_attr($key).'" '.selected($v['schema_type'],$key,false).'>'.esc_html($label).'</option>';
        echo '</select></p>';self::field('schema_name','结构化数据名称（留空使用内容标题）',$v['schema_name']);
        echo '<div data-schema-type="Article">';self::field('article_author','文章作者姓名（选填）',$v['article_author']);echo '<p>发布时间与修改时间使用 WordPress 内容记录。</p></div>';
        echo '<div data-schema-type="Product">';self::field('product_sku','产品 SKU（选填）',$v['product_sku']);self::field('product_brand','产品品牌（选填）',$v['product_brand']);self::field('product_price','公开价格（选填，询价产品留空）',$v['product_price']);
        echo '<p><label>报价货币<select name="vela_seo_metadata[product_currency]" style="width:100%"><option value="">不填写</option>';foreach(self::currencies() as $key) echo '<option '.selected($v['product_currency'],$key,false).'>'.esc_html($key).'</option>';echo '</select></label></p><p><label>库存声明<select name="vela_seo_metadata[product_availability]" style="width:100%">';foreach(self::availability() as $key=>$label) echo '<option value="'.esc_attr($key).'" '.selected($v['product_availability'],$key,false).'>'.esc_html($label).'</option>';echo '</select></label></p><p>只填写页面公开的真实信息。价格和货币须同时填写，库存仅随完整报价输出；询价产品不要虚构报价或评价。</p>';
        Vela_SEO_Product_Schema::render($v); echo '</div>';
        echo '<div data-schema-type="FAQPage"><p>仅填写当前页面中用户可见的问答，最多 10 组；结构化数据不会自动把问答添加到正文。</p><div class="vela-faq-rows">';
        foreach($v['faq']?:[['question'=>'','answer'=>'']] as $index=>$row) self::row($index,$row);
        echo '</div><button type="button" class="button vela-faq-add">添加问答</button><p class="vela-faq-status" role="status"></p></div><p><label><input type="checkbox" name="vela_seo_metadata[breadcrumbs]" value="1" '.checked($v['breadcrumbs'],true,false).'>生成 BreadcrumbList 面包屑（首页与公开页面父级）</label></p><p>选择“沿用”时让位于手写 JSON-LD；明确选择的类型可与其他独立图谱并存。下方自定义 JSON-LD 优先，填写后不生成上述类型与面包屑。Schema 输出不保证搜索引擎展示富结果。</p></div>';
    }
}
