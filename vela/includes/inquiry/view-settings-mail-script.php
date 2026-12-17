<?php
if (!defined('ABSPATH')) exit;
        ?>
            const mailProviderInput = form.elements.mail_provider_choice;
            const mailTransportInput = document.getElementById('ss-mail-transport');
            const apiProviderInput = document.getElementById('ss-api-provider');
            const apiFields = document.getElementById('ss-mail-api-fields');
            const smtpFields = document.getElementById('ss-mail-smtp-fields');
            const providerDescription = document.getElementById('ss-mail-provider-description');
            const providerCards = Array.from(document.querySelectorAll('.ss-mail-provider-card'));
            const smtpPort = form.elements.smtp_port;
            const smtpSecure = form.elements.smtp_secure;
            const mailNames = ['mail_api_key','api_secret','api_endpoint','api_domain','api_region','api_channel','oauth_client_id','oauth_client_secret','oauth_tenant','smtp_host','smtp_port','smtp_secure','smtp_username','smtp_password','from_email'];
            const mailDefaults = {api_region:'us',oauth_tenant:'common',smtp_port:587,smtp_secure:'tls'};
            const mailRegions = {
                mailgun: {us:'美国',eu:'欧洲'},
                sparkpost: {us:'美国',eu:'欧洲'},
                // SES API regions: https://docs.aws.amazon.com/general/latest/gr/ses.html (2026-11-17).
                amazon_ses: {
                    'us-east-1':'美国东部（弗吉尼亚北部）','us-east-2':'美国东部（俄亥俄）',
                    'us-west-1':'美国西部（加利福尼亚北部）','us-west-2':'美国西部（俄勒冈）',
                    'af-south-1':'非洲（开普敦）',
                    'ap-south-1':'亚太（孟买）','ap-south-2':'亚太（海得拉巴）',
                    'ap-northeast-1':'亚太（东京）','ap-northeast-2':'亚太（首尔）','ap-northeast-3':'亚太（大阪）',
                    'ap-southeast-1':'亚太（新加坡）','ap-southeast-2':'亚太（悉尼）','ap-southeast-3':'亚太（雅加达）',
                    'ap-southeast-4':'亚太（墨尔本）','ap-southeast-5':'亚太（马来西亚）',
                    'ap-southeast-6':'亚太（新西兰）','ap-southeast-7':'亚太（泰国）','ap-east-2':'亚太（台北）',
                    'ca-central-1':'加拿大（中部）','ca-west-1':'加拿大西部（卡尔加里）',
                    'eu-central-1':'欧洲（法兰克福）','eu-central-2':'欧洲（苏黎世）',
                    'eu-west-1':'欧洲（爱尔兰）','eu-west-2':'欧洲（伦敦）','eu-west-3':'欧洲（巴黎）',
                    'eu-south-1':'欧洲（米兰）','eu-south-2':'欧洲（西班牙）','eu-north-1':'欧洲（斯德哥尔摩）',
                    'il-central-1':'以色列（特拉维夫）','mx-central-1':'墨西哥（中部）',
                    'me-south-1':'中东（巴林）','sa-east-1':'南美洲（圣保罗）',
                    'us-gov-east-1':'AWS GovCloud（美国东部）','us-gov-west-1':'AWS GovCloud（美国西部）'
                }
            };
            const drafts = {};
            let currentMailProvider = '';
            let mailDirty = false;
            const setPanel = (panel, visible) => { panel.hidden = !visible; panel.querySelectorAll('input,select,textarea').forEach(field => { field.disabled = !visible; }); };
            const snapshotMail = () => Object.fromEntries(mailNames.map(name => [name, form.elements[name].value]));
            const savedFields = value => {
                const profile = config.mailProfiles[value] || {};
                return Object.fromEntries(mailNames.map(name => [name, name === 'mail_api_key' || ['api_secret','oauth_client_secret','smtp_password'].includes(name) ? '' : (profile[name] ?? (name === 'api_region' && value === 'amazon_ses' ? 'us-east-1' : mailDefaults[name]) ?? '')]));
            };
            const pendingMail = () => {
                if (currentMailProvider !== config.mailSelected || mailDirty || form.elements.mail_clear_credentials.checked) return true;
                const baseline = savedFields(config.mailSelected);
                return mailNames.some(name => !form.elements[name].disabled && String(form.elements[name].value) !== String(baseline[name]));
            };
            const validateSmtp = () => {
                if (!mailProviderInput || (mailProviderInput.value && mailProviderInput.value !== 'other_smtp')) { smtpSecure.setCustomValidity(''); return; }
                const port = Number(smtpPort.value);
                smtpSecure.setCustomValidity(port === 465 && smtpSecure.value !== 'ssl' ? '465 端口请选择 SSL（连接时加密）。' : port === 587 && smtpSecure.value === 'ssl' ? '587 端口请选择 TLS / STARTTLS。' : '');
            };
            const updateMailProvider = value => {
                if (currentMailProvider && currentMailProvider !== value) drafts[currentMailProvider] = snapshotMail();
                let regionValue = form.elements.api_region.value;
                if (currentMailProvider !== value) {
                    const values = drafts[value] || savedFields(value);
                    regionValue = values.api_region;
                    mailNames.forEach(name => { if (name !== 'api_region') form.elements[name].value = values[name]; });
                    form.elements.mail_clear_credentials.checked = false;
                }
                currentMailProvider = value;
                const type = config.mailProviders[value].type;
                const isOauth = type === 'oauth';
                const isSmtp = value === 'default' || value === 'other_smtp';
                mailTransportInput.value = value === 'default' ? 'default' : (isSmtp ? 'smtp' : 'api');
                if (!isSmtp) apiProviderInput.value = value;
                setPanel(apiFields, !isSmtp);
                setPanel(smtpFields, value === 'other_smtp');
                const visibleFields = {setup:isOauth,key:!isOauth,secret:['amazon_ses','mailjet'].includes(value),domain:value==='mailgun',channel:value==='smtpcom',region:['amazon_ses','mailgun','sparkpost'].includes(value),client:isOauth,tenant:value==='microsoft365',oauth:isOauth,endpoint:!isOauth && value!=='amazon_ses'};
                apiFields.querySelectorAll('[data-mail-field]').forEach(panel => setPanel(panel, !isSmtp && visibleFields[panel.dataset.mailField]));
                const endpointPanel = apiFields.querySelector('[data-mail-field="endpoint"]');
                endpointPanel.open = value === 'generic';
                endpointPanel.querySelector('summary').textContent = value === 'generic' ? 'API 地址（必填）' : '高级：自定义 API 地址';
                form.elements.api_endpoint.required = value === 'generic';
                document.getElementById('ss-mail-guide-summary').textContent = config.mailProviders[value].label + ' 设置教程';
                document.getElementById('ss-mail-quick-help').textContent = config.mailQuick[value] ? '一键授权已就绪，点击即可登录并授权。' : '一键授权应用待管理员配置；当前可使用下方手动配置。';
                document.querySelectorAll('[data-mail-guide]').forEach(guide => { guide.hidden = guide.dataset.mailGuide !== value; });
                document.getElementById('ss-mail-key-label').textContent = value === 'amazon_ses' ? 'AWS Access Key ID' : value === 'postmark' ? 'Server API Token' : 'API Key';
                document.getElementById('ss-mail-secret-label').textContent = value === 'amazon_ses' ? 'AWS Secret Access Key' : 'Secret Key（Mailjet）';
                const regionHelp = document.getElementById('ss-mail-region-help');
                const regionOptions = Object.entries(mailRegions[value] || {});
                // Keep existing/custom regions and drafts when rebuilding a provider's options.
                if (regionValue && !regionOptions.some(([region]) => region === regionValue)) regionOptions.push([regionValue,'已保存区域']);
                const regionSelect = form.elements.api_region;
                regionSelect.replaceChildren(...[['','请选择区域 / 数据中心'],...regionOptions].map(([region,label]) => { const option=document.createElement('option'); option.value=region; option.textContent=region ? label + '（' + region + '）' : label; return option; }));
                regionSelect.value = regionValue || '';
                regionHelp.textContent = value === 'amazon_ses' ? '选择 SES 控制台中已验证发件域名的实际区域。' : '选择服务商账号和发件域名所在区域。';
                const profile = config.mailProfiles[value] || {};
                document.querySelectorAll('[data-mail-secret-status]').forEach(status => { status.textContent = profile[status.dataset.mailSecretStatus + '_saved'] ? '此服务商已保存凭据 · 留空保留，填写新值替换' : '此服务商尚未保存凭据'; });
                document.getElementById('ss-mail-oauth-status').textContent = profile.oauth_connected ? (profile.oauth_email ? '已连接：' + profile.oauth_email + ' · 授权自动续期' : '已连接旧版授权 · 请重新连接一次以自动识别发件邮箱') : '尚未连接账号 · 完成授权后再保存设置';
                document.getElementById('ss-mail-disconnect').hidden = !profile.oauth_connected;
                document.getElementById('ss-mail-connect').textContent = profile.oauth_connected ? '重新连接账号' : '连接账号';
                providerCards.forEach(card => { const active = card.dataset.mailProvider === value; card.classList.toggle('is-selected', active); });
                const active = providerCards.find(card => card.dataset.mailProvider === value);
                if (active) providerDescription.textContent = active.dataset.mailDescription || '';
                updateSender();
                validateSmtp();
            };
            const updateSender = () => {
                const profile = config.mailProfiles[currentMailProvider] || {};
                const oauth = config.mailProviders[currentMailProvider].type === 'oauth';
                const smtpEmail = currentMailProvider === 'other_smtp' && /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(form.elements.smtp_username.value) ? form.elements.smtp_username.value : '';
                const automatic = oauth || currentMailProvider === 'default' || !!smtpEmail;
                document.getElementById('ss-mail-sender-manual').hidden = automatic;
                form.elements.from_email.disabled = automatic;
                form.elements.from_email.required = !automatic;
                const note = document.getElementById('ss-mail-sender-auto');
                note.hidden = !automatic;
                note.textContent = oauth ? (profile.oauth_email ? '自动使用授权邮箱发信：' + profile.oauth_email : '连接成功后自动识别发件邮箱，无须填写。') : smtpEmail ? '自动使用 SMTP 登录邮箱发信：' + smtpEmail : '使用 WordPress 或现有邮件插件的发件身份。';
            };
            Array.from(mailProviderInput).forEach(radio => radio.addEventListener('change', () => updateMailProvider(radio.value)));
            form.elements.smtp_username.addEventListener('input', updateSender);
            updateMailProvider(<?php echo wp_json_encode($selected_mail_provider); ?>);
            const senderDraftKey = 'vela-mail-sender:' + location.pathname;
            if (new URLSearchParams(location.search).has('mail_oauth')) {
                try {
                    const draft = JSON.parse(sessionStorage.getItem(senderDraftKey) || 'null');
                    if (draft && draft.provider === currentMailProvider) ['from_email','from_name','primary_email'].forEach(name => { if (typeof draft[name] === 'string') { if (form.elements[name].value !== draft[name]) mailDirty = true; form.elements[name].value = draft[name]; } });
                    sessionStorage.removeItem(senderDraftKey);
                } catch (_) {}
            }
            const connectMail = mode => {
                const feedback = document.getElementById('ss-mail-action-feedback');
                if (form.elements.mail_clear_credentials.checked) { feedback.textContent = '请先取消“清除凭据”，再连接账号。'; return; }
                if (mode === 'quick' && !config.mailQuick[currentMailProvider]) { feedback.textContent = '管理员尚未配置此服务商的一键授权应用。请按《一键授权应用申请清单》配置，或填写下方 Client ID / Secret 后连接。'; return; }
                if (mode === 'manual') {
                    const id = form.elements.oauth_client_id.value.trim();
                    if (!id || (!form.elements.oauth_client_secret.value.trim() && !(config.mailProfiles[currentMailProvider] || {}).oauth_client_secret_saved)) { feedback.textContent = '请填写 Client ID 和 Client Secret，然后直接连接账号。'; return; }
                    if (currentMailProvider === 'gmail' && !/^[a-zA-Z0-9._-]+\.apps\.googleusercontent\.com$/.test(id)) { feedback.textContent = 'Gmail Client ID 应以 .apps.googleusercontent.com 结尾；请创建 Web 应用 OAuth Client，不能填写服务账号邮箱。'; form.elements.oauth_client_id.focus(); return; }
                }
                try { sessionStorage.setItem(senderDraftKey, JSON.stringify({provider:currentMailProvider,...Object.fromEntries(['from_email','from_name','primary_email'].map(name => [name,form.elements[name].value]))})); } catch (_) {}
                const request = document.createElement('form');
                request.method = 'post'; request.action = config.connectUrl;
                const values = {action:'vela_mail_connect',_wpnonce:config.connectNonce,mail_provider_choice:currentMailProvider,oauth_setup_mode:mode};
                if (mode === 'manual') ['oauth_client_id','oauth_client_secret','oauth_tenant'].forEach(name => { if (!form.elements[name].disabled) values[name] = form.elements[name].value; });
                Object.entries(values).forEach(([name,value]) => { const field = document.createElement('input'); field.type = 'hidden'; field.name = name; field.value = value; request.appendChild(field); });
                document.body.appendChild(request); request.submit();
            };
            document.getElementById('ss-mail-connect').addEventListener('click', () => connectMail('manual'));
            document.getElementById('ss-mail-quick-connect').addEventListener('click', () => connectMail('quick'));
            document.getElementById('ss-mail-disconnect').addEventListener('click', event => {
                if (!pendingMail()) return;
                event.preventDefault(); document.getElementById('ss-mail-action-feedback').textContent = '邮件配置有未保存的修改，请先保存设置，再断开账号。';
            });
            form.addEventListener('input', event => { if (['from_email','from_name','primary_email'].includes(event.target.name)) mailDirty = true; });
            document.querySelectorAll('[data-mail-test-form]').forEach(testForm => testForm.addEventListener('submit', event => {
                if (!pendingMail()) return;
                event.preventDefault(); activateSetting('mail'); document.getElementById('ss-save-hint').textContent = '请先保存邮件设置，再发送测试邮件。';
            }));
            // Validate in document order so hidden sections can reveal their first error.
            smtpPort.addEventListener('input', validateSmtp);
            smtpSecure.addEventListener('change', validateSmtp);
            validateSmtp();
            form.noValidate = true;
            form.addEventListener('submit', event => {
                validateSmtp();
                const invalid = Array.from(form.elements).find(field => field.willValidate && !field.validity.valid);
                if (!invalid) return;
                event.preventDefault();
                const panel = invalid.closest('.ss-settings-panel');
                if (panel) activateSetting(panel.id.replace('ss-setting-', ''));
                const details = invalid.closest('details');
                if (details) details.open = true;
                invalid.focus();
                invalid.reportValidity();
            });
            let remembered = '';
            try { remembered = sessionStorage.getItem(storageKey) || ''; } catch (_) {}
            const requested = location.hash.replace('#ss-setting-', '');
            activateSetting(tabs.some(tab => tab.dataset.settingTarget === requested) ? requested : remembered);
            navigation.hidden = false;
            layout.classList.add('is-ready');
            form.querySelectorAll('input,select,textarea').forEach((field,index) => {
                const label = field.parentElement.querySelector('label');
                if (label && !label.htmlFor && !label.contains(field)) {
                    if (!field.id) field.id = 'ss-field-' + index;
                    label.htmlFor = field.id;
                }
            });
            providerCards.forEach(card => card.removeAttribute('for'));
            const markChanged = event => { if (event.target.name) document.getElementById('ss-save-hint').textContent = '有未保存的修改（切换分区会保留）'; };
            form.addEventListener('input', markChanged);
            form.addEventListener('change', markChanged);
