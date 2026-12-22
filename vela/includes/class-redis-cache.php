<?php
if (!defined('ABSPATH')) exit;

/** RESP2 with a total deadline and bounded replies; no extension/drop-in needed. */
final class Vela_Redis_Connection {
    private $socket;
    private $deadline;
    private $timeout;
    const MAX_BYTES = 2097152;
    public function __construct($s) {
        if (!function_exists('stream_socket_client')) throw new RuntimeException('socket');
        $seconds=$s['timeout_ms']/1000; $this->timeout=$seconds; $this->deadline=microtime(true)+$seconds; $host=$s['host'];
        $address=$host[0]==='/'?'unix://'.$host:($s['tls']?'tls':'tcp').'://'.(strpos($host,':')!==false?'['.$host.']':$host).':'.$s['port'];
        $context=stream_context_create(['ssl'=>['verify_peer'=>true,'verify_peer_name'=>true,'peer_name'=>$host]]);
        // PHP's suppressed warning is the only portable way to distinguish DNS,
        // refused sockets and TLS failures here. Keep only a safe category: the
        // raw warning can contain the configured endpoint and must not reach UI.
        $warning='';
        set_error_handler(function($severity,$message) use (&$warning) { $warning=(string)$message; return true; });
        try { $this->socket=stream_socket_client($address,$errno,$error,$seconds,STREAM_CLIENT_CONNECT,$context); }
        finally { restore_error_handler(); }
        if (!is_resource($this->socket)) throw new RuntimeException(self::connect_failure_code((int)$errno,$warning));
        try {
            $password=Vela_Inquiry_Crypto::decrypt($s['password']);
            if ($s['password']!=='' && $password==='') throw new RuntimeException('credential');
            if ($password!=='' && $this->command($s['username']!==''?['AUTH',$s['username'],$password]:['AUTH',$password])!=='OK') throw new RuntimeException('auth');
            if ($s['database'] && $this->command(['SELECT',$s['database']])!=='OK') throw new RuntimeException('database');
        } catch (Throwable $error) { $this->close(); throw $error; }
    }
    private static function connect_failure_code($errno,$warning) {
        if (in_array($errno,[111,10061],true)) return 'connect_refused';
        if (in_array($errno,[110,10060],true)) return 'connect_timeout';
        if (in_array($errno,[101,113,10051,10065],true)) return 'connect_unreachable';
        if (preg_match('/(?:getaddrinfo|name or service not known|temporary failure in name resolution|no such host is known|nodename nor servname|no address associated with hostname|name resolution)/i',$warning)) return 'connect_dns';
        if (preg_match('/(?:connection refused|actively refused)/i',$warning)) return 'connect_refused';
        if (preg_match('/(?:connection timed out|operation timed out|timed out)/i',$warning)) return 'connect_timeout';
        if (preg_match('/(?:network is unreachable|no route to host|host is unreachable)/i',$warning)) return 'connect_unreachable';
        if (preg_match('/(?:certificate|crypto|tls|ssl|peer name|handshake)/i',$warning)) return 'connect_tls';
        if (preg_match('/(?:permission denied|operation not permitted)/i',$warning)) return 'connect_permission';
        return 'connect';
    }
    public function close() { if (is_resource($this->socket)) fclose($this->socket); $this->socket=null; }
    public function __destruct() { $this->close(); }
    private function timeout() {
        $left=$this->deadline-microtime(true);
        if ($left<=0 || !is_resource($this->socket)) throw new RuntimeException('timeout');
        stream_set_timeout($this->socket,(int)$left,max(1,(int)(($left-(int)$left)*1000000)));
    }
    public function command(array $parts) {
        $this->deadline=microtime(true)+$this->timeout;
        $this->timeout(); $wire='*'.count($parts)."\r\n";
        foreach ($parts as $part) { $part=(string)$part; $wire.='$'.strlen($part)."\r\n".$part."\r\n"; }
        if (strlen($wire)>self::MAX_BYTES+1024) throw new RuntimeException('size');
        $offset=0;
        while ($offset<strlen($wire)) { $this->timeout(); $written=@fwrite($this->socket,substr($wire,$offset)); if (!$written) throw new RuntimeException('write'); $offset+=$written; }
        $this->timeout(); $line=@fgets($this->socket,1024);
        if (!is_string($line) || substr($line,-2)!=="\r\n") throw new RuntimeException('reply');
        $kind=$line[0]; $value=substr($line,1,-2);
        if ($kind==='+') return $value;
        if ($kind===':' && preg_match('/^-?[0-9]{1,12}$/',$value)) return (int)$value;
        if ($kind==='$') {
            if ($value==='-1') return null;
            if (!ctype_digit($value) || strlen($value)>7 || (int)$value>self::MAX_BYTES) throw new RuntimeException('size');
            $length=(int)$value+2; $bytes='';
            while (strlen($bytes)<$length) { $this->timeout(); $piece=@fread($this->socket,min(65536,$length-strlen($bytes))); if ($piece===false || $piece==='') throw new RuntimeException('read'); $bytes.=$piece; }
            if (substr($bytes,-2)!=="\r\n") throw new RuntimeException('reply');
            return substr($bytes,0,-2);
        }
        // Do not expose Redis error strings or connection credentials.
        throw new RuntimeException('reply');
    }
}

