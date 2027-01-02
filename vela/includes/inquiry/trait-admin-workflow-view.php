<?php
if (!defined('ABSPATH')) exit;

trait Vela_Inquiry_Admin_Workflow_View {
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
        require __DIR__ . '/view-ai-test.php';
    }

    public function render_manual() {
        if (!Vela_Capabilities::can_manage()) wp_die('权限不足');
        $input = 'ss-input w-full';
        $manual_auto_analyze = !class_exists('Vela_Features') || Vela_Features::on('auto_analyze', true);
        ?>
        <div>
            <div class="bg-blue-50 border border-blue-100 rounded-xl px-5 py-4 mb-5 text-[13px] text-slate-600 leading-relaxed">
                <?php if ($manual_auto_analyze) : ?>
                    手动录入的询盘会进入与前台表单相同的分析流程：搜索背调 → AI 检测 → 分级 → 分配。
                <?php else : ?>
                    当前自动 AI 分析未生效。提交后会保存询盘，但不会自动排队分析；补全模型配置并启用自动分析后再提交，或保存后从询盘列表手动发起分析。
                <?php endif; ?>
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
                    <button type="submit" class="ss-button ss-button-primary"><?php echo $manual_auto_analyze ? '提交并分析' : '保存询盘'; ?></button>
                </div>
            </form>
        </div>
        <?php
    }

}
