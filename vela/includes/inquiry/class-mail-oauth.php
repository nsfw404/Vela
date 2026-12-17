<?php
if (!defined('ABSPATH')) exit;

/** OAuth grants are kept server side, encrypted and scoped to their provider. */
final class Vela_Inquiry_Mail_OAuth {
    public function __construct() {
        add_action('admin_post_vela_mail_connect', [$this, 'connect']);
        add_action('admin_post_vela_mail_oauth', [$this, 'callback']);
        $legacy_action = Vela_Legacy_Migration::oauth_action();
        if ($legacy_action !== 'vela_mail_oauth') add_action('admin_post_' . $legacy_action, [$this, 'callback']);
        add_action('admin_post_vela_mail_disconnect', [$this, 'disconnect']);
    }

    public static function redirect_uri() {
        return admin_url('admin-post.php?action=' . Vela_Legacy_Migration::oauth_action());
    }

    public static function config($provider, array $s) {
        if ($provider === 'gmail') return ['authorize'=>'https://accounts.google.com/o/oauth2/v2/auth','token'=>'https://oauth2.googleapis.com/token','scope'=>'openid email https://www.googleapis.com/auth/gmail.send'];
        if ($provider === 'microsoft365') {
            $tenant = $s['oauth_tenant'] ?: 'common';
            if (!preg_match('/^[a-zA-Z0-9.-]+$/D', $tenant)) return new WP_Error('oauth_tenant', 'Microsoft Tenant 只能填写 Tenant ID、域名或 common。');
            $base = 'https://login.microsoftonline.com/' . rawurlencode($tenant) . '/oauth2/v2.0/';
            return ['authorize'=>$base . 'authorize','token'=>$base . 'token','scope'=>'offline_access https://graph.microsoft.com/Mail.Send https://graph.microsoft.com/User.Read'];
        }
        if ($provider === 'zoho') {
            $domains = ['us'=>'com','eu'=>'eu','in'=>'in','au'=>'com.au','jp'=>'jp','ca'=>'ca','sa'=>'sa','cn'=>'com.cn'];
            $region = $s['api_region'] ?: 'us';
            if (!isset($domains[$region])) return new WP_Error('oauth_region', '请选择 Zoho 邮箱所属数据中心。');
            $base = 'https://accounts.zoho.' . $domains[$region] . '/oauth/v2/';
            return ['authorize'=>$base . 'auth','token'=>$base . 'token','scope'=>'ZohoMail.messages.CREATE,ZohoMail.accounts.READ'];
        }
        return new WP_Error('oauth_provider', '该服务商不需要 OAuth 授权。');
    }

    private static function stored() {
        return wp_parse_args((array) get_option('vela_inquiry_settings', []), Vela_Inquiry_Schema::inquiry_defaults());
    }

    private static function guard($action) {
        if (!current_user_can(Vela_Capabilities::MANAGE)) wp_die('没有权限管理邮件连接。');
        check_admin_referer($action);
    }

    private static function finish($status, $provider = '') {
        wp_safe_redirect(admin_url('admin.php?page=vela-inquiry&tab=settings&mail_oauth=' . $status . ($provider !== '' ? '&mail_provider=' . rawurlencode($provider) : '') . '#ss-setting-mail'));
        exit;
    }

    private static function valid_client($provider, array $profile) {
        if (empty($profile['oauth_client_id']) || empty($profile['oauth_client_secret'])) return false;
        return $provider !== 'gmail' || (bool) preg_match('/^[a-zA-Z0-9._-]+\.apps\.googleusercontent\.com$/D', $profile['oauth_client_id']);
    }

