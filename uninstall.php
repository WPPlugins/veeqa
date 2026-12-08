<?php
// Removes everything the plugin stored. veeqa itself is not contacted; disconnect first to end the connection there.
defined('WP_UNINSTALL_PLUGIN') || exit;

require_once __DIR__ . '/includes/store.php';

veeqa_purge_all();
delete_option('veeqa_settings');
