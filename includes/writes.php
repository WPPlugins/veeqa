<?php
defined('ABSPATH') || exit;

/*
 * Write handlers behind the signed REST routes: veeqa sets an image alt text or a page's meta description and gets
 * the previous value back, so it can restore it later. A new text is stored with HTML tags stripped (percent signs
 * such as Yoast's %%title%% variables stay); a restored value is stored exactly as given.
 * Targets: alt text by { attachmentId } or { imageUrl }; meta description by { postId } or { url }.
 */

const VEEQA_ALT_META        = '_wp_attachment_image_alt';
const VEEQA_META_DESC_META  = '_veeqa_meta_description';
const VEEQA_META_DESC_FIELD = [
	'yoast'    => '_yoast_wpseo_metadesc',
	'rankmath' => 'rank_math_description',
	'seopress' => '_seopress_titles_desc',
	'tsf'      => '_genesis_description',
	'veeqa'    => VEEQA_META_DESC_META,
];
// All in One SEO keeps descriptions in its own table: there is no field here, so meta writes answer 409.
const VEEQA_ALT_MARKER = '_veeqa_alt';

/** True when $target names an alt-text target (attachmentId as int or imageUrl as string). */
function veeqa_is_alt_target($target): bool {
	return is_array($target) && (is_int($target['attachmentId'] ?? null) || is_string($target['imageUrl'] ?? null));
}

/** True when $target names a meta-description target (postId as int or url as string). */
function veeqa_is_meta_target($target): bool {
	return is_array($target) && (is_int($target['postId'] ?? null) || is_string($target['url'] ?? null));
}

function veeqa_not_found(): WP_Error {
	return new WP_Error('not_found', __('The image or page veeqa named does not exist on this site.', 'veeqa'), ['status' => 404]);
}

/** The attachment id of an alt-text target, or 0. */
function veeqa_resolve_attachment(array $target): int {
	$id = is_int($target['attachmentId'] ?? null) ? $target['attachmentId'] : attachment_url_to_postid((string) ($target['imageUrl'] ?? ''));
	return $id > 0 && get_post_type($id) === 'attachment' ? $id : 0;
}

/** The post id of a meta-description target (a viewable post type, no attachment or revision), or 0. */
function veeqa_resolve_post(array $target): int {
	$id = is_int($target['postId'] ?? null) ? $target['postId'] : url_to_postid((string) ($target['url'] ?? ''));
	if ($id <= 0) return 0;
	$type = get_post_type($id);
	if (!is_string($type) || $type === 'attachment' || $type === 'revision' || !is_post_type_viewable($type)) return 0;
	return $id;
}

/**
 * A new text as stored: tags stripped and trimmed. Not sanitize_text_field(), which would also remove %xx
 * sequences and so break Yoast's %%category%% variables or "50% off".
 */
function veeqa_clean_text(string $text): string {
	$text = wp_strip_all_tags($text);
	// Line breaks and runs of whitespace become one space (u: also non-breaking spaces; invalid UTF-8 falls back).
	return trim(preg_replace('/\s+/u', ' ', $text) ?? preg_replace('/\s+/', ' ', $text));
}

/** Replaces one meta value with $value as given and returns the one it replaced. */
function veeqa_replace_meta(int $id, string $key, string $value): string {
	$previous = get_post_meta($id, $key, true);
	// update_post_meta() unslashes its value: slash it so backslashes survive.
	update_post_meta($id, $key, wp_slash($value));
	return is_string($previous) ? $previous : '';
}

/**
 * Stores an alt text. $by_veeqa true (a write) marks the attachment so the render-time filter shows this alt in
 * content; false (a restore) clears the mark.
 *
 * @return array{previous: string}|WP_Error
 */
function veeqa_set_alt_text(array $target, string $value, bool $by_veeqa) {
	$id = veeqa_resolve_attachment($target);
	if ($id === 0) return veeqa_not_found();
	$previous = veeqa_replace_meta($id, VEEQA_ALT_META, $value);
	if ($by_veeqa) update_post_meta($id, VEEQA_ALT_MARKER, '1');
	else delete_post_meta($id, VEEQA_ALT_MARKER);
	return ['previous' => $previous];
}

function veeqa_seo_plugin_unsupported(): WP_Error {
	return new WP_Error('seo_plugin_unsupported', __('The active SEO plugin keeps its descriptions where veeqa cannot write them.', 'veeqa'), ['status' => 409]);
}

