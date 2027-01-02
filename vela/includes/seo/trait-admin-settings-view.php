<?php
if (!defined('ABSPATH')) exit;

trait Vela_SEO_Admin_Settings_View {
    private function render_settings_panel($s, $gsc_ok, $in_ok, $key, $key_url) {
        ?>
                <form id="ss-seo-settings-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="vela_seo_save">
                    <?php wp_nonce_field('vela_seo_save'); ?>
                    <section aria-label="搜索服务与收录策略">
                    <div class="mb-4"><h2 class="text-[18px] font-bold text-slate-800 m-0">搜索服务与收录策略</h2><p class="text-[13px] text-slate-500 mt-1 mb-0">分别配置 Search Console 检查、IndexNow 通知与自动重提。此处的服务开关不控制技术 SEO 检查或站点爬取。</p></div>
                    <?php if (class_exists('Vela_Features')) : ?><div class="ss-card ss-card-body mb-5"><?php Vela_Admin_UI::toggle('feature_controls[search_services]', '搜索引擎服务总开关', Vela_Features::saved('search_services')); Vela_Features::notice('search_services'); ?><p class="ss-field-help">关闭后停止收录检查、IndexNow 和自动重提，保留凭据及子功能选择。技术检查和爬取仍可独立使用。</p></div><?php endif; ?>

                    <?php $this->render_gsc_card($s, $gsc_ok); ?>

                    <?php $this->render_indexnow_card($s, $in_ok, $key, $key_url); ?>

                    <?php $this->render_check_policy_card($s); ?>

                    </section>
                    <section aria-label="链接与附件地址">
                    <?php $this->render_permalink_card($s); ?>
                    </section>

                    <div class="ss-form-actions">
                        <button type="submit" class="ss-button ss-button-primary">保存设置</button>
                    </div>
                </form>

                <form id="ss-seo-mangle-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="vela_seo_mangle">
                    <?php wp_nonce_field('vela_seo_mangle'); ?>
                </form>
                <form id="ss-seo-restore-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="vela_seo_restore">
                    <?php wp_nonce_field('vela_seo_restore'); ?>
                </form>

        <?php
    }

    private function render_gsc_card($s, $gsc_ok) {
        ?>
                    <!-- Google Search Console -->
                    <div class="ss-card bg-white border border-slate-200 rounded-2xl overflow-hidden mb-5">
                        <div class="ss-card-header px-6 py-4 border-b border-slate-100 bg-slate-50/70 flex items-center justify-between flex-wrap gap-3">
                            <div>
                                <h2 class="text-[18px] font-bold text-slate-800 m-0">Google Search Console</h2>
                                <p class="text-[13px] text-slate-500 mt-1 mb-0">只读取 Google Search Console 的 URL 收录状态（URL Inspection API）。连接前，需在 GSC 中把对应资源授权给此 Google Cloud 服务账号。</p>
                            </div>
                            <span class="inline-flex items-center gap-1.5 text-[12px] font-semibold px-3 py-1 rounded-full <?php echo $gsc_ok ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-500'; ?>"><?php echo $gsc_ok ? '已启用' : '未启用'; ?></span>
                        </div>
                        <div class="ss-card-body p-6 space-y-4">
                            <label class="flex items-center gap-2.5 text-[14px] text-slate-700">
                                <input type="checkbox" role="switch" name="gsc_enabled" value="1" <?php checked(!empty($s['gsc_enabled'])); ?>>
                                启用 Google 收录检查
                            </label>
                            <div>
                                <label for="vela-gsc-site-url" class="block text-[13px] font-semibold text-slate-700 mb-1.5">GSC 资源地址（siteUrl）</label>
                                <input id="vela-gsc-site-url" type="text" name="gsc_site_url" value="<?php echo esc_attr($s['gsc_site_url']); ?>" placeholder="sc-domain:example.com 或 https://example.com" class="w-full rounded-lg h-10 px-3.5 border-slate-300 text-[13px]">
                                <p class="text-[12px] text-slate-500 mt-1.5 mb-0">域名资源填 sc-domain:example.com；URL 前缀资源填完整 https:// 地址。</p>
                            </div>
                            <div>
                                <label for="vela-gsc-service-account" class="block text-[13px] font-semibold text-slate-700 mb-1.5">服务账号 JSON</label>
                                <textarea id="vela-gsc-service-account" name="gsc_service_account" rows="6" spellcheck="false" class="ss-editor w-full font-mono" placeholder='<?php echo $s['gsc_service_account'] !== '' ? '已保存（留空表示不修改）' : '粘贴 Google Cloud 服务账号 JSON（含 client_email / private_key / token_uri）'; ?>'></textarea>
                                <p class="text-[12px] text-slate-500 mt-1.5 mb-0"><?php echo $s['gsc_service_account'] !== '' ? '已保存，加密存储。留空保存不会覆盖。' : '未保存。'; ?></p>
                                <label><input type="checkbox" name="gsc_clear_account" value="1"> 清除已保存 GSC 服务账号</label>
                            </div>
                        </div>
                    </div>

        <?php
    }

