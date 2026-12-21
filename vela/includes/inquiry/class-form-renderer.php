<?php
if (!defined('ABSPATH')) exit;

/** Final Vela shell pass. Keep original byte ranges outside opted-in forms intact. */
final class Vela_Inquiry_Form_Renderer {
    private const FIELDS = ['action', 'secret', 'page_url', '_wp_http_referer'];
    private const TEMP = ['vela_inquiry','vela_preview','vela_revision','vela_preview_nonce','vela_release_preview',
        'vela_release_nonce','vela_release_view','preview','preview_id','preview_nonce','_wpnonce','_wp_http_referer'];

    public static function example() {
        return <<<'HTML'
<form id="products-quote" method="post" action="{{inquiry_url}}" enctype="multipart/form-data" data-vela-inquiry data-yv-inquiry>
  {{inquiry_fields}}
  <input type="hidden" name="source" value="product">
  <input type="hidden" name="subject" value="Product enquiry">
  <label>Full name * <input name="name" autocomplete="name" required></label>
  <label>Email * <input type="email" name="email" autocomplete="email" required></label>
  <label>Company <input name="company" autocomplete="organization"></label>
  <label>Phone / WhatsApp <input type="tel" name="phone" autocomplete="tel"></label>
  <label>Country / region <input name="country" autocomplete="country-name"></label>
  <label>Project requirements * <textarea name="message" required></textarea></label>
  <label>Attachments <input type="file" name="vela_files[]" multiple></label>
  <button type="submit">Request a Free Quote</button>
</form>
HTML;
    }

    public static function status_label() {
        $saved = (array) get_option('vela_inquiry_settings', []);
        if (!Vela_Features::on('inquiries', true)) return '询盘接收已暂停，请在工作流中开启。';
        if (self::submission_value($saved) === '') return '缺少公开提交字段，请填写并保存。';
        return ($saved['auto_forms'] ?? true) ? '已开启，将在前台输出时自动补齐。' : '自动配置已关闭，完整手写表单仍可提交。';
    }

    public static function submission_value(array $saved) {
        return is_string($saved['secret'] ?? null) ? trim($saved['secret']) : '';
    }

    /** Build from the configured origin. REQUEST_URI already includes the home subdirectory. */
    private static function current_url() {
        $home = wp_parse_url(home_url('/'));
        $uri = wp_unslash($_SERVER['REQUEST_URI'] ?? '');
        if (!preg_match('~^/(?!/)~', $uri)) return home_url('/');
        $origin = $home['scheme'] . '://' . $home['host'] . (isset($home['port']) ? ':' . $home['port'] : '');
        return self::return_url($origin . $uri);
    }

    public static function return_url($url) {
        $fallback = home_url('/');
        if (!is_string($url) || $url === '' || strpos($url, '\\') !== false) return $fallback;
        $home = wp_parse_url($fallback);
        $parts = wp_parse_url($url);
        if (!$parts || isset($parts['user']) || isset($parts['pass'])) return $fallback;
        if (isset($parts['host'])) {
            if (strcasecmp($parts['host'], $home['host']) || ($parts['scheme'] ?? '') !== $home['scheme']
                || ($parts['port'] ?? null) !== ($home['port'] ?? null)) return $fallback;
        } elseif (!preg_match('~^/(?!/)~', $url)) return $fallback;
        $path = $parts['path'] ?? '/';
        if (strpos(trailingslashit($path), trailingslashit($home['path'] ?? '/')) !== 0) return $fallback;
        return esc_url_raw(remove_query_arg(self::TEMP, $url));
    }

    private static function endpoint($url, $modern) {
        $url = trim($url);
        if (preg_match('/^\{\{\s*inquiry_url\s*\}\}$/D', $url)) return true;
        $admin = admin_url('admin-post.php');
        return in_array($url, [$admin, wp_parse_url($admin, PHP_URL_PATH), '/wp-admin/admin-post.php',
            '{{home_url}}wp-admin/admin-post.php', home_url('/wp-admin/admin-post.php'),
            wp_parse_url(home_url('/wp-admin/admin-post.php'), PHP_URL_PATH)], true);
    }

    // Match whole attribute values, including embedded > and attribute-looking text.
    private static function attributes($tag) {
        $values = $spans = [];
        preg_match('/^<[a-z]+/i', $tag, $name);
        $pos = strlen($name[0]);
        while (preg_match('~\G\s+([^\s/>="\']+)(?:\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+))?~', $tag, $m, 0, $pos)) {
            $key = strtolower($m[1]);
            if (isset($values[$key])) return null;
            $raw = $m[2] ?? '';
            if ($raw !== '' && ($raw[0] === '"' || $raw[0] === "'")) $raw = substr($raw, 1, -1);
            $values[$key] = html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $spans[$key] = [$pos, strlen($m[0])];
            $pos += strlen($m[0]);
        }
        if (!preg_match('~^\s*/?>$~D', substr($tag, $pos))) return null;
        return [$values, $spans];
    }

