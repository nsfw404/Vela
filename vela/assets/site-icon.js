(function () {
    'use strict';

    var form = document.getElementById('vela-site-icon-form');
    if (!form) return;
    var input = form.querySelector('[data-icon-input]');
    var select = form.querySelector('[data-icon-select]');
    var remove = form.querySelector('[data-icon-remove]');
    var status = form.querySelector('[data-icon-status]');
    var images = form.querySelectorAll('[data-icon-image]');
    var placeholders = form.querySelectorAll('[data-icon-placeholder]');
    var saved = input.value;
    var frame;

    function show(id, url) {
        input.value = String(id);
        images.forEach(function (image) {
            if (url) image.src = url;
            else image.removeAttribute('src');
            image.hidden = !url;
        });
        placeholders.forEach(function (placeholder) { placeholder.hidden = !!url; });
        remove.hidden = !id;
        select.textContent = id ? '更换图标' : '选择图标';
        status.textContent = id ? '图标已选择，点击「保存站点图标」后生效。' : '图标已移除，点击「保存站点图标」后生效。';
    }

    select.addEventListener('click', function () {
        if (!window.wp || !window.wp.media) {
            status.textContent = '媒体库尚未加载，请刷新后重试。';
            return;
        }
        if (!frame) {
            frame = window.wp.media({
                title: '选择站点图标（至少 512 × 512 像素的正方形图片）',
                button: {text: '使用此图标'},
                library: {type: 'image'},
                multiple: false
            });
            frame.on('select', function () {
                var selected = frame.state().get('selection').first();
                if (!selected) return;
                var image = selected.toJSON();
                if (image.type !== 'image' || !image.url || !image.id) {
                    status.textContent = '请选择有效的图片。';
                    return;
                }
                if (Number(image.width) < 512 || Number(image.height) !== Number(image.width) || !Number(image.width)) {
                    status.textContent = '请选择至少 512 × 512 像素的正方形图片，先在媒体库裁剪或更换图片。';
                    return;
                }
                show(image.id, (image.sizes && image.sizes.thumbnail ? image.sizes.thumbnail.url : '') || image.url);
            });
            frame.on('open', function () {
                var selection = frame.state().get('selection');
                selection.reset();
                if (Number(input.value)) {
                    var current = window.wp.media.attachment(Number(input.value));
                    current.fetch();
                    selection.add(current);
                }
            });
        }
        frame.open();
    });

    remove.addEventListener('click', function () { show(0, ''); });
    form.addEventListener('submit', function () { saved = input.value; });
    window.addEventListener('beforeunload', function (event) {
        if (input.value !== saved) { event.preventDefault(); event.returnValue = ''; }
    });
})();
