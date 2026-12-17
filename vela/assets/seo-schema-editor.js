(function () {
    'use strict';
    function ready() {
        document.querySelectorAll('.vela-schema-builder').forEach(function (builder) {
            var type = builder.querySelector('[name="vela_seo_metadata[schema_type]"]');
            var rows = builder.querySelector('.vela-faq-rows');
            var add = builder.querySelector('.vela-faq-add');
            var status = builder.querySelector('.vela-faq-status');
            function show() { builder.querySelectorAll('[data-schema-type]').forEach(function (panel) { panel.hidden = panel.dataset.schemaType !== type.value; }); }
            function reindex(notify) {
                Array.from(rows.children).forEach(function (row, index) { row.querySelectorAll('input,textarea').forEach(function (field) { field.name = field.name.replace(/\[faq\]\[\d+\]/, '[faq][' + index + ']'); }); });
                add.disabled = rows.children.length >= 10;
                status.textContent = rows.children.length + ' / 10 组问答';
                if (notify) type.dispatchEvent(new Event('change', {bubbles:true}));
            }
            add.addEventListener('click', function () {
                if (rows.children.length >= 10) return;
                var row = document.createElement('div'); row.className = 'vela-faq-row'; row.style.cssText = 'border:1px solid #dbe3ee;padding:12px;margin:12px 0';
                ['question','answer'].forEach(function (key) {
                    var label = document.createElement('label'); label.textContent = key === 'question' ? '问题' : '回答';
                    var field = document.createElement(key === 'question' ? 'input' : 'textarea'); field.name = 'vela_seo_metadata[faq][0][' + key + ']'; field.style.cssText = 'width:100%;box-sizing:border-box'; label.appendChild(field); row.appendChild(label);
                });
                var remove = document.createElement('button'); remove.type = 'button'; remove.className = 'button vela-faq-remove'; remove.textContent = '移除此问答'; row.appendChild(remove); rows.appendChild(row); reindex(true);
            });
            rows.addEventListener('click', function (event) { if (event.target.classList.contains('vela-faq-remove')) { event.target.closest('.vela-faq-row').remove(); reindex(true); } });
            type.addEventListener('change', show); show(); reindex(false);
            var reviewRows = builder.querySelector('.vela-review-rows');
            var reviewAdd = builder.querySelector('.vela-review-add');
            var reviewStatus = builder.querySelector('.vela-review-status');
            if (reviewRows && reviewAdd && reviewStatus) {
                function reviewIndex(notify) {
                    Array.from(reviewRows.children).forEach(function (row, index) { row.querySelectorAll('input,textarea').forEach(function (field) { field.name = field.name.replace(/\[reviews\]\[\d+\]/, '[reviews][' + index + ']'); }); });
                    reviewAdd.disabled = reviewRows.children.length >= 10;
                    reviewStatus.textContent = reviewRows.children.length + ' / 10 条评价';
                    if (notify) type.dispatchEvent(new Event('change', {bubbles:true}));
                }
                reviewAdd.addEventListener('click', function () {
                    if (reviewRows.children.length >= 10) return;
                    var row = document.createElement('div'); row.className = 'vela-review-row'; row.style.cssText = 'border:1px solid #dbe3ee;padding:12px;margin:12px 0';
                    [['author','作者姓名'],['rating','评分（1–5）'],['body','页面可见的评价正文'],['date','评价日期（YYYY-MM-DD，选填）']].forEach(function (entry) {
                        var label = document.createElement('label'); label.textContent = entry[1];
                        var field = document.createElement(entry[0] === 'body' ? 'textarea' : 'input');
                        if (entry[0] === 'date') field.type = 'date';
                        field.name = 'vela_seo_metadata[reviews][0][' + entry[0] + ']'; field.style.cssText = 'width:100%;box-sizing:border-box'; label.appendChild(field); row.appendChild(label);
                    });
                    var remove = document.createElement('button'); remove.type = 'button'; remove.className = 'button vela-review-remove'; remove.textContent = '移除此评价'; row.appendChild(remove); reviewRows.appendChild(row); reviewIndex(true);
                });
                reviewRows.addEventListener('click', function (event) { if (event.target.classList.contains('vela-review-remove')) { event.target.closest('.vela-review-row').remove(); reviewIndex(true); } });
                reviewIndex(false);
            }
        });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', ready); else ready();
}());
