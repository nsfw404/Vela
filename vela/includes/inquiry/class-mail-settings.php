<?php
if (!defined('ABSPATH')) exit;

/** Provider settings, shared by the form, validation and delivery. */
final class Vela_Inquiry_Mail_Settings {
    const ENABLED_OPTION = 'vela_mail_provider_enabled';

    public static function enabled() {
        if (class_exists('Vela_Features')) return Vela_Features::on('mail_provider');
        // Existing connections keep working until the administrator explicitly disables them.
        return (bool) get_option(self::ENABLED_OPTION, true);
    }

    /** Detect active mail plugins, including network and must-use activations. */
    public static function detected_plugins() {
        $known = [
            'wp-mail-smtp'=>'WP Mail SMTP', 'wp-mail-smtp-pro'=>'WP Mail SMTP Pro',
            'fluent-smtp'=>'FluentSMTP', 'post-smtp'=>'Post SMTP',
            'easy-wp-smtp'=>'Easy WP SMTP', 'smtp-mailer'=>'SMTP Mailer',
            'wp-smtp'=>'WP SMTP', 'suremails'=>'SureMail', 'sure-mails'=>'SureMail',
            'wp-offload-ses'=>'WP Offload SES', 'amazon-ses'=>'Amazon SES',
            'mailgun'=>'Mailgun', 'sendgrid-email-delivery-simplified'=>'SendGrid',
            'mailin'=>'Brevo', 'wp-ses'=>'WP SES',
        ];
        $active = (array) get_option('active_plugins', []);
        if (function_exists('get_site_option')) $active = array_merge($active, array_keys((array) get_site_option('active_sitewide_plugins', [])));
        if (function_exists('wp_get_mu_plugins')) $active = array_merge($active, array_map('basename', wp_get_mu_plugins()));
        $detected = [];
        foreach ($active as $file) {
            if (!is_string($file)) continue;
            $slug = strpos($file, '/') === false ? basename($file, '.php') : explode('/', $file)[0];
            if (isset($known[$slug])) $detected[$slug] = $known[$slug];
        }
        return array_values(array_unique($detected));
    }

    public static function fields() {
        return ['api_key','api_endpoint','api_domain','api_region','api_channel','api_secret','oauth_client_id','oauth_client_secret','oauth_tenant','oauth_account_id','smtp_host','smtp_port','smtp_secure','smtp_username','smtp_password'];
    }

    public static function secrets() {
        return ['api_key','api_secret','oauth_client_secret','smtp_password'];
    }

    private static function stored_credentials() {
        return array_merge(self::secrets(), ['oauth_access_token','oauth_refresh_token']);
    }

    public static function selected(array $s) {
        if (!empty($s['mail_provider'])) return $s['mail_provider'];
        return ($s['mail_transport'] ?? 'smtp') === 'api' ? ($s['api_provider'] ?? 'brevo') : (!empty($s['smtp_host']) ? 'other_smtp' : 'default');
    }

    public static function profiles(array $s) {
        $profiles = (array) ($s['mail_connections'] ?? []);
        $selected = self::selected($s);
        if (!isset($profiles[$selected])) $profiles[$selected] = array_intersect_key($s, array_flip(self::fields()));
        return $profiles;
    }

    public static function resolve(array $s) {
        $selected = self::selected($s);
        if (isset($s['mail_connections'][$selected])) {
            foreach (['oauth_access_token','oauth_refresh_token','oauth_expires','oauth_email'] as $field) unset($s[$field]);
            $s = array_merge($s, $s['mail_connections'][$selected]);
        }
        $s['mail_transport'] = $selected === 'default' ? 'default' : ($selected === 'other_smtp' ? 'smtp' : 'api');
        if ($s['mail_transport'] === 'api') $s['api_provider'] = $selected;
        return $s;
    }

    public static function sender_email(array $s) {
        $provider = self::selected($s);
        if (in_array($provider, ['gmail','microsoft365','zoho'], true)) return is_email($s['oauth_email'] ?? '') ? $s['oauth_email'] : '';
        if ($provider === 'other_smtp' && is_email($s['smtp_username'] ?? '')) return $s['smtp_username'];
        return is_email($s['from_email'] ?? '') ? $s['from_email'] : '';
    }