    /** An operator may provision apps once in wp-config.php; secrets never enter page data. */
    private static function quick_profile($provider, array $stored) {
        if (!in_array($provider, ['gmail', 'microsoft365', 'zoho'], true)) return [];
        $apps = defined('VELA_MAIL_OAUTH_APPS') ? (array) VELA_MAIL_OAUTH_APPS : [];
        if (isset($apps[$provider]) && is_array($apps[$provider])) {
            $profile = array_intersect_key($apps[$provider], array_flip(['oauth_client_id', 'oauth_client_secret', 'oauth_tenant', 'api_region', 'oauth_account_id']));
            if (!empty($profile['oauth_client_secret'])) {
                $encrypted = Vela_Inquiry_Crypto::encrypt($profile['oauth_client_secret']);
                if (is_wp_error($encrypted) || !is_string($encrypted) || strpos($encrypted, 'v1:') !== 0) return [];
                $profile['oauth_client_secret'] = $encrypted;
            }
        } else {
            $profile = Vela_Inquiry_Mail_Settings::profiles($stored)[$provider] ?? [];
        }
        $config = self::config($provider, array_merge(Vela_Inquiry_Schema::inquiry_defaults(), $profile));
        return self::valid_client($provider, $profile) && !is_wp_error($config) ? $profile : [];
    }

    public static function quick_availability(array $stored) {
        $result = [];
        foreach (['gmail', 'microsoft365', 'zoho'] as $provider) $result[$provider] = !empty(self::quick_profile($provider, $stored));
        return $result;
    }

    private static function fingerprint(array $profile) {
        $fields = ['oauth_client_id', 'oauth_client_secret', 'oauth_tenant', 'api_region', 'oauth_account_id', 'oauth_email', 'oauth_access_token', 'oauth_refresh_token', 'oauth_expires'];
        $values = [];
        foreach ($fields as $field) $values[$field] = $profile[$field] ?? '';
        return hash('sha256', wp_json_encode($values));
    }