    private function render_indexnow_card($s, $in_ok, $key, $key_url) {
        ?>
                    <!-- IndexNow -->
                    <div class="ss-card bg-white border border-slate-200 rounded-2xl overflow-hidden mb-5">
                        <div class="ss-card-header px-6 py-4 border-b border-slate-100 bg-slate-50/70 flex items-center justify-between flex-wrap gap-3">
                            <div>
                                <h2 class="text-[18px] font-bold text-slate-800 m-0">IndexNow 重提</h2>
                                <p class="text-[13px] text-slate-500 mt-1 mb-0">向支持 IndexNow 的搜索引擎发送 URL 更新通知（每批 500 条）；收到通知不保证页面会被抓取或收录。</p>
                            </div>
                            <span class="inline-flex items-center gap-1.5 text-[12px] font-semibold px-3 py-1 rounded-full <?php echo $in_ok ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-500'; ?>"><?php echo $in_ok ? '已启用' : '未启用'; ?></span>
                        </div>
                        <div class="ss-card-body p-6 space-y-4">
                            <label class="flex items-center gap-2.5 text-[14px] text-slate-700">
                                <input type="checkbox" role="switch" name="indexnow_enabled" value="1" <?php checked(!empty($s['indexnow_enabled'])); ?>>
                                启用 IndexNow 自动重提
                            </label>
                            <div>
                                <label for="vela-indexnow-key" class="block text-[13px] font-semibold text-slate-700 mb-1.5">Key</label>
                                <div class="flex gap-2 items-center">
                                    <input id="vela-indexnow-key" type="text" readonly value="<?php echo esc_attr($key); ?>" class="flex-1 rounded-lg h-10 px-3.5 border-slate-300 font-mono text-[13px] bg-slate-50">
                                    <button type="button" onclick="if(confirm('重新生成 Key？旧 Key 立即失效。')) window.location='<?php echo esc_js(wp_nonce_url(admin_url('admin-post.php?action=vela_seo_regenerate_key'), 'vela_seo_regenerate_key')); ?>'" class="ss-button">重新生成</button>
                                </div>
                                <p class="text-[12px] text-slate-500 mt-1.5 mb-0">验证文件已自动托管在 <code class="bg-slate-100 px-1.5 py-0.5 rounded"><?php echo esc_html($key_url); ?></code></p>
                            </div>
                            <div>
                                <label for="vela-indexnow-endpoint" class="block text-[13px] font-semibold text-slate-700 mb-1.5">提交端点</label>
                                <input id="vela-indexnow-endpoint" type="text" name="indexnow_endpoint" value="<?php echo esc_attr($s['indexnow_endpoint']); ?>" class="w-full rounded-lg h-10 px-3.5 border-slate-300 text-[13px] font-mono">
                            </div>
                        </div>
                    </div>

        <?php
    }

