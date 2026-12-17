(function () {
    'use strict';
    // Keep every control in the WordPress form, including when the panel is closed.
    if (!('showPopover' in HTMLElement.prototype)) return;
    var button = document.createElement('button');
    button.type = 'button';
    button.id = 'vela-seo-toggle';
    button.textContent = 'SEO';
    button.title = 'Vela · SEO 设置';
    button.setAttribute('aria-label', 'Vela SEO 设置');
    button.setAttribute('aria-controls', 'vela_seo');
    button.setAttribute('aria-expanded', 'false');
    button.setAttribute('popovertarget', 'vela_seo');
    var panel;

    function position() {
        var bar = button.closest('.editor-header, .edit-post-header, #wpadminbar') || button;
        panel.style.setProperty('--vela-seo-top', Math.max(0, bar.getBoundingClientRect().bottom) + 'px');
    }

    function reveal(field) {
        if (!panel || !panel.isConnected) return;
        if (!panel.matches(':popover-open')) panel.showPopover();
        if (!field) return;
        for (var el = field.parentElement; el && el !== panel; el = el.parentElement) {
            if (el.tagName === 'DETAILS') el.open = true;
        }
        field.focus();
    }

    function setup(box) {
        panel = box;
        panel.setAttribute('popover', 'auto');
        panel.querySelector('.vela-seo-panel-head').hidden = false;
        panel.querySelector('.vela-seo-index-options').open = false;
        panel.addEventListener('beforetoggle', function (event) {
            var open = event.newState === 'open';
            button.setAttribute('aria-expanded', String(open));
            if (open) position();
        });
        panel.addEventListener('invalid', function (event) { reveal(event.target); }, true);
        if (location.hash === '#vela_seo' || panel.querySelector('[role="alert"]:not([hidden])')) reveal();
    }

    function mount() {
        var box = document.getElementById('vela_seo');
        if (!box || !box.querySelector('.vela-seo-panel-head')) return;
        var toolbar = document.querySelector('.editor-header__settings, .edit-post-header__settings');
        if (toolbar) {
            toolbar.prepend(button);
        } else if (document.getElementById('post')) {
            var menu = document.getElementById('wp-admin-bar-root-default');
            if (menu) {
                var item = document.createElement('li');
                item.id = 'wp-admin-bar-vela-seo';
                item.appendChild(button);
                menu.appendChild(item);
            } else {
                var heading = document.querySelector('.wrap .wp-heading-inline');
                if (!heading) return;
                heading.after(button);
            }
        } else return;
        if (panel !== box) setup(box);
    }

    window.addEventListener('hashchange', function () {
        if (location.hash === '#vela_seo') reveal();
    });
    window.addEventListener('resize', function () {
        if (panel && panel.matches(':popover-open')) position();
    });
    // Gutenberg mounts the header and the legacy metabox forms independently.
    new MutationObserver(function () {
        if (!button.isConnected || !panel || !panel.isConnected) mount();
    }).observe(document.body, {childList:true, subtree:true});
    mount();
}());
