<?php
defined('ABSPATH') || exit;

/**
 * Handler of `save_post` and `woocommerce_update_product`: when the saved page is one veeqa delivers, a change
 * hint goes out a minute later via WP-Cron, so the save itself never waits on veeqa. WP-Cron drops an identical
 * event scheduled within ten minutes, so the double hook on a product save sends one hint.
 */
function veeqa_on_content_saved($post_id): void {
	$post_id = (int) $post_id;
	if ($post_id <= 0 || wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) return;

	$index = veeqa_blocks();
	if ($index['count'] === 0) return;

	$url = get_permalink($post_id);
	if (!is_string($url) || $url === '' || veeqa_block_for_key(veeqa_delivery_key($url), $index) === null) return;

	wp_schedule_single_event(time() + 60, VEEQA_SEND_CHANGED_EVENT, [[$url]]);
}
