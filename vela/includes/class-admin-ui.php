<?php
if (!defined('ABSPATH')) exit;

/**
 * 全插件共享的后台布局与控件规范。
 * 工具类已编译进 assets/admin-utilities.css，随包加载，运行时不请求外部 CDN。
 * 顶部横幅使用纯 CSS，不依赖工具类加载，保证任何情况下都可读。
 */
final class Vela_Admin_UI {

    /**
     * 全站统一内容宽度（与顶部横幅内层一致）。
     */
    const WIDTH = 'max-w-[1440px] mx-auto w-full px-8';

    /** WordPress recolors this monochrome SVG for each admin color scheme. */
    public static function menu_icon() {
        static $icon = null;
        if ($icon === null) {
            $svg = file_get_contents(dirname(__DIR__) . '/assets/brand/vela-menu.svg');
            $icon = 'data:image/svg+xml;base64,' . base64_encode($svg);
        }
        return $icon;
    }

    /** Form switch: native keyboard behavior, explicit unchecked value. */
    public static function toggle($name, $label, $on, $id = '') {
        $id = $id ?: 'vela-toggle-' . preg_replace('/[^a-z0-9_-]/', '-', strtolower($name));
        echo '<label class="vela-toggle" for="' . esc_attr($id) . '"><input type="hidden" name="' . esc_attr($name) . '" value="0"><input type="checkbox" role="switch" id="' . esc_attr($id) . '" name="' . esc_attr($name) . '" value="1"' . ($on ? ' checked' : '') . '><span>' . esc_html($label) . '</span></label>';
    }

    /** A submitted switch retains the current saved state until navigation succeeds. */
    public static function action_toggle($label, $on, $form = '') {
        echo '<button type="submit"' . ($form !== '' ? ' form="' . esc_attr($form) . '"' : '') . ' class="vela-toggle-button" role="switch" aria-checked="' . ($on ? 'true' : 'false') . '"><span class="vela-toggle-track" aria-hidden="true"></span><span>' . esc_html($label) . '</span><span class="vela-toggle-state">' . ($on ? '已开启' : '已关闭') . '</span></button>';
    }

    public static function head() {
        $utilities = VELA_PATH . 'assets/admin-utilities.css';
        if (is_readable($utilities)) {
            $css = (string) file_get_contents($utilities);
            if ($css !== '') echo '<style id="vela-admin-utilities">' . $css . "</style>\n";
        }
        self::styles();
    }

