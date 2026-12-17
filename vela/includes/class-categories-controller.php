<?php
if (!defined('ABSPATH')) exit;

/** Disable category features without deleting terms or stored relationships. */
final class Vela_Categories_Controller {

    public function __construct() {
        add_action('init', [$this, 'disable_taxonomy'], PHP_INT_MAX);
        add_action('admin_menu', [$this, 'hide_menu'], PHP_INT_MAX);
        add_action('admin_init', [$this, 'guard_admin']);
        add_action('admin_head-options-writing.php', [$this, 'hide_default_category']);
        add_filter('pre_update_option_default_category', [$this, 'preserve_default_category'], 10, 2);
        add_filter('manage_edit-post_columns', [$this, 'filter_columns']);
        add_filter('rest_pre_dispatch', [$this, 'filter_rest'], 10, 3);
        add_filter('pre_insert_term', [$this, 'filter_insert'], 10, 2);
        add_filter('pre_handle_404', [$this, 'filter_archive'], 10, 2);
        add_filter('wp_sitemaps_taxonomies', [$this, 'filter_sitemaps']);
        add_filter('render_block', [$this, 'filter_block'], PHP_INT_MAX, 2);
        add_filter('widget_display_callback', [$this, 'filter_widget'], 10, 2);
        add_filter('wp_get_nav_menu_items', [$this, 'filter_menu']);
        add_filter('the_category', [$this, 'filter_category_html']);
        add_filter('the_category_rss', [$this, 'filter_category_html']);
        add_filter('term_links-category', [$this, 'filter_category_links']);
    }

    public function disable_taxonomy() {
        if (Vela_Site_Templates::categories_enabled()) return;
        $taxonomy = get_taxonomy('category');
        if (!$taxonomy) return;

        // Core skips default-category assignment when post is no longer attached.
        // Keep the taxonomy registered for existing relationships and %category% URLs.
        foreach ((array) $taxonomy->object_type as $type) {
            unregister_taxonomy_for_object_type('category', $type);
        }
        $taxonomy->public = false;
        $taxonomy->publicly_queryable = false;
        $taxonomy->show_ui = false;
        $taxonomy->show_in_menu = false;
        $taxonomy->show_in_rest = false;
        $taxonomy->show_in_nav_menus = false;
        $taxonomy->show_tagcloud = false;
        $taxonomy->show_admin_column = false;
        $taxonomy->meta_box_cb = false;
        foreach (['manage_terms', 'edit_terms', 'delete_terms', 'assign_terms'] as $cap) {
            $taxonomy->cap->$cap = 'do_not_allow';
        }
    }

    public function hide_menu() {
        if (!Vela_Site_Templates::categories_enabled()) {
            remove_submenu_page('edit.php', 'edit-tags.php?taxonomy=category');
        }
    }

    public function guard_admin() {
        global $pagenow;
        if (!Vela_Site_Templates::categories_enabled()
            && in_array($pagenow, ['edit-tags.php', 'term.php'], true)
            && (!isset($_GET['taxonomy']) || $_GET['taxonomy'] === 'category')) {
            wp_die('文章分类功能已关闭。可在 Vela → 功能开关中重新开启。', '文章分类已关闭', ['response' => 403]);
        }
    }

    public function filter_columns($columns) {
        if (!Vela_Site_Templates::categories_enabled()) unset($columns['categories']);
        return $columns;
    }

    public function hide_default_category() {
        if (!Vela_Site_Templates::categories_enabled()) {
            echo '<style>tr:has(#default_category){display:none}</style>';
        }
    }

    public function preserve_default_category($value, $old_value) {
        return Vela_Site_Templates::categories_enabled() ? $value : $old_value;
    }

    public function filter_rest($result, $server, $request) {
        if (Vela_Site_Templates::categories_enabled() || $result !== null) return $result;
        $route = $request->get_route();
        if (preg_match('#^/wp/v2/categories(?:/|$)#', $route)
            || (preg_match('#^/wp/v2/posts(?:/[0-9]+)?/?$#', $route)
                && in_array($request->get_method(), ['POST', 'PUT', 'PATCH'], true)
                && $request->has_param('categories'))) {
            return new WP_Error('vela_categories_disabled', '文章分类功能已关闭。', ['status' => 403]);
        }
        return $result;
    }

    public function filter_insert($term, $taxonomy) {
        if (!Vela_Site_Templates::categories_enabled() && $taxonomy === 'category' && !is_wp_error($term)) {
            return new WP_Error('vela_categories_disabled', '文章分类功能已关闭。');
        }
        return $term;
    }

    public function filter_archive($handled, $query) {
        if (!Vela_Site_Templates::categories_enabled() && $query->is_category()) {
            $query->set_404();
            status_header(404);
            nocache_headers();
            return true;
        }
        return $handled;
    }

    public function filter_sitemaps($taxonomies) {
        if (!Vela_Site_Templates::categories_enabled()) unset($taxonomies['category']);
        return $taxonomies;
    }

    public function filter_block($content, $block) {
        if (Vela_Site_Templates::categories_enabled()) return $content;
        $name = $block['blockName'] ?? '';
        $attrs = $block['attrs'] ?? [];
        if ($name === 'core/categories'
            || ($name === 'core/post-terms' && ($attrs['term'] ?? '') === 'category')
            || ($name === 'core/navigation-link' && ($attrs['type'] ?? '') === 'category' && ($attrs['kind'] ?? '') === 'taxonomy')) {
            return '';
        }
        return $content;
    }

    public function filter_widget($instance, $widget) {
        return !Vela_Site_Templates::categories_enabled() && $widget->id_base === 'categories' ? false : $instance;
    }

    public function filter_menu($items) {
        if (Vela_Site_Templates::categories_enabled()) return $items;
        return array_values(array_filter($items, function ($item) {
            return $item->type !== 'taxonomy' || $item->object !== 'category';
        }));
    }

    public function filter_category_html($html) {
        return Vela_Site_Templates::categories_enabled() ? $html : '';
    }

    public function filter_category_links($links) {
        return Vela_Site_Templates::categories_enabled() ? $links : [];
    }
}
