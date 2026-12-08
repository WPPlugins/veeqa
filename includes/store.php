<?php
defined('ABSPATH') || exit;

/*
 * All options are autoload = false: they stay out of the autoloaded options WordPress loads on every request and are
 * read on demand.
 *   veeqa_settings:              key, signing_secret, delivery_token, connected, last_fetch (unix time), last_error
 *   veeqa_blocks:                the small index - version (delivery run id), etag (as veeqa sent it), count,
 *                                generation (null while nothing is stored)
 *   veeqa_b_<generation>_<sha1>: one delivered block (JSON-LD) per delivery key, sha1 of the key
 *   veeqa_k_<generation>:        the delivery keys of that generation (read only to delete it)
 * A front-end page view reads the index and, when blocks exist, the one per-key option of its URL - never the whole
 * set. A new copy is written under a fresh generation first, then the index flips to it, then the old generation is
 * deleted, so a page view never sees a half-written set.
 * Blocks are kept as decoded JSON objects (stdClass), so an empty object stays `{}` when printed.
 */

const VEEQA_SETTINGS_OPTION     = 'veeqa_settings';
const VEEQA_BLOCKS_OPTION       = 'veeqa_blocks';
const VEEQA_BLOCK_OPTION_PREFIX = 'veeqa_b_';
const VEEQA_KEYS_OPTION_PREFIX  = 'veeqa_k_';

function veeqa_default_settings(): array {
	return [
		'key'            => '',
		'signing_secret' => '',
		'delivery_token' => '',
		'connected'      => false,
		'last_fetch'     => null,
		'last_error'     => null,
	];
}

function veeqa_default_blocks(): array {
	return ['version' => null, 'etag' => null, 'count' => 0, 'generation' => null];
}

function veeqa_settings(): array {
	$stored = get_option(VEEQA_SETTINGS_OPTION, []);
	return array_merge(veeqa_default_settings(), is_array($stored) ? $stored : []);
}

/**
 * The settings as stored right now. Drops this request's cached copy first, so a disconnect or reconnect saved by a
 * parallel request (veeqa's signed /disconnect while a pull is in flight) is seen.
 */
function veeqa_settings_fresh(): array {
	wp_cache_delete(VEEQA_SETTINGS_OPTION, 'options');
	return veeqa_settings();
}

/** Merges into the stored settings as they are now, never into a copy read before a parallel disconnect. */
function veeqa_update_settings(array $changes): void {
	update_option(VEEQA_SETTINGS_OPTION, array_merge(veeqa_settings_fresh(), $changes), false);
}

/** True while the site is still connected with $key (fresh read). */
function veeqa_still_connected(string $key): bool {
	$settings = veeqa_settings_fresh();
	return $settings['connected'] && $key !== '' && hash_equals($settings['key'], $key);
}

/** The index of the delivered copy: version, etag, count and generation (no blocks). */
function veeqa_blocks(): array {
	$stored = get_option(VEEQA_BLOCKS_OPTION, []);
	$state  = array_merge(veeqa_default_blocks(), is_array($stored) ? $stored : []);
	$state['count'] = is_int($state['count']) ? $state['count'] : 0;
	if (!is_string($state['generation']) || $state['generation'] === '') $state['generation'] = null;
	// A copy in the earlier single-option format (blocks inside veeqa_blocks) is not read any more; dropping its ETag
	// makes the next pull fetch the set again instead of answering 304 forever.
	if ($state['generation'] === null && is_array($stored) && array_key_exists('blocks', $stored)) {
		$state = veeqa_default_blocks();
	}
	return array_intersect_key($state, veeqa_default_blocks());
}

function veeqa_block_option_name(string $generation, string $key): string {
	return VEEQA_BLOCK_OPTION_PREFIX . $generation . '_' . sha1($key);
}

