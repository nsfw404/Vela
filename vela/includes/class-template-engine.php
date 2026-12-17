<?php
if (!defined('ABSPATH')) exit;

/**
 * 极简模板引擎。
 *
 * 支持：
 *   {{variable}}
 *   {{#if variable}} ... {{/if}}
 *   {{#unless variable}} ... {{/unless}}
 *
 * 只做字符串绑定，不执行 PHP，不解析逻辑表达式。
 * 未知占位符输出空字符串，避免前台出现 {{xxx}} 残片。
 */
final class Vela_Template_Engine {

    const MAX_PASSES = 20;

    public static function render($template, array $vars = []) {
        $template = (string) $template;
        if ($template === '') {
            return '';
        }

        $template = self::render_conditionals($template, $vars);

        return preg_replace_callback('/\{\{\s*([a-z0-9_]+)\s*\}\}/i', function ($matches) use ($vars) {
            $key = $matches[1];
            // Resolve only after the whole document, including linked submitters, is known.
            if (in_array($key, ['inquiry_url','inquiry_fields','inquiry_secret','current_url'], true)) return $matches[0];
            if (!array_key_exists($key, $vars)) {
                return '';
            }
            return self::stringify($vars[$key]);
        }, $template);
    }

    /** Match balanced blocks before removing any text; an optional prefix limits evaluation. */
    public static function render_conditionals($template, array $vars, $prefix = '') {
        $template = (string) $template;
        $pattern = '/\{\{(?:#(if|unless)\s+([a-z0-9_]+)\s*|\/(if|unless)\s*)\}\}/i';
        if (!preg_match_all($pattern, $template, $tokens, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) return $template;
        $stack = []; $remove = [];
        foreach ($tokens as $token) {
            $start = $token[0][1]; $end = $start + strlen($token[0][0]);
            if ($token[1][0] !== '') {
                $stack[] = ['type'=>strtolower($token[1][0]), 'key'=>$token[2][0], 'start'=>$start, 'end'=>$end];
                continue;
            }
            if (!$stack || $stack[count($stack)-1]['type'] !== strtolower($token[3][0])) continue;
            $open = array_pop($stack);
            if ($prefix !== '' && stripos($open['key'], $prefix) !== 0) continue;
            $value = $vars[$open['key']] ?? '';
            $truthy = is_array($value) ? count($value) > 0 : trim((string) $value) !== '';
            if ($open['type'] === 'if' ? $truthy : !$truthy) {
                $remove[] = [$open['start'], $open['end']];
                $remove[] = [$start, $end];
            } else {
                $remove[] = [$open['start'], $end];
            }
        }
        // Union overlapping deletions so hidden outer blocks also hide every inner branch.
        usort($remove, function ($a, $b) { return $a[0] <=> $b[0]; });
        $parts = []; $position = 0;
        foreach ($remove as $range) {
            if ($range[0] > $position) $parts[] = substr($template, $position, $range[0] - $position);
            $position = max($position, $range[1]);
        }
        $parts[] = substr($template, $position);
        return implode('', $parts);
    }

    private static function stringify($value) {
        if (is_array($value)) {
            return implode('', array_map([__CLASS__, 'stringify'], $value));
        }
        if (is_bool($value)) {
            return $value ? '1' : '';
        }
        if (is_null($value)) {
            return '';
        }
        return (string) $value;
    }

    /**
     * 前台调试用：返回字符串里出现过的占位符名称。
     */
    public static function scan($template) {
        $found = [];
        if (preg_match_all('/\{\{(?:#(?:if|unless)\s+|\s*)([a-z0-9_]+)\s*\}\}/i', (string) $template, $matches)) {
            foreach ($matches[1] as $name) {
                $found[$name] = true;
            }
        }
        return array_keys($found);
    }
}