    /** Save only the selected connection. Hidden inputs never overwrite another provider. */
    public static function save(array $old, array $post) {
        $choice = sanitize_key($post['mail_provider_choice'] ?? self::selected($old));
        if (!isset(self::providers()[$choice])) return new WP_Error('mail_provider_invalid', '请选择有效的邮件服务商。');
        $profiles = self::profiles($old);
        $clear = !empty($post['mail_clear_credentials']);
        $connection = self::save_connection($choice, $profiles[$choice] ?? [], $post, $clear);
        if (is_wp_error($connection)) return $connection;
        // API keys can cover several senders, so retain the chosen identity per provider.
        if (!in_array($choice, ['default','other_smtp','gmail','microsoft365','zoho'], true) && isset($post['from_email'])) $connection['from_email'] = sanitize_email(wp_unslash($post['from_email']));
        if ($clear) $connection = self::clear_connection_credentials($connection);
        $oauth_changed = self::oauth_configuration_changed($profiles[$choice] ?? [], $connection);
        // Apply explicit replacement/removal before attempting legacy migration.
        // Clearing one connection must work without crypto and leave hidden profiles intact.
        $profiles[$choice] = $connection;
        if (!$clear) {
            $migration = self::migrate_legacy_credentials($profiles);
            if (is_wp_error($migration)) return $migration;
            $profiles = $migration;
            $connection = $profiles[$choice];
        }
        $format_error = self::credential_format_error($connection);
        if ($format_error) return $format_error;
        $provider_error = self::provider_configuration_error($choice, $connection);
        if ($provider_error) return $provider_error;
        // Changing an OAuth app invalidates the old grant; never keep a token for a different app.
        if ($oauth_changed) {
            $connection = self::clear_oauth_grant($connection);
        }
        if ($clear) $connection = self::clear_oauth_grant($connection);
        $profiles[$choice] = $connection;
        return array_merge($connection, ['mail_provider'=>$choice, 'mail_connections'=>$profiles, 'mail_transport'=>$choice === 'default' ? 'default' : ($choice === 'other_smtp' ? 'smtp' : 'api'), 'api_provider'=>($choice === 'default' || $choice === 'other_smtp') ? ($old['api_provider'] ?? 'brevo') : $choice]);
    }

    private static function save_connection($choice, array $stored, array $post, $clear) {
        $defaults = array_intersect_key(Vela_Inquiry_Schema::inquiry_defaults(), array_flip(self::fields()));
        $connection = array_merge($defaults, $stored);
        $fields = self::editable_fields($choice);
        foreach ($fields as $name) {
            $input = $name === 'api_key' ? 'mail_api_key' : $name;
            if (!isset($post[$input])) continue;
            $value = (string) wp_unslash($post[$input]);
            if (in_array($name, self::secrets(), true)) {
                if ($clear || $value === '') continue;
                $encrypted = Vela_Inquiry_Crypto::encrypt(trim($value));
                if (is_wp_error($encrypted) || !is_string($encrypted) || strpos($encrypted, 'v1:') !== 0) return new WP_Error('credential_encryption_failed', '无法安全保存邮件凭据；旧凭据和其他设置均未改动。');
                $connection[$name] = $encrypted;
                continue;
            }
            $connection[$name] = $name === 'api_endpoint' ? esc_url_raw($value) : sanitize_text_field($value);
        }
        return $connection;
    }

    private static function editable_fields($choice) {
        if ($choice === 'default') return [];
        if ($choice === 'other_smtp') return ['smtp_host','smtp_port','smtp_secure','smtp_username','smtp_password'];
        return ['api_key','api_endpoint','api_domain','api_region','api_channel','api_secret','oauth_client_id','oauth_client_secret','oauth_tenant','oauth_account_id'];
    }

    private static function clear_connection_credentials(array $connection) {
        foreach (self::stored_credentials() as $name) $connection[$name] = '';
        return $connection;
    }

    private static function oauth_configuration_changed(array $old, array $connection) {
        foreach (['oauth_client_id','oauth_client_secret','oauth_tenant','api_region'] as $name) {
            if (($old[$name] ?? '') !== ($connection[$name] ?? '')) return true;
        }
        return false;
    }

    private static function migrate_legacy_credentials(array $profiles) {
        foreach ($profiles as $provider_id => $profile) {
            if (!is_array($profile)) continue;
            foreach (self::stored_credentials() as $secret_name) {
                $legacy = $profile[$secret_name] ?? '';
                if (!Vela_Inquiry_Crypto::is_legacy_plaintext($legacy)) continue;
                $plain = Vela_Inquiry_Crypto::decrypt($legacy);
                $encrypted = Vela_Inquiry_Crypto::encrypt($plain);
                if ($plain === '' || is_wp_error($encrypted) || !is_string($encrypted) || strpos($encrypted, 'v1:') !== 0) return new WP_Error('credential_encryption_failed', '旧版邮件凭据无法安全迁移；原设置未改动。');
                $profiles[$provider_id][$secret_name] = $encrypted;
            }
        }
        return $profiles;
    }

