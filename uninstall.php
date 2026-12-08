<?php
// Runs when the plugin is deleted from the Plugins screen. The saved image is left in uploads.
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}
wp_clear_scheduled_hook('page_capture_capture');
wp_clear_scheduled_hook('page_capture_first_run');
delete_option('page_capture_options');
delete_option('page_capture_state');
delete_option('page_capture_lock');
