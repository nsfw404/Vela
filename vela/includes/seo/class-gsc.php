<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/class-search-config.php';

/**
 * Google Search Console：URL Inspection（收录检查）+ Sitemap 提交。
 * 认证方式：Google Cloud 服务账号 JSON（需要 webmasters 权限范围）。
 */
final class Vela_SEO_GSC {

    const INSPECT_URL = 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect';
    const SITES_URL   = 'https://searchconsole.googleapis.com/v3/sites/';
    const SCOPE       = 'https://www.googleapis.com/auth/webmasters';

    private static $token = null;

    public static function settings() {
        $s = wp_parse_args((array) get_option('vela_seo_settings', []), Vela_SEO_Search_Config::defaults());
        return $s;
    }

    public static function enabled() {
        if (class_exists('Vela_Features') && !Vela_Features::on('search_services', true)) return false;
        $s = self::settings();
        $account=$s['gsc_service_account']??'';$site=$s['gsc_site_url']??'';
        return !empty($s['gsc_enabled']) && is_string($account) && trim($account) !== '' && is_string($site) && trim($site) !== '';
    }

    public static function service_account() {
        $s = self::settings();
        $stored = $s['gsc_service_account']??'';
        if(!is_string($stored))return null;
        if ($stored === '') return null;
        $json = Vela_Inquiry_Crypto::is_encrypted($stored)
            ? Vela_Inquiry_Crypto::decrypt($stored)
            : $stored;
        $data = json_decode((string) $json, true);
        if (is_wp_error(self::validate_account($data))) {
            return null;
        }
        return $data;
    }

    public static function validate_account($data) {
        if (!is_array($data) || !is_string($data['client_email']??null) || !filter_var($data['client_email'],FILTER_VALIDATE_EMAIL) || !is_string($data['private_key']??null) || strlen($data['private_key'])>16384 || !in_array($data['token_uri']??'', ['https://oauth2.googleapis.com/token','https://accounts.google.com/o/oauth2/token'],true)) return new WP_Error('gsc_config','服务账号须包含有效邮箱、私钥和 Google 官方 token_uri。');
        if (!function_exists('openssl_pkey_get_private') || !openssl_pkey_get_private($data['private_key'])) return new WP_Error('gsc_key','服务账号私钥无法读取，或主机缺少 OpenSSL。');
        return true;
    }

    public static function valid_site($site) {
        if (!is_string($site)) return false;
        $home=wp_parse_url(home_url('/'));
        if (strpos($site,'sc-domain:')===0) { $domain=substr($site,10);$host=strtolower($home['host']);return preg_match('/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/i',$domain) && ($host===strtolower($domain) || substr($host,-strlen($domain)-1)==='.'.strtolower($domain)); }
        $p=wp_parse_url($site);return is_array($p) && !isset($p['user']) && !isset($p['pass']) && !isset($p['query']) && !isset($p['fragment']) && ($p['scheme']??'')===($home['scheme']??'') && strtolower($p['host']??'')===strtolower($home['host']??'') && ($p['port']??null)===($home['port']??null) && strpos(rtrim($home['path']??'/','/').'/',rtrim($p['path']??'/','/').'/')===0;
    }

    public static function save_service_account($json) {
        $s = self::settings();
        $json = trim((string) $json);
        if ($json === '') {
            $s['gsc_service_account'] = '';
        } else {
            $encrypted = Vela_Inquiry_Crypto::encrypt($json);
            if (is_wp_error($encrypted) || !is_string($encrypted) || strpos($encrypted, 'v1:') !== 0) return new WP_Error('credential_encryption_failed', 'Google 凭据加密失败，原设置保留。');
            $s['gsc_service_account'] = $encrypted;
        }
        return update_option('vela_seo_settings', $s);
    }