/** The delivered block of one delivery key, or null. Pass the index when the caller already read it. */
function veeqa_block_for_key(string $key, ?array $index = null) {
	$index = $index ?? veeqa_blocks();
	if ($index['generation'] === null || $index['count'] === 0) return null;
	return get_option(veeqa_block_option_name($index['generation'], $key), null);
}

/** Every delivered block, keyed by delivery key (admin and tests; the front end uses veeqa_block_for_key). */
function veeqa_all_blocks(): array {
	$index = veeqa_blocks();
	if ($index['generation'] === null) return [];
	$keys   = get_option(VEEQA_KEYS_OPTION_PREFIX . $index['generation'], []);
	$blocks = [];
	foreach (is_array($keys) ? $keys : [] as $key) {
		if (!is_string($key)) continue;
		$block = get_option(veeqa_block_option_name($index['generation'], $key), null);
		if ($block !== null) $blocks[$key] = $block;
	}
	return $blocks;
}

/** Writes a new copy under a fresh generation, flips the index to it, then deletes the old generation. */
function veeqa_store_blocks(?string $version, ?string $etag, array $blocks): void {
	$old = veeqa_blocks()['generation'];
	do {
		$generation = bin2hex(random_bytes(6));
	} while ($generation === $old);

	$keys = [];
	foreach ($blocks as $key => $block) {
		$key = (string) $key;
		update_option(veeqa_block_option_name($generation, $key), $block, false);
		$keys[] = $key;
	}
	update_option(VEEQA_KEYS_OPTION_PREFIX . $generation, $keys, false);
	update_option(VEEQA_BLOCKS_OPTION, ['version' => $version, 'etag' => $etag, 'count' => count($keys), 'generation' => $generation], false);
	veeqa_delete_block_generation($old);
}

/** Deletes the per-key options and the key list of one generation. */
function veeqa_delete_block_generation(?string $generation): void {
	if ($generation === null || $generation === '') return;
	$keys = get_option(VEEQA_KEYS_OPTION_PREFIX . $generation, []);
	foreach (is_array($keys) ? $keys : [] as $key) {
		if (is_string($key)) delete_option(veeqa_block_option_name($generation, $key));
	}
	delete_option(VEEQA_KEYS_OPTION_PREFIX . $generation);
}

/** Deletes the whole delivered copy: the current generation and the index. */
function veeqa_clear_blocks(): void {
	veeqa_delete_block_generation(veeqa_blocks()['generation']);
	update_option(VEEQA_BLOCKS_OPTION, veeqa_default_blocks(), false);
}

/**
 * Removes everything the plugin stored except veeqa_settings: the delivered blocks (every generation, also one an
 * interrupted refresh never switched to), the robots groups, veeqa's post meta and its cron events.
 */
function veeqa_purge_all(): void {
	veeqa_clear_blocks();
	delete_option('veeqa_blocks');
	global $wpdb;
	if (isset($wpdb) && is_object($wpdb)) {
		// The per-key option names are not all known (a generation an interrupted refresh never switched to has no index
		// entry), so they are matched by prefix. Options are not cached per prefix, nothing to invalidate beyond them.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query($wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like('veeqa_b_') . '%',
			$wpdb->esc_like('veeqa_k_') . '%'
		));
	}
	wp_unschedule_hook('veeqa_refresh_event');
	wp_unschedule_hook('veeqa_send_changed_event');
	delete_post_meta_by_key('_veeqa_meta_description');
	delete_post_meta_by_key('_veeqa_alt');
	delete_post_meta_by_key('_veeqa_content_hash');
	delete_post_meta_by_key('_veeqa_previous_hashes');
	delete_option('veeqa_robots_groups');
}

/**
 * Forgets the connection and the delivered copy: nothing is printed any more until the next connect, and the hourly
 * pull stops (veeqa_connect() schedules it again).
 */
function veeqa_clear_connection(): void {
	update_option(VEEQA_SETTINGS_OPTION, veeqa_default_settings(), false);
	veeqa_clear_blocks();
	wp_unschedule_hook('veeqa_refresh_event');
}
