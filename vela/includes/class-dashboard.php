<?php
if (!defined('ABSPATH')) exit;

/**
 * Vela 仪表盘。
 * 顶级菜单「Vela」的落地页，大卡片设计。
 */
final class Vela_Dashboard {

    public function __construct() {
        add_action('admin_menu', [$this, 'menu'], 5);
    }

    public function menu() {
        add_menu_page(
            'Vela 仪表盘',
            'Vela',
            Vela_Capabilities::VIEW,
            'vela',
            [$this, 'render'],
            Vela_Admin_UI::menu_icon(),
            75
        );
        add_submenu_page(
            'vela',
            '仪表盘',
            '仪表盘',
            Vela_Capabilities::VIEW,
            'vela',
            [$this, 'render']
        );
    }

    private function stat($sql) {
        global $wpdb;
        $value = $wpdb->get_var($sql);
        return $value === null ? '—' : number_format_i18n((int) $value);
    }

    public function render() {
        if (!Vela_Capabilities::can_view()) wp_die('权限不足');

        global $wpdb;
        $inquiries = $wpdb->prefix . 'vela_inquiries';

        $theme_ok  = get_stylesheet() === 'vela-shell';
        $theme_url = wp_nonce_url(admin_url('admin-post.php?action=vela_install_theme'), 'vela_install_theme');

        $today = $this->stat($wpdb->prepare("SELECT COUNT(*) FROM {$inquiries} WHERE created_at >= %s", current_time('Y-m-d 00:00:00')));
        $pending = $this->stat("SELECT COUNT(*) FROM {$inquiries} WHERE status IN ('pending','analyzing')");
        $spam = $this->stat("SELECT COUNT(*) FROM {$inquiries} WHERE status = 'spam'");
        $mailboxes = $this->stat("SELECT COUNT(*) FROM {$wpdb->prefix}vela_mailboxes WHERE status = 'active'");

        $can_manage = Vela_Capabilities::can_manage();
        $can_admin = current_user_can('manage_options');

        $today_pill = Vela_Admin_UI::stat_pill($today, '今日询盘');
        $pending_pill = Vela_Admin_UI::stat_pill($pending, '待处理');
        $spam_pill = Vela_Admin_UI::stat_pill($spam, '垃圾池');
        $mailboxes_pill = Vela_Admin_UI::stat_pill($mailboxes, '子邮箱');

        Vela_Admin_UI::head();
        Vela_Admin_UI::open();
        Vela_Admin_UI::page_header(
            'Vela 仪表盘',
            '轻装建站，自在远航。',
            '<div class="flex gap-3 flex-wrap">' . $today_pill . $pending_pill . $spam_pill . $mailboxes_pill . '</div>'
        );
        ?>
        <div class="<?php echo esc_attr(Vela_Admin_UI::WIDTH); ?>">
            <?php if (!$theme_ok && $can_admin) : ?>
                <div class="ss-warn-banner">
                    <div>
                        <h2>Vela Theme 尚未启用</h2>
                        <p>站点模板（页眉、页脚、文章、归档、404）需要 Vela Theme 才能生效。</p>
                    </div>
                    <a href="<?php echo esc_url($theme_url); ?>" class="ss-button">一键安装并启用</a>
                </div>
            <?php endif; ?>
            <div class="ss-dashboard-layout">
                <div class="ss-dashboard-column ss-dashboard-column-build">
                    <?php $this->render_build_group($can_admin, $theme_ok, $theme_url); ?>
                </div>
                <div class="ss-dashboard-column ss-dashboard-column-operations">
                    <?php
                    $this->render_inquiry_group($pending);
                    $this->render_seo_group($can_admin);
                    $this->render_system_group($can_manage);
                    ?>
                </div>
            </div>
            <?php $this->render_quick_start(); ?>
        </div>
        <?php
        Vela_Admin_UI::close();
    }

