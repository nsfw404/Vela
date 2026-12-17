<?php
if (!defined('ABSPATH')) exit;

final class Vela_Inquiry_Mailer {
    private static $assignment_delivered = false;

    public function __construct() {
        new Vela_Inquiry_Mail_OAuth();
        add_action('phpmailer_init', [$this, 'configure_phpmailer']);
        add_action('vela_cleanup', [$this, 'cleanup']);
        add_filter('wp_mail_from', [$this, 'filter_from_email'], 20);
        add_filter('wp_mail_from_name', [$this, 'filter_from_name'], 20);
    }

    private static function settings() {
        $s = Vela_Inquiry_Mail_Settings::resolve(wp_parse_args((array) get_option('vela_inquiry_settings', Vela_Inquiry_Schema::inquiry_defaults()), Vela_Inquiry_Schema::inquiry_defaults()));
        // Stop only Vela's transport and sender overrides; notifications still use wp_mail().
        if (!Vela_Inquiry_Mail_Settings::enabled()) $s['mail_transport'] = 'default';
        return $s;
    }

    /**
     * 主邮箱：插件设置优先，为空时回退 WordPress 站点邮箱（admin_email）。
     */
    public static function primary_email() {
        $s = self::settings();
        $email = sanitize_email((string) $s['primary_email']);
        if (is_email($email)) return $email;
        $fallback = sanitize_email((string) get_option('admin_email'));
        return is_email($fallback) ? $fallback : $email;
    }

    /**
     * API mailers use HTTPS 443 and keep the same delivery contract as wp_mail().
     * Provider credentials are encrypted in the option; raw responses are never logged.
     */
    private static function api_secret(array $settings) {
        return Vela_Inquiry_Crypto::decrypt((string) ($settings['api_key'] ?? ''));
    }

    public static function api_providers() {
        return [
            'brevo'=>'Brevo', 'resend'=>'Resend', 'sendgrid'=>'SendGrid', 'mailgun'=>'Mailgun',
            'postmark'=>'Postmark', 'sparkpost'=>'SparkPost', 'smtpcom'=>'SMTP.com',
            'sendlayer'=>'SendLayer', 'mailjet'=>'Mailjet', 'mailersend'=>'MailerSend',
            'elasticemail'=>'Elastic Email', 'smtp2go'=>'SMTP2GO', 'gmail'=>'Gmail / Google Workspace（OAuth）',
            'microsoft365'=>'Microsoft 365 / Outlook（OAuth）', 'amazon_ses'=>'Amazon SES（API/SMTP）',
            'zoho'=>'Zoho Mail（OAuth）', 'mandrill'=>'Mandrill', 'generic'=>'通用 JSON API',
        ];
    }

    private static function header_value(array $headers, $name) {
        foreach ($headers as $header) {
            if (stripos((string) $header, $name . ':') === 0) return trim(substr((string) $header, strlen($name) + 1));
        }
        return '';
    }

    private static function api_recipients($to, array $headers) {
        $list = ['to'=>[], 'cc'=>[], 'bcc'=>[]];
        foreach ((array) $to as $addresses) foreach (self::addresses((string) $addresses) as $address) $list['to'][] = $address;
        foreach (['Cc'=>'cc','Bcc'=>'bcc'] as $header=>$key) {
            $value = self::header_value($headers, $header);
            $list[$key] = self::addresses($value);
        }
        return $list;
    }

    private static function addresses($value) {
        $list = [];
        foreach (preg_split('/[,;]+/', $value) as $item) {
            $item = trim($item);
            $name = '';
            if (preg_match('/^(.*?)<([^<>]+)>$/D', $item, $match)) { $name = trim($match[1], ' "'); $item = trim($match[2]); }
            if (is_email($item)) { $address = ['email'=>$item]; if ($name !== '') $address['name'] = $name; $list[] = $address; }
        }
        return $list;
    }

    private static function mime_message($from, $from_name, $to, $subject, $body, array $headers = [], array $attachments = [], $include_bcc = true) {
        $boundary = '=_vela_' . wp_generate_password(20, false, false);
        $from_line = $from_name ? '=?UTF-8?B?' . base64_encode(str_replace(["\r","\n"], '', $from_name)) . '?= <' . $from . '>' : $from;
        $to_line = implode(', ', array_map(function ($item) { return $item['email']; }, $to));
        $lines = [
            'From: ' . $from_line,
            'To: ' . $to_line,
            'Subject: ' . '=?UTF-8?B?' . base64_encode((string) $subject) . '?=',
            'MIME-Version: 1.0',
            'Content-Type: multipart/mixed; boundary="' . $boundary . '"',
        ];
        foreach (['Cc', 'Bcc', 'Reply-To'] as $name) {
            if ($name === 'Bcc' && !$include_bcc) continue;
            $value = self::header_value($headers, $name);
            if ($value !== '') $lines[] = $name . ': ' . str_replace(["\r","\n"], '', $value);
        }
        $lines[] = '';
        $lines[] = '--' . $boundary;
        $lines[] = 'Content-Type: text/html; charset=UTF-8';
        $lines[] = 'Content-Transfer-Encoding: base64';
        $lines[] = '';
        $lines[] = rtrim(chunk_split(base64_encode((string) $body), 76, "\r\n"));
        foreach ($attachments as $path) {
            if (!is_string($path) || !is_readable($path)) continue;
            $name = basename($path);
            $mime = function_exists('mime_content_type') ? (mime_content_type($path) ?: 'application/octet-stream') : 'application/octet-stream';
            $lines[] = '--' . $boundary;
            $lines[] = 'Content-Type: ' . $mime . '; name="' . addcslashes($name, '"\\') . '"';
            $lines[] = 'Content-Disposition: attachment; filename="' . addcslashes($name, '"\\') . '"';
            $lines[] = 'Content-Transfer-Encoding: base64';
            $lines[] = '';
            $lines[] = rtrim(chunk_split(base64_encode((string) file_get_contents($path)), 76, "\r\n"));
        }
        $lines[] = '--' . $boundary . '--';
        return implode("\r\n", $lines);
    }

    private static function api_attachments(array $attachments) {
        $items = [];
        foreach ($attachments as $path) {
            if (!is_string($path) || !is_file($path) || !is_readable($path)) return new WP_Error('mail_attachment_missing', '邮件附件不存在或不可读取，请检查文件后重新发送。');
            $content = file_get_contents($path);
            if ($content === false) return new WP_Error('mail_attachment_unreadable', '邮件附件读取失败。');
            $items[] = ['filename'=>basename($path), 'content'=>base64_encode($content), 'type'=>function_exists('mime_content_type') ? (mime_content_type($path) ?: 'application/octet-stream') : 'application/octet-stream'];
        }
        return $items;
    }