    private function render_check_policy_card($s) {
        ?>
                    <!-- 检查与重提策略 -->
                    <div class="ss-card bg-white border border-slate-200 rounded-2xl overflow-hidden mb-5">
                        <div class="ss-card-header px-6 py-4 border-b border-slate-100 bg-slate-50/70">
                            <h2 class="text-[18px] font-bold text-slate-800 m-0">检查与重提策略</h2>
                        </div>
                        <div class="ss-card-body p-6 grid grid-cols-1 md:grid-cols-2 gap-4">
                            <div>
                                <label for="vela-daily-limit" class="block text-[13px] font-semibold text-slate-700 mb-1.5">每日检查数量</label>
                                <input id="vela-daily-limit" type="number" name="daily_limit" value="<?php echo (int) $s['daily_limit']; ?>" min="1" max="2000" class="w-full rounded-lg h-10 px-3.5 border-slate-300 text-[13px]">
                                <p class="text-[12px] text-slate-500 mt-1.5 mb-0">这是 Vela 每日排程检查上限，不是 Google 配额；GSC URL Inspection 每个资源另有每日配额（当前提示按 2000 次估算）。</p>
                            </div>
                            <div>
                                <label for="vela-resubmit-cooldown" class="block text-[13px] font-semibold text-slate-700 mb-1.5">重提冷却（天）</label>
                                <input id="vela-resubmit-cooldown" type="number" name="resubmit_cooldown_days" value="<?php echo (int) $s['resubmit_cooldown_days']; ?>" min="0" max="90" class="w-full rounded-lg h-10 px-3.5 border-slate-300 text-[13px]">
                            </div>
                            <div>
                                <label class="block text-[13px] font-semibold text-slate-700 mb-1.5">检查内容类型</label>
                                <div class="flex flex-wrap gap-3 pt-1.5">
                                    <?php foreach (get_post_types(['public' => true], 'names') as $type) :
                                        if (in_array($type, ['attachment'], true)) continue; ?>
                                        <label class="flex items-center gap-2 text-[13px] text-slate-600">
                                            <input type="checkbox" name="post_types[]" value="<?php echo esc_attr($type); ?>" <?php checked(in_array($type, (array) $s['post_types'], true)); ?>>
                                            <?php echo esc_html($type); ?>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                                <p class="text-[12px] text-slate-500 mt-1.5 mb-0">不选择任何类型时，不执行 URL 检查或自动 URL 重提；没有符合条件的未收录页面时，也不会重提站点地图。</p>
                            </div>
                            <div>
                                <label for="vela-sitemap-path" class="block text-[13px] font-semibold text-slate-700 mb-1.5">站点地图路径</label>
                                <input id="vela-sitemap-path" type="text" name="sitemap_path" value="<?php echo esc_attr($s['sitemap_path']); ?>" class="w-full rounded-lg h-10 px-3.5 border-slate-300 text-[13px] font-mono">
                                <p class="text-[12px] text-slate-500 mt-1.5 mb-0">存在未收录页面时，每天最多向 GSC 重提一次该站点地图。</p>
                            </div>
                            <label class="flex items-center gap-2.5 text-[14px] text-slate-700 md:col-span-2">
                                <input type="checkbox" role="switch" name="auto_resubmit" value="1" <?php checked(!empty($s['auto_resubmit'])); ?>>
                                检查后自动重提未收录页面（IndexNow + GSC 站点地图）
                            </label>
                        </div>
                    </div>

        <?php
    }

