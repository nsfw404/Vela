(function () {
    'use strict';
    function plain(text) {
        return String(text || '').replace(/<(script|style)\b[^>]*>[\s\S]*?<\/\1\s*>/gi, '')
            .replace(/<!--[\s\S]*?-->/g, '').replace(/<[^>]*>/g, '').replace(/\[[^\]]*\]/g, '')
            .replace(/&(?:amp|lt|gt|quot|apos|nbsp);/g, function (entity) { return {'&amp;':'&','&lt;':'<','&gt;':'>','&quot;':'"','&apos;':"'",'&nbsp;':' '}[entity]; })
            .replace(/\s+/g, ' ').trim();
    }
    function edited(name) {
        try {
            var data = window.wp && window.wp.data;
            var editor = data && data.select('core/editor');
            if (editor && typeof editor.getEditedPostAttribute === 'function') return editor.getEditedPostAttribute(name);
        } catch (error) { /* Classic editor has no core/editor store. */ }
        return undefined;
    }
    function update() {
        document.querySelectorAll('.vela-seo-preview').forEach(function (preview) {
            var fields = preview.closest('.vela-seo-fields');
            if (!fields) return;
            var titleInput = fields.querySelector('[name="vela_seo_metadata[title]"]');
            var descriptionInput = fields.querySelector('[name="vela_seo_metadata[description]"]');
            var mainTitle = document.querySelector('#title');
            var excerpt = document.querySelector('#excerpt');
            var content = document.querySelector('#content');
            var nativeTitle = edited('title');
            var nativeExcerpt = edited('excerpt');
            var nativeContent = edited('content');
            if (nativeTitle === undefined) nativeTitle = mainTitle ? mainTitle.value : preview.dataset.title;
            if (nativeExcerpt === undefined) nativeExcerpt = excerpt ? excerpt.value : '';
            if (nativeContent === undefined) nativeContent = content ? content.value : preview.dataset.description;
            var excerptText = Array.from(plain(nativeExcerpt || nativeContent)).slice(0, 160).join('');
            function template(pattern) { return String(pattern || '').replace(/\{(title|site|excerpt|type)\}/g, function (match, key) { return {title:plain(nativeTitle),site:preview.dataset.site,excerpt:excerptText,type:preview.dataset.type || ''}[key]; }).trim(); }
            var title = plain(titleInput && titleInput.value) || template(preview.dataset.titleTemplate) || (plain(nativeTitle) + ' – ' + preview.dataset.site);
            var description = plain(descriptionInput && descriptionInput.value) || template(preview.dataset.descriptionTemplate) || excerptText;
            preview.querySelector('.vela-seo-preview-title').textContent = title;
            preview.querySelector('.vela-seo-preview-description').textContent = description || '当前没有可用的描述，请填写 Meta Description。';
            preview.querySelector('.vela-seo-preview-url').textContent = preview.dataset.url;
            var titleCount = Array.from(title).length;
            var descriptionCount = Array.from(description).length;
            var hints = [];
            if (titleCount > 60) hints.push('标题较长，可能被截断');
            if (descriptionCount > 160) hints.push('描述较长，可能被截断');
            if (descriptionCount > 0 && descriptionCount < 30) hints.push('描述较短，可补充页面重点');
            preview.querySelector('.vela-seo-preview-counts').textContent = '标题 ' + titleCount + ' 字符 · 描述 ' + descriptionCount + ' 字符' + (hints.length ? '；' + hints.join('；') : '');
        });
    }
    function ready() {
        update();
        if (window.wp && window.wp.data && typeof window.wp.data.subscribe === 'function') window.wp.data.subscribe(update);
    }
    document.addEventListener('input', update, true);
    document.addEventListener('change', update, true);
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', ready);
    else ready();
}());