    private static function api_send($to, $subject, $body, array $headers = [], array $attachments = []) {
        $s = self::settings();
        $provider = (string) ($s['api_provider'] ?? 'brevo');
        $key = self::api_secret($s);
        if (in_array($provider, ['gmail','microsoft365','zoho'], true)) {
            $key = Vela_Inquiry_Mail_OAuth::access_token($provider, $s);
            if (is_wp_error($key)) return $key;
            if (empty($s['oauth_email']) || ($provider === 'zoho' && !preg_match('/^[0-9]+$/D', (string) $s['oauth_account_id']))) {
                // Read once for older connections; never guess another sender's identity.
                $s = self::settings();
                $identity = Vela_Inquiry_Mail_OAuth::discover_identity($provider, $s, $key);
                if (is_wp_error($identity)) return $identity;
                $s = array_merge($s, $identity);
            }
        } elseif ($key === '') return new WP_Error('api_key_missing', '当前邮件服务商的 API Key 未配置，请按设置教程获取并保存。');
        $from = Vela_Inquiry_Mail_Settings::sender_email($s);
        if (!is_email($from)) return new WP_Error('mail_sender_missing', '请填写当前服务商已验证的发件邮箱。');
        $from_name = (string) $s['from_name'];
        $recipients = self::api_recipients($to, $headers);
        if (empty($recipients['to'])) return new WP_Error('mail_recipient_missing', '邮件收件人无效。');
        $files = self::api_attachments($attachments);
        if (is_wp_error($files)) return $files;
        $reply = self::addresses(self::header_value($headers, 'Reply-To'));
        $reply_email = $reply ? $reply[0]['email'] : '';
        $endpoint = trim((string) ($s['api_endpoint'] ?? ''));
        if ($endpoint !== '' && (wp_parse_url($endpoint, PHP_URL_SCHEME) !== 'https' || wp_parse_url($endpoint, PHP_URL_USER) || wp_parse_url($endpoint, PHP_URL_PASS))) return new WP_Error('api_endpoint_invalid', '邮件 API 地址必须使用 HTTPS 且不能包含登录凭据。');
        $request = ['headers'=>['Content-Type'=>'application/json','Accept'=>'application/json'], 'timeout'=>20, 'redirection'=>0, 'body'=>''];
        $json = [];
        if ($provider === 'brevo') {
            $endpoint = $endpoint ?: 'https://api.brevo.com/v3/smtp/email';
            $request['headers']['api-key'] = $key;
            $json = ['sender'=>['name'=>$from_name,'email'=>$from], 'to'=>$recipients['to'], 'subject'=>(string)$subject, 'htmlContent'=>(string)$body];
            foreach (['cc','bcc'] as $part) if (!empty($recipients[$part])) $json[$part] = $recipients[$part];
            if ($files) $json['attachment'] = array_map(function($item){return ['name'=>$item['filename'],'content'=>$item['content']];}, $files);
        } elseif ($provider === 'resend') {
            $endpoint = $endpoint ?: 'https://api.resend.com/emails'; $request['headers']['Authorization'] = 'Bearer ' . $key;
            $json = ['from'=>($from_name ? $from_name . ' <' . $from . '>' : $from), 'to'=>array_column($recipients['to'], 'email'), 'subject'=>(string)$subject, 'html'=>(string)$body];
            if (!empty($recipients['cc'])) $json['cc'] = array_column($recipients['cc'], 'email'); if (!empty($recipients['bcc'])) $json['bcc'] = array_column($recipients['bcc'], 'email'); if ($files) $json['attachments'] = array_map(function($item){return ['filename'=>$item['filename'],'content'=>$item['content']];},$files);
        } elseif ($provider === 'sendgrid') {
            $endpoint = $endpoint ?: 'https://api.sendgrid.com/v3/mail/send'; $request['headers']['Authorization'] = 'Bearer ' . $key;
            $json = ['personalizations'=>[['to'=>$recipients['to']]], 'from'=>['email'=>$from,'name'=>$from_name], 'subject'=>(string)$subject, 'content'=>[['type'=>'text/html','value'=>(string)$body]]];
            if (!empty($recipients['cc'])) $json['personalizations'][0]['cc'] = $recipients['cc']; if (!empty($recipients['bcc'])) $json['personalizations'][0]['bcc'] = $recipients['bcc']; if ($files) $json['attachments']=array_map(function($item){return ['content'=>$item['content'],'filename'=>$item['filename'],'type'=>'application/octet-stream','disposition'=>'attachment'];},$files);
        } elseif ($provider === 'postmark') {
            $endpoint = $endpoint ?: 'https://api.postmarkapp.com/email'; $request['headers']['X-Postmark-Server-Token'] = $key;
            $json = ['From'=>($from_name ? $from_name . ' <' . $from . '>' : $from), 'To'=>implode(',',array_column($recipients['to'],'email')), 'Subject'=>(string)$subject, 'HtmlBody'=>(string)$body];
            if (!empty($recipients['cc'])) $json['Cc']=implode(',',array_column($recipients['cc'],'email')); if (!empty($recipients['bcc'])) $json['Bcc']=implode(',',array_column($recipients['bcc'],'email')); if ($files) $json['Attachments']=array_map(function($item){return ['Name'=>$item['filename'],'Content'=>$item['content'],'ContentType'=>'application/octet-stream'];},$files);
        } elseif ($provider === 'sparkpost') {
            $endpoint = $endpoint ?: 'https://api.sparkpost.com/api/v1/transmissions'; $request['headers']['Authorization'] = $key;
            if (($s['api_region'] ?? 'us') === 'eu' && empty($s['api_endpoint'])) $endpoint = 'https://api.eu.sparkpost.com/api/v1/transmissions';
            $json = ['content'=>['from'=>['email'=>$from,'name'=>$from_name],'subject'=>(string)$subject,'html'=>(string)$body], 'recipients'=>[]];
            foreach ($recipients as $part=>$addresses) foreach ($addresses as $address) {
                $recipient = ['address'=>['email'=>$address['email']]];
                if ($part !== 'to') $recipient['address']['header_to'] = implode(',', array_column($recipients['to'], 'email'));
                $json['recipients'][] = $recipient;
            }
            if ($recipients['cc']) $json['content']['headers']['CC'] = implode(',', array_column($recipients['cc'], 'email'));
            if ($files) $json['content']['attachments']=array_map(function($item){return ['name'=>$item['filename'],'type'=>$item['type'],'data'=>$item['content']];}, $files);
        } elseif ($provider === 'mailgun') {
            $domain = trim((string) ($s['api_domain'] ?? '')); if ($domain === '') return new WP_Error('api_domain_missing','Mailgun 需要填写发送域名。');
            $endpoint = $endpoint ?: 'https://api.mailgun.net/v3/' . rawurlencode($domain) . '/messages';
            if (($s['api_region'] ?? 'us') === 'eu' && empty($s['api_endpoint'])) $endpoint = 'https://api.eu.mailgun.net/v3/' . rawurlencode($domain) . '/messages';
            $request['headers']['Authorization'] = 'Basic ' . base64_encode('api:' . $key); $request['headers']['Content-Type'] = 'application/x-www-form-urlencoded';
            $request['body'] = ['from'=>($from_name ? $from_name . ' <' . $from . '>' : $from), 'to'=>implode(',',array_column($recipients['to'],'email')),'subject'=>(string)$subject,'html'=>(string)$body];
            if ($recipients['cc']) $request['body']['cc'] = implode(',', array_column($recipients['cc'], 'email')); if ($recipients['bcc']) $request['body']['bcc'] = implode(',', array_column($recipients['bcc'], 'email'));
        } elseif ($provider === 'mailjet') {
            $secret = Vela_Inquiry_Crypto::decrypt($s['api_secret']);
            $parts = $secret !== '' ? [$key, $secret] : explode(':', $key, 2); if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') return new WP_Error('api_key_invalid', '请分别填写 Mailjet API Key 和 Secret Key。');
            $endpoint = $endpoint ?: 'https://api.mailjet.com/v3.1/send'; $request['headers']['Authorization'] = 'Basic ' . base64_encode($parts[0] . ':' . $parts[1]);
            $message = ['From'=>['Email'=>$from,'Name'=>$from_name],'To'=>array_map(function($item){return ['Email'=>$item['email']];},$recipients['to']),'Subject'=>(string)$subject,'HTMLPart'=>(string)$body];
            if ($recipients['cc']) $message['Cc']=array_map(function($item){return ['Email'=>$item['email']];},$recipients['cc']); if ($recipients['bcc']) $message['Bcc']=array_map(function($item){return ['Email'=>$item['email']];},$recipients['bcc']); if ($files) $message['Attachments']=array_map(function($item){return ['ContentType'=>'application/octet-stream','Filename'=>$item['filename'],'Base64Content'=>$item['content']];},$files); $json=['Messages'=>[$message]];
        } elseif ($provider === 'mailersend') {
            $endpoint = $endpoint ?: 'https://api.mailersend.com/v1/email'; $request['headers']['Authorization'] = 'Bearer ' . $key;
            $json = ['from'=>['email'=>$from,'name'=>$from_name],'to'=>$recipients['to'],'subject'=>(string)$subject,'html'=>(string)$body]; if ($recipients['cc']) $json['cc']=$recipients['cc']; if ($recipients['bcc']) $json['bcc']=$recipients['bcc']; if ($files) $json['attachments']=array_map(function($item){return ['filename'=>$item['filename'],'content'=>$item['content'],'disposition'=>'attachment'];},$files);
        } elseif ($provider === 'elasticemail') {
            $endpoint = $endpoint ?: 'https://api.elasticemail.com/v4/emails/transactional'; $request['headers']['X-ElasticEmail-ApiKey'] = $key;
            $json = ['Recipients'=>['To'=>array_column($recipients['to'],'email'),'CC'=>array_column($recipients['cc'],'email'),'BCC'=>array_column($recipients['bcc'],'email')],'Content'=>['From'=>$from,'FromName'=>$from_name,'Subject'=>(string)$subject,'Body'=>[['ContentType'=>'HTML','Content'=>$body]]]];
            if ($files) $json['Content']['Attachments']=array_map(function($item){return ['Name'=>$item['filename'],'BinaryContent'=>$item['content'],'ContentType'=>$item['type']];},$files);
        } elseif ($provider === 'smtp2go') {
            $endpoint = $endpoint ?: 'https://api.smtp2go.com/v3/email/send'; $request['headers']['X-Smtp2go-Api-Key'] = $key;
            $json = ['sender'=>($from_name ? $from_name . ' <' . $from . '>' : $from),'to'=>array_column($recipients['to'],'email'),'subject'=>(string)$subject,'html_body'=>(string)$body]; if ($recipients['cc']) $json['cc']=array_column($recipients['cc'],'email'); if ($recipients['bcc']) $json['bcc']=array_column($recipients['bcc'],'email'); if ($files) $json['attachments']=array_map(function($item){return ['filename'=>$item['filename'],'fileblob'=>$item['content'],'mimetype'=>'application/octet-stream'];},$files);
        } elseif ($provider === 'sendlayer') {
            $endpoint = $endpoint ?: 'https://api.sendlayer.com/v1/email'; $request['headers']['Authorization'] = 'Bearer ' . $key;
            $format = function($item){return ['Email'=>$item['email'],'Name'=>$item['name'] ?? ''];};
            $json = ['From'=>['Email'=>$from,'Name'=>$from_name],'To'=>array_map($format,$recipients['to']),'Subject'=>(string)$subject,'ContentType'=>'html','HTMLContent'=>(string)$body];
            if ($recipients['cc']) $json['Cc']=array_map($format,$recipients['cc']); if ($recipients['bcc']) $json['Bcc']=array_map($format,$recipients['bcc']);
            if ($files) $json['Attachments']=array_map(function($item){return ['Filename'=>$item['filename'],'Content'=>$item['content'],'Type'=>$item['type'],'Disposition'=>'attachment'];},$files);
        } elseif ($provider === 'smtpcom') {
            if (empty($s['api_channel'])) return new WP_Error('api_channel_missing', 'SMTP.com 需要 Sender Name，请复制 Senders 页面 Name 列的值并保存。');
            $endpoint = $endpoint ?: 'https://api.smtp.com/v4/messages'; $request['headers']['Authorization'] = 'Bearer ' . $key;
            $json = ['channel'=>$s['api_channel'],'originator'=>['from'=>['address'=>$from,'name'=>$from_name]],'recipients'=>[],'subject'=>(string)$subject,'body'=>['parts'=>[['type'=>'text/html','content'=>(string)$body,'charset'=>'UTF-8']]]];
            foreach ($recipients as $part=>$addresses) if ($addresses) $json['recipients'][$part] = array_map(function($item){return ['address'=>$item['email'],'name'=>$item['name'] ?? ''];},$addresses);
            if ($files) $json['body']['attachments']=array_map(function($item){return ['filename'=>$item['filename'],'content'=>$item['content'],'type'=>$item['type'],'encoding'=>'base64','disposition'=>'attachment'];},$files);
        } elseif ($provider === 'gmail') {
            $endpoint = 'https://gmail.googleapis.com/gmail/v1/users/me/messages/send'; $request['headers']['Authorization'] = 'Bearer ' . $key;
            $mime = self::mime_message($from, $from_name, $recipients['to'], $subject, $body, $headers, $attachments); $json = ['raw'=>rtrim(strtr(base64_encode($mime), '+/', '-_'), '=')];
        } elseif ($provider === 'microsoft365') {
            $endpoint = 'https://graph.microsoft.com/v1.0/me/sendMail'; $request['headers']['Authorization'] = 'Bearer ' . $key;
            $message = ['subject'=>(string)$subject,'body'=>['contentType'=>'HTML','content'=>(string)$body],'toRecipients'=>array_map(function($item){return ['emailAddress'=>['address'=>$item['email']]];},$recipients['to'])]; if ($recipients['cc']) $message['ccRecipients']=array_map(function($item){return ['emailAddress'=>['address'=>$item['email']]];},$recipients['cc']); if ($recipients['bcc']) $message['bccRecipients']=array_map(function($item){return ['emailAddress'=>['address'=>$item['email']]];},$recipients['bcc']); $json=['message'=>$message,'saveToSentItems'=>false];
            $json['message']['from'] = ['emailAddress'=>['address'=>$from,'name'=>$from_name]];
            if ($files) $json['message']['attachments']=array_map(function($item){return ['@odata.type'=>'#microsoft.graph.fileAttachment','name'=>$item['filename'],'contentType'=>$item['type'],'contentBytes'=>$item['content']];},$files);
        } elseif ($provider === 'mandrill') {
            $endpoint = $endpoint ?: 'https://mandrillapp.com/api/1.0/messages/send.json';
            $message = ['html'=>(string)$body,'text'=>wp_strip_all_tags((string)$body),'subject'=>(string)$subject,'from_email'=>$from,'from_name'=>$from_name,'to'=>[]];
            foreach ($recipients['to'] as $item) $message['to'][] = ['email'=>$item['email'],'type'=>'to'];
            foreach ($recipients['cc'] as $item) $message['to'][] = ['email'=>$item['email'],'type'=>'cc'];
            foreach ($recipients['bcc'] as $item) $message['to'][] = ['email'=>$item['email'],'type'=>'bcc'];
            if ($files) $message['attachments'] = array_map(function($item){return ['type'=>'application/octet-stream','name'=>$item['filename'],'content'=>$item['content']];}, $files);
            $json = ['key'=>$key,'message'=>$message];
        } elseif ($provider === 'amazon_ses') {
            $region = $s['api_region']; $secret = Vela_Inquiry_Crypto::decrypt($s['api_secret']);
            if (!preg_match('/^(us|eu|ap|sa|ca|me|af|il|mx)-(?:gov-)?[a-z]+-\d$/D', $region) || $secret === '') return new WP_Error('ses_credentials', '请填写 AWS Secret Access Key 和 SES 区域（如 us-east-1）。');
            $endpoint = 'https://email.' . $region . '.amazonaws.com/v2/email/outbound-emails';
            $json = ['FromEmailAddress'=>$from,'Destination'=>['ToAddresses'=>array_column($recipients['to'],'email'),'CcAddresses'=>array_column($recipients['cc'],'email'),'BccAddresses'=>array_column($recipients['bcc'],'email')],'Content'=>['Raw'=>['Data'=>base64_encode(self::mime_message($from,$from_name,$recipients['to'],$subject,$body,$headers,$attachments,false))]]];
        } elseif ($provider === 'zoho') {
            $domains = ['us'=>'com','eu'=>'eu','in'=>'in','au'=>'com.au','jp'=>'jp','ca'=>'ca','sa'=>'sa','cn'=>'com.cn'];
            $region = $s['api_region']; $account = $s['oauth_account_id'];
            if (!isset($domains[$region]) || !preg_match('/^\d+$/D', $account)) return new WP_Error('zoho_account', '请填写 Zoho 邮箱所属数据中心和数字 accountId。');
            $endpoint = 'https://mail.zoho.' . $domains[$region] . '/api/accounts/' . $account . '/messages';
            $request['headers']['Authorization'] = 'Zoho-oauthtoken ' . $key;
            $json = ['fromAddress'=>$from,'toAddress'=>implode(',',array_column($recipients['to'],'email')),'subject'=>(string)$subject,'content'=>(string)$body,'mailFormat'=>'html'];
            if ($recipients['cc']) $json['ccAddress']=implode(',',array_column($recipients['cc'],'email')); if ($recipients['bcc']) $json['bccAddress']=implode(',',array_column($recipients['bcc'],'email'));
            foreach ($files as $file) {
                $upload = wp_remote_post($endpoint . '/attachments?fileName=' . rawurlencode($file['filename']), ['headers'=>['Authorization'=>'Zoho-oauthtoken ' . $key,'Content-Type'=>'application/octet-stream'],'body'=>base64_decode($file['content']),'timeout'=>20,'redirection'=>0]);
                if (is_wp_error($upload)) return new WP_Error('zoho_attachment', 'Zoho 附件上传失败，请检查网络后重试。');
                $upload_data = json_decode(wp_remote_retrieve_body($upload),true);
                $attachment = $upload_data['data'][0] ?? $upload_data['data'] ?? [];
                if (wp_remote_retrieve_response_code($upload) !== 200 || empty($attachment['storeName']) || empty($attachment['attachmentPath'])) return new WP_Error('zoho_attachment', 'Zoho 未接受附件，请检查文件大小及账号权限。');
                $json['attachments'][] = ['storeName'=>$attachment['storeName'],'attachmentPath'=>$attachment['attachmentPath'],'attachmentName'=>$file['filename']];
            }
        } else {
            $endpoint = $endpoint ?: ''; if ($endpoint === '') return new WP_Error('api_endpoint_missing','该 API 服务商需要填写 API 地址。'); $request['headers']['Authorization'] = 'Bearer ' . $key;
            $json = ['from'=>['email'=>$from,'name'=>$from_name],'to'=>$recipients['to'],'subject'=>(string)$subject,'html'=>(string)$body,'attachments'=>array_map(function($item){return ['filename'=>$item['filename'],'content'=>$item['content']];},$files)];
            if ($recipients['cc']) $json['cc'] = $recipients['cc']; if ($recipients['bcc']) $json['bcc'] = $recipients['bcc'];
        }
        self::add_reply_to($provider, $json, $request, $reply, $reply_email);
        if ($provider === 'mailgun' && $files) self::mailgun_multipart($request, $files);
        if ($json) $request['body'] = wp_json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($provider === 'amazon_ses') $request['headers'] = array_merge($request['headers'], self::ses_headers($endpoint, $request['body'], $key, $secret, $region));
        $response = wp_remote_post($endpoint, $request);
        if (is_wp_error($response)) return new WP_Error('api_transport', '邮件 API 连接失败。');
        $status = (int) wp_remote_retrieve_response_code($response);
        if ($status < 200 || $status >= 300) return self::api_error($provider, $status);
        return self::api_result($provider, $response);
    }

