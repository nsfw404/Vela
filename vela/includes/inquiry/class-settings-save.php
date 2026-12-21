<?php
if (!defined('ABSPATH')) exit;

/** Parse and persist inquiry, AI, search, and mail settings after credential checks. */
final class Vela_Inquiry_Settings_Save {

    private function inquiry_settings() {
        return wp_parse_args((array)get_option('vela_inquiry_settings', Vela_Inquiry_Schema::inquiry_defaults()), Vela_Inquiry_Schema::inquiry_defaults());
    }

    private function ai_settings() {
        return wp_parse_args((array)get_option('vela_ai_settings', Vela_Inquiry_Schema::ai_defaults()), Vela_Inquiry_Schema::ai_defaults());
    }

    private function search_settings() {
        $provider_defaults = ['enabled'=>false,'api_key'=>'','endpoint'=>'','params'=>''];
        $defaults = [
            'serper'=>$provider_defaults,
            'tavily'=>$provider_defaults,
            'brave'=>$provider_defaults,
            'bing'=>$provider_defaults,
            'google'=>array_merge($provider_defaults, ['cx'=>'']),
        ];
        $stored = (array)get_option('vela_search_settings', []);
        foreach ($defaults as $provider=>$default) $defaults[$provider] = wp_parse_args((array)($stored[$provider] ?? []), $default);
        return $defaults;
    }

    private function validate_feature_fields(array $post) {
        if (class_exists('Vela_Features') && isset($post['feature_controls'])
            && !Vela_Features::save_fields(wp_unslash($post['feature_controls']), false)) {
            return new WP_Error('invalid_feature_controls', '功能开关参数无效，请重新载入设置。');
        }
        return true;
    }

    private function encrypt_secret($value, $message) {
        $encrypted = Vela_Inquiry_Crypto::encrypt($value);
        if (is_wp_error($encrypted) || !is_string($encrypted) || strpos($encrypted, 'v1:') !== 0) {
            return new WP_Error('credential_encryption_failed', $message);
        }
        return $encrypted;
    }

    private function prepare_ai_key(array $post, array $old_ai) {
        if (!empty($post['api_key'])) {
            return $this->encrypt_secret((string)wp_unslash($post['api_key']), '模型凭据加密失败，原设置保留。');
        }
        $old_key = $old_ai['api_key'] ?? '';
        if (Vela_Inquiry_Crypto::is_legacy_plaintext($old_key)) {
            $legacy = Vela_Inquiry_Crypto::decrypt($old_key);
            return $this->encrypt_secret($legacy, '旧版模型凭据迁移失败，原设置保留。');
        }
        return $old_key;
    }

    private function prepare_search_keys(array $post, array $old_search) {
        $input = isset($post['search']) && is_array($post['search']) ? wp_unslash($post['search']) : [];
        $keys = [];
        foreach (['serper','tavily','brave','bing','google'] as $provider) {
            $item = isset($input[$provider]) && is_array($input[$provider]) ? $input[$provider] : [];
            $old_key = $old_search[$provider]['api_key'] ?? '';
            $legacy = empty($item['api_key']) && Vela_Inquiry_Crypto::is_legacy_plaintext($old_key);
            if (empty($item['api_key']) && !$legacy) continue;
            $value = $legacy ? Vela_Inquiry_Crypto::decrypt($old_key) : (string)$item['api_key'];
            $encrypted = $this->encrypt_secret($value, '搜索凭据加密失败；所有原设置均保留。');
            if (is_wp_error($encrypted)) return $encrypted;
            $keys[$provider] = $encrypted;
        }
        return ['input'=>$input,'keys'=>$keys];
    }

    private function prepare_mail_configuration(array $old, array $post) {
        $enabled = Vela_Inquiry_Mail_Settings::enabled();
        $configuration = $enabled
            ? Vela_Inquiry_Mail_Settings::save($old, $post)
            : array_intersect_key($old, array_flip(array_merge(Vela_Inquiry_Mail_Settings::fields(), ['mail_provider','mail_connections','mail_transport','api_provider'])));
        return $configuration;
    }

    private function prepare_prescreen_secret(array $old, array $post) {
        return Vela_Inquiry_Antispam::save_secret($old['prescreen_secret'] ?? '',
            isset($post['prescreen_secret']) ? wp_unslash($post['prescreen_secret']) : '', !empty($post['prescreen_clear_secret']));
    }

