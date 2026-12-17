<?php
if (!defined('ABSPATH')) exit;

trait Vela_Inquiry_Admin_Settings_Script {
    private function settings_script(array $ai, $selected_mail_provider = 'default', array $mail_profiles = []) {
        $stored = $this->inquiry_settings();
        $config = ['url'=>admin_url('admin-ajax.php'), 'nonce'=>wp_create_nonce('vela_models'), 'provider'=>$ai['provider'], 'base_url'=>$ai['base_url'], 'mailSelected'=>Vela_Inquiry_Mail_Settings::selected($stored), 'mailProfiles'=>$mail_profiles, 'mailProviders'=>Vela_Inquiry_Mail_Settings::providers(), 'mailQuick'=>Vela_Inquiry_Mail_OAuth::quick_availability($stored), 'connectUrl'=>admin_url('admin-post.php'), 'connectNonce'=>wp_create_nonce('vela_mail_connect')];
        ?>
        <script>
        (() => {
            const config = <?php echo wp_json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
            <?php $this->settings_navigation_script(); ?>
            <?php $this->settings_mail_script($selected_mail_provider); ?>
            <?php $this->settings_models_script(); ?>
        })();
        </script>
        <?php
    }

    private function settings_navigation_script() {
        ?>
            const form = document.getElementById('ss-inquiry-settings-form');
            const layout = document.getElementById('ss-settings-layout');
            const navigation = layout.querySelector('.ss-settings-nav');
            const tabs = Array.from(navigation.querySelectorAll('[data-setting-target]'));
            const panels = Array.from(layout.querySelectorAll('.ss-settings-panel'));
            const save = layout.querySelector('.ss-settings-save');
            const storageKey = 'vela-inquiry-setting';
            function activateSetting(key, focus = false) {
                if (!tabs.some(tab => tab.dataset.settingTarget === key)) key = 'mail';
                tabs.forEach(tab => {
                    const active = tab.dataset.settingTarget === key;
                    tab.setAttribute('aria-selected', String(active));
                    tab.tabIndex = active ? 0 : -1;
                    if (active && focus) tab.focus();
                });
                panels.forEach(panel => { panel.hidden = panel.id !== 'ss-setting-' + key; });
                save.hidden = key === 'tests';
                try { sessionStorage.setItem(storageKey, key); } catch (_) {}
                history.replaceState(null, '', '#ss-setting-' + key);
            }
            panels.forEach(panel => {
                panel.setAttribute('role', 'tabpanel');
                panel.setAttribute('aria-labelledby', panel.id.replace('ss-setting-', 'ss-setting-tab-'));
                panel.tabIndex = 0;
            });
            tabs.forEach((tab, index) => {
                tab.addEventListener('click', () => activateSetting(tab.dataset.settingTarget));
                tab.addEventListener('keydown', event => {
                    if (event.altKey || event.ctrlKey || event.metaKey) return;
                    let next;
                    if (event.key === 'ArrowDown' || event.key === 'ArrowRight') next = (index + 1) % tabs.length;
                    if (event.key === 'ArrowUp' || event.key === 'ArrowLeft') next = (index + tabs.length - 1) % tabs.length;
                    if (event.key === 'Home') next = 0;
                    if (event.key === 'End') next = tabs.length - 1;
                    if (next !== undefined) { event.preventDefault(); activateSetting(tabs[next].dataset.settingTarget, true); }
                });
            });
        <?php
    }

    private function settings_mail_script($selected_mail_provider) {
        require __DIR__ . '/view-settings-mail-script.php';
    }

    private function settings_models_script() {
        ?>
            const fetchButton = document.getElementById('ss-fetch-models');
            const feedback = document.getElementById('ss-model-feedback');
            const search = document.getElementById('ss-model-search');
            const list = document.getElementById('ss-model-list');
            const model = document.getElementById('ss-model-id');
            const results = document.getElementById('ss-model-results');
            let models = [];
            const normalize = value => value.trim().replace(/\/+$/, '').replace(/([^:])\/{2,}/g, '$1/');
            const connectionChanged = () => form.elements.provider.value !== config.provider || normalize(form.elements.base_url.value) !== normalize(config.base_url) || form.elements.api_key.value !== '';
            const render = () => {
                const query = search.value.toLowerCase().trim(); list.replaceChildren();
                const filtered = models.filter(item => (item.id + ' ' + item.name).toLowerCase().includes(query));
                filtered.forEach(item => { const option = document.createElement('option'); option.value = item.id; option.textContent = item.name === item.id ? item.id : item.name + ' · ' + item.id; option.selected = item.id === model.value; list.append(option); });
                if (!filtered.length) { const option = document.createElement('option'); option.textContent = '没有匹配的模型'; option.disabled = true; list.append(option); }
                // A fetched list must never silently replace the currently saved model.
                if (!filtered.some(item => item.id === model.value)) list.selectedIndex = -1;
            };
            search.addEventListener('input', render);
            list.addEventListener('change', () => {
                if (!list.value || connectionChanged()) return;
                model.value = list.value; model.dispatchEvent(new Event('input', {bubbles:true}));
                feedback.textContent = '已选择 ' + list.value + '，保存设置后生效。';
            });
            ['provider','base_url','api_key'].forEach(name => form.elements[name].addEventListener('input', () => {
                if (connectionChanged()) { models = []; results.hidden = true; feedback.textContent = '连接已修改，请先保存设置，再拉取模型。'; }
            }));
            fetchButton.addEventListener('click', async () => {
                if (connectionChanged()) { feedback.textContent = '请先保存协议、Base URL 和 API Key，再拉取模型。'; feedback.dataset.state = 'error'; return; }
                fetchButton.disabled = true; fetchButton.textContent = '正在拉取…';
                feedback.dataset.state = ''; feedback.textContent = '正在连接已保存的模型接口…';
                const controller = new AbortController(); const timer = setTimeout(() => controller.abort(), 45000);
                try {
                    const body = new URLSearchParams({action:'vela_models', nonce:config.nonce});
                    const response = await fetch(config.url, {method:'POST', credentials:'same-origin', body, signal:controller.signal});
                    const data = await response.json();
                    if (!data.success) throw new Error(data.data?.message || '拉取失败，请刷新页面后重试。');
                    if (connectionChanged()) throw new Error('连接已修改，请先保存设置后重新拉取。');
                    models = data.data.models; search.value = ''; render(); results.hidden = false;
                    feedback.textContent = '已获取 ' + models.length + ' 个模型' + (data.data.complete ? '，请选择所需模型。' : '（部分列表），仍可手动填写其他模型 ID。');
                    feedback.dataset.state = 'success';
                } catch (error) { feedback.textContent = error.name === 'AbortError' ? '请求超时，请稍后重试。' : (error instanceof SyntaxError ? '服务器响应异常，请刷新页面后重试。' : error.message); feedback.dataset.state = 'error'; }
                finally { clearTimeout(timer); fetchButton.disabled = false; fetchButton.textContent = '重新拉取模型'; }
            });
        <?php
    }

}
