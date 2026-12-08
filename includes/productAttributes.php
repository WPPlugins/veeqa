<?php
defined('ABSPATH') || exit;

/*
 * WooCommerce product attributes ("meta fields"): the lookup lists a product's visible attributes and its page text
 * (description and short description) so veeqa can decide which attributes the product lacks; POST /product-attributes
 * adds the custom (non-taxonomy) visible attributes veeqa computed through the WooCommerce product object. An attribute
 * whose name already exists (case-insensitive, also an attribute's label or its sanitize_title() key) is never changed:
 * veeqa sending one is a 409 content_changed. previous = JSON of all attributes as stored, which the
 * `product-attributes` restore puts back exactly. Without WooCommerce: 409 woocommerce_missing; a failed save
 * (WC_Data_Exception): 500 save_failed.
 */

function veeqa_woocommerce_active(): bool {
	return function_exists('WC') && is_object(WC()) && function_exists('wc_get_product') && class_exists('WC_Product_Attribute');
}

function veeqa_woocommerce_missing(): WP_Error {
	return new WP_Error('woocommerce_missing', __('WooCommerce is not active on this site.', 'veeqa'), ['status' => 409]);
}

/** The WooCommerce product of a post id, or null. */
function veeqa_get_product(int $id) {
	if (!veeqa_woocommerce_active()) return null;
	$product = wc_get_product($id);
	return is_object($product) ? $product : null;
}

/** @return array<int, array{name: string, value: string}> the visible attributes of a product (taxonomy attributes by label and term names) */
function veeqa_product_attributes(int $id): array {
	$product = veeqa_get_product($id);
	if ($product === null) return [];
	$list = [];
	foreach ($product->get_attributes() as $attribute) {
		if (!$attribute->get_visible()) continue;
		if ($attribute->is_taxonomy()) {
			$name   = (string) wc_attribute_label($attribute->get_name());
			$values = array_map(fn($term) => (string) $term->name, $attribute->get_terms() ?: []);
		} else {
			$name   = (string) $attribute->get_name();
			$values = array_map('strval', $attribute->get_options());
		}
		$value = implode(', ', array_filter($values, fn($v) => $v !== ''));
		if ($name !== '' && $value !== '') $list[] = ['name' => $name, 'value' => $value];
	}
	return $list;
}

/** The product's description and short description as plain text (tags stripped, whitespace collapsed), or null when it is no product. */
function veeqa_product_text(int $id): ?string {
	$product = veeqa_get_product($id);
	if ($product === null) return null;
	$html = $product->get_description() . ' ' . $product->get_short_description();
	return veeqa_heading_text(preg_replace('#</?(?:p|br|li|ul|ol|div|h[1-6]|tr|td|th)\b[^>]*>#i', ' ', $html) ?? $html);
}

