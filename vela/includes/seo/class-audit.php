<?php
if (!defined('ABSPATH')) exit;

/** Bounded, read-only checks of anonymous public output. No auto-repair/crawling. */
final class Vela_SEO_Audit {
    const MAX_BYTES = 1048576;
    const MAX_REQUESTS = 8;
    private $requests = 0;
    private $started = 0;

    public function __construct() {
        add_action('admin_post_vela_seo_audit', [$this, 'handle']);
        add_action('wp_ajax_vela_seo_audit_one', [$this, 'ajax']);
        add_action('admin_enqueue_scripts', [$this, 'assets']);
    }

    public function assets($hook) {
        if (strpos($hook, 'vela-seo') === false || ($_GET['tab'] ?? '') !== 'health') return;
        wp_enqueue_script('vela-seo-audit', VELA_URL . 'assets/seo-audit.js', [], VELA_VERSION, true);
    }

    private static function attr($tag, $name) {
        $opening = self::opening($tag);
        $attributes = preg_replace('~^<[a-z][a-z0-9:-]*\b~i', '', $opening);
        preg_match_all('~\s+([^\s=/>]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+)))?~', $attributes, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        foreach ($matches as $match) if (strtolower($match[1]) === strtolower($name)) return html_entity_decode($match[2] ?? $match[3] ?? $match[4] ?? '', ENT_QUOTES, 'UTF-8');
        return null;
    }

    private static function opening($tag) {
        preg_match('~^<[a-z][a-z0-9:-]*\b(?:[^\'"<>]|"[^"]*"|\'[^\']*\')*>~i', $tag, $match);
        return $match[0] ?? '';
    }

    private static function text($html) {
        return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8')));
    }

    public static function parse_html($html) {
        $data = ['titles'=>[], 'descriptions'=>[], 'canonicals'=>[], 'robots'=>[], 'social'=>[], 'schemas'=>[], 'h1'=>0, 'images'=>0, 'missing_alt'=>0, 'links'=>[], 'ids'=>[], 'head'=>false];
        if (strlen($html) > self::MAX_BYTES) return new WP_Error('large', '页面超过 1 MiB，本次未分析。');
        $pattern = '~<!--[\s\S]*?-->|<(script|style|textarea|title)\b(?:[^\'"<>]|"[^"]*"|\'[^\']*\')*>[\s\S]*?</\1\s*>|</?[a-z][a-z0-9:-]*\b(?:[^\'"<>]|"[^"]*"|\'[^\']*\')*>~i';
        if (preg_match_all($pattern, $html, $matches) === false) return new WP_Error('parse', '页面 HTML 无法分析。');
        $head = false; $closed = false;
        foreach ($matches[0] as $tag) {
            if (strpos($tag, '<!--') === 0) continue;
            if (preg_match('~^<head\b~i', $tag)) { if (!$closed) { $head = true; $data['head'] = true; } continue; }
            if (preg_match('~^</head\s*>~i', $tag)) { $head = false; $closed = true; continue; }
            if (preg_match('~^<title\b~i', $tag)) { if ($head) $data['titles'][] = self::text(preg_replace('~</title\s*>$~i', '', substr($tag, strlen(self::opening($tag))))); continue; }
            if (preg_match('~^<script\b~i', $tag)) {
                if (strtolower((string) self::attr($tag, 'type')) === 'application/ld+json') {
                    $json = preg_replace('~</script\s*>$~i', '', substr($tag, strlen(self::opening($tag))));
                    $value = json_decode($json);
                    $valid = is_object($value) || (is_array($value) && count($value) > 0 && count(array_filter($value, 'is_object')) === count($value));
                    $data['schemas'][] = json_last_error() === JSON_ERROR_NONE && $valid;
                }
                continue;
            }
            if (preg_match('~^<(?:style|textarea)\b|^</~i', $tag)) continue;
            if ($head && preg_match('~^<meta\b~i', $tag)) {
                $name = strtolower((string) (self::attr($tag, 'name') ?: self::attr($tag, 'property')));
                $content = self::attr($tag, 'content') ?? '';
                if ($name === 'description') $data['descriptions'][] = $content;
                if ($name === 'robots' || $name === 'googlebot') $data['robots'][] = $content;
                if (strpos($name, 'og:') === 0 || strpos($name, 'twitter:') === 0) $data['social'][$name][] = $content;
            }
            if ($head && preg_match('~^<link\b~i', $tag) && in_array('canonical', preg_split('/\s+/', strtolower((string) self::attr($tag,'rel'))), true)) $data['canonicals'][] = self::attr($tag,'href') ?? '';
            if ($head) continue;
            if (preg_match('~^<h1\b~i', $tag)) $data['h1']++;
            if (preg_match('~^<img\b~i', $tag)) { $data['images']++; if (self::attr($tag,'alt') === null) $data['missing_alt']++; }
            if (preg_match('~^<a\b~i', $tag)) { $href = self::attr($tag,'href'); if ($href !== null && strlen($href) <= 2048) $data['links'][] = $href; }
            $id = self::attr($tag,'id'); if ($id !== null && $id !== '') $data['ids'][] = $id;
        }
        $data['links'] = array_values(array_unique($data['links']));
        $data['head'] = $data['head'] && $closed;
        return $data;
    }

    public static function normalize_url($url) {
        $p = wp_parse_url($url);
        if (!is_array($p) || empty($p['host']) || !in_array(strtolower($p['scheme'] ?? ''), ['http','https'], true) || isset($p['user']) || isset($p['pass'])) return '';
        $port = isset($p['port']) && !((strtolower($p['scheme'])==='https' && $p['port']===443) || (strtolower($p['scheme'])==='http' && $p['port']===80)) ? ':' . $p['port'] : '';
        $path = preg_replace_callback('/%[a-f0-9]{2}/i', function($m){return strtoupper($m[0]);}, $p['path'] ?? '/');
        return strtolower($p['scheme']) . '://' . strtolower($p['host']) . $port . ($path ?: '/') . (isset($p['query']) ? '?' . $p['query'] : '');
    }

    public static function resolve_url($href, $base) {
        $href = trim(html_entity_decode($href, ENT_QUOTES, 'UTF-8'));
        if ($href === '' || preg_match('/[\x00-\x20\\\\]/', $href)) return '';
        if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $href)) return self::normalize_url($href) !== '' ? $href : '';
        $p = wp_parse_url($base); if (!$p || empty($p['host'])) return '';
        $origin = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
        if (strpos($href,'//')===0) return $p['scheme'] . ':' . $href;
        if ($href[0]==='#') return preg_replace('/#.*$/','',$base) . $href;
        if ($href[0]==='?') return $origin . ($p['path'] ?? '/') . $href;
        $path = $href[0]==='/' ? $href : preg_replace('~/[^/]*$~','/', $p['path'] ?? '/') . $href;
        $suffix = ''; $pos = strcspn($path,'?#'); if ($pos < strlen($path)) { $suffix=substr($path,$pos); $path=substr($path,0,$pos); }
        $parts=[]; foreach (explode('/',$path) as $part) { if ($part==='..') array_pop($parts); elseif ($part!=='.' && $part!=='') $parts[]=$part; }
        return $origin . '/' . implode('/',$parts) . (substr($path,-1)==='/' && $parts ? '/' : '') . $suffix;
    }

    public static function safe_url($url) {
        $p = wp_parse_url($url); $home = wp_parse_url(home_url('/'));
        if (!self::normalize_url($url) || strtolower($p['host']) !== strtolower($home['host']) || strtolower($p['scheme']) !== strtolower($home['scheme']) || ($p['port'] ?? (strtolower($p['scheme'])==='https'?443:80)) !== ($home['port'] ?? (strtolower($home['scheme'])==='https'?443:80))) return false;
        $path = rawurldecode($p['path'] ?? '/');
        if (preg_match('/%(?:2f|5c)/i', $p['path'] ?? '/')) return false;
        if (preg_match('/[\x00-\x20\\\\%]/',$path) || preg_match('~(?:^|/)\.{1,2}(?:/|$)~',$path)) return false;
        $home_path = rtrim(rawurldecode($home['path'] ?? '/'), '/');
        if ($home_path !== '' && $path !== $home_path && strpos($path, $home_path . '/') !== 0) return false;
        if (preg_match('~(?:^|/)(?:wp-admin|wp-json|cdn-cgi|wp-login\.php|wp-cron\.php|xmlrpc\.php)(?:/|$)|\.(?:php|cgi|pl|sh|exe|zip|pdf)(?:/|$)~i', $path)) return false;
        if (!empty($p['query'])) {
            parse_str($p['query'],$query);
            if (array_diff(array_keys($query), ['p','page_id','post_type'])) return false;
            foreach (['p','page_id'] as $key) if (isset($query[$key]) && (!is_scalar($query[$key]) || !ctype_digit((string)$query[$key]))) return false;
            if (isset($query['post_type']) && (!is_string($query['post_type']) || !preg_match('/^[a-z0-9_-]+$/',$query['post_type']))) return false;
        }
        return true;
    }

    private function request($url, $method, $bytes) {
        if (!$this->started) $this->started = microtime(true);
        if (!self::safe_url($url)) return new WP_Error('scope','网址不属于可检查的本站公开路径，未发出请求。');
        if ($this->requests >= self::MAX_REQUESTS || microtime(true)-$this->started > 20) return new WP_Error('budget','达到本次请求上限，剩余项目未检查。');
        $this->requests++;
        $response = wp_safe_remote_request(preg_replace('/#.*$/','',$url), ['method'=>$method, 'timeout'=>3, 'redirection'=>0, 'cookies'=>[], 'limit_response_size'=>$bytes+1]);
        if (is_wp_error($response)) return new WP_Error('network','公开请求失败或主机限制回环访问，本项未检查。');
        return $response;
    }

    private function trace($url, $method='GET', $bytes=self::MAX_BYTES) {
        $chain=[]; $seen=[];
        for ($hop=0; $hop<4; $hop++) {
            $normalized=self::normalize_url($url);
            if (isset($seen[$normalized])) return ['url'=>$url,'chain'=>$chain,'error'=>'重定向循环，未继续请求。'];
            $seen[$normalized]=true;
            $response=$this->request($url,$method,$bytes);
            if (is_wp_error($response)) return ['url'=>$url,'chain'=>$chain,'error'=>$response->get_error_message()];
            $status=(int) wp_remote_retrieve_response_code($response); $chain[]=['url'=>$url,'status'=>$status];
            if ($method==='HEAD' && $status===405) { $response=$this->request($url,'GET',16384); if (is_wp_error($response)) return ['url'=>$url,'chain'=>$chain,'error'=>$response->get_error_message()]; $status=(int)wp_remote_retrieve_response_code($response); $chain[]=['url'=>$url,'status'=>$status]; }
            if (!in_array($status,[301,302,303,307,308],true)) return ['url'=>$url,'chain'=>$chain,'response'=>$response,'status'=>$status];
            $location=wp_remote_retrieve_header($response,'location');
            if (!is_string($location) || $location==='') return ['url'=>$url,'chain'=>$chain,'error'=>'重定向缺少 Location。'];
            $next=self::resolve_url($location,$url);
            if (!$next || !self::safe_url($next)) return ['url'=>$url,'chain'=>$chain,'error'=>'重定向离开本站公开检查范围，未请求目标。'];
            $url=$next;
        }
        return ['url'=>$url,'chain'=>$chain,'error'=>'重定向超过 3 次，未继续请求。'];
    }

    private static function finding(&$report, $severity, $code, $message) {
        $report['findings'][]=compact('severity','code','message');
    }

    /** Describe detected ownership without claiming which provider emitted a tag. */
    private static function output_owner() {
        $provider=Vela_SEO_Metadata::external_provider();
        if (is_string($provider) && trim($provider)!=='') return '已检测到：' . trim($provider) . '（Vela 元数据已让位）';
        if ($provider) return '已检测到其他 SEO 提供方（扩展过滤器）；Vela 元数据已让位';
        return Vela_SEO_Metadata::active() ? 'Vela 输出已开启；未检测到已知外部提供方' : '未检测到已知提供方；当前 SEO 标签来源未确认';
    }

    private static function tag_metrics(array $data) {
        return [
            'title'=>$data['titles'][0]??'', 'title_count'=>count($data['titles']),
            'description'=>$data['descriptions'][0]??'', 'description_count'=>count($data['descriptions']),
            'canonical'=>$data['canonicals'][0]??'', 'canonical_count'=>count($data['canonicals']),
            'robots_count'=>count($data['robots']), 'social_count'=>array_sum(array_map('count',$data['social'])),
            'schema_count'=>count($data['schemas']), 'h1'=>$data['h1'],'images'=>$data['images'],
            'missing_alt'=>$data['missing_alt'],'links'=>count($data['links'])
        ];
    }

    private static function has_redirect($trace) {
        foreach ($trace['chain'] as $hop) if (in_array($hop['status'],[301,302,303,307,308],true)) return true;
        return false;
    }

    public static function xml_map($xml) {
        if (strlen($xml)>self::MAX_BYTES || preg_match('/<!DOCTYPE|<!ENTITY/i',$xml)) return new WP_Error('xml','站点地图过大或包含不支持的声明，未解析。');
        if (!function_exists('simplexml_load_string')) return new WP_Error('xml','主机缺少 SimpleXML，站点地图未解析。');
        $previous=libxml_use_internal_errors(true);
        $doc=simplexml_load_string($xml,'SimpleXMLElement',LIBXML_NONET);
        libxml_clear_errors(); libxml_use_internal_errors($previous);
        if ($doc === false || !in_array($doc->getName(),['urlset','sitemapindex'],true)) return new WP_Error('xml','响应不是有效的标准 XML 站点地图。');
        $locs=[];
        $entry = $doc->getName()==='urlset' ? 'url' : 'sitemap';
        foreach ($doc->xpath('./*[local-name()="' . $entry . '"]/*[local-name()="loc"]') as $loc) $locs[]=trim((string)$loc);
        return ['kind'=>$doc->getName(),'locs'=>$locs];
    }

    private function sitemap(&$report, $id, $expected) {
        if (!$expected) { self::finding($report,'info','sitemap_excluded','当前内容禁止索引，不要求进入站点地图；本次不抓取站点地图。'); return; }
        $settings=(array)get_option('vela_seo_settings',[]);
        $path=$settings['sitemap_path'] ?? 'wp-sitemap.xml';
        $url=is_string($path) ? self::resolve_url($path,home_url('/')) : '';
        if (!$url || !self::safe_url($url) || !preg_match('/\.xml$/i',wp_parse_url($url,PHP_URL_PATH))) { self::finding($report,'warning','sitemap_scope','站点地图路径不属于本站 XML 路径，未检查。'); return; }
        $trace=$this->trace($url);
        if (!empty($trace['error']) || ($trace['status']??0)!==200) { self::finding($report,'warning','sitemap_fetch','站点地图未成功读取，覆盖状态未确定。'); return; }
        $map=self::xml_map(wp_remote_retrieve_body($trace['response']));
        if (is_wp_error($map)) { self::finding($report,'warning','sitemap_parse',$map->get_error_message()); return; }
        $target=self::normalize_url($report['url']);
        if ($map['kind']==='urlset') {
            $found=in_array($target,array_map([__CLASS__,'normalize_url'],$map['locs']),true);
            self::finding($report,$found?'info':'warning',$found?'sitemap_found':'sitemap_missing',$found?'本页已出现在站点地图中。':'已读取的完整站点地图中没有本页。'); return;
        }
        $post=$id?get_post($id):null; $type=$post?$post->post_type:'page';$types=function_exists('get_post_types')?array_keys(get_post_types(['public'=>true],'names')):[$type];$leaves=[];$unknown=false;
        foreach($map['locs'] as $loc) {
            $path=wp_parse_url($loc,PHP_URL_PATH);
            if(!is_string($path)){$unknown=true;continue;}
            if(preg_match('~/(?:wp-sitemap-posts-' . preg_quote($type,'~') . '-[0-9]+|' . preg_quote($type,'~') . '-sitemap[0-9]*)\.xml$~i',$path))$leaves[]=$loc;
            else {
                $known=false;
                if(preg_match('~wp-sitemap-posts-([a-z0-9_-]+)-[0-9]+\.xml$~i',$path,$match))$known=in_array($match[1],$types,true);
                elseif(preg_match('~wp-sitemap-(?:taxonomies-[a-z0-9_-]+|users)-[0-9]+\.xml$~i',$path))$known=true;
                elseif(preg_match('~(?:^|/)([a-z0-9_-]+)-sitemap[0-9]*\.xml$~i',$path,$match))$known=in_array($match[1],$types,true);
                if(!$known)$unknown=true;
            }
        }
        // Recognized other WordPress sitemap types cannot contain this post type; unknown names may.
        $complete=!$unknown && count($leaves)<=2; $checked=0;
        foreach (array_slice($leaves,0,2) as $leaf) {
            $result=$this->trace($leaf);
            if (!empty($result['error']) || ($result['status']??0)!==200) { $complete=false; continue; }
            $child=self::xml_map(wp_remote_retrieve_body($result['response']));
            if (is_wp_error($child) || $child['kind']!=='urlset') { $complete=false; continue; } $checked++;
            if (in_array($target,array_map([__CLASS__,'normalize_url'],$child['locs']),true)) { self::finding($report,'info','sitemap_found','本页已出现在站点地图中。'); return; }
        }
        self::finding($report,'warning',$complete?'sitemap_missing':'sitemap_partial',$complete?'已读取索引内全部子地图，未找到本页。':'未能核对索引内全部子地图，无法判断本页是否缺失（本次成功读取 ' . $checked . ' 份，最多检查 2 份匹配类型的子地图）。');
    }

    public function audit($id=0, $include_links=true) {
        return $this->audit_url($id?get_permalink($id):home_url('/'),$id,$include_links,true);
    }

    public function trace_url($url) { $this->requests=0; $this->started=microtime(true); return $this->trace($url); }

    private function read_audit_page(&$report, $url) {
        $trace=$this->trace($url); $report['chain']=$trace['chain'];
        if (!empty($trace['error'])) { self::finding($report,'warning','http_incomplete',$trace['error']); return false; }
        if ($trace['status']!==200) { self::finding($report,'error','http_status','公开页面返回 HTTP ' . $trace['status'] . '，未分析 HTML。'); return false; }
        if (self::has_redirect($trace)) self::finding($report,'warning','redirect','规范入口发生重定向，请检查当前固定链接与跳转规则。');
        $content_type=(string)wp_remote_retrieve_header($trace['response'],'content-type');
        if ($content_type!=='' && stripos($content_type,'text/html')!==0) { self::finding($report,'warning','not_html','响应不是 HTML，本次未分析标签。'); return false; }
        $data=self::parse_html(wp_remote_retrieve_body($trace['response']));
        if (is_wp_error($data)) { self::finding($report,'warning','html_incomplete',$data->get_error_message()); return false; }
        $report['metrics']=array_merge($report['metrics'],self::tag_metrics($data));
        return [$trace,$data];
    }

    private function audit_head_tags(&$report, array $data) {
        if (!$data['head']) self::finding($report,'error','head_missing','没有找到完整文档的 head 区域。');
        foreach (['titles'=>'标题','descriptions'=>'Meta Description','canonicals'=>'Canonical'] as $key=>$label) {
            if (count($data[$key])===0 || trim($data[$key][0])==='') self::finding($report,'warning',$key.'_missing',$label . ' 缺失或为空。');
            if (count($data[$key])>1) self::finding($report,'error',$key.'_duplicate',$label . ' 出现 ' . count($data[$key]) . ' 次。');
        }
    }

    private function audit_canonical(&$report, $canonical, $trace_url) {
        if ($canonical==='') return;
        if (wp_parse_url($canonical, PHP_URL_FRAGMENT)!==null) self::finding($report,'warning','canonical_fragment','Canonical 含有片段标识 #，建议使用完整页面网址。');
        $normalized=self::normalize_url($canonical);
        if (!$normalized) { self::finding($report,'error','canonical_invalid','Canonical 须为不含账号密码的完整 HTTP / HTTPS 网址。'); return; }
        if ($normalized===self::normalize_url($trace_url)) return;
        self::finding($report,'warning','canonical_other','Canonical 指向其他网址；请确认这是有意的内容合并设置。');
        if (!self::safe_url($canonical)) { self::finding($report,'info','canonical_external','站外或特殊路径的 Canonical 目标未发出请求。'); return; }
        $target=$this->trace($canonical,'HEAD',16384);
        if (!empty($target['error'])) self::finding($report,'warning','canonical_unchecked','Canonical 目标未能完整检查。');
        elseif ($target['status']!==200 || self::has_redirect($target)) self::finding($report,'warning','canonical_target','Canonical 目标返回 HTTP ' . $target['status'] . ' 或需要重定向。');
    }

    private function audit_robots(&$report, array $data, $response, $id) {
        $header=wp_remote_retrieve_header($response,'x-robots-tag');
        $robots=implode(',',$data['robots']) . ',' . (is_array($header)?implode(',',$header):(string)$header);
        $noindex=(bool)preg_match('/\b(?:noindex|none)\b/i',$robots);
        $content_id=$id ?: Vela_SEO_Metadata::static_home_id();
        $expected=(bool)get_option('blog_public',true) && (!$content_id || get_post_meta($content_id,'_vela_noindex',true)!=='1');
        if ($noindex) self::finding($report,'info','noindex','页面实际输出禁止索引；请确认符合用途。检查不会修改该设置。');
        elseif (!$expected) self::finding($report,'error','noindex_missing','设置要求禁止索引，但实际响应未发现 noindex。');
        return [$expected,$noindex];
    }

    private function audit_content_tags(&$report, array $data) {
        if ($data['h1']===0) self::finding($report,'warning','h1_missing','没有 H1，建议确认页面主标题。');
        elseif ($data['h1']>1) self::finding($report,'warning','h1_multiple','发现多个 H1，建议确认标题层级。');
        if ($data['missing_alt']) self::finding($report,'warning','image_alt',$data['missing_alt'] . ' 张图片缺少 alt 属性；装饰图片可使用空 alt。');
        foreach ($data['schemas'] as $valid) if (!$valid) { self::finding($report,'error','schema_invalid','发现无效 JSON-LD 对象或对象数组。'); break; }
        foreach ($data['social'] as $key=>$values) if (count($values)>1 && !in_array($key,['og:image','og:image:width','og:image:height','og:image:alt'],true)) self::finding($report,'warning','social_duplicate','社交标签 ' . $key . ' 重复，请确认输出来源。');
        foreach (self::expected_social_tags() as $key) if (empty($data['social'][$key][0])) self::finding($report,'warning','social_missing','社交标签 ' . $key . ' 缺失。');
    }

    private static function expected_social_tags() {
        $settings=Vela_SEO_Metadata::settings();
        if (empty($settings['social_enabled']) || !Vela_SEO_Metadata::active()) return [];
        $tags=!empty($settings['og_enabled']) ? ['og:title','og:url'] : [];
        if (!empty($settings['twitter_enabled'])) $tags[]='twitter:card';
        return $tags;
    }

    private function audit_links(&$report, array $data, $base_url, $include_links) {
        $checked=0; $skipped=0;
        foreach ($data['links'] as $href) {
            if (strpos($href,'#')===0) {
                if ($href!=='#' && !in_array(rawurldecode(substr($href,1)),$data['ids'],true)) self::finding($report,'warning','anchor_missing','页内锚点没有对应 ID：' . substr($href,0,120));
                continue;
            }
            if (!$include_links) { $skipped++; continue; }
            $link=self::resolve_url($href,$base_url);
            if (!$link || !self::safe_url($link) || self::normalize_url($link)===self::normalize_url($base_url) || $checked>=3) { $skipped++; continue; }
            $result=$this->trace($link,'HEAD',16384); $checked++;
            $state=!empty($result['error'])?'未完成':('HTTP ' . $result['status'] . (self::has_redirect($result)?'，有重定向':''));
            $report['links'][]=['url'=>preg_replace('/#.*$/','',$link),'state'=>$state];
            if (!empty($result['error'])) self::finding($report,'warning','link_unchecked','链接未能完整检查：' . $link);
            elseif ($result['status']>=400) self::finding($report,'warning','link_broken','链接返回 HTTP ' . $result['status'] . '：' . $link);
        }
        return [$checked,$skipped];
    }

    public function audit_url($url,$id=0,$include_links=false,$include_sitemap=false) {
        $this->requests=0; $this->started=microtime(true);
        $post=$id?get_post($id):null;
        if ($id && (!$post || $post->post_status!=='publish' || !empty($post->post_password) || !is_post_type_viewable($post->post_type) || $post->post_type==='attachment' || !current_user_can('edit_post',$id))) return new WP_Error('content','只能检查可编辑、已发布且没有密码的公开内容。');
        if (!self::safe_url($url)) return new WP_Error('scope','只能检查本站公开网址。');
        $report=['id'=>$id,'url'=>$url,'time'=>current_time('mysql'),'findings'=>[],'links'=>[],'metrics'=>['seo_owner'=>self::output_owner()],'chain'=>[]];
        $page=$this->read_audit_page($report,$url);
        if ($page===false) return $report;
        list($trace,$data)=$page;
        self::audit_head_tags($report,$data);
        self::audit_canonical($report,$data['canonicals'][0]??'',$trace['url']);
        list($expected,$noindex)=$this->audit_robots($report,$data,$trace['response'],$id);
        self::audit_content_tags($report,$data);
        if ($include_sitemap) $this->sitemap($report,$id,$expected && !$noindex);
        $report['discovered_links']=$data['links'];
        $report['metrics']['noindex']=$noindex;
        list($checked,$skipped)=$this->audit_links($report,$data,$trace['url'],$include_links);
        $scope = '共发出 ' . $this->requests . ' 次匿名请求；';
        $scope .= $include_links
            ? '检查 ' . $checked . ' 个本站链接，跳过 ' . $skipped . ' 个链接。单页检查最多请求 3 个本站链接目标。'
            : '本次单页请求未检查链接目标；发现的本站公开链接由全站爬取队列继续处理。';
        self::finding($report,'info','scope',$scope . '不抓取站外链接或后台 / API 路径。');
        return $report;
    }

    private static function remember($report) {
        $key='vela_seo_audits_' . get_current_user_id(); $history=get_transient($key);
        if (!is_array($history)) $history=[];
        array_unshift($history,$report); set_transient($key,array_slice($history,0,10),DAY_IN_SECONDS);
    }

    public function handle() {
        if (!current_user_can('manage_options')) wp_die('权限不足'); check_admin_referer('vela_seo_audit');
        $value=$_POST['post_id']??0;
        $report=is_scalar($value) && ctype_digit((string)$value) ? $this->audit(absint($value),!empty($_POST['include_links'])) : new WP_Error('id','内容 ID 须为非负整数。');
        $args=['page'=>'vela-seo','tab'=>'health'];
        if (is_wp_error($report)) $args['seo_error']=rawurlencode($report->get_error_message());
        else { self::remember($report); $args['seo_audited']=1; }
        wp_safe_redirect(add_query_arg($args,admin_url('admin.php'))); exit;
    }

    public function ajax() {
        if (!current_user_can('manage_options')) wp_send_json_error(['message'=>'权限不足'],403);
        check_ajax_referer('vela_seo_audit','_wpnonce');
        $value=$_POST['post_id']??0;
        if (!is_scalar($value) || !ctype_digit((string)$value)) wp_send_json_error(['message'=>'内容 ID 须为非负整数。'],400);
        $report=$this->audit(absint($value),!empty($_POST['include_links']));
        if (is_wp_error($report)) wp_send_json_error(['message'=>$report->get_error_message()],400);
        self::remember($report); wp_send_json_success(['message'=>'检查报告已保存']);
    }

    public static function render() {
        $types=array_values(array_diff(get_post_types(['public'=>true],'names'),['attachment']));
        $ids=get_posts(['post_type'=>$types,'post_status'=>'publish','has_password'=>false,'posts_per_page'=>4,'orderby'=>'modified','order'=>'DESC','fields'=>'ids']);
        $ids=array_values(array_filter($ids,function($id){return current_user_can('edit_post',$id);}));
        $ids=array_merge([0],$ids);
        $requested_id=$_GET['post_id']??'';
        $initial_id=is_string($requested_id) && ctype_digit($requested_id) ? (int)$requested_id : 0;
        $redirect=admin_url('admin.php?page=vela-seo&tab=health&seo_audited=1');
        echo '<div class="ss-card"><div class="ss-card-header"><h2>技术 SEO 检查</h2><p>读取实际公开响应，检查 HTTP / 跳转、标题、描述、Canonical、robots、H1、图片 alt、社交标签、JSON-LD 和有限范围的 Sitemap / 本站链接。检查只生成报告，不改动页面或索引设置。</p></div><div class="ss-card-body">';
        if (isset($_GET['seo_audited'])) echo '<p role="status">检查报告已保存。</p>';
        echo '<form class="vela-seo-audit-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-ajax="' . esc_url(admin_url('admin-ajax.php')) . '" data-redirect="' . esc_url($redirect) . '" data-batch="' . esc_attr(wp_json_encode($ids)) . '"><input type="hidden" name="action" value="vela_seo_audit">'; wp_nonce_field('vela_seo_audit');
        echo '<p><label for="vela-audit-id">内容 ID（0 为首页）</label><br><input id="vela-audit-id" name="post_id" type="number" value="' . esc_attr($initial_id) . '" min="0" required></p>';
        echo '<p><label><input type="checkbox" name="include_links" value="1" checked> 同时检查最多 3 个本站链接</label></p><p style="display:flex;flex-wrap:wrap;gap:10px"><button class="ss-button ss-button-primary" type="submit">检查此页面</button><button class="ss-button vela-seo-audit-batch" type="button">依次检查首页及最近 ' . (count($ids)-1) . ' 条内容</button></p><p class="vela-seo-audit-progress" role="status" aria-live="polite"></p></form><p style="color:#64748b;font-size:12px">批量检查逐页执行并保留已完成报告，批量时不抓取页面链接。每页最多 8 次请求、每次超时 3 秒；最多跟随 3 次本站重定向。Sitemap 索引最多读取 2 份匹配类型的子地图，未完整读取时不会判定覆盖正常。当前管理员的最近 10 份报告保留 24 小时；这些是抽样检查，不代表全站健康评分。</p></div></div>';
        $history=get_transient('vela_seo_audits_' . get_current_user_id()); if (!is_array($history)) $history=[];
        foreach ($history as $report) {
            echo '<div class="ss-card" style="margin-top:20px"><div class="ss-card-header"><h3>' . esc_html($report['time']) . '</h3><p style="overflow-wrap:anywhere">' . esc_html($report['url']) . '</p></div><div class="ss-card-body">';
            self::render_metrics($report['metrics']);
            if (self::owner_summary_note($report['metrics'] ?? [])) {
                echo '<p class="vela-seo-owner-summary" role="note">标签数量是页面最终响应中的总数，不能据此归因于某一个 provider 单独输出。</p>';
            }
            echo '<ul style="padding-left:20px">';
            foreach ($report['findings'] as $finding) echo '<li style="margin-bottom:10px;overflow-wrap:anywhere"><strong>' . esc_html(['error'=>'错误','warning'=>'待检查','info'=>'说明'][$finding['severity']]) . '：</strong>' . esc_html($finding['message']) . '</li>';
            echo '</ul>';
            if (count($report['chain'])>1) { echo '<details><summary>HTTP 跳转记录</summary>'; foreach ($report['chain'] as $hop) echo '<p style="overflow-wrap:anywhere">' . (int)$hop['status'] . ' ' . esc_html($hop['url']) . '</p>'; echo '</details>'; }
            if ($report['links']) { echo '<details><summary>已检查的本站链接</summary>'; foreach ($report['links'] as $link) echo '<p style="overflow-wrap:anywhere">' . esc_html($link['state'] . ' · ' . $link['url']) . '</p>'; echo '</details>'; }
            echo '</div></div>';
        }
    }

    public static function owner_summary_note(array $metrics) {
        $owner=$metrics['seo_owner'] ?? '';
        return is_string($owner) && (strpos($owner,'Vela 元数据已让位')!==false || strpos($owner,'Vela 已让位')!==false);
    }

    private static function render_metrics(array $metrics) {
        $labels=['seo_owner'=>'检查时的 SEO 接管状态（非标签来源）','title'=>'实际标题（首个）','title_count'=>'Title 标签数',
            'description'=>'实际描述（首个）','description_count'=>'Meta Description 标签数','canonical'=>'实际 Canonical（首个）',
            'canonical_count'=>'Canonical 标签数','robots_count'=>'robots 标签数（HTML）','social_count'=>'社交标签总数',
            'schema_count'=>'JSON-LD 区块数','h1'=>'H1 数量','images'=>'图片数量','missing_alt'=>'缺少 alt',
            'links'=>'页面链接数量','noindex'=>'检测到禁止索引指令'];
        foreach ($metrics as $key=>$value) {
            if ($key==='noindex') $value=$value ? '是' : '未发现';
            echo '<p style="overflow-wrap:anywhere"><strong>' . esc_html($labels[$key] ?? $key) . '：</strong>' . esc_html($value) . '</p>';
        }
    }
}
