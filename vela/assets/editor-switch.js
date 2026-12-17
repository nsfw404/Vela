/* Save a document's editor choice separately; unsaved content must remain in its editor. */
(function (config, wp) {
  'use strict';
  if (!config) return;
  var classicDirty = false;
  var form = document.getElementById('post');
  if (form) {
    ['input', 'change'].forEach(function (eventName) {
      form.addEventListener(eventName, function (event) {
        if (!event.target.closest('#vela-editor-switch-control')) classicDirty = true;
      });
    });
  }
  function hasUnsavedContent() {
    if (config.block && wp && wp.data) {
      var editor = wp.data.select('core/editor');
      return editor.isEditedPostDirty() || editor.isSavingPost() || editor.isPostSavingLocked();
    }
    if (classicDirty) return true;
    if (window.tinymce && window.tinymce.get('content') && window.tinymce.get('content').isDirty()) return true;
    return false;
  }
  async function switchEditor(mode) {
    if (hasUnsavedContent()) throw new Error('当前内容有未保存的修改，请先点击保存草稿或更新，再切换编辑器。');
    var fields = new FormData();
    fields.append('action', 'vela_editor_switch');
    fields.append('post_id', config.postId);
    fields.append('nonce', config.nonce);
    fields.append('editor_mode', mode);
    var response = await fetch(config.ajaxUrl, {method:'POST', credentials:'same-origin', body:fields});
    var result;
    try { result = await response.json(); }
    catch (error) { throw new Error('未收到有效保存结果，请刷新编辑页后重试。'); }
    if (!response.ok || !result.success) throw new Error(result.data && result.data.message || '编辑器切换失败。');
    if (hasUnsavedContent()) throw new Error('编辑器选择已保存，但检测到新的正文修改。请先保存内容，再刷新编辑页。');
    window.location.assign(result.data.editUrl);
  }
  if (config.block && wp && wp.plugins) {
    var h = wp.element.createElement;
    var Panel = (wp.editor && wp.editor.PluginDocumentSettingPanel) || wp.editPost.PluginDocumentSettingPanel;
    function EditorSwitch() {
      var modeState = wp.element.useState(config.mode), mode = modeState[0], setMode = modeState[1];
      var busyState = wp.element.useState(false), busy = busyState[0], setBusy = busyState[1];
      var statusState = wp.element.useState(''), status = statusState[0], setStatus = statusState[1];
      return h(Panel, {name:'vela-editor-switch', title:'Vela · 编辑器切换', initialOpen:true},
        h(wp.components.SelectControl, {label:'当前内容的编辑器', value:mode, onChange:setMode,
          options:Object.keys(config.modes).map(function (key) {return {value:key,label:config.modes[key],disabled:key==='block'&&!config.blockAvailable};})}),
        h('p', {}, '仅应用于当前内容。请先保存修改，再切换；页面 HTML 和自定义字段保留。'),
        h(wp.components.Button, {variant:'secondary', disabled:busy, onClick:async function () {
          setBusy(true); setStatus('正在切换…');
          try { await switchEditor(mode); } catch (error) { setStatus(error.message); setBusy(false); }
        }}, busy ? '正在切换…' : '切换编辑器'),
        h('p', {role:'status', 'aria-live':'polite'}, status));
    }
    wp.plugins.registerPlugin('vela-editor-switch', {render:EditorSwitch, icon:'edit'});
  } else {
    var select = document.getElementById('vela-document-editor');
    var button = document.getElementById('vela-document-editor-apply');
    var status = document.getElementById('vela-document-editor-status');
    if (!select || !button || !status) return;
    button.addEventListener('click', async function () {
      button.disabled = true; status.textContent = '正在切换…';
      try { await switchEditor(select.value); }
      catch (error) { status.textContent = error.message; button.disabled = false; }
    });
  }
})(window.velaEditorSwitch, window.wp);
