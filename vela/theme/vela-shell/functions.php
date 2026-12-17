<?php
if (!defined('ABSPATH')) exit;

/**
 * Vela Theme 配套主题。
 *
 * 职责：
 *  1. 输出文档骨架（html/head/body、wp_head、wp_body_open、wp_footer）
 *  2. 注册菜单位置供插件的 {{nav}} / {{footer_nav}} 使用
 *  3. 提供插件未启用时的降级渲染，保证站点不白屏
 *
 * 请勿在此主题中添加样式或页面结构，一切由 Vela 插件管理。
 */

add_action('after_setup_theme', function () {
    add_theme_support('title-tag');
    add_theme_support('post-thumbnails');
    add_theme_support('automatic-feed-links');
    add_theme_support('html5', [
        'search-form',
        'comment-form',
        'comment-list',
        'gallery',
        'caption',
        'style',
        'script',
    ]);
    register_nav_menus([
        'primary' => 'Primary Menu',
        'footer'  => 'Footer Menu',
    ]);
});

/* 以下为插件未启用时的降级实现，插件启用后会被同名函数覆盖。 */

if (!function_exists('vela_render_header')) {
    function vela_render_header() {
        echo '<header class="ss-fallback-header">'
            . '<a href="' . esc_url(home_url('/')) . '">' . esc_html(get_bloginfo('name')) . '</a>'
            . '</header>';
    }
}

if (!function_exists('vela_render_footer')) {
    function vela_render_footer() {
        echo '<footer class="ss-fallback-footer"><p>'
            . esc_html(sprintf('%1$s %2$s', get_bloginfo('name'), date_i18n('Y')))
            . '</p></footer>';
    }
}

if (!function_exists('vela_render_view')) {
    function vela_render_view() {
        if (have_posts()) {
            while (have_posts()) {
                the_post();
                echo '<article>';
                echo '<h1>' . esc_html(get_the_title()) . '</h1>';
                echo '<div class="ss-fallback-content">' . apply_filters('the_content', get_the_content()) . '</div>';
                echo '</article>';
            }
        } else {
            echo '<p>Nothing found.</p>';
        }
    }
}