    private static function change($tag, array $changes) {
        list(, $spans) = self::attributes($tag);
        foreach (array_reverse($spans, true) as $key=>$span) {
            if (array_key_exists($key, $changes)) $tag = substr_replace($tag, '', $span[0], $span[1]);
        }
        $suffix = '';
        foreach ($changes as $name=>$value) {
            if ($value !== null) $suffix .= ' ' . $name . '="' . esc_attr($value) . '"';
        }
        return rtrim(preg_replace('~/?>$~D', '', $tag)) . $suffix . '>';
    }

    /** Tokenize once, retaining offsets. Never parse script strings, examples or attributes as HTML. */
    private static function scan($html) {
        $forms = $linked = $opaque = [];
        $open = null;
        $head = null;
        $pos = 0;
        $pattern = '~<!--(?:[\s\S]*?)(?:-->|\z)|<![^>]*>|</?([a-z][a-z0-9:-]*)(?=[\s/>])(?:[^<>"\']++|"[^"]*"|\'[^\']*\')*>|\{\{\s*inquiry_fields\s*\}\}~i';
        while (preg_match($pattern, $html, $tok, PREG_OFFSET_CAPTURE, $pos)) {
            list($tag, $start) = $tok[0];
            $pos = $start + strlen($tag);
            if ($tag[0] === '{') {
                if (!$opaque && $open !== null) $open['slots'][$start] = $tag;
                continue;
            }
            if (!isset($tok[1])) continue;
            $name = strtolower($tok[1][0]);
            $closing = $tag[1] === '/';
            if (!$closing && in_array($name, ['script','style','textarea','title','xmp','iframe','noembed','noframes','noscript'], true)) {
                if (!preg_match('~</' . $name . '\s*>~i', $html, $end, PREG_OFFSET_CAPTURE, $pos)) break;
                $pos = $end[0][1] + strlen($end[0][0]);
                if ($name !== 'textarea') continue;
            }
            if (in_array($name, ['pre','code','template','samp'], true)) {
                if (!$closing) $opaque[] = $name;
                elseif (end($opaque) === $name) array_pop($opaque);
                continue;
            }
            if ($opaque) continue;
            if ($closing) {
                if ($name === 'head') $head = $start;
                if ($name === 'form' && $open !== null) {
                    if (!$open['skip']) {
                        $open['end'] = $start;
                        $forms[] = $open;
                    }
                    $open = null;
                }
                continue;
            }
            if (!in_array($name, ['form','input','button','textarea','select'], true)) continue;
            $parsed = self::attributes($tag);
            $attrs = $parsed[0] ?? [];
            if ($name === 'form') {
                if ($open !== null) { $open['skip'] = true; continue; }
                $open = ['start'=>$start,'tag'=>$tag,'attrs'=>$attrs,'controls'=>[],'slots'=>[],
                    'skip'=>isset($attrs['data-vela-form-state']) || (!isset($attrs['data-vela-inquiry']) && !isset($attrs['data-yv-inquiry'])
                        && (strtolower($attrs['method'] ?? '') !== 'post' || !self::endpoint($attrs['action'] ?? '', false)))];
                continue;
            }
            if ($parsed === null) {
                if ($open !== null) $open['skip'] = true;
                continue;
            }
            $control = [$name, $tag, $attrs];
            if (isset($attrs['form'])) $linked[$attrs['form']][$start] = $control;
            elseif ($open !== null && !$open['skip']) $open['controls'][$start] = $control;
        }
        return [$forms, $linked, $head];
    }

