<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/trait-admin-inquiry-view.php';
require_once __DIR__ . '/trait-admin-workflow-view.php';
require_once __DIR__ . '/trait-admin-operations-view.php';
require_once __DIR__ . '/trait-admin-settings-script.php';
require_once __DIR__ . '/trait-admin-settings-panels.php';

final class Vela_Inquiry_Admin {
    use Vela_Inquiry_Admin_Inquiry_View;
    use Vela_Inquiry_Admin_Workflow_View;
    use Vela_Inquiry_Admin_Operations_View;
    use Vela_Inquiry_Admin_Settings_Script;
    use Vela_Inquiry_Admin_Settings_Panels;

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
        if (!$row) return;
        // Preserve attachments when deletion fails or a concurrent migration changed the row.
        $deleted = $wpdb->delete($wpdb->prefix . 'vela_inquiries', ['id'=>$id, 'attachments'=>$row['attachments']], ['%d','%s']);
        if (!$deleted) return;
        $files = json_decode((string) $row['attachments'], true);
        foreach ((array) $files as $file) {
            if (is_array($file)) Vela_Inquiry_Attachments::delete($file);
        }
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
        $inserted = $wpdb->insert($wpdb->prefix . 'vela_inquiries', [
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
        $inserted = $wpdb->insert($wpdb->prefix . 'vela_inquiries', [
            'created_at'=>$now, 'updated_at'=>$now, 'source'=>'manual', 'status'=>'pending',
            'name'=>$data['name'], 'email'=>$data['email'], 'phone'=>$data['phone'], 'company'=>$data['company'],
            'country'=>$data['country'], 'website'=>$data['website'], 'subject'=>$data['subject'], 'message'=>$data['message'],
            'raw'=>wp_json_encode($data, JSON_UNESCAPED_UNICODE), 'attachments'=>wp_json_encode($attachments, JSON_UNESCAPED_UNICODE),
            'page_url'=>'manual', 'ip'=>'', 'user_agent'=>'', 'content_hash'=>hash('sha256', wp_json_encode($data, JSON_UNESCAPED_UNICODE)),
        ]);
        if (!$inserted) {
            foreach ($attachments as $file) if (is_array($file)) Vela_Inquiry_Attachments::delete($file);
            wp_die('询盘保存失败。');
        }
        $id = (int)$wpdb->insert_id;
        if (!class_exists('Vela_Features') || Vela_Features::on('auto_analyze', true)) Vela_Queue::schedule('vela_manual_analyze', [$id]);
        Vela_Inquiry_Submission::log($id, 'manual', '后台手动录入询盘', []);
        wp_safe_redirect(admin_url('admin.php?page=vela-inquiry&tab=inquiries&view=' . $id));
        exit;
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

                <?php $this->render_mail_settings_panel($s, $selected_mail_provider, $mail_provider_meta, $input, $lbl, $card, $cardhd); ?>

                <?php $this->render_model_settings_panel($ai, $input, $lbl, $card, $cardhd); ?>

                <?php $this->render_analysis_settings_panels($search, $input, $area, $lbl, $card, $cardhd); ?>

                <?php $this->render_submission_settings_panel($s, $input, $lbl, $card, $cardhd); ?>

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

    public function save_settings() {
        $this->guard('vela_save_settings');
        if (class_exists('Vela_Features') && isset($_POST['feature_controls']) && !Vela_Features::save_fields(wp_unslash($_POST['feature_controls']), false)) wp_die('功能开关参数无效，请重新载入设置。');
        $old = $this->inquiry_settings();
        $new_ai_key = null;
        if (!empty($_POST['api_key'])) {
            $new_ai_key = Vela_Inquiry_Crypto::encrypt((string) wp_unslash($_POST['api_key']));
            if (is_wp_error($new_ai_key) || !is_string($new_ai_key) || strpos($new_ai_key, 'v1:') !== 0) wp_die('模型凭据加密失败，原设置保留。');
        }
        $old_ai = $this->ai_settings();
        if ($new_ai_key === null && Vela_Inquiry_Crypto::is_legacy_plaintext($old_ai['api_key'] ?? '')) {
            $legacy = Vela_Inquiry_Crypto::decrypt($old_ai['api_key']);
            $new_ai_key = Vela_Inquiry_Crypto::encrypt($legacy);
            if (is_wp_error($new_ai_key) || !is_string($new_ai_key) || strpos($new_ai_key, 'v1:') !== 0) wp_die('旧版模型凭据迁移失败，原设置保留。');
        }
        $input = isset($_POST['search']) && is_array($_POST['search']) ? wp_unslash($_POST['search']) : [];
        $new_search_keys = [];
        foreach (['serper','tavily','brave','bing','google'] as $provider) {
            $item = isset($input[$provider]) && is_array($input[$provider]) ? $input[$provider] : [];
            $old_key = $this->search_settings()[$provider]['api_key'] ?? '';
            $legacy_key = empty($item['api_key']) && Vela_Inquiry_Crypto::is_legacy_plaintext($old_key);
            if (empty($item['api_key']) && !$legacy_key) continue;
            $value = $legacy_key ? Vela_Inquiry_Crypto::decrypt($old_key) : (string) $item['api_key'];
            $encrypted = Vela_Inquiry_Crypto::encrypt($value);
            if (is_wp_error($encrypted) || !is_string($encrypted) || strpos($encrypted, 'v1:') !== 0) wp_die('搜索凭据加密失败；所有原设置均保留。');
            $new_search_keys[$provider] = $encrypted;
        }
        $mail_configuration = Vela_Inquiry_Mail_Settings::enabled()
            ? Vela_Inquiry_Mail_Settings::save($old, $_POST)
            : array_intersect_key($old, array_flip(array_merge(Vela_Inquiry_Mail_Settings::fields(), ['mail_provider','mail_connections','mail_transport','api_provider'])));
        if (is_wp_error($mail_configuration)) wp_die(esc_html($mail_configuration->get_error_message()));
        $prescreen_secret = Vela_Inquiry_Antispam::save_secret($old['prescreen_secret'] ?? '',
            isset($_POST['prescreen_secret']) ? wp_unslash($_POST['prescreen_secret']) : '', !empty($_POST['prescreen_clear_secret']));
        if (is_wp_error($prescreen_secret)) wp_die(esc_html($prescreen_secret->get_error_message()));
        $new = [
            'auto_forms'=>!empty($_POST['auto_forms']),
            'secret'=>isset($_POST['secret']) ? sanitize_text_field(wp_unslash($_POST['secret'])) : $old['secret'],
            'ip_whitelist'=>isset($_POST['ip_whitelist']) ? sanitize_textarea_field(wp_unslash($_POST['ip_whitelist'])) : '',
            'rate_limit'=>max(1, (int)($_POST['rate_limit'] ?? 5)),
            'rate_window'=>max(60, (int)($_POST['rate_window'] ?? 600)),
            'dedupe_window'=>max(0, (int)($_POST['dedupe_window'] ?? 15)),
            'prescreen_enabled'=>isset($_POST['prescreen_present']) ? !empty($_POST['prescreen_enabled']) : ($old['prescreen_enabled'] ?? true),
            'prescreen_min_seconds'=>max(0, min(30, (int)($_POST['prescreen_min_seconds'] ?? ($old['prescreen_min_seconds'] ?? 3)))),
            'prescreen_review_score'=>max(1, min(3, (int)($_POST['prescreen_review_score'] ?? ($old['prescreen_review_score'] ?? 2)))),
            'prescreen_provider'=>in_array($_POST['prescreen_provider'] ?? '', ['','turnstile','hcaptcha','recaptcha'], true) ? sanitize_key($_POST['prescreen_provider'] ?? '') : '',
            'prescreen_site_key'=>sanitize_text_field(wp_unslash($_POST['prescreen_site_key'] ?? ($old['prescreen_site_key'] ?? ''))),
            'prescreen_secret'=>$prescreen_secret,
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
        if ($new_ai_key !== null) $ai['api_key'] = $new_ai_key;
        $old_search = $this->search_settings();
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
            if (isset($new_search_keys[$provider])) $search[$provider]['api_key'] = $new_search_keys[$provider];
        }
        update_option('vela_inquiry_settings', $new, false);
        update_option('vela_ai_settings', $ai, false);
        update_option('vela_search_settings', $search, false);
        if (isset($_POST['ai_prompts']) && is_array($_POST['ai_prompts'])) {
            $prompts = [];
            foreach (['spam','background','summary'] as $prompt_key) {
                $prompts[$prompt_key] = sanitize_textarea_field(wp_unslash($_POST['ai_prompts'][$prompt_key] ?? ''));
            }
            update_option('vela_ai_prompts', $prompts, false);
        }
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

    private function render_mail_settings_panel($s, $selected_mail_provider, $mail_provider_meta, $input, $lbl, $card, $cardhd) {
        ?>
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

        <?php
    }


    private function render_model_settings_panel($ai, $input, $lbl, $card, $cardhd) {
        ?>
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

        <?php
    }


    private function render_submission_settings_panel($s, $input, $lbl, $card, $cardhd) {
        ?>
                <!-- 提交、去重与保留 -->
                <div id="ss-setting-rules" data-setting="提交与保留" class="ss-settings-panel <?php echo $card; ?>">
                    <div class="<?php echo $cardhd; ?>"><h2 class="text-[18px] font-bold text-slate-800 m-0">提交、去重与保留</h2></div>
                    <div class="ss-card-body p-6 grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div class="md:col-span-2">
                            <?php Vela_Admin_UI::toggle('auto_forms', '自动配置前端询盘表单', !empty($s['auto_forms'])); ?>
                            <input type="hidden" name="prescreen_present" value="1">
                            <?php Vela_Admin_UI::toggle('prescreen_enabled', '内置反垃圾初筛（不使用 AI）', !empty($s['prescreen_enabled'])); ?>
                            <p class="ss-field-help">自动为识别的 Vela 表单添加隐藏检测字段与时效凭证；所有 Vela 提交入口统一检查。疑似项保留为待复核，暂停自动 AI、分配和询盘通知，可人工分析或分配。不是可靠的人机认证，无法阻止所有自动化工具。</p>
                            <label>过快提交阈值（秒，0–30）<input type="number" min="0" max="30" name="prescreen_min_seconds" value="<?php echo esc_attr($s['prescreen_min_seconds']); ?>"></label>
                            <label>待复核信号数（1–3，推荐 2）<input type="number" min="1" max="3" name="prescreen_review_score" value="<?php echo esc_attr($s['prescreen_review_score']); ?>"></label>
                            <p class="ss-field-help">隐藏字段异常直接待复核；过快提交、无效或缺失凭证、多个外链、常见推广语按信号数判断。旧表单和 API 缺少凭证只记一个信号。后台手动录入不参与初筛；限流与精确去重独立生效。</p>
                            <label>人机验证服务
                                <select name="prescreen_provider">
                                    <option value="" <?php selected($s['prescreen_provider'], ''); ?>>仅使用内置规则筛查</option>
                                    <option value="turnstile" <?php selected($s['prescreen_provider'], 'turnstile'); ?>>Cloudflare Turnstile</option>
                                    <option value="hcaptcha" <?php selected($s['prescreen_provider'], 'hcaptcha'); ?>>hCaptcha</option>
                                    <option value="recaptcha" <?php selected($s['prescreen_provider'], 'recaptcha'); ?>>Google reCAPTCHA v2 Checkbox</option>
                                </select>
                            </label>
                            <label>Site Key（公开）<input name="prescreen_site_key" value="<?php echo esc_attr($s['prescreen_site_key']); ?>" autocomplete="off"></label>
                            <label>Secret Key（仅服务器保存）<input type="password" name="prescreen_secret" value="" autocomplete="new-password" placeholder="<?php echo esc_attr(!empty($s['prescreen_secret']) ? '已保存，留空保持不变' : '填写服务商 Secret Key'); ?>"></label>
                            <?php if (!empty($s['prescreen_secret'])): ?><label><input type="checkbox" name="prescreen_clear_secret" value="1"> 清除已保存 Secret Key</label><?php endif; ?>
                            <p class="ss-field-help">启用服务后，识别的 Vela 表单自动注入控件；服务器向所选服务验证令牌。验证失败或服务不可用时拒绝提交（失败关闭）。需配置对应服务的域名与密钥；服务端会将验证令牌发送给所选提供商。REST/API 客户端也必须提交该令牌。</p>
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
                        <div><label class="<?php echo $lbl; ?>">完全相同询盘去重窗口（分钟）</label><input type="number" name="dedupe_window" value="<?php echo esc_attr($s['dedupe_window']); ?>" class="w-full rounded-lg h-10 px-3 border border-slate-300 text-[13px]"><p class="ss-field-help">窗口内只拦截姓名、邮箱、联系方式、主题、正文及产品都相同的重复提交；同邮箱不同产品或需求允许进入处理。</p></div>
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

        <?php
    }

}
