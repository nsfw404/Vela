<?php
if (!defined('ABSPATH')) exit;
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
