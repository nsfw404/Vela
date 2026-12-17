<?php
if (!defined('ABSPATH')) exit;

final class Vela_Capabilities {

    const MANAGE = 'manage_inquiry_ai';
    const VIEW = 'view_inquiry_ai';

    public static function install() {
        $admin = get_role('administrator');
        if ($admin) {
            $admin->add_cap(self::MANAGE, true);
            $admin->add_cap(self::VIEW, true);
        }
        $editor = get_role('editor');
        if ($editor) $editor->add_cap(self::VIEW, true);
    }

    public static function can_manage() {
        return current_user_can(self::MANAGE) || current_user_can('manage_options');
    }

    public static function can_view() {
        return current_user_can(self::VIEW) || self::can_manage();
    }
}
