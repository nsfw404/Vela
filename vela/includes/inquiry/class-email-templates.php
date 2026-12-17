<?php
if (!defined('ABSPATH')) exit;

final class Vela_Email_Templates {

    const OPTION = 'vela_email_templates';

    private static function legacy_defaults() {
        return [
            'assignment_subject' => '【询盘已分配：{{assigned_email}}】{{subject}}',
            'assignment_body' => '<div style="font-family:Arial,sans-serif;line-height:1.7;color:#111827;">
<h2 style="margin:0 0 16px;">询盘已分配</h2>
<p><strong>子邮箱：</strong>{{assigned_email}}</p>
<p><strong>分配备注：</strong>{{assigned_remark}}</p>
<p><strong>分级：</strong>{{grade}}　<strong>评分：</strong>{{score}}</p>
<h3 style="margin-top:24px;">采购需求与意向</h3>
{{summary_html}}
<h3 style="margin-top:24px;">客户信息核实</h3>
{{background_html}}
<h3 style="margin-top:24px;">原始表单内容</h3>
{{form_html}}
<p style="margin-top:16px;"><strong>附件：</strong>{{attachment_names}}</p>
<p style="margin-top:24px;color:#6b7280;font-size:12px;">
来源页面：{{page_url}}<br>
提交时间：{{created_at}}<br>
询盘 ID：{{inquiry_id}}
</p>
</div>',
            'no_mailbox_subject' => '【询盘待分配：无可用子邮箱】{{subject}}',
            'no_mailbox_body' => '<p>询盘 {{inquiry_id}} 已分析为有效/高价值，但当前没有启用状态的子邮箱。</p><p>请前往后台添加或启用子邮箱后重新分配。</p>',
            'digest_subject' => '【垃圾询盘日报】{{date}}',
            'digest_body' => '<h2>垃圾询盘每日汇总</h2><p>日期：{{date}}　数量：{{count}}</p>{{table_html}}',
        ];
    }

    public static function defaults() {
        $content = '<h2 style="margin:24px 0 12px;font-size:16px;color:#243247;">结论</h2>{{conclusion_html}}'
            . '<h2 style="margin:28px 0 8px;font-size:16px;color:#243247;">询盘内容</h2>{{form_html}}'
            . '<p style="margin:28px 0 6px;"><a href="{{detail_url}}" style="display:inline-block;padding:11px 22px;border-radius:7px;background:#2563eb;color:#fff;text-decoration:none;font-size:14px;">查看询盘详情 →</a></p>'
            . '<p style="margin:8px 0 0;font-size:12px;color:#94a3b8;">详情需登录网站后台查看。</p>';
        return [
            'inquiry_subject' => '【新询盘】{{subject}}',
            'inquiry_body' => self::shell('收到新询盘', $content),
            'assignment_subject' => '【询盘已分配：{{assigned_email}}】{{subject}}',
            'assignment_body' => self::shell('询盘分配通知', '<div style="padding:16px 18px;background:#f6f8fc;border:1px solid #e8edf5;border-radius:8px;font-size:14px;line-height:1.8;"><strong>已分配给：</strong>{{assigned_email}}<br><span style="color:#64748b;">负责人 / 备注：{{assigned_remark}}</span></div>' . $content),
            'no_mailbox_subject' => '【询盘待分配：无可用子邮箱】{{subject}}',
            'no_mailbox_body' => self::shell('询盘待分配', '<p style="padding:14px 18px;background:#fffbeb;border:1px solid #fde68a;border-radius:8px;color:#92400e;">当前没有启用的子邮箱，请添加或启用收件人后分配此询盘。</p>' . $content),
            'digest_subject' => '【询盘{{report_type}}】{{date}}',
            'digest_body' => '<div style="max-width:900px;margin:auto;padding:24px;font:14px/1.7 Arial,sans-serif;color:#243247"><h2>询盘{{report_type}}</h2><p>统计周期：{{date}}</p>{{summary_html}}{{table_html}}<p style="color:#64748b">Vela · 详情需登录网站后台查看。</p></div>',
        ];
    }

    private static function shell($title, $content) {
        return '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head><body style="margin:0;padding:24px 12px;background:#f1f5fa;font-family:Arial,\'Microsoft YaHei\',sans-serif;color:#243247;line-height:1.7;">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="width:100%;max-width:680px;margin:0 auto;border-collapse:separate;"><tr><td style="padding:24px;background:#fff;border:1px solid #e2e8f0;border-radius:12px;overflow-wrap:anywhere;word-break:break-word;">'
            . '<p style="margin:0 0 5px;font-size:12px;color:#94a3b8;">询盘 #{{inquiry_id}} · {{created_at}}</p><h1 style="margin:0 0 22px;font-size:22px;color:#172b4d;">' . $title . '</h1>' . $content . '</td></tr></table></body></html>';
    }

    public static function all() {
        $saved = (array) get_option(self::OPTION, []);
        $legacy = self::legacy_defaults();
        $defaults = self::defaults();
        foreach ($legacy as $key => $value) {
            // Replace only untouched historical defaults; preserve deliberate custom templates.
            $value = trim(str_replace("\r\n", "\n", $value));
            $known_defaults = [$value];
            if ($key === 'assignment_body') {
                $known_defaults[] = str_replace(
                    '<h3 style="margin-top:24px;">采购需求与意向</h3>' . "\n{{summary_html}}\n" . '<h3 style="margin-top:24px;">客户信息核实</h3>' . "\n{{background_html}}",
                    '<h3 style="margin-top:24px;">AI 背调结果</h3>' . "\n{{background_html}}\n" . '<h3 style="margin-top:24px;">AI 需求总结</h3>' . "\n{{summary_html}}",
                    $value
                );
            }
            if (isset($saved[$key]) && in_array(trim(str_replace("\r\n", "\n", (string) $saved[$key])), $known_defaults, true)) $saved[$key] = $defaults[$key];
        }
        return wp_parse_args($saved, $defaults);
    }

    public static function get($key) {
        $all = self::all();
        return (string) ($all[$key] ?? '');
    }

    public static function render($template, array $vars) {
        $replacements = [];
        foreach ($vars as $key => $value) {
            $replacements['{{' . $key . '}}'] = (string) $value;
        }
        return strtr((string) $template, $replacements);
    }

    public static function save(array $input) {
        $clean = [];
        $current = self::all();
        foreach (self::defaults() as $key => $default) {
            if (!isset($input[$key]) || !is_string($input[$key])) { $clean[$key] = $current[$key]; continue; }
            $value = $input[$key];
            if (substr($key, -7) === 'subject') $value = sanitize_text_field(wp_unslash($value));
            else $value = wp_unslash($value); // Trusted HTML template; manager capability required.
            $clean[$key] = $value;
        }
        update_option(self::OPTION, $clean, false);
        return $clean;
    }
}