    private static function configure($form, $linked, $state, $secret, $url, $antispam, $captcha_provider = '', $captcha_site_key = '') {
        $a = $form['attrs'];
        $modern = isset($a['data-vela-inquiry']) || preg_match('/^\{\{\s*inquiry_url\s*\}\}$/D', $a['action'] ?? '');
        if (strtolower($a['method'] ?? '') !== 'post' || !self::endpoint($a['action'] ?? '', $modern)) return [];
        $controls = $form['controls'];
        if (!empty($a['id'])) $controls += $linked[$a['id']] ?? [];
        $fields = $product_fields = $edits = [];
        $live = $state === 'live';
        $endpoint = $live ? admin_url('admin-post.php') : 'about:blank';
        $submit_start = null;
        foreach ($form['controls'] as $control_start=>$control) {
            list($control_type, , $control_attrs) = $control;
            if (isset($control_attrs['disabled'])) continue;
            $button_type = strtolower($control_attrs['type'] ?? ($control_type === 'button' ? 'submit' : ''));
            if (($control_type === 'button' && $button_type === 'submit')
                || ($control_type === 'input' && in_array($button_type, ['submit','image'], true))) {
                $submit_start = $control_start;
                break;
            }
        }
        foreach ($controls as $start=>list($type, $tag, $attrs)) {
            if (isset($attrs['formmethod']) && strtolower($attrs['formmethod']) !== 'post') return [];
            if (isset($attrs['formaction']) && !self::endpoint($attrs['formaction'], $modern)) return [];
            if (isset($attrs['formaction']) || isset($attrs['formmethod'])) {
                $edits[$start] = [$tag, self::change($tag, ['formaction'=>null,'formmethod'=>null])];
            }
            $key = $attrs['name'] ?? '';
            if ($key === 'product_id') {
                if ($type === 'input' && strtolower($attrs['type'] ?? '') === 'hidden') $product_fields[$start] = [$start, $tag, $attrs['value'] ?? ''];
                continue;
            }
            if (!in_array($key, self::FIELDS, true)) continue;
            if ($type !== 'input' || strtolower($attrs['type'] ?? '') !== 'hidden' || isset($attrs['disabled'])) return [];
            $value = $attrs['value'] ?? '';
            if ($key === 'action' && $value !== 'vela_inquiry' && (!$modern || $value !== '')) return [];
            if (isset($fields[$key])) {
                $old = $fields[$key][2];
                if ($old !== '' && $value !== '' && $old !== $value) return [];
                if ($value === '' || $old !== '') { $edits[$start] = [$tag, '']; continue; }
                $edits[$fields[$key][0]] = [$fields[$key][1], ''];
            }
            $fields[$key] = [$start, $tag, $value];
        }
        if (!$modern && !isset($fields['action'])) return [];
        $fixed = [];
        foreach (['secret'=>'inquiry_secret','page_url'=>'current_url'] as $key=>$var) {
            $value = trim($fields[$key][2] ?? '');
            if ($value !== '' && !preg_match('/^\{\{\s*' . $var . '\s*\}\}$/D', $value)) $fixed[$key] = $value;
        }
        if ($state === 'off') {
            if (isset($fixed['secret']) && ($fields['action'][2] ?? '') === 'vela_inquiry' && strpos($a['action'], '{{') === false) return [];
            $state = 'unavailable';
        }
        $values = ['action'=>'vela_inquiry','secret'=>$fixed['secret'] ?? $secret,'page_url'=>$fixed['page_url'] ?? $url,'_wp_http_referer'=>$url];
        $extra = '';
        foreach ($values as $key=>$value) {
            if (isset($fields[$key])) {
                list($start, $tag) = $fields[$key];
                $edits[$start] = [$tag, $live ? self::change($tag, ['value'=>$value]) : ''];
            } elseif ($live) {
                $extra .= '<input type="hidden" name="' . $key . '" value="' . esc_attr($value) . '">';
            }
        }
        if ($live && class_exists('Vela_Content')) {
            $product_type = Vela_Content::post_type('product');
            $current_id = function_exists('get_queried_object_id') ? (int) get_queried_object_id() : 0;
            $current = $current_id && function_exists('get_post') ? get_post($current_id) : null;
            if ($current && ($current->post_type ?? '') === $product_type && get_post_status($current_id) === 'publish') {
                foreach ($product_fields as list($start, $tag)) {
                    $edits[$start] = [$tag, ''];
                }
                $extra .= '<input type="hidden" name="product_id" value="' . (int) $current_id . '">';
            } elseif (!$product_fields && post_type_exists($product_type)) {
                $products = get_posts(['post_type'=>$product_type, 'post_status'=>'publish', 'numberposts'=>-1,
                    'orderby'=>'title', 'order'=>'ASC', 'suppress_filters'=>false]);
                if ($products) {
                    $extra .= '<label class="vela-inquiry-product">产品（可选）<select name="product_id"><option value="0">普通咨询 / 不选择产品</option>';
                    foreach ($products as $product) {
                        $extra .= '<option value="' . (int) $product->ID . '">' . esc_html(get_the_title($product)) . '</option>';
                    }
                    $extra .= '</select></label>';
                }
            }
        }
        if ($live && $antispam) {
            $extra .= '<div aria-hidden="true" style="position:absolute!important;left:-10000px!important;width:1px!important;height:1px!important;overflow:hidden!important" tabindex="-1"><label>Leave this field empty<input type="text" name="' . Vela_Inquiry_Antispam::HONEYPOT_FIELD . '" value="" autocomplete="off" tabindex="-1"></label></div>';
            $extra .= '<input type="hidden" name="' . Vela_Inquiry_Antispam::TOKEN_FIELD . '" value="' . esc_attr(Vela_Inquiry_Antispam::token()) . '">';
        }
        $captcha_widget = '';
        if ($live && $captcha_provider !== '' && $captcha_site_key !== '') {
            $site_key = esc_attr($captcha_site_key);
            if ($captcha_provider === 'turnstile') $captcha_widget = '<div class="cf-turnstile" data-sitekey="' . $site_key . '"></div>';
            elseif ($captcha_provider === 'hcaptcha') $captcha_widget = '<div class="h-captcha" data-sitekey="' . $site_key . '"></div>';
            else $captcha_widget = '<div class="g-recaptcha" data-sitekey="' . $site_key . '"></div>';
        }
        if (!$live) {
            $message = $state === 'preview' ? 'Preview only. This enquiry will not be sent.' : 'Online enquiries are temporarily unavailable. Please contact us by email or WhatsApp.';
            $extra = '<p role="status" data-vela-form-notice>' . $message . '</p>';
        }
        if ($captcha_widget !== '') {
            if ($submit_start !== null) {
                $submit_tag = $controls[$submit_start][1];
                if (isset($edits[$submit_start])) $edits[$submit_start][1] = $captcha_widget . $edits[$submit_start][1];
                else $edits[$submit_start] = [$submit_tag, $captcha_widget . $submit_tag];
            } elseif (isset($form['end'])) {
                $edits[$form['end']] = ['', $captcha_widget];
            } else {
                $extra .= $captcha_widget;
            }
        }
        foreach ($form['slots'] as $start=>$tag) $edits[$start] = [$tag, ''];
        $changes = ['action'=>$endpoint,'method'=>$live ? 'post' : 'dialog','enctype'=>'multipart/form-data','data-vela-form-state'=>$state,
            'data-vela-captcha'=>$live && $captcha_provider !== '' ? $captcha_provider : null];
        $edits[$form['start']] = [$form['tag'], self::change($form['tag'], $changes) . $extra];
        return $edits;
    }

