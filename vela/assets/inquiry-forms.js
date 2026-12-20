(() => {
    'use strict';
    // Read before older footer scripts can consume the same result against the first form.
    const url = new URL(location.href);
    const result = url.searchParams.get('vela_inquiry');
    if (result !== null) {
        url.searchParams.delete('vela_inquiry');
        history.replaceState(history.state, '', url.href);
    }
    const messages = {
        received: 'Our team will review your request and get back to you.',
        invalid_email: 'Please check your email address and try again.',
        invalid_secret: 'Online enquiries are temporarily unavailable. Please email us or contact us on WhatsApp.',
        inquiries_paused: 'Online enquiries are temporarily unavailable. Please email us or contact us on WhatsApp.',
        ip_blocked: 'Please contact our team by email or WhatsApp.',
        missing_field: 'Please fill in your name, email address and project requirements.',
        upload_type: 'This attachment type is not supported.',
        upload_too_large: 'An attachment is too large. Please choose a smaller file.',
        upload_count: 'Too many attachments. Please choose fewer files.',
        upload_error: 'An attachment could not be uploaded.',
        rate_limited: 'Too many enquiries. Please wait a few minutes before trying again.',
        duplicate_inquiry: 'We already have a matching enquiry. Please email us to add more details.',
        captcha_required: 'Please complete the human verification before submitting.',
        captcha_invalid: 'The human verification expired or failed. Please try again.',
        captcha_unavailable: 'The human verification service is temporarily unavailable. Please try again later.',
        captcha_unconfigured: 'Human verification is not configured correctly. Please contact the site administrator.'
    };
    const names = ['name', 'email', 'phone', 'company', 'country', 'website', 'message', 'subject'];
    const prefix = 'vela:inquiry:' + location.pathname + ':';
    const recent = prefix + 'recent';
    const lifetime = 30 * 60 * 1000;
    const draftKey = id => prefix + 'draft:' + id;
    const remove = key => { try { sessionStorage.removeItem(key); } catch {} };
    function read(key) {
        try {
            const item = JSON.parse(sessionStorage.getItem(key));
            const age = Date.now() - item.saved;
            if (age >= 0 && age < lifetime) return item;
        } catch {}
        remove(key);
        return null;
    }
    function save(form) {
        const fields = {};
        for (const name of names) {
            const input = form.elements.namedItem(name);
            if (input && typeof input.value === 'string' && !['file', 'password'].includes(input.type)) {
                fields[name] = input.value.slice(0, 10000);
            }
        }
        const saved = Date.now();
        try {
            sessionStorage.setItem(draftKey(form.id), JSON.stringify({saved, fields}));
            sessionStorage.setItem(recent, JSON.stringify({saved, id: form.id}));
        } catch {}
        if (form.hasAttribute('data-yv-inquiry')) remove('yv:inquiry-draft:' + location.pathname);
    }
    function show(form, title, text) {
        if (document.querySelector('dialog[data-vela-result]')) return;
        const dialog = document.createElement('dialog');
        dialog.dataset.velaResult = '';
        dialog.setAttribute('aria-labelledby', 'vela-result-title');
        dialog.setAttribute('aria-describedby', 'vela-result-message');
        dialog.style.cssText = 'width:min(90vw,28rem);padding:2rem;border:0;border-radius:1rem;color:#15283c;background:white;box-shadow:0 12px 60px #10203038;margin:auto';
        const heading = document.createElement('h2');
        heading.id = 'vela-result-title';
        heading.textContent = title;
        const message = document.createElement('p');
        message.id = 'vela-result-message';
        message.textContent = text;
        const button = document.createElement('button');
        button.type = 'button';
        button.textContent = 'Continue browsing';
        button.style.cssText = 'padding:.7rem 1rem;border-radius:.5rem;background:#153c60;color:white;cursor:pointer';
        dialog.append(heading, message, button);
        document.body.append(dialog);
        button.addEventListener('click', () => dialog.close());
        dialog.addEventListener('close', () => {
            dialog.remove();
            form?.querySelector('button:not([type]),[type="submit"],input:not([type="hidden"])')?.focus();
        });
        if (typeof dialog.showModal === 'function') dialog.showModal();
        else { dialog.remove(); window.alert(title + '\n' + text); }
    }
    const sending = new Set();
    window.addEventListener('pageshow', () => sending.clear());
    document.addEventListener('DOMContentLoaded', () => {
        const forms = [...document.querySelectorAll('form[data-vela-form-state]')];
        forms.forEach((form, index) => {
            if (!form.id || document.getElementById(form.id) !== form) {
                let id = 'vela-enquiry-' + (index + 1);
                while (document.getElementById(id)) id += '-form';
                form.id = id;
            }
            read(draftKey(form.id));
            const source = form.elements.namedItem('page_url')?.value;
            const back = form.elements.namedItem('_wp_http_referer')?.value;
            form.addEventListener('formdata', event => {
                // Older page scripts replace page_url on submit. Keep the original server binding.
                if (source) event.formData.set('page_url', source);
                if (back) event.formData.set('_wp_http_referer', back.split('#')[0] + location.hash);
            });
            form.addEventListener('submit', event => {
                const captchaFields = {turnstile:'cf-turnstile-response',hcaptcha:'h-captcha-response',recaptcha:'g-recaptcha-response'};
                const captchaField = captchaFields[form.dataset.velaCaptcha];
                const captchaToken = captchaField ? form.elements.namedItem(captchaField) : null;
                if (captchaField && (!captchaToken || !captchaToken.value.trim())) {
                    event.preventDefault();
                    event.stopImmediatePropagation();
                    show(form, 'Verification required', messages.captcha_required);
                    return;
                }
                const preview = form.dataset.velaFormState === 'preview' || location.protocol === 'file:'
                    || /^(localhost|127\.0\.0\.1|\[::1\])$/.test(location.hostname)
                    || !!document.querySelector('body[data-yv-lan-preview],body[data-yv-blog-local-preview],body[data-yv-article-local-preview]')
                    || [...form.attributes].some(a => /^data-yv-.*preview$/.test(a.name) && a.value === 'true');
                if (preview || form.dataset.velaFormState !== 'live' || sending.has(form)) {
                    event.preventDefault();
                    event.stopImmediatePropagation();
                    if (!sending.has(form)) show(form, preview ? 'Preview only' : 'Online enquiries are paused',
                        preview ? 'This enquiry has not been sent.' : messages.inquiries_paused);
                }
            }, true);
        });
        window.addEventListener('submit', event => {
            const form = event.target;
            if (event.defaultPrevented || !forms.includes(form)) return;
            sending.add(form);
            save(form);
            queueMicrotask(() => { if (event.defaultPrevented) sending.delete(form); });
        });
        const target = read(recent);
        if (!result) return;
        const form = target ? forms.find(f => f.id === target.id) : (forms.length === 1 ? forms[0] : null);
        const success = result === 'received';
        if (form && target) {
            const key = draftKey(form.id);
            const draft = read(key);
            if (success) remove(key);
            else if (draft?.saved === target.saved) {
                for (const name of names) {
                    const input = form.elements.namedItem(name);
                    const value = draft.fields?.[name];
                    if (input && typeof value === 'string' && !['file','password'].includes(input.type)) input.value = value;
                }
            }
        }
        remove(recent);
        const message = Object.prototype.hasOwnProperty.call(messages, result) ? messages[result] : 'Please try again or contact our team by email.';
        show(form, success ? 'Thank you for your enquiry.' : 'We couldn’t complete your submission.',
            message + (success ? '' : ' Please reselect any attachments before submitting again.'));
    });
})();
