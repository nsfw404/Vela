(function () {
    'use strict';
    document.querySelectorAll('.vela-seo-audit-form').forEach(function (form) {
        if (!window.fetch || !window.FormData) return;
        var running = false;
        var progress = form.querySelector('.vela-seo-audit-progress');
        var buttons = form.querySelectorAll('button');
        async function run(ids, includeLinks) {
            if (running) return;
            running = true;
            buttons.forEach(function (button) { button.disabled = true; });
            var completed = 0;
            try {
                for (var i = 0; i < ids.length; i++) {
                    progress.textContent = '正在检查 ' + (i + 1) + ' / ' + ids.length + '；已完成 ' + completed + ' 页。';
                    var data = new FormData(form);
                    data.set('action', 'vela_seo_audit_one');
                    data.set('post_id', String(ids[i]));
                    data.set('include_links', includeLinks ? '1' : '');
                    var response = await fetch(form.dataset.ajax, {method:'POST', body:data, credentials:'same-origin'});
                    var payload;
                    try { payload = await response.json(); } catch (error) { throw new Error('检查请求未返回有效报告，请确认登录状态后刷新页面。'); }
                    if (!response.ok || !payload.success) throw new Error((payload.data && payload.data.message) || '检查未完成，请刷新页面查看已保存报告。');
                    completed++;
                }
                progress.textContent = '已完成 ' + completed + ' 页，正在显示报告。';
                window.location.assign(form.dataset.redirect);
            } catch (error) {
                progress.textContent = '已保存 ' + completed + ' 页报告；' + error.message;
            } finally {
                running = false;
                buttons.forEach(function (button) { button.disabled = false; });
            }
        }
        form.addEventListener('submit', function (event) {
            if (!form.reportValidity()) return;
            event.preventDefault();
            run([form.querySelector('[name="post_id"]').value], form.querySelector('[name="include_links"]').checked);
        });
        form.querySelector('.vela-seo-audit-batch').addEventListener('click', function () {
            var ids;
            try { ids = JSON.parse(form.dataset.batch); } catch (error) { progress.textContent = '批量列表未载入，请刷新页面。'; return; }
            if (!Array.isArray(ids) || ids.length > 5 || !ids.length) return;
            run(ids, false);
        });
    });
}());
