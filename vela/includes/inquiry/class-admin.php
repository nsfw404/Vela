<?php
if (!defined('ABSPATH')) exit;

final class Vela_Inquiry_Admin {

    public function __construct() {
        add_action('admin_menu', [$this, 'menu'], 12);
        add_action('wp_ajax_vela_models', [$this, 'fetch_models']);
        add_action('admin_post_vela_manual_inquiry', [$this, 'save_manual']);
        add_action('admin_post_vela_ai_test', [$this, 'run_ai_test']);
        add_action('admin_post_vela_mailbox_save', [$this, 'save_mailbox']);
        add_action('admin_post_vela_mailbox_delete', [$this, 'delete_mailbox']);
        add_action('admin_post_vela_save_settings', [$this, 'save_settings']);
        add_action('admin_post_vela_inquiry_action', [$this, 'inquiry_action']);
        add_action('admin_post_vela_inquiry_bulk', [$this, 'inquiry_bulk']);
        add_action('admin_post_vela_inquiry_cleanup', [$this, 'inquiry_cleanup']);
        add_action('admin_post_vela_clear_search_cache', [$this, 'clear_search_cache']);
        add_action('admin_post_vela_preview_email_template', [$this, 'preview_email_template']);
        add_action('admin_post_vela_test_email_template', [$this, 'test_email_template']);
        add_action('admin_post_vela_test_smtp', [$this, 'test_smtp']);
        add_action('admin_post_vela_test_digest', [$this, 'test_digest']);
        add_action('admin_post_vela_report_action', [$this, 'report_action']);
    }

    public function menu() {
        add_submenu_page('vela', '询盘系统', '询盘系统', Vela_Capabilities::VIEW, 'vela-inquiry', [$this, 'render_hub']);
    }

    private function hub_tabs() {
        return [
            'inquiries' => ['label' => '询盘列表', 'icon' => 'dashicons-email-alt', 'cap' => 'view'],
            'manual'    => ['label' => '手动录入', 'icon' => 'dashicons-plus-alt2', 'cap' => 'manage'],
            'ai-test'   => ['label' => 'AI 测试', 'icon' => 'dashicons-superhero-alt', 'cap' => 'manage'],
            'mailboxes' => ['label' => '子邮箱', 'icon' => 'dashicons-groups', 'cap' => 'manage'],
            'usage'     => ['label' => '用量与缓存', 'icon' => 'dashicons-chart-bar', 'cap' => 'manage'],
            'settings'  => ['label' => '设置', 'icon' => 'dashicons-admin-settings', 'cap' => 'manage'],
            'logs'      => ['label' => '日志', 'icon' => 'dashicons-list-view', 'cap' => 'view'],
        ];
    }

    private function hub_url($tab, array $args = []) {
        return admin_url(add_query_arg(array_merge(['page' => 'vela-inquiry', 'tab' => $tab], $args), 'admin.php'));
    }

    private function grade_badge($grade) {
        $map = [
            'high'   => 'bg-emerald-50 text-emerald-700 border-emerald-200',
            'valid'  => 'bg-blue-50 text-blue-700 border-blue-200',
            'low'    => 'bg-amber-50 text-amber-700 border-amber-200',
            'spam'   => 'bg-red-50 text-red-700 border-red-200',
            'review' => 'bg-violet-50 text-violet-700 border-violet-200',
        ];
        $g = (string) $grade;
        $labels = ['high'=>'高意向','valid'=>'有效','low'=>'低意向','spam'=>'垃圾','review'=>'待复核'];
        $class = isset($map[$g]) ? $map[$g] : 'bg-slate-100 text-slate-500 border-slate-200';
        return '<span class="ss-badge inline-flex items-center px-2 py-0.5 rounded-md border text-[12px] font-bold tracking-wide ' . $class . '">'
            . esc_html($labels[$g] ?? ($g !== '' ? $g : '未分级')) . '</span>';
    }

    private function status_badge($status) {
        $map = [
            'pending'           => 'bg-slate-100 text-slate-600 border-slate-200',
            'analyzing'         => 'bg-blue-50 text-blue-700 border-blue-200',
            'analyzed'          => 'bg-sky-50 text-sky-700 border-sky-200',
            'pending_assign'    => 'bg-cyan-50 text-cyan-700 border-cyan-200',
            'assigned'          => 'bg-emerald-50 text-emerald-700 border-emerald-200',
            'spam'              => 'bg-red-50 text-red-700 border-red-200',
            'review'            => 'bg-violet-50 text-violet-700 border-violet-200',
            'failed'            => 'bg-orange-50 text-orange-700 border-orange-200',
            'assignment_failed' => 'bg-orange-50 text-orange-700 border-orange-200',
            'closed'            => 'bg-slate-100 text-slate-500 border-slate-200',
        ];
        $s = (string) $status;
        $labels = ['pending'=>'待分析','analyzing'=>'分析中','analyzed'=>'已分析','pending_assign'=>'待分配','assigned'=>'已分配','spam'=>'垃圾','review'=>'待复核','failed'=>'失败','assignment_failed'=>'分配失败','closed'=>'已关闭'];
        $class = isset($map[$s]) ? $map[$s] : 'bg-slate-100 text-slate-500 border-slate-200';
        return '<span class="ss-badge inline-flex items-center px-2 py-0.5 rounded-md border text-[12px] font-semibold ' . $class . '">'
            . esc_html($labels[$s] ?? ($s !== '' ? $s : '未知')) . '</span>';
    }