    private function prepare(array $post) {
        $feature_error = $this->validate_feature_fields($post);
        if (is_wp_error($feature_error)) return $feature_error;
        $old = $this->inquiry_settings();
        $old_ai = $this->ai_settings();
        $old_search = $this->search_settings();
        $ai_key = $this->prepare_ai_key($post, $old_ai);
        if (is_wp_error($ai_key)) return $ai_key;
        $search = $this->prepare_search_keys($post, $old_search);
        if (is_wp_error($search)) return $search;
        $mail = $this->prepare_mail_configuration($old, $post);
        if (is_wp_error($mail)) return $mail;
        $prescreen = $this->prepare_prescreen_secret($old, $post);
        if (is_wp_error($prescreen)) return $prescreen;
        return ['old'=>$old,'old_ai'=>$old_ai,'old_search'=>$old_search,'ai_key'=>$ai_key,
            'search_input'=>$search['input'],'search_keys'=>$search['keys'],'mail'=>$mail,'prescreen'=>$prescreen,
            'mail_enabled'=>Vela_Inquiry_Mail_Settings::enabled()];
    }

    private function build_submission_rules(array $post, array $old) {
        return [
            'auto_forms'=>!empty($post['auto_forms']),
            'secret'=>isset($post['secret']) ? sanitize_text_field(wp_unslash($post['secret'])) : $old['secret'],
            'ip_whitelist'=>isset($post['ip_whitelist']) ? sanitize_textarea_field(wp_unslash($post['ip_whitelist'])) : '',
            'rate_limit'=>max(1, (int)($post['rate_limit'] ?? 5)),
            'rate_window'=>max(60, (int)($post['rate_window'] ?? 600)),
            'dedupe_window'=>max(0, (int)($post['dedupe_window'] ?? 15)),
        ];
    }

    private function build_prescreen_settings(array $post, array $old, $secret) {
        return [
            'prescreen_enabled'=>isset($post['prescreen_present']) ? !empty($post['prescreen_enabled']) : ($old['prescreen_enabled'] ?? true),
            'prescreen_min_seconds'=>max(0, min(30, (int)($post['prescreen_min_seconds'] ?? ($old['prescreen_min_seconds'] ?? 3)))),
            'prescreen_review_score'=>max(1, min(3, (int)($post['prescreen_review_score'] ?? ($old['prescreen_review_score'] ?? 2)))),
            'prescreen_provider'=>in_array($post['prescreen_provider'] ?? '', ['','turnstile','hcaptcha','recaptcha'], true) ? sanitize_key($post['prescreen_provider'] ?? '') : '',
            'prescreen_site_key'=>sanitize_text_field(wp_unslash($post['prescreen_site_key'] ?? ($old['prescreen_site_key'] ?? ''))),
            'prescreen_secret'=>$secret,
            'retention_days'=>max(0, (int)($post['retention_days'] ?? 0)),
        ];
    }

    private function build_report_settings(array $post, array $old) {
        return [
            'digest_time'=>$old['digest_time'],
            'report_schedules'=>Vela_Inquiry_Reports::clean_schedules(is_array($post['report_schedules'] ?? null) ? wp_unslash($post['report_schedules']) : []),
            'report_skip_empty'=>!empty($post['report_skip_empty']),
            'report_csv'=>!empty($post['report_csv']),
        ];
    }

    private function build_delivery_settings(array $post, array $old, $mail_enabled) {
        return [
            'primary_email'=>sanitize_email(wp_unslash($post['primary_email'] ?? '')),
            'from_email'=>$mail_enabled ? sanitize_email(wp_unslash($post['from_email'] ?? ($old['from_email'] ?? ''))) : ($old['from_email'] ?? ''),
            'from_name'=>$mail_enabled ? sanitize_text_field(wp_unslash($post['from_name'] ?? '')) : ($old['from_name'] ?? ''),
            'retry_limit'=>max(1, (int)($post['retry_limit'] ?? 2)),
            'retry_interval'=>max(0, (int)($post['retry_interval'] ?? 0)),
            'daily_send_limit'=>max(0, (int)($post['daily_send_limit'] ?? 0)),
            'auto_reassign'=>!empty($post['auto_reassign']),
            'verify_source'=>!empty($post['verify_source']),
        ];
    }

    private function build_upload_settings(array $post) {
        return [
            'upload_max_mb'=>max(1, (int)($post['upload_max_mb'] ?? 10)),
            'upload_max_files'=>max(1, (int)($post['upload_max_files'] ?? 5)),
            'allowed_types'=>sanitize_textarea_field(wp_unslash($post['allowed_types'] ?? '')),
        ];
    }

