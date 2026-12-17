<?php
if (!defined('ABSPATH')) exit;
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
