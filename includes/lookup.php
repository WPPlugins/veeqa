<?php
defined('ABSPATH') || exit;

/*
 * The lookup behind POST /lookup: veeqa sends image and page URLs and gets back the attachment/post ids with the
 * stored values (an image's alt text, the active SEO field's meta description), so it can decide what to write.
 * Also the robots.txt state, and per page the headings of its post content, a product's visible attributes and text, and the
 * first paragraph (intro). Resolving only: no calculation logic. An unknown URL maps to null.
 */

/** At most this many images and this many pages per lookup. */
const VEEQA_LOOKUP_LIMIT = 500;

/**
 * The original image URL of a size variant (same rule and vectors as packages/cms-connection): query and fragment
 * dropped, `-<w>x<h>` and `-scaled` removed before the extension.
 */
function veeqa_strip_size_variant(string $url): string {
	$url = preg_replace('/[?#].*$/', '', $url) ?? $url;
	return preg_replace('/(?:-scaled)?(?:-\d+x\d+)?(\.[A-Za-z0-9]+)$/', '$1', $url) ?? $url;
}

/** @return array{attachmentId: int, alt: string}|null */
function veeqa_lookup_image(string $url): ?array {
	// The URL as given first: an original whose own filename ends in a size pattern must not match another image.
	// A real size variant is no attachment URL of its own, so it falls through to the stripped original.
	$id = attachment_url_to_postid($url);
	if ($id <= 0) $id = attachment_url_to_postid(veeqa_strip_size_variant($url));
	if ($id <= 0 || get_post_type($id) !== 'attachment') return null;
	$alt = get_post_meta($id, VEEQA_ALT_META, true);
	return ['attachmentId' => $id, 'alt' => is_string($alt) ? $alt : ''];
}

/** True when $url is the site's front page address (any query or fragment ignored). */
function veeqa_is_front_page_url(string $url): bool {
	$normalize = fn(string $u) => rtrim(preg_replace('/[?#].*$/', '', $u) ?? $u, '/');
	return $normalize($url) === $normalize(home_url('/'));
}

/** @return array{postId: int, metaDescription: ?string, field: string, headings: array, attributes: array, productText: ?string, intro: ?array}|null */
function veeqa_lookup_page(string $url): ?array {
	$field = veeqa_seo_plugin() ?? 'veeqa';
	$id = url_to_postid($url);
	if ($id <= 0 && veeqa_is_front_page_url($url) && get_option('show_on_front') === 'page') {
		$id = (int) get_option('page_on_front');
	}
	$id = veeqa_resolve_post(['postId' => $id]);
	if ($id === 0) return null;
	// All in One SEO keeps descriptions where the plugin cannot read them: no description, the rest of the page is still listed.
	$description = isset(VEEQA_META_DESC_FIELD[$field]) ? get_post_meta($id, VEEQA_META_DESC_FIELD[$field], true) : null;
	$content = veeqa_post_content($id);
	return ['postId' => $id, 'metaDescription' => isset(VEEQA_META_DESC_FIELD[$field]) ? (is_string($description) ? $description : '') : null, 'field' => $field, 'headings' => $content === null ? [] : veeqa_content_headings($content),
		'attributes' => veeqa_product_attributes($id), 'productText' => veeqa_product_text($id), 'intro' => $content === null ? null : veeqa_content_intro($content)];
}

/** @return array{seoPlugin: ?string, robots: array{physical: bool, veeqaGroups: string, virtual: ?string}, images: array, pages: array} */
function veeqa_lookup(array $images, array $pages): array {
	$physical = veeqa_robots_physical();
	$result   = [
		'seoPlugin' => veeqa_seo_plugin(),
		'robots'    => ['physical' => $physical, 'veeqaGroups' => veeqa_robots_groups(), 'virtual' => $physical ? null : veeqa_robots_virtual()],
		'images'    => [],
		'pages'     => [],
	];
	foreach ($images as $url) $result['images'][$url] = veeqa_lookup_image($url);
	foreach ($pages as $url) $result['pages'][$url] = veeqa_lookup_page($url);
	return $result;
}

/** True when $list is a list of at most VEEQA_LOOKUP_LIMIT strings. */
function veeqa_is_lookup_list($list): bool {
	if (!is_array($list) || !array_is_list($list) || count($list) > VEEQA_LOOKUP_LIMIT) return false;
	foreach ($list as $url) if (!is_string($url)) return false;
	return true;
}
