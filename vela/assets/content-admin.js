/* Content configuration and native WordPress media selection. */
(function () {
  'use strict';
  const form = document.getElementById('vela-content-form');
  const fields = document.getElementById('vela-field-definitions');
  const fieldTemplate = document.getElementById('vela-field-template');
  let dirty = false;
  let nextField = fields ? Number(fields.dataset.nextIndex) : 0;
  function refreshFields() {
    if (!fields) return;
    const output = document.getElementById('vela-field-variables');
    output.replaceChildren();
    fields.querySelectorAll('[data-field-definition]').forEach(function (row) {
      const label = row.querySelector('[data-field-label]').value;
      const key = row.querySelector('[data-field-key]').value;
      const type = row.querySelector('[data-field-type]').value;
      row.querySelector('[data-field-title]').textContent = label || '新字段';
      row.querySelector('.vela-field-choices').hidden = type !== 'select';
      if (!/^[a-z][a-z0-9_]{0,39}$/.test(key)) return;
      const names = ['field_' + key];
      if (type === 'image' || type === 'file') names.push('field_' + key + '_html');
      if (type === 'select') names.push('field_' + key + '_value');
      names.forEach(function (name) {
        const code = document.createElement('code'); code.textContent = '{{' + name + '}}'; output.append(code);
      });
    });
    if (output.childNodes.length) output.prepend(document.createTextNode('自定义字段（详情 / 卡片）：'));
    const help = document.createElement('p');
    help.textContent = '图片和文件字段输出 URL，_html 输出图片或下载链接；图库和规格表直接输出 HTML。开关配合 {{#if field_标识}}…{{/if}} 使用。';
    output.append(help);
  }
  if (form) {
    form.addEventListener('input', function () { dirty = true; refreshFields(); });
    form.addEventListener('change', function () { dirty = true; refreshFields(); });
    form.addEventListener('submit', function () { dirty = false; });
    window.addEventListener('beforeunload', function (event) { if (dirty) { event.preventDefault(); event.returnValue = ''; } });
    refreshFields();
  }
  document.addEventListener('click', function (event) {
    const target = event.target.closest('button');
    if (!target) return;
    if (target.matches('[data-add-field]')) {
      if (fields.children.length >= 40) { window.alert('每种内容最多添加 40 个字段。'); return; }
      fields.insertAdjacentHTML('beforeend', fieldTemplate.innerHTML.replace(/__INDEX__/g, String(nextField++)));
      dirty = true; refreshFields(); fields.lastElementChild.querySelector('[data-field-label]').focus();
    } else if (target.matches('[data-remove-field]')) {
      target.closest('[data-field-definition]').remove(); dirty = true; refreshFields();
    } else if (target.matches('[data-field-up],[data-field-down]')) {
      const row = target.closest('[data-field-definition]');
      if (target.matches('[data-field-up]') && row.previousElementSibling) row.previousElementSibling.before(row);
      if (target.matches('[data-field-down]') && row.nextElementSibling) row.nextElementSibling.after(row);
      dirty = true;
    } else if (target.matches('[data-remove-spec]')) {
      target.closest('.vela-spec-row').remove();
    } else if (target.matches('[data-add-spec]')) {
      const editor = target.closest('.vela-spec-editor'); const rows = editor.querySelector('[data-spec-rows]');
      if (rows.children.length >= 100) { window.alert('规格表最多添加 100 行。'); return; }
      // Never reuse an index after removing a row.
      if (!editor.dataset.nextIndex) {
        let max = -1;
        rows.querySelectorAll('input').forEach(function (input) { const match = input.name.match(/\[(\d+)\]\[(?:name|value)\]$/); if (match) max = Math.max(max, Number(match[1])); });
        editor.dataset.nextIndex = String(max + 1);
      }
      const index = Number(editor.dataset.nextIndex); editor.dataset.nextIndex = String(index + 1);
      rows.insertAdjacentHTML('beforeend', editor.querySelector('template').innerHTML.replace(/__INDEX__/g, String(index)));
      rows.lastElementChild.querySelector('input').focus();
    } else if (target.matches('[data-remove-media]')) {
      target.closest('.vela-media-item').remove();
    } else if (target.matches('[data-select-media]')) {
      const container = target.closest('.vela-media-field'); const kind = container.dataset.mediaKind;
      if (!window.wp || !window.wp.media) { window.alert('媒体库尚未加载，请刷新后重试。'); return; }
      const options = { title: kind === 'file' ? '选择文件' : '选择图片', button: { text: '使用所选文件' }, multiple: kind === 'gallery' };
      if (kind !== 'file') options.library = { type: 'image' };
      const frame = window.wp.media(options);
      frame.on('select', function () {
        const items = frame.state().get('selection').toJSON(); const preview = container.querySelector('[data-media-preview]');
        const existing = new Set(Array.from(preview.querySelectorAll('[data-attachment-id]')).map(function (item) { return Number(item.dataset.attachmentId); }));
        if (kind === 'gallery' && existing.size + items.filter(function (item) { return !existing.has(item.id); }).length > 100) { window.alert('图库最多选择 100 张图片。'); return; }
        if (kind !== 'gallery') preview.replaceChildren();
        items.forEach(function (item) {
          if (kind === 'gallery' && existing.has(item.id)) return;
          const row = document.createElement('div'); row.className = 'vela-media-item'; row.dataset.attachmentId = String(item.id);
          if (kind !== 'file') {
            const img = document.createElement('img'); img.src = item.sizes && item.sizes.thumbnail ? item.sizes.thumbnail.url : item.url; img.alt = item.alt || ''; row.append(img);
          }
          const label = document.createElement('span'); label.textContent = item.title || item.filename; row.append(label);
          const remove = document.createElement('button'); remove.type = 'button'; remove.dataset.removeMedia = ''; remove.textContent = '×'; remove.setAttribute('aria-label','移除此文件'); row.append(remove);
          const input = document.createElement('input'); input.type = 'hidden'; input.name = container.dataset.inputName + (kind === 'gallery' ? '[]' : ''); input.value = String(item.id); row.append(input);
          preview.append(row); existing.add(item.id);
        });
      });
      frame.open();
    }
  });
}());
