<?php
if (!defined('ABSPATH')) exit;

final class Vela_Inquiry_Report_Settings {
    public static function render() {
        $settings = Vela_Inquiry_Reports::settings();
        $weekdays = [1=>'星期一',2=>'星期二',3=>'星期三',4=>'星期四',5=>'星期五',6=>'星期六',7=>'星期日'];
        ?>
        <div id="ss-setting-reports" data-setting="周期报表" class="ss-settings-panel ss-card bg-white border border-slate-200 rounded-2xl overflow-hidden">
            <div class="ss-card-header px-6 py-4 border-b border-slate-100 bg-slate-50/70"><h2 class="text-[18px] font-bold text-slate-800 m-0">周期报表</h2><p class="ss-panel-description">询盘概况与垃圾询盘明细。日报、周报、月报可分别开启，修改后保存生效。</p></div>
            <div class="ss-card-body p-6 space-y-5">
                <?php if (class_exists('Vela_Features')) { Vela_Admin_UI::toggle('feature_controls[reports]', '周期报表总开关', Vela_Features::saved('reports')); Vela_Features::notice('reports'); } ?>
                <p class="ss-field-help">关闭总开关暂停全部报表并清除排程，保留下方周期选择；预览仍可使用，重新开启只安排下个发送时间，不补发历史周期。</p>
                <p class="ss-field-help">按网站时区 <strong><?php echo esc_html(wp_timezone_string()); ?></strong> 统计：日报为昨天，周报为上周一至周日，月报为上个自然月。发送至主邮箱 <strong><?php echo esc_html(Vela_Inquiry_Mailer::primary_email()); ?></strong>。实际执行取决于站点定时任务触发，低流量站点可能延迟。</p>
                <?php if (!array_key_exists('report_schedules', (array) get_option('vela_inquiry_settings', []))) : ?><p class="ss-field-help">旧版自动日报已改为显式开关，本次升级后默认关闭，请按需要开启并保存。</p><?php endif; ?>
                <div class="vela-report-grid">
                <?php foreach (Vela_Inquiry_Reports::types() as $type => $label) : $item = $settings['schedules'][$type]; $next = Vela_Queue::next_scheduled(Vela_Inquiry_Reports::hook($type)); ?>
                    <div class="vela-report-card">
                        <?php Vela_Admin_UI::toggle('report_schedules[' . $type . '][enabled]', $label, $item['enabled']); ?>
                        <?php if ($type === 'weekly') : ?>
                        <label for="vela-report-weekday">每周发送日</label><select id="vela-report-weekday" name="report_schedules[weekly][day]" class="w-full"><?php foreach ($weekdays as $day => $name) : ?><option value="<?php echo (int) $day; ?>" <?php selected($day, $item['day']); ?>><?php echo esc_html($name); ?></option><?php endforeach; ?></select>
                        <?php elseif ($type === 'monthly') : ?>
                        <label for="vela-report-monthday">每月发送日</label><select id="vela-report-monthday" name="report_schedules[monthly][day]" class="w-full"><?php for ($day = 1; $day <= 28; $day++) : ?><option value="<?php echo $day; ?>" <?php selected($day, $item['day']); ?>>每月 <?php echo $day; ?> 日</option><?php endfor; ?></select><p class="ss-field-help">可选 1–28 日，确保每个月都能执行。</p>
                        <?php endif; ?>
                        <label for="vela-report-time-<?php echo esc_attr($type); ?>">发送时间</label><input id="vela-report-time-<?php echo esc_attr($type); ?>" type="time" required name="report_schedules[<?php echo esc_attr($type); ?>][time]" value="<?php echo esc_attr($item['time']); ?>" class="w-full">
                        <p class="ss-field-help">已保存状态：<?php echo !$item['enabled'] ? '关闭' : ($settings['enabled'] ? '开启' : '已选开启；因报表总开关关闭而暂停'); ?><br>下次发送：<?php echo $settings['enabled'] && $item['enabled'] && $next ? esc_html(wp_date('Y-m-d H:i', (int) $next, wp_timezone())) : '未安排'; ?></p>
                    </div>
                <?php endforeach; ?>
                </div>
                <?php Vela_Admin_UI::toggle('report_skip_empty', '没有询盘时跳过发送', $settings['skip_empty']); ?>
                <p class="ss-field-help">按全部询盘数量判断；有有效询盘、没有垃圾询盘时，仍发送概况。</p>
                <?php Vela_Admin_UI::toggle('report_csv', '附带垃圾询盘 CSV 明细', $settings['csv']); ?>
                <p class="ss-field-help">正文最多 50 条，附件最多最近 5,000 条，总数统计完整周期。附件仅在发送时临时生成，处理结束后清理。与询盘通知共用每日发送上限；关闭 Vela 邮件服务商时，使用 WordPress 当前邮件通道。</p>
                <div class="vela-report-actions">
                    <label for="vela-report-type">操作报表</label><select id="vela-report-type" name="report_type" form="vela-report-action-form"><?php foreach (Vela_Inquiry_Reports::types() as $type => $label) : ?><option value="<?php echo esc_attr($type); ?>"><?php echo esc_html($label); ?></option><?php endforeach; ?></select>
                    <button type="submit" form="vela-report-action-form" formtarget="_blank" name="report_action" value="preview" class="ss-button">预览上一完整周期</button>
                    <button type="submit" form="vela-report-action-form" name="report_action" value="send" class="ss-button">发送 / 重试上一周期</button>
                </div>
                <p class="ss-field-help">预览不会发邮件。手动发送须先开启对应报表并保存；仅失败记录允许重试，已发送或已跳过的周期不会重复发送。预览及发送均使用已保存的模板。</p>
                <h3>最近执行记录</h3>
                <div class="overflow-x-auto"><table class="widefat striped"><thead><tr><th>报表 / 周期</th><th>总数 / 垃圾</th><th>状态</th><th>执行时间 / 说明</th></tr></thead><tbody>
                <?php $rows = Vela_Inquiry_Reports::recent(); $labels = ['processing'=>'处理中 / 状态待核实', 'sent'=>'已发送', 'failed'=>'失败，可重试', 'skipped'=>'空周期已跳过']; foreach ($rows as $row) : $result = json_decode((string) $row['result'], true); ?>
                    <tr><td><?php echo esc_html(Vela_Inquiry_Reports::types()[$row['report_type']] ?? $row['report_type']); ?><br><?php echo esc_html(substr($row['period_start'], 0, 10) . ' ～ ' . (new DateTimeImmutable($row['period_end'], wp_timezone()))->modify('-1 second')->format('Y-m-d')); ?></td><td><?php echo (int) $row['total_count']; ?> / <?php echo (int) $row['spam_count']; ?></td><td><?php echo esc_html($labels[$row['status']] ?? $row['status']); ?></td><td><?php echo esc_html($row['updated_at']); ?><br><?php echo esc_html($result['message'] ?? '任务已领取；如长时间停留，请核对邮箱和邮件通道。'); ?></td></tr>
                <?php endforeach; if (!$rows) : ?><tr><td colspan="4">尚无执行记录。可先预览，再开启所需报表。</td></tr><?php endif; ?>
                </tbody></table></div>
                <p class="ss-field-help">处理中的任务不会自动重发；发送通道接受邮件不代表一定投递到收件箱。记录保留最近 15 条展示，旧版日报记录仍保留在原表。</p>
            </div>
        </div>
        <?php
    }
}
