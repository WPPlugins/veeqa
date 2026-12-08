<?php
/**
 * Plugin Name:       veeqa
 * Plugin URI:        https://portal.veeqa.de
 * Description:       Prints the JSON-LD veeqa prepared for your pages and turns off the duplicate JSON-LD of Yoast SEO, Rank Math and WooCommerce on those pages.
 * Version:           1.0.0
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Author:            veeqa
 * Author URI:        https://veeqa.de
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       veeqa
 */

defined('ABSPATH') || exit;

define('VEEQA_VERSION', '1.0.0');
if (!defined('VEEQA_API_BASE')) {
	define('VEEQA_API_BASE', 'https://portal.veeqa.de/api/plugin/v1');
}

require_once __DIR__ . '/includes/url-key.php';
require_once __DIR__ . '/includes/store.php';
require_once __DIR__ . '/includes/site-info.php';
require_once __DIR__ . '/includes/client.php';
require_once __DIR__ . '/includes/delivery.php';
require_once __DIR__ . '/includes/hints.php';
require_once __DIR__ . '/includes/cron.php';
require_once __DIR__ . '/includes/admin.php';
require_once __DIR__ . '/includes/signature.php';
require_once __DIR__ . '/includes/writes.php';
require_once __DIR__ . '/includes/headings.php';
require_once __DIR__ . '/includes/robots.php';
require_once __DIR__ . '/includes/productAttributes.php';
require_once __DIR__ . '/includes/pageText.php';
require_once __DIR__ . '/includes/lookup.php';
require_once __DIR__ . '/includes/rest.php';

add_action('admin_init', 'veeqa_ensure_schedule');
add_action('wp', 'veeqa_on_wp');
add_action('wp_head', 'veeqa_print_meta_description');
add_filter('wp_content_img_tag', 'veeqa_filter_img_tag', 10, 3);
add_filter('render_block', 'veeqa_filter_image_block', 10, 2);
add_filter('robots_txt', 'veeqa_filter_robots_txt', 99, 2);
add_action('rest_api_init', 'veeqa_register_rest_routes');
add_action('save_post', 'veeqa_on_content_saved');
add_action('woocommerce_update_product', 'veeqa_on_content_saved');
add_action(VEEQA_SEND_CHANGED_EVENT, 'veeqa_send_changed');
add_action(VEEQA_REFRESH_EVENT, 'veeqa_refresh_blocks');
add_action('admin_menu', 'veeqa_admin_menu');
add_action('admin_post_veeqa_connect', 'veeqa_handle_connect');
add_action('admin_post_veeqa_disconnect', 'veeqa_handle_disconnect');

register_activation_hook(__FILE__, 'veeqa_activate');
register_deactivation_hook(__FILE__, 'veeqa_deactivate');