/**
 * Sets the active SEO plugin's field (Yoast, Rank Math, SEOPress, The SEO Framework), else the plugin's own field,
 * which veeqa_print_meta_description() prints. All in One SEO is not writable: 409 seo_plugin_unsupported.
 *
 * @return array{previous: string, field: string}|WP_Error
 */
function veeqa_set_meta_description(array $target, string $value) {
	$field = veeqa_seo_plugin() ?? 'veeqa';
	if (!isset(VEEQA_META_DESC_FIELD[$field])) return veeqa_seo_plugin_unsupported();
	$id = veeqa_resolve_post($target);
	if ($id === 0) return veeqa_not_found();
	return ['previous' => veeqa_replace_meta($id, VEEQA_META_DESC_FIELD[$field], $value), 'field' => $field];
}

/** @return array{previous: string}|WP_Error */
function veeqa_write_alt_text(array $target, string $text) {
	return veeqa_set_alt_text($target, veeqa_clean_text($text), true);
}

/** @return array{previous: string, field: string}|WP_Error */
function veeqa_write_meta_description(array $target, string $text) {
	return veeqa_set_meta_description($target, veeqa_clean_text($text));
}

/**
 * Puts an earlier value back (it was read from this site); post content only while it still is veeqa's. Alt texts and
 * meta descriptions lose tags like a new text but keep their whitespace; not sanitize_text_field(), which would remove
 * %xx sequences (Yoast's %%category%%, "50% off"). @return array{previous: string}|WP_Error
 */
function veeqa_restore(string $kind, array $target, string $value, ?string $expected_hash = null) {
	if ($kind === 'robots') return veeqa_restore_robots($value);
	if ($kind === 'post-content') return veeqa_restore_post_content($target, $value, $expected_hash);
	if ($kind === 'product-attributes') return veeqa_restore_product_attributes($target, $value);
	$value  = wp_strip_all_tags($value);
	$result = $kind === 'alt-text' ? veeqa_set_alt_text($target, $value, false) : veeqa_set_meta_description($target, $value);
	return is_wp_error($result) ? $result : ['previous' => $result['previous']];
}

/** Handler of `wp_head`: the plugin's own meta description, only when no SEO plugin prints one. */
function veeqa_print_meta_description(): void {
	if (veeqa_seo_plugin() !== null || !is_singular()) return;
	$description = get_post_meta(get_queried_object_id(), VEEQA_META_DESC_META, true);
	if (!is_string($description) || $description === '') return;
	echo '<meta name="description" content="' . esc_attr($description) . '">' . "\n";
}

/**
 * Handler of `wp_content_img_tag`: an <img> of an attachment whose alt veeqa wrote shows the stored attachment alt,
 * not the alt copied into the post content when the image was inserted. Other images stay unchanged.
 */
function veeqa_filter_img_tag($html, $context = '', $attachment_id = 0) {
	if (!is_string($html) || stripos($html, '<img') === false) return $html;
	// Core's HTML API finds the tags and attributes and escapes the new value, no regular expressions on the markup.
	$tags    = new WP_HTML_Tag_Processor($html);
	$changed = false;
	while ($tags->next_tag('img')) {
		$id = veeqa_img_attachment_id($tags);
		if ($id <= 0 || get_post_meta($id, VEEQA_ALT_MARKER, true) !== '1') continue;
		$alt     = get_post_meta($id, VEEQA_ALT_META, true);
		$changed = $tags->set_attribute('alt', is_string($alt) ? $alt : '') || $changed;
	}
	return $changed ? $tags->get_updated_html() : $html;
}

/** Handler of `render_block`: the same for the images of image and gallery blocks. */
function veeqa_filter_image_block($content, $block = []) {
	$name = is_array($block) ? ($block['blockName'] ?? '') : '';
	return ($name === 'core/image' || $name === 'core/gallery') ? veeqa_filter_img_tag($content) : $content;
}

/** The attachment id of the current <img> from its `wp-image-<id>` class (as core inserts it), 0 without one. */
function veeqa_img_attachment_id(WP_HTML_Tag_Processor $tags): int {
	foreach ($tags->class_list() as $class) {
		if (preg_match('/^wp-image-(\d+)$/', $class, $found)) return (int) $found[1];
	}
	return 0;
}
