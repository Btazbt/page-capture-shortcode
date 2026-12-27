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
// delete_option() leaves a persistent object-cache entry in place when the
// options table row is already gone. Drop the lock from the options cache
// group so a later install is not blocked by a leftover value.
wp_cache_delete('page_capture_lock', 'options');
$pcs_alloptions = wp_cache_get('alloptions', 'options');
if (is_array($pcs_alloptions) && array_key_exists('page_capture_lock', $pcs_alloptions)) {
    unset($pcs_alloptions['page_capture_lock']);
    wp_cache_set('alloptions', $pcs_alloptions, 'options');
}
$pcs_notoptions = wp_cache_get('notoptions', 'options');
if (is_array($pcs_notoptions) && isset($pcs_notoptions['page_capture_lock'])) {
    unset($pcs_notoptions['page_capture_lock']);
    wp_cache_set('notoptions', $pcs_notoptions, 'options');
}
