<?php
if (!defined('ABSPATH')) exit;

/** Calendar reports use site-local boundaries and single events (including DST). */
final class Vela_Inquiry_Reports {
    const MAX_ROWS = 5000;
    const BODY_ROWS = 50;

    public static function types() {
        return ['daily'=>'日报', 'weekly'=>'周报', 'monthly'=>'月报'];
    }

    public function __construct() {
        add_action('update_option_timezone_string', function () { self::schedule(true); });
        add_action('update_option_gmt_offset', function () { self::schedule(true); });
        foreach (self::types() as $type => $label) {
            add_action(self::hook($type), function () use ($type) {
                // Schedule the next calendar occurrence even if delivery fails.
                Vela_Queue::clear(self::hook($type));
                $settings = self::settings();
                // Action Scheduler may still report this in-progress action as
                // "next". Explicitly queue its successor instead of querying it.
                if ($settings['enabled'] && $settings['schedules'][$type]['enabled']) {
                    Vela_Queue::schedule(self::hook($type), [], max(1, self::next_time($type, $settings['schedules'][$type]) - time()));
                }
                self::send($type);
            });
        }
    }

    public static function hook($type) { return 'vela_report_' . $type; }

    public static function defaults() {
        $schedules = [];
        foreach (self::types() as $type => $label) $schedules[$type] = ['enabled'=>false, 'time'=>'09:00', 'day'=>1];
        return $schedules;
    }