    private static function credential_format_error(array $connection) {
        foreach (self::stored_credentials() as $name) {
            if (!empty($connection[$name]) && (!is_string($connection[$name]) || strpos($connection[$name], 'v1:') !== 0)) return new WP_Error('credential_format', '邮件凭据格式无效；设置未保存。');
        }
        return null;
    }

    private static function provider_configuration_error($choice, array &$connection) {
        if ($choice === 'other_smtp') {
            $connection['smtp_port'] = (int) $connection['smtp_port'];
            if (!in_array($connection['smtp_secure'], ['none','ssl','tls'], true)) return new WP_Error('smtp_secure_invalid', '请选择有效的 SMTP 加密方式。');
            $error = Vela_Inquiry_Mailer::smtp_configuration_error($connection['smtp_port'], $connection['smtp_secure']);
            if ($error !== '') return new WP_Error('smtp_settings_invalid', $error);
            if ($connection['smtp_host'] !== '' && !preg_match('/^[a-zA-Z0-9.-]+$/D', $connection['smtp_host'])) return new WP_Error('smtp_host_invalid', 'SMTP 主机只填写主机名，不包含协议、端口或路径。');
            return null;
        }
        if ($choice !== 'default' && $connection['api_endpoint'] !== '') {
            $url = wp_parse_url($connection['api_endpoint']);
            if (!$url || ($url['scheme'] ?? '') !== 'https' || empty($url['host']) || isset($url['user']) || isset($url['pass'])) return new WP_Error('mail_endpoint_invalid', '邮件 API 地址必须是 HTTPS，且不能包含用户名或密码。');
        }
        return null;
    }

    private static function clear_oauth_grant(array $connection) {
        unset($connection['oauth_access_token'], $connection['oauth_refresh_token'], $connection['oauth_expires'], $connection['oauth_email']);
        return $connection;
    }

    /** Public form data deliberately excludes encrypted and plaintext credentials. */
    public static function public_profiles(array $s) {
        $result = [];
        foreach (self::profiles($s) as $id => $profile) {
            $result[$id] = array_intersect_key($profile, array_flip(array_diff(self::fields(), self::secrets())));
            foreach (self::secrets() as $name) $result[$id][$name . '_saved'] = !empty($profile[$name]);
            $result[$id]['oauth_connected'] = !empty($profile['oauth_refresh_token']);
            $result[$id]['oauth_email'] = $profile['oauth_email'] ?? '';
            $result[$id]['from_email'] = $profile['from_email'] ?? ($id === self::selected($s) ? ($s['from_email'] ?? '') : '');
        }
        return $result;
    }