    private static function add_reply_to($provider, array &$json, array &$request, array $reply, $email) {
        if ($email === '') return;
        if ($provider === 'brevo') $json['replyTo'] = $reply[0];
        elseif ($provider === 'resend') $json['reply_to'] = array_column($reply, 'email');
        elseif ($provider === 'sendgrid' || $provider === 'mailersend') $json['reply_to'] = $reply[0];
        elseif ($provider === 'postmark') $json['ReplyTo'] = $email;
        elseif ($provider === 'sparkpost') $json['content']['reply_to'] = $email;
        elseif ($provider === 'mailgun') $request['body']['h:Reply-To'] = $email;
        elseif ($provider === 'mailjet') $json['Messages'][0]['ReplyTo'] = ['Email'=>$email];
        elseif ($provider === 'elasticemail') $json['Content']['ReplyTo'] = $email;
        elseif ($provider === 'smtp2go') $json['custom_headers'][] = ['header'=>'Reply-To','value'=>$email];
        elseif ($provider === 'sendlayer') $json['ReplyTo'] = array_map(function($item){return ['Email'=>$item['email'],'Name'=>$item['name'] ?? ''];},$reply);
        elseif ($provider === 'smtpcom') $json['originator']['reply_to'] = ['address'=>$email];
        elseif ($provider === 'microsoft365') $json['message']['replyTo'] = array_map(function($item){return ['emailAddress'=>['address'=>$item['email']]];},$reply);
        elseif ($provider === 'mandrill') $json['message']['headers']['Reply-To'] = $email;
        elseif ($provider === 'zoho') $json['replyTo'] = $email;
        elseif ($provider === 'generic') $json['reply_to'] = $reply;
    }

