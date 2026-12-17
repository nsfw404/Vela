<?php
if (!defined('ABSPATH')) exit;

/** Bound untrusted JSON before decoding and reject ambiguous object keys. */
final class Vela_Backup_JSON {
    public static function shape($json, $max_tokens = 150000, $max_depth = 12) {
        $stack = []; $tokens = 0; $length = strlen($json);
        for ($i = 0; $i < $length; $i++) {
            $char = $json[$i];
            if ($char === '"') {
                $start = $i; $closed = false;
                for ($i++; $i < $length; $i++) {
                    if ($json[$i] === '\\') { $i++; continue; }
                    if ($json[$i] === '"') { $closed = true; break; }
                }
                if (!$closed) return false;
                $last = count($stack) - 1;
                if ($last >= 0 && $stack[$last]['type'] === '{' && $stack[$last]['key']) {
                    if ($i - $start > 128) return false;
                    $key = json_decode(substr($json, $start, $i - $start + 1), true);
                    if (!is_string($key) || isset($stack[$last]['seen']['k:' . $key])) return false;
                    $stack[$last]['seen']['k:' . $key] = true;
                    $stack[$last]['key'] = false;
                }
                $tokens++;
            } elseif ($char === '{' || $char === '[') {
                $stack[] = ['type' => $char, 'key' => $char === '{', 'seen' => []]; $tokens++;
                if (count($stack) > $max_depth) return false;
            } elseif ($char === '}' || $char === ']') {
                $last = array_pop($stack);
                if (!$last || ($char === '}' ? $last['type'] !== '{' : $last['type'] !== '[')) return false;
            } elseif ($char === ',') {
                $last = count($stack) - 1;
                if ($last >= 0 && $stack[$last]['type'] === '{') $stack[$last]['key'] = true;
                $tokens++;
            }
            if ($tokens > $max_tokens) return false;
        }
        return !$stack;
    }
}