    public static function render($html) {
        if (stripos($html, '<form') === false) return $html;
        list($forms, $linked, $head) = self::scan($html);
        if (!$forms) return $html;
        $saved = (array) get_option('vela_inquiry_settings', []);
        $secret = self::submission_value($saved);
        $state = ($saved['auto_forms'] ?? true) ? 'live' : 'off';
        if ($secret === '' || !Vela_Features::on('inquiries', true)) $state = 'unavailable';
        if (is_preview() || isset($_GET['vela_preview']) || isset($_GET['vela_release_preview']) || is_customize_preview()
            || wp_get_environment_type() === 'local') $state = 'preview';
        $url = self::current_url();
        $edits = [];
        $antispam = !array_key_exists('prescreen_enabled', $saved) || !empty($saved['prescreen_enabled']);
        $captcha_provider = Vela_Inquiry_Antispam::provider($saved);
        $captcha_site_key = trim((string) ($saved['prescreen_site_key'] ?? ''));
        foreach ($forms as $form) $edits += self::configure($form, $linked, $state, $secret, $url, $antispam, $captcha_provider, $captcha_site_key);
        if (!$edits) return $html;
        $captcha_scripts = [
            'turnstile'=>'https://challenges.cloudflare.com/turnstile/v0/api.js',
            'hcaptcha'=>'https://js.hcaptcha.com/1/api.js',
            'recaptcha'=>'https://www.google.com/recaptcha/api.js',
        ];
        $captcha_script = $state === 'live' && $captcha_provider !== '' && $captcha_site_key !== ''
            ? '<script async defer src="' . esc_url($captcha_scripts[$captcha_provider]) . '"></script>' : '';
        if ($head !== null) {
            $src = esc_url(VELA_URL . 'assets/inquiry-forms.js?ver=' . VELA_VERSION);
            $edits[$head] = ['', $captcha_script . '<script src="' . $src . '" id="vela-inquiry-forms"></script>'];
        } elseif ($captcha_script !== '') {
            $first = min(array_keys($edits));
            $edits[$first][1] = $captcha_script . $edits[$first][1];
        }
        ksort($edits, SORT_NUMERIC);
        $out = ''; $pos = 0;
        foreach ($edits as $start=>list($original, $replacement)) {
            $out .= substr($html, $pos, $start - $pos) . $replacement;
            $pos = $start + strlen($original);
        }
        return $out . substr($html, $pos);
    }
}