    private static function mailgun_multipart(array &$request, array $files) {
        $boundary = 'vela-' . wp_generate_password(32, false, false);
        $body = '';
        foreach ($request['body'] as $name=>$value) $body .= '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"" . $name . "\"\r\n\r\n" . $value . "\r\n";
        foreach ($files as $file) {
            $name = str_replace(["\r","\n",'"','\\'], '_', $file['filename']);
            $body .= '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"attachment\"; filename=\"" . $name . "\"\r\nContent-Type: " . $file['type'] . "\r\n\r\n" . base64_decode($file['content']) . "\r\n";
        }
        $request['headers']['Content-Type'] = 'multipart/form-data; boundary=' . $boundary;
        $request['body'] = $body . '--' . $boundary . "--\r\n";
    }

    public static function ses_headers($endpoint, $body, $access_key, $secret, $region, $timestamp = null) {
        $date = $timestamp ?: gmdate('Ymd\THis\Z'); $day = substr($date, 0, 8);
        $host = wp_parse_url($endpoint, PHP_URL_HOST); $path = wp_parse_url($endpoint, PHP_URL_PATH);
        $hash = hash('sha256', $body);
        $signed = 'host;x-amz-content-sha256;x-amz-date';
        $canonical = 'POST' . "\n" . $path . "\n\n" . 'host:' . $host . "\n" . 'x-amz-content-sha256:' . $hash . "\n" . 'x-amz-date:' . $date . "\n\n" . $signed . "\n" . $hash;
        $scope = $day . '/' . $region . '/ses/aws4_request';
        $string = 'AWS4-HMAC-SHA256' . "\n" . $date . "\n" . $scope . "\n" . hash('sha256', $canonical);
        $signing = hash_hmac('sha256', $day, 'AWS4' . $secret, true);
        $signing = hash_hmac('sha256', $region, $signing, true);
        $signing = hash_hmac('sha256', 'ses', $signing, true);
        $signing = hash_hmac('sha256', 'aws4_request', $signing, true);
        return ['Host'=>$host,'X-Amz-Date'=>$date,'X-Amz-Content-Sha256'=>$hash,'Authorization'=>'AWS4-HMAC-SHA256 Credential=' . $access_key . '/' . $scope . ', SignedHeaders=' . $signed . ', Signature=' . hash_hmac('sha256', $string, $signing)];
    }

    private static function api_error($provider, $status) {
        $name = self::api_providers()[$provider] ?? '邮件 API';
        $hint = $status === 401 ? '密钥或授权已失效，请更新密钥或重新连接账号。' : ($status === 403 ? '账号或密钥缺少发送权限，请检查账号审核、域名验证及 API 权限。' : ($status === 429 ? '发送频率或账号额度已达上限，请检查服务商额度后重试。' : ($status >= 500 ? '服务商暂时异常，请稍后重试。' : '请检查发件人验证、域名、区域、必填字段以及试用账号的收件人限制。')));
        return new WP_Error('api_rejected', $name . ' 拒绝发送（HTTP ' . (int) $status . '）。' . $hint);
    }

