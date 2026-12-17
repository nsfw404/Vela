<?php
if (!defined('ABSPATH')) exit;

/** Optional factual product attributes. Blank fields never imply a policy or rating. */
final class Vela_SEO_Product_Schema {
    public static function defaults() {
        return ['product_mpn'=>'','product_gtin'=>'','product_condition'=>'','product_price_until'=>'',
            'shipping_country'=>'','shipping_rate'=>'','shipping_handling_min'=>'','shipping_handling_max'=>'',
            'shipping_transit_min'=>'','shipping_transit_max'=>'','return_country'=>'','return_category'=>'',
            'return_days'=>'','return_method'=>'','return_fees'=>'','return_shipping_fee'=>'',
            'rating_value'=>'','rating_count'=>'','review_count'=>'','reviews'=>[]];
    }
    public static function countries() {
        return explode(' ', 'AD AE AF AG AI AL AM AO AQ AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT BV BW BY BZ CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX CY CZ DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ FK FM FO FR GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HM HN HR HT HU ID IE IL IM IN IO IQ IR IS IT JE JM JO JP KE KG KH KI KM KN KP KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH MK ML MM MN MO MP MQ MR MS MT MU MV MW MX MY MZ NA NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL PM PN PR PS PT PW PY QA RE RO RS RU RW SA SB SC SD SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SY SZ TC TD TF TG TH TJ TK TL TM TN TO TR TT TV TW TZ UA UG UM US UY UZ VA VC VE VG VI VN VU WF WS YE YT ZA ZM ZW');
    }
    public static function choices() {
        return [
            'product_condition'=>[''=>'不声明','NewCondition'=>'全新','RefurbishedCondition'=>'翻新','UsedCondition'=>'二手'],
            'return_category'=>[''=>'不声明','MerchantReturnFiniteReturnWindow'=>'限定天数内可退','MerchantReturnUnlimitedWindow'=>'不限退货期限','MerchantReturnNotPermitted'=>'不接受退货'],
            'return_method'=>[''=>'不声明','ReturnByMail'=>'邮寄退货','ReturnInStore'=>'店内退货','ReturnAtKiosk'=>'自助终端退货'],
            'return_fees'=>[''=>'不声明','FreeReturn'=>'免费退货','ReturnFeesCustomerResponsibility'=>'客户自行承担运费','ReturnShippingFees'=>'商家收取退货运费']
        ];
    }
    private static function decimal($value) { return (bool) preg_match('/^[0-9]{1,12}(?:\.[0-9]{1,6})?$/', $value); }
    private static function integer($value) { return (bool) preg_match('/^[0-9]{1,6}$/', $value); }
    public static function date($value) {
        return preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/', $value, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
    }
    public static function gtin($value) {
        if (!preg_match('/^(?:[0-9]{8}|[0-9]{12}|[0-9]{13}|[0-9]{14})$/', $value)) return false;
        $sum=0; $weight=3;
        for ($i=strlen($value)-2; $i>=0; $i--) { $sum+=(int)$value[$i]*$weight; $weight=$weight===3?1:3; }
        return (10-$sum%10)%10===(int)substr($value,-1);
    }
    public static function sanitize($input, $active) {
        $v=self::defaults();
        foreach ($v as $key=>$default) {
            if ($key==='reviews') continue;
            if (array_key_exists($key,$input) && !is_string($input[$key])) return new WP_Error('product_input','产品扩展字段须为文本。');
            $v[$key]=sanitize_text_field($input[$key]??'');
            if (strlen($v[$key])>1000) return new WP_Error('product_input','产品扩展字段过长。');
        }
        foreach (self::choices() as $key=>$choices) if (!isset($choices[$v[$key]])) return new WP_Error('product_choice','请选择有效的商品状况或退货选项。');
        foreach (['shipping_country','return_country'] as $key) {
            $v[$key]=strtoupper($v[$key]);
            if ($v[$key]!=='' && !in_array($v[$key],self::countries(),true)) return new WP_Error('product_country','国家须为有效的两位 ISO 代码，例如 CN、US、GB。');
        }
        if ($v['product_gtin']!=='' && !self::gtin($v['product_gtin'])) return new WP_Error('product_gtin','GTIN 须为 8、12、13 或 14 位数字，且校验位正确。');
        if ($v['product_price_until']!=='' && !self::date($v['product_price_until'])) return new WP_Error('product_date','报价有效期须为有效日期 YYYY-MM-DD。');
        foreach (['shipping_rate','return_shipping_fee'] as $key) if ($v[$key]!=='' && !self::decimal($v[$key])) return new WP_Error('product_money','运费须为非负数字，最多 12 位整数和 6 位小数。');
        foreach (['shipping_handling_min','shipping_handling_max','shipping_transit_min','shipping_transit_max','return_days','rating_count','review_count'] as $key) {
            if ($v[$key]!=='' && !self::integer($v[$key])) return new WP_Error('product_integer','天数和次数须为最多 6 位的非负整数。');
        }
        if ($v['rating_value']!=='' && (!self::decimal($v['rating_value']) || (float)$v['rating_value']<1 || (float)$v['rating_value']>5)) return new WP_Error('product_rating','评分须在 1 至 5 之间。');
        $reviews=$input['reviews']??[];
        if (!is_array($reviews) || count($reviews)>10) return new WP_Error('product_reviews','产品评价最多 10 条。');
        foreach ($reviews as $row) {
            if (!is_array($row)) return new WP_Error('product_reviews','产品评价格式不正确。');
            $review=[];
            foreach (['author','rating','body','date'] as $key) {
                if (array_key_exists($key,$row) && !is_string($row[$key])) return new WP_Error('product_reviews','产品评价字段须为文本。');
                $review[$key]=$key==='body'?trim(wp_strip_all_tags($row[$key]??'')):sanitize_text_field($row[$key]??'');
                if (strlen($review[$key])>($key==='body'?8000:($key==='author'?100:1000))) return new WP_Error('product_reviews','评价内容过长，作者最多 100 字节，正文最多 8000 字节。');
            }
            if (implode('',$review)==='') continue;
            if ($review['rating']!=='' && (!self::decimal($review['rating']) || (float)$review['rating']<1 || (float)$review['rating']>5)) return new WP_Error('product_reviews','评价评分须在 1 至 5 之间。');
            if ($review['date']!=='' && !self::date($review['date'])) return new WP_Error('product_reviews','评价日期须为有效日期 YYYY-MM-DD。');
            if ($active && ($review['author']==='' || $review['rating']==='' || $review['body']==='')) return new WP_Error('product_reviews','每条评价须同时填写真实作者、评分和页面可见正文。');
            $v['reviews'][]=$review;
        }
        if (!$active) return $v;
        $has_offer=($input['product_price']??'')!=='' && ($input['product_currency']??'')!=='';
        $offer_keys=['product_condition','product_price_until','shipping_country','shipping_rate','shipping_handling_min','shipping_handling_max','shipping_transit_min','shipping_transit_max','return_country','return_category','return_days','return_method','return_fees','return_shipping_fee'];
        foreach ($offer_keys as $key) if ($v[$key]!=='' && !$has_offer) return new WP_Error('product_offer','商品状况、有效期、配送和退货信息需要完整的价格及货币；询价产品请留空。');
        if (($v['shipping_country']==='')!==($v['shipping_rate']==='')) return new WP_Error('product_shipping','配送国家和运费须同时填写，免运费填写 0。');
        $has_time=false;
        foreach (['handling','transit'] as $kind) {
            $min=$v['shipping_'.$kind.'_min']; $max=$v['shipping_'.$kind.'_max'];
            if (($min==='')!==($max==='') || ($min!=='' && (int)$min>(int)$max)) return new WP_Error('product_shipping','配送时效的最少和最多天数须成对填写，且最少不大于最多。');
            if ($min!=='') $has_time=true;
        }
        if ($has_time && ($v['shipping_country']==='' || $v['shipping_rate']==='' || $v['shipping_handling_min']==='' || $v['shipping_transit_min']==='')) return new WP_Error('product_shipping','配送时效须同时提供完整运费、备货天数和运输天数。');
        $return_present=false;
        foreach (['return_country','return_category','return_days','return_method','return_fees','return_shipping_fee'] as $key) if ($v[$key]!=='') $return_present=true;
        if ($return_present) {
            if ($v['return_country']==='' || $v['return_category']==='') return new WP_Error('product_return','退货政策须同时指定国家和政策类型。');
            if ($v['return_category']==='MerchantReturnFiniteReturnWindow') {
                if ($v['return_days']==='') return new WP_Error('product_return','限定期限的退货政策须填写退货天数。');
            } elseif ($v['return_days']!=='') return new WP_Error('product_return','仅限定期限的退货政策可填写退货天数。');
            if ($v['return_category']==='MerchantReturnNotPermitted' && ($v['return_method']!=='' || $v['return_fees']!=='' || $v['return_shipping_fee']!=='')) return new WP_Error('product_return','不接受退货时请清空退货方式和费用。');
            if ($v['return_fees']==='ReturnShippingFees') {
                if ($v['return_shipping_fee']==='' || (float)$v['return_shipping_fee']<=0) return new WP_Error('product_return','商家收取退货运费时须填写大于 0 的金额；免费退货请选择免费。');
            } elseif ($v['return_shipping_fee']!=='') return new WP_Error('product_return','仅商家收取退货运费时可填写金额。');
        }
        $has_rating=$v['rating_value']!=='' || $v['rating_count']!=='' || $v['review_count']!=='';
        foreach (['rating_count','review_count'] as $key) if ($v[$key]!=='' && (int)$v[$key]<1) return new WP_Error('product_rating','已填写的评分次数和评价次数须大于 0。');
        if ($has_rating && ($v['rating_value']==='' || ((int)$v['rating_count']<1 && (int)$v['review_count']<1))) return new WP_Error('product_rating','汇总评分须填写 1 至 5 的评分，及至少一项大于 0 的评分次数或评价次数。');
        if ($v['rating_count']!=='' && $v['review_count']!=='' && (int)$v['review_count']>(int)$v['rating_count']) return new WP_Error('product_rating','评价次数不能大于评分次数。');
        if ($v['reviews'] && (($v['review_count']!=='' && count($v['reviews'])>(int)$v['review_count']) || ($v['rating_count']!=='' && count($v['reviews'])>(int)$v['rating_count']))) return new WP_Error('product_rating','列出的评价数量不能大于声明的总次数。');
        return $v;
    }
    public static function extend($node, $v) {
        if ($v['product_mpn']!=='') $node['mpn']=$v['product_mpn'];
        if ($v['product_gtin']!=='') $node['gtin'.strlen($v['product_gtin'])]=$v['product_gtin'];
        if (isset($node['offers'])) {
            $currency=$node['offers']['priceCurrency'];
            if ($v['product_condition']!=='') $node['offers']['itemCondition']='https://schema.org/'.$v['product_condition'];
            if ($v['product_price_until']!=='') $node['offers']['priceValidUntil']=$v['product_price_until'];
            if ($v['shipping_country']!=='' && $v['shipping_rate']!=='') {
                $shipping=['@type'=>'OfferShippingDetails','shippingDestination'=>['@type'=>'DefinedRegion','addressCountry'=>$v['shipping_country']], 'shippingRate'=>['@type'=>'MonetaryAmount','value'=>$v['shipping_rate'],'currency'=>$currency]];
                if ($v['shipping_handling_min']!=='' && $v['shipping_handling_max']!=='' && $v['shipping_transit_min']!=='' && $v['shipping_transit_max']!=='') {
                    $shipping['deliveryTime']=['@type'=>'ShippingDeliveryTime'];
                    foreach (['handling','transit'] as $kind) $shipping['deliveryTime'][$kind.'Time']=['@type'=>'QuantitativeValue','minValue'=>(int)$v['shipping_'.$kind.'_min'],'maxValue'=>(int)$v['shipping_'.$kind.'_max'],'unitCode'=>'DAY'];
                }
                $node['offers']['shippingDetails']=$shipping;
            }
            if ($v['return_country']!=='' && $v['return_category']!=='') {
                $policy=['@type'=>'MerchantReturnPolicy','applicableCountry'=>$v['return_country'],'returnPolicyCategory'=>'https://schema.org/'.$v['return_category']];
                if ($v['return_category']==='MerchantReturnFiniteReturnWindow' && $v['return_days']!=='') $policy['merchantReturnDays']=(int)$v['return_days'];
                if ($v['return_category']!=='MerchantReturnNotPermitted') {
                    foreach (['return_method'=>'returnMethod','return_fees'=>'returnFees'] as $key=>$property) if ($v[$key]!=='') $policy[$property]='https://schema.org/'.$v[$key];
                    if ($v['return_fees']==='ReturnShippingFees' && $v['return_shipping_fee']!=='') $policy['returnShippingFeesAmount']=['@type'=>'MonetaryAmount','value'=>$v['return_shipping_fee'],'currency'=>$currency];
                }
                $node['offers']['hasMerchantReturnPolicy']=$policy;
            }
        }
        if ($v['rating_value']!=='' && ((int)$v['rating_count']>0 || (int)$v['review_count']>0)) {
            $rating=['@type'=>'AggregateRating','ratingValue'=>$v['rating_value'],'bestRating'=>5,'worstRating'=>1];
            foreach (['rating_count'=>'ratingCount','review_count'=>'reviewCount'] as $key=>$property) if ($v[$key]!=='') $rating[$property]=(int)$v[$key];
            $node['aggregateRating']=$rating;
        }
        $reviews=[];
        foreach ($v['reviews'] as $row) if ($row['author']!=='' && $row['rating']!=='' && $row['body']!=='') {
            $review=['@type'=>'Review','author'=>['@type'=>'Person','name'=>$row['author']],'reviewRating'=>['@type'=>'Rating','ratingValue'=>$row['rating'],'bestRating'=>5,'worstRating'=>1],'reviewBody'=>$row['body']];
            if ($row['date']!=='') $review['datePublished']=$row['date'];
            $reviews[]=$review;
        }
        if ($reviews) $node['review']=$reviews;
        return $node;
    }
    private static function field($key,$label,$value,$type='text') {
        $id='vela-product-'.$key;
        $countries=in_array($key,['shipping_country','return_country'],true)?' data-seo-countries="'.esc_attr(implode(' ',self::countries())).'"':'';
        echo '<p><label for="'.esc_attr($id).'">'.esc_html($label).'</label><br><input type="'.esc_attr($type).'" id="'.esc_attr($id).'" name="vela_seo_metadata['.esc_attr($key).']" value="'.esc_attr($value).'"'.$countries.' style="width:100%;box-sizing:border-box"></p>';
    }
    private static function select($key,$label,$value) {
        echo '<p><label>'.esc_html($label).'<select name="vela_seo_metadata['.esc_attr($key).']" style="width:100%">';
        foreach (self::choices()[$key] as $choice=>$text) echo '<option value="'.esc_attr($choice).'" '.selected($value,$choice,false).'>'.esc_html($text).'</option>';
        echo '</select></label></p>';
    }
    public static function render($v) {
        echo '<input type="hidden" name="vela_seo_metadata[product_config_present]" value="1"><details><summary>商品标识与报价补充</summary>';
        self::field('product_mpn','制造商部件号 MPN（选填）',$v['product_mpn']);
        self::field('product_gtin','GTIN 条码（8 / 12 / 13 / 14 位，选填）',$v['product_gtin']);
        self::select('product_condition','待售商品状况',$v['product_condition']);
        self::field('product_price_until','公开报价有效期（选填）',$v['product_price_until'],'date');
        echo '</details><details><summary>配送与退货政策</summary><p>用于当前产品的公开政策，需要完整报价。支持一项国家运费和一项国家退货政策；复杂地区、服务或季节政策使用自定义 JSON-LD。</p>';
        self::field('shipping_country','配送国家 ISO 代码（例如 CN、US、GB）',$v['shipping_country']);
        self::field('shipping_rate','运费（与报价同币种，免运费填 0）',$v['shipping_rate']);
        foreach (['shipping_handling_min'=>'备货最少天数','shipping_handling_max'=>'备货最多天数','shipping_transit_min'=>'运输最少天数','shipping_transit_max'=>'运输最多天数'] as $key=>$label) self::field($key,$label.'（时效选填，四项成组）',$v[$key]);
        self::field('return_country','退货适用国家 ISO 代码',$v['return_country']);
        self::select('return_category','退货政策类型',$v['return_category']);
        self::field('return_days','收货后可退天数（仅限期政策）',$v['return_days']);
        self::select('return_method','退货方式（选填）',$v['return_method']);
        self::select('return_fees','退货费用（选填）',$v['return_fees']);
        self::field('return_shipping_fee','商家收取的退货运费（与报价同币种）',$v['return_shipping_fee']);
        echo '</details><details><summary>真实评分与评价</summary><p>仅填写当前页面可见的真实商品评价。汇总评分使用 1–5 分制，次数必须来自真实统计；不会从下方样例自动计算汇总分。</p>';
        self::field('rating_value','汇总评分（1–5，选填）',$v['rating_value']);
        self::field('rating_count','评分总次数（含无文字评分，选填）',$v['rating_count']);
        self::field('review_count','文字评价总次数（选填）',$v['review_count']);
        echo '<div class="vela-review-rows">';
        foreach ($v['reviews'] as $index=>$row) {
            echo '<div class="vela-review-row" style="border:1px solid #dbe3ee;padding:12px;margin:12px 0">';
            foreach (['author'=>'作者姓名','rating'=>'评分（1–5）','body'=>'页面可见的评价正文','date'=>'评价日期（YYYY-MM-DD，选填）'] as $key=>$label) {
                echo '<label>'.esc_html($label);
                $name='vela_seo_metadata[reviews]['.(int)$index.']['.$key.']';
                if ($key==='body') echo '<textarea name="'.esc_attr($name).'" style="width:100%;box-sizing:border-box">'.esc_textarea($row[$key]).'</textarea>';
                else echo '<input type="'.($key==='date'?'date':'text').'" name="'.esc_attr($name).'" value="'.esc_attr($row[$key]).'" style="width:100%;box-sizing:border-box">';
                echo '</label>';
            }
            echo '<button type="button" class="button vela-review-remove">移除此评价</button></div>';
        }
        echo '</div><button type="button" class="button vela-review-add">添加真实评价</button><p class="vela-review-status" role="status"></p></details>';
    }
}