    private function render_build_group($can_admin, $theme_ok, $theme_url) {
        ?>
        <section class="ss-dashboard-group" aria-labelledby="vela-group-build">
            <header class="ss-dashboard-group-head"><h2 id="vela-group-build">搭建站点</h2><p>先完成视觉骨架，再创建可复用的内容类型。</p></header>
            <div class="ss-dashboard-grid">
            <?php if ($can_admin) : ?>
                <a href="<?php echo esc_url(admin_url('admin.php?page=vela-site')); ?>" class="ss-card ss-dashboard-card-primary group bg-white border border-slate-200 p-6 no-underline transition hover:border-blue-300 flex flex-col lg:flex-row lg:items-center gap-5 lg:col-span-2">
                    <div class="w-14 h-14 rounded-xl bg-blue-50 text-blue-600 flex items-center justify-center text-[26px] shrink-0 group-hover:bg-blue-600 group-hover:text-white transition"><span class="dashicons dashicons-editor-code"></span></div>
                    <div class="min-w-0 flex-1"><h2 class="text-[18px] font-bold text-slate-900 m-0">站点模板</h2><p class="text-[13px] text-slate-500 leading-relaxed mt-1.5 mb-0">编辑全站页眉、页脚、弹窗、文章与归档模板、404 页面及全局 CSS。</p></div>
                    <div class="flex items-center justify-between lg:flex-col lg:items-end gap-3 shrink-0">
                        <span class="inline-flex items-center gap-1.5 text-[12px] font-semibold px-3 py-1 rounded-full <?php echo $theme_ok ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-700'; ?>"><span class="w-1.5 h-1.5 rounded-full <?php echo $theme_ok ? 'bg-emerald-500' : 'bg-amber-500'; ?>"></span><?php echo $theme_ok ? '主题就绪' : '待安装 Vela Theme'; ?></span>
                        <span class="text-blue-600 text-[13px] font-semibold group-hover:translate-x-0.5 transition">进入 →</span>
                    </div>
                </a>
                <a href="<?php echo esc_url(admin_url('admin.php?page=vela-content')); ?>" class="ss-card group bg-white border border-slate-200 p-6 no-underline transition hover:border-blue-300 flex flex-col min-h-[200px]">
                    <div class="w-12 h-12 rounded-xl bg-blue-50 text-blue-600 flex items-center justify-center text-[24px] mb-4"><span class="dashicons dashicons-portfolio"></span></div>
                    <h2 class="text-lg font-bold text-slate-900 m-0">内容管理</h2><p class="text-[13px] text-slate-500 leading-relaxed mt-2 mb-0 flex-1">创建产品、案例或服务内容类型，设置分类、字段与模板，然后用熟悉的文章编辑流程维护内容。</p>
                    <div class="flex items-center justify-between mt-5"><span class="text-slate-500 text-[12px]">支持产品 / 案例 / 服务预设</span><span class="text-blue-600 text-[13px] font-semibold">进入 →</span></div>
                </a>
            <?php endif; ?>
            </div>
        </section>
        <?php
    }

    private function render_inquiry_group($pending) {
        ?>
        <section class="ss-dashboard-group" aria-labelledby="vela-group-operate">
            <header class="ss-dashboard-group-head"><h2 id="vela-group-operate">运营与发现</h2><p>处理客户来信，并检查网站在搜索中的表现。</p></header>
            <div class="ss-dashboard-grid">
                <a href="<?php echo esc_url(admin_url('admin.php?page=vela-inquiry')); ?>" class="ss-card group bg-white border border-slate-200 p-6 no-underline transition hover:border-blue-300 flex flex-col min-h-[200px]">
                    <div class="w-12 h-12 rounded-xl bg-emerald-50 text-emerald-600 flex items-center justify-center text-[24px] mb-4 group-hover:bg-emerald-600 group-hover:text-white transition"><span class="dashicons dashicons-email-alt"></span></div>
                    <h2 class="text-lg font-bold text-slate-900 m-0">询盘系统</h2><p class="text-[13px] text-slate-500 leading-relaxed mt-2 mb-0 flex-1">集中查看和处理询盘，管理分配、反垃圾规则、邮箱配置与处理记录。</p>
                    <div class="flex items-center justify-between mt-5"><span class="ss-badge inline-flex items-center gap-1.5 text-[12px] font-semibold px-3 py-1 rounded-full bg-slate-100 text-slate-600"><?php echo esc_html($pending === '—' ? '列表 · 录入 · 测试 · 子邮箱 · 设置' : $pending . ' 条待处理'); ?></span><span class="text-blue-600 text-[13px] font-semibold group-hover:translate-x-0.5 transition">进入 →</span></div>
                </a>
            </div>
        </section>
        <?php
    }