    public static function api_result($provider, array $response) {
        $status = (int) wp_remote_retrieve_response_code($response);
        if ($status < 200 || $status >= 300) return self::api_error($provider, $status);
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (in_array($provider, ['sendgrid','microsoft365','mailersend'], true)) {
            if ($status !== 202 || (is_array($data) && (!empty($data['error']) || !empty($data['errors'])))) return self::api_error($provider, 400);
            return true;
        }
        if (!is_array($data)) return new WP_Error('api_response_invalid', '服务商返回了无法识别的响应，请检查 API 地址和服务商发送日志。');
        if (!empty($data['error']) || !empty($data['errors']) || (isset($data['success']) && $data['success'] === false)) return self::api_error($provider, 400);
        $accepted = true;
        if ($provider === 'brevo') $accepted = !empty($data['messageId']);
        elseif ($provider === 'resend' || $provider === 'gmail' || $provider === 'mailgun') $accepted = !empty($data['id']);
        elseif ($provider === 'postmark') $accepted = isset($data['ErrorCode']) && (int) $data['ErrorCode'] === 0 && !empty($data['MessageID']);
        elseif ($provider === 'smtp2go') $accepted = !empty($data['data']['succeeded']) && empty($data['data']['failed']) && empty($data['data']['error']);
        elseif ($provider === 'mailjet') { $accepted = !empty($data['Messages']); foreach ($data['Messages'] ?? [] as $message) if (($message['Status'] ?? '') !== 'success') $accepted = false; }
        elseif ($provider === 'mandrill') { $accepted = !empty($data); foreach ($data as $message) if (!is_array($message) || !in_array($message['status'] ?? '', ['sent','queued','scheduled'], true)) $accepted = false; }
        elseif ($provider === 'sparkpost') $accepted = !empty($data['results']['total_accepted_recipients']) && empty($data['results']['total_rejected_recipients']);
        elseif ($provider === 'sendlayer') $accepted = !empty($data['MessageID']);
        elseif ($provider === 'smtpcom') $accepted = isset($data['status']) && ((string) $data['status'] === 'success' || (int) $data['status'] === 200);
        elseif ($provider === 'elasticemail') $accepted = !empty($data['TransactionID']);
        elseif ($provider === 'amazon_ses') $accepted = !empty($data['MessageId']);
        elseif ($provider === 'zoho') $accepted = (int) ($data['status']['code'] ?? 0) === 200;
        if (!$accepted) return new WP_Error('api_not_accepted', '服务商未确认全部收件人发送成功，请检查服务商发送日志、发件域名验证和收件人限制。');
        return true;
    }

    private static function deliver($to, $subject, $body, array $headers = [], array $attachments = []) {
        $s = self::settings();
        if ($s['mail_transport'] === 'api') return self::api_send($to, $subject, $body, $headers, $attachments);
        if ($s['mail_transport'] === 'smtp') {
            if (empty($s['smtp_host'])) return new WP_Error('smtp_host_missing', '请填写并保存 SMTP 主机，或选择默认邮件通道。');
            $error = self::smtp_configuration_error($s['smtp_port'], $s['smtp_secure']);
            if ($error !== '') return new WP_Error('smtp_configuration', $error);
        }
        return wp_mail($to, $subject, $body, $headers, $attachments);
    }

    public function configure_phpmailer($phpmailer) {
        $s = self::settings();
        if ($s['mail_transport'] !== 'smtp') return;
        if (empty($s['smtp_host'])) return;
        $phpmailer->isSMTP();
        $phpmailer->Host = $s['smtp_host'];
        $phpmailer->Port = (int) $s['smtp_port'];
        // PHPMailer defaults to 300 seconds, exceeding common proxy timeouts.
        $phpmailer->Timeout = 15;
        $phpmailer->Timelimit = 30;
        $phpmailer->SMTPAuth = !empty($s['smtp_username']) || !empty($s['smtp_password']);
        $phpmailer->Username = (string) $s['smtp_username'];
        $phpmailer->Password = Vela_Inquiry_Crypto::decrypt((string) $s['smtp_password']);
        if ($s['smtp_secure'] === 'ssl') $phpmailer->SMTPSecure = 'ssl';
        elseif ($s['smtp_secure'] === 'tls') $phpmailer->SMTPSecure = 'tls';
        else $phpmailer->SMTPSecure = '';
        $phpmailer->SMTPAutoTLS = $s['smtp_secure'] !== 'none';
        $phpmailer->CharSet = 'UTF-8';
    }

    public static function smtp_configuration_error($port, $secure) {
        if ((int) $port < 1 || (int) $port > 65535) return 'SMTP 端口必须在 1–65535 之间。';
        if ((int) $port === 465 && $secure !== 'ssl') return 'SMTP 465 端口应选择 SSL（连接时加密），请勿选择 TLS / STARTTLS。';
        if ((int) $port === 587 && $secure === 'ssl') return 'SMTP 587 端口应选择 TLS / STARTTLS，请勿选择 SSL。';
        return '';
    }

    public function filter_from_email($email) {
        $s = self::settings();
        $sender = Vela_Inquiry_Mail_Settings::sender_email($s);
        return $s['mail_transport'] !== 'default' && is_email($sender) ? $sender : $email;
    }

    /** Return actionable diagnostics without persisting SMTP credentials or raw server replies. */
    public static function mail_error_message($error) {
        $message = strtolower($error->get_error_message());
        if (strpos($message, 'authenticate') !== false || strpos($message, 'authentication') !== false) return 'SMTP 认证失败，请检查账号与授权码。';
        if (strpos($message, 'certificate') !== false || strpos($message, 'tls') !== false) return 'SMTP 加密握手失败，请检查端口、加密方式与证书。';
        if (strpos($message, 'connect') !== false || strpos($message, 'timed out') !== false) return '无法连接 SMTP 服务器或连接超时，请检查服务器出站端口、主机和加密配置。';
        return '邮件服务器未接受邮件，请检查发件地址和 SMTP 配置。';
    }

    /** Reduce debug text to fixed labels; never retain commands, credentials or server replies. */
    public static function smtp_debug_diagnostic($message, array &$diagnostic) {
        $text = strtolower((string) $message);
        if (strpos($text, 'connection: opening') !== false) $diagnostic['stage'] = '建立连接';
        if (strpos($text, 'connection: opened') !== false) $diagnostic['stage'] = '连接已建立';
        if (preg_match('/server -> client:\s*220/', $text)) $diagnostic['stage'] = '收到 SMTP 欢迎响应';
        if (strpos($text, 'client -> server: starttls') !== false) $diagnostic['stage'] = 'TLS 握手';
        if (strpos($text, 'client -> server: auth') !== false) $diagnostic['stage'] = '账号认证';
        $causes = [
            'getaddrinfo'=>'DNS 解析失败', 'php_network_getaddresses'=>'DNS 解析失败',
            'network is unreachable'=>'网络不可达', 'no route to host'=>'没有到目标主机的路由',
            'connection refused'=>'目标连接被拒绝', 'permission denied'=>'服务器禁止建立连接',
            'certificate verify failed'=>'TLS 证书校验失败', 'peer certificate'=>'TLS 证书不匹配',
            'unable to enable crypto'=>'TLS 加密协商失败', 'failed to enable crypto'=>'TLS 加密协商失败',
            'connection timed out'=>'连接超时', 'operation timed out'=>'操作超时',
            'could not authenticate'=>'SMTP 认证失败',
        ];
        foreach ($causes as $needle=>$label) {
            if (strpos($text, $needle) !== false) { $diagnostic['cause'] = $label; break; }
        }
    }

    /** TCP-only probes of the saved SMTP destination; no credentials or message data are sent. */
    private static function smtp_network_diagnostic() {
        $settings = self::settings();
        $host = trim((string) $settings['smtp_host']);
        $port = (int) $settings['smtp_port'];
        if (!preg_match('/^[a-z0-9.-]+$/iD', $host) || $port < 1 || $port > 65535) return '网络探测不支持当前主机格式。';
        $addresses = ['IPv4'=>[], 'IPv6'=>[]];
        if (function_exists('gethostbynamel')) $addresses['IPv4'] = (array) @gethostbynamel($host);
        if (function_exists('dns_get_record') && defined('DNS_AAAA')) {
            foreach ((array) @dns_get_record($host, DNS_AAAA) as $record) {
                if (!empty($record['ipv6'])) $addresses['IPv6'][] = $record['ipv6'];
            }
        }
        $results = [];
        foreach ($addresses as $family=>$ips) {
            $ip = $ips[0] ?? '';
            if (!filter_var($ip, FILTER_VALIDATE_IP)) { $results[] = $family . '：无解析地址'; continue; }
            if (!function_exists('stream_socket_client')) { $results[] = $family . '：服务器禁用 socket 函数'; continue; }
            $target = strpos($ip, ':') !== false ? '[' . $ip . ']' : $ip;
            $errno = 0; $error = '';
            $socket = @stream_socket_client('tcp://' . $target . ':' . $port, $errno, $error, 3, STREAM_CLIENT_CONNECT);
            if (is_resource($socket)) {
                fclose($socket);
                $results[] = $family . '：TCP 连接成功';
            } else {
                $reason = ['cause'=>''];
                self::smtp_debug_diagnostic($error, $reason);
                $results[] = $family . '：' . ($reason['cause'] ?: 'TCP 连接失败') . '（系统码 ' . (int) $errno . '）';
            }
        }
        if (function_exists('curl_init')) {
            // A second network implementation bypasses PHPMailer and WordPress mail hooks.
            $scheme = $settings['smtp_secure'] === 'ssl' ? 'smtps' : 'smtp';
            $protocols = (array) (curl_version()['protocols'] ?? []);
            if (in_array($scheme, $protocols, true)) {
                $results[] = self::curl_connect_diagnostic($scheme . '://' . $host . ':' . $port, '独立 cURL SMTP');
            } else $results[] = '独立 cURL SMTP：服务器 cURL 不支持该协议';
            $results[] = self::curl_connect_diagnostic('https://www.163.com:443', 'HTTPS 443 对照');
        }
        return '探测目标：' . $host . ':' . $port . '；' . implode('；', $results) . '。';
    }

