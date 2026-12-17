<?php
if (!defined('ABSPATH')) exit;

/** A reversible site-wide gate; stored discussion and post settings stay intact. */
final class Vela_Comments_Controller {

    const OPTION = 'vela_comments_enabled';

    public function __construct() {
        add_action('admin_post_vela_comments_control', [$this, 'save_settings']);
        add_filter('comments_open', [$this, 'filter_open'], PHP_INT_MAX);
        add_filter('pings_open', [$this, 'filter_open'], PHP_INT_MAX);
        add_filter('comments_array', [$this, 'filter_comments'], PHP_INT_MAX);
        add_filter('get_comments_number', [$this, 'filter_count'], PHP_INT_MAX);
        add_filter('comments_template', [$this, 'filter_template'], PHP_INT_MAX);
        add_filter('render_block', [$this, 'filter_block'], PHP_INT_MAX, 2);
        add_filter('pre_comment_approved', [$this, 'reject_submission'], PHP_INT_MAX, 2);
        add_filter('rest_pre_dispatch', [$this, 'filter_rest'], 10, 3);
        add_filter('xmlrpc_methods', [$this, 'filter_xmlrpc']);
        add_filter('comments_pre_query', [$this, 'filter_public_query'], 10, 2);
        add_filter('feed_links_show_comments_feed', [$this, 'filter_open']);
        add_filter('post_comments_feed_link', [$this, 'filter_feed_link']);
    }

    public static function enabled() {
        // Upgrades leave the site's existing WordPress behaviour in place.
        return (bool) get_option(self::OPTION, true);
    }

    public function save_settings() {
        if (!Vela_Capabilities::can_manage()) wp_die('权限不足');
        check_admin_referer('vela_comments_control');

        $enabled = isset($_POST['comments_enabled']) ? wp_unslash($_POST['comments_enabled']) : null;
        if (!is_string($enabled) || !in_array($enabled, ['0', '1'], true)) {
            wp_die('评论开关参数无效');
        }
        // Set the requested state instead of inverting it, so retries are safe.
        // Store explicit strings: update_option(false) can skip a missing option
        // because its previous value is also false.
        if (get_option(self::OPTION, null) !== $enabled && !update_option(self::OPTION, $enabled, false)) wp_die('评论开关保存失败，原设置保留。');
        wp_safe_redirect(add_query_arg(['page' => 'vela-updates', 'tab'=>'wordpress', 'comments_updated' => '1'], admin_url('admin.php')));
        exit;
    }

    public function filter_open($open) {
        return self::enabled() ? $open : false;
    }

    public function filter_comments($comments) {
        return !self::enabled() && !is_admin() ? [] : $comments;
    }

    public function filter_count($count) {
        return !self::enabled() && !is_admin() ? 0 : $count;
    }

    public function filter_template($template) {
        return !self::enabled() && !is_admin() ? VELA_PATH . 'includes/comments/disabled.php' : $template;
    }

    public function filter_block($content, $block) {
        $name = isset($block['blockName']) ? $block['blockName'] : '';
        if (!self::enabled() && !is_admin() && is_string($name)
            && (strpos($name, 'core/comment') === 0 || strpos($name, 'core/post-comments') === 0 || $name === 'core/latest-comments')) {
            return '';
        }
        return $content;
    }

    public function reject_submission($approved, $commentdata) {
        $type = isset($commentdata['comment_type']) ? $commentdata['comment_type'] : '';
        if (self::enabled() || is_wp_error($approved) || !in_array($type, ['', 'comment', 'pingback', 'trackback'], true)) return $approved;
        return new WP_Error('vela_comments_disabled', '本站已关闭评论。', ['status' => 403]);
    }

    public function filter_rest($result, $server, $request) {
        if (self::enabled() || $result !== null) return $result;
        if (!preg_match('#^/wp/v2/comments(?:/([0-9]+))?/?$#', $request->get_route(), $matches)) return $result;

        $method = $request->get_method();
        if ($method === 'OPTIONS') return $result;
        // Existing comments remain available for authenticated moderation.
        $creating = $method === 'POST' && empty($matches[1]);
        if (!$creating && current_user_can('moderate_comments')) return $result;
        return new WP_Error('vela_comments_disabled', '本站已关闭评论。', ['status' => 403]);
    }

    public function filter_xmlrpc($methods) {
        if (!self::enabled()) unset($methods['wp.newComment'], $methods['pingback.ping']);
        return $methods;
    }

    public function filter_public_query($comments, $query) {
        // Also cover recent-comment widgets and feeds; keep admin/REST moderation.
        $moderation = defined('REST_REQUEST') && REST_REQUEST && current_user_can('moderate_comments');
        if (!self::enabled() && !is_admin() && !$moderation) {
            return !empty($query->query_vars['count']) ? 0 : [];
        }
        return $comments;
    }

    public function filter_feed_link($link) {
        return self::enabled() ? $link : '';
    }
}