    public function render_hub() {
        if (!Vela_Capabilities::can_view()) wp_die('权限不足');

        $tabs = $this->hub_tabs();
        $tab = isset($_GET['tab']) ? sanitize_key($_GET['tab']) : 'inquiries';
        if (!isset($tabs[$tab])) $tab = 'inquiries';
        if ($tabs[$tab]['cap'] === 'manage' && !Vela_Capabilities::can_manage()) wp_die('权限不足');

        global $wpdb;
        $t = $wpdb->prefix . 'vela_inquiries';
        $today = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$t} WHERE created_at >= %s", current_time('Y-m-d 00:00:00')));
        $pending = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t} WHERE status IN ('pending','analyzing')");
        $spam = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t} WHERE status = 'spam'");
        $mailboxes = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}vela_mailboxes WHERE status = 'active'");
        ?>
        <?php Vela_Admin_UI::head(); ?>
        <?php Vela_Admin_UI::open();
        Vela_Admin_UI::page_header('询盘系统', '提交 → AI 背调 → 分级 → 轮询分配 → 周期报表',
            '<div class="flex gap-3 flex-wrap">'
            . Vela_Admin_UI::stat_pill($today, '今日')
            . Vela_Admin_UI::stat_pill($pending, '待处理')
            . Vela_Admin_UI::stat_pill($spam, '垃圾池')
            . Vela_Admin_UI::stat_pill($mailboxes, '子邮箱')
            . '</div>'); ?>

        <div class="<?php echo esc_attr(Vela_Admin_UI::WIDTH); ?>">

            <nav aria-label="询盘功能" class="ss-card ss-hub-nav flex flex-wrap gap-1 bg-white border border-slate-200 rounded-xl p-1.5 mb-6">
                <?php foreach ($tabs as $id => $meta) :
                    if ($id === 'ai-test') continue;
                    if ($meta['cap'] === 'manage' && !Vela_Capabilities::can_manage()) continue;
                    $active = $id === $tab; ?>
                    <a href="<?php echo esc_url($this->hub_url($id)); ?>"
                       <?php if ($active) echo 'aria-current="page"'; ?>
                       class="flex items-center gap-2 px-4 py-2.5 text-[13px] font-semibold rounded-lg transition whitespace-nowrap no-underline <?php echo $active ? 'bg-blue-600 text-white' : 'text-slate-500 hover:bg-slate-100 hover:text-slate-900'; ?>">
                        <span class="dashicons <?php echo esc_attr($meta['icon']); ?> text-base"></span>
                        <?php echo esc_html($meta['label']); ?>
                    </a>
                <?php endforeach; ?>
            </nav>

            <div>
                <?php
                if ($tab === 'inquiries') {
                    if (isset($_GET['view'])) {
                        $this->render_inquiry_detail(absint($_GET['view']));
                    } else {
                        $this->render_inquiries();
                    }
                } elseif ($tab === 'manual') {
                    $this->render_manual();
                } elseif ($tab === 'ai-test') {
                    $this->render_ai_test();
                } elseif ($tab === 'mailboxes') {
                    $this->render_mailboxes();
                } elseif ($tab === 'usage') {
                    $this->render_usage();
                } elseif ($tab === 'settings') {
                    $this->render_settings();
                } elseif ($tab === 'logs') {
                    $this->render_logs();
                }
                ?>
            </div>
        </div>
        <?php Vela_Admin_UI::close(); ?>
        <?php
    }
    private function guard($nonce_action) {
        if (!Vela_Capabilities::can_manage()) wp_die('权限不足');
        if (!isset($_POST['_wpnonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'])), $nonce_action)) wp_die('Nonce 校验失败');
    }

    public function fetch_models() {
        if (!Vela_Capabilities::can_manage()) wp_send_json_error(['message'=>'权限不足。'], 403);
        if (!isset($_POST['nonce']) || !is_string($_POST['nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'])), 'vela_models')) wp_send_json_error(['message'=>'页面验证已过期，请刷新后重试。'], 403);
        $result = (new Vela_Inquiry_AI())->discover_models();
        if (is_wp_error($result)) wp_send_json_error(['message'=>$result->get_error_message()], 400);
        wp_send_json_success($result);
    }

    public function inquiry_bulk() {
        global $wpdb;
        $this->guard('vela_inquiry_bulk');
        $ids = isset($_POST['inquiry_ids']) && is_array($_POST['inquiry_ids']) ? array_map('absint', wp_unslash($_POST['inquiry_ids'])) : [];
        $ids = array_values(array_unique(array_filter($ids)));
        $action = isset($_POST['bulk_action']) ? sanitize_key($_POST['bulk_action']) : '';
        if (class_exists('Vela_Features') && in_array($action, ['retry','assign','reassign'], true) && !Vela_Features::on('inquiries', true)) wp_die('询盘接收与处理已关闭，请先开启。');
        if (!$ids || $action === '') {
            wp_safe_redirect(add_query_arg(['bulk_result'=>'empty'], wp_get_referer() ?: admin_url('admin.php?page=vela-inquiry&tab=inquiries')));
            exit;
        }
        $table = $wpdb->prefix . 'vela_inquiries';
        $now = current_time('mysql');
        foreach ($ids as $id) {
            switch ($action) {
                case 'retry':
                    $wpdb->update($table, ['status'=>'pending','grade'=>'','error'=>'','updated_at'=>$now], ['id'=>$id]);
                    Vela_Queue::schedule('vela_inquiry_analyze_once', [$id]);
                    break;
                case 'assign':
                    $wpdb->update($table, ['grade'=>'valid','status'=>'analyzed','updated_at'=>$now], ['id'=>$id]);
                    Vela_Inquiry_Mailer::assign_and_notify($id);
                    break;
                case 'reassign':
                    $wpdb->update($table, ['assigned_mailbox_id'=>0,'assigned_email'=>'','assigned_remark'=>'','status'=>'analyzed','updated_at'=>$now], ['id'=>$id]);
                    Vela_Inquiry_Mailer::assign_and_notify($id);
                    break;
                case 'spam': $wpdb->update($table, ['grade'=>'spam','status'=>'spam','updated_at'=>$now], ['id'=>$id]); break;
                case 'review': $wpdb->update($table, ['grade'=>'review','status'=>'review','updated_at'=>$now], ['id'=>$id]); break;
                case 'close': $wpdb->update($table, ['status'=>'closed','updated_at'=>$now], ['id'=>$id]); break;
                case 'delete': $this->delete_inquiry($id); break;
            }
        }
        Vela_Inquiry_Submission::log(0, 'bulk', '批量操作询盘：' . $action, ['ids'=>$ids]);
        wp_safe_redirect(add_query_arg(['bulk_result'=>count($ids)], wp_get_referer() ?: admin_url('admin.php?page=vela-inquiry&tab=inquiries')));
        exit;
    }

    public function inquiry_cleanup() {
        global $wpdb;
        $this->guard('vela_inquiry_cleanup');
        $status = isset($_POST['cleanup_status']) ? sanitize_key($_POST['cleanup_status']) : 'all';
        $days = isset($_POST['older_than_days']) ? absint($_POST['older_than_days']) : 0;
        $where = [];
        $args = [];
        if ($status === 'low') {
            $where[] = 'grade = %s';
            $args[] = 'low';
        } elseif ($status !== 'all') {
            $where[] = 'status = %s';
            $args[] = $status;
        }
        if ($days > 0) {
            $where[] = 'created_at < %s';
            $args[] = gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS);
        }
        $sql = "SELECT id FROM {$wpdb->prefix}vela_inquiries";
        if ($where) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
            $rows = $wpdb->get_col($wpdb->prepare($sql, $args));
        } else {
            $rows = $wpdb->get_col($sql);
        }
        foreach ((array) $rows as $id) $this->delete_inquiry((int) $id);
        Vela_Inquiry_Submission::log(0, 'cleanup', '按条件清理询盘', ['status'=>$status,'days'=>$days,'count'=>count((array)$rows)]);
        wp_safe_redirect(add_query_arg(['cleanup_result'=>count((array)$rows)], wp_get_referer() ?: admin_url('admin.php?page=vela-inquiry&tab=inquiries')));
        exit;
    }

    private function delete_inquiry($id) {
        global $wpdb;
        $id = (int) $id;
        if (!$id) return;
        $row = $wpdb->get_row($wpdb->prepare("SELECT attachments FROM {$wpdb->prefix}vela_inquiries WHERE id = %d", $id), ARRAY_A);
        if ($row) {
            $files = json_decode((string) $row['attachments'], true);
            foreach ((array) $files as $file) {
                if (!empty($file['path']) && file_exists($file['path'])) wp_delete_file($file['path']);
            }
        }
        $wpdb->delete($wpdb->prefix . 'vela_inquiries', ['id'=>$id], ['%d']);
        $wpdb->delete($wpdb->prefix . 'vela_background_checks', ['inquiry_id'=>$id], ['%d']);
        $wpdb->delete($wpdb->prefix . 'vela_assignments', ['inquiry_id'=>$id], ['%d']);
        $wpdb->delete($wpdb->prefix . 'vela_usage_metrics', ['inquiry_id'=>$id], ['%d']);
    }

    public function clear_search_cache() {
        global $wpdb;
        $this->guard('vela_clear_search_cache');
        $wpdb->query("TRUNCATE TABLE {$wpdb->prefix}vela_search_cache");
        Vela_Inquiry_Submission::log(0, 'cache', '清空搜索缓存', []);
        wp_safe_redirect(wp_get_referer() ?: admin_url('admin.php?page=vela-inquiry&tab=usage'));
        exit;
    }

    private function inquiry_settings() {
        return wp_parse_args((array) get_option('vela_inquiry_settings', Vela_Inquiry_Schema::inquiry_defaults()), Vela_Inquiry_Schema::inquiry_defaults());
    }

    private function ai_settings() {
        return wp_parse_args((array) get_option('vela_ai_settings', Vela_Inquiry_Schema::ai_defaults()), Vela_Inquiry_Schema::ai_defaults());
    }

    private function search_settings() {
        $provider_defaults = ['enabled'=>false,'api_key'=>'','endpoint'=>'','params'=>''];
        $defaults = [
            'serper' => $provider_defaults,
            'tavily' => $provider_defaults,
            'brave' => $provider_defaults,
            'bing' => $provider_defaults,
            'google' => array_merge($provider_defaults, ['cx'=>'']),
        ];
        $stored = (array) get_option('vela_search_settings', []);
        foreach ($defaults as $provider => $default) {
            $defaults[$provider] = wp_parse_args((array) ($stored[$provider] ?? []), $default);
        }
        return $defaults;
    }
    public function render_inquiries() {
        global $wpdb;
        if (!Vela_Capabilities::can_view()) wp_die('权限不足');

        $filter = isset($_GET['filter']) ? sanitize_key($_GET['filter']) : 'all';
        $where = '';
        $args = [];
        if (in_array($filter, ['pending','analyzing','analyzed','assigned','spam','review','failed','assignment_failed','pending_assign'], true)) {
            $where = 'WHERE status = %s';
            $args[] = $filter;
        }
        $sql = "SELECT * FROM {$wpdb->prefix}vela_inquiries {$where} ORDER BY id DESC LIMIT 200";
        $rows = $args ? $wpdb->get_results($wpdb->prepare($sql, $args), ARRAY_A) : $wpdb->get_results($sql, ARRAY_A);
        $can_manage = Vela_Capabilities::can_manage();
        $filters = [
            'all' => '全部', 'pending' => '待分析', 'analyzed' => '已分析', 'assigned' => '已分配',
            'spam' => '垃圾', 'review' => '待复核', 'failed' => '失败', 'assignment_failed' => '分配失败', 'pending_assign' => '待分配',
        ];
        ?>
        <div class="space-y-5">
            <div class="vela-inquiry-filters">
                <?php foreach ($filters as $key => $label) : ?>
                    <a href="<?php echo esc_url($this->hub_url('inquiries', ['filter' => $key])); ?>"
                       class="ss-filter px-3.5 py-1.5 rounded-full text-[13px] font-medium no-underline transition
                              <?php echo $filter === $key ? 'bg-blue-600 text-white shadow-sm' : 'bg-white text-slate-600 border border-slate-200 hover:border-slate-400 hover:text-slate-900'; ?>">
                        <?php echo esc_html($label); ?>
                    </a>
                <?php endforeach; ?>
            </div>

            <?php if ($can_manage) : ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"
                  class="ss-card bg-white border border-slate-200 rounded-xl overflow-hidden shadow-sm">
                <input type="hidden" name="action" value="vela_inquiry_bulk">
                <?php wp_nonce_field('vela_inquiry_bulk'); ?>
                <div class="ss-card-header flex items-center flex-wrap gap-2.5 px-4 py-3 border-b border-slate-100 bg-slate-50/70">
                    <select name="bulk_action" aria-label="批量操作" class="rounded-lg text-[13px] h-9 border-slate-300">
                        <option value="retry">重新 AI 分析</option>
                        <option value="assign">标记有效并分配</option>
                        <option value="reassign">重新分配</option>
                        <option value="spam">标记垃圾</option>
                        <option value="review">标记待复核</option>
                        <option value="close">关闭</option>
                        <option value="delete">永久删除</option>
                    </select>
                    <button type="submit" class="ss-button ss-button-primary"
                            onclick="return confirm('确认对勾选询盘执行批量操作？永久删除不可恢复。')">应用批量操作</button>
                    <span class="ml-auto text-xs text-slate-500">显示最近 <?php echo count($rows); ?> 条</span>
                </div>
                <div class="overflow-x-auto">
                    <table class="vela-inquiry-table w-full text-[13px]" style="border-collapse:collapse">
                        <thead>
                            <tr class="bg-slate-50 text-left text-[12px] uppercase tracking-wider text-slate-500">
                                <th class="px-4 py-3 w-10">
                                    <input type="checkbox" aria-label="全选询盘" onclick="document.querySelectorAll('input[name=\'inquiry_ids[]\']').forEach(function(item){item.checked=this.checked;}.bind(this))">
                                </th>
                                <th class="px-4 py-3">客户</th>
                                <th class="px-4 py-3">主题 / 意向</th>
                                <th class="px-4 py-3">状态</th>
                                <th class="px-4 py-3">时间</th>
                                <th class="px-4 py-3"><span class="screen-reader-text">操作</span></th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($rows as $row) : ?>
                            <tr class="border-t border-slate-100 hover:bg-slate-50/70 transition-colors">
                                <td class="vela-inq-check px-4 py-3"><input type="checkbox" name="inquiry_ids[]" aria-label="选择询盘 #<?php echo (int) $row['id']; ?>" value="<?php echo (int) $row['id']; ?>"></td>
                                <td class="vela-inq-customer px-4 py-3">
                                    <div class="font-medium text-slate-800"><?php echo esc_html($row['name']); ?> <span class="text-slate-500 text-xs">#<?php echo (int) $row['id']; ?></span></div>
                                    <div class="text-slate-500 text-xs mt-0.5"><?php echo esc_html($row['email']); ?></div>
                                    <?php if (!empty($row['company'])) : ?><div class="text-slate-500 text-xs mt-0.5"><?php echo esc_html($row['company']); ?></div><?php endif; ?>
                                </td>
                                <td class="vela-inq-subject px-4 py-3">
                                    <div class="text-slate-600 max-w-[320px] truncate"><?php echo esc_html($row['subject']); ?></div>
                                    <div class="flex items-center gap-2 flex-wrap text-xs mt-1"><?php echo $this->grade_badge($row['grade']); ?><span class="text-slate-500"><?php echo esc_html($this->verification_label($row)); ?></span></div>
                                </td>
                                <td class="vela-inq-status px-4 py-3">
                                    <?php echo $this->status_badge($row['status']); ?>
                                    <div class="text-xs text-slate-500 mt-1"><?php echo esc_html($row['assigned_email'] ?: '—'); ?></div>
                                </td>
                                <td class="vela-inq-time px-4 py-3 text-slate-500 whitespace-nowrap"><?php echo esc_html($row['created_at']); ?></td>
                                <td class="vela-inq-action px-4 py-3 text-right">
                                    <a href="<?php echo esc_url($this->hub_url('inquiries', ['view' => (int) $row['id']])); ?>"
                                       class="text-blue-600 hover:text-blue-800 font-medium no-underline text-[13px]">详情 →</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$rows) : ?>
                            <tr><td colspan="6" class="px-4 py-14 text-center text-slate-500">暂无询盘</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </form>

            <details class="ss-card bg-white border border-slate-200 rounded-xl overflow-hidden">
                <summary class="px-4 py-3.5 cursor-pointer select-none text-[13px] font-semibold text-slate-700 hover:bg-slate-50">按条件清理</summary>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"
                      class="px-4 pb-4 pt-3 flex flex-wrap items-center gap-2.5 text-[13px] text-slate-600 border-t border-slate-100"
                      onsubmit="return confirm('确认清理？该操作不可恢复。')">
                    <input type="hidden" name="action" value="vela_inquiry_cleanup">
                    <?php wp_nonce_field('vela_inquiry_cleanup'); ?>
                    <select name="cleanup_status" aria-label="按状态筛选待清理询盘" class="rounded-lg h-9 border-slate-300">
                        <option value="all">全部状态</option>
                        <option value="spam">垃圾</option>
                        <option value="low">低价值</option>
                        <option value="review">待复核</option>
                        <option value="closed">已关闭</option>
                        <option value="assigned">已分配</option>
                    </select>
                    <span>清理</span>
                    <input type="number" name="older_than_days" aria-label="清理早于多少天的询盘" value="0" min="0" class="rounded-lg h-9 w-24 border-slate-300 px-3">
                    <span>天前的数据</span>
                    <button type="submit" class="ss-button">执行清理</button>
                    <span class="text-xs text-slate-500">0 表示不限制时间。</span>
                </form>
            </details>
            <?php else : ?>
            <div class="ss-card bg-white border border-slate-200 rounded-xl overflow-hidden shadow-sm">
                <div class="overflow-x-auto">
                    <table class="vela-inquiry-table vela-inquiry-table--readonly w-full text-[13px]" style="border-collapse:collapse">
                        <thead>
                            <tr class="bg-slate-50 text-left text-[12px] uppercase tracking-wider text-slate-500">
                                <th class="px-4 py-3">客户</th>
                                <th class="px-4 py-3">主题 / 分级</th>
                                <th class="px-4 py-3">状态</th>
                                <th class="px-4 py-3">时间</th>
                                <th class="px-4 py-3"><span class="screen-reader-text">操作</span></th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($rows as $row) : ?>
                            <tr class="border-t border-slate-100 hover:bg-slate-50/70 transition-colors">
                                <td class="vela-inq-customer px-4 py-3">
                                    <div class="font-medium text-slate-800"><?php echo esc_html($row['name']); ?> <span class="text-slate-500 text-xs">#<?php echo (int) $row['id']; ?></span></div>
                                    <div class="text-slate-500 text-xs mt-0.5"><?php echo esc_html($row['email']); ?></div>
                                    <?php if (!empty($row['company'])) : ?><div class="text-slate-500 text-xs mt-0.5"><?php echo esc_html($row['company']); ?></div><?php endif; ?>
                                </td>
                                <td class="vela-inq-subject px-4 py-3">
                                    <div class="text-slate-600 max-w-[320px] truncate"><?php echo esc_html($row['subject']); ?></div>
                                    <div class="flex items-center gap-2 flex-wrap text-xs mt-1"><?php echo $this->grade_badge($row['grade']); ?></div>
                                </td>
                                <td class="vela-inq-status px-4 py-3">
                                    <?php echo $this->status_badge($row['status']); ?>
                                    <div class="text-xs text-slate-500 mt-1"><?php echo esc_html($row['assigned_email'] ?: '—'); ?></div>
                                </td>
                                <td class="vela-inq-time px-4 py-3 text-slate-500 whitespace-nowrap"><?php echo esc_html($row['created_at']); ?></td>
                                <td class="vela-inq-action px-4 py-3 text-right">
                                    <a href="<?php echo esc_url($this->hub_url('inquiries', ['view' => (int) $row['id']])); ?>"
                                       class="text-blue-600 hover:text-blue-800 font-medium no-underline text-[13px]">详情 →</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$rows) : ?>
                            <tr><td colspan="5" class="px-4 py-14 text-center text-slate-500">暂无询盘</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <?php endif; ?>
        </div>
        <?php
    }

    private function render_inquiry_detail($id) {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}vela_inquiries WHERE id = %d", $id), ARRAY_A);
        if (!$row) {
            echo '<div class="ss-card bg-white border border-slate-200 rounded-xl p-14 text-center text-slate-500">询盘不存在</div>';
            return;
        }
        $attachments = json_decode((string) $row['attachments'], true);
        ?>
        <div class="space-y-5">
            <div class="flex items-center justify-between flex-wrap gap-3">
                <div class="flex items-center gap-3 flex-wrap">
                    <a href="<?php echo esc_url($this->hub_url('inquiries')); ?>" class="text-blue-600 hover:text-blue-800 no-underline text-[13px] font-medium">← 返回列表</a>
                    <h1 class="text-lg font-bold m-0">询盘 #<?php echo (int) $row['id']; ?></h1>
                    <?php echo $this->grade_badge($row['grade']); ?>
                    <?php echo $this->status_badge($row['status']); ?>
                </div>
                <?php if (Vela_Capabilities::can_manage()) : ?>
                <details class="ss-inquiry-actions">
                <summary class="cursor-pointer text-blue-600 text-[13px] font-medium">处理询盘</summary>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="flex flex-wrap gap-2 mt-3">
                    <input type="hidden" name="action" value="vela_inquiry_action">
                    <input type="hidden" name="inquiry_id" value="<?php echo (int) $row['id']; ?>">
                    <?php wp_nonce_field('vela_inquiry_action_' . $row['id']); ?>
                    <button class="ss-button" name="todo" value="retry">重新 AI 分析</button>
                    <button class="ss-button" name="todo" value="assign">标记有效并分配</button>
                    <button class="ss-button" name="todo" value="reassign">重新分配</button>
                    <button class="ss-button" name="todo" value="spam">标记垃圾</button>
                    <button class="ss-button" name="todo" value="review">标记待复核</button>
                    <button class="ss-button" name="todo" value="close">关闭</button>
                </form>
                </details>
                <?php endif; ?>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-3 gap-5">
                <div class="lg:col-span-2 space-y-5">
                    <?php $this->render_analysis_cards($row, 'conclusion'); ?>

                    <section class="ss-card bg-white border border-slate-200 rounded-xl overflow-hidden" aria-label="询盘表单">
                        <div class="ss-card-header"><h2>询盘内容</h2><p class="ss-panel-description">客户提交的联系方式与需求</p></div>
                        <div class="ss-card-body"><?php echo Vela_Inquiry_Presentation::form_html($row); ?></div>
                    </section>
                    <?php $this->render_analysis_cards($row, 'details'); ?>
                </div>

                <div class="space-y-5">
                    <div class="ss-card bg-white border border-slate-200 rounded-xl overflow-hidden">
                        <div class="ss-card-header px-5 py-3.5 border-b border-slate-100 bg-slate-50/70 text-[13px] font-semibold text-slate-700">分配</div>
                        <div class="ss-card-body p-5 space-y-3 text-[13px]">
                            <div class="flex justify-between gap-3">
                                <span class="text-slate-500">邮箱</span>
                                <span class="text-slate-800 text-right break-all"><?php echo esc_html($row['assigned_email'] ?: '未分配'); ?></span>
                            </div>
                            <div class="flex justify-between gap-3">
                                <span class="text-slate-500">备注</span>
                                <span class="text-slate-800 text-right"><?php echo esc_html($row['assigned_remark'] ?: '—'); ?></span>
                            </div>
                        </div>
                    </div>

                    <details class="ss-card ss-inquiry-fold bg-white border border-slate-200 rounded-xl overflow-hidden">
                        <summary><span class="ss-fold-title">附件</span><span class="ss-fold-hint"><?php echo count(array_filter((array)$attachments)); ?> 个文件</span></summary>
                        <div class="ss-card-body p-5 space-y-2 text-[13px]">
                            <?php $files = array_filter((array) $attachments); ?>
                            <?php if ($files) : foreach ($files as $file) : ?>
                                <a href="<?php echo esc_url($file['url'] ?? ''); ?>" class="text-blue-600 hover:text-blue-800 break-all block"><?php echo esc_html($file['name'] ?? basename($file['path'] ?? '')); ?></a>
                            <?php endforeach; else : ?>
                                <span class="text-slate-500">无附件</span>
                            <?php endif; ?>
                        </div>
                    </details>

                    <details class="ss-card ss-inquiry-fold bg-white border border-slate-200 rounded-xl overflow-hidden">
                        <summary><span class="ss-fold-title">系统信息</span><span class="ss-fold-hint">提交时间 / IP</span></summary>
                        <div class="ss-card-body p-5 space-y-3 text-[13px]">
                            <div><span class="text-slate-500 text-xs block mb-0.5">提交时间</span><?php echo esc_html($row['created_at']); ?></div>
                            <?php if (!empty($row['page_url'])) : ?><div><span class="text-slate-500 text-xs block mb-0.5">来源页面</span><a class="break-all" href="<?php echo esc_url($row['page_url']); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html($row['page_url']); ?></a></div><?php endif; ?>
                            <div><span class="text-slate-500 text-xs block mb-0.5">IP</span><?php echo esc_html($row['ip']); ?></div>
                            <div><span class="text-slate-500 text-xs block mb-0.5">User-Agent</span><span class="break-all text-slate-600 text-xs"><?php echo esc_html($row['user_agent']); ?></span></div>
                        </div>
                    </details>
                </div>
            </div>
        </div>
        <?php
    }

    private function verification_label(array $row) {
        if (in_array($row['status'] ?? '', ['pending','analyzing'], true)) return '等待分析';
        $stored = json_decode((string) ($row['background_result'] ?? ''), true);
        $result = is_array($stored['result'] ?? null) ? $stored['result'] : [];
        if (!$result) return '尚未核实';
        if (($result['analysis_version'] ?? 0) !== 2) return '旧版综合分析';
        $labels = ['verified'=>'已核实','partial'=>'部分核实','unverified'=>'待核实','unavailable'=>'核实未完成','not_needed'=>'无需核实'];
        return $labels[$result['background']['verification_status'] ?? ''] ?? '待核实';
    }

    private function render_analysis_cards(array $row, $section = 'all') {
        $stored = json_decode((string) ($row['background_result'] ?? ''), true);
        $result = is_array($stored['result'] ?? null) ? $stored['result'] : [];
        $legacy = $result && (($result['analysis_version'] ?? 0) !== 2 || !is_array($result['demand'] ?? null));
        if ($section !== 'details' && in_array($row['status'] ?? '', ['pending','analyzing'], true)) {
            echo '<div class="ss-card bg-white border border-slate-200 rounded-xl p-5 text-slate-600">正在分析采购需求与客户信息，请稍后刷新查看结果。</div>';
            if ($result) echo '<p class="text-xs text-slate-500">下方为上一次分析结果。</p>';
        }
        if ($section !== 'details' && !empty($row['error'])) echo '<div class="bg-red-50 border border-red-100 text-red-700 rounded-xl p-5">' . esc_html($row['error']) . '</div>';
        if (!$result) return;
        if ($section !== 'details' && $legacy) echo '<div class="bg-amber-50 border border-amber-200 rounded-xl p-5 text-[13px]">旧版综合分析：原评分同时考虑需求与客户背景，不能作为独立需求意向。重新 AI 分析后将分开展示。</div>';
        $demand = is_array($result['demand'] ?? null) ? $result['demand'] : $result;
        $summary = is_array($result['summary'] ?? null) ? $result['summary'] : [];
        $verification = is_array($result['background'] ?? null) ? $result['background'] : $result;
        $text = static function($value) { return is_scalar($value) ? (string) $value : '未提供'; };
        $updating = in_array($row['status'] ?? '', ['pending','analyzing'], true);
        $grade = $demand['grade'] ?? 'review';
        $next_steps = is_array($demand['next_steps'] ?? null) ? array_values(array_filter($demand['next_steps'],'is_string')) : [];
        $next_action = $legacy ? '重新 AI 分析，分别判断采购需求与客户信息。'
            : ($next_steps[0] ?? (['high'=>'优先跟进报价，并确认规格与交期。','valid'=>'跟进采购细节，确认报价所需资料。','low'=>'先补充产品、数量和交期，再判断跟进优先级。','spam'=>'按垃圾或无关内容处理。'][''.$grade] ?? '人工复核后再安排跟进。'));
        $verification_status = $verification['verification_status'] ?? '';
        ?>
        <?php if ($section !== 'details') : ?>
        <div class="ss-card ss-inquiry-conclusion bg-white border border-slate-200 rounded-xl overflow-hidden">
            <div class="ss-card-header">
                <h2><?php echo $updating ? '上次结论 · 正在更新' : ($legacy ? '历史综合结论' : '结论'); ?></h2>
            </div>
            <div class="ss-card-body space-y-4">
                <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                    <div>
                        <div class="text-xs text-slate-500 mb-2"><?php echo $legacy ? '旧版综合评分' : '采购意向'; ?></div>
                        <div class="flex items-center flex-wrap gap-2"><?php echo $this->grade_badge($grade); ?><strong class="text-lg text-slate-800"><?php echo (int)($demand['score'] ?? 0); ?> 分</strong><span class="text-xs text-slate-500">需求置信度 <?php echo (int)($demand['confidence'] ?? 0); ?>%</span></div>
                        <p class="ss-conclusion-note"><?php echo esc_html($text($demand['reason'] ?? '查看下方需求分析。')); ?></p>
                    </div>
                    <div>
                        <div class="text-xs text-slate-500 mb-2">客户信息</div>
                        <strong class="text-[15px] text-slate-800"><?php echo esc_html($updating ? '上次核实结果' : $this->verification_label($row)); ?></strong>
                        <p class="ss-conclusion-note"><?php echo esc_html($text($verification['reason'] ?? '核实情况见下方明细。')); ?></p>
                    </div>
                </div>
                <div class="ss-conclusion-action"><strong>建议下一步：</strong><?php echo esc_html($next_action); ?><?php if (!$legacy && in_array($verification_status,['unverified','unavailable','partial'],true)) : ?><span class="block text-xs text-slate-500 mt-1">跟进时补充公司与联系方式，信息核实不影响需求意向。</span><?php endif; ?></div>
            </div>
        </div>
        <?php endif; if ($section === 'conclusion') return; ?>
        <details class="ss-card ss-inquiry-fold bg-white border border-slate-200 rounded-xl overflow-hidden">
            <summary><span class="ss-fold-title"><?php echo $legacy ? '采购需求 · 历史结果' : '采购需求与意向'; ?></span><span class="ss-fold-hint">规格、数量、交期与判断依据</span></summary>
            <div class="ss-card-body p-5 space-y-4 text-[13px] text-slate-700 leading-relaxed">
                <p class="m-0"><?php echo esc_html($text($demand['reason'] ?? '')); ?></p>
                <dl class="grid grid-cols-1 md:grid-cols-2 gap-4 m-0">
                    <?php foreach (['need'=>'客户要什么','products'=>'产品','specifications'=>'规格 / 工艺','quantity'=>'数量','destination'=>'交付地点','timeline'=>'交期','budget'=>'预算'] as $key=>$label) : ?>
                    <div><dt class="text-xs text-slate-500 mb-1"><?php echo esc_html($label); ?></dt><dd class="m-0 whitespace-pre-wrap"><?php echo esc_html($text($summary[$key] ?? '未提供')); ?></dd></div>
                    <?php endforeach; ?>
                </dl>
                <?php foreach (['signals'=>'意向信号','missing'=>'待补充需求','next_steps'=>'建议跟进'] as $key=>$label) : if (empty($demand[$key]) || !is_array($demand[$key])) continue; ?>
                <div><strong><?php echo esc_html($label); ?></strong><ul class="list-disc pl-5 my-2"><?php foreach ($demand[$key] as $item) : ?><li><?php echo esc_html($text($item)); ?></li><?php endforeach; ?></ul></div>
                <?php endforeach; ?>
            </div>
        </details>
        <details class="ss-card ss-inquiry-fold bg-white border border-slate-200 rounded-xl overflow-hidden">
            <summary><span class="ss-fold-title">客户信息核实</span><span class="ss-fold-hint">背景、风险与事实来源</span></summary>
            <div class="ss-card-body p-5 space-y-4 text-[13px] text-slate-700 leading-relaxed">
                <p class="text-xs text-slate-500 m-0"><?php echo esc_html($this->verification_label($row)); ?> · 核实置信度 <?php echo (int)($verification['confidence'] ?? 0); ?>%</p>
                <p class="text-xs text-slate-500 m-0">用于核实客户身份、公司背景和风险。查无资料不降低采购需求意向。</p>
                <p class="m-0"><?php echo esc_html($text($verification['reason'] ?? '核实情况见下方明细。')); ?></p>
                <dl class="grid grid-cols-1 md:grid-cols-2 gap-4 m-0">
                    <?php foreach (['company_name'=>'公司名称','website'=>'网站','company_domain'=>'公司域名','email_type'=>'邮箱类型','email_domain_matches_website'=>'邮箱与网站域名一致','country'=>'国家','industry'=>'行业','company_size'=>'公司规模','contact_title'=>'联系人职位'] as $key=>$label) : if (empty($verification[$key])) continue; ?>
                    <div><dt class="text-xs text-slate-500 mb-1"><?php echo esc_html($label); ?></dt><dd class="m-0 break-all"><?php $value=$text($verification[$key]); $translations=['corporate'=>'企业邮箱','free'=>'免费邮箱','unknown'=>'待核实','yes'=>'是','no'=>'否']; echo esc_html($translations[$value] ?? $value); ?></dd></div>
                    <?php endforeach; ?>
                </dl>
                <?php if (!empty($verification['risk_labels']) && is_array($verification['risk_labels'])) : ?>
                <div class="bg-amber-50 border border-amber-200 rounded-lg p-3"><strong>核实风险：</strong><?php echo esc_html(implode('；',array_map($text,$verification['risk_labels']))); ?></div>
                <?php endif; ?>
                <?php foreach ((array)($verification['facts'] ?? []) as $fact) : if (!is_array($fact)) continue; $labels=['verified'=>'已核实','inferred'=>'自报 / 推断','unknown'=>'待核实']; ?>
                <div class="border-t border-slate-100 pt-3">
                    <span class="text-xs text-slate-500"><?php echo esc_html($labels[$fact['status'] ?? ''] ?? '待核实'); ?></span>
                    <div><?php echo esc_html($text($fact['value'] ?? '')); ?></div>
                    <?php if (!empty($fact['source_url']) && is_string($fact['source_url'])) : ?><a href="<?php echo esc_url($fact['source_url']); ?>" target="_blank" rel="noopener noreferrer" class="text-blue-600 break-all"><?php echo esc_html($fact['source_url']); ?></a><?php endif; ?>
                    <?php if (!empty($fact['snippet'])) : ?><div class="text-xs text-slate-500 mt-1"><?php echo esc_html($text($fact['snippet'])); ?></div><?php endif; ?>
                </div>
                <?php endforeach; ?>
                <?php if (empty($verification['facts'])) : ?><p class="text-slate-500">暂无已核实事实。</p><?php endif; ?>
                <?php if (!empty($verification['not_found']) && is_array($verification['not_found'])) : ?>
                <div><strong>尚未核实：</strong><ul class="list-disc pl-5 my-2"><?php foreach ($verification['not_found'] as $item) : ?><li><?php echo esc_html($text($item)); ?></li><?php endforeach; ?></ul></div>
                <?php endif; ?>
            </div>
        </details>
        <?php
    }

    public function inquiry_action() {
        global $wpdb;
        $this->guard('vela_inquiry_action_' . (int) ($_POST['inquiry_id'] ?? 0));
        $id = (int) ($_POST['inquiry_id'] ?? 0);
        $todo = isset($_POST['todo']) ? sanitize_key($_POST['todo']) : '';
        if (class_exists('Vela_Features') && in_array($todo, ['retry','assign','reassign'], true) && !Vela_Features::on('inquiries', true)) wp_die('询盘接收与处理已关闭，请先开启。');
        $table = $wpdb->prefix . 'vela_inquiries';
        $now = current_time('mysql');
        switch ($todo) {
            case 'retry':
                $wpdb->update($table, ['status'=>'pending','grade'=>'','error'=>'','updated_at'=>$now], ['id'=>$id]);
                Vela_Queue::schedule('vela_inquiry_analyze_once', [$id]);
                break;
            case 'assign':
                $wpdb->update($table, ['grade'=>'valid','status'=>'analyzed','updated_at'=>$now], ['id'=>$id]);
                Vela_Inquiry_Mailer::assign_and_notify($id);
                break;
            case 'reassign':
                $wpdb->update($table, ['assigned_mailbox_id'=>0,'assigned_email'=>'','assigned_remark'=>'','status'=>'analyzed','updated_at'=>$now], ['id'=>$id]);
                Vela_Inquiry_Mailer::assign_and_notify($id);
                break;
            case 'spam': $wpdb->update($table, ['grade'=>'spam','status'=>'spam','updated_at'=>$now], ['id'=>$id]); break;
            case 'review': $wpdb->update($table, ['grade'=>'review','status'=>'review','updated_at'=>$now], ['id'=>$id]); break;
            case 'close': $wpdb->update($table, ['status'=>'closed','updated_at'=>$now], ['id'=>$id]); break;
        }
        Vela_Inquiry_Submission::log($id, 'manual', '人工操作询盘：' . $todo, []);
        wp_safe_redirect(admin_url('admin.php?page=vela-inquiry&tab=inquiries&view=' . $id));
        exit;
    }

    public function render_ai_test() {
        global $wpdb;
        if (!Vela_Capabilities::can_manage()) wp_die('权限不足');
        $inquiry_id = isset($_GET['inquiry_id']) ? absint($_GET['inquiry_id']) : 0;
        $row = $inquiry_id ? $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}vela_inquiries WHERE id = %d", $inquiry_id), ARRAY_A) : null;
        $background = $row ? json_decode((string) $row['background_result'], true) : null;
        $background = is_array($background) ? $background : [];
        $usage = $inquiry_id ? $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}vela_usage_metrics WHERE inquiry_id = %d ORDER BY id DESC LIMIT 1", $inquiry_id), ARRAY_A) : null;
        $logs = $inquiry_id ? $wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}vela_logs WHERE ref_id = %d ORDER BY id ASC", $inquiry_id), ARRAY_A) : [];
        $input = 'ss-input w-full';
        ?>
        <div class="space-y-5">
            <div class="bg-blue-50 border border-blue-100 rounded-xl px-5 py-4 text-[13px] text-slate-600 leading-relaxed">
                提交样例后先分析采购需求与意向，再搜索并核实客户信息。两个阶段分别调用模型；查不到客户资料不会降低需求意向。结果页自动刷新；测试数据不会自动分配或发送通知邮件。
            </div>

            <details class="ss-card ss-inquiry-fold bg-white border border-slate-200 rounded-xl overflow-hidden"<?php if (!$row) echo ' open'; ?>>
            <summary><span class="ss-fold-title">测试输入</span><span class="ss-fold-hint">填写新样例</span></summary>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="vela_ai_test">
                <?php wp_nonce_field('vela_ai_test'); ?>
                <div class="ss-card-body p-6 grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-[13px] font-semibold text-slate-700 mb-1.5">姓名 *</label>
                        <input name="name" class="<?php echo esc_attr($input); ?>" required>
                    </div>
                    <div>
                        <label class="block text-[13px] font-semibold text-slate-700 mb-1.5">邮箱 *</label>
                        <input type="email" name="email" class="<?php echo esc_attr($input); ?>" required>
                    </div>
                    <div>
                        <label class="block text-[13px] font-semibold text-slate-700 mb-1.5">公司</label>
                        <input name="company" class="<?php echo esc_attr($input); ?>">
                    </div>
                    <div>
                        <label class="block text-[13px] font-semibold text-slate-700 mb-1.5">网站</label>
                        <input type="url" name="website" class="<?php echo esc_attr($input); ?>">
                    </div>
                    <div class="md:col-span-2">
                        <label class="block text-[13px] font-semibold text-slate-700 mb-1.5">主题</label>
                        <input name="subject" class="<?php echo esc_attr($input); ?>">
                    </div>
                    <div class="md:col-span-2">
                        <label class="block text-[13px] font-semibold text-slate-700 mb-1.5">正文 *</label>
                        <textarea name="message" rows="7" required class="w-full rounded-lg px-3.5 py-2.5 border border-slate-300 text-[13px]"></textarea>
                    </div>
                </div>
                <div class="px-6 pb-6 flex justify-end">
                    <button type="submit" class="ss-button ss-button-primary">执行完整流程测试</button>
                </div>
            </form>
            </details>

            <?php if ($row) : ?>
                <?php if (in_array($row['status'], ['pending', 'analyzing'], true)) : ?>
                    <div role="status" class="bg-blue-50 border border-blue-100 rounded-xl px-5 py-4 text-[13px]">测试正在后台<?php echo $row['status'] === 'pending' ? '排队' : '分析'; ?>，每 5 秒刷新结果。填写新样例时暂停刷新。</div>
                    <script>setTimeout(function(){var form=document.querySelector('input[name="action"][value="vela_ai_test"]').form;var dirty=Array.from(form.querySelectorAll('input:not([type=hidden]),textarea')).some(function(field){return field.value!=='';});if(!dirty)window.location.reload();},5000);</script>
                <?php endif; ?>
                <div class="ss-card bg-white border border-slate-200 rounded-2xl overflow-hidden">
                    <div class="ss-card-header px-6 py-4 border-b border-slate-100 bg-slate-50/70 flex items-center justify-between flex-wrap gap-3">
                        <h2 class="text-[18px] font-bold text-slate-800 m-0">测试结果 #<?php echo (int) $row['id']; ?></h2>
                        <div class="flex items-center gap-2">
                            <?php echo $this->status_badge($row['status']); ?>
                            <?php echo $this->grade_badge($row['grade']); ?>
                            <span class="text-xs text-slate-500">评分 <?php echo (int) $row['score']; ?> · 置信度 <?php echo (int) $row['confidence']; ?></span>
                        </div>
                    </div>
                </div>

                <?php $this->render_analysis_cards($row); ?>
                <details class="ss-card bg-white border border-slate-200 rounded-xl p-5">
                    <summary class="cursor-pointer text-[13px] font-semibold text-slate-700">测试输入与搜索记录</summary>
                    <pre><?php echo esc_html($row['raw']); ?></pre>
                    <pre><?php echo esc_html(wp_json_encode($background['search'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)); ?></pre>
                </details>
                <details class="ss-card ss-inquiry-fold bg-white border border-slate-200 rounded-xl overflow-hidden">
                    <summary><span class="ss-fold-title">耗时 / Token / 费用</span></summary>
                    <div class="ss-card-body p-6">
                        <?php if ($usage) : ?>
                            <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
                                <div class="bg-slate-50 rounded-xl px-4 py-3.5 text-center">
                                    <div class="text-xl font-bold text-slate-800"><?php echo esc_html(number_format_i18n((float) $usage['duration_ms'] / 1000, 2)); ?>s</div>
                                    <div class="text-[12px] text-slate-500 mt-1">耗时</div>
                                </div>
                                <div class="bg-slate-50 rounded-xl px-4 py-3.5 text-center">
                                    <div class="text-xl font-bold text-slate-800"><?php echo (int) $usage['total_tokens']; ?></div>
                                    <div class="text-[12px] text-slate-500 mt-1">总 Token</div>
                                </div>
                                <div class="bg-slate-50 rounded-xl px-4 py-3.5 text-center">
                                    <div class="text-xl font-bold text-slate-800"><?php echo (int) $usage['search_calls']; ?></div>
                                    <div class="text-[12px] text-slate-500 mt-1">搜索调用</div>
                                </div>
                                <div class="bg-slate-50 rounded-xl px-4 py-3.5 text-center">
                                    <div class="text-xl font-bold text-slate-800"><?php echo esc_html(number_format_i18n((float) $usage['total_cost'], 6)); ?></div>
                                    <div class="text-[12px] text-slate-500 mt-1">总费用</div>
                                </div>
                            </div>
                        <?php else : ?>
                            <p class="text-slate-500 text-[13px] m-0">暂无用量记录。</p>
                        <?php endif; ?>
                    </div>
                </details>
                <details class="ss-card ss-inquiry-fold bg-white border border-slate-200 rounded-xl overflow-hidden">
                    <summary><span class="ss-fold-title">执行日志</span></summary>
                    <div class="overflow-x-auto">
                        <table class="w-full text-[13px]" style="border-collapse:collapse">
                            <thead>
                                <tr class="bg-slate-50 text-left text-[12px] uppercase tracking-wider text-slate-500">
                                    <th class="px-5 py-3">时间</th><th class="px-5 py-3">类型</th><th class="px-5 py-3">消息</th><th class="px-5 py-3">上下文</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ((array) $logs as $log) : ?>
                                <tr class="border-t border-slate-100">
                                    <td class="px-5 py-3 text-slate-500 whitespace-nowrap"><?php echo esc_html($log['created_at']); ?></td>
                                    <td class="px-5 py-3"><?php echo esc_html($log['type']); ?></td>
                                    <td class="px-5 py-3 text-slate-700"><?php echo esc_html($log['message']); ?></td>
                                    <td class="px-5 py-3"><code class="text-[12px] bg-slate-100 px-1.5 py-0.5 rounded"><?php echo esc_html($log['context']); ?></code></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </details>
            <?php endif; ?>
        </div>
        <?php
    }

    public function run_ai_test() {
        if (class_exists('Vela_Features') && !Vela_Features::on('inquiries', true)) wp_die('询盘接收与处理已关闭，请先开启。');
        global $wpdb;
        $this->guard('vela_ai_test');
        $data = [
            'name' => sanitize_text_field(wp_unslash($_POST['name'] ?? '')),
            'email' => sanitize_email(wp_unslash($_POST['email'] ?? '')),
            'company' => sanitize_text_field(wp_unslash($_POST['company'] ?? '')),
            'website' => esc_url_raw(wp_unslash($_POST['website'] ?? '')),
            'subject' => sanitize_text_field(wp_unslash($_POST['subject'] ?? '')),
            'message' => sanitize_textarea_field(wp_unslash($_POST['message'] ?? '')),
        ];
        if ($data['name'] === '' || !is_email($data['email']) || $data['message'] === '') wp_die('请填写姓名、有效邮箱和正文');

        $now = current_time('mysql');
        $wpdb->insert($wpdb->prefix . 'vela_inquiries', [
            'created_at'=>$now, 'updated_at'=>$now, 'source'=>'test', 'status'=>'pending',
            'name'=>$data['name'], 'email'=>$data['email'], 'company'=>$data['company'],
            'website'=>$data['website'], 'subject'=>$data['subject'], 'message'=>$data['message'],
            'raw'=>wp_json_encode($data, JSON_UNESCAPED_UNICODE), 'attachments'=>wp_json_encode([]),
            'page_url'=>'ai-test', 'ip'=>'', 'user_agent'=>'',
            'content_hash'=>hash('sha256', wp_json_encode($data, JSON_UNESCAPED_UNICODE)),
        ]);
        $id = (int) $wpdb->insert_id;
        Vela_Inquiry_Submission::log($id, 'test', '开始 AI 完整流程测试', []);
        $scheduled = Vela_Queue::schedule('vela_inquiry_ai_test', [$id]);
        if (!$scheduled || is_wp_error($scheduled)) {
            $wpdb->update($wpdb->prefix . 'vela_inquiries', ['status'=>'review', 'grade'=>'review', 'error'=>'无法创建测试任务，请检查站点任务队列。'], ['id'=>$id]);
            Vela_Inquiry_Submission::log($id, 'ai_error', '无法创建 AI 测试任务', []);
        }
        wp_safe_redirect(admin_url('admin.php?page=vela-inquiry&tab=ai-test&inquiry_id=' . $id));
        exit;
    }

    public function render_manual() {
        if (!Vela_Capabilities::can_manage()) wp_die('权限不足');
        $input = 'ss-input w-full';
        ?>
        <div>
            <div class="bg-blue-50 border border-blue-100 rounded-xl px-5 py-4 mb-5 text-[13px] text-slate-600 leading-relaxed">
                手动录入的询盘会进入与前台表单完全相同的分析流程：搜索背调 → AI 检测 → 分级 → 分配。
            </div>

            <form method="post" enctype="multipart/form-data" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="ss-card bg-white border border-slate-200 rounded-2xl overflow-hidden">
                <input type="hidden" name="action" value="vela_manual_inquiry">
                <?php wp_nonce_field('vela_manual_inquiry'); ?>

                <div class="ss-card-header px-6 py-4 border-b border-slate-100 bg-slate-50/70">
                    <h2 class="text-[18px] font-bold text-slate-800 m-0">新增询盘</h2>
                </div>

                <div class="ss-card-body p-6 grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label for="vela-inq-name" class="block text-[13px] font-semibold text-slate-700 mb-1.5">姓名 *</label>
                        <input id="vela-inq-name" name="name" class="<?php echo esc_attr($input); ?>" required>
                    </div>
                    <div>
                        <label for="vela-inq-email" class="block text-[13px] font-semibold text-slate-700 mb-1.5">邮箱 *</label>
                        <input id="vela-inq-email" type="email" name="email" class="<?php echo esc_attr($input); ?>" required>
                    </div>
                    <div>
                        <label for="vela-inq-phone" class="block text-[13px] font-semibold text-slate-700 mb-1.5">电话</label>
                        <input id="vela-inq-phone" name="phone" class="<?php echo esc_attr($input); ?>">
                    </div>
                    <div>
                        <label for="vela-inq-company" class="block text-[13px] font-semibold text-slate-700 mb-1.5">公司</label>
                        <input id="vela-inq-company" name="company" class="<?php echo esc_attr($input); ?>">
                    </div>
                    <div>
                        <label for="vela-inq-country" class="block text-[13px] font-semibold text-slate-700 mb-1.5">国家</label>
                        <input id="vela-inq-country" name="country" class="<?php echo esc_attr($input); ?>">
                    </div>
                    <div>
                        <label for="vela-inq-website" class="block text-[13px] font-semibold text-slate-700 mb-1.5">网站</label>
                        <input id="vela-inq-website" type="url" name="website" class="<?php echo esc_attr($input); ?>">
                    </div>
                    <div class="md:col-span-2">
                        <label for="vela-inq-subject" class="block text-[13px] font-semibold text-slate-700 mb-1.5">主题</label>
                        <input id="vela-inq-subject" name="subject" class="<?php echo esc_attr($input); ?>">
                    </div>
                    <div class="md:col-span-2">
                        <label for="vela-inq-message" class="block text-[13px] font-semibold text-slate-700 mb-1.5">正文 *</label>
                        <textarea id="vela-inq-message" name="message" rows="8" required class="w-full rounded-lg px-3.5 py-2.5 border border-slate-300 text-[13px]"></textarea>
                    </div>
                    <div class="md:col-span-2">
                        <label for="vela-inq-files" class="block text-[13px] font-semibold text-slate-700 mb-1.5">附件</label>
                        <input id="vela-inq-files" type="file" name="vela_files[]" multiple class="text-[13px]">
                    </div>
                </div>

                <div class="px-6 pb-6 flex justify-end">
                    <button type="submit" class="ss-button ss-button-primary">提交并分析</button>
                </div>
            </form>
        </div>
        <?php
    }

    public function save_manual() {
        global $wpdb;
        $this->guard('vela_manual_inquiry');
        if (class_exists('Vela_Features') && !Vela_Features::on('inquiries', true)) wp_die('询盘接收与处理已关闭，请先开启。');
        $fields = ['name','email','phone','company','country','website','subject','message'];
        $data = [];
        foreach ($fields as $field) $data[$field] = isset($_POST[$field]) ? sanitize_textarea_field(wp_unslash($_POST[$field])) : '';
        if (empty($data['name']) || empty($data['email']) || empty($data['message']) || !is_email($data['email'])) wp_die('请填写姓名、有效邮箱和正文');
        $settings = $this->inquiry_settings();
        $attachments = Vela_Inquiry_Submission::handle_files($settings);
        if (is_wp_error($attachments)) wp_die($attachments->get_error_message());
        $now = current_time('mysql');
        $wpdb->insert($wpdb->prefix . 'vela_inquiries', [
            'created_at'=>$now, 'updated_at'=>$now, 'source'=>'manual', 'status'=>'pending',
            'name'=>$data['name'], 'email'=>$data['email'], 'phone'=>$data['phone'], 'company'=>$data['company'],
            'country'=>$data['country'], 'website'=>$data['website'], 'subject'=>$data['subject'], 'message'=>$data['message'],
            'raw'=>wp_json_encode($data, JSON_UNESCAPED_UNICODE), 'attachments'=>wp_json_encode($attachments, JSON_UNESCAPED_UNICODE),
            'page_url'=>'manual', 'ip'=>'', 'user_agent'=>'', 'content_hash'=>hash('sha256', wp_json_encode($data, JSON_UNESCAPED_UNICODE)),
        ]);
        $id = (int)$wpdb->insert_id;
        if (!class_exists('Vela_Features') || Vela_Features::on('auto_analyze', true)) Vela_Queue::schedule('vela_manual_analyze', [$id]);
        Vela_Inquiry_Submission::log($id, 'manual', '后台手动录入询盘', []);
        wp_safe_redirect(admin_url('admin.php?page=vela-inquiry&tab=inquiries&view=' . $id));
        exit;
    }

    public function render_mailboxes() {
        global $wpdb;
        if (!Vela_Capabilities::can_manage()) wp_die('权限不足');
        $rows = (array) $wpdb->get_results("SELECT * FROM {$wpdb->prefix}vela_mailboxes ORDER BY sort_order ASC, id ASC", ARRAY_A);
        $active_count = 0; $next_order = 0;
        foreach ($rows as $row) { if ($row['status'] === 'active') $active_count++; $next_order = max($next_order, (int) $row['sort_order'] + 10); }
        $edit_id = absint($_GET['mailbox_edit'] ?? 0); $editing = null;
        foreach ($rows as $row) if ((int) $row['id'] === $edit_id) $editing = $row;
        $open = $editing || isset($_GET['mailbox_new']);
        ?>
        <?php if (isset($_GET['mailbox_saved'])) : ?><div class="ss-mail-notice" role="status"><?php echo $_GET['mailbox_saved'] === 'created' ? '子邮箱已添加。' : '子邮箱已更新。'; ?></div><?php endif; ?>
        <section class="ss-card ss-mailbox-list">
            <div class="ss-card-header ss-mailbox-header">
                <div><h2>子邮箱</h2><p class="ss-panel-description">将有效询盘依次分配给启用的收件人。子邮箱只负责收件，无须登录授权。</p></div>
                <a class="ss-button ss-button-primary" data-mailbox-new href="<?php echo esc_url($this->hub_url('mailboxes', ['mailbox_new'=>1])); ?>">＋ 添加子邮箱</a>
            </div>
            <div class="ss-mailbox-toolbar"><div class="ss-mailbox-count"><strong><?php echo count($rows); ?></strong> 个邮箱 <span>·</span> <strong><?php echo $active_count; ?></strong> 个参与轮询</div><div><label class="screen-reader-text" for="ss-mailbox-search">搜索子邮箱</label><input id="ss-mailbox-search" type="search" placeholder="搜索邮箱或负责人" class="ss-input"></div></div>
            <div class="ss-mailbox-table-wrap"><table class="ss-mailbox-table">
                <thead><tr><th>负责人 / 备注</th><th>邮箱地址</th><th>分配状态</th><th>轮询顺序</th><th>操作</th></tr></thead>
                <tbody>
                <?php foreach ($rows as $row) : ?>
                    <tr data-mailbox-row data-search="<?php echo esc_attr($row['email'] . ' ' . $row['remark']); ?>">
                        <td><strong><?php echo esc_html($row['remark'] ?: '未填写负责人'); ?></strong></td>
                        <td class="ss-mailbox-email"><?php echo esc_html($row['email']); ?></td>
                        <td><span class="ss-badge <?php echo $row['status'] === 'active' ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-500'; ?>"><?php echo $row['status'] === 'active' ? '参与轮询' : '已停用'; ?></span></td>
                        <td><?php echo (int) $row['sort_order']; ?></td>
                        <td><div class="ss-mailbox-actions"><a class="ss-button" data-mailbox-edit="<?php echo (int) $row['id']; ?>" href="<?php echo esc_url($this->hub_url('mailboxes', ['mailbox_edit'=>(int)$row['id']])); ?>" aria-label="<?php echo esc_attr('编辑 ' . $row['email']); ?>">编辑</a><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="vela_mailbox_delete"><input type="hidden" name="id" value="<?php echo (int) $row['id']; ?>"><?php wp_nonce_field('vela_mailbox_delete'); ?><button class="ss-button ss-button-danger" aria-label="<?php echo esc_attr('删除 ' . $row['email']); ?>" onclick="return confirm('删除这个子邮箱？历史分配记录会保留。仅暂停接收新询盘可在编辑中停用。')">删除</button></form></div></td>
                    </tr>
                <?php endforeach; ?>
                <tr id="ss-mailbox-empty" <?php echo $rows ? 'hidden' : ''; ?>><td colspan="5"><strong><?php echo $rows ? '没有匹配的子邮箱' : '添加第一个收件人'; ?></strong><p class="ss-field-help"><?php echo $rows ? '试试其他邮箱地址或负责人姓名。' : '填写邮箱地址即可加入轮询，可随时编辑或停用。'; ?></p></td></tr>
                </tbody>
            </table></div>
            <p class="ss-mailbox-footer">顺序数值越小越先参与轮询；停用后不再接收新分配，历史记录保留。</p>
        </section>
        <dialog id="ss-mailbox-dialog" class="ss-mailbox-dialog" aria-labelledby="ss-mailbox-title" <?php echo $open ? 'open' : ''; ?>>
            <form id="ss-mailbox-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="vela_mailbox_save"><input type="hidden" name="id" value="<?php echo (int) ($editing['id'] ?? 0); ?>"><?php wp_nonce_field('vela_mailbox_save'); ?>
                <div class="ss-mailbox-dialog-header"><div><h2 id="ss-mailbox-title"><?php echo $editing ? '编辑子邮箱' : '添加子邮箱'; ?></h2><p class="ss-field-help">设置接收询盘通知的邮箱和负责人。</p></div><button type="button" class="ss-mailbox-close" data-mailbox-close aria-label="关闭">×</button></div>
                <div class="ss-mailbox-dialog-body">
                    <div><label for="ss-mailbox-email">邮箱地址 <span aria-hidden="true">*</span></label><input id="ss-mailbox-email" type="email" name="email" required maxlength="191" autocomplete="email" placeholder="sales@example.com" value="<?php echo esc_attr($editing['email'] ?? ''); ?>"></div>
                    <div><label for="ss-mailbox-remark">负责人 / 备注（可选）</label><input id="ss-mailbox-remark" name="remark" maxlength="191" placeholder="例如：华东销售 · 张先生" value="<?php echo esc_attr($editing['remark'] ?? ''); ?>"></div>
                    <label class="ss-mailbox-status"><input type="checkbox" name="status" value="active" <?php checked(!$editing || $editing['status'] === 'active'); ?>><span><strong>参与询盘轮询</strong><small>开启后接收新分配，关闭后保留邮箱与历史记录。</small></span></label>
                    <details class="ss-mailbox-order"><summary>轮询顺序</summary><label for="ss-mailbox-order">顺序值</label><input id="ss-mailbox-order" type="number" name="sort_order" min="0" value="<?php echo (int) ($editing['sort_order'] ?? $next_order); ?>"><p class="ss-field-help">数值越小越靠前，新邮箱默认排在最后。</p></details>
                </div>
                <div class="ss-mailbox-dialog-footer"><a class="ss-button" data-mailbox-close href="<?php echo esc_url($this->hub_url('mailboxes')); ?>">取消</a><button type="submit" class="ss-button ss-button-primary" id="ss-mailbox-submit"><?php echo $editing ? '保存修改' : '添加邮箱'; ?></button></div>
            </form>
        </dialog>
        <script type="application/json" id="ss-mailbox-data"><?php echo wp_json_encode(array_map(function($row) { return array_intersect_key($row, array_flip(['id','email','remark','status','sort_order'])); }, $rows), JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT); ?></script>
        <script>
        (() => {
            const dialog = document.getElementById('ss-mailbox-dialog');
            const form = document.getElementById('ss-mailbox-form');
            const rows = JSON.parse(document.getElementById('ss-mailbox-data').textContent);
            const title = document.getElementById('ss-mailbox-title');
            const submit = document.getElementById('ss-mailbox-submit');
            let opener;
            const show = (row, trigger) => {
                opener = trigger;
                form.elements.id.value = row ? row.id : 0;
                form.elements.email.value = row ? row.email : '';
                form.elements.remark.value = row ? row.remark : '';
                form.elements.status.checked = !row || row.status === 'active';
                form.elements.sort_order.value = row ? row.sort_order : <?php echo (int)$next_order; ?>;
                title.textContent = row ? '编辑子邮箱' : '添加子邮箱';
                submit.textContent = row ? '保存修改' : '添加邮箱';
                form.querySelector('details').open = false;
                if (!dialog.open) dialog.showModal();
                form.elements.email.focus();
            };
            document.querySelectorAll('[data-mailbox-new]').forEach(button => button.addEventListener('click', event => { event.preventDefault(); show(null, button); }));
            document.querySelectorAll('[data-mailbox-edit]').forEach(button => button.addEventListener('click', event => { event.preventDefault(); const row = rows.find(item => String(item.id) === button.dataset.mailboxEdit); if (row) show(row, button); }));
            document.querySelectorAll('[data-mailbox-close]').forEach(button => button.addEventListener('click', event => { event.preventDefault(); dialog.close(); }));
            dialog.addEventListener('close', () => { if (opener) opener.focus(); });
            if (dialog.open) { dialog.removeAttribute('open'); dialog.showModal(); }
            document.getElementById('ss-mailbox-search').addEventListener('input', event => {
                const query = event.target.value.trim().toLowerCase(); let matches = 0;
                document.querySelectorAll('[data-mailbox-row]').forEach(row => { row.hidden = !row.dataset.search.toLowerCase().includes(query); if (!row.hidden) matches++; });
                const empty = document.getElementById('ss-mailbox-empty');
                empty.hidden = matches > 0;
                if (rows.length) empty.querySelector('strong').textContent = '没有匹配的子邮箱';
            });
        })();
        </script>
        <?php
    }


    public function save_mailbox() {
        global $wpdb;
        $this->guard('vela_mailbox_save');
        $id = isset($_POST['id']) ? absint($_POST['id']) : 0;
        $email = isset($_POST['email']) ? sanitize_email(wp_unslash($_POST['email'])) : '';
        if (!is_email($email) || strlen($email) > 191) wp_die('请填写有效的子邮箱地址。');
        $table = $wpdb->prefix . 'vela_mailboxes';
        if ($id && !$wpdb->get_row($wpdb->prepare("SELECT id FROM {$table} WHERE id = %d", $id), ARRAY_A)) wp_die('该子邮箱已不存在，请返回列表刷新后重试。');
        if ($wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE email = %s AND id <> %d LIMIT 1", $email, $id))) wp_die('该邮箱已在列表中，请直接编辑现有子邮箱。');
        $remark = isset($_POST['remark']) ? sanitize_text_field(wp_unslash($_POST['remark'])) : '';
        if (!preg_match('/^.{0,191}$/usD', $remark)) wp_die('负责人 / 备注请控制在 191 个字符以内。');
        $values = [
            'email'=>$email, 'remark'=>$remark,
            'status'=>!empty($_POST['status']) && $_POST['status'] === 'active' ? 'active' : 'inactive',
            'sort_order'=>isset($_POST['sort_order']) ? max(0, (int)$_POST['sort_order']) : 0,
            'updated_at'=>current_time('mysql'),
        ];
        if ($id) $result = $wpdb->update($table, $values, ['id'=>$id]);
        else { $values['created_at'] = current_time('mysql'); $result = $wpdb->insert($table, $values); }
        if ($result === false) wp_die('保存失败，请刷新列表后重试；邮箱地址不能重复。');
        wp_safe_redirect(admin_url('admin.php?page=vela-inquiry&tab=mailboxes&mailbox_saved=' . ($id ? 'updated' : 'created')));
        exit;
    }

    public function delete_mailbox() {
        global $wpdb;
        $this->guard('vela_mailbox_delete');
        $id = (int)($_POST['id'] ?? 0);
        if ($id) $wpdb->delete($wpdb->prefix . 'vela_mailboxes', ['id'=>$id], ['%d']);
        wp_safe_redirect(admin_url('admin.php?page=vela-inquiry&tab=mailboxes'));
        exit;
    }
    public function render_usage() {
        global $wpdb;
        if (!Vela_Capabilities::can_manage()) wp_die('权限不足');

        $totals = $wpdb->get_row("SELECT COUNT(*) AS calls, SUM(prompt_tokens) AS prompt_tokens, SUM(completion_tokens) AS completion_tokens, SUM(total_tokens) AS total_tokens, SUM(input_cost) AS input_cost, SUM(output_cost) AS output_cost, SUM(search_calls) AS search_calls, SUM(cached_hits) AS cached_hits, SUM(search_cost) AS search_cost, SUM(total_cost) AS total_cost, SUM(duration_ms) AS duration_ms FROM {$wpdb->prefix}vela_usage_metrics", ARRAY_A) ?: [];
        $rows = $wpdb->get_results("SELECT m.*, i.email AS inquiry_email FROM {$wpdb->prefix}vela_usage_metrics m LEFT JOIN {$wpdb->prefix}vela_inquiries i ON i.id = m.inquiry_id ORDER BY m.id DESC LIMIT 100", ARRAY_A);
        $cache = $wpdb->get_row("SELECT COUNT(*) AS entries, SUM(hits) AS hits FROM {$wpdb->prefix}vela_search_cache", ARRAY_A) ?: [];
        $stats = [
            [(int) ($totals['calls'] ?? 0), '分析次数'],
            [number_format_i18n((float) ($totals['total_tokens'] ?? 0)), '总 Token'],
            [number_format_i18n((float) ($totals['search_calls'] ?? 0)), '搜索调用'],
            [esc_html(number_format_i18n((float) ($totals['total_cost'] ?? 0), 6)), '总费用'],
        ];
        ?>
        <div class="space-y-5">
            <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
                <?php foreach ($stats as $stat) : ?>
                    <div class="ss-card bg-white border border-slate-200 rounded-2xl px-6 py-5">
                        <div class="text-2xl font-bold text-slate-800 leading-none"><?php echo $stat[0]; ?></div>
                        <div class="text-[12px] text-slate-500 mt-2.5"><?php echo esc_html($stat[1]); ?></div>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="ss-card bg-white border border-slate-200 rounded-2xl overflow-hidden">
                <div class="ss-card-header px-6 py-4 border-b border-slate-100 bg-slate-50/70 flex items-center justify-between flex-wrap gap-3">
                    <h2 class="text-[18px] font-bold text-slate-800 m-0">累计统计</h2>
                    <div class="flex items-center gap-3 flex-wrap">
                        <span class="ss-badge inline-flex items-center gap-1.5 text-[12px] font-semibold px-3 py-1 rounded-full bg-blue-50 text-blue-700">队列：<?php echo esc_html(Vela_Queue::engine()); ?></span>
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                            <input type="hidden" name="action" value="vela_clear_search_cache">
                            <?php wp_nonce_field('vela_clear_search_cache'); ?>
                            <button type="submit" class="ss-button ss-button-danger" onclick="return confirm('确认清空全部搜索缓存？')">清空搜索缓存</button>
                        </form>
                    </div>
                </div>
                <div class="ss-card-body p-6 grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-x-8 gap-y-4 text-[13px]">
                    <?php
                    $pairs = [
                        ['模型输入 Token', number_format_i18n((float) ($totals['prompt_tokens'] ?? 0))],
                        ['模型输出 Token', number_format_i18n((float) ($totals['completion_tokens'] ?? 0))],
                        ['模型输入费用', number_format_i18n((float) ($totals['input_cost'] ?? 0), 6)],
                        ['模型输出费用', number_format_i18n((float) ($totals['output_cost'] ?? 0), 6)],
                        ['搜索缓存命中', number_format_i18n((float) ($totals['cached_hits'] ?? 0))],
                        ['搜索费用', number_format_i18n((float) ($totals['search_cost'] ?? 0), 6)],
                        ['累计耗时', number_format_i18n((float) ($totals['duration_ms'] ?? 0) / 1000, 2) . ' 秒'],
                        ['搜索缓存条目', number_format_i18n((float) ($cache['entries'] ?? 0))],
                    ];
                    foreach ($pairs as $pair) : ?>
                        <div class="flex justify-between gap-4 border-b border-slate-100 pb-2.5">
                            <span class="text-slate-500"><?php echo esc_html($pair[0]); ?></span>
                            <span class="font-semibold text-slate-800"><?php echo esc_html($pair[1]); ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="ss-card bg-white border border-slate-200 rounded-2xl overflow-hidden shadow-sm">
                <div class="ss-card-header px-6 py-4 border-b border-slate-100 bg-slate-50/70">
                    <h2 class="text-[18px] font-bold text-slate-800 m-0">最近 100 条用量</h2>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-[13px]" style="border-collapse:collapse">
                        <thead>
                            <tr class="bg-slate-50 text-left text-[12px] uppercase tracking-wider text-slate-500">
                                <th class="px-5 py-3">ID</th>
                                <th class="px-5 py-3">询盘</th>
                                <th class="px-5 py-3">协议 / 模型</th>
                                <th class="px-5 py-3">输入</th>
                                <th class="px-5 py-3">输出</th>
                                <th class="px-5 py-3">总 Token</th>
                                <th class="px-5 py-3">搜索</th>
                                <th class="px-5 py-3">缓存命中</th>
                                <th class="px-5 py-3">总费用</th>
                                <th class="px-5 py-3">耗时</th>
                                <th class="px-5 py-3">时间</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ((array) $rows as $row) : ?>
                            <tr class="border-t border-slate-100 hover:bg-slate-50/70 transition-colors">
                                <td class="px-5 py-3 text-slate-500"><?php echo (int) $row['id']; ?></td>
                                <td class="px-5 py-3">
                                    <a href="<?php echo esc_url($this->hub_url('inquiries', ['view' => (int) $row['inquiry_id']])); ?>" class="text-blue-600 hover:text-blue-800 no-underline">#<?php echo (int) $row['inquiry_id']; ?></a>
                                    <span class="text-slate-500 text-xs ml-1"><?php echo esc_html($row['inquiry_email'] ?? ''); ?></span>
                                </td>
                                <td class="px-5 py-3 text-slate-600"><?php echo esc_html($row['provider'] . ' / ' . $row['model']); ?></td>
                                <td class="px-5 py-3 text-slate-500"><?php echo (int) $row['prompt_tokens']; ?></td>
                                <td class="px-5 py-3 text-slate-500"><?php echo (int) $row['completion_tokens']; ?></td>
                                <td class="px-5 py-3 font-medium text-slate-700"><?php echo (int) $row['total_tokens']; ?></td>
                                <td class="px-5 py-3 text-slate-500"><?php echo (int) $row['search_calls']; ?></td>
                                <td class="px-5 py-3 text-slate-500"><?php echo (int) $row['cached_hits']; ?></td>
                                <td class="px-5 py-3 text-slate-500"><?php echo esc_html(number_format_i18n((float) $row['total_cost'], 6)); ?></td>
                                <td class="px-5 py-3 text-slate-500"><?php echo esc_html(number_format_i18n((float) $row['duration_ms'] / 1000, 2)); ?>s</td>
                                <td class="px-5 py-3 text-slate-500 whitespace-nowrap"><?php echo esc_html($row['created_at']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$rows) : ?>
                            <tr><td colspan="11" class="px-5 py-14 text-center text-slate-500">暂无用量记录</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <?php
    }

    public function render_settings() {
        if (!Vela_Capabilities::can_manage()) wp_die('权限不足');
        $s = $this->inquiry_settings(); $ai = $this->ai_settings(); $search = $this->search_settings();
        $input = 'ss-input w-full';
        $area = 'w-full rounded-lg px-3.5 py-2.5 border border-slate-300 text-[13px] font-mono';
        $lbl = 'block text-[13px] font-semibold text-slate-700 mb-1.5';
        $card = 'ss-card bg-white border border-slate-200 rounded-xl overflow-hidden';
        $cardhd = 'ss-card-header px-6 py-4 border-b border-slate-100 bg-slate-50/70';
        $mail_provider_meta = Vela_Inquiry_Mail_Settings::providers();
        $selected_mail_provider = Vela_Inquiry_Mail_Settings::selected($s);
        $returned_provider = sanitize_key($_GET['mail_provider'] ?? '');
        if (isset($_GET['mail_oauth']) && isset($mail_provider_meta[$returned_provider]) && $mail_provider_meta[$returned_provider]['type'] === 'oauth') $selected_mail_provider = $returned_provider;
        $mail_public_profiles = Vela_Inquiry_Mail_Settings::public_profiles($s);
        $s = Vela_Inquiry_Mail_Settings::resolve($s);
        if (!isset($mail_provider_meta[$selected_mail_provider])) $selected_mail_provider = 'default';
        ?>
        <div>
            <?php if (isset($_GET['mail_oauth'])) : $oauth_notices = ['connected'=>'邮件账号已连接，将自动使用授权邮箱发信。保存全部设置后启用此连接。','disconnected'=>'已移除本站保存的授权令牌。需要时可重新连接。','settings'=>'请核对当前应用信息后重新连接，无须先保存设置。Gmail 请使用 Web 应用的 Client ID，不能填写服务账号邮箱。','quick_unavailable'=>'此服务商尚未配置快捷授权应用，可填写下方应用信息手动连接。','state'=>'授权请求已过期或不匹配，请从本站重新点击连接账号。','denied'=>'授权未完成，请重新连接并同意发送邮件权限。','token'=>'无法取得长期授权，请核对 Client Secret、回调地址和应用发布状态后重试。','identity'=>'未能读取授权邮箱，请重新连接，并同意读取邮箱地址 / 账号信息的权限。Zoho 应用需启用对应数据中心。']; ?>
                <div class="ss-mail-notice"><?php echo esc_html($oauth_notices[sanitize_key($_GET['mail_oauth'])] ?? '授权未完成，请重新连接账号。'); ?></div>
            <?php endif; ?>
            <?php if (isset($_GET['updated'])) : ?>
                <div class="bg-emerald-50 border border-emerald-200 text-emerald-800 rounded-xl px-5 py-3.5 mb-5 text-[13px]">设置已保存。</div>
            <?php endif; ?>
            <?php if (isset($_GET['template_test'])) : ?>
                <div class="<?php echo $_GET['template_test'] === 'ok' ? 'bg-emerald-50 border-emerald-200 text-emerald-800' : 'bg-red-50 border-red-200 text-red-800'; ?> rounded-xl px-5 py-3.5 mb-5 text-[13px]"><?php echo $_GET['template_test'] === 'ok' ? '模板测试邮件已发送。' : '模板测试邮件发送失败。'; ?></div>
            <?php endif; ?>
            <?php if (isset($_GET['test_smtp'])) : ?>
                <div class="<?php echo $_GET['test_smtp'] === 'ok' ? 'bg-emerald-50 border-emerald-200 text-emerald-800' : 'bg-red-50 border-red-200 text-red-800'; ?> rounded-xl px-5 py-3.5 mb-5 text-[13px]"><?php echo $_GET['test_smtp'] === 'ok' ? '发送通道已接受测试邮件，请检查收件箱及垃圾邮件。' : '测试邮件发送失败，请按下方诊断检查配置。'; ?></div>
            <?php endif; ?>
            <?php if (isset($_GET['test_smtp']) || isset($_GET['template_test'])) : $mail_test = get_transient('vela_mail_test_' . get_current_user_id()); ?>
                <?php if (is_array($mail_test) && !empty($mail_test['error'])) : ?><div role="alert" class="bg-red-50 border border-red-100 text-red-700 rounded-xl px-5 py-3.5 mb-5 text-[13px]"><?php echo esc_html($mail_test['error']); ?></div><?php endif; ?>
            <?php endif; ?>
            <?php if (isset($_GET['report_result'])) : $report_notice = get_transient('vela_report_result_' . get_current_user_id()); ?>
                <?php if (is_array($report_notice)) : ?><div role="status" class="<?php echo !empty($report_notice['error']) ? 'bg-red-50 text-red-800' : 'bg-blue-50 text-blue-800'; ?> rounded-xl px-5 py-3.5 mb-5"><?php echo esc_html($report_notice['message']); ?></div><?php endif; ?>
            <?php endif; ?>

            <div id="ss-settings-layout" class="ss-settings-layout">
                <aside class="ss-settings-sidebar">
                <nav class="ss-settings-nav" aria-label="询盘设置分区" hidden>
                    <div class="ss-settings-nav-heading">设置分区<span>按模块配置询盘流程</span></div>
                    <div role="tablist" aria-label="设置分区" aria-orientation="vertical">
                    <?php foreach ([
                        'workflow' => ['功能与流程', 'dashicons-controls-repeat'],
                        'mail' => ['邮件与通知', 'dashicons-email-alt'],
                        'model' => ['模型 API', 'dashicons-superhero-alt'],
                        'prompts' => ['AI 提示词', 'dashicons-edit'],
                        'search' => ['搜索服务', 'dashicons-search'],
                        'templates' => ['邮件模板', 'dashicons-media-text'],
                        'reports' => ['周期报表', 'dashicons-chart-bar'],
                        'rules' => ['提交与保留', 'dashicons-shield'],
                        'tests' => ['发送测试', 'dashicons-controls-play'],
                    ] as $key => $section) : ?>
                        <button type="button" role="tab" id="ss-setting-tab-<?php echo esc_attr($key); ?>" aria-controls="ss-setting-<?php echo esc_attr($key); ?>" aria-selected="false" tabindex="-1" data-setting-target="<?php echo esc_attr($key); ?>"><span class="dashicons <?php echo esc_attr($section[1]); ?>" aria-hidden="true"></span><?php echo esc_html($section[0]); ?></button>
                    <?php endforeach; ?>
                    </div>
                </nav>
                <div class="ss-settings-save">
                    <span id="ss-save-hint" role="status">修改后请保存设置</span>
                    <button type="submit" form="ss-inquiry-settings-form" class="ss-button ss-button-primary">保存全部设置</button>
                </div>
                </aside>
                <div class="ss-settings-content">
            <form id="vela-mail-provider-toggle" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="vela_mail_provider_control"><input type="hidden" name="return_to" value="inquiry"><input type="hidden" name="mail_provider_enabled" value="<?php echo (class_exists('Vela_Features') ? Vela_Features::saved('mail_provider') : Vela_Inquiry_Mail_Settings::enabled()) ? '0' : '1'; ?>">
                <?php wp_nonce_field('vela_mail_provider_control'); ?>
            </form>
            <form id="ss-inquiry-settings-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="space-y-5">
                <input type="hidden" name="action" value="vela_save_settings">
                <?php wp_nonce_field('vela_save_settings'); ?>
                <?php if (class_exists('Vela_Features')) Vela_Features::render_inquiry_controls(); ?>

                <!-- 邮件通道与通知 -->
                <div id="ss-setting-mail" data-setting="邮件与通知" class="ss-settings-panel <?php echo $card; ?>">
                    <div class="<?php echo $cardhd; ?>">
                        <h2 class="text-[18px] font-bold text-slate-800 m-0">邮件通道与通知</h2>
                    </div>
                    <div class="ss-card-body p-6 space-y-5">
                        <input type="hidden" name="mail_transport" id="ss-mail-transport" value="<?php echo esc_attr(($s['mail_transport'] ?? 'smtp') === 'api' ? 'api' : 'smtp'); ?>">
                        <input type="hidden" name="api_provider" id="ss-api-provider" value="<?php echo esc_attr(($s['api_provider'] ?? 'brevo')); ?>">
                        <?php $mail_enabled = Vela_Inquiry_Mail_Settings::enabled(); $mail_plugins = Vela_Inquiry_Mail_Settings::detected_plugins(); ?>
                        <?php Vela_Admin_UI::action_toggle('Vela 邮件服务商', class_exists('Vela_Features') ? Vela_Features::saved('mail_provider') : $mail_enabled, 'vela-mail-provider-toggle'); ?>
                        <?php if (class_exists('Vela_Features')) { Vela_Features::notice('mail_provider'); Vela_Features::policy_field('mail_provider', 'feature_controls[mail_policy]'); } ?>
                        <p class="ss-field-help">点击开关立即保存；关闭时由 WordPress 当前邮件通道接管，已保存的连接保留。</p>
                        <?php if (isset($_GET['mail_provider_updated'])) echo '<p role="status">邮件服务商开关已保存。</p>'; ?>
                        <?php if (!$mail_enabled || $mail_plugins) : ?>
                        <div class="bg-blue-50/60 border border-blue-100 rounded-xl px-5 py-4" role="status">
                            <p class="ss-field-help"><?php echo !$mail_enabled ? 'Vela 邮件通道当前未接管，已启用的通知和报表使用 WordPress 当前通道。连接配置保留；接管方式保存后生效。' : '检测到已启用的同类插件：' . esc_html(implode('、', $mail_plugins)) . '。请核对邮件接管状态。'; ?></p>
                            <a class="ss-button" href="<?php echo esc_url(admin_url('admin.php?page=vela-updates')); ?>">管理邮件服务商开关</a>
                        </div>
                        <?php endif; ?>
                        <fieldset class="m-0 p-0 border-0 min-w-0 space-y-5" <?php echo $mail_enabled ? '' : 'disabled hidden'; ?>>
                        <legend class="screen-reader-text">Vela 邮件服务商连接</legend>
                        <div class="ss-mail-provider-intro"><div><strong>选择邮件服务商</strong><span>1 选择服务商 → 2 按教程连接 → 3 保存设置 → 4 发送测试邮件</span></div><span class="ss-mail-provider-secure">HTTPS API 使用 443 端口</span></div>
                        <p class="ss-field-help">第一次配置可从 Brevo、Resend 或 SendLayer 开始。已有 WP Mail SMTP 连接时，选择“默认（无）”即可使用。连接信息按服务商分别保存，保存按钮保存当前选择的连接。</p>
                        <div class="ss-mail-providers" role="radiogroup" aria-label="邮件服务商">
                            <?php foreach ($mail_provider_meta as $provider_key => $provider) : ?>
                                <label class="ss-mail-provider-card <?php echo $selected_mail_provider === $provider_key ? 'is-selected' : ''; ?>" data-mail-provider="<?php echo esc_attr($provider_key); ?>" data-mail-description="<?php echo esc_attr($provider['description']); ?>">
                                    <input type="radio" name="mail_provider_choice" value="<?php echo esc_attr($provider_key); ?>" <?php checked($selected_mail_provider, $provider_key); ?>><span class="ss-mail-provider-logo ss-mail-logo-<?php echo esc_attr($provider_key); ?>"><?php if (!empty($provider['logo'])) : ?><svg class="ss-mail-provider-logo-svg" aria-hidden="true" focusable="false"><use href="<?php echo esc_url(VELA_URL . 'assets/admin/mail-logos.svg?ver=' . rawurlencode(VELA_VERSION) . '#vela-logo-' . $provider['logo']); ?>"></use></svg><?php else : ?><span class="ss-mail-provider-none" aria-hidden="true">无</span><?php endif; ?></span><span class="ss-mail-provider-label"><?php echo esc_html($provider['label']); ?></span><?php if (in_array($provider_key, ['sendlayer','smtpcom','brevo'], true)) : ?><em>推荐</em><?php endif; ?>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        <p id="ss-mail-provider-description" class="ss-field-help ss-mail-provider-description"><?php echo esc_html($mail_provider_meta[$selected_mail_provider]['description']); ?></p>

                        <details class="ss-mail-guide">
                        <summary id="ss-mail-guide-summary"><?php echo esc_html($mail_provider_meta[$selected_mail_provider]['label']); ?> 设置教程</summary>
                        <?php foreach ($mail_provider_meta as $provider_key => $provider) : ?>
                            <div data-mail-guide="<?php echo esc_attr($provider_key); ?>" <?php echo $selected_mail_provider === $provider_key ? '' : 'hidden'; ?>>
                                <div class="ss-mail-config-heading"><?php if ($provider['guide']) : ?><a href="<?php echo esc_url($provider['guide']); ?>" target="_blank" rel="noopener noreferrer">WP Mail SMTP 图文教程 ↗</a><?php endif; ?></div>
                                <ol><?php foreach ($provider['steps'] as $step) : ?><li><?php echo esc_html($step); ?></li><?php endforeach; ?><li>完成连接后保存设置，需要时到“发送测试”检查投递。</li></ol>
                            </div>
                            <?php endforeach; ?>
                            <details><summary>域名验证和收信检查怎么做？</summary><p>在服务商后台添加发件域名，把它给出的 SPF、DKIM 等记录添加到域名 DNS 管理页面，返回服务商后台确认已验证。已有 SPF 时应合并规则，避免同一域名出现多条 SPF。DMARC 按域名现有策略设置。DNS 生效可能需要等待。</p><p>服务商接受请求后，在自己的收件箱、垃圾邮件和服务商发送日志中核对结果。若未收到，检查域名验证、账号审核、额度及沙箱收件人限制。网站服务器的 SMTP 连接超时，可请主机商开放对应出站端口，或改用 HTTPS API。</p></details>
                        </details>

                        <div id="ss-mail-api-fields" class="ss-mail-config-panel" <?php echo $s['mail_transport'] === 'api' ? '' : 'hidden'; ?>>
                            <div class="ss-mail-config-heading"><strong>API 连接信息</strong><span>密钥将加密保存，不会显示完整内容。</span></div>
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                                <div class="md:col-span-2 ss-mail-setup" data-mail-field="setup">
                                    <div class="ss-mail-config-heading"><strong>手动配置</strong><button id="ss-mail-quick-connect" type="button" class="ss-button ss-button-primary">一键授权</button></div>
                                    <p class="ss-field-help">填写自己的 Client ID 与 Client Secret 后连接账号。管理员已配置授权应用时，也可点击“一键授权”直接登录。</p>
                                    <p id="ss-mail-quick-help" class="ss-field-help" role="status" aria-live="polite"></p>
                                </div>
                                <div data-mail-field="key"><label id="ss-mail-key-label" class="<?php echo $lbl; ?>">API Key</label><input type="password" autocomplete="new-password" name="mail_api_key" class="<?php echo $input; ?>" placeholder="输入该服务商的 API Key"><p class="ss-field-help" data-mail-secret-status="api_key"></p></div>
                                <div data-mail-field="secret"><label id="ss-mail-secret-label" class="<?php echo $lbl; ?>">Secret Key</label><input type="password" autocomplete="new-password" name="api_secret" class="<?php echo $input; ?>" placeholder="输入 Secret Key"><p class="ss-field-help" data-mail-secret-status="api_secret"></p></div>
                                <div data-mail-field="domain"><label class="<?php echo $lbl; ?>">Mailgun 发送域名</label><input name="api_domain" class="<?php echo $input; ?>" value="<?php echo esc_attr($s['api_domain']); ?>" placeholder="mg.example.com"></div>
                                <div data-mail-field="channel"><label class="<?php echo $lbl; ?>">Sender Name（SMTP.com）</label><input name="api_channel" class="<?php echo $input; ?>" value="<?php echo esc_attr($s['api_channel']); ?>" placeholder="复制 Senders 页面 Name 列的值"><p class="ss-field-help">这是 SMTP.com 的发送通道名称，与下方发件人显示名称不同。</p></div>
                                <div data-mail-field="region"><label for="ss-mail-regions" class="<?php echo $lbl; ?>">区域 / 数据中心</label><select id="ss-mail-regions" name="api_region" class="<?php echo $input; ?>" aria-describedby="ss-mail-region-help"><option value="<?php echo esc_attr($s['api_region']); ?>"><?php echo esc_html($s['api_region']); ?></option></select><p id="ss-mail-region-help" class="ss-field-help"></p></div>
                                <div data-mail-field="client"><label class="<?php echo $lbl; ?>">Client ID</label><input name="oauth_client_id" class="<?php echo $input; ?>" value="<?php echo esc_attr($s['oauth_client_id']); ?>" autocomplete="off"></div>
                                <div data-mail-field="client"><label class="<?php echo $lbl; ?>">Client Secret</label><input name="oauth_client_secret" type="password" autocomplete="new-password" class="<?php echo $input; ?>" placeholder="输入 Client Secret 的 Value"><p class="ss-field-help" data-mail-secret-status="oauth_client_secret"></p></div>
                                <details data-mail-field="tenant"><summary>高级：Microsoft 租户范围</summary><label class="<?php echo $lbl; ?>">Microsoft Tenant</label><input name="oauth_tenant" class="<?php echo $input; ?>" value="<?php echo esc_attr($s['oauth_tenant']); ?>" placeholder="common"><p class="ss-field-help">通常保持 common；仅限特定企业租户的应用再修改。</p></details>
                                <div class="md:col-span-2" data-mail-field="oauth"><div id="ss-mail-manual-redirect"><label class="<?php echo $lbl; ?>">授权回调地址</label><input class="<?php echo $input; ?>" readonly value="<?php echo esc_attr(Vela_Inquiry_Mail_OAuth::redirect_uri()); ?>" aria-label="授权回调地址"><p class="ss-field-help">把完整地址复制到服务商应用的 Web 回调设置，然后直接点击连接账号。</p></div><p id="ss-mail-oauth-status" class="ss-field-help"></p><button id="ss-mail-connect" type="button" class="ss-button">连接账号</button> <a id="ss-mail-disconnect" class="ss-button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=vela_mail_disconnect'), 'vela_mail_disconnect')); ?>" hidden>断开连接</a><p id="ss-mail-action-feedback" class="ss-field-help" role="status" aria-live="polite"></p></div>
                                <details class="md:col-span-2" data-mail-field="endpoint"><summary>高级：自定义 API 地址</summary><label class="<?php echo $lbl; ?>">HTTPS API 地址</label><input type="url" name="api_endpoint" class="<?php echo $input; ?>" value="<?php echo esc_attr($s['api_endpoint']); ?>" placeholder="留空使用该服务商的官方接口"><p class="ss-field-help">通常留空。Mailgun / SparkPost 的区域通过上方区域字段选择；通用 JSON API 必须填写完整地址。</p></details>
                            </div>
                        </div>

                        <div id="ss-mail-smtp-fields" class="ss-mail-config-panel" <?php echo $selected_mail_provider === 'other_smtp' ? '' : 'hidden'; ?>>
                            <div class="ss-mail-config-heading"><strong>SMTP 连接信息</strong><span>适用于其他 SMTP；默认（无）会交给 WordPress 处理。</span></div>
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                                <div><label class="<?php echo $lbl; ?>">SMTP 主机</label><input name="smtp_host" class="<?php echo $input; ?>" value="<?php echo esc_attr($s['smtp_host']); ?>" placeholder="smtp.example.com"></div>
                                <div class="grid grid-cols-[110px_1fr] gap-3"><div><label class="<?php echo $lbl; ?>">端口</label><input type="number" name="smtp_port" min="1" max="65535" value="<?php echo esc_attr($s['smtp_port']); ?>" placeholder="465" class="w-full rounded-lg h-10 px-3 border border-slate-300 text-[13px]"></div><div><label class="<?php echo $lbl; ?>">加密</label><select name="smtp_secure" class="w-full rounded-lg h-10 px-3 border border-slate-300 text-[13px]"><option value="none" <?php selected($s['smtp_secure'], 'none'); ?>>无</option><option value="tls" <?php selected($s['smtp_secure'], 'tls'); ?>>TLS / STARTTLS（常用 587）</option><option value="ssl" <?php selected($s['smtp_secure'], 'ssl'); ?>>SSL / 隐式 TLS（常用 465）</option></select></div></div>
                                <div><label class="<?php echo $lbl; ?>">用户名</label><input name="smtp_username" class="<?php echo $input; ?>" value="<?php echo esc_attr($s['smtp_username']); ?>" placeholder="noreply@example.com"></div>
                                <div><label class="<?php echo $lbl; ?>">密码 / 授权码</label><input type="password" autocomplete="new-password" name="smtp_password" class="<?php echo $input; ?>" placeholder="留空表示不修改"><p class="ss-field-help" data-mail-secret-status="smtp_password"></p></div>
                            </div>
                        </div>
                        <label class="ss-mail-clear"><input type="checkbox" name="mail_clear_credentials" value="1"> 清除当前服务商已保存的密钥和授权（保存后生效）</label>

                        <div class="ss-mail-config-panel ss-mail-sender-fields"><div class="ss-mail-config-heading"><strong>发件身份</strong></div><p id="ss-mail-sender-auto" class="ss-field-help" role="status"></p><div class="grid grid-cols-1 md:grid-cols-2 gap-4"><div id="ss-mail-sender-manual"><label class="<?php echo $lbl; ?>">已验证的发件邮箱</label><input type="email" name="from_email" class="<?php echo $input; ?>" value="<?php echo esc_attr($s['from_email']); ?>"><p class="ss-field-help">API Key 可用于多个发件地址，请填写服务商已验证的邮箱。</p></div><div><label class="<?php echo $lbl; ?>">发件人名称（可选）</label><input name="from_name" class="<?php echo $input; ?>" value="<?php echo esc_attr($s['from_name']); ?>"></div></div></div>

                        </fieldset>
                        <div class="bg-blue-50/60 border border-blue-100 rounded-xl px-5 py-4">
                            <div class="flex items-center gap-2 mb-1.5">
                                <span class="dashicons dashicons-email-alt text-blue-600 text-base"></span>
                                <label class="text-[14px] font-bold text-slate-800 m-0">主邮箱（收件总入口）</label>
                            </div>
                            <input type="email" name="primary_email" class="<?php echo $input; ?>" value="<?php echo esc_attr($s['primary_email']); ?>" placeholder="<?php echo esc_attr((string) get_option('admin_email')); ?>">
                            <p class="text-[13px] text-slate-600 mt-2 mb-0">此邮箱单独接收带负责人的分配通知与周期报表；子邮箱只接收询盘。<strong>留空时使用 WordPress 站点邮箱：<?php echo esc_html((string) get_option('admin_email')); ?></strong></p>
                        </div>
                    </div>
                </div>

                <!-- 模型 API -->
                <div id="ss-setting-model" data-setting="模型 API" class="ss-settings-panel <?php echo $card; ?>">
                    <div class="<?php echo $cardhd; ?>">
                        <h2 class="text-[18px] font-bold text-slate-800 m-0">模型连接</h2><p class="ss-panel-description">接入你自己的 API，获取账号可用模型并选择。</p>
                    </div>
                    <div class="ss-card-body p-6 grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div><label for="ss-model-provider" class="<?php echo $lbl; ?>">接口协议</label><select id="ss-model-provider" name="provider" class="<?php echo $input; ?>"><option value="openai" <?php selected($ai['provider'], 'openai'); ?>>OpenAI 兼容</option><option value="claude" <?php selected($ai['provider'], 'claude'); ?>>Claude 原生</option></select></div>
                        <div><label for="ss-model-base" class="<?php echo $lbl; ?>">Base URL</label><input id="ss-model-base" name="base_url" class="<?php echo $input; ?>" value="<?php echo esc_attr($ai['base_url']); ?>"><p class="ss-field-help">填写接口根路径，例如 https://api.openai.com/v1</p></div>
                        <div><label for="ss-model-key" class="<?php echo $lbl; ?>">API Key</label><input id="ss-model-key" type="password" autocomplete="new-password" name="api_key" class="<?php echo $input; ?>" placeholder="<?php echo !empty($ai['api_key']) ? '已保存 · 留空保留现有密钥' : '输入你的 API Key'; ?>"><p class="ss-field-help">密钥加密保存，拉取列表使用已保存的连接。</p></div>
                        <div><label for="ss-model-id" class="<?php echo $lbl; ?>">当前模型 ID</label><input id="ss-model-id" name="model" class="<?php echo $input; ?>" value="<?php echo esc_attr($ai['model']); ?>"><p class="ss-field-help">从下方列表选择，也可以手动填写。</p></div>
                        <div class="ss-model-discovery md:col-span-2">
                            <div class="ss-discovery-heading"><div><h3>可用模型</h3><p>从接口直接读取当前账号的模型列表</p></div><button id="ss-fetch-models" type="button" class="ss-button">拉取模型列表</button></div>
                            <p id="ss-model-feedback" role="status" aria-live="polite" class="ss-field-help">保存连接配置后，即可获取模型。</p>
                            <div id="ss-model-results" hidden><label for="ss-model-search" class="screen-reader-text">搜索模型</label><input id="ss-model-search" type="search" placeholder="搜索模型名称或 ID…" class="<?php echo $input; ?>"><label for="ss-model-list" class="screen-reader-text">可用模型列表</label><select id="ss-model-list" size="6" aria-describedby="ss-model-feedback"></select><p class="ss-field-help">选择后写入模型 ID，点击“保存全部设置”生效。列表中可能包含非对话模型，请选择支持当前协议的文本模型。</p></div>
                        </div>
                        <details class="ss-model-advanced md:col-span-2"><summary>高级参数与费用 <span>超时、Token、检索和计费</span></summary><div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div class="grid grid-cols-3 gap-3">
                            <div><label class="<?php echo $lbl; ?>">超时（秒）</label><input type="number" name="timeout" value="<?php echo esc_attr($ai['timeout']); ?>" class="w-full rounded-lg h-10 px-3 border border-slate-300 text-[13px]"></div>
                            <div><label class="<?php echo $lbl; ?>">最大 Token</label><input type="number" name="max_tokens" value="<?php echo esc_attr($ai['max_tokens']); ?>" class="w-full rounded-lg h-10 px-3 border border-slate-300 text-[13px]"></div>
                            <div><label class="<?php echo $lbl; ?>">温度</label><input type="number" step="0.1" min="0" max="2" name="temperature" value="<?php echo esc_attr($ai['temperature']); ?>" class="w-full rounded-lg h-10 px-3 border border-slate-300 text-[13px]"></div>
                        </div>
                        <div class="grid grid-cols-2 gap-3">
                            <div><label class="<?php echo $lbl; ?>">每次检索条数</label><input type="number" name="search_results_per_query" value="<?php echo esc_attr($ai['search_results_per_query']); ?>" class="w-full rounded-lg h-10 px-3 border border-slate-300 text-[13px]"></div>
                            <div><label class="<?php echo $lbl; ?>">搜索结果字符上限</label><input type="number" name="search_total_chars" value="<?php echo esc_attr($ai['search_total_chars']); ?>" class="w-full rounded-lg h-10 px-3 border border-slate-300 text-[13px]"></div>
                        </div>
                        <div class="grid grid-cols-3 gap-3">
                            <div><label class="<?php echo $lbl; ?>">搜索超时(秒)</label><input type="number" name="search_timeout" value="<?php echo esc_attr($ai['search_timeout']); ?>" class="w-full rounded-lg h-10 px-3 border border-slate-300 text-[13px]"></div>
                            <div><label class="<?php echo $lbl; ?>">搜索缓存天数</label><input type="number" name="search_cache_days" value="<?php echo esc_attr($ai['search_cache_days']); ?>" class="w-full rounded-lg h-10 px-3 border border-slate-300 text-[13px]"></div>
                            <div><label class="<?php echo $lbl; ?>">AI 重试次数</label><input type="number" name="retries" value="<?php echo esc_attr($ai['retries']); ?>" class="w-full rounded-lg h-10 px-3 border border-slate-300 text-[13px]"></div>
                        </div>
                        <div class="grid grid-cols-3 gap-3 md:col-span-2">
                            <div><label class="<?php echo $lbl; ?>">输入单价 / 1M</label><input type="number" step="0.000001" min="0" name="input_cost_per_m" value="<?php echo esc_attr($ai['input_cost_per_m']); ?>" class="w-full rounded-lg h-10 px-3 border border-slate-300 text-[13px]"></div>
                            <div><label class="<?php echo $lbl; ?>">输出单价 / 1M</label><input type="number" step="0.000001" min="0" name="output_cost_per_m" value="<?php echo esc_attr($ai['output_cost_per_m']); ?>" class="w-full rounded-lg h-10 px-3 border border-slate-300 text-[13px]"></div>
                            <div><label class="<?php echo $lbl; ?>">搜索单价 / 次</label><input type="number" step="0.000001" min="0" name="search_cost_per_call" value="<?php echo esc_attr($ai['search_cost_per_call']); ?>" class="w-full rounded-lg h-10 px-3 border border-slate-300 text-[13px]"></div>
                        </div>
                        </div></details>
                        <details class="ss-model-advanced md:col-span-2"><summary>调试工具</summary><p class="ss-field-help">保存模型设置后，可用模拟询盘检查分析效果；调试不会分配或发送询盘通知。</p><a class="ss-button" href="<?php echo esc_url($this->hub_url('ai-test')); ?>">打开 AI 测试</a></details>
                    </div>
                </div>

                <!-- AI 提示词 -->
                <div id="ss-setting-prompts" data-setting="AI 提示词" class="ss-settings-panel <?php echo $card; ?>">
                    <div class="<?php echo $cardhd; ?>"><h2 class="text-[18px] font-bold text-slate-800 m-0">AI 提示词</h2></div>
                    <div class="ss-card-body p-6 space-y-4">
                        <div><label class="<?php echo $lbl; ?>">垃圾检测提示词</label><textarea name="ai_prompts[spam]" rows="4" class="<?php echo $area; ?>"><?php echo esc_textarea(Vela_Inquiry_AI::prompt_setting('spam')); ?></textarea></div>
                        <p class="text-[13px] text-slate-500">需求与核实分别调用模型。采购需求决定意向；客户信息用于核实背景与风险，不改写意向。现有自定义提示词继续保留，系统会附加阶段规则。</p>
                        <div><label class="<?php echo $lbl; ?>">客户信息核实提示词</label><textarea name="ai_prompts[background]" rows="4" class="<?php echo $area; ?>"><?php echo esc_textarea(Vela_Inquiry_AI::prompt_setting('background')); ?></textarea></div>
                        <div><label class="<?php echo $lbl; ?>">采购需求与意向提示词</label><textarea name="ai_prompts[summary]" rows="4" class="<?php echo $area; ?>"><?php echo esc_textarea(Vela_Inquiry_AI::prompt_setting('summary')); ?></textarea></div>
                    </div>
                </div>

                <!-- 搜索 API -->
                <div id="ss-setting-search" data-setting="搜索服务" class="ss-settings-panel <?php echo $card; ?>">
                    <div class="<?php echo $cardhd; ?>"><h2 class="text-[18px] font-bold text-slate-800 m-0">搜索 API</h2></div>
                    <div class="ss-card-body p-6 grid grid-cols-1 lg:grid-cols-2 gap-5">
                        <?php foreach (['serper'=>'Serper','tavily'=>'Tavily','brave'=>'Brave Search','bing'=>'Bing Search','google'=>'Google Custom Search'] as $key=>$label) : $item = $search[$key] ?? []; ?>
                        <div class="border border-slate-200 rounded-xl p-5">
                            <div class="flex items-center justify-between mb-3.5">
                                <h3 class="text-[14px] font-bold text-slate-800 m-0"><?php echo esc_html($label); ?></h3>
                                <label class="flex items-center gap-2 text-[13px] text-slate-600"><input type="checkbox" name="search[<?php echo esc_attr($key); ?>][enabled]" value="1" <?php checked(!empty($item['enabled'])); ?>> 启用</label>
                            </div>
                            <div class="space-y-3">
                                <input type="password" name="search[<?php echo esc_attr($key); ?>][api_key]" aria-label="<?php echo esc_attr($label); ?> API Key" placeholder="API Key（留空表示不修改）" class="w-full rounded-lg h-10 px-3.5 border border-slate-300 text-[13px]">
                                <input name="search[<?php echo esc_attr($key); ?>][endpoint]" aria-label="<?php echo esc_attr($label); ?> Endpoint" placeholder="Endpoint，留空使用官方地址" class="w-full rounded-lg h-10 px-3.5 border border-slate-300 text-[13px]" value="<?php echo esc_attr($item['endpoint'] ?? ''); ?>">
                                <?php if ($key === 'google') : ?><input name="search[<?php echo esc_attr($key); ?>][cx]" aria-label="<?php echo esc_attr($label); ?> CX" placeholder="Custom Search CX" class="w-full rounded-lg h-10 px-3.5 border border-slate-300 text-[13px]" value="<?php echo esc_attr($item['cx'] ?? ''); ?>"><?php endif; ?>
                                <textarea name="search[<?php echo esc_attr($key); ?>][params]" aria-label="<?php echo esc_attr($label); ?> 额外参数 JSON" rows="2" placeholder='额外参数 JSON，例如 {"gl":"us"}' class="w-full rounded-lg px-3.5 py-2.5 border border-slate-300 text-[12px] font-mono"><?php echo esc_textarea($item['params'] ?? ''); ?></textarea>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- 邮件模板 -->
                <div id="ss-setting-templates" data-setting="邮件模板" class="ss-settings-panel <?php echo $card; ?>">
                    <div class="<?php echo $cardhd; ?>"><h2 class="text-[18px] font-bold text-slate-800 m-0">邮件模板</h2></div>
                    <div class="ss-card-body p-6 grid grid-cols-1 gap-4">
                        <p class="ss-field-help">子邮箱收到结论、询盘表单和详情链接；主邮箱单独收到同一询盘，并附上分配负责人。两类邮件分别编辑和预览。</p>
                        <div><label class="<?php echo $lbl; ?>">子邮箱 · 询盘邮件主题</label><input name="email_templates[inquiry_subject]" class="<?php echo $input; ?>" value="<?php echo esc_attr(Vela_Email_Templates::get('inquiry_subject')); ?>"></div>
                        <div><label class="<?php echo $lbl; ?>">子邮箱 · 询盘邮件正文</label><textarea name="email_templates[inquiry_body]" rows="8" class="<?php echo $area; ?>"><?php echo esc_textarea(Vela_Email_Templates::get('inquiry_body')); ?></textarea></div>
                        <div><label class="<?php echo $lbl; ?>">主邮箱 · 分配通知主题</label><input name="email_templates[assignment_subject]" class="<?php echo $input; ?>" value="<?php echo esc_attr(Vela_Email_Templates::get('assignment_subject')); ?>"></div>
                        <div><label class="<?php echo $lbl; ?>">主邮箱 · 分配通知正文</label><textarea name="email_templates[assignment_body]" rows="8" class="<?php echo $area; ?>"><?php echo esc_textarea(Vela_Email_Templates::get('assignment_body')); ?></textarea></div>
                        <div><label class="<?php echo $lbl; ?>">无子邮箱主题</label><input name="email_templates[no_mailbox_subject]" class="<?php echo $input; ?>" value="<?php echo esc_attr(Vela_Email_Templates::get('no_mailbox_subject')); ?>"></div>
                        <div><label class="<?php echo $lbl; ?>">无子邮箱正文</label><textarea name="email_templates[no_mailbox_body]" rows="4" class="<?php echo $area; ?>"><?php echo esc_textarea(Vela_Email_Templates::get('no_mailbox_body')); ?></textarea></div>
                        <div><label class="<?php echo $lbl; ?>">周期报表主题</label><input name="email_templates[digest_subject]" class="<?php echo $input; ?>" value="<?php echo esc_attr(Vela_Email_Templates::get('digest_subject')); ?>"></div>
                        <div><label class="<?php echo $lbl; ?>">周期报表正文</label><textarea name="email_templates[digest_body]" rows="6" class="<?php echo $area; ?>"><?php echo esc_textarea(Vela_Email_Templates::get('digest_body')); ?></textarea></div>
                        <div class="bg-slate-50 rounded-xl px-4 py-3 text-[12px] text-slate-500 leading-relaxed">常用变量：{{conclusion_html}}（结论）、{{form_html}}（询盘表单）、{{detail_url}}（后台详情链接）、{{assigned_email}}、{{assigned_remark}}（仅主邮箱分配通知）。报表变量：{{report_type}}（日报 / 周报 / 月报）、{{date}}（完整周期）、{{period_start}}、{{period_end}}、{{total_count}}（全部询盘数）、{{count}}（垃圾询盘数）、{{summary_html}}（报表概况）、{{table_html}}（明细）。兼容变量：{{grade}}、{{score}}、{{background_html}}、{{attachment_names}}、{{page_url}}、{{created_at}}、{{inquiry_id}}、{{subject}}</div>
                        <div class="flex gap-3 flex-wrap">
                            <div class="flex gap-2">
                                <select name="template" form="ss-email-preview-form" aria-label="预览的邮件模板" class="rounded-lg h-10 px-3 border border-slate-300 text-[13px]"><option value="inquiry_body">子邮箱 · 询盘邮件</option><option value="assignment_body">主邮箱 · 分配通知</option><option value="no_mailbox_body">无子邮箱正文</option><option value="digest_body">周期报表正文</option></select>
                                <button type="submit" form="ss-email-preview-form" class="ss-button">预览</button>
                            </div>
                            <div class="flex gap-2">
                                <select name="template" form="ss-email-test-form" aria-label="测试发送的邮件模板" class="rounded-lg h-10 px-3 border border-slate-300 text-[13px]"><option value="inquiry_body">子邮箱 · 询盘邮件</option><option value="assignment_body">主邮箱 · 分配通知</option><option value="no_mailbox_body">无子邮箱正文</option><option value="digest_body">周期报表正文</option></select>
                                <button type="submit" form="ss-email-test-form" class="ss-button">发送测试邮件</button>
                            </div>
                        </div>
                    </div>
                </div>

                <?php Vela_Inquiry_Report_Settings::render(); ?>

                <!-- 提交、去重与保留 -->
                <div id="ss-setting-rules" data-setting="提交与保留" class="ss-settings-panel <?php echo $card; ?>">
                    <div class="<?php echo $cardhd; ?>"><h2 class="text-[18px] font-bold text-slate-800 m-0">提交、去重与保留</h2></div>
                    <div class="ss-card-body p-6 grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div class="md:col-span-2">
                            <?php Vela_Admin_UI::toggle('auto_forms', '自动配置前端询盘表单', !empty($s['auto_forms'])); ?>
                            <p class="ss-field-help">已保存状态：<?php echo esc_html(Vela_Inquiry_Form_Renderer::status_label()); ?></p>
                            <p class="ss-field-help">在页面或站点模板使用 <code>{{inquiry_url}}</code> 和 <code>{{inquiry_fields}}</code>。也可将隐藏字段 secret、page_url 的值分别写为 <code>{{inquiry_secret}}</code>、<code>{{current_url}}</code>。每张表单请用不同的 ID。</p>
                            <p class="ss-field-help">旧版 data-yv-inquiry 表单需使用本站 POST 和隐藏动作 vela_inquiry。已填写的 secret 和 page_url 为固定值，迁移或轮换配置前请检查，留空即可跟随本站。请保留页面上的邮箱和 WhatsApp 链接。</p>
                            <details><summary>复制询盘表单示例</summary>
                                <textarea readonly aria-label="询盘表单示例" class="w-full font-mono" rows="12" onfocus="this.select()"><?php echo esc_textarea(Vela_Inquiry_Form_Renderer::example()); ?></textarea>
                            </details>
                        </div>
                        <div><label class="<?php echo $lbl; ?>">提交 secret（公开字段）</label><input name="secret" class="<?php echo $input; ?>" value="<?php echo esc_attr($s['secret']); ?>"><p class="ss-field-help">随表单公开，不能填写邮件密码或 API 密钥。留空会暂停提交。</p></div>
                        <div><label class="<?php echo $lbl; ?>">频率限制（次 / 秒）</label><div class="grid grid-cols-2 gap-3"><input type="number" name="rate_limit" aria-label="频率限制：每秒请求次数" value="<?php echo esc_attr($s['rate_limit']); ?>" class="w-full rounded-lg h-10 px-3 border border-slate-300 text-[13px]"><input type="number" name="rate_window" aria-label="频率限制：统计窗口（秒）" value="<?php echo esc_attr($s['rate_window']); ?>" class="w-full rounded-lg h-10 px-3 border border-slate-300 text-[13px]"></div></div>
                        <div class="md:col-span-2"><label class="<?php echo $lbl; ?>">IP 白名单</label><textarea name="ip_whitelist" rows="2" class="w-full rounded-lg px-3.5 py-2.5 border border-slate-300 text-[13px] font-mono"><?php echo esc_textarea($s['ip_whitelist']); ?></textarea><p class="text-[12px] text-slate-500 mt-1.5 mb-0">每行或英文逗号一个 IP；留空表示不限制。</p></div>
                        <div><label class="<?php echo $lbl; ?>">邮箱去重窗口（分钟）</label><input type="number" name="dedupe_window" value="<?php echo esc_attr($s['dedupe_window']); ?>" class="w-full rounded-lg h-10 px-3 border border-slate-300 text-[13px]"></div>
                        <div><label class="<?php echo $lbl; ?>">询盘及关联记录保留天数（0 = 永久）</label><input type="number" name="retention_days" value="<?php echo esc_attr($s['retention_days']); ?>" class="w-full rounded-lg h-10 px-3 border border-slate-300 text-[13px]"></div>
                        <div><label class="<?php echo $lbl; ?>">失败重试次数 / 间隔秒</label><div class="grid grid-cols-2 gap-3"><input type="number" name="retry_limit" aria-label="失败重试次数" value="<?php echo esc_attr($s['retry_limit']); ?>" class="w-full rounded-lg h-10 px-3 border border-slate-300 text-[13px]"><input type="number" name="retry_interval" aria-label="失败重试间隔（秒）" value="<?php echo esc_attr($s['retry_interval']); ?>" class="w-full rounded-lg h-10 px-3 border border-slate-300 text-[13px]"></div></div>
                        <div><label class="<?php echo $lbl; ?>">每日发送上限（0 = 不限）</label><input type="number" name="daily_send_limit" value="<?php echo esc_attr($s['daily_send_limit']); ?>" class="w-full rounded-lg h-10 px-3 border border-slate-300 text-[13px]"></div>
                        <p class="ss-field-help md:col-span-2">保留天数会影响询盘、附件、分析结果、分配记录和日志；超过天数后由定时任务清理，请谨慎设置。</p>
                        <div><label class="<?php echo $lbl; ?>">附件（MB / 个数）</label><div class="grid grid-cols-2 gap-3"><input type="number" name="upload_max_mb" aria-label="单个附件大小上限（MB）" value="<?php echo esc_attr($s['upload_max_mb']); ?>" class="w-full rounded-lg h-10 px-3 border border-slate-300 text-[13px]"><input type="number" name="upload_max_files" aria-label="单条询盘附件数量上限" value="<?php echo esc_attr($s['upload_max_files']); ?>" class="w-full rounded-lg h-10 px-3 border border-slate-300 text-[13px]"></div></div>
                        <div class="md:col-span-2"><label class="<?php echo $lbl; ?>">允许附件类型</label><textarea name="allowed_types" rows="2" class="w-full rounded-lg px-3.5 py-2.5 border border-slate-300 text-[13px] font-mono"><?php echo esc_textarea($s['allowed_types']); ?></textarea></div>
                        <label class="flex items-center gap-2.5 text-[14px] text-slate-700"><input type="checkbox" role="switch" name="auto_reassign" value="1" <?php checked($s['auto_reassign'], true); ?>> 发送失败后自动改派下一个子邮箱</label>
                        <label class="flex items-center gap-2.5 text-[14px] text-slate-700"><input type="checkbox" role="switch" name="verify_source" value="1" <?php checked($s['verify_source'], true); ?>> 校验 AI 引用来源 URL 是否可达</label>
                        <label class="flex items-center gap-2.5 text-[14px] text-slate-700 md:col-span-2"><input type="checkbox" role="switch" name="uninstall_delete_data" value="1" <?php checked(get_option('vela_uninstall_delete_data', 'no'), 'yes'); ?>> 卸载插件时删除询盘数据表与设置</label>
                    </div>
                </div>

            </form>

            <form id="vela-report-action-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="vela_report_action">
                <?php wp_nonce_field('vela_report_action'); ?>
            </form>
            <form id="ss-email-preview-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" target="_blank">
                <input type="hidden" name="action" value="vela_preview_email_template">
                <?php wp_nonce_field('vela_preview_email_template'); ?>
            </form>
            <form id="ss-email-test-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="vela_test_email_template">
                <?php wp_nonce_field('vela_test_email_template'); ?>
            </form>

            <div id="ss-setting-tests" data-setting="发送测试" class="ss-settings-panel ss-card bg-white border border-slate-200 rounded-2xl overflow-hidden mt-5">
                <div class="ss-card-header px-6 py-4 border-b border-slate-100 bg-slate-50/70"><h2 class="text-[18px] font-bold text-slate-800 m-0">发送测试</h2><p class="ss-panel-description">使用已保存的邮件配置，发送至下方指定的测试邮箱。</p></div>
                <div class="ss-card-body p-6 flex flex-wrap gap-3">
                    <form data-mail-test-form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                        <input type="hidden" name="action" value="vela_test_smtp">
                        <?php wp_nonce_field('vela_test_smtp'); ?>
                        <label for="ss-mail-test-to" class="<?php echo $lbl; ?>">测试收件邮箱</label><input id="ss-mail-test-to" type="email" name="test_to" required class="<?php echo $input; ?>" value="<?php echo esc_attr(Vela_Inquiry_Mailer::primary_email()); ?>"><p class="ss-field-help">只使用已保存的邮件连接。发送后请核对收件箱和垃圾邮件；通过测试不代表域名验证和收信策略全部完成。</p>
                        <button class="ss-button">发送测试邮件</button>
                    </form>
                    <p class="ss-field-help">报表预览与发送已移至「周期报表」，可分别设置日报、周报和月报。</p>
                </div>
            </div>
                </div>
            </div>
            <?php $this->settings_script($ai, $selected_mail_provider, $mail_public_profiles); ?>
        </div>
        <?php
    }

    private function settings_script(array $ai, $selected_mail_provider = 'default', array $mail_profiles = []) {
        $stored = $this->inquiry_settings();
        $config = ['url'=>admin_url('admin-ajax.php'), 'nonce'=>wp_create_nonce('vela_models'), 'provider'=>$ai['provider'], 'base_url'=>$ai['base_url'], 'mailSelected'=>Vela_Inquiry_Mail_Settings::selected($stored), 'mailProfiles'=>$mail_profiles, 'mailProviders'=>Vela_Inquiry_Mail_Settings::providers(), 'mailQuick'=>Vela_Inquiry_Mail_OAuth::quick_availability($stored), 'connectUrl'=>admin_url('admin-post.php'), 'connectNonce'=>wp_create_nonce('vela_mail_connect')];
        ?>
        <script>
        (() => {
            const config = <?php echo wp_json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
            const form = document.getElementById('ss-inquiry-settings-form');
            const layout = document.getElementById('ss-settings-layout');
            const navigation = layout.querySelector('.ss-settings-nav');
            const tabs = Array.from(navigation.querySelectorAll('[data-setting-target]'));
            const panels = Array.from(layout.querySelectorAll('.ss-settings-panel'));
            const save = layout.querySelector('.ss-settings-save');
            const storageKey = 'vela-inquiry-setting';
            function activateSetting(key, focus = false) {
                if (!tabs.some(tab => tab.dataset.settingTarget === key)) key = 'mail';
                tabs.forEach(tab => {
                    const active = tab.dataset.settingTarget === key;
                    tab.setAttribute('aria-selected', String(active));
                    tab.tabIndex = active ? 0 : -1;
                    if (active && focus) tab.focus();
                });
                panels.forEach(panel => { panel.hidden = panel.id !== 'ss-setting-' + key; });
                save.hidden = key === 'tests';
                try { sessionStorage.setItem(storageKey, key); } catch (_) {}
                history.replaceState(null, '', '#ss-setting-' + key);
            }
            panels.forEach(panel => {
                panel.setAttribute('role', 'tabpanel');
                panel.setAttribute('aria-labelledby', panel.id.replace('ss-setting-', 'ss-setting-tab-'));
                panel.tabIndex = 0;
            });
            tabs.forEach((tab, index) => {
                tab.addEventListener('click', () => activateSetting(tab.dataset.settingTarget));
                tab.addEventListener('keydown', event => {
                    if (event.altKey || event.ctrlKey || event.metaKey) return;
                    let next;
                    if (event.key === 'ArrowDown' || event.key === 'ArrowRight') next = (index + 1) % tabs.length;
                    if (event.key === 'ArrowUp' || event.key === 'ArrowLeft') next = (index + tabs.length - 1) % tabs.length;
                    if (event.key === 'Home') next = 0;
                    if (event.key === 'End') next = tabs.length - 1;
                    if (next !== undefined) { event.preventDefault(); activateSetting(tabs[next].dataset.settingTarget, true); }
                });
            });
            const mailProviderInput = form.elements.mail_provider_choice;
            const mailTransportInput = document.getElementById('ss-mail-transport');
            const apiProviderInput = document.getElementById('ss-api-provider');
            const apiFields = document.getElementById('ss-mail-api-fields');
            const smtpFields = document.getElementById('ss-mail-smtp-fields');
            const providerDescription = document.getElementById('ss-mail-provider-description');
            const providerCards = Array.from(document.querySelectorAll('.ss-mail-provider-card'));
            const smtpPort = form.elements.smtp_port;
            const smtpSecure = form.elements.smtp_secure;
            const mailNames = ['mail_api_key','api_secret','api_endpoint','api_domain','api_region','api_channel','oauth_client_id','oauth_client_secret','oauth_tenant','smtp_host','smtp_port','smtp_secure','smtp_username','smtp_password','from_email'];
            const mailDefaults = {api_region:'us',oauth_tenant:'common',smtp_port:587,smtp_secure:'tls'};
            const mailRegions = {
                mailgun: {us:'美国',eu:'欧洲'},
                sparkpost: {us:'美国',eu:'欧洲'},
                // SES API regions: https://docs.aws.amazon.com/general/latest/gr/ses.html (2026-11-17).
                amazon_ses: {
                    'us-east-1':'美国东部（弗吉尼亚北部）','us-east-2':'美国东部（俄亥俄）',
                    'us-west-1':'美国西部（加利福尼亚北部）','us-west-2':'美国西部（俄勒冈）',
                    'af-south-1':'非洲（开普敦）',
                    'ap-south-1':'亚太（孟买）','ap-south-2':'亚太（海得拉巴）',
                    'ap-northeast-1':'亚太（东京）','ap-northeast-2':'亚太（首尔）','ap-northeast-3':'亚太（大阪）',
                    'ap-southeast-1':'亚太（新加坡）','ap-southeast-2':'亚太（悉尼）','ap-southeast-3':'亚太（雅加达）',
                    'ap-southeast-4':'亚太（墨尔本）','ap-southeast-5':'亚太（马来西亚）',
                    'ap-southeast-6':'亚太（新西兰）','ap-southeast-7':'亚太（泰国）','ap-east-2':'亚太（台北）',
                    'ca-central-1':'加拿大（中部）','ca-west-1':'加拿大西部（卡尔加里）',
                    'eu-central-1':'欧洲（法兰克福）','eu-central-2':'欧洲（苏黎世）',
                    'eu-west-1':'欧洲（爱尔兰）','eu-west-2':'欧洲（伦敦）','eu-west-3':'欧洲（巴黎）',
                    'eu-south-1':'欧洲（米兰）','eu-south-2':'欧洲（西班牙）','eu-north-1':'欧洲（斯德哥尔摩）',
                    'il-central-1':'以色列（特拉维夫）','mx-central-1':'墨西哥（中部）',
                    'me-south-1':'中东（巴林）','sa-east-1':'南美洲（圣保罗）',
                    'us-gov-east-1':'AWS GovCloud（美国东部）','us-gov-west-1':'AWS GovCloud（美国西部）'
                }
            };
            const drafts = {};
            let currentMailProvider = '';
            let mailDirty = false;
            const setPanel = (panel, visible) => { panel.hidden = !visible; panel.querySelectorAll('input,select,textarea').forEach(field => { field.disabled = !visible; }); };
            const snapshotMail = () => Object.fromEntries(mailNames.map(name => [name, form.elements[name].value]));
            const savedFields = value => {
                const profile = config.mailProfiles[value] || {};
                return Object.fromEntries(mailNames.map(name => [name, name === 'mail_api_key' || ['api_secret','oauth_client_secret','smtp_password'].includes(name) ? '' : (profile[name] ?? (name === 'api_region' && value === 'amazon_ses' ? 'us-east-1' : mailDefaults[name]) ?? '')]));
            };
            const pendingMail = () => {
                if (currentMailProvider !== config.mailSelected || mailDirty || form.elements.mail_clear_credentials.checked) return true;
                const baseline = savedFields(config.mailSelected);
                return mailNames.some(name => !form.elements[name].disabled && String(form.elements[name].value) !== String(baseline[name]));
            };
            const validateSmtp = () => {
                if (!mailProviderInput || (mailProviderInput.value && mailProviderInput.value !== 'other_smtp')) { smtpSecure.setCustomValidity(''); return; }
                const port = Number(smtpPort.value);
                smtpSecure.setCustomValidity(port === 465 && smtpSecure.value !== 'ssl' ? '465 端口请选择 SSL（连接时加密）。' : port === 587 && smtpSecure.value === 'ssl' ? '587 端口请选择 TLS / STARTTLS。' : '');
            };
            const updateMailProvider = value => {
                if (currentMailProvider && currentMailProvider !== value) drafts[currentMailProvider] = snapshotMail();
                let regionValue = form.elements.api_region.value;
                if (currentMailProvider !== value) {
                    const values = drafts[value] || savedFields(value);
                    regionValue = values.api_region;
                    mailNames.forEach(name => { if (name !== 'api_region') form.elements[name].value = values[name]; });
                    form.elements.mail_clear_credentials.checked = false;
                }
                currentMailProvider = value;
                const type = config.mailProviders[value].type;
                const isOauth = type === 'oauth';
                const isSmtp = value === 'default' || value === 'other_smtp';
                mailTransportInput.value = value === 'default' ? 'default' : (isSmtp ? 'smtp' : 'api');
                if (!isSmtp) apiProviderInput.value = value;
                setPanel(apiFields, !isSmtp);
                setPanel(smtpFields, value === 'other_smtp');
                const visibleFields = {setup:isOauth,key:!isOauth,secret:['amazon_ses','mailjet'].includes(value),domain:value==='mailgun',channel:value==='smtpcom',region:['amazon_ses','mailgun','sparkpost'].includes(value),client:isOauth,tenant:value==='microsoft365',oauth:isOauth,endpoint:!isOauth && value!=='amazon_ses'};
                apiFields.querySelectorAll('[data-mail-field]').forEach(panel => setPanel(panel, !isSmtp && visibleFields[panel.dataset.mailField]));
                const endpointPanel = apiFields.querySelector('[data-mail-field="endpoint"]');
                endpointPanel.open = value === 'generic';
                endpointPanel.querySelector('summary').textContent = value === 'generic' ? 'API 地址（必填）' : '高级：自定义 API 地址';
                form.elements.api_endpoint.required = value === 'generic';
                document.getElementById('ss-mail-guide-summary').textContent = config.mailProviders[value].label + ' 设置教程';
                document.getElementById('ss-mail-quick-help').textContent = config.mailQuick[value] ? '一键授权已就绪，点击即可登录并授权。' : '一键授权应用待管理员配置；当前可使用下方手动配置。';
                document.querySelectorAll('[data-mail-guide]').forEach(guide => { guide.hidden = guide.dataset.mailGuide !== value; });
                document.getElementById('ss-mail-key-label').textContent = value === 'amazon_ses' ? 'AWS Access Key ID' : value === 'postmark' ? 'Server API Token' : 'API Key';
                document.getElementById('ss-mail-secret-label').textContent = value === 'amazon_ses' ? 'AWS Secret Access Key' : 'Secret Key（Mailjet）';
                const regionHelp = document.getElementById('ss-mail-region-help');
                const regionOptions = Object.entries(mailRegions[value] || {});
                // Keep existing/custom regions and drafts when rebuilding a provider's options.
                if (regionValue && !regionOptions.some(([region]) => region === regionValue)) regionOptions.push([regionValue,'已保存区域']);
                const regionSelect = form.elements.api_region;
                regionSelect.replaceChildren(...[['','请选择区域 / 数据中心'],...regionOptions].map(([region,label]) => { const option=document.createElement('option'); option.value=region; option.textContent=region ? label + '（' + region + '）' : label; return option; }));
                regionSelect.value = regionValue || '';
                regionHelp.textContent = value === 'amazon_ses' ? '选择 SES 控制台中已验证发件域名的实际区域。' : '选择服务商账号和发件域名所在区域。';
                const profile = config.mailProfiles[value] || {};
                document.querySelectorAll('[data-mail-secret-status]').forEach(status => { status.textContent = profile[status.dataset.mailSecretStatus + '_saved'] ? '此服务商已保存凭据 · 留空保留，填写新值替换' : '此服务商尚未保存凭据'; });
                document.getElementById('ss-mail-oauth-status').textContent = profile.oauth_connected ? (profile.oauth_email ? '已连接：' + profile.oauth_email + ' · 授权自动续期' : '已连接旧版授权 · 请重新连接一次以自动识别发件邮箱') : '尚未连接账号 · 完成授权后再保存设置';
                document.getElementById('ss-mail-disconnect').hidden = !profile.oauth_connected;
                document.getElementById('ss-mail-connect').textContent = profile.oauth_connected ? '重新连接账号' : '连接账号';
                providerCards.forEach(card => { const active = card.dataset.mailProvider === value; card.classList.toggle('is-selected', active); });
                const active = providerCards.find(card => card.dataset.mailProvider === value);
                if (active) providerDescription.textContent = active.dataset.mailDescription || '';
                updateSender();
                validateSmtp();
            };
            const updateSender = () => {
                const profile = config.mailProfiles[currentMailProvider] || {};
                const oauth = config.mailProviders[currentMailProvider].type === 'oauth';
                const smtpEmail = currentMailProvider === 'other_smtp' && /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(form.elements.smtp_username.value) ? form.elements.smtp_username.value : '';
                const automatic = oauth || currentMailProvider === 'default' || !!smtpEmail;
                document.getElementById('ss-mail-sender-manual').hidden = automatic;
                form.elements.from_email.disabled = automatic;
                form.elements.from_email.required = !automatic;
                const note = document.getElementById('ss-mail-sender-auto');
                note.hidden = !automatic;
                note.textContent = oauth ? (profile.oauth_email ? '自动使用授权邮箱发信：' + profile.oauth_email : '连接成功后自动识别发件邮箱，无须填写。') : smtpEmail ? '自动使用 SMTP 登录邮箱发信：' + smtpEmail : '使用 WordPress 或现有邮件插件的发件身份。';
            };
            Array.from(mailProviderInput).forEach(radio => radio.addEventListener('change', () => updateMailProvider(radio.value)));
            form.elements.smtp_username.addEventListener('input', updateSender);
            updateMailProvider(<?php echo wp_json_encode($selected_mail_provider); ?>);
            const senderDraftKey = 'vela-mail-sender:' + location.pathname;
            if (new URLSearchParams(location.search).has('mail_oauth')) {
                try {
                    const draft = JSON.parse(sessionStorage.getItem(senderDraftKey) || 'null');
                    if (draft && draft.provider === currentMailProvider) ['from_email','from_name','primary_email'].forEach(name => { if (typeof draft[name] === 'string') { if (form.elements[name].value !== draft[name]) mailDirty = true; form.elements[name].value = draft[name]; } });
                    sessionStorage.removeItem(senderDraftKey);
                } catch (_) {}
            }
            const connectMail = mode => {
                const feedback = document.getElementById('ss-mail-action-feedback');
                if (form.elements.mail_clear_credentials.checked) { feedback.textContent = '请先取消“清除凭据”，再连接账号。'; return; }
                if (mode === 'quick' && !config.mailQuick[currentMailProvider]) { feedback.textContent = '管理员尚未配置此服务商的一键授权应用。请按《一键授权应用申请清单》配置，或填写下方 Client ID / Secret 后连接。'; return; }
                if (mode === 'manual') {
                    const id = form.elements.oauth_client_id.value.trim();
                    if (!id || (!form.elements.oauth_client_secret.value.trim() && !(config.mailProfiles[currentMailProvider] || {}).oauth_client_secret_saved)) { feedback.textContent = '请填写 Client ID 和 Client Secret，然后直接连接账号。'; return; }
                    if (currentMailProvider === 'gmail' && !/^[a-zA-Z0-9._-]+\.apps\.googleusercontent\.com$/.test(id)) { feedback.textContent = 'Gmail Client ID 应以 .apps.googleusercontent.com 结尾；请创建 Web 应用 OAuth Client，不能填写服务账号邮箱。'; form.elements.oauth_client_id.focus(); return; }
                }
                try { sessionStorage.setItem(senderDraftKey, JSON.stringify({provider:currentMailProvider,...Object.fromEntries(['from_email','from_name','primary_email'].map(name => [name,form.elements[name].value]))})); } catch (_) {}
                const request = document.createElement('form');
                request.method = 'post'; request.action = config.connectUrl;
                const values = {action:'vela_mail_connect',_wpnonce:config.connectNonce,mail_provider_choice:currentMailProvider,oauth_setup_mode:mode};
                if (mode === 'manual') ['oauth_client_id','oauth_client_secret','oauth_tenant'].forEach(name => { if (!form.elements[name].disabled) values[name] = form.elements[name].value; });
                Object.entries(values).forEach(([name,value]) => { const field = document.createElement('input'); field.type = 'hidden'; field.name = name; field.value = value; request.appendChild(field); });
                document.body.appendChild(request); request.submit();
            };
            document.getElementById('ss-mail-connect').addEventListener('click', () => connectMail('manual'));
            document.getElementById('ss-mail-quick-connect').addEventListener('click', () => connectMail('quick'));
            document.getElementById('ss-mail-disconnect').addEventListener('click', event => {
                if (!pendingMail()) return;
                event.preventDefault(); document.getElementById('ss-mail-action-feedback').textContent = '邮件配置有未保存的修改，请先保存设置，再断开账号。';
            });
            form.addEventListener('input', event => { if (['from_email','from_name','primary_email'].includes(event.target.name)) mailDirty = true; });
            document.querySelectorAll('[data-mail-test-form]').forEach(testForm => testForm.addEventListener('submit', event => {
                if (!pendingMail()) return;
                event.preventDefault(); activateSetting('mail'); document.getElementById('ss-save-hint').textContent = '请先保存邮件设置，再发送测试邮件。';
            }));
            // Validate in document order so hidden sections can reveal their first error.
            smtpPort.addEventListener('input', validateSmtp);
            smtpSecure.addEventListener('change', validateSmtp);
            validateSmtp();
            form.noValidate = true;
            form.addEventListener('submit', event => {
                validateSmtp();
                const invalid = Array.from(form.elements).find(field => field.willValidate && !field.validity.valid);
                if (!invalid) return;
                event.preventDefault();
                const panel = invalid.closest('.ss-settings-panel');
                if (panel) activateSetting(panel.id.replace('ss-setting-', ''));
                const details = invalid.closest('details');
                if (details) details.open = true;
                invalid.focus();
                invalid.reportValidity();
            });
            let remembered = '';
            try { remembered = sessionStorage.getItem(storageKey) || ''; } catch (_) {}
            const requested = location.hash.replace('#ss-setting-', '');
            activateSetting(tabs.some(tab => tab.dataset.settingTarget === requested) ? requested : remembered);
            navigation.hidden = false;
            layout.classList.add('is-ready');
            form.querySelectorAll('input,select,textarea').forEach((field,index) => {
                const label = field.parentElement.querySelector('label');
                if (label && !label.htmlFor && !label.contains(field)) {
                    if (!field.id) field.id = 'ss-field-' + index;
                    label.htmlFor = field.id;
                }
            });
            providerCards.forEach(card => card.removeAttribute('for'));
            const markChanged = event => { if (event.target.name) document.getElementById('ss-save-hint').textContent = '有未保存的修改（切换分区会保留）'; };
            form.addEventListener('input', markChanged);
            form.addEventListener('change', markChanged);
            const fetchButton = document.getElementById('ss-fetch-models');
            const feedback = document.getElementById('ss-model-feedback');
            const search = document.getElementById('ss-model-search');
            const list = document.getElementById('ss-model-list');
            const model = document.getElementById('ss-model-id');
            const results = document.getElementById('ss-model-results');
            let models = [];
            const normalize = value => value.trim().replace(/\/+$/, '').replace(/([^:])\/{2,}/g, '$1/');
            const connectionChanged = () => form.elements.provider.value !== config.provider || normalize(form.elements.base_url.value) !== normalize(config.base_url) || form.elements.api_key.value !== '';
            const render = () => {
                const query = search.value.toLowerCase().trim(); list.replaceChildren();
                const filtered = models.filter(item => (item.id + ' ' + item.name).toLowerCase().includes(query));
                filtered.forEach(item => { const option = document.createElement('option'); option.value = item.id; option.textContent = item.name === item.id ? item.id : item.name + ' · ' + item.id; option.selected = item.id === model.value; list.append(option); });
                if (!filtered.length) { const option = document.createElement('option'); option.textContent = '没有匹配的模型'; option.disabled = true; list.append(option); }
                // A fetched list must never silently replace the currently saved model.
                if (!filtered.some(item => item.id === model.value)) list.selectedIndex = -1;
            };
            search.addEventListener('input', render);
            list.addEventListener('change', () => {
                if (!list.value || connectionChanged()) return;
                model.value = list.value; model.dispatchEvent(new Event('input', {bubbles:true}));
                feedback.textContent = '已选择 ' + list.value + '，保存设置后生效。';
            });
            ['provider','base_url','api_key'].forEach(name => form.elements[name].addEventListener('input', () => {
                if (connectionChanged()) { models = []; results.hidden = true; feedback.textContent = '连接已修改，请先保存设置，再拉取模型。'; }
            }));
            fetchButton.addEventListener('click', async () => {
                if (connectionChanged()) { feedback.textContent = '请先保存协议、Base URL 和 API Key，再拉取模型。'; feedback.dataset.state = 'error'; return; }
                fetchButton.disabled = true; fetchButton.textContent = '正在拉取…';
                feedback.dataset.state = ''; feedback.textContent = '正在连接已保存的模型接口…';
                const controller = new AbortController(); const timer = setTimeout(() => controller.abort(), 45000);
                try {
                    const body = new URLSearchParams({action:'vela_models', nonce:config.nonce});
                    const response = await fetch(config.url, {method:'POST', credentials:'same-origin', body, signal:controller.signal});
                    const data = await response.json();
                    if (!data.success) throw new Error(data.data?.message || '拉取失败，请刷新页面后重试。');
                    if (connectionChanged()) throw new Error('连接已修改，请先保存设置后重新拉取。');
                    models = data.data.models; search.value = ''; render(); results.hidden = false;
                    feedback.textContent = '已获取 ' + models.length + ' 个模型' + (data.data.complete ? '，请选择所需模型。' : '（部分列表），仍可手动填写其他模型 ID。');
                    feedback.dataset.state = 'success';
                } catch (error) { feedback.textContent = error.name === 'AbortError' ? '请求超时，请稍后重试。' : (error instanceof SyntaxError ? '服务器响应异常，请刷新页面后重试。' : error.message); feedback.dataset.state = 'error'; }
                finally { clearTimeout(timer); fetchButton.disabled = false; fetchButton.textContent = '重新拉取模型'; }
            });
        })();
        </script>
        <?php
    }

    public function save_settings() {
        $this->guard('vela_save_settings');
        if (class_exists('Vela_Features') && isset($_POST['feature_controls']) && !Vela_Features::save_fields(wp_unslash($_POST['feature_controls']), false)) wp_die('功能开关参数无效，请重新载入设置。');
        $old = $this->inquiry_settings();
        $mail_configuration = Vela_Inquiry_Mail_Settings::enabled()
            ? Vela_Inquiry_Mail_Settings::save($old, $_POST)
            : array_intersect_key($old, array_flip(array_merge(Vela_Inquiry_Mail_Settings::fields(), ['mail_provider','mail_connections','mail_transport','api_provider'])));
        if (is_wp_error($mail_configuration)) wp_die(esc_html($mail_configuration->get_error_message()));
        $new = [
            'auto_forms'=>!empty($_POST['auto_forms']),
            'secret'=>isset($_POST['secret']) ? sanitize_text_field(wp_unslash($_POST['secret'])) : $old['secret'],
            'ip_whitelist'=>isset($_POST['ip_whitelist']) ? sanitize_textarea_field(wp_unslash($_POST['ip_whitelist'])) : '',
            'rate_limit'=>max(1, (int)($_POST['rate_limit'] ?? 5)),
            'rate_window'=>max(60, (int)($_POST['rate_window'] ?? 600)),
            'dedupe_window'=>max(0, (int)($_POST['dedupe_window'] ?? 15)),
            'retention_days'=>max(0, (int)($_POST['retention_days'] ?? 0)),
            'digest_time'=>$old['digest_time'],
            'report_schedules'=>Vela_Inquiry_Reports::clean_schedules(is_array($_POST['report_schedules'] ?? null) ? wp_unslash($_POST['report_schedules']) : []),
            'report_skip_empty'=>!empty($_POST['report_skip_empty']),
            'report_csv'=>!empty($_POST['report_csv']),
            'primary_email'=>sanitize_email(wp_unslash($_POST['primary_email'] ?? '')),
            'from_email'=>Vela_Inquiry_Mail_Settings::enabled() ? sanitize_email(wp_unslash($_POST['from_email'] ?? ($old['from_email'] ?? ''))) : ($old['from_email'] ?? ''),
            'from_name'=>Vela_Inquiry_Mail_Settings::enabled() ? sanitize_text_field(wp_unslash($_POST['from_name'] ?? '')) : ($old['from_name'] ?? ''),
            'retry_limit'=>max(1, (int)($_POST['retry_limit'] ?? 2)),
            'retry_interval'=>max(0, (int)($_POST['retry_interval'] ?? 0)),
            'daily_send_limit'=>max(0, (int)($_POST['daily_send_limit'] ?? 0)),
            'auto_reassign'=>!empty($_POST['auto_reassign']),
            'verify_source'=>!empty($_POST['verify_source']),
            'upload_max_mb'=>max(1, (int)($_POST['upload_max_mb'] ?? 10)),
            'upload_max_files'=>max(1, (int)($_POST['upload_max_files'] ?? 5)),
            'allowed_types'=>sanitize_textarea_field(wp_unslash($_POST['allowed_types'] ?? '')),
        ];
        $new = array_merge($new, $mail_configuration);
        update_option('vela_inquiry_settings', $new, false);

        $old_ai = $this->ai_settings();
        $ai = [
            'provider'=>($_POST['provider'] ?? 'openai') === 'claude' ? 'claude' : 'openai',
            'base_url'=>esc_url_raw(wp_unslash($_POST['base_url'] ?? '')) ?: 'https://api.openai.com/v1',
            'api_key'=>$old_ai['api_key'],
            'model'=>sanitize_text_field(wp_unslash($_POST['model'] ?? '')),
            'timeout'=>max(10, (int)($_POST['timeout'] ?? 60)),
            'retries'=>max(0, (int)($_POST['retries'] ?? 1)),
            'max_tokens'=>max(500, (int)($_POST['max_tokens'] ?? 3000)),
            'temperature'=>max(0, min(2, (float)($_POST['temperature'] ?? 0.1))),
            'search_results_per_query'=>max(1, (int)($_POST['search_results_per_query'] ?? 5)),
            'search_total_chars'=>max(1000, (int)($_POST['search_total_chars'] ?? 30000)),
            'search_timeout'=>max(5, (int)($_POST['search_timeout'] ?? 20)),
            'search_cache_days'=>max(0, (int)($_POST['search_cache_days'] ?? 7)),
            'input_cost_per_m'=>max(0, (float)($_POST['input_cost_per_m'] ?? 0)),
            'output_cost_per_m'=>max(0, (float)($_POST['output_cost_per_m'] ?? 0)),
            'search_cost_per_call'=>max(0, (float)($_POST['search_cost_per_call'] ?? 0)),
            'google_cx'=>'',
        ];
        if (!empty($_POST['api_key'])) $ai['api_key'] = Vela_Inquiry_Crypto::encrypt((string) wp_unslash($_POST['api_key']));
        update_option('vela_ai_settings', $ai, false);
        if (isset($_POST['ai_prompts']) && is_array($_POST['ai_prompts'])) {
            $prompts = [];
            foreach (['spam','background','summary'] as $prompt_key) {
                $prompts[$prompt_key] = sanitize_textarea_field(wp_unslash($_POST['ai_prompts'][$prompt_key] ?? ''));
            }
            update_option('vela_ai_prompts', $prompts, false);
        }

        $old_search = $this->search_settings();
        $input = isset($_POST['search']) && is_array($_POST['search']) ? wp_unslash($_POST['search']) : [];
        $search = [];
        foreach (['serper','tavily','brave','bing','google'] as $provider) {
            $item = isset($input[$provider]) && is_array($input[$provider]) ? $input[$provider] : [];
            $search[$provider] = [
                'enabled'=>!empty($item['enabled']),
                'api_key'=>$old_search[$provider]['api_key'] ?? '',
                'endpoint'=>esc_url_raw($item['endpoint'] ?? ($old_search[$provider]['endpoint'] ?? '')),
                'params'=>sanitize_textarea_field($item['params'] ?? ($old_search[$provider]['params'] ?? '')),
                'cx'=>sanitize_text_field($item['cx'] ?? ($old_search[$provider]['cx'] ?? '')),
            ];
            if (!empty($item['api_key'])) $search[$provider]['api_key'] = Vela_Inquiry_Crypto::encrypt((string) $item['api_key']);
        }
        update_option('vela_search_settings', $search, false);
        if (isset($_POST['email_templates']) && is_array($_POST['email_templates'])) {
            Vela_Email_Templates::save(wp_unslash($_POST['email_templates']));
        }
        update_option('vela_uninstall_delete_data', !empty($_POST['uninstall_delete_data']) ? 'yes' : 'no', false);
        if (class_exists('Vela_Features') && isset($_POST['feature_controls']) && !Vela_Features::save_fields(wp_unslash($_POST['feature_controls']))) wp_die('功能开关保存失败，请重新载入设置。');
        if (class_exists('Vela_Features')) Vela_Features::reconcile(); else Vela_Inquiry_Reports::schedule(true);
        wp_safe_redirect(admin_url('admin.php?page=vela-inquiry&tab=settings&updated=1'));
        exit;
    }

    private function template_key() {
        $key = isset($_POST['template']) ? sanitize_key($_POST['template']) : 'assignment_body';
        return in_array($key, ['inquiry_body','assignment_body','no_mailbox_body','digest_body'], true) ? $key : 'inquiry_body';
    }

    private function sample_template_vars() {
        return [
            'assigned_email' => 'sales1@example.com',
            'assigned_remark' => 'Sales 1 / 北美市场',
            'grade' => 'HIGH',
            'score' => 88,
            'conclusion_html' => Vela_Inquiry_Presentation::conclusion_html(['grade'=>'high','score'=>88,'background_result'=>wp_json_encode(['result'=>['analysis_version'=>2,'demand'=>['grade'=>'high','score'=>88,'reason'=>'规格、数量与交期明确，建议优先跟进。','next_steps'=>['确认图纸并提供样品和批量报价。']],'background'=>['verification_status'=>'partial','reason'=>'公司信息部分核实，跟进时确认采购主体。']]])]),
            'detail_url' => esc_url(Vela_Inquiry_Presentation::detail_url(['id'=>123])),
            'background_html' => '<ul><li>Company verified · <a href="https://example.com">https://example.com</a></li><li>Industry: aluminum fabrication</li></ul>',
            'summary_html' => $this->template_key() === 'digest_body' ? '<p>全部询盘：12 · 高意向：4 · 有效：5 · 垃圾：3</p>' : '<dl><dt><strong>客户要什么</strong></dt><dd>Aluminum CNC machined parts</dd></dl>',
            'form_html' => Vela_Inquiry_Presentation::form_html(['name'=>'Alex Chen','email'=>'buyer@example.com','company'=>'Example Manufacturing','country'=>'德国','subject'=>'RFQ for aluminum parts','message'=>"需要 200 套 6063 铝合金外壳，CNC 加工并阳极氧化。\n请提供 5 套样品和批量报价，交期四周。",'attachments'=>'[]']),
            'attachment_names' => 'spec.pdf',
            'page_url' => 'https://example.com/contact/',
            'created_at' => current_time('mysql'),
            'inquiry_id' => 123,
            'subject' => 'RFQ for aluminum parts',
            'report_type' => '周报',
            'period_start' => '2026-11-09',
            'period_end' => '2026-11-15',
            'total_count' => 12,
            'date' => '2026-11-09 ～ 2026-11-15',
            'count' => 3,
            'table_html' => '<table border="1"><tr><th>Time</th><th>Email</th></tr><tr><td>09:00</td><td>spam@example.com</td></tr></table>',
        ];
    }

    public function preview_email_template() {
        $this->guard('vela_preview_email_template');
        $body = Vela_Email_Templates::render(Vela_Email_Templates::get($this->template_key()), $this->sample_template_vars());
        nocache_headers();
        header('Content-Type: text/html; charset=UTF-8');
        echo $body;
        exit;
    }

    public function test_email_template() {
        $this->guard('vela_test_email_template');
        $s = $this->inquiry_settings();
        $body = Vela_Email_Templates::render(Vela_Email_Templates::get($this->template_key()), $this->sample_template_vars());
        $sent = Vela_Inquiry_Mailer::send_test_mail('【Vela】邮件模板测试', $body);
        wp_safe_redirect(add_query_arg(['template_test'=>$sent ? 'ok' : 'fail'], wp_get_referer() ?: admin_url('admin.php?page=vela-inquiry&tab=settings')));
        exit;
    }

    public function test_smtp() {
        $this->guard('vela_test_smtp');
        $recipient = (string) wp_unslash($_POST['test_to'] ?? Vela_Inquiry_Mailer::primary_email());
        $sent = Vela_Inquiry_Mailer::send_test_mail('【Vela】邮件通道测试', '<p>这是一封 Vela 测试邮件。收到邮件后，请核对发件地址及内容是否正确。</p>', $recipient);
        wp_safe_redirect(add_query_arg(['test_smtp'=>$sent ? 'ok' : 'fail'], wp_get_referer() ?: admin_url('admin.php?page=vela-inquiry&tab=settings')));
        exit;
    }

    public function test_digest() {
        $this->guard('vela_test_digest');
        $this->output_report_preview('daily');
    }

    private function output_report_preview($type) {
        $report = Vela_Inquiry_Reports::preview($type);
        if (is_wp_error($report)) wp_die(esc_html($report->get_error_message()));
        nocache_headers();
        header('Content-Type: text/html; charset=UTF-8');
        // Trusted manager-authored HTML template, matching email-template previews.
        echo '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Vela 报表预览</title></head><body style="padding:24px;font:14px/1.7 sans-serif;overflow-wrap:anywhere"><p>预览 · ' . esc_html(Vela_Inquiry_Reports::types()[$type]) . ' · ' . esc_html($report['period']['label']) . ' · 未发送邮件</p><h1 style="font-size:20px">' . esc_html($report['subject']) . '</h1>' . $report['body'] . '</body></html>';
        exit;
    }

    public function report_action() {
        $this->guard('vela_report_action');
        $type = is_string($_POST['report_type'] ?? null) ? sanitize_key($_POST['report_type']) : '';
        if (!isset(Vela_Inquiry_Reports::types()[$type])) wp_die('无效的报表类型。');
        $action = is_string($_POST['report_action'] ?? null) ? sanitize_key($_POST['report_action']) : '';
        if ($action === 'preview') $this->output_report_preview($type);
        if ($action !== 'send') wp_die('无效的报表操作。');
        $result = Vela_Inquiry_Reports::send($type);
        set_transient('vela_report_result_' . get_current_user_id(), ['error'=>is_wp_error($result) || ($result['status'] ?? '') === 'failed', 'message'=>is_wp_error($result) ? $result->get_error_message() : $result['message']], 120);
        wp_safe_redirect(admin_url('admin.php?page=vela-inquiry&tab=settings&report_result=1#ss-setting-reports'));
        exit;
    }

    public function render_logs() {
        global $wpdb;
        if (!Vela_Capabilities::can_manage()) wp_die('权限不足');
        $rows = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}vela_logs ORDER BY id DESC LIMIT 200", ARRAY_A);
        ?>
        <div>
            <div class="ss-card bg-white border border-slate-200 rounded-2xl overflow-hidden shadow-sm">
                <div class="ss-card-header px-6 py-4 border-b border-slate-100 bg-slate-50/70 flex items-center justify-between flex-wrap gap-2">
                    <h2 class="text-[18px] font-bold text-slate-800 m-0">执行日志（最近 200 条）</h2>
                    <span class="text-[12px] text-slate-500">包含询盘分析与 SEO 辅助日志</span>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-[13px]" style="border-collapse:collapse">
                        <thead>
                            <tr class="bg-slate-50 text-left text-[12px] uppercase tracking-wider text-slate-500">
                                <th class="px-5 py-3">ID</th>
                                <th class="px-5 py-3">时间</th>
                                <th class="px-5 py-3">类型</th>
                                <th class="px-5 py-3">关联</th>
                                <th class="px-5 py-3">消息</th>
                                <th class="px-5 py-3">上下文</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ((array) $rows as $row) : ?>
                            <tr class="border-t border-slate-100 hover:bg-slate-50/70 transition-colors">
                                <td class="px-5 py-3 text-slate-500"><?php echo (int) $row['id']; ?></td>
                                <td class="px-5 py-3 text-slate-500 whitespace-nowrap"><?php echo esc_html($row['created_at']); ?></td>
                                <td class="px-5 py-3">
                                    <span class="ss-badge inline-flex px-2 py-0.5 rounded-md border text-[12px] font-semibold bg-slate-50 text-slate-600 border-slate-200"><?php echo esc_html($row['type']); ?></span>
                                </td>
                                <td class="px-5 py-3">
                                    <?php if ((int) $row['ref_id'] > 0) : ?>
                                        <a href="<?php echo esc_url($this->hub_url('inquiries', ['view' => (int) $row['ref_id']])); ?>" class="text-blue-600 hover:text-blue-800 no-underline">#<?php echo (int) $row['ref_id']; ?></a>
                                    <?php else : ?>
                                        <span class="text-slate-300">—</span>
                                    <?php endif; ?>
                                </td>
                                <td class="px-5 py-3 text-slate-700"><?php echo esc_html($row['message']); ?></td>
                                <td class="px-5 py-3"><code class="text-[12px] bg-slate-100 px-1.5 py-0.5 rounded max-w-[280px] truncate inline-block align-middle" title="<?php echo esc_attr($row['context']); ?>"><?php echo esc_html($row['context']); ?></code></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$rows) : ?>
                            <tr><td colspan="6" class="px-5 py-14 text-center text-slate-500">暂无日志</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <?php
    }
}
