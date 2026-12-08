<?php
defined('ABSPATH') || exit;

/*
 * The veeqa plugin API (VEEQA_API_BASE, `Authorization: Bearer <site key>`). Only the admin connect/disconnect
 * and WP-Cron call it — never a page view. veeqa unreachable or failing → the last delivered copy stays.
 */

const VEEQA_KEY_PATTERN   = '/^vq_live_[0-9A-Za-z]{32}$/';
const VEEQA_HTTP_TIMEOUT  = 10;
const VEEQA_MAX_CHANGED   = 50;

/** @return array|WP_Error the wp_remote_request() response */
function veeqa_api_request(string $method, string $path, string $key, ?array $body = null, array $headers = []) {
	$args = [
		'method'      => $method,
		'timeout'     => VEEQA_HTTP_TIMEOUT,
		'redirection' => 0,
		'headers'     => array_merge(['Authorization' => 'Bearer ' . $key, 'Accept' => 'application/json'], $headers),
	];
	if ($body !== null) {
		$args['headers']['Content-Type'] = 'application/json';
		$args['body']                    = wp_json_encode($body);
	}
	return wp_remote_request(VEEQA_API_BASE . $path, $args);
}

/** A short human-readable reason for a failed request (transport error, veeqa's error message or the status). */
function veeqa_api_error_message($response): string {
	if (is_wp_error($response)) {
		/* translators: %s: the transport error, e.g. a timeout */
		return sprintf(__('veeqa could not be reached: %s', 'veeqa'), $response->get_error_message());
	}
	$code = (int) wp_remote_retrieve_response_code($response);
	$data = json_decode(wp_remote_retrieve_body($response), true);
	if (is_array($data) && isset($data['message']) && is_string($data['message']) && $data['message'] !== '') {
		/* translators: 1: HTTP status code, 2: veeqa's error message */
		return sprintf(__('veeqa answered %1$d: %2$s', 'veeqa'), $code, $data['message']);
	}
	/* translators: %d: HTTP status code */
	return sprintf(__('veeqa answered with HTTP status %d.', 'veeqa'), $code);
}

/**
 * Connects this site to veeqa with a site key: sends the site URL, a fresh signing secret and the site info and
 * stores the delivery token veeqa hands back. A newer block version is fetched right after via WP-Cron.
 *
 * @return true|WP_Error
 */
function veeqa_connect(string $key) {
	$key = trim($key);
	if (!preg_match(VEEQA_KEY_PATTERN, $key)) {
		return new WP_Error('veeqa_invalid_key', __('This is not a veeqa site key. It starts with vq_live_ followed by 32 letters and digits.', 'veeqa'));
	}

	$secret   = wp_generate_password(48, false);
	$response = veeqa_api_request('POST', '/connect', $key, [
		'siteUrl'       => home_url(),
		'signingSecret' => $secret,
		'siteInfo'      => veeqa_site_info(),
	]);
	if (is_wp_error($response)) {
		return new WP_Error('veeqa_unreachable', veeqa_api_error_message($response));
	}

	$code = (int) wp_remote_retrieve_response_code($response);
	$data = json_decode(wp_remote_retrieve_body($response), true);
	if ($code === 401) {
		return new WP_Error('veeqa_invalid_key', __('veeqa does not know this site key. Copy the current key from Technical Actions in veeqa.', 'veeqa'));
	}
	if ($code === 409) {
		return new WP_Error('veeqa_site_mismatch', __('This site\'s address does not match the domain of the veeqa project the key belongs to.', 'veeqa'));
	}
	if ($code !== 200 || !is_array($data) || !isset($data['deliveryToken']) || !is_string($data['deliveryToken']) || $data['deliveryToken'] === '') {
		return new WP_Error('veeqa_connect_failed', veeqa_api_error_message($response));
	}

	veeqa_clear_connection();
	veeqa_update_settings([
		'key'            => $key,
		'signing_secret' => $secret,
		'delivery_token' => $data['deliveryToken'],
		'connected'      => true,
	]);
	veeqa_ensure_schedule();
	if (isset($data['version']) && is_string($data['version'])) {
		wp_schedule_single_event(time(), VEEQA_REFRESH_EVENT);
	}
	return true;
}

