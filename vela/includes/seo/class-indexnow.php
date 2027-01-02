<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/class-search-config.php';

/**
 * IndexNow 协议：向 Bing / Yandex / Seznam 等搜索引擎批量提交 URL。
 * 协议要求在站点根目录托管 {key}.txt，本类通过 init 钩子动态输出。
 */
final class Vela_SEO_IndexNow {

    public static function settings() {
        return wp_parse_args((array) get_option('vela_seo_settings', []), Vela_SEO_Search_Config::defaults());
    }

    public static function endpoints() { return ['https://api.indexnow.org/indexnow','https://www.bing.com/indexnow','https://yandex.com/indexnow']; }
    public static function eligible_urls(array $urls) {
        if(!get_option('blog_public',true))return [];
        $settings=self::settings();$types=is_array($settings['post_types']??null)?$settings['post_types']:['post','page'];$types=array_values(array_diff($types,['attachment']));if(!$types)return [];$out=[];
        foreach($urls as $url) {
            if(!is_string($url)||!Vela_SEO_Audit::safe_url($url))continue;
            $id=url_to_postid($url);$post=$id?get_post($id):null;
            if(!$post||!in_array($post->post_type,$types,true)||$post->post_type==='attachment'||$post->post_status!=='publish'||!empty($post->post_password)||!is_post_type_viewable($post->post_type)||get_post_meta($id,'_vela_noindex',true)==='1'||Vela_SEO_Audit::normalize_url(get_permalink($id))!==Vela_SEO_Audit::normalize_url($url))continue;
            $out[Vela_SEO_Audit::normalize_url($url)]=$url;
        }
        return array_values($out);
    }

    public static function enabled() {
        if (class_exists('Vela_Features') && !Vela_Features::on('search_services', true)) return false;
        $s = self::settings();
        $key=$s['indexnow_key']??'';
        return !empty($s['indexnow_enabled']) && is_string($key) && preg_match('/^[a-zA-Z0-9-]{8,128}$/',$key)===1;
    }

    public static function key() {
        $s = self::settings();
        return is_string($s['indexnow_key']??null)?$s['indexnow_key']:'';
    }

    public static function ensure_key() {
        $s = self::settings();
        if (!is_string($s['indexnow_key']??null)||preg_match('/^[a-zA-Z0-9-]{8,128}$/',$s['indexnow_key'])!==1) {
            $s['indexnow_key'] = wp_generate_password(32, false, false);
            if(!update_option('vela_seo_settings', $s))return new WP_Error('indexnow_key_save','IndexNow Key 未能保存，请检查数据库后重试。');
        }
        return $s['indexnow_key'];
    }

    public static function regenerate_key() {
        $s = self::settings();
        $s['indexnow_key'] = wp_generate_password(32, false, false);
        if(!update_option('vela_seo_settings', $s))return new WP_Error('indexnow_key_save','IndexNow Key 保存失败，旧 Key 保持有效。');
        return $s['indexnow_key'];
    }

    /**
     * 在站点根目录响应 {key}.txt。
     */
    public static function maybe_serve_key() {
        if (!self::enabled()) return;
        $key = self::key();
        if ($key === '') return;
        $request = isset($_SERVER['REQUEST_URI']) ? parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH) : '';
        $request = rawurldecode((string) $request);
        $request = '/' . ltrim($request, '/');
        $expected = rawurldecode(wp_parse_url(home_url('/'.$key.'.txt'),PHP_URL_PATH));
        if ($request !== $expected) return;

        header('Content-Type: text/plain; charset=utf-8');
        echo esc_html($key);
        exit;
    }

    /**
     * 批量提交 URL（IndexNow 单次最多 10000 条，本插件分批每 500 条）。
     */
    public static function submit(array $urls) {
        if (!self::enabled()) {
            return new WP_Error('indexnow_config', 'IndexNow 未启用或未生成 Key。');
        }
        $urls = self::eligible_urls($urls);
        if (!$urls) {
            return new WP_Error('indexnow_empty', '没有可提交的 URL。');
        }

        $s = self::settings();
        if(!in_array($s['indexnow_endpoint'],self::endpoints(),true))return new WP_Error('indexnow_endpoint','请选择支持的官方 IndexNow 端点。');
        $host = wp_parse_url(home_url(), PHP_URL_HOST);
        $key = self::key();
        $key_location = home_url('/' . $key . '.txt');
        $total_ok = 0;
        $last_error = '';
        $submitted_urls=[];

        foreach (array_chunk($urls, 500) as $batch) {
            $response = wp_remote_post($s['indexnow_endpoint'], [
                'timeout' => 30,
                'redirection'=>0,'limit_response_size'=>16384,
                'headers' => ['Content-Type' => 'application/json; charset=utf-8'],
                'body'    => wp_json_encode([
                    'host'        => $host,
                    'key'         => $key,
                    'keyLocation' => $key_location,
                    'urlList'     => $batch,
                ]),
            ]);
            if (is_wp_error($response)) {
                $last_error = '服务连接失败。';
                continue;
            }
            $code = (int) wp_remote_retrieve_response_code($response);
            if ($code === 200 || $code === 202) {
                $total_ok += count($batch);
                $submitted_urls=array_merge($submitted_urls,$batch);
            } else {
                $last_error = 'HTTP ' . $code;
            }
        }

        if ($total_ok === 0) {
            return new WP_Error('indexnow_failed', 'IndexNow 提交失败：' . $last_error);
        }
        return ['submitted' => $total_ok, 'submitted_urls'=>$submitted_urls, 'error' => $last_error];
    }

    public static function diagnose() {
        $key=self::key();if(!preg_match('/^[a-zA-Z0-9-]{8,128}$/',$key))return new WP_Error('indexnow_key','尚未生成有效 IndexNow Key。');
        $response=wp_safe_remote_get(home_url('/'.$key.'.txt'),['timeout'=>5,'redirection'=>0,'cookies'=>[],'limit_response_size'=>256]);
        if(is_wp_error($response)||(int)wp_remote_retrieve_response_code($response)!==200||trim(wp_remote_retrieve_body($response))!==$key)return new WP_Error('indexnow_key','IndexNow 验证文件未通过匿名读取检查，请检查路由与主机缓存。');
        return true;
    }
}