    private static function b64url($data) {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function build_jwt($sa) {
        if (!function_exists('openssl_sign')) return new WP_Error('gsc_crypto','主机缺少 OpenSSL。');
        $now = time();
        $header = ['alg' => 'RS256', 'typ' => 'JWT'];
        $claims = [
            'iss'   => $sa['client_email'],
            'scope' => self::SCOPE,
            'aud'   => $sa['token_uri'],
            'iat'   => $now,
            'exp'   => $now + 3600,
        ];
        $input = self::b64url(wp_json_encode($header)) . '.' . self::b64url(wp_json_encode($claims));
        $key = openssl_pkey_get_private($sa['private_key']);
        if (!$key) return new WP_Error('gsc_key', '无法读取服务账号私钥，请检查 JSON 是否完整。');
        $signature = '';
        if (!openssl_sign($input, $signature, $key, 'sha256WithRSAEncryption')) {
            return new WP_Error('gsc_sign', 'JWT 签名失败，服务器可能不支持 openssl_sign。');
        }
        return $input . '.' . self::b64url($signature);
    }

    public static function access_token($force = false) {
        if (self::$token !== null && !$force) return self::$token;

        $sa = self::service_account();
        if (!$sa) return new WP_Error('gsc_config', 'Google 服务账号未配置或格式不正确。');

        $jwt = self::build_jwt($sa);
        if (is_wp_error($jwt)) return $jwt;

        $response = wp_remote_post($sa['token_uri'], [
            'timeout' => 10,
            'redirection'=>0,'limit_response_size'=>65536,
            'body'    => [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion'  => $jwt,
            ],
        ]);
        if (is_wp_error($response)) return new WP_Error('gsc_token_network','Google 授权服务连接失败。');

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);
        if($code===429)return new WP_Error('gsc_quota','Google 授权服务返回 HTTP 429，配额或请求速率已达到限制。');
        if($code===401||$code===403)return new WP_Error('gsc_auth','Google 授权服务拒绝服务账号请求，请检查账号状态与凭据。');
        if ($code !== 200 || empty($body['access_token'])) {
            return new WP_Error('gsc_token', '获取 Access Token 失败：HTTP ' . $code . '，请检查服务账号、时钟与 API 配置。');
        }

        self::$token = $body['access_token'];
        return self::$token;
    }

    /** Refresh once on 401; permission/quota errors never recurse. */
    public static function api($url,$method='GET',$payload=null) {
        $s=self::settings();if (!self::enabled() || !self::valid_site($s['gsc_site_url'])) return new WP_Error('gsc_config','请先启用并配置属于本站的 GSC 资源。');
        if(strpos($url,self::SITES_URL)!==0 && $url!==self::INSPECT_URL)return new WP_Error('gsc_scope','不支持的 Google API 地址。');
        for($attempt=0;$attempt<2;$attempt++) {
            $token=self::access_token($attempt===1);if(is_wp_error($token))return $token;
            $args=['timeout'=>10,'redirection'=>0,'limit_response_size'=>2097152,'method'=>$method,'headers'=>['Authorization'=>'Bearer '.$token,'Content-Type'=>'application/json']];
            if($payload!==null)$args['body']=wp_json_encode($payload);
            $response=wp_remote_request($url,$args);if(is_wp_error($response))return new WP_Error('gsc_network','Google API 连接失败，请检查主机网络。');
            $code=(int)wp_remote_retrieve_response_code($response);
            if($code===401 && $attempt===0)continue;
            if($code===401)return new WP_Error('gsc_auth','Google Search Console 在刷新凭据后仍拒绝访问。');
            if($code===403)return new WP_Error('gsc_permission','Google Search Console 拒绝访问，请检查资源权限与 API 启用状态。');
            if($code===429)return new WP_Error('gsc_quota','Google API 返回 HTTP 429，配额或请求速率已达到限制。');
            if($code>=500&&$code<600)return new WP_Error('gsc_service','Google API 服务暂时不可用，HTTP '.$code.'。');
            if($code<200||$code>=300)return new WP_Error('gsc_api','Google API 返回 HTTP '.$code.'，请求未成功。');
            $text=wp_remote_retrieve_body($response);if($code===204 || $text==='')return [];
            $body=json_decode($text,true);return is_array($body)?$body:new WP_Error('gsc_json','Google API 响应格式不正确。');
        }
        return new WP_Error('gsc_auth','授权刷新后仍失败。');
    }

