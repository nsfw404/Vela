<?php
if (!defined('ABSPATH')) exit;

trait Vela_Inquiry_Admin_Settings_Panels {
    private function render_analysis_settings_panels($search, $input, $area, $lbl, $card, $cardhd) {
        ?>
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

        <?php
    }

}
