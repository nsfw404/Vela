<?php
if (!defined('ABSPATH')) exit;

/** Private file storage and authorized delivery for inquiry attachments. */
final class Vela_Inquiry_Attachments {
    const DIRECTORY = 'vela-private-inquiries';
    const ID_LENGTH = 40;

    public function __construct() {
        add_action('admin_post_vela_inquiry_attachment', [$this, 'download']);
        add_action('admin_init', [$this, 'migrate_legacy_batch'], 20);
        add_action('admin_notices', [$this, 'cleanup_notice']);
    }

    /** Migrate the oldest eligible legacy records first so old rows are not starved by newer rows. */
    public function migrate_legacy_batch() {
        if (!Vela_Capabilities::can_manage()) return;
        self::retry_cleanup_queue();
        global $wpdb;
        $table = $wpdb->prefix . 'vela_inquiries';
        $last_id = 0;
        $done = 0;
        while ($done < 25) {
            $rows = $wpdb->get_results($wpdb->prepare("SELECT id, attachments FROM {$table} WHERE id > %d AND attachments IS NOT NULL AND attachments <> '' ORDER BY id ASC LIMIT 100", $last_id), ARRAY_A);
            if (!$rows) break;
            foreach ((array) $rows as $row) {
                $last_id = (int) $row['id'];
                if ($done >= 25) break;
            $files = json_decode((string) $row['attachments'], true);
            if (!is_array($files)) continue;
            $changed = false;
            $transactions = [];
            foreach ($files as &$file) {
                if (!is_array($file) || empty($file['path'])) continue;
                if (!empty($file['id']) && self::private_path($file)) continue;
                $transaction = self::prepare_migration($file);
                if (!$transaction) continue;
                $transactions[] = $transaction;
                $changed = true;
            }
            unset($file);
            if (!$changed) continue;
            $encoded = wp_json_encode($files, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!$this->update_attachments($table, (int) $row['id'], (string) $row['attachments'], $encoded)) {
                foreach ($transactions as $transaction) self::rollback_migration($transaction);
                continue;
            }
            foreach ($transactions as $transaction) self::commit_migration($transaction);
            $done++;
            }
        }
    }

    private static function configured_root() {
        if (defined('VELA_INQUIRY_PRIVATE_DIR') && is_string(VELA_INQUIRY_PRIVATE_DIR) && VELA_INQUIRY_PRIVATE_DIR !== '') {
            $root = rtrim(VELA_INQUIRY_PRIVATE_DIR, '/\\');
        } else {
            $root = dirname(rtrim(ABSPATH, '/\\')) . DIRECTORY_SEPARATOR . self::DIRECTORY;
        }
        // A relative storage path is ambiguous and must never be accepted.
        if ($root === '' || ($root[0] !== DIRECTORY_SEPARATOR && !preg_match('/^[A-Za-z]:[\\\\\\/]/', $root))) return false;
        return $root;
    }

    private static function under($path, $root) {
        $path = rtrim((string) $path, '/\\');
        $root = rtrim((string) $root, '/\\');
        return $path !== '' && $root !== '' && ($path === $root || strpos($path, $root . DIRECTORY_SEPARATOR) === 0);
    }

    private static function outside_document_root($root) {
        $real = realpath($root);
        $parent = realpath(dirname($root));
        foreach ([ABSPATH, (isset($_SERVER['DOCUMENT_ROOT']) ? $_SERVER['DOCUMENT_ROOT'] : '')] as $document_root) {
            $document = $document_root ? realpath($document_root) : false;
            if (!$document) continue;
            $document = rtrim($document, '/\\');
            if (($real && self::under($real, $document)) || ($parent && self::under($parent, $document))) return false;
        }
        return true;
    }

    private static function root() {
        $root = self::configured_root();
        if (!$root || !self::outside_document_root($root)) return false;
        $cursor = $root;
        while ($cursor && $cursor !== dirname($cursor)) {
            if (is_link($cursor)) return false;
            $cursor = dirname($cursor);
        }
        return $root;
    }