    private function render_system_group($can_manage) {
        if (!$can_manage) return;
        ?>
        <section class="ss-dashboard-group" aria-labelledby="vela-group-system">
            <header class="ss-dashboard-group-head"><h2 id="vela-group-system">系统管理</h2><p>配置功能模块及 WordPress 更新行为。</p></header>
            <div class="ss-dashboard-grid">
                <a href="<?php echo esc_url(admin_url('admin.php?page=vela-updates')); ?>" class="ss-card group bg-white border border-slate-200 p-6 no-underline transition hover:border-blue-300 flex flex-col min-h-[200px]">
                    <div class="w-12 h-12 rounded-xl bg-violet-50 text-violet-600 flex items-center justify-center text-[24px] mb-4 group-hover:bg-violet-600 group-hover:text-white transition"><span class="dashicons dashicons-shield"></span></div>
                    <h2 class="text-lg font-bold text-slate-900 m-0">功能开关</h2><p class="text-[13px] text-slate-500 leading-relaxed mt-2 mb-0 flex-1">管理 Vela 模块、全站评论，以及插件、主题、WordPress 核心与翻译包的更新屏蔽。</p>
                    <div class="flex items-center justify-between mt-5"><span class="inline-flex items-center gap-1.5 text-[12px] font-semibold px-3 py-1 rounded-full <?php echo Vela_Comments_Controller::enabled() ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600'; ?>"><span class="w-1.5 h-1.5 rounded-full <?php echo Vela_Comments_Controller::enabled() ? 'bg-emerald-500' : 'bg-slate-400'; ?>"></span><?php echo Vela_Comments_Controller::enabled() ? '评论已开启' : '评论已关闭'; ?></span><span class="text-blue-600 text-[13px] font-semibold group-hover:translate-x-0.5 transition">进入 →</span></div>
                </a>
            </div>
        </section>
        <?php
    }

    private function render_seo_group($can_admin) {
        if (!$can_admin) return;
        ?>
        <section class="ss-dashboard-group" aria-labelledby="vela-group-operate-seo">
            <header class="ss-dashboard-group-head"><h2 id="vela-group-operate-seo">搜索表现</h2><p>配置搜索信息并查看站点检查结果。</p></header>
            <div class="ss-dashboard-grid">
                <a href="<?php echo esc_url(admin_url('admin.php?page=vela-seo')); ?>" class="ss-card group bg-white border border-slate-200 p-6 no-underline transition hover:border-blue-300 flex flex-col min-h-[200px]">
                    <div class="w-12 h-12 rounded-xl bg-cyan-50 text-cyan-600 flex items-center justify-center text-[24px] mb-4 group-hover:bg-cyan-600 group-hover:text-white transition"><span class="dashicons dashicons-search"></span></div>
                    <h2 class="text-lg font-bold text-slate-900 m-0">SEO 辅助</h2><p class="text-[13px] text-slate-500 leading-relaxed mt-2 mb-0 flex-1">管理站点元数据、重定向与收录相关设置；查看检查结果并按需处理。</p>
                    <div class="flex items-center justify-between mt-5"><span class="ss-badge inline-flex items-center gap-1.5 text-[12px] font-semibold px-3 py-1 rounded-full bg-slate-100 text-slate-600">收录检查 · 重提 · noindex</span><span class="text-blue-600 text-[13px] font-semibold group-hover:translate-x-0.5 transition">进入 →</span></div>
                </a>
            </div>
        </section>
        <?php
    }

    private function render_quick_start() {
        ?>
        <div class="ss-card ss-dashboard-steps mt-6 bg-white border border-slate-200 p-6">
            <h2>推荐配置顺序</h2>
            <ol>
                <li><span class="ss-step-number" aria-hidden="true">1</span><span>在 <strong>站点模板</strong> 中启用 Vela Theme，再编辑全局页眉和页脚。</span></li>
                <li><span class="ss-step-number" aria-hidden="true">2</span><span>在 <strong>外观 → 菜单</strong> 分配主导航与页脚导航。</span></li>
                <li><span class="ss-step-number" aria-hidden="true">3</span><span>在 <strong>内容管理</strong> 创建内容类型并录入页面内容。</span></li>
                <li><span class="ss-step-number" aria-hidden="true">4</span><span>在 <strong>询盘系统 → 设置</strong> 按需配置邮件、AI 与搜索服务。</span></li>
            </ol>
        </div>
        <?php
    }
}
