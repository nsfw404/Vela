<?php
if (!defined('ABSPATH')) exit;

trait Vela_Inquiry_Admin_Inquiry_View {
    public static function cleanup_feedback_message($result) {
        if (!is_string($result)) return '';
        if ($result==='invalid') return '未执行清理：请选择有效的状态条件后重试。';
        if (!ctype_digit($result)) return '';
        $count=(int)$result;
        if ($count===0) return '按当前条件未匹配到需要清理的询盘。';
        return '按当前条件匹配 ' . number_format_i18n($count) . ' 条询盘，已提交逐条清理尝试；并发更新或单条删除失败时记录仍可能保留，请刷新列表核对。';
    }

    public static function inquiry_page_state($total, $page, $per_page=50) {
        $per_page=max(1,min(100,(int)$per_page));
        $total=max(0,(int)$total);
        $pages=max(1,(int)ceil($total/$per_page));
        $page=max(1,min($pages,(int)$page));
        return ['total'=>$total,'per_page'=>$per_page,'pages'=>$pages,'page'=>$page,'offset'=>($page-1)*$per_page];
    }

    public static function bulk_feedback_message($result, $action) {
        if (!is_string($result)) return '';
        if ($result === 'empty') return '未执行批量操作：请先选择询盘。';
        if ($result === 'invalid') return '未执行批量操作：请选择有效操作后重试。';
        if (!ctype_digit($result)) return '';
        $labels=['retry'=>'重新 AI 分析','assign'=>'标记有效并分配','reassign'=>'重新分配',
            'spam'=>'标记垃圾','review'=>'标记待复核','close'=>'关闭','delete'=>'永久删除'];
        $label=is_string($action) ? ($labels[$action] ?? '批量操作') : '批量操作';
        return '已提交“' . $label . '”批量操作请求，共 ' . min(200, (int)$result) . ' 条。请核对列表状态与操作日志；此提示不代表外部邮件或 AI 服务调用成功。';
    }

    public function render_inquiries() {
        global $wpdb;
        if (!Vela_Capabilities::can_view()) wp_die('权限不足');

        $filter = isset($_GET['filter']) ? sanitize_key($_GET['filter']) : 'all';
        $where = '';
        $args = [];
        if (in_array($filter, ['pending','analyzing','analyzed','assigned','spam','review','failed','assignment_failed','pending_assign','closed'], true)) {
            $where = 'WHERE status = %s';
            $args[] = $filter;
        }
        $count_sql="SELECT COUNT(*) FROM {$wpdb->prefix}vela_inquiries {$where}";
        $total_raw=$args ? $wpdb->get_var($wpdb->prepare($count_sql,$args)) : $wpdb->get_var($count_sql);
        $total_known=is_numeric($total_raw);
        $page_state=self::inquiry_page_state($total_known ? $total_raw : 0, isset($_GET['paged']) && is_scalar($_GET['paged']) ? absint($_GET['paged']) : 1, 50);
        $sql = "SELECT * FROM {$wpdb->prefix}vela_inquiries {$where} ORDER BY id DESC LIMIT %d OFFSET %d";
        $query_args=$args;
        $query_args[]=$page_state['per_page'];
        $query_args[]=$page_state['offset'];
        $rows = $wpdb->get_results($wpdb->prepare($sql, $query_args), ARRAY_A);
        $can_manage = Vela_Capabilities::can_manage();
        $filters = [
            'all' => '全部', 'pending' => '待分析', 'analyzing' => '分析中', 'analyzed' => '已分析', 'assigned' => '已分配',
            'spam' => '垃圾', 'review' => '待复核', 'failed' => '失败', 'assignment_failed' => '分配失败', 'pending_assign' => '待分配', 'closed'=>'已关闭',
        ];
        ?>
        <div class="space-y-5">
            <?php if (!$total_known) : ?><div class="ss-notice ss-notice--warning" role="status"><p>暂时无法读取询盘总数；当前只显示最近一页查询结果，分页位置未能校准。</p></div><?php endif; ?>
            <?php
            if (isset($_GET['bulk_result']) && is_string($_GET['bulk_result'])) {
                $message=self::bulk_feedback_message(sanitize_text_field(wp_unslash($_GET['bulk_result'])), isset($_GET['bulk_action']) && is_string($_GET['bulk_action']) ? sanitize_key(wp_unslash($_GET['bulk_action'])) : '');
                if ($message !== '') echo '<div class="ss-notice ss-notice--info" role="status"><p>' . esc_html($message) . '</p></div>';
            }
            if (isset($_GET['cleanup_result']) && is_string($_GET['cleanup_result'])) {
                $message=self::cleanup_feedback_message(sanitize_text_field(wp_unslash($_GET['cleanup_result'])));
                if ($message !== '') echo '<div class="ss-notice ss-notice--info" role="status"><p>' . esc_html($message) . '</p></div>';
            }
            ?>
            <nav class="vela-inquiry-filters" aria-label="按状态筛选询盘">
                <?php foreach ($filters as $key => $label) : ?>
                    <a href="<?php echo esc_url($this->hub_url('inquiries', ['filter' => $key])); ?>"
                       <?php if ($filter === $key) echo 'aria-current="page"'; ?>
                       class="ss-filter px-3.5 py-1.5 rounded-full text-[13px] font-medium no-underline transition
                              <?php echo $filter === $key ? 'bg-blue-600 text-white shadow-sm' : 'bg-white text-slate-600 border border-slate-200 hover:border-slate-400 hover:text-slate-900'; ?>">
                        <?php echo esc_html($label); ?>
                    </a>
                <?php endforeach; ?>
            </nav>
            <?php $this->render_inquiry_pagination($filter,$page_state); ?>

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
                    <span class="ml-auto text-xs text-slate-500">第 <?php echo (int)$page_state['page']; ?> / <?php echo (int)$page_state['pages']; ?> 页 · 本页 <?php echo count($rows); ?> 条 · 共 <?php echo (int)$page_state['total']; ?> 条</span>
                </div>
                <div class="overflow-x-auto">
                    <table class="vela-inquiry-table w-full text-[13px]" style="border-collapse:collapse">
                        <thead>
                            <tr class="bg-slate-50 text-left text-[12px] uppercase tracking-wider text-slate-500">
                                <th scope="col" class="px-4 py-3 w-10">
                                    <input type="checkbox" aria-label="全选询盘" onclick="document.querySelectorAll('input[name=\'inquiry_ids[]\']').forEach(function(item){item.checked=this.checked;}.bind(this))">
                                </th>
                                <th scope="col" class="px-4 py-3">客户</th>
                                <th scope="col" class="px-4 py-3">主题 / 产品 / 意向</th>
                                <th scope="col" class="px-4 py-3">状态</th>
                                <th scope="col" class="px-4 py-3">时间</th>
                                <th scope="col" class="px-4 py-3"><span class="screen-reader-text">操作</span></th>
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
                                    <?php $product_id = (int) ($row['product_id'] ?? 0); if ($product_id && get_post_status($product_id) === 'publish') : ?><div class="text-blue-700 text-xs mt-1"><?php echo esc_html(get_the_title($product_id)); ?></div><?php elseif ($product_id) : ?><div class="text-amber-700 text-xs mt-1">关联产品已删除或不再公开</div><?php endif; ?>
                                    <div class="flex items-center gap-2 flex-wrap text-xs mt-1"><?php echo $this->grade_badge($row['grade']); ?><span class="text-slate-500"><?php echo esc_html($this->verification_label($row)); ?></span></div>
                                </td>
                                <td class="vela-inq-status px-4 py-3">
                                    <?php echo $this->status_badge($row['status']); ?>
                                    <div class="text-xs text-slate-500 mt-1"><?php echo esc_html($row['assigned_email'] ?: '—'); ?></div>
                                </td>
                                <td class="vela-inq-time px-4 py-3 text-slate-500 whitespace-nowrap"><?php echo esc_html($row['created_at']); ?></td>
                                <td class="vela-inq-action px-4 py-3 text-right">
                                    <a href="<?php echo esc_url($this->hub_url('inquiries', array_merge(['view'=>(int)$row['id']], ['filter'=>$filter,'paged'=>$page_state['page']]))); ?>"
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
                    <input type="number" name="older_than_days" aria-label="清理早于多少天的询盘" value="0" min="0" max="365000" class="rounded-lg h-9 w-24 border-slate-300 px-3">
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
                                    <a href="<?php echo esc_url($this->hub_url('inquiries', array_merge(['view'=>(int)$row['id']], ['filter'=>$filter,'paged'=>$page_state['page']]))); ?>"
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
            <?php $this->render_inquiry_pagination($filter,$page_state); ?>
        </div>
        <?php
    }

