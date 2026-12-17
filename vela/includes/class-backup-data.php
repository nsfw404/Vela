<?php
if (!defined('ABSPATH')) exit;

/** Parse the primitive subset of PHP serialization without ever instantiating objects. */
final class Vela_Backup_Data {
    private $text; private $offset = 0; private $tokens = 0;
    public static function read($text) {
        if (!is_string($text) || strlen($text) > 16777216) return new WP_Error('backup_data','字段数据超出解析预算。');
        $parser = new self(); $parser->text = $text;
        try { $result = $parser->value(0); if ($parser->offset !== strlen($text)) throw new RuntimeException(); return $result; }
        catch (Throwable $error) { return new WP_Error('backup_data','字段不是可接受的纯数据序列化格式。'); }
    }
    private function take($pattern) {
        if (!preg_match($pattern, $this->text, $match, 0, $this->offset)) throw new RuntimeException();
        $this->offset += strlen($match[0]); return $match;
    }
    private function value($depth) {
        if ($depth > 12 || ++$this->tokens > 50000) throw new RuntimeException();
        $type = $this->text[$this->offset] ?? '';
        if ($type === 'N') { $this->take('/\GN;/'); return null; }
        if ($type === 'b') return $this->take('/\Gb:([01]);/')[1] === '1';
        if ($type === 'i') {
            $raw = $this->take('/\Gi:(-?(?:0|[1-9][0-9]{0,18}));/')[1]; $n = (int)$raw;
            if ((string)$n !== $raw) throw new RuntimeException(); return $n;
        }
        if ($type === 'd') { $raw = $this->take('/\Gd:([-+0-9.eE]+);/')[1]; if (!is_numeric($raw) || !is_finite((float)$raw)) throw new RuntimeException(); return (float)$raw; }
        if ($type === 's') {
            $size = (int)$this->take('/\Gs:([0-9]{1,8}):"/')[1];
            $value = substr($this->text, $this->offset, $size); if (strlen($value) !== $size) throw new RuntimeException();
            $this->offset += $size; $this->take('/\G";/'); return $value;
        }
        if ($type !== 'a') throw new RuntimeException();
        $size = (int)$this->take('/\Ga:([0-9]{1,5}):\{/')[1]; if ($size > 25000) throw new RuntimeException();
        $result = [];
        for ($i=0; $i<$size; $i++) {
            $key = $this->value($depth+1); if (!is_int($key) && !is_string($key)) throw new RuntimeException();
            if (array_key_exists($key, $result)) throw new RuntimeException();
            $result[$key] = $this->value($depth+1);
        }
        $this->take('/\G\}/'); return $result;
    }
}
