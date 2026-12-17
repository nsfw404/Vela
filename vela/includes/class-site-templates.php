<?php
if (!defined('ABSPATH')) exit;

/**
 * 站点模板：页眉、页脚、弹窗、页面、文章、归档、404 全部由插件渲染。
 * 空壳主题只负责输出文档骨架。
 */
final class Vela_Site_Templates {

    const OPTION = 'vela_site_settings';
    const CATEGORIES_OPTION = 'vela_categories_enabled';

    private static $settings = null;

    public static function categories_enabled() {
        // Preserve the original category feature unless explicitly disabled.
        return (bool) get_option(self::CATEGORIES_OPTION, true);
    }

    public function __construct() {
        add_action('wp_head', [$this, 'output_head'], 99);
        add_action('wp_footer', [$this, 'output_foot'], 99);
        add_filter('body_class', [$this, 'body_class']);
    }

    /* ---------------------------------------------------------------------
     * 设置
     * ------------------------------------------------------------------ */

    public static function defaults() {
        return [
            'header_html' => <<<'HTML'
<header class="ss-header">
  <div class="ss-shell ss-header-inner">
    <a class="ss-brand" href="{{home_url}}">{{site_name}}</a>
    <nav class="ss-nav" aria-label="Primary">{{nav}}</nav>
  </div>
</header>
HTML,
            'footer_html' => <<<'HTML'
<footer class="ss-footer">
  <div class="ss-shell ss-footer-inner">
    <p class="ss-copy">&copy; {{year}} {{site_name}}. All rights reserved.</p>
    <nav class="ss-footer-nav" aria-label="Footer">{{footer_nav}}</nav>
  </div>
</footer>
HTML,
            'modal_html' => '',
            'head_html' => '',
            'body_end_html' => '',
            'single_template' => <<<'HTML'
<main class="ss-single">
  <article class="ss-article">
    <header class="ss-article-head">
      {{breadcrumb}}
      <h1 class="ss-article-title">{{title}}</h1>
      <div class="ss-meta">
        <span>{{date}}</span>
        <span class="ss-dot"></span>
        <span>{{author}}</span>
        {{#if categories}}<span class="ss-dot"></span><span>{{categories}}</span>{{/if}}
      </div>
      {{#if featured_image}}<figure class="ss-cover">{{featured_image}}</figure>{{/if}}
    </header>
    {{#if toc}}<aside class="ss-toc"><p class="ss-toc-title">Contents</p>{{toc}}</aside>{{/if}}
    <div class="ss-prose">{{content}}</div>
    {{#if tags}}<div class="ss-tags">{{tags}}</div>{{/if}}
    {{#if adjacent}}<nav class="ss-adj-nav">{{adjacent}}</nav>{{/if}}
    {{#if related}}<section class="ss-related"><h2 class="ss-related-title">Related reading</h2><div class="ss-loop">{{related}}</div></section>{{/if}}
  </article>
</main>
HTML,
            'archive_template' => <<<'HTML'
<main class="ss-archive">
  <header class="ss-archive-head">
    {{breadcrumb}}
    <h1 class="ss-archive-title">{{archive_title}}</h1>
    {{#if archive_description}}<div class="ss-archive-desc">{{archive_description}}</div>{{/if}}
  </header>
  <div class="ss-loop">{{loop}}</div>
  {{#if pagination}}<nav class="ss-pagination" aria-label="Pagination">{{pagination}}</nav>{{/if}}
</main>
HTML,
            'card_template' => <<<'HTML'
<article class="ss-card">
  <a class="ss-card-link" href="{{permalink}}">
    {{#if thumbnail}}<div class="ss-card-media">{{thumbnail}}</div>{{/if}}
    <div class="ss-card-body">
      <p class="ss-card-meta">{{category}}{{#if category}}<span class="ss-dot"></span>{{/if}}{{date}}</p>
      <h2 class="ss-card-title">{{title}}</h2>
      {{#if excerpt}}<p class="ss-card-excerpt">{{excerpt}}</p>{{/if}}
    </div>
  </a>
</article>
HTML,
            '404_template' => <<<'HTML'
<main class="ss-404">
  <p class="ss-404-code">404</p>
  <h1 class="ss-404-title">Page not found</h1>
  <p class="ss-404-text">The page you are looking for does not exist or has moved.</p>
  <p><a class="ss-btn" href="{{home_url}}">Back to home</a></p>
</main>
HTML,
            'css' => self::default_css(),
            'js' => '',
        ];
    }

    public static function all() {
        if (self::$settings === null) {
            self::$settings = wp_parse_args((array) get_option(self::OPTION, []), self::defaults());
        }
        return Vela_Code_Releases::data('site', self::$settings);
    }

    public static function get($key) {
        $all = self::all();
        return isset($all[$key]) ? (string) $all[$key] : '';
    }

    public static function save(array $values, $revision) {
        $fallback = Vela_Code_Releases::fallback('site');
        $all = Vela_Code_Releases::data('site', $fallback, true);
        foreach ($values as $key => $value) {
            if (array_key_exists($key, $all)) {
                $all[$key] = (string) $value;
            }
        }
        return Vela_Code_Releases::save_draft('site', $fallback, $all, $revision);
    }

    /* ---------------------------------------------------------------------
     * 输出
     * ------------------------------------------------------------------ */

    public function output_head() {
        $css = self::get('css');
        if (trim($css) !== '') {
            echo Vela_Static_Assets::markup('css', 'site', $css, 'vela-css') . "\n";
        }
        $head = self::get('head_html');
        if (trim($head) !== '') {
            echo $head . "\n";
        }
    }

    public function output_foot() {
        $body_end = self::get('body_end_html');
        if (trim($body_end) !== '') {
            echo $body_end . "\n";
        }
        $js = self::get('js');
        if (trim($js) !== '') echo Vela_Static_Assets::markup('js', 'site', $js, 'vela-global-js') . "\n";
    }

    public function body_class($classes) {
        $classes[] = 'vela';
        return $classes;
    }

    public static function render_header() {
        $template = self::get('header_html');
        if (trim($template) === '') {
            return;
        }
        echo Vela_Template_Engine::render($template, self::global_vars($template));
    }

    public static function render_footer() {
        $template = self::get('footer_html');
        echo Vela_Template_Engine::render($template, self::global_vars($template));

        $modal = self::get('modal_html');
        if (trim($modal) !== '') {
            echo Vela_Template_Engine::render($modal, self::global_vars($modal));
        }
    }

    public static function render_view() {
        if (is_404()) {
            echo self::render_404();
            return;
        }
        if (is_search() || is_archive() || is_home()) {
            echo self::render_archive();
            return;
        }
        if (is_single()) {
            echo self::render_single();
            return;
        }
        if (is_page()) {
            echo self::render_page();
            return;
        }
        echo self::render_archive();
    }

    public static function render_page() {
        $post_id = get_queried_object_id();
        if (class_exists('Vela_Cache_Dependencies')) Vela_Cache_Dependencies::depend_on_reference((int) $post_id);
        if (post_password_required($post_id)) return get_the_password_form($post_id);
        // 页面正文不套容器；只绑定首页地址和页面字段，保留其他模板语法。
        $custom_html = Vela_Page_HTML::get_custom_html($post_id);
        if ($custom_html !== '') {
            return Vela_Content::render_page_fields(Vela_Page_HTML::render_home_url($custom_html), $post_id);
        }

        $content = '';
        if (have_posts()) {
            while (have_posts()) {
                the_post();
                $html = Vela_Page_HTML::render_home_url(apply_filters('the_content', get_the_content()));
                $content .= Vela_Content::render_page_fields($html, get_the_ID());
            }
        }
        return $content;
    }

    public static function render_single() {
        if (class_exists('Vela_Cache_Dependencies')) Vela_Cache_Dependencies::depend_on_reference((int) get_queried_object_id());
        if (!have_posts()) {
            return '';
        }
        the_post();

        $post_id = get_the_ID();
        $content = apply_filters('the_content', get_the_content());
        list($content, $toc) = self::build_toc($content);

        $template = Vela_Content::template(get_post_type($post_id), 'single_template', self::get('single_template'));
        // Existing variable filters receive the complete historical variable set.
        $needed = has_filter('vela_single_vars') !== false ? null : Vela_Template_Engine::scan($template);
        $vars = self::global_vars($needed === null ? null : $template);
        $vars['title']          = esc_html(get_the_title());
        $vars['content']        = $content;
        $vars['excerpt']        = esc_html(self::excerpt($post_id, 40));
        $vars['date']           = esc_html(get_the_date());
        $vars['modified']       = esc_html(get_the_modified_date());
        $vars['author']         = esc_html(get_the_author());
        $vars['author_url']     = esc_url(get_author_posts_url((int) get_the_author_meta('ID')));
        $vars['permalink']      = esc_url(get_permalink($post_id));
        $vars['featured_image'] = get_the_post_thumbnail($post_id, 'full', ['class' => 'ss-cover-img', 'loading' => 'eager']);
        $vars['categories']     = self::categories_enabled() ? self::terms_html($post_id, 'category') : '';
        $vars['tags']           = self::terms_html($post_id, 'post_tag');
        $vars['breadcrumb']     = self::breadcrumb();
        $vars['toc']            = $toc;
        $vars['related']        = $needed === null || in_array('related', $needed, true) ? self::related_html($post_id) : '';
        $vars['adjacent']       = $needed === null || in_array('adjacent', $needed, true) ? self::adjacent('prev') . self::adjacent('next') : '';

        // MoRank's thumbnail placeholder is a URL, unlike {{featured_image}}.
        $vars['post_title']     = $vars['title'];
        $vars['post_content']   = $vars['content'];
        $vars['post_date']      = $vars['date'];
        $vars['post_thumbnail'] = esc_url((string) get_the_post_thumbnail_url($post_id, 'full'));

        $definition = Vela_Content::definition(get_post_type($post_id));
        if ($definition) {
            if (!Vela_Content::builtin($definition['key'])) $vars['categories'] = !empty($definition['classification']) ? self::terms_html($post_id, Vela_Content::taxonomy($definition['key'])) : '';
            $vars['thumbnail'] = $vars['featured_image'];
            $vars = array_merge($vars, Vela_Content::template_vars($post_id));
        }
        $vars = apply_filters('vela_single_vars', $vars, $post_id);

        return Vela_Template_Engine::render($template, $vars);
    }

    public static function render_archive() {
        if (class_exists('Vela_Cache_Dependencies') && !is_home()) Vela_Cache_Dependencies::conservative();
        $loop = '';
        $card = self::get('card_template');

        if (have_posts()) {
            while (have_posts()) {
                the_post();
                $loop .= self::render_card(get_the_ID(), $card);
            }
        } else {
            $loop = '<p class="ss-empty">Nothing found.</p>';
        }

        $template = Vela_Content::template(Vela_Content::archive_type(), 'archive_template', self::get('archive_template'));
        $vars = self::global_vars(has_filter('vela_archive_vars') !== false ? null : $template);
        $vars['archive_title']       = esc_html(self::archive_title());
        $vars['archive_description'] = wp_kses_post(get_the_archive_description());
        $vars['loop']                = $loop;
        $vars['pagination']          = self::pagination();
        // Legacy archives expect both the card grid and pagination in one slot.
        $vars['blog_list']           = '<div class="ss-loop">' . $loop . '</div>'
            . ($vars['pagination'] !== '' ? '<nav class="ss-pagination" aria-label="Pagination">' . $vars['pagination'] . '</nav>' : '');
        $vars['breadcrumb']          = self::breadcrumb();
        $vars['result_count']        = (string) (int) $GLOBALS['wp_query']->found_posts;
        $vars['search_query']        = esc_html(get_search_query());

        $vars = apply_filters('vela_archive_vars', $vars);

        return Vela_Template_Engine::render(Vela_HTML_Compatibility::normalize_search_forms($template), $vars);
    }

    public static function render_404() {
        $template = self::get('404_template');
        $vars = self::global_vars($template);
        $vars['breadcrumb'] = self::breadcrumb();
        return Vela_Template_Engine::render($template, $vars);
    }

    /* ---------------------------------------------------------------------
     * 变量
     * ------------------------------------------------------------------ */

    public static function global_vars($template = null) {
        // No-argument callers retain the eager API. Scan conditions as well as output slots.
        $needed = $template === null ? null : Vela_Template_Engine::scan($template);
        return [
            'site_name'  => esc_html(get_bloginfo('name')),
            'tagline'    => esc_html(get_bloginfo('description')),
            'home_url'   => esc_url(home_url('/')),
            'year'       => esc_html(date_i18n('Y')),
            'nav'        => $needed === null || in_array('nav', $needed, true) ? self::nav_menu('primary') : '',
            'footer_nav' => $needed === null || in_array('footer_nav', $needed, true) ? self::nav_menu('footer') : '',
        ];
    }

    private static function nav_menu($location) {
        if (has_nav_menu($location)) {
            $render = function () use ($location) {
                // Integer 0 follows WordPress's unlimited-depth convention.
                $depth = apply_filters('vela_nav_menu_depth', 4, $location);
                $depth = is_int($depth) && $depth >= 0 ? $depth : 4;
                return wp_nav_menu([
                    'theme_location' => $location,
                    'container'      => false,
                    'menu_class'     => 'vela-menu',
                    'depth'          => $depth,
                    'echo'           => false,
                ]);
            };
            return class_exists('Vela_Cache_Dependencies') ? Vela_Cache_Dependencies::navigation($render) : $render();
        }
        if ($location === 'primary') {
            $render = function () { return '<ul class="vela-menu">'
                . wp_list_pages(['title_li' => '', 'echo' => false, 'depth' => 1])
                . '</ul>'; };
            return class_exists('Vela_Cache_Dependencies') ? Vela_Cache_Dependencies::navigation($render, false) : $render();
        }
        return '';
    }

    private static function render_card($post_id, $template) {
        if (class_exists('Vela_Cache_Dependencies')) Vela_Cache_Dependencies::depend_on_post((int) $post_id);
        $vars = [
            'permalink' => esc_url(get_permalink($post_id)),
            'title'     => esc_html(get_the_title($post_id)),
            'excerpt'   => esc_html(self::excerpt($post_id, 26)),
            'date'      => esc_html(get_the_date('', $post_id)),
            'thumbnail' => get_the_post_thumbnail($post_id, 'medium_large', ['class' => 'ss-card-img', 'loading' => 'lazy']),
            'category'  => self::categories_enabled() ? esc_html(self::first_term_name($post_id, 'category')) : '',
        ];
        $vars['post_title'] = $vars['title'];
        $vars['post_date'] = $vars['date'];
        $vars['post_thumbnail'] = esc_url((string) get_the_post_thumbnail_url($post_id, 'medium_large'));
        $definition = Vela_Content::definition(get_post_type($post_id));
        if ($definition) {
            if (!Vela_Content::builtin($definition['key'])) {
                $vars['category'] = !empty($definition['classification']) ? esc_html(self::first_term_name($post_id, Vela_Content::taxonomy($definition['key']))) : '';
                $vars['categories'] = !empty($definition['classification']) ? self::terms_html($post_id, Vela_Content::taxonomy($definition['key'])) : '';
            }
            $vars['featured_image'] = $vars['thumbnail'];
            $vars = array_merge($vars, Vela_Content::template_vars($post_id));
            $template = Vela_Content::template(get_post_type($post_id), 'card_template', $template);
        }
        $vars = apply_filters('vela_card_vars', $vars, $post_id);
        return Vela_Template_Engine::render($template, $vars);
    }

    private static function terms_html($post_id, $taxonomy) {
        $terms = get_the_terms($post_id, $taxonomy);
        if (!$terms || is_wp_error($terms)) {
            return '';
        }
        $links = [];
        foreach ($terms as $term) {
            $links[] = '<a href="' . esc_url(get_term_link($term)) . '">' . esc_html($term->name) . '</a>';
        }
        return implode('', $links);
    }

    private static function first_term_name($post_id, $taxonomy) {
        $terms = get_the_terms($post_id, $taxonomy);
        if (!$terms || is_wp_error($terms)) {
            return '';
        }
        return $terms[0]->name;
    }

    private static function excerpt($post_id, $words = 30) {
        $post = get_post($post_id);
        if (!$post) {
            return '';
        }
        if (trim((string) $post->post_excerpt) !== '') {
            return wp_strip_all_tags($post->post_excerpt);
        }
        $text = wp_strip_all_tags(strip_shortcodes((string) $post->post_content));
        $text = preg_replace('/\s+/u', ' ', $text);
        return wp_trim_words($text, $words, '…');
    }

    private static function archive_title() {
        if (is_search()) {
            return sprintf('Search results for "%s"', get_search_query());
        }
        if (is_home()) {
            $blog_id = (int) get_option('page_for_posts');
            if ($blog_id > 0) {
                if (class_exists('Vela_Cache_Dependencies')) Vela_Cache_Dependencies::depend_on_post($blog_id);
                return get_the_title($blog_id);
            }
            return 'Blog';
        }
        if (is_category() || is_tag() || is_tax()) {
            return single_term_title('', false);
        }
        if (is_author()) {
            return (string) get_the_author();
        }
        if (is_post_type_archive()) {
            return post_type_archive_title('', false);
        }
        $title = get_the_archive_title();
        if ($title === '') {
            return 'Archive';
        }
        return wp_strip_all_tags($title);
    }

    private static function pagination() {
        $links = paginate_links([
            'type'      => 'array',
            'mid_size'  => 1,
            'prev_text' => '&larr;',
            'next_text' => '&rarr;',
        ]);
        if (!$links) {
            return '';
        }
        $html = '<ul class="ss-page-numbers">';
        foreach ($links as $link) {
            $html .= '<li>' . $link . '</li>';
        }
        $html .= '</ul>';
        return $html;
    }

    private static function breadcrumb() {
        $items = [['Home', home_url('/')]];

        if (is_singular()) {
            $definition = Vela_Content::definition(get_post_type(get_queried_object_id()));
            if ($definition && !Vela_Content::builtin($definition['key'])) {
                $items[] = [$definition['label'], get_post_type_archive_link(Vela_Content::post_type($definition['key']))];
            } elseif (is_single() && self::categories_enabled()) {
                $cats = get_the_category();
                if ($cats) {
                    $items[] = [$cats[0]->name, get_category_link($cats[0])];
                }
            }
            $items[] = [get_the_title(), ''];
        } elseif (is_post_type_archive() && Vela_Content::archive_type() !== '') {
            $definition = Vela_Content::definition(Vela_Content::archive_type());
            $items[] = [$definition['label'], ''];
        } elseif (is_category() || is_tag() || is_tax()) {
            $items[] = [single_term_title('', false), ''];
        } elseif (is_search()) {
            $items[] = ['Search', ''];
        } elseif (is_404()) {
            $items[] = ['404', ''];
        } elseif (is_home()) {
            $items[] = ['Blog', ''];
        }

        $html = '<nav class="ss-breadcrumb" aria-label="Breadcrumb">';
        $last = count($items) - 1;
        foreach ($items as $index => $item) {
            if ($item[1] !== '' && $index !== $last) {
                $html .= '<a href="' . esc_url($item[1]) . '">' . esc_html($item[0]) . '</a>';
            } else {
                $html .= '<span>' . esc_html($item[0]) . '</span>';
            }
            if ($index !== $last) {
                $html .= '<span class="ss-sep">/</span>';
            }
        }
        $html .= '</nav>';
        return $html;
    }

    private static function adjacent($direction) {
        if (class_exists('Vela_Cache_Dependencies')) Vela_Cache_Dependencies::depend_on_query(get_post_type(get_queried_object_id()));
        $post = get_adjacent_post(false, '', $direction === 'prev');
        if (!$post) {
            return '';
        }
        $label = $direction === 'prev' ? '&larr; Previous' : 'Next &rarr;';
        return '<a class="ss-adj ss-adj-' . esc_attr($direction) . '" href="' . esc_url(get_permalink($post)) . '">'
            . '<span>' . $label . '</span><strong>' . esc_html(get_the_title($post)) . '</strong></a>';
    }

    private static function related_html($post_id) {
        $categories = self::categories_enabled() ? wp_get_post_categories($post_id) : [];
        $definition = Vela_Content::definition(get_post_type($post_id));
        $args = [
            'post_type'           => $definition ? Vela_Content::post_type($definition['key']) : 'post',
            'post_status'         => 'publish',
            'posts_per_page'      => 3,
            'post__not_in'        => [$post_id],
            'category__in'        => $categories,
            'ignore_sticky_posts' => true,
            'no_found_rows'       => true,
        ];
        if ($definition && !Vela_Content::builtin($definition['key'])) {
            unset($args['category__in']);
            if (!empty($definition['classification'])) {
                $taxonomy = Vela_Content::taxonomy($definition['key']);
                $terms = wp_get_object_terms($post_id, $taxonomy, ['fields'=>'ids']);
                if ($terms && !is_wp_error($terms)) $args['tax_query'] = [['taxonomy'=>$taxonomy,'field'=>'term_id','terms'=>$terms]];
            }
        }
        // Includes empty results and posts newly entering the related list.
        $args['vela_cache_dependency_types'] = [$args['post_type']];
        if (class_exists('Vela_Cache_Dependencies')) Vela_Cache_Dependencies::depend_on_query($args['post_type']);
        $query = new WP_Query($args);
        if (!$query->have_posts()) {
            return '';
        }
        $html = '';
        $card = self::get('card_template');
        while ($query->have_posts()) {
            $query->the_post();
            $html .= self::render_card(get_the_ID(), $card);
        }
        wp_reset_postdata();
        return $html;
    }

    /**
     * 为正文 h2/h3 补 id 并生成目录。
     * 返回 [处理后的正文, 目录 HTML]。
     */
    private static function build_toc($html) {
        if (!preg_match('/<h[23]\b/i', (string) $html)) {
            return [$html, ''];
        }

        $original = (string) $html;
        $items = [];
        $html = preg_replace_callback('/<h([23])([^>]*)>(.*?)<\/h\1>/is', function ($matches) use (&$items) {
            $level = (int) $matches[1];
            $attrs = $matches[2];
            $inner = $matches[3];
            $text  = trim(wp_strip_all_tags($inner));
            if ($text === '') {
                return $matches[0];
            }

            $id = '';
            if (preg_match('/\bid\s*=\s*(["\'])(.*?)\1/i', $attrs, $found)) {
                $id = $found[2];
            }
            if ($id === '') {
                $id = sanitize_title($text);
                if ($id === '') {
                    $id = 'section-' . (count($items) + 1);
                }
            }

            $base = $id;
            $suffix = 2;
            while (isset($items[$id])) {
                $id = $base . '-' . $suffix++;
            }

            $items[$id] = ['level' => $level, 'text' => $text];

            if (!preg_match('/\bid\s*=\s*(["\'])(.*?)\1/i', $attrs)) {
                return '<h' . $level . $attrs . ' id="' . esc_attr($id) . '">' . $inner . '</h' . $level . '>';
            }
            if ($found[2] !== $id) {
                $attrs = preg_replace('/\bid\s*=\s*(["\'])(.*?)\1/i', 'id="' . esc_attr($id) . '"', $attrs);
                return '<h' . $level . $attrs . '>' . $inner . '</h' . $level . '>';
            }
            return $matches[0];
        }, $html);

        if (!is_string($html)) {
            return [$original, ''];
        }

        $toc = '<ol class="ss-toc-list">';
        foreach ($items as $id => $item) {
            $toc .= '<li class="ss-toc-l' . (int) $item['level'] . '">'
                . '<a href="#' . esc_attr($id) . '">' . esc_html($item['text']) . '</a></li>';
        }
        $toc .= '</ol>';

        return [$html, $toc];
    }

    /* ---------------------------------------------------------------------
     * 默认样式
     * ------------------------------------------------------------------ */

    private static function default_css() {
        return <<<'CSS'
:root{
  --ss-bg:#ffffff;
  --ss-surface:#f8fafc;
  --ss-text:#0f172a;
  --ss-muted:#64748b;
  --ss-brand:#2563eb;
  --ss-brand-strong:#1d4ed8;
  --ss-border:#e2e8f0;
  --ss-radius:14px;
  --ss-shell:1180px;
  --ss-font:-apple-system,BlinkMacSystemFont,"Segoe UI","Helvetica Neue",Arial,"PingFang SC","Microsoft YaHei",sans-serif;
}
*,*::before,*::after{box-sizing:border-box}
body{margin:0;background:var(--ss-bg);color:var(--ss-text);font-family:var(--ss-font);font-size:16px;line-height:1.65;-webkit-font-smoothing:antialiased}
img{max-width:100%;height:auto;display:block}
a{color:var(--ss-brand);text-decoration:none}
a:hover{color:var(--ss-brand-strong)}
.ss-shell{width:100%;max-width:var(--ss-shell);margin:0 auto;padding:0 24px}
.ss-header{position:sticky;top:0;z-index:50;background:rgba(255,255,255,.94);backdrop-filter:blur(10px);border-bottom:1px solid var(--ss-border)}
.ss-header-inner{display:flex;align-items:center;justify-content:space-between;gap:24px;min-height:68px}
.ss-brand{font-size:19px;font-weight:700;letter-spacing:-.01em;color:var(--ss-text)}
.ss-nav ul{display:flex;flex-wrap:wrap;gap:22px;list-style:none;margin:0;padding:0}
.ss-nav a{color:var(--ss-text);font-size:15px}
.ss-nav a:hover{color:var(--ss-brand)}
.ss-footer{border-top:1px solid var(--ss-border);background:var(--ss-surface);margin-top:80px}
.ss-footer-inner{display:flex;flex-wrap:wrap;justify-content:space-between;gap:16px;padding:28px 24px;font-size:14px;color:var(--ss-muted)}
.ss-footer-nav ul{display:flex;gap:18px;list-style:none;margin:0;padding:0}
.ss-page{min-height:40vh}
.ss-single{padding:48px 24px 0}
.ss-article{max-width:820px;margin:0 auto}
.ss-breadcrumb{font-size:13px;color:var(--ss-muted);margin-bottom:18px;display:flex;flex-wrap:wrap;gap:8px}
.ss-breadcrumb a{color:var(--ss-muted)}
.ss-article-title{font-size:clamp(28px,4vw,44px);line-height:1.2;letter-spacing:-.02em;margin:0 0 16px}
.ss-meta{display:flex;flex-wrap:wrap;align-items:center;gap:10px;font-size:14px;color:var(--ss-muted)}
.ss-dot{width:4px;height:4px;border-radius:50%;background:currentColor;opacity:.4;display:inline-block}
.ss-cover{margin:28px 0 0;border-radius:var(--ss-radius);overflow:hidden}
.ss-prose{font-size:17.5px;line-height:1.8;color:#1e293b;margin-top:32px}
.ss-prose>*+*{margin-top:1.1em}
.ss-prose h2{font-size:1.6em;line-height:1.3;margin:2em 0 .6em;letter-spacing:-.01em;color:var(--ss-text)}
.ss-prose h3{font-size:1.28em;line-height:1.35;margin:1.8em 0 .5em;color:var(--ss-text)}
.ss-prose h4{font-size:1.1em;margin:1.5em 0 .4em}
.ss-prose p{margin:0}
.ss-prose ul,.ss-prose ol{padding-left:1.4em;margin:0}
.ss-prose li+li{margin-top:.4em}
.ss-prose a{border-bottom:1px solid rgba(37,99,235,.3)}
.ss-prose img{border-radius:12px;margin:1.6em auto}
.ss-prose blockquote{margin:1.6em 0;padding:4px 0 4px 20px;border-left:3px solid var(--ss-brand);color:var(--ss-muted);font-style:italic}
.ss-prose pre{background:#0f172a;color:#e2e8f0;padding:18px 20px;border-radius:12px;overflow:auto;font-size:14px;line-height:1.6}
.ss-prose code{font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:.9em;background:#f1f5f9;padding:.15em .4em;border-radius:6px}
.ss-prose pre code{background:none;padding:0}
.ss-prose table{width:100%;border-collapse:collapse;font-size:15px;display:block;overflow-x:auto}
.ss-prose th,.ss-prose td{border:1px solid var(--ss-border);padding:10px 12px;text-align:left}
.ss-prose th{background:var(--ss-surface);font-weight:600}
.ss-prose hr{border:0;border-top:1px solid var(--ss-border);margin:2em 0}
.ss-toc{margin:32px 0 0;padding:18px 22px;background:var(--ss-surface);border:1px solid var(--ss-border);border-radius:var(--ss-radius);font-size:14.5px}
.ss-toc-title{margin:0 0 8px;font-weight:700;font-size:13px;letter-spacing:.08em;text-transform:uppercase;color:var(--ss-muted)}
.ss-toc-list{list-style:none;margin:0;padding:0;display:grid;gap:6px}
.ss-toc-l3{padding-left:16px}
.ss-toc-list a{color:var(--ss-text)}
.ss-tags{display:flex;flex-wrap:wrap;gap:8px;margin-top:36px}
.ss-tags a{font-size:13px;padding:4px 10px;border:1px solid var(--ss-border);border-radius:999px;color:var(--ss-muted)}
.ss-adj-nav{display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-top:48px;border-top:1px solid var(--ss-border);padding-top:28px}
.ss-adj{display:flex;flex-direction:column;gap:4px;font-size:13px;color:var(--ss-muted)}
.ss-adj strong{font-size:15px;color:var(--ss-text)}
.ss-adj-next{text-align:right}
.ss-related{margin-top:64px}
.ss-related-title{font-size:20px;margin:0 0 20px}
.ss-loop{display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:26px}
.ss-archive{padding:48px 24px 0;max-width:var(--ss-shell);margin:0 auto}
.ss-archive-title{font-size:clamp(26px,3.6vw,38px);margin:0 0 10px;letter-spacing:-.02em}
.ss-archive-desc{color:var(--ss-muted);margin:0 0 32px}
.ss-archive .ss-loop{margin-top:32px}
.ss-card{border:1px solid var(--ss-border);border-radius:var(--ss-radius);overflow:hidden;background:#fff;transition:transform .18s ease,box-shadow .18s ease}
.ss-card:hover{transform:translateY(-2px);box-shadow:0 12px 28px rgba(15,23,42,.08)}
.ss-card-link{display:flex;flex-direction:column;height:100%;color:inherit}
.ss-card-media{aspect-ratio:16/10;overflow:hidden;background:var(--ss-surface)}
.ss-card-media img{width:100%;height:100%;object-fit:cover}
.ss-card-body{padding:18px 20px 22px;display:flex;flex-direction:column;gap:8px}
.ss-card-meta{display:flex;align-items:center;gap:8px;font-size:12.5px;color:var(--ss-muted);margin:0}
.ss-card-title{font-size:18px;line-height:1.35;margin:0}
.ss-card-excerpt{font-size:14.5px;color:var(--ss-muted);margin:0}
.ss-pagination{margin-top:48px}
.ss-page-numbers{display:flex;flex-wrap:wrap;justify-content:center;gap:8px;list-style:none;margin:0;padding:0}
.ss-page-numbers li a,.ss-page-numbers li span{display:inline-flex;min-width:38px;height:38px;align-items:center;justify-content:center;padding:0 12px;border:1px solid var(--ss-border);border-radius:10px;font-size:14px;color:var(--ss-text)}
.ss-page-numbers li .current{background:var(--ss-brand);border-color:var(--ss-brand);color:#fff}
.ss-page-numbers li a:hover{background:var(--ss-surface)}
.ss-404{max-width:640px;margin:0 auto;padding:96px 24px;text-align:center}
.ss-404-code{font-size:13px;letter-spacing:.3em;color:var(--ss-muted);margin:0 0 10px}
.ss-404-title{font-size:clamp(28px,4vw,40px);margin:0 0 12px}
.ss-404-text{color:var(--ss-muted);margin:0 0 28px}
.ss-btn{display:inline-flex;align-items:center;gap:8px;padding:11px 22px;border-radius:999px;background:var(--ss-brand);color:#fff;font-weight:600;font-size:15px}
.ss-btn:hover{background:var(--ss-brand-strong);color:#fff}
@media (max-width:720px){
  .ss-header-inner{flex-wrap:wrap;gap:12px;padding:12px 0;min-height:auto}
  .ss-nav ul{gap:16px}
  .ss-single{padding-top:32px}
  .ss-adj-nav{grid-template-columns:1fr}
  .ss-adj-next{text-align:left}
  .ss-footer-inner{flex-direction:column}
}
CSS;
    }
}

if (!function_exists('vela_render_header')) {
    function vela_render_header() {
        Vela_Site_Templates::render_header();
    }
}
if (!function_exists('vela_render_footer')) {
    function vela_render_footer() {
        Vela_Site_Templates::render_footer();
    }
}
if (!function_exists('vela_render_view')) {
    function vela_render_view() {
        Vela_Site_Templates::render_view();
    }
}
