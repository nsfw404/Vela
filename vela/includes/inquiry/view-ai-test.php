<?php
if (!defined('ABSPATH')) exit;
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