    /** One component stylesheet for every plugin view, including embedded editors. */
    public static function styles() {
        static $printed = false;
        if ($printed) return;
        $printed = true;
        ?>
        <style id="vela-admin-components">
/* Functional switches are distinct from multi-select checkboxes. */
.vela-toggle{display:flex!important;align-items:center;gap:12px!important;cursor:pointer;font-weight:500;margin:12px 0;line-height:1.6}
.vela-report-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:16px}.vela-report-card{border:1px solid #d8e0eb;border-radius:12px;padding:18px;background:#f8fafc;min-width:0}.vela-report-card>label:not(.vela-toggle){display:block;margin:12px 0 6px;font-size:13px}.vela-report-actions{display:flex;align-items:center;gap:12px;flex-wrap:wrap}.vela-report-card .vela-toggle{margin-top:0}.vela-report-card .ss-field-help{overflow-wrap:anywhere}@media(max-width:1100px){.vela-report-grid{grid-template-columns:minmax(0,1fr)}}
.ss-admin label:has(input[role=switch]){display:flex;align-items:center;gap:12px;cursor:pointer}
.ss-admin.ss-admin label.items-start:has(input[role=switch]){align-items:flex-start}
@media(prefers-reduced-motion:reduce){.ss-admin input[role=switch]::after,.vela-toggle-track::after{transition:none}}
.ss-admin.ss-admin input[type=checkbox][role=switch],.vela-toggle-track{appearance:none;position:relative;display:inline-block;flex:0 0 44px;width:44px!important;min-width:44px!important;height:24px!important;min-height:24px!important;margin:0!important;padding:0!important;border:1px solid #94a3b8!important;border-radius:999px!important;background:#94a3b8!important;box-shadow:none;vertical-align:middle;cursor:pointer}
.ss-admin.ss-admin input[type=checkbox][role=switch].vela-switch-offset{margin-top:4px!important}
.ss-admin.ss-admin input[type=checkbox][role=switch]::before{display:none!important;content:none!important}
.ss-admin.ss-admin input[type=checkbox][role=switch]::after,.vela-toggle-track::after{content:"";position:absolute;top:2px;left:2px;width:18px;height:18px;border-radius:50%;background:white;box-shadow:0 1px 3px #0f172a33;transition:transform .15s}
.ss-admin.ss-admin input[type=checkbox][role=switch]:checked,.vela-toggle-button[aria-checked=true] .vela-toggle-track{background:#2563eb!important;border-color:#2563eb!important}
.ss-admin.ss-admin input[type=checkbox][role=switch]:checked::after,.vela-toggle-button[aria-checked=true] .vela-toggle-track::after{transform:translateX(20px)}
.ss-admin.ss-admin input[role=switch]:focus-visible,.vela-toggle-button:focus-visible{outline:2px solid var(--ss-ui-primary)!important;outline-offset:2px}
.ss-admin.ss-admin input[role=switch]:disabled{opacity:.5;cursor:not-allowed}
.vela-toggle-button{display:inline-flex;align-items:center;gap:12px;border:0;background:transparent;padding:8px 0;cursor:pointer;color:#243247;font:inherit;text-align:left;flex-wrap:wrap}
.vela-toggle-state{font-size:12px;color:var(--ss-ui-muted)}.vela-feature-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px;margin:20px 0}.vela-feature-grid .ss-card-body{height:100%}.vela-feature-grid h3{margin-top:0}.vela-feature-links{display:flex;gap:10px;flex-wrap:wrap}@media(max-width:782px){.vela-feature-grid{grid-template-columns:minmax(0,1fr)}}
.vela-feature-status{display:flex;align-items:flex-start;gap:8px;padding:10px 12px;border:1px solid #dbe3ef;border-radius:8px;background:#f8fafc;font-size:13px;overflow-wrap:anywhere}.vela-status-dot{width:8px;height:8px;flex:0 0 8px;border-radius:50%;background:var(--ss-ui-muted);margin-top:7px}.vela-feature-status[data-state=on] .vela-status-dot{background:#16a34a}.vela-feature-status:is([data-state=external],[data-state=config],[data-state=parent],[data-state=theme]) .vela-status-dot{background:#d97706}.vela-policy-label{display:flex;flex-direction:column;gap:8px;max-width:100%;font-weight:600}.vela-policy-label select{width:100%;max-width:520px}
.vela-feature-children{border-left:3px solid #dbe7fd;padding:4px 0 4px 18px;margin:18px 0;min-width:0}.vela-feature-children>h3{font-size:13px;color:var(--ss-ui-muted);margin:0 0 12px}@media(max-width:782px){.vela-feature-children{padding-left:12px}}
/* Shared controls. Layout utilities remain in the individual views. */
.ss-admin{--ss-ui-primary:#2563eb;--ss-ui-primary-hover:#1d4ed8;--ss-ui-text:#243247;--ss-ui-muted:#5b6b82;--ss-ui-border:#d8e0eb;--ss-ui-surface:#f8fafc;--ss-ui-radius:8px;--ss-ui-card-radius:12px;--fs-12:12px;--fs-13:13px;--fs-15:15px;--fs-18:18px;--fs-23:23px;--sp-1:4px;--sp-2:8px;--sp-3:12px;--sp-4:16px;--sp-6:24px;--sp-8:32px;--r-chip:6px;--r-control:8px;--r-card:12px;--r-pill:999px;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","Microsoft YaHei",sans-serif;font-size:var(--fs-13);line-height:1.6;color:var(--ss-ui-text);margin:24px 20px 32px 0}
.ss-ph-heading{display:flex;align-items:center;gap:16px;min-width:0}.ss-ph-heading>div{min-width:0}.ss-ph-brand{display:block;width:44px;height:44px;flex:0 0 44px;border-radius:10px}@media(max-width:782px){.ss-ph-heading{gap:12px}.ss-ph-brand{width:36px;height:36px;flex-basis:36px}}
.ss-admin,.ss-admin *,.ss-admin *::before,.ss-admin *::after{box-sizing:border-box}
.ss-admin [hidden]{display:none!important}
.ss-admin .wrap{margin:0}
.ss-admin :is(a,button,input,select,textarea):focus-visible{outline:2px solid var(--ss-ui-primary);outline-offset:2px}
.ss-admin.ss-admin :where(input:not([type=checkbox]):not([type=radio]):not([type=hidden]):not([type=file]):not([type=submit]),select,textarea){border:1px solid var(--ss-ui-border);border-radius:var(--ss-ui-radius);background:#fff;color:var(--ss-ui-text);box-shadow:none;font-size:13px;font-weight:400;line-height:20px;max-width:100%;min-width:0;margin:0;transition:border-color .15s,box-shadow .15s}
.ss-admin.ss-admin :where(input:not([type=checkbox]):not([type=radio]):not([type=hidden]):not([type=file]):not([type=submit]),select:not([size])){height:40px;min-height:40px;padding:9px 12px}
.ss-admin.ss-admin select:not([size]){appearance:none;-webkit-appearance:none;background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='16' height='16' fill='none' stroke='%2364748b' stroke-width='1.7' viewBox='0 0 16 16'%3E%3Cpath d='m4 6 4 4 4-4'/%3E%3C/svg%3E");background-repeat:no-repeat;background-position:right 11px center;padding-right:36px;vertical-align:middle}
.ss-admin.ss-admin textarea{padding:10px 12px;min-height:88px;resize:vertical}
.ss-admin.ss-admin :is(input,select,textarea):focus{border-color:#7ba2f6;box-shadow:0 0 0 3px #2563eb18;outline:none}
.ss-admin.ss-admin :is(input,textarea)::placeholder{color:var(--ss-ui-muted);opacity:1}
.ss-admin.ss-admin :is(input,select,textarea):disabled{background-color:#f1f5f9;color:#94a3b8;cursor:not-allowed}
.ss-admin.ss-admin input[readonly]{background-color:var(--ss-ui-surface)}
.ss-admin.ss-admin :is(input[type=checkbox],input[type=radio]){appearance:none;-webkit-appearance:none;display:inline-block;position:relative;flex-shrink:0;width:16px;min-width:16px;height:16px;min-height:16px;padding:0;border:1px solid #b8c5d8;border-radius:4px;background:#fff;box-shadow:none;vertical-align:middle;margin:0;cursor:pointer}
.ss-admin.ss-admin input[type=checkbox]:checked{background:var(--ss-ui-primary);border-color:var(--ss-ui-primary)}
.ss-admin.ss-admin input[type=checkbox]:checked::before{content:"";display:block;width:5px;height:9px;border:solid #fff;border-width:0 2px 2px 0;transform:rotate(45deg);margin:1px 0 0 4px;float:none}
.ss-admin.ss-admin input[type=radio]{border-radius:50%}
.ss-admin.ss-admin input[type=radio]:checked{border:5px solid var(--ss-ui-primary)}
.ss-admin.ss-admin input[type=radio]:checked::before{content:none}
.ss-admin.ss-admin input[type=file]{font-size:13px;color:var(--ss-ui-muted);max-width:100%}
.ss-admin.ss-admin input[type=file]::file-selector-button{height:40px;padding:0 14px;border:1px solid var(--ss-ui-border);border-radius:var(--ss-ui-radius);background:#fff;color:var(--ss-ui-text);font:inherit;margin-right:12px;cursor:pointer}
.ss-admin.ss-admin :where(button,.ss-button,a.button,input[type=submit]):not(:where(.ss-tab,.ss-copy-ph,.vela-toggle-button)){display:inline-flex;align-items:center;justify-content:center;gap:8px;min-height:40px;height:40px;padding:0 16px;border:1px solid var(--ss-ui-border);border-radius:var(--ss-ui-radius);background:#fff;color:#475569;font-size:13px;font-weight:600;line-height:20px;text-decoration:none;box-shadow:none;white-space:nowrap;cursor:pointer;transition:background-color .15s,border-color .15s;color-scheme:light}
.ss-admin.ss-admin .vela-toggle-button{max-width:100%;min-height:40px;height:auto;white-space:normal;overflow-wrap:anywhere}
.ss-admin.ss-admin :where(button,.ss-button,a.button,input[type=submit]):not(:where(.ss-tab,.ss-copy-ph)):hover{background:#f1f5f9;border-color:#bcc9dc;color:#243247}
.ss-admin.ss-admin :is(.ss-button-primary,.button-primary):not(.ss-tab){background:var(--ss-ui-primary);border-color:var(--ss-ui-primary);color:#fff}
.ss-admin.ss-admin :is(.ss-button-primary,.button-primary):not(.ss-tab):hover{background:var(--ss-ui-primary-hover);border-color:var(--ss-ui-primary-hover);color:#fff}
.ss-admin.ss-admin .ss-button-danger{background:#fff;border-color:#f0c9cb;color:#b93a42}
.ss-admin.ss-admin .ss-button-danger:hover{background:#fff1f2;border-color:#e49ba0;color:#a82c36}
.ss-admin.ss-admin :is(button,.ss-button,a.button,input[type=submit]):disabled{opacity:.5;cursor:not-allowed;box-shadow:none}
.ss-admin.ss-admin :is(.ss-tabs,.ss-hub-nav){display:flex;flex-wrap:nowrap;gap:4px;background:#fff;border:1px solid #e2e8f0;border-radius:var(--ss-ui-card-radius);padding:6px;margin-bottom:24px;box-shadow:0 1px 2px #0f172a03;overflow-x:auto;scrollbar-width:none;-ms-overflow-style:none}.ss-admin.ss-admin :is(.ss-tabs,.ss-hub-nav)::-webkit-scrollbar{display:none}
.ss-admin.ss-admin :is(.ss-tabs,.ss-hub-nav)>:is(a,button){display:inline-flex;align-items:center;justify-content:center;gap:8px;min-height:40px;height:40px;padding:0 16px;border:0;border-radius:var(--ss-ui-radius);background:transparent;color:var(--ss-ui-muted);font-size:13px;font-weight:600;line-height:20px;white-space:nowrap;text-decoration:none;box-shadow:none;cursor:pointer}
.ss-admin.ss-admin :is(.ss-tabs,.ss-hub-nav)>:is(a,button):hover{background:#f1f5f9;color:#243247}
.ss-admin.ss-admin :is(.ss-tabs,.ss-hub-nav)>:is([aria-current=page],[aria-pressed=true],[aria-selected=true],.bg-blue-600){background:var(--ss-ui-primary);color:#fff}
.ss-admin.ss-admin .ss-tabs{flex-wrap:nowrap;overflow-x:auto}
.ss-admin.ss-admin .ss-tabs>button{flex-shrink:0;padding:0 12px;gap:6px}
.ss-admin.ss-admin .ss-copy-ph{border:1px solid #dbe7fd;border-radius:6px;background:#eff6ff;color:#2563eb;padding:5px 8px;font-size:12px;line-height:18px;cursor:pointer}
.ss-admin.ss-admin .ss-copy-ph:hover{background:#dbeafe}
.ss-admin.ss-admin .ss-card{border:1px solid #e2e8f0;border-radius:var(--ss-ui-card-radius);background:#fff;box-shadow:0 1px 3px #0f172a04;min-width:0}
.ss-admin.ss-admin .ss-card-header{padding:16px 24px;border-bottom:1px solid #e8edf4;background:var(--ss-ui-surface)}
.ss-admin.ss-admin .ss-card-body{padding:var(--sp-6)}
.ss-admin.ss-admin .ss-inquiry-fold>summary{display:flex;align-items:center;flex-wrap:wrap;gap:6px 12px;position:relative;padding:16px 24px 16px 44px;cursor:pointer;list-style:none;color:#334155;background:#f8fafc}
.ss-inquiry-fold>summary::-webkit-details-marker{display:none}
.ss-inquiry-fold>summary::before{content:"";position:absolute;left:24px;top:23px;width:7px;height:7px;border-right:2px solid var(--ss-ui-muted);border-bottom:2px solid var(--ss-ui-muted);transform:rotate(-45deg);transition:transform .15s}
.ss-inquiry-fold[open]>summary::before{transform:rotate(45deg)}
.ss-admin.ss-admin .ss-inquiry-fold[open]>summary{border-bottom:1px solid #e8edf4}
.ss-fold-title{font-size:14px;line-height:22px;font-weight:600}
.ss-fold-hint{font-size:12px;color:var(--ss-ui-muted);overflow-wrap:anywhere}
.ss-admin .ss-conclusion-note{font-size:13px;line-height:1.7;color:var(--ss-ui-muted);margin:8px 0 0;display:-webkit-box;-webkit-box-orient:vertical;-webkit-line-clamp:2;overflow:hidden}
.ss-conclusion-action{padding:12px 14px;background:#eff6ff;border:1px solid #dbeafe;border-radius:8px;color:#334155;font-size:13px;line-height:1.7;overflow-wrap:anywhere}
.ss-admin.ss-admin .ss-card-header h2{font-size:var(--fs-18);line-height:26px;font-weight:600;color:#263449;margin:0}.ss-admin.ss-admin .ss-card>h2:not([class]){font-size:var(--fs-18);line-height:26px;font-weight:600;color:#263449;margin:0}.ss-admin.ss-admin .ss-card-body>h3{font-size:var(--fs-15);line-height:22px;font-weight:600;color:#263449;margin:0 0 8px}
.ss-admin.ss-admin .ss-card :is(label.block){font-size:13px;font-weight:600;line-height:20px;color:#475569;margin-bottom:8px}
.ss-admin.ss-admin .ss-badge{display:inline-flex;align-items:center;gap:5px;min-height:24px;padding:2px 8px;border-radius:6px;font-size:12px;line-height:18px;font-weight:600;letter-spacing:0;white-space:nowrap}
.ss-admin.ss-admin .ss-filter{display:inline-flex;align-items:center;justify-content:center;min-height:34px;padding:5px 12px;border-radius:8px;font-size:13px;line-height:22px;text-decoration:none}
.ss-admin.ss-admin .ss-form-actions,.ss-admin.ss-admin .ss-settings-save{display:flex;align-items:center;justify-content:flex-end;flex-wrap:wrap;gap:12px}.ss-admin.ss-admin .ss-form-actions{position:sticky;bottom:0;z-index:20;padding:12px 0;margin-top:24px;background:#fff;border-top:1px solid var(--ss-ui-border)}.ss-admin.ss-admin .ss-settings-save{padding:16px 0;margin-top:4px}@media(max-width:1023px){.ss-admin:has(.vela-mobile-save-dock) .ss-form-actions{position:static;padding:16px 0;border-top:0}}
.ss-settings-save>span{font-size:12px;color:var(--ss-ui-muted);margin-right:auto}
.ss-admin.ss-admin table{width:100%;border-collapse:collapse;font-size:13px;line-height:1.65}
.ss-admin.ss-admin thead{background:var(--ss-ui-surface)}
.ss-admin.ss-admin th{color:var(--ss-ui-muted);font-size:12px;line-height:20px;font-weight:600;letter-spacing:0;text-transform:none;text-align:left;padding:12px 16px;white-space:nowrap}
.ss-admin.ss-admin td{padding:12px 16px;vertical-align:middle;border-top:1px solid #edf1f6}
.ss-admin.ss-admin td[colspan]{padding:56px 20px}
.ss-admin.ss-admin :is(pre,textarea.ss-editor){font-family:ui-monospace,SFMono-Regular,Consolas,monospace;background:#0f172a;color:#cbd5e1;border:1px solid #26364e;border-radius:var(--ss-ui-radius);padding:14px 16px;font-size:13px;line-height:1.65;box-shadow:none}
.ss-admin pre{overflow:auto;white-space:pre-wrap;overflow-wrap:anywhere;margin:0}
.ss-admin textarea.ss-editor{width:100%;tab-size:2}
.ss-admin .notice:not(.inline){margin:16px 0 18px;border-radius:var(--ss-ui-radius)}
.ss-admin ::-webkit-scrollbar{height:7px;width:7px}
.ss-admin ::-webkit-scrollbar-thumb{background:#c5cfdd;border-radius:7px}
.ss-admin ::-webkit-scrollbar-track{background:transparent}
.ss-admin .ss-page-header{background:#17243b;color:#fff;margin-bottom:24px;border-radius:var(--ss-ui-card-radius)}
.ss-ph-inner{max-width:1440px;margin:0 auto;padding:20px 32px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:20px}
.ss-page-header .ss-ph-title{color:#fff;font-size:23px;line-height:1.3;font-weight:700;letter-spacing:-.02em;margin:0}
.ss-page-header .ss-ph-sub{font-size:13px;color:#bac8dd;margin:8px 0 0}
.ss-ph-right{display:flex;gap:10px;align-items:center;flex-wrap:wrap}
.ss-stat-pill{background:#ffffff0d;border:1px solid #ffffff14;border-radius:8px;padding:8px 16px;min-width:72px;text-align:center}
.ss-stat-pill b{display:block;font-size:21px;color:#fff;font-weight:600;line-height:1.2;font-variant-numeric:tabular-nums}
.ss-stat-pill span{display:block;font-size:12px;color:#bac8dd;margin-top:4px}
.ss-warn-banner{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:16px;background:#fffbeb;border:1px solid #fde68a;color:#92400e;border-radius:12px;padding:20px 24px;margin-bottom:24px}
.ss-warn-banner h2{color:#92400e;font-size:var(--fs-18);line-height:26px;margin:0 0 4px}
.ss-warn-banner p{color:#a16207;font-size:13px;margin:0}
.ss-panel-description,.ss-field-help{font-size:var(--fs-12);line-height:1.7;color:var(--ss-ui-muted);margin:var(--sp-2) 0 0}
.ss-admin .description{display:block;font-size:var(--fs-12);line-height:1.7;color:var(--ss-ui-muted);margin-top:var(--sp-2)}
.ss-admin.ss-admin label + br + :where(input:not([type=checkbox]):not([type=radio]):not([type=hidden]):not([type=file]):not([type=submit]),select,textarea){display:block;margin-top:8px!important}
.ss-admin .vela-file-field{display:flex;flex-direction:column;align-items:flex-start;gap:8px;margin:16px 0}
.ss-admin .vela-file-field>label{font-size:13px;font-weight:600;line-height:1.55;color:#475569}
.ss-admin .vela-file-field>input[type=file]{margin:0}
.ss-admin .vela-restore-step{margin:0;padding:20px 0 0;border-top:1px solid #e8edf4}
.ss-admin .vela-restore-step:first-of-type{margin-top:20px}
.ss-admin .vela-restore-step>h3{margin:0 0 8px;font-size:14px;line-height:22px;color:#334155}
.ss-admin .vela-restore-step>p{margin:0 0 14px}
.ss-admin .vela-restore-step form{margin:0}
.ss-admin .vela-restore-step form+form{margin-top:18px}
.ss-admin .vela-code-controls{display:flex;flex-direction:column;gap:10px;padding:16px;margin:16px 0}
.ss-admin .vela-code-controls>:where(p,form,div){margin:0}
.ss-admin .vela-code-status{min-width:0;overflow-wrap:anywhere}.ss-admin .vela-code-status h3{font-size:15px;margin:0 0 10px}.ss-admin .vela-code-status dl{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,220px),1fr));gap:12px;margin:12px 0}.ss-admin .vela-code-status dl>div{min-width:0;background:var(--ss-ui-surface);border:1px solid var(--ss-ui-border);border-radius:8px;padding:12px}.ss-admin .vela-code-status dt{font-weight:600;margin-bottom:6px}.ss-admin .vela-code-status dd{margin:0;line-height:1.8}.ss-admin .vela-code-status .ss-button{white-space:normal;text-align:center;height:auto}
.ss-admin .vela-code-restore{display:flex;flex-direction:column;gap:10px;padding-top:12px;border-top:1px solid #e8edf4}
.ss-admin .vela-code-restore>label{display:flex;flex-direction:column;gap:7px;font-size:13px;font-weight:600;line-height:1.55;color:#475569}
.ss-admin .vela-code-restore>label>select{width:100%;max-width:100%;margin:0}
.ss-admin .vela-code-restore-action{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.ss-admin .vela-site-save-card{display:flex;flex-direction:column;gap:12px}
.ss-admin .vela-site-save-card>:where(button,label,p){margin:0}
.ss-admin .vela-site-save-card>label{display:flex;flex-direction:column;gap:7px;font-weight:500;line-height:1.55}
.ss-admin .vela-site-save-card>label>input{width:100%;margin:0}
.ss-admin .vela-site-sidebar{display:flex;flex-direction:column;gap:16px}
.ss-admin .vela-mobile-save-dock{display:none}
.ss-mail-setup{border:1px solid #dbe4f0;border-radius:var(--ss-ui-radius);padding:16px;background:#f8fafc}.ss-mail-setup fieldset{margin:0;padding:0;border:0}.ss-mail-setup-options{display:flex;flex-wrap:wrap;gap:14px 24px}.ss-mail-setup-options label{display:flex;align-items:center;gap:7px;font-size:13px;cursor:pointer}.ss-mail-setup-options input{margin:0}.ss-mail-setup .ss-button{margin-top:12px}.ss-mail-guide[open]>summary{margin-bottom:14px}
.ss-mailbox-header,.ss-mailbox-toolbar,.ss-mailbox-actions,.ss-mailbox-dialog-header,.ss-mailbox-dialog-footer{display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap}.ss-mailbox-header h2,.ss-mailbox-dialog h2{font-size:var(--fs-18);margin:0;color:#1e293b}.ss-mailbox-toolbar{padding:16px 24px;border-bottom:1px solid #e8edf4}.ss-mailbox-count{font-size:13px;color:var(--ss-ui-muted)}.ss-mailbox-count strong{color:#334155}.ss-mailbox-count span{margin:0 8px}.ss-mailbox-toolbar input{width:260px}.ss-mailbox-table-wrap{overflow-x:auto}.ss-mailbox-table{width:100%;border-collapse:collapse;font-size:13px}.ss-mailbox-table th,.ss-mailbox-table td{padding:12px 16px;text-align:left;white-space:nowrap}.ss-mailbox-table th{color:var(--ss-ui-muted);background:#f8fafc;font-size:12px;font-weight:600}.ss-mailbox-table td{border-top:1px solid #eef2f7}.ss-mailbox-email{font-variant-numeric:tabular-nums}.ss-mailbox-actions{justify-content:flex-start;gap:8px;flex-wrap:nowrap}.ss-mailbox-actions form{margin:0}.ss-mailbox-footer{padding:12px 24px;margin:0;font-size:12px;color:var(--ss-ui-muted);border-top:1px solid #e8edf4}.ss-mailbox-dialog{width:min(520px,calc(100vw - 40px));max-height:calc(100vh - 48px);padding:0;border:1px solid #dbe4f0;border-radius:var(--ss-ui-card-radius);box-shadow:0 24px 80px #0f172a40;overflow:auto;color:#334155}.ss-mailbox-dialog::backdrop{background:#0f172a66;backdrop-filter:blur(2px)}.ss-mailbox-dialog form{margin:0}.ss-mailbox-dialog-header{padding:24px;border-bottom:1px solid #e8edf4}.ss-mailbox-close{font-size:25px;line-height:1;padding:6px 9px;cursor:pointer;border:0;background:transparent;color:var(--ss-ui-muted)}.ss-mailbox-dialog-body{display:grid;gap:16px;padding:24px}.ss-mailbox-dialog-body>div>label,.ss-mailbox-order>label{display:block;font-size:13px;font-weight:600;margin-bottom:8px}.ss-mailbox-dialog-body input:not([type=checkbox]){width:100%}.ss-mailbox-status{display:flex;align-items:flex-start;gap:10px;padding:14px;border:1px solid #e2e8f0;border-radius:8px;background:#f8fafc;cursor:pointer;font-size:13px}.ss-mailbox-status input{margin-top:2px;flex-shrink:0}.ss-mailbox-status strong{font-weight:600}.ss-mailbox-status small{display:block;font-size:12px;line-height:1.6;color:var(--ss-ui-muted);margin-top:4px}.ss-mailbox-order summary{font-size:13px;cursor:pointer}.ss-mailbox-order[open] summary{margin-bottom:14px}.ss-mailbox-dialog-footer{justify-content:flex-end;padding:16px 24px;background:#f8fafc;border-top:1px solid #e8edf4}.ss-mailbox-dialog[open]{display:block}.ss-mailbox-list [hidden]{display:none!important}@media(max-width:600px){.ss-mailbox-toolbar{align-items:stretch}.ss-mailbox-toolbar>div,.ss-mailbox-toolbar input{width:100%}.ss-mailbox-dialog-header,.ss-mailbox-dialog-body{padding:20px}.ss-mailbox-dialog-footer{padding:16px 20px}}
.ss-admin.ss-admin .ss-model-discovery{background:var(--ss-ui-surface);border:1px solid #e2e8f0;border-radius:8px;padding:20px;min-width:0}
.ss-discovery-heading{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px}
.ss-discovery-heading h3{font-size:14px;font-weight:600;color:#334155;margin:0}
.ss-discovery-heading p{font-size:12px;color:var(--ss-ui-muted);margin:4px 0 0}
#ss-model-results{margin-top:14px}
.ss-admin.ss-admin #ss-model-list{display:block;width:100%;height:160px;background-image:none;padding:5px;margin-top:10px;font-family:ui-monospace,Consolas,monospace}
#ss-model-list option{padding:7px 10px;border-radius:4px}
#ss-model-feedback[data-state=success]{color:#15803d}
#ss-model-feedback[data-state=error]{color:#b91c1c}
.ss-model-advanced{border-top:1px solid #e8edf4;padding-top:16px}
.ss-model-advanced summary{color:#475569;font-size:13px;font-weight:600;cursor:pointer}
.ss-model-advanced summary span{font-size:12px;font-weight:400;color:var(--ss-ui-muted);margin-left:8px}
.ss-model-advanced[open]>div{margin-top:20px}
.ss-admin.ss-embedded{margin:0;padding:16px;background:var(--ss-ui-surface);border:1px solid #e2e8f0;border-radius:12px}
.ss-admin.ss-embedded .ss-editor{height:520px}
.ss-admin.ss-embedded p{font-size:13px;color:var(--ss-ui-muted);margin:0 0 12px}
.ss-admin.ss-embedded .ss-editor-caption{font-size:12px;margin:10px 0 0}
.ss-embedded-toolbar{display:flex;align-items:center;flex-wrap:wrap;gap:10px;margin-top:12px}
.ss-settings-layout.is-ready{display:grid;grid-template-columns:240px minmax(0,1fr);gap:24px;align-items:start}
.ss-settings-content{min-width:0}
.ss-admin.ss-admin .ss-settings-sidebar{background:#fff;border:1px solid #e2e8f0;border-radius:12px}
.ss-settings-layout.is-ready .ss-settings-sidebar{position:sticky;top:52px;max-height:calc(100vh - 68px);overflow-y:auto}
.ss-admin.ss-admin .ss-settings-nav{padding:8px}
.ss-settings-nav-heading{padding:12px 12px 16px;font-size:13px;font-weight:600;color:#334155}
.ss-settings-nav-heading span{display:block;font-size:12px;font-weight:400;color:var(--ss-ui-muted);margin-top:4px}
.ss-settings-nav [role=tablist]{display:flex;flex-direction:column;gap:4px}
.ss-admin.ss-admin .ss-settings-nav button{justify-content:flex-start;width:100%;padding:0 12px;border:0;background:transparent;color:var(--ss-ui-muted);font-weight:500}
.ss-admin.ss-admin .ss-settings-nav button:hover{background:#f1f5f9;color:#334155}
.ss-admin.ss-admin .ss-settings-nav button[aria-selected=true]{background:#eff6ff;color:#2563eb;font-weight:600}
.ss-settings-nav .dashicons{font-size:17px;width:18px;height:18px;line-height:18px}
.ss-admin.ss-admin .ss-settings-sidebar .ss-settings-save{position:static;display:flex;flex-direction:column;align-items:stretch;gap:10px;border-top:1px solid #e8edf4;padding:16px;margin:0}
.ss-settings-sidebar .ss-settings-save>span{order:2;margin:0;line-height:1.7}
.ss-admin.ss-admin .ss-update-option{border-radius:var(--ss-ui-card-radius)}
.ss-admin.ss-admin .ss-update-option input[type=checkbox]{margin-top:12px}
.ss-admin.ss-admin .ss-settings-layout.is-ready .ss-settings-panel{margin-top:0}
.ss-mail-guide{padding:16px 20px;border:1px solid #cfe1fb;border-radius:var(--ss-ui-radius);background:#f4f8ff;color:#334155;font-size:13px;line-height:1.8}.ss-mail-guide ol{margin:0 0 14px 21px;padding:0}.ss-mail-guide li{padding-left:4px;margin:7px 0}.ss-mail-guide a{font-size:12px}.ss-mail-guide summary,.ss-mail-config-panel summary{cursor:pointer;font-weight:600;color:#334155}.ss-mail-guide p{font-size:13px;line-height:1.8;overflow-wrap:anywhere}.ss-mail-clear{display:flex;align-items:flex-start;gap:8px;font-size:12px;line-height:1.7;color:var(--ss-ui-muted)}.ss-mail-clear input{flex-shrink:0}.ss-mail-notice{padding:12px 16px;margin-bottom:18px;border:1px solid #bfdbfe;border-radius:var(--ss-ui-radius);background:#eff6ff;color:#1e40af;font-size:13px}.ss-mail-config-panel input[readonly]{background:#f1f5f9;font-size:12px}.ss-mail-guide [hidden],.ss-mail-config-panel [hidden]{display:none!important}
.ss-mail-provider-intro{display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap;padding-bottom:14px;border-bottom:1px solid #e8edf4}.ss-mail-provider-intro strong{display:block;color:#263449;font-size:var(--fs-15);line-height:20px}.ss-mail-provider-intro span{display:block;color:var(--ss-ui-muted);font-size:12px;line-height:18px;margin-top:3px}.ss-mail-provider-intro .ss-mail-provider-secure{display:inline-flex;align-items:center;gap:5px;padding:5px 9px;border-radius:999px;background:#eff6ff;color:#2563eb;font-size:var(--fs-12);font-weight:600;margin:0}.ss-mail-providers{display:grid;grid-template-columns:repeat(auto-fit,minmax(132px,1fr));gap:10px}.ss-mail-provider-card{position:relative;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:8px;min-height:112px;padding:12px 8px 10px;border:1px solid #dfe6f0;border-radius:var(--ss-ui-radius);background:#fff;color:#475569;cursor:pointer;transition:border-color .15s,box-shadow .15s,background-color .15s,transform .15s}.ss-mail-provider-card:hover{border-color:#9db8ef;background:#f8fbff;transform:translateY(-1px)}.ss-mail-provider-card.is-selected{border-color:#3b82f6;background:#f5f9ff;box-shadow:0 0 0 2px #3b82f622}.ss-admin.ss-admin .ss-mail-provider-card input[type=radio]{position:absolute;opacity:0;width:1px;height:1px;margin:0;pointer-events:none}.ss-mail-provider-card:focus-within{outline:2px solid var(--ss-ui-primary);outline-offset:2px}.ss-mail-provider-logo{display:flex;align-items:center;justify-content:center;width:100px;height:44px;border-radius:var(--ss-ui-radius);background:#f8fafc;color:var(--ss-ui-muted);font-size:17px;font-weight:800;letter-spacing:-.04em;line-height:1}.ss-mail-provider-logo-svg{display:block;width:96px;height:44px;max-width:100%;max-height:100%}.ss-mail-provider-none{color:#94a3b8;font-size:18px;font-weight:700;line-height:1}.ss-mail-provider-card.is-selected .ss-mail-provider-logo{background:#eaf2ff}.ss-mail-logo-sendlayer{color:#6b66c6}.ss-mail-logo-smtpcom{font-size:13px;color:#455b73}.ss-mail-logo-brevo{color:#13a886}.ss-mail-logo-amazon_ses{color:#111827}.ss-mail-logo-gmail{color:#4285f4}.ss-mail-logo-mailgun{color:#e65b3a}.ss-mail-logo-mailjet{color:#7667e8}.ss-mail-logo-mailersend{color:#438fe1}.ss-mail-logo-microsoft365{color:#3b82f6}.ss-mail-logo-postmark{color:#576574}.ss-mail-logo-resend{color:#1f2937}.ss-mail-logo-sendgrid{color:#2d6cdf}.ss-mail-logo-smtp2go{color:#4c8795}.ss-mail-logo-sparkpost{color:#f06a45}.ss-mail-logo-zoho{color:#e34b36}.ss-mail-provider-label{font-size:12px;font-weight:600;line-height:17px;text-align:center;white-space:nowrap}.ss-mail-provider-card em{position:absolute;top:5px;right:5px;padding:2px 6px;border-radius:4px;background:#fff7ed;border:1px solid #fed7aa;color:#c2410c;font-size:11px;font-style:normal;font-weight:700;line-height:16px}.ss-mail-provider-description{min-height:20px;margin-top:-2px}.ss-mail-config-panel{padding:16px;border:1px solid #e3eaf3;border-radius:var(--ss-ui-radius);background:#fbfdff}.ss-mail-config-heading{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:14px}.ss-mail-config-heading strong{font-size:13px;color:#334155}.ss-mail-config-heading span{font-size:12px;color:var(--ss-ui-muted)}.ss-mail-sender-fields{background:#f8fafc}
@media(max-width:900px){.ss-settings-layout.is-ready{grid-template-columns:minmax(0,1fr);gap:16px}.ss-admin.ss-admin .ss-settings-sidebar{position:static;max-height:none;overflow:visible}.ss-admin.ss-admin .ss-settings-nav{padding:6px}.ss-settings-nav-heading{display:none}.ss-settings-nav [role=tablist]{display:grid;grid-template-columns:repeat(auto-fit,minmax(126px,1fr));gap:6px;overflow:visible}.ss-admin.ss-admin .ss-settings-nav button{width:100%;height:auto;min-height:40px;padding:7px 10px;white-space:normal;line-height:1.35;text-align:left}.ss-admin.ss-admin .ss-settings-sidebar .ss-settings-save{flex-direction:row;align-items:center;flex-wrap:wrap;padding:12px 16px}.ss-settings-sidebar .ss-settings-save>span{order:0;flex:1;min-width:130px}}
.ss-admin .ss-notice{display:flex;align-items:flex-start;gap:10px;margin:0 0 16px;padding:12px 16px;border:1px solid var(--ss-ui-border);border-radius:var(--ss-ui-radius);background:var(--ss-ui-surface);color:var(--ss-ui-text);font-size:13px;line-height:1.65}
.ss-admin .ss-notice p{margin:0}.ss-admin .ss-notice a{color:inherit;text-decoration:underline}
.ss-admin .ss-notice--success{background:#f0fdf4;border-color:#bbf7d0;color:#166534}
.ss-admin .ss-notice--info{background:#eff6ff;border-color:#bfdbfe;color:#1e40af}
.ss-admin .ss-notice--warning{background:#fffbeb;border-color:#fde68a;color:#92400e}
.ss-admin .ss-notice--error{background:#fef2f2;border-color:#fecaca;color:#991b1b}
.ss-admin .vela-inquiry-filters{display:flex;flex-wrap:wrap;gap:8px}
@media(max-width:782px){.ss-admin .vela-inquiry-filters{flex-wrap:nowrap;overflow-x:auto;padding-bottom:4px;scrollbar-width:none}.ss-admin .vela-inquiry-filters::-webkit-scrollbar{display:none}.ss-admin .vela-inquiry-filters .ss-filter{flex:0 0 auto}}
.ss-admin .vela-inquiry-table{width:100%;border-collapse:collapse;font-size:13px}
@media(max-width:782px){
.ss-admin .vela-inquiry-table{display:block}
.ss-admin .vela-inquiry-table thead{display:none}
.ss-admin .vela-inquiry-table tbody{display:block}
.ss-admin .vela-inquiry-table tr{display:grid;grid-template-columns:auto minmax(0,1fr) auto;gap:2px 10px;align-items:start;padding:12px 16px;border-top:1px solid #edf1f6}
.ss-admin .vela-inquiry-table td{padding:0;border:0;display:block;min-width:0}
.ss-admin .vela-inq-check{grid-area:1/1}
.ss-admin .vela-inq-customer{grid-area:1/2}
.ss-admin .vela-inq-status{grid-area:1/3;justify-self:end;text-align:right}
.ss-admin .vela-inq-subject{grid-area:2/1/3/4}
.ss-admin .vela-inq-time{grid-area:3/1/4/3;font-size:12px}
.ss-admin .vela-inq-action{grid-area:3/3/4/4;justify-self:end}
.ss-admin .vela-inquiry-table--readonly .vela-inq-customer{grid-area:1/1/2/3}
.ss-admin .vela-inquiry-table tr:hover{background:var(--ss-ui-surface)}
.ss-admin .vela-inquiry-table tr:has(td[colspan]){display:block;padding:0}
.ss-admin .vela-inquiry-table td[colspan]{display:block;width:auto;padding:32px 16px;text-align:center}
}
@media(max-width:1100px){.ss-admin .px-8{padding-left:20px;padding-right:20px}.ss-model-advanced .grid-cols-3{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:782px){.ss-admin{margin:16px 10px 88px 0}.ss-ph-inner{padding:16px;gap:12px}.ss-admin .ss-ph-right{display:none}.ss-page-header .ss-ph-title{font-size:21px}.ss-stat-pill{padding:8px 12px;min-width:58px}.ss-admin.ss-admin :is(.ss-tabs,.ss-hub-nav){flex-wrap:nowrap;overflow-x:auto;padding:5px}.ss-admin.ss-admin :is(.ss-tabs,.ss-hub-nav)>:is(a,button){flex-shrink:0;padding:0 13px}.ss-admin.ss-admin :is(.ss-card-header,.ss-card-body){padding:16px}.ss-admin .ss-model-discovery{padding:16px}.ss-admin.ss-admin :is(.ss-card-body,.ss-model-advanced>div).grid{grid-template-columns:minmax(0,1fr)}.ss-admin.ss-admin .ss-card-body>[class~="md:col-span-2"]{grid-column:auto}.ss-admin.ss-admin .ss-model-advanced .grid-cols-3{grid-template-columns:repeat(2,minmax(0,1fr))}.ss-admin.ss-admin .ss-card-body>div{min-width:0}.ss-admin.ss-embedded{margin:0;padding:12px}.ss-model-advanced summary span{display:block;margin:3px 0 0}}
@media(max-width:1023px){.ss-admin{margin-bottom:88px}.ss-admin .vela-mobile-save-dock{display:grid;grid-template-columns:repeat(auto-fit,minmax(0,1fr));gap:8px;position:fixed;right:calc(8px + env(safe-area-inset-right,0px));bottom:calc(8px + env(safe-area-inset-bottom,0px));left:calc(8px + env(safe-area-inset-left,0px));width:auto;max-width:calc(100vw - 16px);box-sizing:border-box;z-index:100000;padding:8px;border:1px solid #d8e0eb;border-radius:12px;background:#fffffff2;box-shadow:0 12px 32px #0f172a2e;backdrop-filter:blur(8px)}.ss-admin .vela-mobile-save-dock .ss-button{width:100%;min-width:0;height:auto;min-height:42px;padding:7px 6px;white-space:normal;overflow-wrap:anywhere;font-size:12px;line-height:1.35}}
@media(prefers-reduced-motion:reduce){.ss-admin *{transition:none!important}}










/* Vela UI system v2 — shared tokens and interaction language. */
.ss-admin{--ss-ui-primary:#087e8b;--ss-ui-primary-hover:#066874;--ss-ui-text:#233247;--ss-ui-muted:#5d6b7e;--ss-ui-border:#d7e0e8;--ss-ui-surface:#f4f7f8;--ss-ui-radius:10px;--ss-ui-card-radius:16px;background:#f5f7f8;color:var(--ss-ui-text);font-size:14px;line-height:1.65}
body.toplevel_page_vela,body[class*="vela_page_"],body.vela-backup-report,#wpwrap:has(.ss-admin){background:#f5f7f8}
#wpwrap:has(.ss-admin){min-height:100vh}
.ss-admin :is(h1,h2,h3,h4){color:#17283c;letter-spacing:-.015em}
.ss-admin .ss-page-header{background:linear-gradient(112deg,#10243a 0%,#173c50 62%,#126976 100%);border:1px solid #234c61;border-radius:18px;box-shadow:0 12px 28px #10243a18;overflow:hidden}
.ss-ph-inner{padding:24px 32px}.ss-page-header .ss-ph-title{font-size:clamp(21px,2vw,27px);letter-spacing:-.025em}.ss-page-header .ss-ph-sub{color:#d1e1e7;font-size:14px}
.ss-ph-right{display:flex;flex-wrap:wrap;gap:8px;align-items:center}.ss-stat-pill{min-width:78px;padding:9px 14px;border-radius:12px;background:#ffffff12;border-color:#ffffff2e}.ss-stat-pill b{font-size:20px}.ss-stat-pill span{color:#d1e1e7}
.ss-admin .ss-card{border-color:#dce4e9;border-radius:16px;box-shadow:0 2px 8px #142c4010;transition:border-color .16s,box-shadow .16s,transform .16s}
.ss-admin a.ss-card{color:inherit}.ss-admin a.ss-card:hover{border-color:#66aeb5;box-shadow:0 10px 24px #173c5017;transform:translateY(-2px)}.ss-admin a.ss-card:focus-visible{outline:3px solid #38a6ad;outline-offset:3px}
.ss-admin.ss-admin .ss-card-header{background:#f7f9fa;border-color:#e5ebef}.ss-admin.ss-admin .ss-card-header h2,.ss-admin.ss-admin .ss-card>h2:not([class]){color:#17283c}
.ss-admin.ss-admin :where(input:not([type=checkbox]):not([type=radio]):not([type=hidden]):not([type=file]):not([type=submit]),select,textarea){border-color:#cbd7df;border-radius:10px;font-size:14px}
.ss-admin.ss-admin :where(input:not([type=checkbox]):not([type=radio]):not([type=hidden]):not([type=file]):not([type=submit]),select:not([size])){min-height:42px;height:42px}
.ss-admin.ss-admin :where(button,.ss-button,a.button,input[type=submit]):not(:where(.ss-tab,.ss-copy-ph,.vela-toggle-button)){min-height:42px;height:auto;border-radius:10px;font-size:14px;white-space:normal;text-align:center}
.ss-admin.ss-admin :is(.ss-tabs,.ss-hub-nav){gap:6px;padding:7px;border-color:#dce4e9;border-radius:14px;background:#fff;box-shadow:0 2px 8px #142c4008}
.ss-admin.ss-admin :is(.ss-tabs,.ss-hub-nav)>:is(a,button){min-height:42px;height:auto;border-radius:10px;padding:8px 15px;white-space:nowrap}
.ss-admin.ss-admin :is(.ss-tabs,.ss-hub-nav)>:is([aria-current=page],[aria-pressed=true],[aria-selected=true],.bg-blue-600){background:#dff1f1;color:#075c66;box-shadow:inset 0 0 0 1px #9acbce}
.ss-admin.ss-admin .ss-button-primary,.ss-admin.ss-admin .button-primary{background:#087e8b;border-color:#087e8b}.ss-admin.ss-admin .ss-button-primary:hover,.ss-admin.ss-admin .button-primary:hover{background:#066874;border-color:#066874}
.ss-admin.ss-admin .ss-settings-nav button[aria-selected=true]{background:#e4f3f3;color:#075c66}.ss-admin .ss-notice{border-radius:12px}
.ss-admin .ss-settings-layout.is-ready{gap:20px}.ss-admin.ss-admin .ss-settings-sidebar{border-color:#dce4e9;border-radius:16px;box-shadow:0 2px 8px #142c4008}
.ss-admin.ss-admin table{font-size:14px}.ss-admin.ss-admin th{background:#f4f7f8;color:#526477}.ss-admin.ss-admin td{border-color:#e8edf0}
.ss-admin .ss-dashboard-group{margin:26px 0 0}.ss-admin .ss-dashboard-group-head{display:flex;align-items:baseline;gap:12px;margin:0 0 12px;padding:0 2px}.ss-admin .ss-dashboard-group-head h2{margin:0;font-size:17px;line-height:1.4}.ss-admin .ss-dashboard-group-head p{margin:0;color:var(--ss-ui-muted);font-size:13px}
.ss-admin .ss-dashboard-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px}.ss-admin .ss-dashboard-card-primary{grid-column:1/-1;min-height:132px}
.ss-admin .ss-dashboard-layout{display:grid;grid-template-columns:minmax(0,1.3fr) minmax(310px,.9fr);align-items:start;gap:22px}.ss-admin .ss-dashboard-column{display:flex;min-width:0;flex-direction:column;gap:22px}.ss-admin .ss-dashboard-column .ss-dashboard-group{margin:0}.ss-admin .ss-dashboard-column .ss-dashboard-grid{grid-template-columns:minmax(0,1fr)}.ss-admin .ss-dashboard-column .ss-dashboard-card-primary{grid-column:auto}.ss-admin .ss-dashboard-column-operations .ss-card{min-height:0}
.ss-admin .ss-dashboard-steps{padding:20px 22px}.ss-admin .ss-dashboard-steps h2{margin:0 0 14px}.ss-admin .ss-dashboard-steps ol{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px 20px;margin:0;padding:0;list-style:none}.ss-admin .ss-dashboard-steps li{display:flex;align-items:flex-start;gap:10px;color:#526477}
.ss-admin .ss-dashboard-steps .ss-step-number{display:grid;place-items:center;flex:0 0 26px;width:26px;height:26px;border-radius:50%;background:#dff1f1;color:#075c66;font-size:12px;font-weight:700}
.ss-admin .ss-page-header .ss-stat-pill{flex:0 0 auto}
.ss-admin :is(.ss-card,details,.ss-notice,.ss-warn-banner){scroll-margin-top:24px}
@media(max-width:1100px){.ss-admin .ss-dashboard-layout{grid-template-columns:minmax(0,1fr);gap:18px}.ss-admin .ss-dashboard-column-operations{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));align-items:start;gap:18px}.ss-admin .ss-dashboard-column-operations .ss-dashboard-group-head{grid-column:1/-1}.ss-admin .ss-dashboard-column-operations .ss-dashboard-grid{grid-column:auto}.ss-admin .ss-dashboard-column-operations .ss-dashboard-group{display:contents}}
@media(max-width:782px){.ss-admin .ss-dashboard-column-operations{display:flex;flex-direction:column;gap:18px}.ss-admin .ss-dashboard-column-operations .ss-dashboard-group{display:block}.ss-admin .ss-dashboard-column .ss-dashboard-grid{grid-template-columns:minmax(0,1fr)}}
@media(max-width:782px){.ss-admin{margin:14px 10px 88px 0}.ss-ph-inner{padding:18px 16px;align-items:flex-start}.ss-ph-heading{align-items:flex-start}.ss-ph-right{display:grid!important;grid-template-columns:repeat(2,minmax(0,1fr));width:100%;gap:8px}.ss-stat-pill{min-width:0;text-align:left;padding:8px 10px}.ss-stat-pill b{font-size:18px}.ss-stat-pill span{font-size:11px}.ss-admin .ss-dashboard-grid,.ss-admin .ss-dashboard-steps ol{grid-template-columns:minmax(0,1fr)}.ss-admin .ss-dashboard-card-primary{grid-column:auto}.ss-admin .ss-dashboard-group-head{display:block}.ss-admin .ss-dashboard-group-head p{margin-top:3px}.ss-admin.ss-admin .ss-card-header,.ss-admin.ss-admin .ss-card-body{padding:16px}.ss-admin.ss-admin :is(.ss-tabs,.ss-hub-nav)>:is(a,button){min-height:44px}}
@media(prefers-reduced-motion:reduce){.ss-admin .ss-card,.ss-admin a.ss-card{transition:none}}
        </style>
        <?php
    }

    public static function open() {
        echo '<div class="ss-admin">';
    }

    public static function close() {
        echo '</div>';
    }

    /**
     * 统一的顶部横幅：全宽无圆角，内层与内容区同宽对齐。纯 CSS 渲染。
     */
    public static function page_header($title, $subtitle = '', $right = '') {
        ?>
        <div class="ss-page-header">
            <div class="ss-ph-inner">
                <div class="ss-ph-heading">
                    <img class="ss-ph-brand" src="<?php echo esc_url(VELA_URL . 'assets/brand/vela-icon.svg'); ?>" width="44" height="44" alt="">
                    <div>
                    <h1 class="ss-ph-title"><?php echo esc_html($title); ?></h1>
                    <?php if ($subtitle !== '') : ?>
                        <p class="ss-ph-sub"><?php echo esc_html($subtitle); ?></p>
                    <?php endif; ?>
                    </div>
                </div>
                <?php if ($right !== '') : ?>
                    <div class="ss-ph-right"><?php echo $right; ?></div>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }

    /**
     * 内容区容器：与顶部横幅内层完全对齐。
     */
    public static function content_open($class = '') {
        echo '<div class="' . esc_attr(trim(self::WIDTH . ' ' . $class)) . '">';
    }

    public static function content_close() {
        echo '</div>';
    }

    /**
     * 仪表盘统计胶囊（纯 CSS）。
     */
    public static function stat_pill($value, $label) {
        return '<div class="ss-stat-pill"><b>' . esc_html($value) . '</b><span>' . esc_html($label) . '</span></div>';
    }
}
