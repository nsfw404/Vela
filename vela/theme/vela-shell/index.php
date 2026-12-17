<?php
/**
 * 空壳主题唯一入口模板。
 * 单页、页面、归档、搜索、404 都由 Vela 插件在
 * vela_render_view() 内部按条件分发。
 */

get_header();
vela_render_view();
get_footer();