    private static function curl_connect_diagnostic($url, $label) {
        $handle = curl_init($url);
        curl_setopt_array($handle, [CURLOPT_CONNECT_ONLY=>true, CURLOPT_CONNECTTIMEOUT=>4, CURLOPT_TIMEOUT=>5, CURLOPT_RETURNTRANSFER=>true, CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2]);
        $connected = curl_exec($handle);
        $code = curl_errno($handle);
        curl_close($handle);
        if ($connected !== false) return $label . '：连接成功';
        $reasons = [5=>'代理解析失败', 6=>'主机解析失败', 7=>'无法建立连接', 28=>'连接超时', 35=>'TLS 握手失败', 60=>'TLS 证书校验失败'];
        return $label . '：' . ($reasons[$code] ?? '连接失败') . '（cURL ' . (int) $code . '）';
    }

    public static function send_test_mail($subject, $body, $recipient = '') {
        $settings = self::settings();
        $recipient = $recipient !== '' ? sanitize_email($recipient) : self::primary_email();
        if (!is_email($recipient)) {
            set_transient('vela_mail_test_' . get_current_user_id(), ['sent'=>false,'error'=>'请填写有效的测试收件邮箱。'], 10 * MINUTE_IN_SECONDS);
            return false;
        }
        if (($settings['mail_transport'] ?? 'smtp') === 'api') {
            $result = self::deliver($recipient, $subject, $body, ['Content-Type: text/html; charset=UTF-8', 'X-Inquiry-AI: notify']);
            $sent = $result === true;
            $error = $sent ? '' : (is_wp_error($result) ? $result->get_error_message() : '邮件 API 发送失败。');
            set_transient('vela_mail_test_' . get_current_user_id(), ['sent'=>$sent, 'error'=>$error, 'transport'=>'api', 'provider'=>$settings['api_provider']], 10 * MINUTE_IN_SECONDS);
            Vela_Inquiry_Submission::log(0, 'mail_test', $sent ? '邮件 API 已接受测试邮件' : '邮件 API 测试失败', ['error'=>$error, 'transport'=>'api', 'provider'=>$settings['api_provider']]);
            return $sent;
        }
        $error_message = '';
        $diagnostic = ['stage'=>'发送初始化', 'cause'=>''];
        $restore = null;
        $trace = static function ($mailer) use (&$diagnostic, &$restore) {
            $diagnostic['effective'] = [
                'host'=>(string) $mailer->Host, 'port'=>(int) $mailer->Port,
                'encryption'=>(string) $mailer->SMTPSecure, 'transport'=>(string) $mailer->Mailer,
                'auth_enabled'=>(bool) $mailer->SMTPAuth, 'password_loaded'=>$mailer->Password !== '',
                'from_matches_username'=>strcasecmp((string) $mailer->From, (string) $mailer->Username) === 0,
            ];
            $smtp = $mailer->getSMTPInstance();
            $restore = [$mailer, $mailer->SMTPDebug, $mailer->Debugoutput, $smtp, $smtp->do_debug, $smtp->Debugoutput];
            $mailer->SMTPDebug = 3;
            $mailer->Debugoutput = static function ($message, $level) use (&$diagnostic) {
                self::smtp_debug_diagnostic($message, $diagnostic);
            };
        };
        $capture = static function ($error) use (&$error_message) { $error_message = self::mail_error_message($error); };
        add_action('wp_mail_failed', $capture);
        add_action('phpmailer_init', $trace, 999);
        try {
            $result = self::deliver($recipient, $subject, $body, ['Content-Type: text/html; charset=UTF-8', 'X-Inquiry-AI: notify']);
            $sent = $result === true;
            if (is_wp_error($result)) $error_message = $result->get_error_message();
        } finally {
            remove_action('wp_mail_failed', $capture);
            remove_action('phpmailer_init', $trace, 999);
            if ($restore) {
                $restore[0]->SMTPDebug = $restore[1];
                $restore[0]->Debugoutput = $restore[2];
                $restore[3]->do_debug = $restore[4];
                $restore[3]->Debugoutput = $restore[5];
            }
        }
        if (!$sent && $error_message === '') $error_message = '邮件发送失败，请检查 SMTP 配置。';
        if (!$sent && $diagnostic['stage'] === '建立连接' && $settings['mail_transport'] === 'smtp') {
            $diagnostic['network'] = self::smtp_network_diagnostic();
        }
        if (!$sent) $error_message .= ' 最后阶段：' . $diagnostic['stage'] . '。' . ($diagnostic['cause'] !== '' ? '底层原因：' . $diagnostic['cause'] . '。' : '') . ($diagnostic['network'] ?? '') . (isset($diagnostic['effective']) ? ' 实际发送参数：' . wp_json_encode($diagnostic['effective']) : '');
        set_transient('vela_mail_test_' . get_current_user_id(), ['sent'=>(bool) $sent, 'error'=>$error_message, 'diagnostic'=>$diagnostic], 10 * MINUTE_IN_SECONDS);
        Vela_Inquiry_Submission::log(0, 'mail_test', $sent ? '测试邮件已被邮件服务器接受' : '测试邮件发送失败', ['error'=>$error_message, 'diagnostic'=>$diagnostic]);
        return (bool) $sent;
    }

    public function filter_from_name($name) {
        $s = self::settings();
        return $s['mail_transport'] !== 'default' && $s['from_name'] !== '' ? $s['from_name'] : $name;
    }

    public static function assign_and_notify($inquiry_id, $allow_reassign = true, $automatic = false) {
        if (class_exists('Vela_Features') && (!Vela_Features::on('inquiries', true) || ($automatic && !Vela_Features::on('auto_assign')))) return new WP_Error('inquiries_paused', '询盘处理或自动分配已关闭。');
        global $wpdb;
        $inquiry_id = (int) $inquiry_id;
        $inquiries = $wpdb->prefix . 'vela_inquiries';
        $mailboxes = $wpdb->prefix . 'vela_mailboxes';
        $assignments = $wpdb->prefix . 'vela_assignments';

        $inquiry = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$inquiries} WHERE id = %d", $inquiry_id), ARRAY_A);
        if (!$inquiry) return new WP_Error('missing_inquiry', '询盘不存在');

        $active = $wpdb->get_results("SELECT id,email,remark FROM {$mailboxes} WHERE status = 'active' ORDER BY sort_order ASC, id ASC", ARRAY_A);
        if (!$active) {
            $wpdb->update($inquiries, ['status'=>'pending_assign','updated_at'=>current_time('mysql')], ['id'=>$inquiry_id]);
            self::notify_no_mailbox($inquiry);
            return new WP_Error('no_mailbox', '没有可用子邮箱');
        }

        $cursor = (int) get_option('vela_mailbox_cursor', 0);
        $index = $cursor % count($active);
        $mailbox = $active[$index];

