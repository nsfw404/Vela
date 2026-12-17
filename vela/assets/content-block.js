/* Native Gutenberg metadata controls, using the editor's save/undo state. */
(function (wp, config) {
  'use strict';
  if (!wp || !config) return;
  const h = wp.element.createElement;
  const C = wp.components;
  const Panel = (wp.editor && wp.editor.PluginDocumentSettingPanel) || wp.editPost.PluginDocumentSettingPanel;
  const MediaUpload = wp.blockEditor.MediaUpload;
  const MediaUploadCheck = wp.blockEditor.MediaUploadCheck;
  const prefix = '_vela_field_';
  function empty(type) {
    if (type === 'gallery' || type === 'specs') return [];
    if (type === 'image' || type === 'file') return 0;
    return type === 'checkbox' ? false : '';
  }
  function MediaField(props) {
    const field = props.field, value = props.value, gallery = field.type === 'gallery';
    const ids = gallery ? value : (value ? [value] : []);
    const media = wp.data.useSelect(function (select) {
      return ids.map(function (id) { return select('core').getMedia(id); });
    }, [JSON.stringify(ids)]);
    return h('div', {className: 'vela-block-media'},
      ids.map(function (id, index) {
        const item = media[index];
        const preview = item && item.media_details && item.media_details.sizes && item.media_details.sizes.thumbnail;
        const isImage = item && (item.media_type === 'image' || (item.mime_type || '').startsWith('image/') || (item.media_details && item.media_details.width));
        return h('div', {key: id, style: {marginBottom: '8px'}},
          isImage ? h('img', {src: preview ? preview.source_url : item.source_url, alt: '', style: {maxWidth: '100%', maxHeight: '100px'}}) : null,
          h('span', {}, item ? item.title.rendered.replace(/<[^>]*>/g, '') : '媒体 #' + id),
          h(C.Button, {variant: 'tertiary', isDestructive: true, onClick: function () { props.onChange(gallery ? ids.filter(function (other) { return other !== id; }) : 0); }}, '移除'));
      }),
      h(MediaUploadCheck, {}, h(MediaUpload, {
        allowedTypes: field.type === 'file' ? undefined : ['image'], multiple: gallery ? 'add' : false, value: value,
        onSelect: function (items) {
          if (!gallery) { props.onChange(items.id); return; }
          const next = Array.from(new Set((Array.isArray(items) ? items : [items]).map(function (item) { return item.id; })));
          if (next.length > 100) { window.alert('图库最多选择 100 张图片。'); return; }
          props.onChange(next);
        },
        render: function (args) { return h(C.Button, {variant: 'secondary', onClick: args.open}, gallery ? '选择图库' : (field.type === 'file' ? '选择文件' : '选择图片')); }
      })));
  }
  function Field(props) {
    const field = props.field, value = props.value;
    const label = field.label + (field.required ? ' *' : '');
    const common = {label: label, help: field.help || undefined, value: value, onChange: props.onChange};
    if (field.type === 'textarea') return h(C.TextareaControl, common);
    if (field.type === 'checkbox') return h(C.ToggleControl, {label: label, help: field.help || undefined, checked: !!value, onChange: props.onChange});
    if (field.type === 'select') return h(C.SelectControl, Object.assign({}, common, {options: [{value: '', label: '请选择'}].concat(Object.entries(field.choices).map(function (entry) { return {value: entry[0], label: entry[1]}; }))}));
    if (field.type === 'specs') return h('div', {style: {marginBottom: '20px'}},
      h('p', {}, h('strong', {}, label)),
      value.map(function (row, index) {
        function change(name, text) { const rows = value.slice(); rows[index] = Object.assign({}, row, {[name]: text}); props.onChange(rows); }
        return h('div', {key: index, style: {borderBottom: '1px solid #ddd', marginBottom: '12px'}},
          h(C.TextControl, {label: '规格名称', value: row.name, onChange: function (text) { change('name', text); }}),
          h(C.TextControl, {label: '规格值', value: row.value, onChange: function (text) { change('value', text); }}),
          h(C.Button, {variant: 'tertiary', isDestructive: true, onClick: function () { props.onChange(value.filter(function (_, i) { return i !== index; })); }}, '移除此规格'));
      }),
      h(C.Button, {variant: 'secondary', disabled: value.length >= 100, onClick: function () { props.onChange(value.concat([{name: '', value: ''}])); }}, '添加规格'),
      field.help ? h('p', {}, field.help) : null);
    if (['image','gallery','file'].includes(field.type)) return h('div', {style: {marginBottom: '20px'}}, h('p', {}, h('strong', {}, label)), h(MediaField, props), field.help ? h('p', {}, field.help) : null);
    return h(C.TextControl, Object.assign({}, common, {type: field.type === 'number' ? 'number' : (field.type === 'url' ? 'url' : 'text'), step: field.type === 'number' ? 'any' : undefined}));
  }
  function Fields() {
    const meta = wp.data.useSelect(function (select) { return select('core/editor').getEditedPostAttribute('meta') || {}; }, []);
    const editPost = wp.data.useDispatch('core/editor').editPost;
    return h(wp.element.Fragment, {}, Object.entries(config.groups).map(function (entry, index) {
      return h(Panel, {key: entry[0], name: 'vela-group-' + index, title: 'Vela · ' + (entry[0] || '基本资料'), initialOpen: true},
        entry[1].map(function (field) {
          const key = prefix + field.key;
          const value = meta[key] === undefined || meta[key] === null || (meta[key] === '' && ['image','file','gallery','specs'].includes(field.type)) ? empty(field.type) : meta[key];
          return h(Field, {key: key, field: field, value: value, onChange: function (next) { editPost({meta: Object.assign({}, meta, {[key]: next})}); }});
        }), h('p', {style: {fontSize: '12px', color: '#666'}}, '随文章或页面一起保存，星号字段在发布时必填。'));
    }));
  }
  wp.plugins.registerPlugin('vela-content-fields', {render: Fields, icon: 'database'});
})(window.wp, window.velaContentFields);
