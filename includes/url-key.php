<?php
defined('ABSPATH') || exit;

/**
 * The page-lookup key shared with veeqa's server (deliveryKey() in packages/page-jsonld/src/delivery.ts): lowercase
 * host without a leading "www.", default port (80 for http, 443 for https) dropped, path without trailing slashes,
 * "/index.php|html|htm" as the whole path counts as the root, no scheme, query or fragment. Path characters a
 * WHATWG URL would percent-encode (spaces, non-ASCII bytes, …) are encoded the same way; existing escapes stay, with
 * their hex uppercased (%c3%a9 → %C3%A9).
 *
 * Contract: absolute http(s) URLs only. Anything else is returned trimmed without trailing slashes.
 */
function veeqa_delivery_key(string $url): string {
	$url   = trim($url);
	$parts = preg_match('#^https?://#i', $url) ? wp_parse_url($url) : false;
	if (!is_array($parts) || !isset($parts['host']) || $parts['host'] === '') {
		return rtrim($url, '/');
	}

	$scheme = strtolower($parts['scheme']);
	$host   = preg_replace('/^www\./', '', strtolower($parts['host']));
	if (isset($parts['port']) && !(($scheme === 'http' && $parts['port'] === 80) || ($scheme === 'https' && $parts['port'] === 443))) {
		$host .= ':' . $parts['port'];
	}

	$path = rtrim($parts['path'] ?? '', '/');
	if (preg_match('#^/index\.(php|html?)$#i', $path)) {
		$path = '';
	}
	$path = preg_replace_callback(
		'/[\x00-\x20"<>`{}\x7F-\xFF]/',
		fn(array $m) => '%' . strtoupper(bin2hex($m[0])),
		$path
	);
	$path = preg_replace_callback('/%[0-9a-f]{2}/i', fn(array $m) => strtoupper($m[0]), $path);

	return $host . $path;
}