    private function build_inquiry_settings(array $post, array $state) {
        $old = $state['old'];
        return array_merge(
            $this->build_submission_rules($post, $old),
            $this->build_prescreen_settings($post, $old, $state['prescreen']),
            $this->build_report_settings($post, $old),
            $this->build_delivery_settings($post, $old, $state['mail_enabled']),
            $this->build_upload_settings($post),
            $state['mail']
        );
    }

    private function build_ai_runtime(array $post, $api_key) {
        return [
            'provider'=>($post['provider'] ?? 'openai') === 'claude' ? 'claude' : 'openai',
            'base_url'=>esc_url_raw(wp_unslash($post['base_url'] ?? '')) ?: 'https://api.openai.com/v1',
            'api_key'=>$api_key,
            'model'=>sanitize_text_field(wp_unslash($post['model'] ?? '')),
            'timeout'=>max(10, (int)($post['timeout'] ?? 60)),
            'retries'=>max(0, (int)($post['retries'] ?? 1)),
            'max_tokens'=>max(500, (int)($post['max_tokens'] ?? 3000)),
            'temperature'=>max(0, min(2, (float)($post['temperature'] ?? 0.1))),
        ];
    }

    private function build_ai_search_limits(array $post) {
        return [
            'search_results_per_query'=>max(1, (int)($post['search_results_per_query'] ?? 5)),
            'search_total_chars'=>max(1000, (int)($post['search_total_chars'] ?? 30000)),
            'search_timeout'=>max(5, (int)($post['search_timeout'] ?? 20)),
            'search_cache_days'=>max(0, (int)($post['search_cache_days'] ?? 7)),
        ];
    }

    private function build_ai_costs(array $post) {
        return [
            'input_cost_per_m'=>max(0, (float)($post['input_cost_per_m'] ?? 0)),
            'output_cost_per_m'=>max(0, (float)($post['output_cost_per_m'] ?? 0)),
            'search_cost_per_call'=>max(0, (float)($post['search_cost_per_call'] ?? 0)),
            'google_cx'=>'',
        ];
    }

    private function build_ai_settings(array $post, array $state) {
        return array_merge($this->build_ai_runtime($post, $state['ai_key']),
            $this->build_ai_search_limits($post), $this->build_ai_costs($post));
    }

    private function build_search_settings(array $state) {
        $search = [];
        foreach (['serper','tavily','brave','bing','google'] as $provider) {
            $item = isset($state['search_input'][$provider]) && is_array($state['search_input'][$provider]) ? $state['search_input'][$provider] : [];
            $search[$provider] = [
                'enabled'=>!empty($item['enabled']),
                'api_key'=>$state['search_keys'][$provider] ?? ($state['old_search'][$provider]['api_key'] ?? ''),
                'endpoint'=>esc_url_raw($item['endpoint'] ?? ($state['old_search'][$provider]['endpoint'] ?? '')),
                'params'=>sanitize_textarea_field($item['params'] ?? ($state['old_search'][$provider]['params'] ?? '')),
                'cx'=>sanitize_text_field($item['cx'] ?? ($state['old_search'][$provider]['cx'] ?? '')),
            ];
        }
        return $search;
    }

    private function persist(array $post, array $state) {
        update_option('vela_inquiry_settings', $this->build_inquiry_settings($post, $state), false);
        update_option('vela_ai_settings', $this->build_ai_settings($post, $state), false);
        update_option('vela_search_settings', $this->build_search_settings($state), false);
        if (isset($post['ai_prompts']) && is_array($post['ai_prompts'])) {
            $prompts = [];
            foreach (['spam','background','summary'] as $prompt_key) $prompts[$prompt_key] = sanitize_textarea_field(wp_unslash($post['ai_prompts'][$prompt_key] ?? ''));
            update_option('vela_ai_prompts', $prompts, false);
        }
        if (isset($post['email_templates']) && is_array($post['email_templates'])) Vela_Email_Templates::save(wp_unslash($post['email_templates']));
        update_option('vela_uninstall_delete_data', !empty($post['uninstall_delete_data']) ? 'yes' : 'no', false);
        if (class_exists('Vela_Features') && isset($post['feature_controls']) && !Vela_Features::save_fields(wp_unslash($post['feature_controls']))) {
            return new WP_Error('feature_save_failed', '功能开关保存失败，请重新载入设置。');
        }
        if (class_exists('Vela_Features')) Vela_Features::reconcile(); else Vela_Inquiry_Reports::schedule(true);
        return true;
    }

    /** Return true after writes, or WP_Error before writes if validation/encryption fails. */
    public function save(array $post) {
        $state = $this->prepare($post);
        if (is_wp_error($state)) return $state;
        return $this->persist($post, $state);
    }
}
