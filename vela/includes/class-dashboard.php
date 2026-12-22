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

            <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">

                <!-- 站点模板 -->
                <?php if ($can_admin) : ?>
                <a href="<?php echo esc_url(admin_url('admin.php?page=vela-site')); ?>"
                   class="ss-card group bg-white border border-slate-200 p-6 no-underline transition hover:border-blue-300 flex flex-col lg:flex-row lg:items-center gap-5 lg:col-span-2">
                    <div class="w-14 h-14 rounded-xl bg-blue-50 text-blue-600 flex items-center justify-center text-[26px] shrink-0 group-hover:bg-blue-600 group-hover:text-white transition">
                        <span class="dashicons dashicons-editor-code"></span>
                    </div>
                    <div class="min-w-0 flex-1">
                        <h2 class="text-[18px] font-bold text-slate-900 m-0">站点模板</h2>
                        <p class="text-[13px] text-slate-500 leading-relaxed mt-1.5 mb-0">全局页眉、页脚、弹窗、文章单页、博客列表、404、全局 CSS，全部后台可编辑。</p>
                    </div>
                    <div class="flex items-center justify-between lg:flex-col lg:items-end gap-3 shrink-0">
                        <span class="inline-flex items-center gap-1.5 text-[12px] font-semibold px-3 py-1 rounded-full <?php echo $theme_ok ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-700'; ?>">
                            <span class="w-1.5 h-1.5 rounded-full <?php echo $theme_ok ? 'bg-emerald-500' : 'bg-amber-500'; ?>"></span>
                            <?php echo $theme_ok ? '主题就绪' : '待安装 Vela Theme'; ?>
                        </span>
                        <span class="text-blue-600 text-[13px] font-semibold group-hover:translate-x-0.5 transition">进入 →</span>
                    </div>
                </a>
                <?php endif; ?>

                <?php if ($can_admin) : ?>
                <a href="<?php echo esc_url(admin_url('admin.php?page=vela-content')); ?>"
                   class="ss-card group bg-white border border-slate-200 p-6 no-underline transition hover:border-blue-300 flex flex-col min-h-[200px]">
                    <div class="w-12 h-12 rounded-xl bg-blue-50 text-blue-600 flex items-center justify-center text-[24px] mb-4"><span class="dashicons dashicons-portfolio"></span></div>
                    <h2 class="text-lg font-bold text-slate-900 m-0">内容管理</h2>
                    <p class="text-[13px] text-slate-500 leading-relaxed mt-2 mb-0 flex-1">创建产品、案例、服务等栏目，配置独立分类、自定义字段和网页模板，像文章一样录入内容。</p>
                    <div class="flex items-center justify-between mt-5"><span class="text-slate-500 text-[12px]">支持产品 / 案例 / 服务预设</span><span class="text-blue-600 text-[13px] font-semibold">进入 →</span></div>
                </a>
                <?php endif; ?>

                <!-- 询盘系统 -->
                <a href="<?php echo esc_url(admin_url('admin.php?page=vela-inquiry')); ?>"
                   class="ss-card group bg-white border border-slate-200 p-6 no-underline transition hover:border-blue-300 flex flex-col min-h-[200px]">
                    <div class="w-12 h-12 rounded-xl bg-emerald-50 text-emerald-600 flex items-center justify-center text-[24px] mb-4 group-hover:bg-emerald-600 group-hover:text-white transition">
                        <span class="dashicons dashicons-email-alt"></span>
                    </div>
                    <h2 class="text-lg font-bold text-slate-900 m-0">询盘系统</h2>
                    <p class="text-[13px] text-slate-500 leading-relaxed mt-2 mb-0 flex-1">AI 背调、垃圾检测、分级、轮询分配子邮箱、周期报表，整合为单一入口。</p>
                    <div class="flex items-center justify-between mt-5">
                        <span class="ss-badge inline-flex items-center gap-1.5 text-[12px] font-semibold px-3 py-1 rounded-full bg-slate-100 text-slate-600">
                            <?php echo esc_html($pending === '—' ? '列表 · 录入 · 测试 · 子邮箱 · 设置' : $pending . ' 条待处理'); ?>
                        </span>
                        <span class="text-blue-600 text-[13px] font-semibold group-hover:translate-x-0.5 transition">进入 →</span>
                    </div>
                </a>

                <!-- 功能开关 -->
                <?php if ($can_manage) : ?>
                <a href="<?php echo esc_url(admin_url('admin.php?page=vela-updates')); ?>"
                   class="ss-card group bg-white border border-slate-200 p-6 no-underline transition hover:border-blue-300 flex flex-col min-h-[200px]">
                    <div class="w-12 h-12 rounded-xl bg-violet-50 text-violet-600 flex items-center justify-center text-[24px] mb-4 group-hover:bg-violet-600 group-hover:text-white transition">
                        <span class="dashicons dashicons-shield"></span>
                    </div>
                    <h2 class="text-lg font-bold text-slate-900 m-0">功能开关</h2>
                    <p class="text-[13px] text-slate-500 leading-relaxed mt-2 mb-0 flex-1">管理 Vela 模块、全站评论，以及插件、主题、WordPress 核心与翻译包的更新屏蔽。</p>
                    <div class="flex items-center justify-between mt-5">
                        <span class="inline-flex items-center gap-1.5 text-[12px] font-semibold px-3 py-1 rounded-full <?php echo Vela_Comments_Controller::enabled() ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600'; ?>">
                            <span class="w-1.5 h-1.5 rounded-full <?php echo Vela_Comments_Controller::enabled() ? 'bg-emerald-500' : 'bg-slate-400'; ?>"></span>
                            <?php echo Vela_Comments_Controller::enabled() ? '评论已开启' : '评论已关闭'; ?>
                        </span>
                        <span class="text-blue-600 text-[13px] font-semibold group-hover:translate-x-0.5 transition">进入 →</span>
                    </div>
                </a>
                <a href="<?php echo esc_url(admin_url('admin.php?page=vela-check-updates')); ?>"
                   class="ss-card group bg-white border border-slate-200 p-6 no-underline transition hover:border-blue-300 flex flex-col min-h-[200px]">
                    <div class="w-12 h-12 rounded-xl bg-violet-50 text-violet-600 flex items-center justify-center text-[24px] mb-4 group-hover:bg-violet-600 group-hover:text-white transition">
                        <span class="dashicons dashicons-update"></span>
                    </div>
                    <h2 class="text-lg font-bold text-slate-900 m-0">检测更新</h2>
                    <p class="text-[13px] text-slate-500 leading-relaxed mt-2 mb-0 flex-1">手动检测 Vela 是否有可用更新；不会自动安装。</p>
                    <div class="flex items-center justify-end mt-5"><span class="text-blue-600 text-[13px] font-semibold group-hover:translate-x-0.5 transition">检测 Vela 更新 →</span></div>
                </a>
                <?php endif; ?>

                <!-- SEO 辅助 -->
                <?php if ($can_admin) : ?>
                <a href="<?php echo esc_url(admin_url('admin.php?page=vela-seo')); ?>"
                   class="ss-card group bg-white border border-slate-200 p-6 no-underline transition hover:border-blue-300 flex flex-col min-h-[200px]">
                    <div class="w-12 h-12 rounded-xl bg-cyan-50 text-cyan-600 flex items-center justify-center text-[24px] mb-4 group-hover:bg-cyan-600 group-hover:text-white transition">
                        <span class="dashicons dashicons-search"></span>
                    </div>
                    <h2 class="text-lg font-bold text-slate-900 m-0">SEO 辅助</h2>
                    <p class="text-[13px] text-slate-500 leading-relaxed mt-2 mb-0 flex-1">每日检查 Google 收录情况，未收录页面自动通过 IndexNow 重提，文章与页面可单独设置 noindex。</p>
                    <div class="flex items-center justify-between mt-5">
                        <span class="ss-badge inline-flex items-center gap-1.5 text-[12px] font-semibold px-3 py-1 rounded-full bg-slate-100 text-slate-600">收录检查 · 重提 · noindex</span>
                        <span class="text-blue-600 text-[13px] font-semibold group-hover:translate-x-0.5 transition">进入 →</span>
                    </div>
                </a>
                <?php endif; ?>
            </div>

            <div class="ss-card mt-6 bg-white border border-slate-200 p-6">
                <h2 class="text-[18px] font-bold text-slate-900 m-0 mb-4">快速开始</h2>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-3 text-[13px]">
                    <div class="flex gap-3 items-start">
                        <span class="w-6 h-6 rounded-full bg-blue-600 text-white text-xs font-bold flex items-center justify-center shrink-0 mt-0.5">1</span>
                        <p class="m-0 text-slate-600">在 <strong>站点模板</strong> 中点击「安装并启用 Vela Theme」。</p>
                    </div>
                    <div class="flex gap-3 items-start">
                        <span class="w-6 h-6 rounded-full bg-blue-600 text-white text-xs font-bold flex items-center justify-center shrink-0 mt-0.5">2</span>
                        <p class="m-0 text-slate-600">在 <strong>外观 → 菜单</strong> 把导航分配到 Primary Menu / Footer Menu。</p>
                    </div>
                    <div class="flex gap-3 items-start">
                        <span class="w-6 h-6 rounded-full bg-blue-600 text-white text-xs font-bold flex items-center justify-center shrink-0 mt-0.5">3</span>
                        <p class="m-0 text-slate-600">在 <strong>页面 → 编辑 → 页面渲染引擎</strong> 粘贴页面 HTML。</p>
                    </div>
                    <div class="flex gap-3 items-start">
                        <span class="w-6 h-6 rounded-full bg-blue-600 text-white text-xs font-bold flex items-center justify-center shrink-0 mt-0.5">4</span>
                        <p class="m-0 text-slate-600">在 <strong>询盘系统 → 设置</strong> 配置 SMTP、AI 与搜索 API。</p>
                    </div>
                </div>
            </div>
        </div>
        <?php
        Vela_Admin_UI::close();
    }
}