/** All attributes of a product as stored, as a JSON text (the restore value). */
function veeqa_attributes_snapshot($product): string {
	$list = [];
	foreach ($product->get_attributes() as $attribute) {
		$list[] = [
			'id' => (int) $attribute->get_id(), 'name' => (string) $attribute->get_name(), 'options' => array_values($attribute->get_options()),
			'position' => (int) $attribute->get_position(), 'visible' => (bool) $attribute->get_visible(), 'variation' => (bool) $attribute->get_variation(),
		];
	}
	return wp_json_encode($list, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';
}

/** True when $json is a snapshot written by veeqa_attributes_snapshot(). */
function veeqa_is_attributes_snapshot(string $json): bool {
	$list = json_decode($json, true);
	if (!is_array($list) || !array_is_list($list)) return false;
	foreach ($list as $a) {
		if (!is_array($a) || !is_int($a['id'] ?? null) || !is_string($a['name'] ?? null) || $a['name'] === '' || !is_int($a['position'] ?? null)
			|| !is_bool($a['visible'] ?? null) || !is_bool($a['variation'] ?? null) || !is_array($a['options'] ?? null) || !array_is_list($a['options'])) return false;
		foreach ($a['options'] as $option) if (!is_int($option) && !is_string($option)) return false;
	}
	return true;
}

/** True when $list is a non-empty list of { name, value } strings. */
function veeqa_is_attribute_list($list): bool {
	if (!is_array($list) || !array_is_list($list) || $list === []) return false;
	foreach ($list as $a) {
		if (!is_array($a) || !is_string($a['name'] ?? null) || !is_string($a['value'] ?? null)) return false;
	}
	return true;
}

/** Sets the attributes of a product from a snapshot; names and text options cleaned with wc_clean() like WooCommerce's own save. */
function veeqa_apply_attributes_snapshot($product, string $json): void {
	$attributes = [];
	foreach (json_decode($json, true) as $a) {
		$attribute = new WC_Product_Attribute();
		$attribute->set_id($a['id']);
		$attribute->set_name(wc_clean($a['name']));
		$attribute->set_options(array_map(fn($option) => is_string($option) ? wc_clean($option) : $option, $a['options']));
		$attribute->set_position($a['position']);
		$attribute->set_visible($a['visible']);
		$attribute->set_variation($a['variation']);
		$attributes[] = $attribute;
	}
	$product->set_attributes($attributes);
}

/** The keys an attribute name collides on: lower-cased, and sanitize_title() (the key WooCommerce stores it under). */
function veeqa_attribute_keys(string $name): array {
	return ['name:' . mb_strtolower($name), 'key:' . sanitize_title($name)];
}

/** A failed WooCommerce save (WC_Data_Exception or any other exception) as a 500 save_failed. */
function veeqa_save_failed(): WP_Error {
	return new WP_Error('save_failed', __('WooCommerce could not save the product.', 'veeqa'), ['status' => 500]);
}

/**
 * Runs $set (which sets the attributes on the product) and saves the product; an exception of either
 * (WC_Data_Exception) is a WP_Error.
 *
 * @return true|WP_Error
 */
function veeqa_save_attributes($product, callable $set) {
	try {
		$set();
		$product->save();
	} catch (Throwable $e) {
		return veeqa_save_failed();
	}
	return true;
}

/**
 * Adds the custom visible attributes. All or nothing: a name twice in the request or empty after cleaning is a 400
 * invalid_request; a name the product already has (case-insensitive, an attribute's label, or the same WooCommerce key
 * sanitize_title(), e.g. "Maße" and "Masse") is a 409 content_changed, since the product changed after veeqa looked;
 * nothing is saved then.
 *
 * @return array{previous: string}|WP_Error
 */
function veeqa_write_product_attributes(int $post_id, array $new) {
	if (!veeqa_woocommerce_active()) return veeqa_woocommerce_missing();
	$id      = veeqa_resolve_post(['postId' => $post_id]);
	$product = $id === 0 ? null : veeqa_get_product($id);
	if ($product === null) return veeqa_not_found();
	$previous = veeqa_attributes_snapshot($product);
	$taken    = [];
	$position = 0;
	foreach ($product->get_attributes() as $attribute) {
		foreach (veeqa_attribute_keys((string) $attribute->get_name()) as $key) $taken[$key] = true;
		if ($attribute->is_taxonomy()) {
			foreach (veeqa_attribute_keys((string) wc_attribute_label($attribute->get_name())) as $key) $taken[$key] = true;
		}
		$position = max($position, (int) $attribute->get_position() + 1);
	}
	$requested  = [];
	$attributes = array_values($product->get_attributes());
	$collision  = false;
	foreach ($new as $a) {
		$name  = veeqa_clean_text($a['name']);
		$value = veeqa_clean_text($a['value']);
		if ($name === '' || $value === '') return veeqa_invalid_request();
		$keys = veeqa_attribute_keys($name);
		foreach ($keys as $key) {
			if (isset($requested[$key])) return veeqa_invalid_request();
			if (isset($taken[$key])) $collision = true;
		}
		foreach ($keys as $key) $requested[$key] = true;
		$attribute = new WC_Product_Attribute();
		$attribute->set_id(0);
		$attribute->set_name($name);
		$attribute->set_options([$value]);
		$attribute->set_position($position++);
		$attribute->set_visible(true);
		$attribute->set_variation(false);
		$attributes[] = $attribute;
	}
	if ($collision) return veeqa_content_changed();
	$saved = veeqa_save_attributes($product, fn() => $product->set_attributes($attributes));
	return is_wp_error($saved) ? $saved : ['previous' => $previous];
}

/**
 * Puts the attributes of the snapshot back exactly.
 *
 * @return array{previous: string}|WP_Error
 */
function veeqa_restore_product_attributes(array $target, string $value) {
	if (!veeqa_woocommerce_active()) return veeqa_woocommerce_missing();
	$id      = veeqa_resolve_post($target);
	$product = $id === 0 ? null : veeqa_get_product($id);
	if ($product === null) return veeqa_not_found();
	$current = veeqa_attributes_snapshot($product);
	$saved   = veeqa_save_attributes($product, fn() => veeqa_apply_attributes_snapshot($product, $value));
	return is_wp_error($saved) ? $saved : ['previous' => $current];
}