    /**
     * 检查单个 URL 的收录状态。
     * 返回 ['state' => indexed|not_indexed|..., 'coverage' => 文本, 'detail' => 完整 JSON]
     */
    public static function inspect($url) {
        $s = self::settings();
        if(!Vela_SEO_Audit::safe_url($url))return new WP_Error('gsc_url','只能检查本站公开网址。');
        $body = self::api(self::INSPECT_URL,'POST',[
                'inspectionUrl' => $url,
                'siteUrl'       => $s['gsc_site_url'],
                'languageCode'  => 'en',
            ]);
        if(is_wp_error($body))return $body;

        $index = $body['inspectionResult']['indexStatusResult'] ?? null;
        if(!is_array($index))return new WP_Error('gsc_inspect','Google 响应缺少收录检查结果。');
        $coverage = (string) ($index['coverageState'] ?? '');
        $verdict = (string) ($index['verdict'] ?? '');

        if (stripos($coverage, 'URL is indexed') !== false || $verdict === 'PASS') {
            $state = 'indexed';
        } elseif (stripos($coverage, 'not indexed') !== false || stripos($coverage, 'excluded') !== false) {
            $state = 'not_indexed';
        } else {
            $state = 'unknown';
        }

        return [
            'state'    => $state,
            'coverage' => $coverage !== '' ? $coverage : $verdict,
            'detail'   => wp_json_encode($body, JSON_UNESCAPED_UNICODE),
        ];
    }

    /**
     * 向 GSC 重新提交站点地图，促使 Google 重新抓取。
     */
    public static function submit_sitemap() {
        if(!self::enabled())return new WP_Error('gsc_config','请先启用并配置有效的 GSC 资源与服务账号。');
        if(!get_option('blog_public',true))return new WP_Error('gsc_noindex','本站禁止索引，未提交站点地图。');
        $s = self::settings();
        $site = rawurlencode($s['gsc_site_url']);
        $sitemap=Vela_SEO_Audit::resolve_url((string)$s['sitemap_path'],home_url('/'));
        if(!$sitemap || !Vela_SEO_Audit::safe_url($sitemap) || !preg_match('/\.xml$/i',wp_parse_url($sitemap,PHP_URL_PATH)?:''))return new WP_Error('gsc_map','站点地图须为本站 XML 网址。');
        $sitemap = rawurlencode($sitemap);
        $url = self::SITES_URL . $site . '/sitemaps/' . $sitemap;

        $result=self::api($url,'PUT',(object)[]);return is_wp_error($result)?$result:true;
    }

    public static function connection_test() {
        $s=self::settings();if(!self::enabled()||!self::valid_site($s['gsc_site_url']))return new WP_Error('gsc_config','请先配置有效的 GSC 资源与服务账号。');$result=self::api(self::SITES_URL.rawurlencode($s['gsc_site_url']));
        return is_wp_error($result)?$result:(isset($result['permissionLevel'])?['permission'=>$result['permissionLevel']]:new WP_Error('gsc_permission','Google 响应未包含资源权限。'));
    }
    public static function analytics($start,$end,$dimensions=[]) {
        $s=self::settings();if(!self::enabled()||!self::valid_site($s['gsc_site_url']))return new WP_Error('gsc_config','请先配置有效的 GSC 资源与服务账号。');
        return self::api(self::SITES_URL.rawurlencode($s['gsc_site_url']).'/searchAnalytics/query','POST',['startDate'=>$start,'endDate'=>$end,'dimensions'=>$dimensions,'type'=>'web','dataState'=>'final','rowLimit'=>1000]);
    }
}
