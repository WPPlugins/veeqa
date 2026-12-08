<?php
defined('ABSPATH') || exit;

/*
 * The REST routes veeqa calls (namespace veeqa/v1). Every route is signed with the signing secret the plugin sent
 * on connect; the signature covers the fixed path /wp-json/veeqa/v1/<route>, whatever subdirectory or permalink
 * mode the site uses, and the raw request body. Not connected, unsigned or wrongly signed → 401.
 */

const VEEQA_REST_NAMESPACE = 'veeqa/v1';

function veeqa_register_rest_routes(): void {
	$routes = [
		'/status'           => ['GET', 'veeqa_rest_status'],
		'/refresh'          => ['POST', 'veeqa_rest_refresh'],
		'/disconnect'       => ['POST', 'veeqa_rest_disconnect'],
		'/lookup'           => ['POST', 'veeqa_rest_lookup'],
		'/alt-text'         => ['POST', 'veeqa_rest_alt_text'],
		'/meta-description' => ['POST', 'veeqa_rest_meta_description'],
		'/robots'           => ['POST', 'veeqa_rest_robots'],
		'/headings'         => ['POST', 'veeqa_rest_headings'],
		'/product-attributes' => ['POST', 'veeqa_rest_product_attributes'],
		'/page-text'        => ['POST', 'veeqa_rest_page_text'],
		'/restore'          => ['POST', 'veeqa_rest_restore'],
		'/purge'            => ['POST', 'veeqa_rest_purge'],
	];
	foreach ($routes as $route => [$method, $callback]) {
		$signed_path = '/wp-json/' . VEEQA_REST_NAMESPACE . $route;
		register_rest_route(VEEQA_REST_NAMESPACE, $route, [
			'methods'             => $method,
			'callback'            => $callback,
			'permission_callback' => fn($request) => veeqa_rest_authorize($request, $signed_path),
		]);
	}
}

/** @return true|WP_Error */
function veeqa_rest_authorize($request, string $signed_path) {
	$settings  = veeqa_settings();
	$secret    = is_string($settings['signing_secret']) ? $settings['signing_secret'] : '';
	$timestamp = $request->get_header('x-veeqa-timestamp');
	$signature = $request->get_header('x-veeqa-signature');
	if ($settings['connected'] && is_string($timestamp) && is_string($signature)
		&& veeqa_verify_signature($request->get_method(), $signed_path, $request->get_body(), $timestamp, $signature, $secret, time())) {
		return true;
	}
	return new WP_Error('unauthorized', __('The request is not signed by veeqa for this site.', 'veeqa'), ['status' => 401]);
}

/** The JSON object of the raw (signed) body, or null. */
function veeqa_rest_json($request): ?array {
	$data = json_decode($request->get_body(), true);
	return is_array($data) && !array_is_list($data) ? $data : null;
}

function veeqa_invalid_request(): WP_Error {
	return new WP_Error('invalid_request', __('The request body is not what this route expects.', 'veeqa'), ['status' => 400]);
}

function veeqa_rest_status($request): array {
	$key = (string) veeqa_settings()['key'];
	return [
		'pluginVersion'  => VEEQA_VERSION,
		'keyFingerprint' => substr(hash('sha256', $key), 0, 12),
		'siteInfo'       => veeqa_site_info(),
	];
}

/**
 * Pulls the blocks at once. Always HTTP 200 (the signed call itself succeeded); `ok` false when the pull failed
 * (veeqa unreachable, an error status or an unreadable answer: the last copy stays, `version` is its version; or 401:
 * the connection is cleared). veeqa_refresh_blocks() notes every failure in last_error and clears it on success.
 */
function veeqa_rest_refresh($request): array {
	veeqa_refresh_blocks();
	$settings = veeqa_settings();
	return ['ok' => $settings['connected'] && $settings['last_error'] === null, 'version' => veeqa_blocks()['version']];
}