    private function render_inquiry_pagination($filter, array $state) {
        if ($state['pages']<=1) return;
        $base=['filter'=>$filter];
        $previous=max(1,$state['page']-1); $next=min($state['pages'],$state['page']+1);
        echo '<nav class="flex flex-wrap items-center gap-2" aria-label="询盘列表分页">';
        if ($state['page']>1) echo '<a class="ss-button" href="' . esc_url($this->hub_url('inquiries',$base+['paged'=>$previous])) . '">上一页</a>';
        else echo '<span class="ss-button" aria-disabled="true" style="opacity:.5">上一页</span>';
        echo '<span class="text-xs text-slate-600" aria-current="page">第 ' . (int)$state['page'] . ' / ' . (int)$state['pages'] . ' 页，共 ' . (int)$state['total'] . ' 条</span>';
        if ($state['page']<$state['pages']) echo '<a class="ss-button" href="' . esc_url($this->hub_url('inquiries',$base+['paged'=>$next])) . '">下一页</a>';
        else echo '<span class="ss-button" aria-disabled="true" style="opacity:.5">下一页</span>';
        echo '</nav>';
    }

    private function render_inquiry_detail($id, array $list_context=[]) {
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
                    <a href="<?php echo esc_url($this->hub_url('inquiries', $list_context)); ?>" class="text-blue-600 hover:text-blue-800 no-underline text-[13px] font-medium">← 返回列表</a>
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
                    <input type="hidden" name="list_filter" value="<?php echo esc_attr($list_context['filter'] ?? 'all'); ?>">
                    <input type="hidden" name="list_paged" value="<?php echo (int)($list_context['paged'] ?? 1); ?>">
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
                                <a href="<?php echo esc_url(Vela_Inquiry_Attachments::url((int)$row['id'], (array)$file)); ?>" class="text-blue-600 hover:text-blue-800 break-all block"><?php echo esc_html($file['name'] ?? basename($file['path'] ?? '')); ?></a>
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

}