    /** Create and protect private storage. This is the only method that initializes it. */
    private static function ensure_root() {
        $root = self::root();
        if (!$root || is_link($root)) return new WP_Error('attachment_storage', '附件私有存储暂不可用。', ['status' => 500]);
        if (!is_dir($root) && !wp_mkdir_p($root)) return new WP_Error('attachment_storage', '附件私有存储暂不可用。', ['status' => 500]);
        $real = realpath($root);
        if (!$real || is_link($root) || !self::outside_document_root($real)) return new WP_Error('attachment_storage', '附件存储路径无效。', ['status' => 500]);
        @chmod($real, 0700);
        if ((fileperms($real) & 0077) !== 0) return new WP_Error('attachment_storage', '附件存储权限不安全。', ['status' => 500]);
        $files = [
            '.htaccess' => "Options -Indexes\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
            'web.config' => '<?xml version="1.0"?><configuration><system.webServer><security><authorization><clear/><add accessType="Deny" users="*"/></authorization></security></system.webServer></configuration>',
            'index.php' => "<?php\n// Private inquiry attachments.\n",
        ];
        foreach ($files as $name => $contents) {
            $path = $real . DIRECTORY_SEPARATOR . $name;
            if (is_link($path)) return new WP_Error('attachment_storage', '附件存储路径无效。', ['status' => 500]);
            if (is_file($path) && file_get_contents($path) === $contents) {
                @chmod($path, 0600);
                continue;
            }
            $temporary = $path . '.tmp-' . wp_generate_password(12, false, false);
            if (file_put_contents($temporary, $contents, LOCK_EX) === false || !@rename($temporary, $path)) {
                if (is_file($temporary)) wp_delete_file($temporary);
                return new WP_Error('attachment_storage', '无法保护附件私有存储。', ['status' => 500]);
            }
            @chmod($path, 0600);
        }
        return $real;
    }

    private static function existing_root() {
        $root = self::root();
        if (!$root || !is_dir($root) || is_link($root)) return false;
        $real = realpath($root);
        return $real && !is_link($root) && self::outside_document_root($real) ? $real : false;
    }

    private static function has_symlink_ancestor($path, $root) {
        $original = (string) $path;
        $root = realpath($root);
        $cursor = rtrim($original, '/\\');
        while ($cursor && $cursor !== $root) {
            if (is_link($cursor)) return true;
            $parent = dirname($cursor);
            if ($parent === $cursor) break;
            $cursor = $parent;
        }
        $path = realpath($path);
        if (!$path || !$root || !self::under($path, $root)) return true;
        $current = $path;
        while ($current && $current !== $root) {
            if (is_link($current)) return true;
            $parent = dirname($current);
            if ($parent === $current) break;
            $current = $parent;
        }
        return is_link($root);
    }

    private static function safe_name($name) {
        $clean = sanitize_file_name((string) $name);
        return $clean !== '' ? $clean : 'attachment.bin';
    }