    public static function clean_schedules($input) {
        $clean = self::defaults();
        foreach ($clean as $type => &$schedule) {
            $item = is_array($input[$type] ?? null) ? $input[$type] : [];
            $schedule['enabled'] = !empty($item['enabled']);
            $schedule['time'] = is_string($item['time'] ?? null) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $item['time']) ? $item['time'] : '09:00';
            $schedule['day'] = max(1, min($type === 'weekly' ? 7 : 28, (int) ($item['day'] ?? 1)));
        }
        unset($schedule);
        return $clean;
    }

    public static function settings() {
        $saved = (array) get_option('vela_inquiry_settings', []);
        return [
            'enabled'=>!class_exists('Vela_Features') || Vela_Features::on('reports', true),
            'schedules'=>self::clean_schedules((array) ($saved['report_schedules'] ?? [])),
            'skip_empty'=>!array_key_exists('report_skip_empty', $saved) || !empty($saved['report_skip_empty']),
            'csv'=>!empty($saved['report_csv']),
        ];
    }

    public static function now($timestamp = null) {
        return (new DateTimeImmutable('@' . ($timestamp === null ? time() : (int) $timestamp)))->setTimezone(wp_timezone());
    }

    public static function next_time($type, array $schedule, $timestamp = null) {
        if (!isset(self::types()[$type])) return false;
        $now = self::now($timestamp);
        list($hour, $minute) = array_map('intval', explode(':', $schedule['time']));
        $next = $now->setTime($hour, $minute);
        if ($type === 'weekly') $next = $next->modify('monday this week')->modify('+' . ((int) $schedule['day'] - 1) . ' days')->setTime($hour, $minute);
        if ($type === 'monthly') $next = $next->modify('first day of this month')->setDate((int) $next->format('Y'), (int) $next->format('m'), (int) $schedule['day']);
        if ($next <= $now) $next = $next->modify($type === 'daily' ? '+1 day' : ($type === 'weekly' ? '+1 week' : '+1 month'));
        return $next->getTimestamp();
    }

    public static function period($type, $timestamp = null) {
        if (!isset(self::types()[$type])) return new WP_Error('report_type', '无效的报表类型。');
        $today = self::now($timestamp)->setTime(0, 0);
        if ($type === 'weekly') { $end = $today->modify('monday this week'); $start = $end->modify('-1 week'); }
        elseif ($type === 'monthly') { $end = $today->modify('first day of this month'); $start = $end->modify('-1 month'); }
        else { $end = $today; $start = $end->modify('-1 day'); }
        return ['key'=>$type . ':' . $start->format('Y-m-d'), 'start'=>$start->format('Y-m-d H:i:s'), 'end'=>$end->format('Y-m-d H:i:s'), 'last'=>$end->modify('-1 second')->format('Y-m-d'), 'label'=>$start->format('Y-m-d') . ' ～ ' . $end->modify('-1 second')->format('Y-m-d')];
    }

    public static function schedule($reset = false) {
        // Retire the old always-on, partial-day digest.
        if (Vela_Queue::next_scheduled('vela_daily_digest')) Vela_Queue::clear('vela_daily_digest');
        $settings = self::settings();
        foreach ($settings['schedules'] as $type => $item) {
            $hook = self::hook($type);
            $existing = Vela_Queue::next_scheduled($hook);
            if ($reset || ((!$settings['enabled'] || !$item['enabled']) && $existing)) { Vela_Queue::clear($hook); $existing = false; }
            if ($settings['enabled'] && $item['enabled'] && !$existing) Vela_Queue::schedule($hook, [], max(1, self::next_time($type, $item) - time()));
        }
    }

    public static function clear() {
        foreach (self::types() as $type => $label) Vela_Queue::clear(self::hook($type));
        Vela_Queue::clear('vela_daily_digest');
    }

    public static function preview($type) {
        global $wpdb;
        $period = self::period($type);
        if (is_wp_error($period)) return $period;
        $table = $wpdb->prefix . 'vela_inquiries';
        $groups = $wpdb->get_results($wpdb->prepare("SELECT status, grade, COUNT(*) AS amount FROM {$table} WHERE created_at >= %s AND created_at < %s GROUP BY status, grade", $period['start'], $period['end']), ARRAY_A);
        if ($wpdb->last_error) return new WP_Error('report_query', '读取报表数据失败，请检查数据库后重试。');
        $counts = ['total'=>0, 'spam'=>0, 'high'=>0, 'valid'=>0, 'low'=>0, 'other'=>0];
        foreach ((array) $groups as $group) {
            $count = (int) $group['amount'];
            $counts['total'] += $count;
            $key = $group['status'] === 'spam' ? 'spam' : (in_array($group['grade'], ['high','valid','low'], true) ? $group['grade'] : 'other');
            $counts[$key] += $count;
        }
        // Bound both database memory and message size; totals always cover the entire period.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT id, created_at, email, company, LEFT(reason, 1000) AS reason, score, confidence FROM {$table} WHERE status = 'spam' AND created_at >= %s AND created_at < %s ORDER BY created_at DESC, id DESC LIMIT %d", $period['start'], $period['end'], self::MAX_ROWS), ARRAY_A);
        if ($wpdb->last_error) return new WP_Error('report_query', '读取报表明细失败，请检查数据库后重试。');
        $summary = '<p>全部询盘：' . $counts['total'] . ' · 高意向：' . $counts['high'] . ' · 有效：' . $counts['valid'] . ' · 低意向：' . $counts['low'] . ' · 垃圾：' . $counts['spam'] . ' · 待分析 / 其他：' . $counts['other'] . '</p>';
        $html = '<h3>垃圾询盘明细</h3><table cellpadding="8" cellspacing="0" border="1" style="border-collapse:collapse;font-size:13px"><tr><th>时间</th><th>邮箱 / 公司</th><th>理由</th><th>操作</th></tr>';
        foreach (array_slice((array) $rows, 0, self::BODY_ROWS) as $row) {
            $reason = wp_html_excerpt((string) $row['reason'], 300, '…');
            $url = Vela_Inquiry_Presentation::detail_url($row);
            $html .= '<tr><td>' . esc_html($row['created_at']) . '</td><td>' . esc_html($row['email']) . '<br>' . esc_html($row['company']) . '</td><td>' . esc_html($reason) . '</td><td><a href="' . esc_url($url) . '">查看</a></td></tr>';
        }
        if (!$rows) $html .= '<tr><td colspan="4">本周期暂无垃圾询盘</td></tr>';
        $html .= '</table><p>正文最多列出 ' . self::BODY_ROWS . ' 条；CSV 最多列出最近 ' . self::MAX_ROWS . ' 条垃圾询盘，理由最多 1,000 字。总数不受明细上限影响，数据以生成时的分析状态为准。</p>';
        $vars = ['report_type'=>esc_html(self::types()[$type]), 'date'=>esc_html($period['label']), 'period_start'=>substr($period['start'], 0, 10), 'period_end'=>$period['last'], 'count'=>$counts['spam'], 'total_count'=>$counts['total'], 'summary_html'=>$summary, 'table_html'=>$html];
        return ['type'=>$type, 'period'=>$period, 'counts'=>$counts, 'rows'=>(array) $rows, 'subject'=>Vela_Email_Templates::render(Vela_Email_Templates::get('digest_subject'), $vars), 'body'=>Vela_Email_Templates::render(Vela_Email_Templates::get('digest_body'), $vars)];
    }

    /** Prefix spreadsheet formulas, including whitespace/control-character prefixes. */
    public static function csv_cell($value) {
        $value = (string) $value;
        return preg_match('/^[\x00-\x20]*[=+@-]/u', $value) || preg_match('/^[\t\r\n]/', $value) ? "'" . $value : $value;
    }

    public static function csv_file(array $rows) {
        $directory = realpath(sys_get_temp_dir());
        if (!$directory || !is_writable($directory)) return new WP_Error('report_csv', '无法创建报表临时附件。');
        foreach ([ABSPATH, defined('WP_CONTENT_DIR') ? WP_CONTENT_DIR : ABSPATH] as $public_root) {
            $public_root = realpath($public_root);
            if (!$public_root) continue;
            $temp_normalized = strtolower(str_replace('\\', '/', $directory)) . '/';
            $root_normalized = rtrim(strtolower(str_replace('\\', '/', $public_root)), '/') . '/';
            if (strpos($temp_normalized, $root_normalized) === 0) return new WP_Error('report_csv', '系统临时目录位于网站目录内，请配置私有临时目录后再启用 CSV。');
        }
        $temporary = tempnam($directory, 'vela-report-');
        if (!$temporary) return new WP_Error('report_csv', '无法创建报表临时附件。');
        $path = $temporary . '.csv';
        if (realpath(dirname($temporary)) !== $directory || !rename($temporary, $path)) { @unlink($temporary); return new WP_Error('report_csv', '无法创建报表临时附件。'); }
        @chmod($path, 0600);
        $stream = fopen($path, 'wb');
        if (!$stream) { @unlink($path); return new WP_Error('report_csv', '无法写入报表临时附件。'); }
        $ok = fwrite($stream, "\xEF\xBB\xBF") !== false;
        $ok = fputcsv($stream, ['time','email','company','reason','score','confidence'], ',', '"', '') !== false && $ok;
        foreach ($rows as $row) {
            $cells = [];
            foreach (['created_at','email','company','reason','score','confidence'] as $key) $cells[] = self::csv_cell($row[$key] ?? '');
            if (fputcsv($stream, $cells, ',', '"', '') === false) { $ok = false; break; }
        }
        $ok = fflush($stream) && $ok;
        fclose($stream);
        if (!$ok) { @unlink($path); return new WP_Error('report_csv', '报表附件写入不完整，本次未发送。'); }
        return $path;
    }

    public static function send($type) {
        global $wpdb;
        $settings = self::settings();
        if (!$settings['enabled'] || empty($settings['schedules'][$type]['enabled'])) return new WP_Error('report_disabled', '周期报表总开关或此周期未开启，请先保存报表设置。');
        $report = self::preview($type);
        if (is_wp_error($report)) return $report;
        $table = $wpdb->prefix . 'vela_reports';
        $period = $report['period'];
        $recipient = Vela_Inquiry_Mailer::primary_email();
        // A unique period reservation prevents concurrent cron/manual deliveries.
        $reserved = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$table} (period_key, report_type, period_start, period_end, total_count, spam_count, status, result, created_at, updated_at) VALUES (%s, %s, %s, %s, %d, %d, 'processing', '', %s, %s)", $period['key'], $type, $period['start'], $period['end'], $report['counts']['total'], $report['counts']['spam'], current_time('mysql'), current_time('mysql')));
        if ($reserved === false) return new WP_Error('report_record', '无法记录发送任务，本次未发送。');
        if ($reserved !== 1) {
            $existing = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE period_key = %s", $period['key']), ARRAY_A);
            if (!$existing || $existing['status'] !== 'failed') return new WP_Error('report_duplicate', '本周期已发送、已跳过或正在处理，不会重复发送。');
            $claimed = $wpdb->update($table, ['status'=>'processing', 'updated_at'=>current_time('mysql')], ['period_key'=>$period['key'], 'status'=>'failed']);
            if ($claimed !== 1) return new WP_Error('report_busy', '另一任务正在处理该报表。');
        }
        $path = null;
        try {
            $status = 'skipped';
            $message = '本周期没有询盘，已按设置跳过。';
            if (!$settings['skip_empty'] || $report['counts']['total'] > 0) {
                if ($settings['csv']) $path = self::csv_file($report['rows']);
                $latest = self::settings();
                $sent = !$latest['enabled'] || empty($latest['schedules'][$type]['enabled']) ? new WP_Error('report_disabled', '报表已暂停，本次未发送。') : (is_wp_error($path) ? $path : Vela_Inquiry_Mailer::send_report_mail($recipient, $report['subject'], $report['body'], $path ? [$path] : []));
                $status = $sent === true ? 'sent' : 'failed';
                $message = $sent === true ? '邮件通道已接受，请核对收件箱。' : (is_wp_error($sent) && in_array($sent->get_error_code(), ['report_csv','daily_limit','report_recipient'], true) ? $sent->get_error_message() : '邮件发送失败，请检查邮件连接后重试。');
            }
            $stored = $wpdb->update($table, ['status'=>$status, 'total_count'=>$report['counts']['total'], 'spam_count'=>$report['counts']['spam'], 'result'=>wp_json_encode(['message'=>$message, 'recipient'=>$recipient, 'csv'=>$settings['csv']]), 'updated_at'=>current_time('mysql')], ['period_key'=>$period['key'], 'status'=>'processing']);
            if ($stored !== 1) return new WP_Error('report_record', '发送结果未能写入记录，请先核对邮箱，勿重复发送。');
            return ['status'=>$status, 'message'=>$message];
        } catch (Throwable $error) {
            // Delivery may have reached the provider: retain processing to avoid unsafe retries.
            $wpdb->update($table, ['result'=>wp_json_encode(['message'=>'任务意外中断，发送状态待核实，请核对邮件通道。']), 'updated_at'=>current_time('mysql')], ['period_key'=>$period['key']]);
            return new WP_Error('report_interrupted', '任务意外中断，发送状态待核实，请核对邮件通道。');
        } finally {
            if (is_string($path) && is_file($path)) unlink($path);
        }
    }

    public static function recent() {
        global $wpdb;
        return (array) $wpdb->get_results("SELECT * FROM {$wpdb->prefix}vela_reports ORDER BY id DESC LIMIT 15", ARRAY_A);
    }
}