        $wpdb->query('START TRANSACTION');
        $claimed = $wpdb->query($wpdb->prepare(
            "UPDATE {$inquiries} SET assigned_mailbox_id = %d, assigned_email = %s, assigned_remark = %s, status = 'assigned', updated_at = %s WHERE id = %d AND assigned_mailbox_id = 0",
            $mailbox['id'], $mailbox['email'], $mailbox['remark'], current_time('mysql'), $inquiry_id
        ));
        if (!$claimed) {
            $wpdb->query('ROLLBACK');
            return true;
        }

        $wpdb->insert($assignments, [
            'inquiry_id'=>$inquiry_id,
            'mailbox_id'=>(int)$mailbox['id'],
            'email'=>$mailbox['email'],
            'remark'=>$mailbox['remark'],
            'status'=>'sending',
            'created_at'=>current_time('mysql'),
            'updated_at'=>current_time('mysql'),
        ], ['%d','%d','%s','%s','%s','%s','%s']);
        $assignment_id = (int) $wpdb->insert_id;
        update_option('vela_mailbox_cursor', $cursor + 1, false);
        $wpdb->query('COMMIT');

        $inquiry['assigned_email'] = $mailbox['email'];
        $inquiry['assigned_remark'] = $mailbox['remark'];
        $sent = self::send_assignment_email($inquiry, $assignment_id);
        if (is_wp_error($sent)) {
            $wpdb->update($assignments, ['status'=>'failed','updated_at'=>current_time('mysql')], ['id'=>$assignment_id]);
            $wpdb->update($inquiries, ['status'=>'assignment_failed','error'=>$sent->get_error_message(),'updated_at'=>current_time('mysql')], ['id'=>$inquiry_id]);
            Vela_Inquiry_Submission::log($inquiry_id, 'mail_failed', '询盘分配邮件发送失败', ['error'=>$sent->get_error_message()]);
            $settings = self::settings();
            if (!empty($settings['auto_reassign']) && $allow_reassign) {
                $wpdb->update($inquiries, ['assigned_mailbox_id'=>0,'assigned_email'=>'','assigned_remark'=>'','status'=>'analyzed','updated_at'=>current_time('mysql')], ['id'=>$inquiry_id]);
                return self::assign_and_notify($inquiry_id, false, $automatic);
            }
            return $sent;
        }

