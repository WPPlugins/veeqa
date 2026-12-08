<?php
defined('ABSPATH') || exit;

/*
 * Signature of veeqa's calls into the plugin, the same algorithm as verifySignature in packages/cms-connection
 * (shared vectors: packages/cms-connection/src/signatureVectors.json): hex HMAC-SHA256 with the signing secret over
 * `METHOD\nPATH\nTIMESTAMP\nSHA256HEX(BODY)`, sent as X-Veeqa-Signature with the unix seconds in X-Veeqa-Timestamp.
 */

const VEEQA_MAX_SIGNATURE_AGE = 300;

/** True when $signature is valid for the request and $timestamp is at most 300 s from $now (both unix seconds). */
function veeqa_verify_signature(string $method, string $path, string $body, string $timestamp, string $signature, string $secret, int $now): bool {
	if ($secret === '') return false;
	if (!preg_match('/^[0-9]{1,15}$/D', $timestamp) || abs($now - (int) $timestamp) > VEEQA_MAX_SIGNATURE_AGE) return false;
	if (!preg_match('/^[0-9a-f]{64}$/iD', $signature)) return false;

	$payload  = strtoupper($method) . "\n" . $path . "\n" . $timestamp . "\n" . hash('sha256', $body);
	$expected = hash_hmac('sha256', $payload, $secret);
	return hash_equals($expected, strtolower($signature));
}
