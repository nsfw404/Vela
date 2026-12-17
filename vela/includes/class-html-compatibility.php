<?php
if (!defined('ABSPATH')) exit;

/** Preserve imported HTML and assemble MoRank production CSS once per document. */
final class Vela_HTML_Compatibility {

    public function __construct() {
        add_action('template_redirect', [$this, 'start'], 0);
    }

    public function start() {
        if (get_stylesheet() !== 'vela-shell' || is_feed() || is_robots() || is_trackback()) return;
        ob_start([__CLASS__, 'render_document']);
    }

    // Raw-text elements are opaque: HTML-looking strings inside JS/CSS are data.
    private static function token_pattern() {
        return '~<!--[\s\S]*?-->|<(script|style|textarea|title)\b(?:[^\'"<>]|"[^"]*"|\'[^\']*\')*>[\s\S]*?</\1\s*>|<!doctype\b[^>]*>|</?[a-z][a-z0-9:-]*\b(?:[^\'"<>]|"[^"]*"|\'[^\']*\')*>~i';
    }

    private static function attribute($tag, $name) {
        $pattern = '~\s' . preg_quote($name, '~') . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))~i';
        if (!preg_match($pattern, $tag, $match)) return '';
        return html_entity_decode($match[1] !== '' ? $match[1] : ($match[2] ?? '') . ($match[3] ?? ''), ENT_QUOTES, 'UTF-8');
    }

    private static function merge_attributes($tag, array $imports) {
        // Imported designs also use data-theme, direction and root IDs.
        foreach ($imports as $source) {
            preg_match_all('~\s((?:data-[a-z0-9_-]+|id|dir|lang))\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)~i', $source, $attributes);
            foreach ($attributes[0] as $index => $attribute) {
                $name = $attributes[1][$index];
                if (!preg_match('~\s' . preg_quote($name, '~') . '\s*=~i', $tag)) {
                    $tag = substr($tag, 0, -1) . $attribute . '>';
                }
            }
        }
        foreach (['class', 'style'] as $name) {
            $values = [];
            foreach (array_merge([$tag], $imports) as $source) {
                $value = trim(self::attribute($source, $name));
                if ($value !== '') $values[] = $value;
            }
            if (!$values) continue;
            $value = $name === 'class'
                ? implode(' ', array_unique(preg_split('/\s+/', implode(' ', $values))))
                : implode(';', array_map(function ($item) { return rtrim($item, ';'); }, $values));
            $tag = preg_replace('~\s' . $name . '\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)~i', '', $tag);
            $tag = substr($tag, 0, -1) . ' ' . $name . '="' . esc_attr($value) . '">';
        }
        return $tag;
    }

    /** Drop nested document shells, retaining assets and body/html styling. */
    private static function normalize_shells($html) {
        $root = ''; $body = ''; $root_imports = []; $body_imports = [];
        $head_seen = false; $imported_head = false; $doctype_seen = false;
        $html = preg_replace_callback(self::token_pattern(), function ($match) use (&$root, &$body, &$root_imports, &$body_imports, &$head_seen, &$imported_head, &$doctype_seen) {
            $token = $match[0];
            if (preg_match('~^<!doctype\b~i', $token)) {
                if ($doctype_seen) return '';
                $doctype_seen = true;
                return $token;
            }
            if (preg_match('~^<(html|body)\b~i', $token, $shell)) {
                if (strtolower($shell[1]) === 'html') {
                    if ($root === '') { $root = $token; return '<!--vela-root-->'; }
                    $root_imports[] = $token;
                } else {
                    if ($body === '') { $body = $token; return '<!--vela-body-->'; }
                    $body_imports[] = $token;
                }
                return '';
            }
            if (preg_match('~^</(?:html|body)\s*>~i', $token)) return '';
            if (preg_match('~^<head\b~i', $token)) {
                if (!$head_seen) { $head_seen = true; return $token; }
                $imported_head = true;
                return '';
            }
            if (preg_match('~^</head\s*>~i', $token) && $imported_head) {
                $imported_head = false;
                return '';
            }
            if ($imported_head && !preg_match('~^<(?:link|style|script)\b~i', $token)) return '';
            return $token;
        }, $html);
        if ($root !== '') $html = str_replace('<!--vela-root-->', self::merge_attributes($root, $root_imports), $html);
        if ($body !== '') $html = str_replace('<!--vela-body-->', self::merge_attributes($body, $body_imports), $html);
        return rtrim($html) . ($body !== '' ? "\n</body>" : '') . ($root !== '' ? "\n</html>" : '');
    }

    /** Only MoRank-labelled legacy packs receive selector escape repairs. */
    public static function repair_css($css) {
        $css = str_replace(['.group\\\\[open\\\\]', '.group\\[open\\]'], '.group[open]', $css);
        $css = preg_replace_callback('/\.([a-zA-Z0-9_\\\\:\/-]+)(?<!\\\\)\[([^\]]+)\]/s', function ($match) {
            $prefix = str_replace('\\', '', $match[1]);
            if (substr($prefix, -1) !== '-') return $match[0];
            $prefix = str_replace([':', '/'], ['\\:', '\\/'], $prefix);
            $inner = preg_replace('/(?<!\\\\)([#\.%,\(\)"\'])/', '\\\\$1', stripslashes($match[2]));
            return '.' . $prefix . '\\[' . $inner . '\\]';
        }, $css);
        $css = preg_replace('/\.((?:peer|group)(?:-[a-zA-Z0-9_]+)?)(?<!\\\\)\/([a-zA-Z0-9_-]+)(?<!\\\\):/i', '.$1\\/$2\\:', $css);
        $variants = '(?:sm|md|lg|xl|2xl|hover|focus|active|visited|disabled|checked|required|invalid|valid|placeholder|first|last|odd|even|open|focus-within|focus-visible|selection|group-hover|group-focus|group-open|group-focus-within|peer-hover|peer-focus|peer-checked|before|after)';
        for ($pass = 0; $pass < 10; $pass++) {
            $next = preg_replace_callback('/(\.|(?<=\\\\:))(' . $variants . ')(?<!\\\\):/i', function ($match) {
                return $match[1] . $match[2] . '\\:';
            }, $css);
            if ($next === $css) break;
            $css = $next;
        }
        $css = preg_replace('/(\.|(?<=\\\\:))(-?(?:w|h|min-w|max-w|min-h|max-h|top|bottom|left|right|m|mt|mb|ml|mr|p|pt|pb|pl|pr|gap|translate-x|translate-y|grid-cols|col-span|row-span|basis|bg|text|border|divide|ring|shadow|from|via|to|fill|stroke)[a-z0-9-]*)(?<!\\\\)\/(\d+)/i', '$1$2\\/$3', $css);
        return preg_replace('/(\.|(?<=\\\\:))(-?(?:m[trblxy]?|p[trblxy]?|gap(?:-[xy])?|space-[xy]|w|h|top|bottom|left|right|translate-[xy])-\d+)(?<!\\\\)\.(\d+)/i', '$1$2\\.$3', $css);
    }

    /** Move complete top-level media blocks after base rules, as MoRank does. */
    public static function split_css($css) {
        $base = ''; $media = ''; $last = 0; $start = null;
        $depth = 0; $parens = 0; $quote = ''; $length = strlen($css);
        for ($i = 0; $i < $length; $i++) {
            $char = $css[$i];
            if ($char === '\\') { $i++; continue; }
            if ($quote !== '') { if ($char === $quote) $quote = ''; continue; }
            if ($char === '"' || $char === "'") { $quote = $char; continue; }
            if ($char === '/' && ($css[$i + 1] ?? '') === '*') {
                $end = strpos($css, '*/', $i + 2);
                if ($end === false) break;
                $i = $end + 1;
                continue;
            }
            if ($char === '(') { $parens++; continue; }
            if ($char === ')') { $parens--; continue; }
            if ($parens > 0) continue;
            if ($depth === 0 && $char === '@' && preg_match('/^@media\b/i', substr($css, $i, 7))) $start = $i;
            if ($char === '{') $depth++;
            if ($char === '}') {
                $depth--;
                if ($depth === 0 && $start !== null) {
                    $base .= substr($css, $last, $start - $last);
                    $media .= substr($css, $start, $i - $start + 1) . "\n";
                    $last = $i + 1; $start = null;
                }
            }
        }
        return ['base' => $base . substr($css, $last), 'media' => $media];
    }

    /** MoRank exports sometimes attach their inquiry handler to a search form. */
    public static function normalize_search_forms($html) {
        preg_match_all(self::token_pattern(), $html, $matches, PREG_OFFSET_CAPTURE);
        $start = null; $search = false; $legacy = false; $contact = false; $forms = [];
        foreach ($matches[0] as $match) {
            list($token, $offset) = $match;
            if (preg_match('~^<form\b~i', $token)) {
                $start = $offset; $search = false; $legacy = false; $contact = false;
            } elseif ($start !== null && preg_match('~^<(?:input|textarea)\b~i', $token)) {
                $name = self::attribute($token, 'name');
                if ($name === 'search_query' && self::attribute($token, 'type') === 'search') $search = true;
                if ($name === 'action' && self::attribute($token, 'value') === 'laomo_submit_form') $legacy = true;
                if (in_array($name, ['contact_name', 'contact_email', 'contact_message'], true)) $contact = true;
            } elseif ($start !== null && preg_match('~^</form\s*>~i', $token)) {
                if ($search && $legacy && !$contact) $forms[] = [$start, $offset + strlen($token) - $start];
                $start = null;
            }
        }
        foreach (array_reverse($forms) as $form) {
            list($offset, $length) = $form;
            $replacement = preg_replace_callback(self::token_pattern(), function ($match) {
                $token = $match[0];
                if (preg_match('~^<form\b~i', $token)) {
                    $token = preg_replace('~\s(?:method|action)\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)~i', '', $token);
                    return substr($token, 0, -1) . ' method="get" action="' . esc_url(home_url('/')) . '">';
                }
                if (preg_match('~^<input\b~i', $token)) {
                    $name = self::attribute($token, 'name');
                    if (in_array($name, ['action', 'redirect_to', 'source_url', '_official_website_url'], true)) return '';
                    if ($name === 'search_query') return preg_replace('~\sname\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)~i', ' name="s"', $token);
                }
                return $token;
            }, substr($html, $offset, $length));
            $html = substr_replace($html, $replacement, $offset, $length);
        }
        return $html;
    }

    public static function render_document($html) {
        if (!preg_match('~<html\b~i', $html) || !preg_match('~<body\b~i', $html)) return $html;
        $html = self::normalize_shells($html);
        // All Vela shell routes converge here after fields, conditions and the_content.
        $html = Vela_Inquiry_Form_Renderer::render($html);
        if (class_exists('Vela_SEO_Metadata')) $html = Vela_SEO_Metadata::reconcile_document($html);
        $html = self::deduplicate_legacy_styles($html);
        // Older pasted templates can depend on the CDN without a production ID.
        $compatible = false;
        preg_replace_callback(self::token_pattern(), function ($match) use (&$compatible) {
            $token = $match[0];
            if (preg_match('~^<style\b~i', $token) && preg_match('/^(?:morank-(?:page|module|final)-css|vela-morank-css)$/i', self::attribute(substr($token, 0, strpos($token, '>') + 1), 'id'))) $compatible = true;
            if (preg_match('~^<script\b~i', $token) && preg_match('~^https?://cdn\.tailwindcss\.com(?:[/?]|$)~i', self::attribute(substr($token, 0, strpos($token, '>') + 1), 'src'))) $compatible = true;
            return $token;
        }, $html);
        if (!$compatible) return $html;

        $base = ''; $media = ''; $seen = []; $assets = [];
        $html = preg_replace_callback(self::token_pattern(), function ($match) use (&$base, &$media, &$seen, &$assets) {
            $token = $match[0];
            if (preg_match('~^<script\b~i', $token) && strpos(substr($token, 0, strpos($token, '>') + 1), 'data-vela-tailwind-scope') !== false) return '';
            if (preg_match('~^<style\b~i', $token)) {
                $id = self::attribute(substr($token, 0, strpos($token, '>') + 1), 'id');
                if (in_array($id, ['global-styles-inline-css', 'classic-theme-styles-inline-css'], true)) return '';
                if (preg_match('/^(?:morank-(?:page|module|final)-css|vela-morank-css)$/i', $id)) {
                    $css = preg_replace('~^<style\b[^>]*>|</style\s*>$~i', '', $token);
                    $condition = self::attribute(substr($token, 0, strpos($token, '>') + 1), 'media');
                    if ($condition !== '') $css = '@media ' . $condition . '{' . $css . '}';
                    $parts = self::split_css(self::repair_css($css));
                    $base .= $parts['base'] . "\n"; $media .= $parts['media'] . "\n";
                    return '';
                }
            }
            if (preg_match('~^<(script|link)\b~i', $token, $asset)) {
                $url = self::attribute(substr($token, 0, strpos($token, '>') + 1), strtolower($asset[1]) === 'script' ? 'src' : 'href');
                if ($url !== '' && preg_match('~(?:cdn\.tailwindcss\.com|cdn\.jsdelivr\.net/[^\s]*?(?:daisyui|flowbite))~i', $url)) {
                    if (isset($seen[$url])) return '';
                    $seen[$url] = true;
                    // Flowbite scripts initialize controls after the DOM exists.
                    if (strtolower($asset[1]) === 'link' || stripos($url, 'cdn.tailwindcss.com') !== false) {
                        $assets[] = $token;
                        return '';
                    }
                    return $token;
                }
            }
            return $token;
        }, $html);
        // Keep configuration beside its original supporting scripts. Enforce the
        // shared scope after each configuration, so imported important settings
        // cannot override it and assignments/merges both retain their theme.
        $scope = '<script data-vela-tailwind-scope>if(window.tailwind){tailwind.config.important=".morank-page-wrapper";}</script>';
        $html = preg_replace_callback(self::token_pattern(), function ($match) use ($scope) {
            $token = $match[0];
            if (preg_match('~^<script\b~i', $token) && preg_match('/\btailwind\.config\b/', $token) && strpos($token, 'data-vela-tailwind-scope') === false) return $token . $scope;
            return $token;
        }, $html);
        $style = implode("\n", $assets) . $scope . "\n<style id=\"vela-morank-css\">\n" . trim($base) . "\n" . trim($media) . "\n</style>\n";
        $head_injected = false; $body_merged = false;
        $html = preg_replace_callback(self::token_pattern(), function ($match) use ($style, &$head_injected, &$body_merged) {
            if (!$head_injected && preg_match('~^</head\s*>~i', $match[0])) {
                $head_injected = true;
                return $style . $match[0];
            }
            if (!$body_merged && preg_match('~^<body\b~i', $match[0])) {
                $body_merged = true;
                return (!$head_injected ? $style : '') . self::merge_attributes($match[0], ['<body class="morank-page-wrapper">']);
            }
            return $match[0];
        }, $html);
        return $html;
    }

    /** Keep the last byte-identical legacy style, preserving cascade position. */
    public static function deduplicate_legacy_styles($html) {
        $counts = [];
        $pattern = self::token_pattern();
        $key_for = function ($token) {
            if (!preg_match('~^<style\b~i', $token)) return '';
            $id = self::attribute(substr($token, 0, strpos($token, '>') + 1), 'id');
            if (!in_array($id, ['morank-project-theme-color', 'morank-project-content-container'], true)) return '';
            return hash('sha256', $token);
        };
        preg_replace_callback($pattern, function ($match) use (&$counts, $key_for) {
            $key = $key_for($match[0]);
            if ($key !== '') $counts[$key] = ($counts[$key] ?? 0) + 1;
            return $match[0];
        }, $html);
        return preg_replace_callback($pattern, function ($match) use (&$counts, $key_for) {
            $key = $key_for($match[0]);
            if ($key !== '' && --$counts[$key] > 0) return '';
            return $match[0];
        }, $html);
    }
}