/**
 * Pulls the delivered blocks (conditional on the stored ETag). 200 → new copy; 304 → only last_fetch; 401 → the
 * key is gone, so stop printing at once; anything else (5xx, timeout, garbage) → keep the copy, note last_error.
 */
function veeqa_refresh_blocks(): void {
	$settings = veeqa_settings();
	if (!$settings['connected'] || $settings['key'] === '') return;

	$state    = veeqa_blocks();
	$headers  = is_string($state['etag']) && $state['etag'] !== '' ? ['If-None-Match' => $state['etag']] : [];
	$response = veeqa_api_request('GET', '/blocks', $settings['key'], null, $headers);
	if (is_wp_error($response)) {
		veeqa_update_settings(['last_error' => veeqa_api_error_message($response)]);
		return;
	}

	$code = (int) wp_remote_retrieve_response_code($response);
	if ($code === 304) {
		veeqa_update_settings(['last_fetch' => time(), 'last_error' => null]);
		return;
	}
	if ($code === 401) {
		veeqa_handle_revoked_key();
		return;
	}
	if ($code !== 200) {
		veeqa_update_settings(['last_error' => veeqa_api_error_message($response)]);
		return;
	}

	$data = json_decode(wp_remote_retrieve_body($response));
	if (!is_object($data) || !isset($data->blocks) || !is_object($data->blocks)
		|| !(property_exists($data, 'version') && (is_string($data->version) || $data->version === null))) {
		veeqa_update_settings(['last_error' => __('veeqa sent an unreadable answer; the last delivered JSON-LD stays in place.', 'veeqa')]);
		return;
	}
	// A disconnect (or a reconnect with another key) while this pull was in flight wins: its blocks are not stored,
	// and a disconnect that lands during the write takes them out again.
	if (!veeqa_still_connected($settings['key'])) return;
	$etag = wp_remote_retrieve_header($response, 'etag');
	veeqa_store_blocks($data->version, is_string($etag) && $etag !== '' ? $etag : null, get_object_vars($data->blocks));
	if (!veeqa_still_connected($settings['key'])) {
		veeqa_clear_blocks();
		return;
	}
	veeqa_update_settings(['last_fetch' => time(), 'last_error' => null]);
}

/** Tells veeqa that delivered pages changed (it re-renders them). Runs from WP-Cron, never during a save. */
function veeqa_send_changed($urls): void {
	$settings = veeqa_settings();
	if (!$settings['connected'] || $settings['key'] === '' || !is_array($urls)) return;
	$urls = array_slice(array_values(array_unique(array_filter($urls, 'is_string'))), 0, VEEQA_MAX_CHANGED);
	if (!$urls) return;
	$response = veeqa_api_request('POST', '/changed', $settings['key'], ['urls' => $urls]);
	if (!is_wp_error($response) && (int) wp_remote_retrieve_response_code($response) === 401) {
		veeqa_handle_revoked_key();
	}
}

/** veeqa answered 401: the key was rotated or revoked, so stop printing at once and tell the admin why. */
function veeqa_handle_revoked_key(): void {
	veeqa_clear_connection();
	veeqa_update_settings(['last_error' => __('veeqa no longer accepts the site key, so the plugin stopped delivering JSON-LD. Connect again with the current key.', 'veeqa')]);
}

/** Tells veeqa the site disconnects. Best effort: the caller clears the local connection either way. */
function veeqa_disconnect_remote(): void {
	$settings = veeqa_settings();
	if ($settings['key'] === '') return;
	veeqa_api_request('POST', '/disconnect', $settings['key']);
}
