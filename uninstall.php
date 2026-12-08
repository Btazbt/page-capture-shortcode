<?php
// Runs when the plugin is deleted from the Plugins screen. The saved image is left in uploads.
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}
wp_clear_scheduled_hook('simplepints_snapshot_capture');
wp_clear_scheduled_hook('simplepints_snapshot_first_run');
delete_option('simplepints_snapshot_options');
delete_option('simplepints_snapshot_state');
delete_option('simplepints_snapshot_lock');