function veeqa_rest_disconnect($request): array {
	veeqa_clear_connection();
	return ['ok' => true];
}

/** Removes everything veeqa stored on the site except the connection itself (veeqa_settings): veeqa disconnects afterwards. */
function veeqa_rest_purge($request): array {
	veeqa_purge_all();
	return ['ok' => true];
}

/** @return array|WP_Error */
function veeqa_rest_lookup($request) {
	$data = veeqa_rest_json($request);
	if ($data === null || !veeqa_is_lookup_list($data['images'] ?? null) || !veeqa_is_lookup_list($data['pages'] ?? null)) return veeqa_invalid_request();
	return veeqa_lookup($data['images'], $data['pages']);
}

/** @return array|WP_Error */
function veeqa_rest_alt_text($request) {
	$data = veeqa_rest_json($request);
	if ($data === null || !is_string($data['text'] ?? null) || !veeqa_is_alt_target($data)) return veeqa_invalid_request();
	return veeqa_write_alt_text($data, $data['text']);
}

/** @return array|WP_Error */
function veeqa_rest_meta_description($request) {
	$data = veeqa_rest_json($request);
	if ($data === null || !is_string($data['text'] ?? null) || !veeqa_is_meta_target($data)) return veeqa_invalid_request();
	return veeqa_write_meta_description($data, $data['text']);
}

/** @return array|WP_Error */
function veeqa_rest_robots($request) {
	$data = veeqa_rest_json($request);
	if ($data === null || !is_string($data['groups'] ?? null) || !veeqa_robots_groups_valid($data['groups'])) return veeqa_invalid_request();
	return veeqa_write_robots($data['groups']);
}

/** @return array|WP_Error */
function veeqa_rest_headings($request) {
	$data = veeqa_rest_json($request);
	if ($data === null || !is_int($data['postId'] ?? null) || !veeqa_is_heading_changes($data['changes'] ?? null)) return veeqa_invalid_request();
	return veeqa_write_headings($data['postId'], $data['changes']);
}

/** @return array|WP_Error */
function veeqa_rest_product_attributes($request) {
	$data = veeqa_rest_json($request);
	if ($data === null || !is_int($data['postId'] ?? null) || !veeqa_is_attribute_list($data['attributes'] ?? null)) return veeqa_invalid_request();
	return veeqa_write_product_attributes($data['postId'], $data['attributes']);
}

/** @return array|WP_Error */
function veeqa_rest_page_text($request) {
	$data = veeqa_rest_json($request);
	if ($data === null || !is_int($data['postId'] ?? null) || !is_string($data['before'] ?? null) || !is_string($data['text'] ?? null)) return veeqa_invalid_request();
	return veeqa_write_page_text($data['postId'], $data['before'], $data['text']);
}

/** @return array|WP_Error */
function veeqa_rest_restore($request) {
	$data   = veeqa_rest_json($request);
	$kind   = $data['kind'] ?? null;
	$target = $data['target'] ?? null;
	$value  = $data['value'] ?? null;
	$hash   = $data['expectedHash'] ?? null;
	$valid  = $data !== null && is_string($value) && ($hash === null || (is_string($hash) && preg_match('/^[0-9a-f]{64}$/', $hash) === 1))
		&& (($kind === 'alt-text' && veeqa_is_alt_target($target)) || ($kind === 'meta-description' && veeqa_is_meta_target($target))
			|| ($kind === 'post-content' && is_array($target) && is_int($target['postId'] ?? null))
			|| ($kind === 'product-attributes' && is_array($target) && is_int($target['postId'] ?? null) && veeqa_is_attributes_snapshot($value))
			|| ($kind === 'robots' && veeqa_robots_groups_valid($value)));
	if (!$valid) return veeqa_invalid_request();
	return veeqa_restore($kind, is_array($target) ? $target : [], $value, $kind === 'post-content' ? $hash : null);
}