    public function connect() {
        self::guard('vela_mail_connect');
        if (!Vela_Inquiry_Mail_Settings::enabled()) wp_die('Vela 邮件服务商已关闭，请先在功能开关中开启。');
        $stored = self::stored();
        $provider = sanitize_key($_POST['mail_provider_choice'] ?? Vela_Inquiry_Mail_Settings::selected($stored));
        $profiles = Vela_Inquiry_Mail_Settings::profiles($stored);
        $draft = array_intersect_key($_POST, array_flip(['oauth_client_id', 'oauth_client_secret', 'oauth_tenant', 'api_region', 'oauth_account_id']));
        $draft['mail_provider_choice'] = $provider;
        if (($_POST['oauth_setup_mode'] ?? '') === 'quick') {
            $quick = self::quick_profile($provider, $stored);
            if (!$quick) self::finish('quick_unavailable', $provider);
            $draft = ['mail_provider_choice'=>$provider];
            $base = $stored;
            $base['mail_connections'] = $profiles;
            $base['mail_connections'][$provider] = array_merge($profiles[$provider] ?? [], $quick);
        } else {
            $base = $stored;
        }
        $connection = Vela_Inquiry_Mail_Settings::save($base, $draft);
        if (is_wp_error($connection)) self::finish('settings', $provider);
        $connection_secret = $connection['mail_connections'][$provider]['oauth_client_secret'] ?? ($connection['oauth_client_secret'] ?? null);
        if (is_wp_error($connection_secret) || !is_string($connection_secret) || strpos($connection_secret, 'v1:') !== 0) self::finish('encryption', $provider);
        $s = Vela_Inquiry_Mail_Settings::resolve(array_merge($stored, $connection));
        $config = self::config($provider, $s);
        if (is_wp_error($config) || !self::valid_client($provider, $s)) self::finish('settings', $provider);
        $state = wp_generate_password(48, false, false);
        $verifier = wp_generate_password(64, false, false);
        // Stage the encrypted connection, leaving active settings untouched until authorization succeeds.
        set_transient('vela_mail_oauth_' . hash('sha256', $state), ['user'=>get_current_user_id(),'provider'=>$provider,'previous'=>self::fingerprint($profiles[$provider] ?? []),'connection'=>$connection['mail_connections'][$provider],'verifier'=>$verifier], 10 * MINUTE_IN_SECONDS);
        $query = ['client_id'=>$s['oauth_client_id'],'redirect_uri'=>self::redirect_uri(),'response_type'=>'code','scope'=>$config['scope'],'state'=>$state];
        if ($provider !== 'zoho') {
            $query['code_challenge'] = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
            $query['code_challenge_method'] = 'S256';
        }
        if ($provider === 'gmail' || $provider === 'zoho') { $query['access_type'] = 'offline'; $query['prompt'] = 'consent'; }
        wp_redirect($config['authorize'] . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
        exit;
    }

    public function callback() {
        if (!current_user_can(Vela_Capabilities::MANAGE)) wp_die('没有权限管理邮件连接。');
        if (!Vela_Inquiry_Mail_Settings::enabled()) wp_die('Vela 邮件服务商已关闭，请先在功能开关中开启。');
        $state = (string) wp_unslash($_GET['state'] ?? '');
        if (!preg_match('/^[a-zA-Z0-9]{48}$/D', $state)) self::finish('state');
        $key = 'vela_mail_oauth_' . hash('sha256', $state);
        $grant = get_transient($key);
        if (!is_array($grant) || !isset($grant['user'], $grant['provider'], $grant['previous'], $grant['connection'], $grant['verifier']) || !is_array($grant['connection']) || (int) $grant['user'] !== get_current_user_id()) self::finish('state');
        delete_transient($key); // One use, including denied authorizations.
        if (!empty($_GET['error'])) self::finish('denied', $grant['provider']);
        $stored = self::stored();
        $profiles = Vela_Inquiry_Mail_Settings::profiles($stored);
        if (!hash_equals($grant['previous'], self::fingerprint($profiles[$grant['provider']] ?? []))) self::finish('settings', $grant['provider']);
        $s = array_merge(Vela_Inquiry_Schema::inquiry_defaults(), $grant['connection']);
        if ($grant['provider'] === 'zoho') {
            // Multi-DC callback values select only a fixed, known Zoho host.
            $location = (string) wp_unslash($_GET['location'] ?? '');
            $server = (string) wp_unslash($_GET['accounts-server'] ?? '');
            if ($location !== '') $s['api_region'] = $location;
            $regional = self::config('zoho', $s);
            if (is_wp_error($regional) || ($server !== '' && rtrim($server, '/') !== preg_replace('#/oauth/v2/auth$#', '', $regional['authorize']))) self::finish('settings', 'zoho');
        }
        $config = self::config($grant['provider'], $s);
        if (is_wp_error($config)) self::finish('settings', $grant['provider']);
        $code = (string) wp_unslash($_GET['code'] ?? '');
        if ($code === '') self::finish('denied', $grant['provider']);
        $body = ['grant_type'=>'authorization_code','code'=>$code,'redirect_uri'=>self::redirect_uri()];
        if ($grant['provider'] !== 'zoho') $body['code_verifier'] = $grant['verifier'];
        $token = self::request_token($config, $s, $body);
        if (is_wp_error($token) || empty($token['refresh_token'])) self::finish('token', $grant['provider']);
        $identity = self::identity($grant['provider'], $s, $token['access_token']);
        if (is_wp_error($identity)) self::finish('identity', $grant['provider']);
        // Read again after HTTP so concurrent saves or disconnections win over an old callback.
        $stored = self::stored(); $profiles = Vela_Inquiry_Mail_Settings::profiles($stored);
        if (!hash_equals($grant['previous'], self::fingerprint($profiles[$grant['provider']] ?? []))) self::finish('settings', $grant['provider']);
        $profile = array_merge($profiles[$grant['provider']] ?? [], $grant['connection'], $identity);
        if ($grant['provider'] === 'zoho') $profile['api_region'] = $s['api_region'];
        $access = Vela_Inquiry_Crypto::encrypt($token['access_token']);
        $refresh = Vela_Inquiry_Crypto::encrypt($token['refresh_token']);
        if (is_wp_error($access) || !is_string($access) || strpos($access, 'v1:') !== 0 || is_wp_error($refresh) || !is_string($refresh) || strpos($refresh, 'v1:') !== 0) self::finish('encryption', $grant['provider']);
        $profile['oauth_access_token'] = $access;
        $profile['oauth_refresh_token'] = $refresh;
        $profile['oauth_expires'] = time() + max(60, (int) ($token['expires_in'] ?? 3600));
        $profiles[$grant['provider']] = $profile;
        $stored['mail_connections'] = $profiles;
        update_option('vela_inquiry_settings', $stored, false);
        self::finish('connected', $grant['provider']);
    }

    public function disconnect() {
        self::guard('vela_mail_disconnect');
        $stored = self::stored(); $provider = Vela_Inquiry_Mail_Settings::selected($stored);
        $profiles = Vela_Inquiry_Mail_Settings::profiles($stored);
        unset($profiles[$provider]['oauth_access_token'], $profiles[$provider]['oauth_refresh_token'], $profiles[$provider]['oauth_expires'], $profiles[$provider]['oauth_email']);
        $stored['mail_connections'] = $profiles;
        update_option('vela_inquiry_settings', $stored, false);
        self::finish('disconnected');
    }

    private static function request_token(array $config, array $s, array $body) {
        $body['client_id'] = $s['oauth_client_id'];
        $body['client_secret'] = Vela_Inquiry_Crypto::decrypt($s['oauth_client_secret']);
        $response = wp_remote_post($config['token'], ['timeout'=>20,'redirection'=>0,'body'=>$body]);
        if (is_wp_error($response)) return new WP_Error('oauth_network', '授权服务连接失败，请稍后重试。');
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (wp_remote_retrieve_response_code($response) !== 200 || !is_array($data) || empty($data['access_token'])) return new WP_Error('oauth_token', '授权凭据失效或应用配置有误，请检查 Client Secret、回调地址并重新连接账号。');
        return $data;
    }

    /** Read the authorized mailbox; users never need to enter a provider account ID. */
    public static function identity($provider, array $s, $access_token) {
        $headers = ['Authorization'=>'Bearer ' . $access_token, 'Accept'=>'application/json'];
        if ($provider === 'gmail') $url = 'https://openidconnect.googleapis.com/v1/userinfo';
        elseif ($provider === 'microsoft365') $url = 'https://graph.microsoft.com/v1.0/me?$select=mail,userPrincipalName';
        elseif ($provider === 'zoho') {
            $config = self::config('zoho', $s);
            if (is_wp_error($config)) return $config;
            $url = str_replace('https://accounts.', 'https://mail.', preg_replace('#/oauth/v2/auth$#', '/api/accounts', $config['authorize']));
            $headers['Authorization'] = 'Zoho-oauthtoken ' . $access_token;
        } else return new WP_Error('oauth_provider', '无法读取该服务商的邮箱。');
        $response = wp_remote_get($url, ['headers'=>$headers, 'timeout'=>20, 'redirection'=>0]);
        if (is_wp_error($response)) return new WP_Error('oauth_identity', '无法读取已授权邮箱，请稍后重新连接。');
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (wp_remote_retrieve_response_code($response) !== 200 || !is_array($data)) return new WP_Error('oauth_identity', '请重新连接邮箱并同意读取邮箱地址的权限。');
        if ($provider === 'gmail') $email = ($data['email_verified'] ?? false) === true ? ($data['email'] ?? '') : '';
        elseif ($provider === 'microsoft365') $email = is_email($data['mail'] ?? '') ? $data['mail'] : ($data['userPrincipalName'] ?? '');
        else {
            foreach (($data['data'] ?? []) as $account) {
                if (($account['type'] ?? '') !== 'ZOHO_ACCOUNT' || empty($account['enabled']) || !preg_match('/^[0-9]+$/D', (string) ($account['accountId'] ?? ''))) continue;
                $email = $account['primaryEmailAddress'] ?? $account['mailboxAddress'] ?? '';
                if (is_email($email)) return ['oauth_email'=>sanitize_email($email), 'oauth_account_id'=>(string) $account['accountId']];
            }
            return new WP_Error('oauth_identity', '未找到可发信的 Zoho 邮箱，请重新连接并同意读取邮箱账号信息。');
        }
        return is_email($email) ? ['oauth_email'=>sanitize_email($email)] : new WP_Error('oauth_identity', '服务商未返回有效的邮箱地址，请重新连接。');
    }

    public static function discover_identity($provider, array $s, $access_token) {
        $identity = self::identity($provider, $s, $access_token);
        if (is_wp_error($identity)) return $identity;
        $stored = self::stored(); $profiles = Vela_Inquiry_Mail_Settings::profiles($stored);
        $profile = $profiles[$provider] ?? [];
        if (!hash_equals(self::fingerprint($s), self::fingerprint(array_merge(Vela_Inquiry_Schema::inquiry_defaults(), $profile)))) return new WP_Error('oauth_settings_changed', '邮件连接已修改，请重试。');
        $profiles[$provider] = array_merge($profile, $identity);
        $stored['mail_connections'] = $profiles;
        update_option('vela_inquiry_settings', $stored, false);
        return $identity;
    }

    private static function persist($provider, array $token, array $expected) {
        // Re-read so an in-flight refresh cannot overwrite unrelated settings edits.
        $stored = self::stored(); $profiles = Vela_Inquiry_Mail_Settings::profiles($stored);
        $profile = $profiles[$provider] ?? [];
        foreach (['oauth_client_id','oauth_client_secret','oauth_tenant','api_region'] as $name) {
            if (($profile[$name] ?? '') !== ($expected[$name] ?? '')) return new WP_Error('oauth_settings_changed', '授权期间应用配置已修改，请重新连接账号。');
        }
        $access = Vela_Inquiry_Crypto::encrypt($token['access_token']);
        if (is_wp_error($access) || !is_string($access) || strpos($access, 'v1:') !== 0) return new WP_Error('credential_encryption_failed', '授权凭据加密失败，请稍后重试。');
        $refresh = null;
        if (!empty($token['refresh_token'])) {
            $refresh = Vela_Inquiry_Crypto::encrypt($token['refresh_token']);
            if (is_wp_error($refresh) || !is_string($refresh) || strpos($refresh, 'v1:') !== 0) return new WP_Error('credential_encryption_failed', '授权凭据加密失败，请稍后重试。');
        }
        $profiles[$provider]['oauth_access_token'] = $access;
        if ($refresh !== null) $profiles[$provider]['oauth_refresh_token'] = $refresh;
        $profiles[$provider]['oauth_expires'] = time() + max(60, (int) ($token['expires_in'] ?? 3600));
        $stored['mail_connections'] = $profiles;
        update_option('vela_inquiry_settings', $stored, false);
        return true;
    }

    public static function access_token($provider, array $s) {
        if (empty($s['oauth_refresh_token'])) return new WP_Error('oauth_not_connected', '请点击“登录邮箱并授权”或填写应用信息后点击“连接账号”，完成授权后保存设置。');
        if (!empty($s['oauth_access_token']) && (int) ($s['oauth_expires'] ?? 0) > time() + 60) return Vela_Inquiry_Crypto::decrypt($s['oauth_access_token']);
        $config = self::config($provider, $s);
        if (is_wp_error($config)) return $config;
        $token = self::request_token($config, $s, ['grant_type'=>'refresh_token','refresh_token'=>Vela_Inquiry_Crypto::decrypt($s['oauth_refresh_token'])]);
        if (is_wp_error($token)) return $token;
        $saved = self::persist($provider, $token, $s);
        if (is_wp_error($saved)) return $saved;
        return $token['access_token'];
    }
}