        $wpdb->update($assignments, ['status'=>self::$assignment_delivered ? 'sent' : 'skipped','updated_at'=>current_time('mysql')], ['id'=>$assignment_id]);
        Vela_Inquiry_Submission::log($inquiry_id, 'assigned', self::$assignment_delivered ? '询盘已分配，邮件通道已接受通知' : '询盘已分配；通知已关闭、暂停或未发送，详见日志', ['mailbox'=>$mailbox['email']]);
        return true;
    }

    private static function daily_send_count_key() {
        return 'vela_daily_send_count_' . current_time('Ymd');
    }

    private static function daily_limit_reached(array $settings) {
        $limit = (int) ($settings['daily_send_limit'] ?? 0);
        if ($limit <= 0) return false;
        return (int) get_option(self::daily_send_count_key(), 0) >= $limit;
    }

    private static function increment_daily_send_count() {
        $key = self::daily_send_count_key();
        update_option($key, (int) get_option($key, 0) + 1, false);
    }

    private static function send_assignment_email(array $inquiry, $assignment_id = 0) {
        self::$assignment_delivered = false;
        $child = !class_exists('Vela_Features') || Vela_Features::on('notify_child', true);
        $primary = !class_exists('Vela_Features') || Vela_Features::on('notify_primary', true);
        if (!$child && !$primary) return true;
        $s = self::settings();
        if (self::daily_limit_reached($s)) {
            return new WP_Error('daily_limit', '已达到每日询盘通知发送上限。');
        }

        $to = (string) $inquiry['assigned_email'];
        $vars = self::assignment_vars($inquiry);
        $same_recipient = strcasecmp($to, self::primary_email()) === 0;
        $child_vars = array_merge($vars, ['assigned_email'=>'', 'assigned_remark'=>'']);
        $manager_view = $same_recipient && $primary;
        $subject = Vela_Email_Templates::render(Vela_Email_Templates::get($manager_view ? 'assignment_subject' : 'inquiry_subject'), $manager_view ? $vars : $child_vars);
        $body = Vela_Email_Templates::render(Vela_Email_Templates::get($manager_view ? 'assignment_body' : 'inquiry_body'), $manager_view ? $vars : $child_vars);
        $headers = [
            'Content-Type: text/html; charset=UTF-8',
            'X-Inquiry-AI: notify',
        ];
        if (is_email($inquiry['email'] ?? '')) $headers[] = 'Reply-To: ' . sanitize_email($inquiry['email']);
        $attachments = self::attachment_paths($inquiry);
        if ($child) {
            $sent = self::deliver_notification($to, $subject, $body, $headers, $attachments, $s, true, $manager_view ? 'notify_primary' : 'notify_child');
            if (is_wp_error($sent)) {
                if ($sent->get_error_code() === 'notification_paused') return true;
                return $sent;
            }
        }

        if ($primary && (!$same_recipient || !$child)) {
            $subject = Vela_Email_Templates::render(Vela_Email_Templates::get('assignment_subject'), $vars);
            $body = Vela_Email_Templates::render(Vela_Email_Templates::get('assignment_body'), $vars);
            $primary_sent = self::deliver_notification(self::primary_email(), $subject, $body, $headers, $attachments, $s, !self::$assignment_delivered, 'notify_primary');
            // Child delivery succeeded: a failed manager notice must never reassign or resend that lead.
            if (is_wp_error($primary_sent)) Vela_Inquiry_Submission::log((int) $inquiry['id'], 'primary_mail_failed', '分配已保留；主邮箱通知未发送，未触发改派', ['assignment_id'=>(int) $assignment_id,'error'=>$primary_sent->get_error_message()]);
        }
        return true;
    }

    private static function deliver_notification($to, $subject, $body, array $headers, array $attachments, array $s, $count_delivery = true, $feature = 'notify_child') {
        // The two recipient views are one inquiry notification, as the former To + Cc was.
        if ($count_delivery && self::daily_limit_reached($s)) return new WP_Error('daily_limit', '已达到每日询盘通知发送上限。');
        $attempts = max(1, (int) ($s['retry_limit'] ?? 1));
        $interval = max(0, (int) ($s['retry_interval'] ?? 0));
        $sent = false;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            if (class_exists('Vela_Features') && !Vela_Features::on($feature, true)) return new WP_Error('notification_paused', '询盘通知已暂停。');
            $sent = self::deliver($to, $subject, $body, $headers, $attachments);
            if ($sent === true) {
                self::$assignment_delivered = true;
                if ($count_delivery) self::increment_daily_send_count();
                return true;
            }
            if ($attempt < $attempts && $interval > 0) sleep($interval);
        }

        return is_wp_error($sent) ? $sent : new WP_Error('send_failed', '邮件发送失败，已按设置重试。请检查邮件连接与日志。');
    }
    private static function assignment_vars(array $inquiry) {
        return [
            'assigned_email' => esc_html((string) ($inquiry['assigned_email'] ?? '')),
            'assigned_remark' => esc_html((string) (($inquiry['assigned_remark'] ?? '') ?: '未填写')),
            'grade' => esc_html(strtoupper((string) $inquiry['grade'])),
            'score' => esc_html((string) $inquiry['score']),
            'background_html' => self::background_html($inquiry),
            'summary_html' => self::summary_html($inquiry),
            'form_html' => self::form_html($inquiry),
            'conclusion_html' => Vela_Inquiry_Presentation::conclusion_html($inquiry),
            'detail_url' => esc_url(Vela_Inquiry_Presentation::detail_url($inquiry)),
            'attachment_names' => esc_html(self::attachment_names($inquiry)),
            'page_url' => esc_html((string) $inquiry['page_url']),
            'created_at' => esc_html((string) $inquiry['created_at']),
            'inquiry_id' => esc_html((string) $inquiry['id']),
            'subject' => esc_html((string) ($inquiry['subject'] ?: '新询盘')),
        ];
    }

    private static function background_html(array $inquiry) {
        $result = self::background_result($inquiry);
        return self::background_sections_html($result);
    }

    private static function background_result(array $inquiry) {
        $background = json_decode((string) $inquiry['background_result'], true);
        $background = is_array($background) ? $background : [];
        $result = is_array($background['result'] ?? null) ? $background['result'] : [];
        // Older records stored the background object directly under result.
        return is_array($result['background'] ?? null) ? $result['background'] : $result;
    }

    private static function background_sections_html(array $result) {
        $facts = is_array($result['facts'] ?? null) ? $result['facts'] : [];
        $not_found = is_array($result['not_found'] ?? null) ? $result['not_found'] : [];
        ob_start(); ?>
        <?php echo self::background_verification_html($result); ?>
        <?php if ($facts) : ?>
            <ul><?php foreach ($facts as $fact) : echo self::background_fact_html($fact); endforeach; ?></ul>
        <?php else : ?><p>暂无已核实背调信息。</p><?php endif; ?>
        <?php if ($not_found) : ?><p><strong>未找到：</strong><?php echo esc_html(implode('；', $not_found)); ?></p><?php endif; ?>
        <?php if (!empty($result['risk_labels'])) : ?><p><strong>风险标签：</strong><?php echo esc_html(implode('、', (array)$result['risk_labels'])); ?></p><?php endif; ?>
        <?php
        return ob_get_clean();
    }

    private static function background_verification_html(array $result) {
        ob_start();
        if (!empty($result['verification_status'])) : $labels=['verified'=>'已核实','partial'=>'部分核实','unverified'=>'待核实','unavailable'=>'核实未完成','not_needed'=>'无需核实']; ?>
            <p><strong>客户信息核实：</strong><?php echo esc_html($labels[$result['verification_status']] ?? '待核实'); ?>（不影响采购需求意向）</p>
            <p><?php echo esc_html((string)($result['reason'] ?? '')); ?></p>
        <?php endif;
        return ob_get_clean();
    }

    private static function background_fact_html($fact) {
        ob_start(); ?>
                <li>
                    <?php echo esc_html((string)($fact['value'] ?? '')); ?>
                    <em>（<?php echo esc_html((string)($fact['status'] ?? 'unknown')); ?><?php if (!empty($fact['source_count'])) echo ' · ' . (int)$fact['source_count'] . ' 来源'; ?>）</em>
                    <?php if (!empty($fact['source_url'])) : ?><br><a href="<?php echo esc_url($fact['source_url']); ?>"><?php echo esc_html($fact['source_url']); ?></a><?php endif; ?>
                    <?php if (!empty($fact['snippet'])) : ?><br><small><?php echo esc_html($fact['snippet']); ?></small><?php endif; ?>
                </li>
            <?php
        return ob_get_clean();
    }

    private static function summary_html(array $inquiry) {
        $background = json_decode((string) $inquiry['background_result'], true);
        $result = is_array($background['result'] ?? null) ? $background['result'] : [];
        $summary = is_array($result['summary'] ?? null) ? $result['summary'] : [];
        ob_start(); ?>
        <?php if (is_array($result['demand'] ?? null)) : $demand=$result['demand']; $labels=['high'=>'高意向','valid'=>'有效需求','low'=>'低意向','spam'=>'垃圾']; ?>
            <p><strong>采购意向：</strong><?php echo esc_html($labels[$demand['grade']] ?? '待复核'); ?> · 评分 <?php echo (int)$demand['score']; ?> · 需求置信度 <?php echo (int)$demand['confidence']; ?>%</p>
            <p><?php echo esc_html($demand['reason']); ?></p>
            <?php foreach (['signals'=>'意向信号','missing'=>'待补充需求','next_steps'=>'建议跟进'] as $key=>$label) : if (empty($demand[$key])) continue; ?>
                <p><strong><?php echo esc_html($label); ?>：</strong><?php echo esc_html(implode('；',$demand[$key])); ?></p>
            <?php endforeach; ?>
        <?php endif; ?>
        <dl>
            <?php foreach (['need'=>'客户要什么','products'=>'产品','specifications'=>'规格','quantity'=>'数量','destination'=>'目的国','timeline'=>'时间要求','budget'=>'预算线索'] as $key=>$label) : ?>
                <dt><strong><?php echo esc_html($label); ?></strong></dt><dd><?php echo esc_html((string)($summary[$key] ?? '未提供')); ?></dd>
            <?php endforeach; ?>
        </dl>
        <?php return ob_get_clean();
    }

    private static function form_html(array $inquiry) {
        return Vela_Inquiry_Presentation::form_html($inquiry);
    }

    private static function attachment_names(array $inquiry) {
        $files = json_decode((string) $inquiry['attachments'], true);
        $names = [];
        foreach ((array) $files as $file) {
            if (!empty($file['name'])) $names[] = (string) $file['name'];
        }
        return $names ? implode('、', $names) : '无';
    }
    private static function attachment_paths(array $inquiry) {
        $files = json_decode((string) $inquiry['attachments'], true);
        $paths = [];
        foreach ((array) $files as $file) {
            if (is_array($file)) {
                // Read legacy files in place; only a durable row migration may move them.
                $path = Vela_Inquiry_Attachments::path($file, false);
                if ($path) $paths[] = $path;
            }
        }
        return $paths;
    }

    private static function notify_no_mailbox(array $inquiry) {
        if (class_exists('Vela_Features') && !Vela_Features::on('notify_primary', true)) return;
        $s = self::settings();
        $vars = self::assignment_vars($inquiry);
        $subject = Vela_Email_Templates::render(Vela_Email_Templates::get('no_mailbox_subject'), $vars);
        $body = Vela_Email_Templates::render(Vela_Email_Templates::get('no_mailbox_body'), $vars);
        $result = !self::daily_limit_reached($s) ? self::deliver(self::primary_email(), $subject, $body, ['Content-Type: text/html; charset=UTF-8', 'X-Inquiry-AI: notify']) : false;
        if ($result === true) {
            self::increment_daily_send_count();
        }
    }

    public static function send_report_mail($recipient, $subject, $body, array $attachments = []) {
        if (class_exists('Vela_Features') && !Vela_Features::on('reports', true)) return new WP_Error('report_disabled', '周期报表总开关已关闭。');
        if (!is_email($recipient)) return new WP_Error('report_recipient', '主邮箱无效，请先保存有效邮箱。');
        $s = self::settings();
        if (self::daily_limit_reached($s)) return new WP_Error('daily_limit', '已达到每日询盘通知发送上限，请在额度恢复后重试。');
        $sent = self::deliver($recipient, $subject, $body, ['Content-Type: text/html; charset=UTF-8', 'X-Inquiry-AI: notify'], $attachments);
        if ($sent === true) self::increment_daily_send_count();
        return $sent;
    }

    public function cleanup() {
        global $wpdb;
        $s = self::settings();
        $days = (int) $s['retention_days'];
        $time = gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS);

        // Expired search cache is always removed, even when inquiry retention is disabled.
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}vela_search_cache WHERE expires_at < %s", gmdate('Y-m-d H:i:s')));

        if ($days <= 0) return;
        $rows = $wpdb->get_results($wpdb->prepare("SELECT id, attachments FROM {$wpdb->prefix}vela_inquiries WHERE created_at < %s", $time), ARRAY_A);
        foreach ((array) $rows as $row) {
            $id = (int) $row['id'];
            $deleted = $wpdb->delete($wpdb->prefix . 'vela_inquiries', ['id'=>$id, 'attachments'=>$row['attachments']], ['%d','%s']);
            if (!$deleted) continue;
            $files = json_decode((string) $row['attachments'], true);
            foreach ((array) $files as $file) {
                if (is_array($file)) Vela_Inquiry_Attachments::delete($file);
            }
            $wpdb->delete($wpdb->prefix . 'vela_background_checks', ['inquiry_id'=>$id], ['%d']);
            $wpdb->delete($wpdb->prefix . 'vela_assignments', ['inquiry_id'=>$id], ['%d']);
            $wpdb->delete($wpdb->prefix . 'vela_usage_metrics', ['inquiry_id'=>$id], ['%d']);
        }
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}vela_logs WHERE created_at < %s", $time));
    }
}