    private static function id() {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $id = wp_generate_password(self::ID_LENGTH, false, false);
            if (is_string($id) && preg_match('/^[A-Za-z0-9]{40}$/D', $id)) return $id;
        }
        return substr(bin2hex(random_bytes(20)), 0, self::ID_LENGTH);
    }

    private static function copy_atomic($source, $target) {
        $temporary = $target . '.tmp-' . self::id();
        if (!@copy($source, $temporary) || !@rename($temporary, $target)) {
            if (is_file($temporary)) wp_delete_file($temporary);
            return false;
        }
        @chmod($target, 0600);
        $valid = is_file($target) && ((fileperms($target) & 0077) === 0) && (int) @filesize($target) === (int) @filesize($source);
        if (!$valid && is_file($target)) wp_delete_file($target);
        return $valid;
    }

    public static function store(array $upload, $original_name, $size) {
        $source = !empty($upload['file']) && is_string($upload['file']) ? $upload['file'] : '';
        if ($source === '' || !is_file($source) || is_link($source)) return new WP_Error('attachment_storage', '附件上传结果无效。', ['status' => 500]);
        $root = self::ensure_root();
        if (is_wp_error($root)) return $root;
        $name = self::safe_name($original_name);
        $id = self::id();
        $target = $root . DIRECTORY_SEPARATOR . $id . '-' . $name;
        // Uploaded files must be verified uploads before move_uploaded_file is used.
        if (!empty($upload['uploaded'])) {
            if (!is_uploaded_file($source)) return new WP_Error('attachment_storage', '附件上传结果无效。', ['status' => 500]);
            $moved = @move_uploaded_file($source, $target);
            if (!$moved && self::copy_atomic($source, $target)) {
                wp_delete_file($source);
                $moved = !is_file($source);
            }
        } else {
            $moved = @rename($source, $target);
            if (!$moved && self::copy_atomic($source, $target)) {
                wp_delete_file($source);
                $moved = !is_file($source);
            }
        }
        if (!$moved || !is_file($target) || is_link($target)) {
            if (is_file($target)) wp_delete_file($target);
            return new WP_Error('attachment_storage', '附件无法移入私有存储。', ['status' => 500]);
        }
        @chmod($target, 0600);
        if ((fileperms($target) & 0077) !== 0) {
            wp_delete_file($target);
            return new WP_Error('attachment_storage', '附件存储权限不安全。', ['status' => 500]);
        }
        return ['id' => $id, 'path' => realpath($target), 'name' => $name, 'size' => (int) $size];
    }

    private static function private_path(array $file) {
        $root = self::existing_root();
        if (!$root) return false;
        $candidate = isset($file['path']) && is_string($file['path']) ? $file['path'] : '';
        if ($candidate !== '' && !is_link($candidate) && is_file($candidate)) {
            $real = realpath($candidate);
            if ($real && self::under($real, $root) && !is_link($real) && !self::has_symlink_ancestor($candidate, $root)) return $real;
        }
        $id = isset($file['id']) && is_string($file['id']) ? $file['id'] : '';
        if (!preg_match('/^[A-Za-z0-9]{40}$/D', $id)) return false;
        $matches = glob($root . DIRECTORY_SEPARATOR . $id . '-*');
        if (!$matches || count($matches) !== 1 || is_link($matches[0]) || !is_file($matches[0])) return false;
        $real = realpath($matches[0]);
        return $real && self::under($real, $root) && !is_link($real) && !self::has_symlink_ancestor($matches[0], $root) ? $real : false;
    }

    private static function legacy_source(array $file) {
        $candidate = isset($file['path']) && is_string($file['path']) ? $file['path'] : '';
        if ($candidate === '' || is_link($candidate) || !is_file($candidate)) return false;
        $real = realpath($candidate);
        $uploads = wp_upload_dir(null, false);
        $upload_root = empty($uploads['error']) ? realpath($uploads['basedir']) : false;
        if (!$real || !$upload_root || is_link($real) || !self::under($real, $upload_root) || self::has_symlink_ancestor($candidate, $upload_root)) return false;
        return $real;
    }

    /** Exact decoded JSON ownership check; null/false DB reads fail closed. */
    private static function legacy_reference($real) {
        global $wpdb;
        $rows = $wpdb->get_col("SELECT attachments FROM {$wpdb->prefix}vela_inquiries WHERE attachments IS NOT NULL AND attachments <> ''");
        if (!is_array($rows) || !empty($wpdb->last_error)) return null;
        foreach ((array) $rows as $encoded) {
            $files = json_decode((string) $encoded, true);
            if (!is_array($files)) continue;
            foreach ($files as $entry) {
                if (!is_array($entry) || empty($entry['path']) || !is_string($entry['path'])) continue;
                if ((string) $entry['path'] === (string) $real || realpath($entry['path']) === $real) return true;
            }
        }
        return false;
    }

    private static function update_attachments($table, $id, $expected, $encoded) {
        global $wpdb;
        if ($encoded === false) return false;
        $sql = $wpdb->prepare(
            "UPDATE {$table} SET attachments = %s WHERE id = %d AND attachments = %s",
            $encoded,
            (int) $id,
            (string) $expected
        );
        $result = $wpdb->query($sql);
        return $result === 1;
    }

    private static function cleanup_queue() {
        $queue = get_option('vela_inquiry_attachment_cleanup', []);
        return is_array($queue) ? array_values(array_filter($queue, 'is_string')) : [];
    }

    public function cleanup_notice() {
        if (!Vela_Capabilities::can_manage() || !self::cleanup_queue()) return;
        echo '<div class="notice notice-warning"><p>' . esc_html('部分历史询盘附件仍待从公开上传目录清理，系统将在后台重试；请检查私有存储及上传目录权限。') . '</p></div>';
    }

    private static function queue_cleanup($path) {
        $path = (string) $path;
        if ($path === '') return;
        $queue = self::cleanup_queue();
        if (!in_array($path, $queue, true)) {
            $queue[] = $path;
            update_option('vela_inquiry_attachment_cleanup', $queue, false);
        }
    }

    private static function retry_cleanup_queue() {
        $queue = self::cleanup_queue();
        if (!$queue) return;
        $remaining = [];
        global $wpdb;
        $table = $wpdb->prefix . 'vela_inquiries';
        foreach ($queue as $path) {
            $legacy = self::legacy_source(['path' => $path]);
            if (!$legacy) continue;
            $references = self::legacy_reference($legacy);
            if ($references !== false) { $remaining[] = $legacy; continue; }
            wp_delete_file($legacy);
            if (is_file($legacy)) $remaining[] = $legacy;
        }
        if ($remaining) update_option('vela_inquiry_attachment_cleanup', array_values(array_unique($remaining)), false);
        else delete_option('vela_inquiry_attachment_cleanup');
    }


    /** Prepare a copy while retaining the legacy source until the database row is durable. */
    public static function prepare_migration(array &$file) {
        if (self::private_path($file)) return false;
        $source = self::legacy_source($file);
        if (!$source) return false;
        $root = self::ensure_root();
        if (is_wp_error($root)) return false;
        $id = self::id();
        $legacy_metadata_path = isset($file['path']) && is_string($file['path']) ? $file['path'] : $source;
        $legacy_id = substr(hash('sha256', $legacy_metadata_path), 0, self::ID_LENGTH);
        $name = self::safe_name($file['name'] ?? basename($source));
        $target = $root . DIRECTORY_SEPARATOR . $id . '-' . $name;
        if (!self::copy_atomic($source, $target)) return false;
        $file['id'] = $id;
        $file['legacy_id'] = $legacy_id;
        $file['path'] = realpath($target);
        $file['name'] = $name;
        $file['size'] = (int) @filesize($target);
        return ['path' => $file['path'], 'legacy_path' => $source];
    }

    public static function commit_migration(array $transaction) {
        $source = isset($transaction['legacy_path']) ? (string) $transaction['legacy_path'] : '';
        if (!$source || !self::legacy_source(['path' => $source])) return true;
        global $wpdb;
        $table = $wpdb->prefix . 'vela_inquiries';
        $references = self::legacy_reference($source);
        if ($references !== false) {
            self::queue_cleanup($source);
            return false;
        }
        // Keep retry information when a public legacy copy could not yet be removed.
        wp_delete_file($source);
        if (!is_file($source)) return true;
        self::queue_cleanup($source);
        error_log('Vela attachment migration cleanup deferred: ' . $source);
        return false;
    }

    public static function rollback_migration(array $transaction) {
        $path = isset($transaction['path']) ? (string) $transaction['path'] : '';
        $root = self::existing_root();
        if ($root && $path && !is_link($path) && is_file($path)) {
            $real = realpath($path);
            if ($real && self::under($real, $root)) wp_delete_file($real);
        }
        return true;
    }

    /** Resolve an attachment. The default is deliberately read-only; migration is explicit. */
    public static function path(array $file, $migrate = false) {
        $private = self::private_path($file);
        if ($private) return $private;
        $legacy = self::legacy_source($file);
        if ($legacy) return $legacy;
        return false;
    }

    public static function delete(array $file) {
        $path = self::private_path($file);
        if ($path) { wp_delete_file($path); $private_deleted = !is_file($path); }
        else $private_deleted = true;
        $legacy = self::legacy_source($file);
        if (!$legacy) return $private_deleted;
        if (self::legacy_reference($legacy) !== false) { self::queue_cleanup($legacy); return false; }
        wp_delete_file($legacy);
        if (is_file($legacy)) self::queue_cleanup($legacy);
        return $private_deleted && !is_file($legacy);
    }

    public static function url($inquiry_id, array $file) {
        $id = !empty($file['id']) && is_string($file['id']) ? $file['id'] : '';
        if (!preg_match('/^[A-Za-z0-9]{40}$/D', $id)) {
            $legacy = !empty($file['path']) && is_string($file['path']) ? $file['path'] : '';
            $id = $legacy !== '' ? substr(hash('sha256', $legacy), 0, self::ID_LENGTH) : '';
        }
        if (!preg_match('/^[A-Za-z0-9]{40}$/D', $id)) return '';
        $args = ['action' => 'vela_inquiry_attachment', 'inquiry' => (int) $inquiry_id, 'attachment' => $id];
        return wp_nonce_url(add_query_arg($args, admin_url('admin-post.php')), 'vela_inquiry_attachment_' . (int) $inquiry_id . '_' . $id);
    }

    public function download() {
        $id = isset($_GET['attachment']) ? sanitize_text_field(wp_unslash($_GET['attachment'])) : '';
        $inquiry_id = isset($_GET['inquiry']) ? absint($_GET['inquiry']) : 0;
        if (!$inquiry_id || !preg_match('/^[A-Za-z0-9]{40}$/D', $id)) wp_die('附件不存在', '', ['response' => 404]);
        if (!Vela_Capabilities::can_view()) wp_die('权限不足', '', ['response' => 403]);
        check_admin_referer('vela_inquiry_attachment_' . $inquiry_id . '_' . $id);
        global $wpdb;
        $table = $wpdb->prefix . 'vela_inquiries';
        $row = $wpdb->get_row($wpdb->prepare("SELECT attachments FROM {$table} WHERE id = %d", $inquiry_id), ARRAY_A);
        if (!$row) wp_die('附件不存在', '', ['response' => 404]);
        $files = json_decode((string) $row['attachments'], true);
        if (!is_array($files)) wp_die('附件不存在', '', ['response' => 404]);
        $target = false;
        $download_name = '';
        $transaction = false;
        foreach ($files as &$file) {
            if (!is_array($file)) continue;
            $legacy_match = (!empty($file['legacy_id']) && hash_equals((string) $file['legacy_id'], $id)) || (empty($file['id']) && !empty($file['path']) && hash_equals(substr(hash('sha256', (string) $file['path']), 0, self::ID_LENGTH), $id));
            if (($file['id'] ?? '') !== $id && !$legacy_match) continue;
            if ($legacy_match) $transaction = self::prepare_migration($file);
            $target = self::private_path($file);
            if ($target) {
                $file['path'] = $target;
                $file['name'] = self::safe_name($file['name'] ?? basename($target));
                $file['size'] = (int) @filesize($target);
                $download_name = $file['name'];
            }
            break;
        }
        unset($file);
        if (!$target) wp_die('附件不可用', '', ['response' => 404]);
        if ($transaction) {
            $encoded = wp_json_encode($files, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!$this->update_attachments($table, $inquiry_id, (string) $row['attachments'], $encoded)) {
                self::rollback_migration($transaction);
                wp_die('附件迁移保存失败，请重试。', '', ['response' => 500]);
            }
            self::commit_migration($transaction);
        }
        $name = self::safe_name($download_name);
        $mime = false;
        if (function_exists('finfo_open')) {
            $info = finfo_open(FILEINFO_MIME_TYPE);
            if ($info) { $mime = finfo_file($info, $target); finfo_close($info); }
        }
        if (!is_string($mime) || !preg_match('~^[a-z0-9.+-]+/[a-z0-9.+-]+$~i', $mime)) $mime = 'application/octet-stream';
        status_header(200);
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . (int) filesize($target));
        header('Content-Disposition: attachment; filename="' . rawurlencode($name) . '"; filename*=UTF-8\'\'' . rawurlencode($name));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store, no-cache, must-revalidate');
        header('Pragma: no-cache');
        readfile($target);
        exit;
    }
}
