<?php
if (!defined('ABSPATH')) exit;

/** Readable, escaped inquiry content shared by the detail page and HTML email. */
final class Vela_Inquiry_Presentation {

    private static function text($value) {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    public static function detail_url(array $inquiry) {
        return admin_url('admin.php?page=vela-inquiry&tab=inquiries&view=' . (int) ($inquiry['id'] ?? 0));
    }

    public static function form_html(array $inquiry) {
        $fields = [];
        $labels = ['name'=>'姓名','email'=>'邮箱','phone'=>'电话','company'=>'公司','country'=>'国家 / 地区','website'=>'网站','subject'=>'询盘主题'];
        foreach ($labels as $key => $label) {
            $value = self::text($inquiry[$key] ?? '');
            if ($value !== '') $fields[$label] = $value;
        }
        $raw = json_decode((string) ($inquiry['raw'] ?? ''), true);
        $product_id = (int) ($inquiry['product_id'] ?? 0);
        if ($product_id && function_exists('get_post_status') && get_post_status($product_id) === 'publish') {
            $title = get_the_title($product_id);
            if (is_string($title) && $title !== '') $fields['关联产品'] = $title;
        }
        // Show additional customer fields as text, never internal submission credentials or JSON.
        $excluded = array_merge(array_keys($labels), ['message','source','page_url','product_id','action','attachments','files','ip','user_agent','content_hash']);
        foreach (is_array($raw) ? $raw : [] as $key => $value) {
            if (!is_string($key) || in_array($key, $excluded, true) || preg_match('/(?:^_|secret|token|nonce|password|captcha|honeypot|authorization|api.?key|access.?key|credential)/i', $key)) continue;
            if (is_array($value)) $value = implode('、', array_filter(array_map([__CLASS__, 'text'], $value), 'strlen'));
            $value = self::text($value);
            if ($value !== '') $fields[$key] = $value;
        }
        ob_start(); ?>
        <div class="ss-inquiry-form" style="color:#243247;font-family:Arial,'Microsoft YaHei',sans-serif;font-size:14px;line-height:1.75;overflow-wrap:anywhere;word-break:break-word;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="width:100%;table-layout:fixed;border-collapse:collapse;">
                <?php foreach ($fields as $label => $value) : ?>
                <tr><th scope="row" align="left" valign="top" style="width:96px;padding:11px 12px 11px 0;border-bottom:1px solid #edf1f6;color:#64748b;font-size:13px;font-weight:400;"><?php echo esc_html($label); ?></th><td style="padding:11px 0;border-bottom:1px solid #edf1f6;overflow-wrap:anywhere;word-break:break-word;"><?php echo nl2br(esc_html($value)); ?></td></tr>
                <?php endforeach; ?>
            </table>
            <div style="padding-top:20px;"><h3 style="margin:0 0 10px;color:#64748b;font-size:13px;font-weight:400;">需求内容</h3><div style="padding:16px 18px;background:#f6f8fc;border:1px solid #e8edf5;border-radius:8px;line-height:1.9;"><?php echo nl2br(esc_html(self::text($inquiry['message'] ?? '') ?: '未填写需求内容')); ?></div></div>
            <?php $files = json_decode((string) ($inquiry['attachments'] ?? ''), true); $files = is_array($files) ? array_filter($files, 'is_array') : []; if ($files) : ?>
            <div style="padding-top:16px;color:#64748b;font-size:13px;">附件：<?php $names = []; foreach ($files as $file) { $name = self::text($file['name'] ?? ''); if ($name !== '') $names[] = esc_html($name); } echo implode('、', $names) ?: '请在详情中查看'; ?></div>
            <?php endif; ?>
        </div>
        <?php return ob_get_clean();
    }

    public static function conclusion_html(array $inquiry) {
        $stored = json_decode((string) ($inquiry['background_result'] ?? ''), true);
        $result = is_array($stored['result'] ?? null) ? $stored['result'] : [];
        $demand = is_array($result['demand'] ?? null) ? $result['demand'] : $result;
        $legacy = $result && (($result['analysis_version'] ?? 0) !== 2 || !is_array($result['demand'] ?? null));
        $verification = is_array($result['background'] ?? null) ? $result['background'] : [];
        $grade = self::text($demand['grade'] ?? $inquiry['grade'] ?? 'review');
        $labels = ['high'=>'高意向','valid'=>'有效需求','low'=>'低意向','spam'=>'垃圾 / 无关','review'=>'待复核'];
        $status_labels = ['verified'=>'已核实','partial'=>'部分核实','unverified'=>'待核实','unavailable'=>'核实未完成','not_needed'=>'无需核实'];
        $steps = is_array($demand['next_steps'] ?? null) ? array_values(array_filter(array_map([__CLASS__, 'text'], $demand['next_steps']), 'strlen')) : [];
        ob_start(); ?>
        <div style="padding:20px;background:#f0f6ff;border:1px solid #dbe8ff;border-radius:10px;color:#243247;font-size:14px;line-height:1.8;overflow-wrap:anywhere;">
            <p style="margin:0 0 8px;font-size:16px;font-weight:700;"><?php echo $legacy ? '历史综合结论 · ' : ''; echo esc_html($labels[$grade] ?? '待复核'); ?> <span style="font-size:13px;color:#64748b;font-weight:400;">· <?php echo (int) ($demand['score'] ?? $inquiry['score'] ?? 0); ?> 分</span></p>
            <p style="margin:0;"><?php echo esc_html(self::text($demand['reason'] ?? '') ?: '分析尚未完成，请进入详情查看处理进度。'); ?></p>
            <?php if ($verification) : ?><p style="margin:12px 0 0;color:#64748b;font-size:13px;"><strong style="color:#475569;">客户信息：</strong><?php echo esc_html($status_labels[$verification['verification_status'] ?? ''] ?? '待核实'); ?><?php $reason = self::text($verification['reason'] ?? ''); if ($reason !== '') echo ' · ' . esc_html($reason); ?></p><?php endif; ?>
            <?php if ($steps) : ?><p style="margin:12px 0 0;"><strong>建议下一步：</strong><?php echo esc_html($steps[0]); ?></p><?php endif; ?>
            <?php if ($legacy) : ?><p style="margin:10px 0 0;font-size:12px;color:#64748b;">旧版综合评分包含客户背景，请在详情中重新分析后判断独立采购意向。</p><?php endif; ?>
        </div>
        <?php return ob_get_clean();
    }
}
