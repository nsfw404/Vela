(function () {
    'use strict';
    var root = document.getElementById('vela-safe-html-editor');
    if (!root || root.dataset.ready) return;
    var textarea = document.getElementById('vela_raw_html');
    var cssInput = document.getElementById('vela_page_css');
    var jsInput = document.getElementById('vela_page_js');
    var saveButton = document.getElementById('vela-safe-html-save');
    var restoreButton = document.getElementById('vela-safe-html-restore');
    var statusNode = document.getElementById('vela-safe-html-status');
    var sizeNode = document.getElementById('vela-safe-html-size');
    var contractNode = document.getElementById('vela-paste-contract');
    var legacyHidden = document.getElementById('vela_raw_html_b64');
    if (!textarea || !cssInput || !jsInput || !saveButton || !statusNode) return;
    var inputs = [textarea, cssInput, jsInput];
    var editors = new Map();
    var liveSave = document.getElementById('vela-live-save');
    var seoState = document.getElementById('vela-page-seo-state');
    var restoring = false;

    var postId = root.getAttribute('data-post-id');
    var baseHash = root.getAttribute('data-base-hash') || '';
    var revision = root.getAttribute('data-revision') || '';
    var ajaxUrl = root.getAttribute('data-ajax-url') || window.ajaxurl;
    var nonce = '';
    var dirty = false;
    var saving = false;
    var savePromise = null;
    var debounceTimer = null;
    var classicSubmitBypass = false;
    var editRevision = 0;
    var lockKey = 'vela-safe-html-' + postId;
    var chunkBytes = Number(root.dataset.chunkBytes);
    var maxBytes = Number(root.dataset.maxBytes);

    function setStatus(message, color) {
        statusNode.textContent = message;
        statusNode.style.color = color || '#2563eb';
        liveSave.textContent = message;
        liveSave.style.color = statusNode.style.color;
    }
    function updateCodeStatus(result) {
        if (result.status_html) {
            var panel = document.getElementById('vela-page-code-status');
            var opened = panel.querySelector('.vela-recovery[open]');
            panel.innerHTML = result.status_html;
            if (opened && panel.querySelector('.vela-recovery')) panel.querySelector('.vela-recovery').open = true;
        }
        var select = document.getElementById('vela-page-history');
        if (select && result.history) {
            var selected = select.value;
            select.replaceChildren();
            result.history.forEach(function (item) {
                var option = document.createElement('option'); option.value = item.ref; option.textContent = item.label; select.appendChild(option);
            });
            if (result.history.some(function (item) { return item.ref === selected; })) select.value = selected;
            document.getElementById('vela-page-history-restore').disabled = !result.history.length;
        }
    }
    // One readable summary per save; empty means the paste had no document shell.
    function showPasteContract(message) {
        if (!contractNode) return;
        contractNode.textContent = message || '';
        contractNode.hidden = !message;
    }
    function encodeUtf8(value) {
        if (window.TextEncoder) return new TextEncoder().encode(value);
        var encoded = unescape(encodeURIComponent(value));
        var bytes = new Uint8Array(encoded.length);
        for (var i = 0; i < encoded.length; i++) bytes[i] = encoded.charCodeAt(i);
        return bytes;
    }
    function bytesToBase64(bytes) {
        var binary = '';
        var step = 32768;
        for (var i = 0; i < bytes.length; i += step) {
            binary += String.fromCharCode.apply(null, bytes.subarray(i, Math.min(i + step, bytes.length)));
        }
        return btoa(binary);
    }
    function formatBytes(bytes) {
        if (bytes < 1024) return bytes + ' B';
        if (bytes < 1048576) return (bytes / 1024).toFixed(1) + ' KB';
        return (bytes / 1048576).toFixed(2) + ' MB';
    }
    async function sha256(bytes) {
        if (!window.crypto || !window.crypto.subtle) throw new Error('当前浏览器不支持安全校验，请升级 Chrome 后重试。');
        var digest = await window.crypto.subtle.digest('SHA-256', bytes);
        return Array.from(new Uint8Array(digest)).map(function (b) { return b.toString(16).padStart(2, '0'); }).join('');
    }
    async function ajax(action, fields) {
        var body = new FormData();
        body.append('action', action);
        Object.keys(fields || {}).forEach(function (key) { body.append(key, fields[key]); });
        var response = await fetch(ajaxUrl, {
            method: 'POST', credentials: 'same-origin',
            headers: {'X-Requested-With': 'XMLHttpRequest'}, body: body
        });
        var text = await response.text();
        var json;
        if (response.status === 401 || text.trim() === '0' || text.trim() === '-1' || /id=["']loginform["']/i.test(text)) {
            // WordPress answers a logged-out AJAX request with "0"; both are an expired login (401).
            var authError = new Error('登录已失效，请重新登录 WordPress 后重试。');
            authError.status = 401;
            throw authError;
        }
        try { json = JSON.parse(text); }
        catch (error) {
            var responseError = new Error('服务器没有返回有效结果（HTTP ' + response.status + '）。');
            responseError.status = response.status;
            throw responseError;
        }
        if (!response.ok || !json.success) {
            var message = json && json.data && json.data.message ? json.data.message : (json.data || '保存请求失败。');
            var err = new Error(message);
            err.status = response.status;
            err.code = json && json.data ? json.data.code : '';
            throw err;
        }
        return json.data || {};
    }
    async function refreshNonce() {
        var data = await ajax(root.getAttribute('data-refresh-action'), {post_id: postId});
        nonce = data.nonce || '';
        if (!nonce) throw new Error('无法获取新的保存凭证，请重新登录 WordPress。');
        return nonce;
    }
    function lockWordPressSave() {
        try { if (window.wp && wp.data && wp.data.dispatch('core/editor')) wp.data.dispatch('core/editor').lockPostSaving(lockKey); } catch (error) {}
    }
    function unlockWordPressSave() {
        try { if (window.wp && wp.data && wp.data.dispatch('core/editor')) wp.data.dispatch('core/editor').unlockPostSaving(lockKey); } catch (error) {}
    }
    function bundleBytes() {
        return encodeUtf8(JSON.stringify({html:textarea.value, css:cssInput.value, js:jsInput.value}));
    }
    // The native textareas remain the only source for the upload transport.
    function setupCodeTools() {
        var toggle = document.getElementById('vela-highlight');
        var hint = document.getElementById('vela-editor-help');
        var query = document.getElementById('vela-find-code');
        var modes = window.velaPageModes || {};
        var next = 0;
        var start = 0;
        function resetSearch() { next = 0; start = 0; }
        function findNext() {
            var term = query.value;
            if (!term) { query.focus(); return; }
            for (var offset = 0; offset <= inputs.length; offset++) {
                var index = (next + offset) % inputs.length;
                var field = inputs[index];
                var match = field.value.indexOf(term, offset ? 0 : start);
                if (match < 0) continue;
                next = index;
                start = match + term.length;
                var cm = editors.get(field);
                if (cm) {
                    cm.focus();
                    cm.setSelection(cm.posFromIndex(match), cm.posFromIndex(start));
                    cm.scrollIntoView(null, 40);
                } else {
                    field.focus();
                    field.setSelectionRange(match, start);
                }
                hint.textContent = ['HTML','CSS','JavaScript'][index] + ' · 已选中匹配项';
                return;
            }
            hint.textContent = '三段代码中均未找到匹配项';
        }
        query.addEventListener('input', resetSearch);
        query.addEventListener('keydown', function (event) {
            if (event.key === 'Enter' && !event.isComposing) { event.preventDefault(); findNext(); }
        });
        document.getElementById('vela-find-next').addEventListener('click', findNext);
        if (!window.wp || !wp.codeEditor || !inputs.every(function (field) { return modes[field.id]; })) {
            hint.textContent = '使用纯文本编辑，可跨三段代码查找。';
            return;
        }
        function plainText() {
            editors.forEach(function (cm) { cm.toTextArea(); });
            editors.clear();
            toggle.setAttribute('aria-pressed', 'false');
            toggle.textContent = '开启代码高亮';
        }
        toggle.hidden = false;
        toggle.textContent = '开启代码高亮';
        toggle.addEventListener('click', function () {
            if (editors.size) { plainText(); return; }
            try {
                inputs.forEach(function (field) {
                    var settings = modes[field.id];
                    settings.codemirror = Object.assign({}, settings.codemirror, {
                        lint:false, lineWrapping:false, screenReaderLabel:field.labels[0].textContent
                    });
                    var cm = wp.codeEditor.initialize(field, settings).codemirror;
                    editors.set(field, cm);
                    cm.on('change', function () {
                        // WordPress may already have synced the textarea for this change.
                        if (restoring) return;
                        cm.save();
                        markDirty();
                    });
                });
                toggle.setAttribute('aria-pressed', 'true');
                toggle.textContent = '切回纯文本';
            } catch (error) {
                plainText();
                hint.textContent = '高亮加载失败，仍可使用纯文本编辑和查找。';
            }
        });
    }
    function setupPostStatus() {
        var panel = document.getElementById('vela_seo');
        if (panel) {
            seoState.textContent = panel.querySelector('[role="alert"]:not([hidden])')
                ? 'SEO 有错误，请打开 SEO 面板核对。' : 'SEO 已载入，修改后请用 WordPress 保存。';
        }
        var changes = 0;
        function onSeoEdit(event) {
            if (!event.target.closest('#vela_seo .vela-seo-fields')) return;
            changes++;
            seoState.dataset.pending = '1';
            seoState.textContent = 'SEO 已修改，请保存或更新 WordPress 页面。';
        }
        document.addEventListener('input', onSeoEdit);
        document.addEventListener('change', onSeoEdit);
        if (!hasBlockEditor || !wp.data.select || !wp.data.subscribe) return;
        var editor = wp.data.select('core/editor');
        if (!editor || !editor.isSavingPost || !editor.didPostSaveRequestSucceed) return;
        var wasSaving = false;
        var savedChanges = 0;
        wp.data.subscribe(function () {
            if (!root.isConnected || Number(editor.getCurrentPostId()) !== Number(postId)) return;
            var manual = editor.isSavingPost() && !editor.isAutosavingPost();
            if (manual && !wasSaving) savedChanges = changes;
            var finished = wasSaving && !manual;
            wasSaving = manual;
            if (!finished) return;
            var success = editor.didPostSaveRequestSucceed();
            if (savedChanges && changes === savedChanges) {
                seoState.textContent = success ? 'WordPress 已更新，请重开核对 SEO 字段。' : '页面保存未成功，请保留 SEO 修改并重试。';
            }
            if (!success) return;
            var current = editor.getCurrentPost();
            var label = root.querySelector('[data-vela-post-status]');
            var warning = root.querySelector('[data-vela-new-page]');
            if (label && current && current.status) {
                var labels = {publish:'已发布', draft:'草稿', pending:'待审', private:'私密', future:'定时发布'};
                label.textContent = current.password ? '密码保护' : (labels[current.status] || current.status);
                if (warning && current.status !== 'auto-draft') warning.hidden = true;
            }
        });
    }
    async function safeSave() {
        if (restoring) return false;
        if (saving && savePromise) return savePromise;
        window.clearTimeout(debounceTimer);
        saving = true;
        saveButton.disabled = true;
        lockWordPressSave();
        var saveRevision = editRevision;
        savePromise = (async function () {
            try {
                var bytes = bundleBytes();
                sizeNode.textContent = '代码大小：' + formatBytes(bytes.length);
                if (bytes.length > maxBytes) throw new Error('页面代码超过 12 MB 安全上限，未覆盖原页面。');
                setStatus('正在获取新的保存凭证…', '#2563eb');
                await refreshNonce();
                var inputHash = await sha256(bytes);
                var total = Math.max(1, Math.ceil(bytes.length / chunkBytes));
                var init = await ajax('vela_safe_html_init', {
                    post_id: postId, nonce: nonce, base_hash: baseHash,
                    base_revision: revision, payload_type: 'bundle-v1',
                    input_hash: inputHash, expected_bytes: bytes.length, total_chunks: total
                });
                var uploadId = init.upload_id;
                for (var index = 0; index < total; index++) {
                    var start = index * chunkBytes;
                    var end = Math.min(start + chunkBytes, bytes.length);
                    setStatus('正在上传页面代码 ' + (index + 1) + '/' + total + '…', '#2563eb');
                    await ajax('vela_safe_html_chunk', {
                        post_id: postId, nonce: nonce, upload_id: uploadId,
                        chunk_index: index, chunk: bytesToBase64(bytes.subarray(start, end))
                    });
                }
                setStatus('正在校验并写入数据库…', '#2563eb');
                var committed = await ajax('vela_safe_html_commit', {
                    post_id: postId, nonce: nonce, upload_id: uploadId
                });
                baseHash = committed.stored_hash || inputHash;
                revision = committed.revision;
                root.setAttribute('data-revision', revision);
                root.setAttribute('data-base-hash', baseHash);
                if (legacyHidden) legacyHidden.value = '';
                showPasteContract(committed.paste_contract || '');
                updateCodeStatus(committed);
                if (editRevision === saveRevision) {
                    dirty = false;
                    setStatus('代码草稿已保存，正式页面未改变', '#008a20');
                    sizeNode.textContent = '已保存：' + formatBytes(parseInt(committed.stored_bytes || bytes.length, 10));
                    unlockWordPressSave();
                } else {
                    dirty = true;
                    lockWordPressSave();
                    setStatus('检测到上传期间的新修改，正在继续保存…', '#b45309');
                    window.clearTimeout(debounceTimer);
                    debounceTimer = window.setTimeout(function () { if (dirty) safeSave(); }, 80);
                }
                return true;
            } catch (error) {
                dirty = true;
                lockWordPressSave();
                if (error.code === 'conflict') setStatus('保存已停止：该页面已在其他窗口更新，请先复制当前代码再刷新页面', '#b32d2e');
                else if (error.status === 401) setStatus('登录已失效，请重新登录 WordPress 后再试', '#b32d2e');
                else if (error.status === 403) setStatus(error.message || '当前账号没有保存完整页面代码的权限。', '#b32d2e');
                else setStatus('保存失败：' + error.message, '#b32d2e');
                return false;
            } finally {
                saving = false;
                saveButton.disabled = false;
                savePromise = null;
            }
        })();
        return savePromise;
    }
    function markDirty() {
        if (restoring) return;
        editRevision++;
        dirty = true;
        lockWordPressSave();
        sizeNode.textContent = '等待保存';
        setStatus('页面代码有未保存修改，正在准备安全保存…', '#b45309');
        window.clearTimeout(debounceTimer);
        debounceTimer = window.setTimeout(safeSave, 1400);
    }
    textarea.addEventListener('input', markDirty);
    cssInput.addEventListener('input', markDirty);
    jsInput.addEventListener('input', markDirty);
    saveButton.addEventListener('click', safeSave);
    var confirmation = document.getElementById('vela-code-confirmation');
    var confirmationMessage = document.getElementById('vela-code-confirmation-message');
    var confirmationAccept = document.getElementById('vela-code-confirm-accept');
    var confirmationCancel = document.getElementById('vela-code-confirm-cancel');
    var pendingConfirmation = null;
    function finishConfirmation(accepted) {
        var pending = pendingConfirmation;
        pendingConfirmation = null;
        confirmation.hidden = true;
        if (!pending) return;
        if (pending.focus && pending.focus.isConnected) pending.focus.focus();
        if (!accepted) return;
        if (editRevision !== pending.editRevision || revision !== pending.revision) {
            setStatus('确认期间代码有新修改，请核对后重新操作', '#b45309'); return;
        }
        pending.run();
    }
    function confirmCode(message, run) {
        if (operation) return;
        if (pendingConfirmation) { confirmationCancel.focus(); return; }
        pendingConfirmation = {run:run, editRevision:editRevision, revision:revision, focus:document.activeElement};
        confirmationMessage.textContent = message;
        confirmation.hidden = false;
        // Safe keyboard default; Escape cancels without sending a request.
        confirmationCancel.focus();
    }
    confirmationCancel.addEventListener('click', function () { finishConfirmation(false); });
    confirmationAccept.addEventListener('click', function () { finishConfirmation(true); });
    confirmation.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') { event.preventDefault(); finishConfirmation(false); }
    });
    if (restoreButton) restoreButton.addEventListener('click', async function () {
        confirmCode('将旧版备份载入草稿？当前草稿会被替换，正式页面保持当前版本。', function () { codeAction('vela_safe_html_restore'); });
    });
    var operation = false;
    function setRestoring(enabled) {
        restoring = enabled;
        saveButton.disabled = enabled;
        inputs.forEach(function (field) {
            field.readOnly = enabled;
            if (editors.has(field)) editors.get(field).setOption('readOnly', enabled);
        });
        document.getElementById('vela-highlight').disabled = enabled;
    }
    function showRestoredDraft(result) {
        if (!result.restored || typeof result.restored.html !== 'string' || !result.stored_hash) {
            throw new Error('请保留当前输入并重新打开页面，核对已载入的草稿。');
        }
        baseHash = result.stored_hash;
        root.dataset.baseHash = baseHash;
        inputs.forEach(function (field, index) {
            var value = result.restored[['html','css','js'][index]] || '';
            field.value = value;
            var cm = editors.get(field);
            if (cm) { cm.setValue(value); cm.clearHistory(); }
        });
        editRevision++;
        dirty = false;
        unlockWordPressSave();
        sizeNode.textContent = '代码大小：' + formatBytes(bundleBytes().length);
        showPasteContract('');
        setStatus('已载入代码草稿，请预览后再发布。WordPress 正文和 SEO 保持不变。', '#008a20');
    }
    async function codeAction(action, fields) {
        if (operation || pendingConfirmation) return;
        operation = true;
        var previewWindow = action === 'vela_safe_html_preview' ? window.open('', '_blank') : null;
        window.clearTimeout(debounceTimer);
        try {
            if ((dirty || saving) && (!await safeSave() || dirty)) {
                if (previewWindow) previewWindow.close();
                return;
            }
            var requestedRevision = editRevision;
            if (action === 'vela_safe_html_restore') setRestoring(true);
            await refreshNonce();
            if (editRevision !== requestedRevision || dirty || saving) throw new Error('检测到新的编辑内容，请等待草稿保存后重试。');
            var sentRevision = revision;
            var result = await ajax(action, Object.assign({post_id:postId, nonce:nonce, base_revision:revision}, fields || {}));
            if (action === 'vela_safe_html_preview' && (editRevision !== requestedRevision || dirty || saving)) {
                throw new Error('预览期间页面代码已修改，请等待保存完成后重新预览。');
            }
            if (revision !== sentRevision) throw new Error('操作期间草稿版本已更新，请核对最新状态。');
            if (result.revision) { revision = result.revision; root.setAttribute('data-revision', revision); }
            updateCodeStatus(result);
            if (previewWindow) { previewWindow.opener = null; previewWindow.location.href = result.url; }
            else if (action === 'vela_safe_html_preview') setStatus('草稿已保存，请允许浏览器弹窗后重试预览', '#b45309');
            else if (action === 'vela_safe_html_restore') {
                if (editRevision === requestedRevision) showRestoredDraft(result);
                else setStatus('所选版本已载入草稿；编辑框有新修改，请保留修改后重新载入', '#b45309');
            }
            else {
                setStatus(dirty ? '已发布保存的版本；编辑框中还有新修改' : '页面代码已发布', '#008a20');
            }
        } catch (error) { if (previewWindow) previewWindow.close(); setStatus(error.message, '#b32d2e'); }
        finally {
            if (restoring) setRestoring(false);
            operation = false;
        }
    }
    document.getElementById('vela-safe-html-preview').addEventListener('click', function () { codeAction('vela_safe_html_preview'); });
    var unifiedPreview = document.getElementById('vela-page-unified-preview');
    if (unifiedPreview) unifiedPreview.addEventListener('click', function () {
        codeAction('vela_safe_html_preview', {unified:'1', sample_id:document.getElementById('vela-page-sample').value});
    });
    var publishButton = document.getElementById('vela-safe-html-publish');
    if (publishButton) publishButton.addEventListener('click', async function () {
        if (operation || pendingConfirmation) return;
        if ((dirty || saving) && (!await safeSave() || dirty)) return;
        var info = root.querySelector('[data-vela-draft-ref]');
        if (!info || !info.dataset.velaDraftRef) {
            setStatus('尚无独立代码草稿，请先编辑并保存。', '#b45309');
            return;
        }
        var message = '发布本页草稿 ' + info.dataset.velaDraftRef + ' 的 HTML、CSS 和 JavaScript？';
        if (info.dataset.velaEmpty === '1') message += '正式 HTML 将为空，页面改用 WordPress 正文。';
        confirmCode(message + '页面公开状态、SEO 与共享模板保持不变。', function () { codeAction('vela_safe_html_publish'); });
    });
    var historyRestoreButton = document.getElementById('vela-page-history-restore');
    if (historyRestoreButton) historyRestoreButton.addEventListener('click', function () {
        var snapshot = document.getElementById('vela-page-history').value;
        if (!snapshot) return;
        confirmCode('将版本 ' + snapshot.slice(0, 8) + ' 载入草稿？当前代码草稿会被替换，正式页面保持当前版本。', function () { codeAction('vela_safe_html_restore', {snapshot:snapshot}); });
    });
    var form = document.getElementById('post');
    var hasBlockEditor = !!(window.wp && wp.data && wp.data.dispatch && wp.data.dispatch('core/editor'));
    if (form && !hasBlockEditor) {
        form.addEventListener('submit', function (event) {
            if (classicSubmitBypass || (!dirty && !saving)) return;
            event.preventDefault();
            event.stopImmediatePropagation();
            window.clearTimeout(debounceTimer);
            var submitter = event.submitter;
            safeSave().then(function (ok) {
                if (!ok || dirty || saving) return;
                classicSubmitBypass = true;
                if (form.requestSubmit) form.requestSubmit(submitter || undefined);
                else form.submit();
                classicSubmitBypass = false;
            });
        }, true);
    }
    window.addEventListener('beforeunload', function (event) {
        if (!dirty && !saving && !restoring) return;
        event.preventDefault();
        event.returnValue = '';
    });
    sizeNode.textContent = '代码大小：' + formatBytes(bundleBytes().length);
    root.dataset.ready = '1';
    setStatus('代码已载入');
    setupCodeTools();
    setupPostStatus();
})();