final class Vela_Redis_Cache {
    const OPTION='vela_redis_cache_settings';
    private static $connection;
    private static $failed=false;
    private static $backend='wordpress';
    public function __construct() { add_action('admin_post_vela_redis_save',[$this,'save']); add_action('admin_post_vela_redis_probe',[$this,'probe']); }
    public static function defaults() { return ['enabled'=>false,'host'=>'127.0.0.1','port'=>6379,'database'=>0,'username'=>'','password'=>'','tls'=>false,'timeout_ms'=>500]; }
    public static function settings() { return wp_parse_args((array)get_option(self::OPTION,[]),self::defaults()); }
    public static function sanitize($input,$old) {
        if (!is_array($input)) return new WP_Error('redis_input','Redis 设置格式不正确。');
        $s=self::defaults();
        foreach (['host','username','password'] as $key) {
            if (isset($input[$key]) && !is_string($input[$key])) return new WP_Error('redis_input','Redis 文本字段格式不正确。');
            $s[$key]=$key==='password'?($input[$key]??''):trim($input[$key]??$s[$key]);
        }
        if (strlen($s['host'])>255 || $s['host']==='' || preg_match('/[\x00-\x20@?#\\\\]/',$s['host']) || ($s['host'][0]!=='/' && !filter_var($s['host'],FILTER_VALIDATE_IP) && !preg_match('/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/i',$s['host']))) return new WP_Error('redis_host','填写主机名、IP 或以 / 开头的 Unix socket 路径，不含 URL、密码或查询参数。');
        foreach (['port'=>[1,65535],'database'=>[0,15],'timeout_ms'=>[200,1500]] as $key=>$range) {
            $value=$input[$key]??$s[$key];
            if (!is_scalar($value) || !ctype_digit((string)$value) || strlen((string)$value)>5 || (int)$value<$range[0] || (int)$value>$range[1]) return new WP_Error('redis_number','端口 1–65535，数据库号 0–15，超时 200–1500 毫秒，均须为整数。');
            $s[$key]=(int)$value;
        }
        if (strlen($s['username'])>128 || preg_match('/[\x00-\x1f\x7f]/',$s['username']) || strlen($s['password'])>1024) return new WP_Error('redis_auth','Redis 用户名或密码格式不正确。');
        $s['enabled']=!empty($input['enabled']); $s['tls']=!empty($input['tls']);
        if ($s['host'][0]==='/' && $s['tls']) return new WP_Error('redis_tls','Unix socket 不使用 TLS。');
        if (!empty($input['clear_password'])) $s['password']='';
        elseif ($s['password']==='') {
            $s['password']=$old['password']??'';
            if (Vela_Inquiry_Crypto::is_legacy_plaintext($s['password'])) {
                $legacy = Vela_Inquiry_Crypto::decrypt($s['password']);
                $encrypted = Vela_Inquiry_Crypto::encrypt($legacy);
                if ($legacy === '' || is_wp_error($encrypted) || !is_string($encrypted) || strpos($encrypted, 'v1:') !== 0) return new WP_Error('redis_crypto','旧版 Redis 凭据迁移失败，原设置保留。');
                $s['password'] = $encrypted;
            }
            if ($s['password'] !== '' && (!is_string($s['password']) || strpos($s['password'], 'v1:') !== 0)) return new WP_Error('redis_credential_legacy','Redis 凭据格式无效，原设置保留。');
        }
        else {
            $encrypted=Vela_Inquiry_Crypto::encrypt($s['password']);
            if (is_wp_error($encrypted) || !is_string($encrypted) || strpos($encrypted,'v1:')!==0) return new WP_Error('redis_crypto','Redis 密码加密失败，原设置保留。');
            $s['password']=$encrypted;
        }
        return $s;
    }
    public static function namespace_key($key) {
        global $wpdb;
        return 'vela:html:'.substr(hash('sha256',home_url('/').'|'.($wpdb->prefix??'').'|'.(function_exists('get_current_blog_id')?get_current_blog_id():1)),0,24).':'.hash('sha256',$key);
    }
    private static function circuit_key() { return 'vela_redis_backoff_'.substr(hash('sha256',wp_json_encode(self::settings())),0,24); }
    private static function connect($probe=false) {
        if (self::$failed && !$probe) return null;
        if (!$probe && get_transient(self::circuit_key())) { self::$failed=true; return null; }
        if (self::$connection && !$probe) return self::$connection;
        $connection=new Vela_Redis_Connection(self::settings()); if (!$probe) self::$connection=$connection; return $connection;
    }
    private static function fail() {
        self::$failed=true; self::$backend='wordpress-fallback'; if (self::$connection) self::$connection->close(); self::$connection=null;
        set_transient(self::circuit_key(),1,30);
    }
    public static function get($key) {
        if (!self::settings()['enabled']) { self::$backend=function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache()?'wordpress-object-cache':'wordpress'; return get_transient($key); }
        try {
            $connection=self::connect(); if (!$connection) { self::$backend='wordpress-fallback'; return get_transient($key); }
            $raw=$connection->command(['GET',self::namespace_key($key)]); self::$backend='redis'; if ($raw===null) return false;
            $entry=json_decode($raw,true);
            return is_array($entry) && is_string($entry['html']??null) && is_int($entry['time']??null) && strlen($entry['html'])<=1048576?$entry:false;
        } catch (Throwable $error) { self::fail(); return get_transient($key); }
    }
    public static function set($key,$entry,$ttl) {
        if (!self::settings()['enabled']) return set_transient($key,$entry,$ttl);
        try {
            $connection=self::connect(); if (!$connection) { self::$backend='wordpress-fallback'; return set_transient($key,$entry,$ttl); }
            $json=wp_json_encode($entry); if (!is_string($json) || strlen($json)>Vela_Redis_Connection::MAX_BYTES) return false;
            $ok=$connection->command(['SET',self::namespace_key($key),$json,'EX',max(1,(int)$ttl)])==='OK'; self::$backend='redis'; return $ok;
        } catch (Throwable $error) { self::fail(); return set_transient($key,$entry,$ttl); }
    }
    public static function backend() { return self::$backend; }
    public static function test_connection() {
        $connection=null; $key=self::namespace_key('probe-'.wp_generate_uuid4());
        try {
            $connection=self::connect(true); if ($connection->command(['PING'])!=='PONG') throw new RuntimeException('ping');
            $value=wp_generate_uuid4();
            if ($connection->command(['SET',$key,$value,'EX',10])!=='OK' || $connection->command(['GET',$key])!==$value || $connection->command(['DEL',$key])!==1) throw new RuntimeException('readwrite');
            delete_transient(self::circuit_key()); return ['ok'=>true,'message'=>'Redis 连接、认证、数据库选择、写入、读取和临时键清理通过。'];
        } catch (Throwable $error) {
            $code=$error->getMessage();
            $hints=[
                'socket'=>'当前 PHP 未提供 socket stream 支持',
                'connect'=>'PHP 服务器无法建立 Redis TCP/TLS 连接；检查 Redis 主机、端口、DNS、防火墙及 TLS 模式',
                'connect_refused'=>'Redis 目标端口主动拒绝了 PHP 服务器的连接；检查主机/端口及 Redis 的监听地址',
                'connect_timeout'=>'连接 Redis 超时；检查主机/端口、防火墙规则及 Redis 服务是否可从 PHP 服务器访问',
                'connect_unreachable'=>'PHP 服务器到 Redis 网络不可达；检查路由、防火墙及容器/主机网络隔离',
                'connect_dns'=>'PHP 服务器无法解析 Redis 主机名；检查 DNS 与 PHP 服务器的网络配置',
                'connect_tls'=>'Redis TLS 协商或证书验证失败；核对 TLS 开关、证书链与 Redis 证书主机名',
                'connect_permission'=>'PHP 服务器无权建立 Redis 连接；检查主机出站策略与防火墙',
                'credential'=>'已保存的 Redis 凭据无法在当前站点解密；请检查站点加密盐是否保持一致',
                'auth'=>'Redis AUTH 被拒绝；检查 ACL 用户名/密码及该用户是否允许连接',
                'database'=>'Redis 数据库选择被拒绝；检查数据库编号范围与用户 SELECT 权限',
                'timeout'=>'Redis 在配置的连接/读写时限内未响应；检查网络延迟、服务负载或 ACL',
                'write'=>'Redis 写命令期间连接中断；检查服务状态、网络和写入权限',
                'read'=>'Redis 读取期间连接中断；检查服务状态与连接稳定性',
                'reply'=>'Redis 命令返回错误或 RESP 响应无效；检查 PING/SET/GET/DEL 权限及服务兼容性',
                'size'=>'Redis 响应超出客户端安全上限',
            ];
            $hint=$hints[$code]??'Redis PING 或临时键读写检查失败；检查 Redis 服务、ACL 与命令权限';
            return ['ok'=>false,'message'=>$hint.'。失败时页面继续使用 WordPress 缓存。'];
        }
        finally { if ($connection) $connection->close(); }
    }
    private function guard($action) { if (!current_user_can('manage_options')) wp_die('权限不足'); check_admin_referer($action); }
    private function finish($args) { wp_safe_redirect(add_query_arg(array_merge($args,['page'=>'vela-cache','tab'=>'redis']),admin_url('admin.php'))); exit; }
    public function save() {
        $this->guard('vela_redis_save'); $old=self::settings(); $s=self::sanitize(wp_unslash($_POST['redis']??[]),$old);
        if (is_wp_error($s)) $this->finish(['cache_error'=>$s->get_error_message()]);
        if ($s!==$old && !update_option(self::OPTION,$s,false)) $this->finish(['cache_error'=>'Redis 设置保存失败，原设置保留。']);
        Vela_Page_Cache::invalidate('redis-settings'); $this->finish(['redis_updated'=>1]);
    }
    public function probe() {
        $this->guard('vela_redis_probe'); set_transient('vela_redis_probe_'.get_current_user_id(),self::test_connection()+['time'=>current_time('mysql')],DAY_IN_SECONDS); $this->finish(['redis_probed'=>1]);
    }
    public static function render() {
        $s=self::settings();
        if (class_exists('Vela_Features')) Vela_Features::notice('redis');
        echo '<div class="ss-card"><div class="ss-card-header"><h2>Redis 缓存</h2><p>将 Vela 页面 HTML 存储在 Redis，需先启用<a href="'.esc_url(admin_url('admin.php?page=vela-cache&tab=page-cache')).'">页面缓存</a>。支持 TCP、TLS、Unix socket 和 ACL，连接失败自动回退。已有 WordPress 持久对象缓存会自动承接默认存储。</p></div><div class="ss-card-body">';
        if (isset($_GET['redis_updated'])) echo '<p role="status">Redis 设置已保存。</p>';
        $report=get_transient('vela_redis_probe_'.get_current_user_id()); if (is_array($report)) echo '<p role="status">'.esc_html($report['time'].' · '.$report['message']).'</p>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="vela_redis_save">';wp_nonce_field('vela_redis_save');
        echo '<p><label><input type="checkbox" role="switch" name="redis[enabled]" value="1" '.checked($s['enabled'],true,false).'> 用 Redis 存储 Vela 页面缓存</label></p>';
        foreach (['host'=>'Redis 主机或 Unix socket','port'=>'Redis 端口','database'=>'Redis 数据库号','username'=>'Redis ACL 用户名（选填）','timeout_ms'=>'单次连接 / 读写超时（毫秒）'] as $key=>$label) {
            $range=['port'=>[1,65535],'database'=>[0,15],'timeout_ms'=>[200,1500]][$key]??null;
            echo '<p><label for="vela-redis-'.esc_attr($key).'">'.esc_html($label).'</label><br><input id="vela-redis-'.esc_attr($key).'" type="'.($range?'number':'text').'" '.($range?'min="'.$range[0].'" max="'.$range[1].'"':'').' name="redis['.esc_attr($key).']" value="'.esc_attr($s[$key]).'" style="width:100%;max-width:420px;box-sizing:border-box"></p>';
        }
        echo '<p><label for="vela-redis-password">Redis 密码（留空保留）</label><br><input id="vela-redis-password" type="password" name="redis[password]" value="" autocomplete="new-password" style="width:100%;max-width:420px;box-sizing:border-box"></p><p>'.($s['password']!==''?'已保存加密密码。':'未保存密码。').'</p><p><label><input type="checkbox" name="redis[clear_password]" value="1"> 清除已保存 Redis 密码</label></p><p><label><input type="checkbox" role="switch" name="redis[tls]" value="1" '.checked($s['tls'],true,false).'> 使用 TLS 并验证证书</label></p><button class="ss-button ss-button-primary" type="submit">保存 Redis 设置</button></form><form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="margin-top:16px"><input type="hidden" name="action" value="vela_redis_probe">';wp_nonce_field('vela_redis_probe');
        echo '<button class="ss-button" type="submit">测试已保存的 Redis 连接</button></form><p>各站点使用独立键前缀和有效期。清理仅更换 Vela 页面缓存代次，不执行 FLUSHDB / FLUSHALL，不安装或替换 object-cache.php。连接检查使用 10 秒有效期的临时键；不会安装 Redis 服务。</p></div></div>';
    }
}
