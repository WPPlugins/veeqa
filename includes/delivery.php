<?php
defined('ABSPATH') || exit;

/*
 * Front-end delivery: the only code that runs on every page view. One get_option of the small index and, when blocks
 * exist, one of the per-key option of this URL; on a hit the stored block is printed in wp_head and the JSON-LD of
 * Yoast, Rank Math and WooCommerce is switched off for this request. Any other request is left exactly as it is.
 */

/** Handler of the `wp` action. */
function veeqa_on_wp($wp): void {
	if (is_admin() || wp_is_serving_rest_request() || is_feed() || is_404()) return;

	$index = veeqa_blocks();
	if ($index['count'] === 0) return;

	$request = is_object($wp) && isset($wp->request) && is_string($wp->request) ? $wp->request : '';
	$block   = veeqa_block_for_key(veeqa_delivery_key(home_url($request)), $index);
	if ($block === null) return;
	if (veeqa_is_delivery_fetch()) {
		// veeqa's own fetch sees the unsuppressed page: keep page caches from storing it for visitors.
		nocache_headers();
		return;
	}

	add_action('wp_head', function () use ($block) { veeqa_print_block($block); }, 1);
	veeqa_suppress_other_json_ld();
}

/** veeqa's own delivery crawl (valid X-Veeqa-Delivery token) must see the page as WordPress renders it. */
function veeqa_is_delivery_fetch(): bool {
	$header = isset($_SERVER['HTTP_X_VEEQA_DELIVERY']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_X_VEEQA_DELIVERY'])) : '';
	if (!is_string($header) || $header === '') return false;
	$token = veeqa_settings()['delivery_token'];
	return is_string($token) && $token !== '' && hash_equals($token, $header);
}

function veeqa_print_block($block): void {
	// JSON_HEX_TAG/JSON_HEX_AMP: "<", ">" and "&" are printed as JSON unicode escapes (backslash-u003C ...), so no
	// "</script" or "<!--" can end or confuse the script element.
	$json = wp_json_encode($block, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
	if (!is_string($json)) return;
	// data-veeqa marks the block as veeqa's own: should a page cache serve it to veeqa's delivery crawl, veeqa ignores
	// it instead of counting it as the site's existing markup.
	wp_print_inline_script_tag($json, ['type' => 'application/ld+json', 'data-veeqa' => '1']);
}

function veeqa_suppress_other_json_ld(): void {
	add_filter('wpseo_json_ld_output', '__return_false');
	add_filter('rank_math/json_ld', fn() => [], 999);
	add_filter('woocommerce_structured_data_product', '__return_empty_array');
	if (function_exists('WC')) {
		$wc = WC();
		if (is_object($wc) && isset($wc->structured_data) && is_object($wc->structured_data)) {
			remove_action('wp_footer', [$wc->structured_data, 'output_structured_data'], 10);
		}
	}
}