    private function render_permalink_card($s) {
        ?>
                    <!-- 链接结构 -->
                    <div class="ss-card bg-white border border-slate-200 rounded-2xl overflow-hidden mb-5">
                        <div class="ss-card-header px-6 py-4 border-b border-slate-100 bg-slate-50/70">
                            <h2 class="text-[18px] font-bold text-slate-800 m-0">链接结构</h2>
                            <p class="text-[12px] text-slate-500 mt-1 mb-0">修改后自动刷新固定链接规则。启用前请确认现有 URL 不会被外部大量引用。</p>
                        </div>
                        <div class="ss-card-body p-6 space-y-5">
                            <div class="border border-slate-200 rounded-xl p-5">
                                <div class="flex items-center gap-2 mb-4">
                                    <span class="w-9 h-9 rounded-lg bg-cyan-50 text-cyan-600 flex items-center justify-center"><span class="dashicons dashicons-format-image"></span></span>
                                    <strong class="text-[14px] text-slate-800">禁用附件页面（完整复刻 Disable Media Pages）</strong>
                                </div>

                                <label class="flex items-start gap-2.5 text-[14px] text-slate-700 cursor-pointer">
                                    <input type="checkbox" role="switch" name="disable_media_pages" value="1" class="vela-switch-offset" <?php checked(!empty($s['disable_media_pages'])); ?>>
                                    <span>
                                        <strong>启用</strong>
                                        <span class="block text-[12px] text-slate-500 mt-1 leading-relaxed">
                                            1. 附件页返回 404（同时取消 WP 6.4 内置跳转），不再产生薄内容页<br>
                                            2. 新上传附件的 slug 自动改为唯一 ID，从根本上不与页面名称冲突（不再出现 about-2）<br>
                                            3. 内容中的附件链接直指文件本身
                                        </span>
                                    </span>
                                </label>

                                <?php
                                $to_mangle = count((array) Vela_SEO_Permalinks::get_attachments_to_mangle());
                                $to_restore = count((array) Vela_SEO_Permalinks::get_attachments_to_restore());
                                ?>
                                <div class="mt-4 pl-7 rounded-lg bg-slate-50 border border-slate-100 px-4 py-3 flex items-center justify-between flex-wrap gap-3">
                                    <span class="text-[13px] <?php echo $to_mangle > 0 ? 'text-amber-700' : 'text-emerald-700'; ?> font-medium">
                                        <?php echo $to_mangle > 0 ? $to_mangle . ' 个附件的 slug 尚未混淆（可能占用页面名称）' : '全部附件已使用唯一 ID'; ?>
                                    </span>
                                    <div class="flex items-center gap-2 flex-wrap">
                                        <button type="submit" form="ss-seo-mangle-form" class="ss-button ss-button-primary" <?php disabled($to_mangle, 0); ?>>混淆现有附件 slug</button>
                                        <button type="submit" form="ss-seo-restore-form" class="ss-button" <?php disabled($to_restore, 0); ?>>还原附件 slug（<?php echo (int) $to_restore; ?>）</button>
                                    </div>
                                </div>

                                <?php if (isset($_GET['slugs_mangled'])) : ?>
                                    <div class="mt-3 pl-7 text-[13px] text-emerald-700">已混淆 <?php echo (int) $_GET['slugs_mangled']; ?> 个附件的 slug。之前被占用的页面名称现在可以直接使用了。</div>
                                <?php endif; ?>
                                <?php if (isset($_GET['slugs_restored'])) : ?>
                                    <div class="mt-3 pl-7 text-[13px] text-emerald-700">已还原 <?php echo (int) $_GET['slugs_restored']; ?> 个附件的 slug。</div>
                                <?php endif; ?>
                                <p class="mt-3 pl-7 text-[12px] text-slate-500 m-0 leading-relaxed">混淆只改附件页地址（已返回 404），<strong>图片文件本身的 URL 完全不变</strong>。还原会把 UUID 改回按标题生成的常规 slug。</p>
                            </div>
                            <div class="border border-slate-200 rounded-xl p-5">
                                <label class="flex items-start gap-2.5 text-[14px] text-slate-700 cursor-pointer">
                                    <input type="checkbox" role="switch" name="clean_link_structure" value="1" class="vela-switch-offset" <?php checked(!empty($s['clean_link_structure'])); ?>>
                                    <span>
                                        <strong>链接默认去除多余结构</strong>
                                        <span class="block text-[12px] text-slate-500 mt-1 leading-relaxed">
                                            页面：/父级/本页/ → /本页/<br>
                                            文章：固定链接含分类时，/分类/文章名/ → /文章名/<br>
                                            分类：/category/父分类/子分类/ → /子分类/<br>
                                            访问旧路径自动 301 到新路径。
                                        </span>
                                    </span>
                                </label>
                                <div class="mt-3 pl-7 text-[12px] text-slate-500 leading-relaxed">
                                    编辑页面或文章时，点击顶栏「SEO」，在「搜索收录与链接」中勾选「URL 保留完整结构」可覆盖此默认值。
                                </div>
                            </div>
                        </div>
                    </div>

        <?php
    }

}