    public static function providers() {
        $items = [
            'default'=>['默认（无）',null,'default','使用 WordPress 当前邮件通道；已配置 WP Mail SMTP 时可直接使用。','https://wpmailsmtp.com/docs/a-complete-guide-to-wp-mail-smtp-mailers/', ['若已安装 WP Mail SMTP，先在它的设置向导中完成连接。','选择“默认（无）”并保存，本插件通过 wp_mail() 发送询盘通知。','未安装邮件插件时使用主机默认邮件服务；需向主机商确认是否支持发送。']],
            'sendlayer'=>['SendLayer','sendlayer','api','域名验证后使用 API Key 发送。','https://wpmailsmtp.com/docs/how-to-set-up-the-sendlayer-mailer-in-wp-mail-smtp/', ['注册 SendLayer，添加用于发信的域名。','在域名 DNS 中添加 SendLayer 提供的记录，回到服务商后台确认域名已验证。','打开 Settings → API Keys，创建并复制 API Key，填入下方。']],
            'smtpcom'=>['SMTP.com','smtpcom','api','需要 API Key 和 Sender Name。','https://wpmailsmtp.com/docs/how-to-set-up-the-smtp-com-mailer-in-wp-mail-smtp/', ['创建 SMTP.com 账号并完成账号审核。','按 onboarding 门户添加域名的 SPF / DKIM，确认验证通过。','在 API 页面复制 Key；在 Senders 页面复制 Name，填入“Sender Name”。']],
            'brevo'=>['Brevo','brevo','api','事务邮件 API，适合首次配置。','https://wpmailsmtp.com/docs/how-to-set-up-the-sendinblue-mailer-in-wp-mail-smtp/', ['注册 Brevo，在 Senders & IP / Domains 中添加发件域名和发件人。','添加后台提供的 DNS 记录并完成验证，确认 Transactional Email 已启用。','打开 SMTP & API → API Keys 创建 v3 API Key；这里填写 API Key，不是 SMTP 密钥。']],
            'amazon_ses'=>['Amazon SES','amazon','ses','使用 AWS Access Key、Secret Key 和区域签名发送。','https://wpmailsmtp.com/docs/how-to-set-up-the-amazon-ses-mailer-in-wp-mail-smtp/', ['在 AWS SES 控制台选择区域，创建并验证发件域名 Identity / DKIM。','为 IAM 用户授予 ses:SendEmail 权限，创建 Access Key ID 和 Secret Access Key；填写同一 SES 区域。','SES 沙箱只能发送到已验证的收件人；正式使用前申请移出沙箱。此处不是 SES SMTP 用户名和密码。']],
            'elasticemail'=>['Elastic Email','elasticemail','api','Email API Key 需要发送权限。','https://wpmailsmtp.com/docs/how-to-set-up-the-elastic-email-mailer-in-wp-mail-smtp/', ['创建 Elastic Email 账号并验证发件域名。','在 Settings → Manage API Keys 创建具有发送权限的 API Key。','填写 API Key，发件邮箱使用已验证域名下的地址；测试账号可能只允许发往注册邮箱。']],
            'gmail'=>['Google / Gmail','google','oauth','连接后自动使用授权邮箱发信。','https://wpmailsmtp.com/docs/how-to-set-up-the-gmail-mailer-in-wp-mail-smtp/', ['默认填写自己的应用；管理员已配置应用时，也可直接点击“一键授权”。','在 Google Cloud 创建项目，启用 Gmail API，配置 OAuth consent screen，创建 Web application OAuth Client，把下方回调地址原样加入 Authorized redirect URIs。测试应用需把授权邮箱加入 Test users。','填入 Client ID / Client Secret 后直接连接，无须先保存。Client ID 以 .apps.googleusercontent.com 结尾；授权发送邮件及读取邮箱地址权限，发件邮箱会自动识别。']],
            'mailgun'=>['Mailgun','mailgun','api','需要发送域名、API Key 和 US / EU 区域。','https://wpmailsmtp.com/docs/how-to-set-up-the-mailgun-mailer-in-wp-mail-smtp/', ['在 Sending → Domains 添加域名，配置并验证 SPF / DKIM。','复制该域名的 Sending API Key，填写发送域名（如 mg.example.com）。','选择与域名一致的 US / EU 区域；sandbox 域名只允许向已授权收件人发送。']],
            'mailjet'=>['Mailjet','mailjet','api','分别填写 API Key 和 Secret Key。','https://wpmailsmtp.com/docs/how-to-set-up-the-mailjet-mailer-in-wp-mail-smtp/', ['在 Mailjet 添加发件域名，完成 DNS 验证和发件人验证。','在 Account settings → API Key Management 复制 API Key 与 Secret Key。','将两项分别填入下方，发件邮箱使用验证通过的地址。']],
            'mailersend'=>['MailerSend','mailersend','api','域名验证后创建 Email 发送 Token。','https://wpmailsmtp.com/docs/how-to-set-up-the-mailersend-mailer-in-wp-mail-smtp/', ['添加发件域名并验证 DNS；确认域名已允许正式发送。','在域名管理的 API Tokens 创建包含 Email 发送权限的 Token。','复制 Token 到 API Key；试用域名有收件人限制，正式通知应使用自己的域名。']],
            'mandrill'=>['Mandrill','mandrill','api','Mailchimp Transactional API。','https://wpmailsmtp.com/docs/how-to-set-up-the-mandrill-mailer-in-wp-mail-smtp/', ['在 Mailchimp 账号启用 Transactional Email（Mandrill）。','在 Sending Domains 验证域名、DKIM 和 SPF。','在 Settings → SMTP & API Info 创建 API Key 并填入。']],
            'microsoft365'=>['365 / Outlook','microsoft','oauth','自动识别授权邮箱，通过 Microsoft Graph 发信。','https://wpmailsmtp.com/docs/how-to-set-up-the-outlook-mailer-in-wp-mail-smtp/', ['默认填写自己的应用；管理员已配置应用时，也可直接点击“一键授权”。','在 Microsoft Entra → App registrations 创建应用，选择匹配邮箱的账号类型，添加 Web 平台和下方回调地址；添加 Microsoft Graph delegated Mail.Send 和 User.Read 权限。','创建 Client Secret，复制 Value（不是 Secret ID）；填写 Client ID / Secret 后直接连接。租户通常保持 common，无须设置发件邮箱。']],
            'postmark'=>['Postmark','postmark','api','使用 Server API Token。','https://wpmailsmtp.com/docs/how-to-set-up-the-postmark-mailer-in-wp-mail-smtp/', ['创建 Postmark Server，验证 Sender Signature 或发件域名。','在 Server → API Tokens 复制 Server API Token（不是 Account Token）。','填入 Token，使用已验证的发件邮箱，默认走事务邮件流。']],
            'resend'=>['Resend','resend','api','域名验证后使用发送 API Key。','https://wpmailsmtp.com/docs/how-to-set-up-the-resend-mailer-in-wp-mail-smtp/', ['在 Resend → Domains 添加域名，添加提供的 DNS 记录并确认 Verified。','在 API Keys 创建具有 Sending access 的密钥，选择正确域名。','使用已验证域名的发件邮箱；默认测试域名通常只允许发到账号注册邮箱。']],
            'sendgrid'=>['SendGrid','sendgrid','api','API Key 需要 Mail Send 权限。','https://wpmailsmtp.com/docs/how-to-set-up-the-sendgrid-mailer-in-wp-mail-smtp/', ['在 Settings → Sender Authentication 完成 Domain Authentication 或 Single Sender Verification。','在 Settings → API Keys 创建 Restricted Access Key，并开启 Mail Send。','复制密钥并填入，发件邮箱与验证通过的身份一致。']],
            'smtp2go'=>['SMTP2GO','smtp2go','api','使用具备发送权限的 API Key。','https://wpmailsmtp.com/docs/how-to-set-up-the-smtp2go-mailer-in-wp-mail-smtp/', ['在 SMTP2GO → Sending → Verified Senders 验证发件域名或邮箱。','在 Settings → API Keys 创建发送 API Key。','复制 API Key，发件邮箱使用已验证的地址。']],
            'sparkpost'=>['SparkPost','sparkpost','api','需要 Transmissions 权限，支持 US / EU。','https://wpmailsmtp.com/docs/how-to-set-up-the-sparkpost-mailer-in-wp-mail-smtp/', ['在 Sending Domains 添加域名并完成 DNS 验证。','创建有 Transmissions: Read/Write 权限的 API Key。','选择账号所属 US / EU 区域，并使用验证通过的发件域名。']],
            'zoho'=>['Zoho Mail','zoho','oauth','自动识别数据中心、账号 ID 和发件邮箱。','https://wpmailsmtp.com/docs/how-to-set-up-the-zoho-mailer-in-wp-mail-smtp/', ['在 Zoho API Console 创建 Server-based Application，添加下方回调地址；跨数据中心使用时启用 Multi DC，并为各中心使用相同 Client Secret。','填写 Client ID / Client Secret 后直接连接账号，无须先保存；管理员已配置应用时，也可直接点击“一键授权”。','授权 ZohoMail.messages.CREATE 与 ZohoMail.accounts.READ。系统自动识别数据中心、accountId 和发件邮箱，无须手填；旧版授权可重新连接一次以补充读取账号信息权限。']],
            'other_smtp'=>['其他 SMTP','smtp','smtp','使用邮箱的 SMTP 主机和授权码。','https://wpmailsmtp.com/docs/how-to-set-up-the-other-smtp-mailer-in-wp-mail-smtp/', ['在邮箱后台开启 SMTP 服务；QQ、163 等需要生成授权码，Gmail 通常需要开启两步验证后生成应用专用密码。','按邮箱官方文档填写主机、端口、加密和完整邮箱用户名；465 选择 SSL，587 选择 TLS / STARTTLS。','发件邮箱通常与 SMTP 用户名相同。服务器必须能连接该 SMTP 端口；连接超时需检查主机商出站策略，或选择 HTTPS API。']],
            'generic'=>['通用 JSON API','generic','api','用于兼容本插件消息格式的自建网关。','', ['准备支持 Bearer 身份验证的 HTTPS 邮件网关。','接口需接受 from、to、cc、bcc、subject、html、attachments JSON 字段。','填写 API 地址及 Key；它不是其他服务商接口的自动适配器。']],
        ];
        $result = [];
        foreach ($items as $id=>$item) $result[$id] = ['label'=>$item[0],'logo'=>$item[1],'type'=>$item[2],'description'=>$item[3],'guide'=>$item[4],'steps'=>$item[5]];
        return $result;
    }
}
