<?php
defined('ABSPATH') || exit;

/*
 * Heading levels in post content: veeqa sends the exact changes it computed ({ index, from, to, text }); the plugin
 * applies them and decides nothing. Headings are the <h1>-<h6> elements of the post content in document order (a
 * core/heading block is one of them; its block comment carries the level too and is kept in step). Theme templates
 * are never touched. A change applies only while the heading at its index still has the given level and text; if any
 * does not, nothing is written (409 content_changed). Content is written with wp_update_post() (revisions are kept),
 * and the hash of what was written is stored so a restore can tell whether the content still is veeqa's.
 */

const VEEQA_CONTENT_HASH_META   = '_veeqa_content_hash';
/** sha256 of every post_content a veeqa write replaced (newest last): only those may come back through a restore. */
const VEEQA_PREVIOUS_HASH_META  = '_veeqa_previous_hashes';
const VEEQA_PREVIOUS_HASH_LIMIT = 50;
const VEEQA_HEADING_PATTERN   = '/<h([1-6])\b[^>]*>(.*?)<\/h\1\s*>/is';

/** The visible text of an HTML fragment: tags stripped, entities decoded, whitespace runs collapsed. */
function veeqa_heading_text(string $html): string {
	$text = html_entity_decode(wp_strip_all_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
	return trim(preg_replace('/\s+/u', ' ', $text) ?? preg_replace('/\s+/', ' ', $text));
}

/** @return array<int, array{offset: int, length: int, level: int, text: string}> every heading element, in order */
function veeqa_scan_headings(string $content): array {
	preg_match_all(VEEQA_HEADING_PATTERN, $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
	$found = [];
	foreach ($matches as $m) {
		$found[] = ['offset' => $m[0][1], 'length' => strlen($m[0][0]), 'level' => (int) $m[1][0], 'text' => veeqa_heading_text($m[2][0])];
	}
	return $found;
}

/** @return array<int, array{index: int, level: int, text: string}> */
function veeqa_content_headings(string $content): array {
	$list = [];
	foreach (veeqa_scan_headings($content) as $index => $h) $list[] = ['index' => $index, 'level' => $h['level'], 'text' => $h['text']];
	return $list;
}

/**
 * The attribute JSON of a core/heading block comment with the level set, escaped the way WordPress serializes block
 * attributes (so it can never contain `--` or `>`); '' when there is nothing to write (no attributes left).
 */
function veeqa_heading_comment_attrs(array $attrs, int $to): string {
	if (array_key_exists('level', $attrs) || $to !== 2) $attrs['level'] = $to;
	if ($attrs === []) return '';
	$json = wp_json_encode($attrs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	if (!is_string($json)) return '';
	return str_replace(['--', '<', '>', '&', '\\"'], ['\u002d\u002d', '\u003c', '\u003e', '\u0026', '\u0022'], $json);
}

/**
 * The content with one heading element at the new level: its tags, and the level of a directly preceding core/heading
 * block comment (attribute JSON parsed, also with nested attributes). Null when that comment cannot be read safely.
 */
function veeqa_set_heading_level(string $content, array $heading, int $to): ?string {
	$element = substr($content, $heading['offset'], $heading['length']);
	$element = preg_replace('/^<h[1-6]\b/i', "<h$to", $element);
	$element = preg_replace('/<\/h[1-6](\s*>)$/i', "</h$to$1", $element);
	$before  = substr($content, 0, $heading['offset']);
	if (preg_match('/<!--\s+wp:heading(?:\s+(\{(?:(?!-->).)*\}))?\s+-->(\s*)$/s', $before, $m, PREG_OFFSET_CAPTURE)) {
		$attrs = [];
		if (($m[1][0] ?? '') !== '') {
			$attrs = json_decode($m[1][0], true);
			if (!is_array($attrs)) return null;
		}
		$json   = veeqa_heading_comment_attrs($attrs, $to);
		$before = substr($before, 0, $m[0][1]) . '<!-- wp:heading' . ($json !== '' ? ' ' . $json : '') . ' -->' . $m[2][0];
	}
	return $before . $element . substr($content, $heading['offset'] + $heading['length']);
}

/** True when $changes is a non-empty list of { index, from, to, text } with distinct indexes. */
function veeqa_is_heading_changes($changes): bool {
	if (!is_array($changes) || !array_is_list($changes) || $changes === []) return false;
	$seen = [];
	foreach ($changes as $c) {
		if (!is_array($c) || !is_int($c['index'] ?? null) || $c['index'] < 0 || isset($seen[$c['index']]) || !is_string($c['text'] ?? null)) return false;
		foreach (['from', 'to'] as $key) if (!is_int($c[$key] ?? null) || $c[$key] < 1 || $c[$key] > 6) return false;
		$seen[$c['index']] = true;
	}
	return true;
}

function veeqa_content_changed(): WP_Error {
	return new WP_Error('content_changed', __('The page content is no longer the one veeqa saw.', 'veeqa'), ['status' => 409]);
}

/** The stored post_content of a post, or null. */
function veeqa_post_content(int $id): ?string {
	$post = get_post($id);
	return is_object($post) && is_string($post->post_content ?? null) ? $post->post_content : null;
}

/** sha256 of the post_content stored now ('' for an unknown post). */
function veeqa_content_hash(int $id): string {
	$content = veeqa_post_content($id);
	return $content === null ? '' : hash('sha256', $content);
}

/** @return string[] the hashes of the contents veeqa writes replaced on this post */
function veeqa_previous_hashes(int $id): array {
	$stored = get_post_meta($id, VEEQA_PREVIOUS_HASH_META, true);
	return is_array($stored) ? array_values(array_filter($stored, 'is_string')) : [];
}

/** Notes that a veeqa write replaced $previous, so a restore may put exactly that content back. */
function veeqa_note_previous_content(int $id, string $previous): void {
	$hashes   = array_values(array_diff(veeqa_previous_hashes($id), [hash('sha256', $previous)]));
	$hashes[] = hash('sha256', $previous);
	update_post_meta($id, VEEQA_PREVIOUS_HASH_META, array_slice($hashes, -VEEQA_PREVIOUS_HASH_LIMIT));
}

/**
 * True when $value is content this site had before: one a veeqa write replaced (noted at write time), or, for writes
 * made before that note existed, the content of one of the post's revisions. A restore never stores anything else, so
 * veeqa can only put back what the site itself had, never new markup.
 */
function veeqa_is_known_previous_content(int $id, string $value): bool {
	$hash = hash('sha256', $value);
	foreach (veeqa_previous_hashes($id) as $known) {
		if (hash_equals($known, $hash)) return true;
	}
	if (!function_exists('wp_get_post_revisions')) return false;
	foreach (wp_get_post_revisions($id, ['posts_per_page' => 100]) as $revision) {
		if (is_object($revision) && is_string($revision->post_content ?? null) && hash_equals(hash('sha256', $revision->post_content), $hash)) return true;
	}
	return false;
}

/**
 * Saves $content as post_content (kses filters off for this save, revisions kept) and notes its hash. kses is off
 * because the REST call runs without a user, so kses would strip markup the site's own authors were allowed to use;
 * what is saved is either the site's own content with heading tags or a paragraph's escaped text changed, or (restore)
 * content the site had before (veeqa_is_known_previous_content()).
 *
 * @return true|WP_Error
 */
function veeqa_save_post_content(int $id, string $content) {
	$kses = function_exists('kses_remove_filters') && has_filter('content_save_pre', 'wp_filter_post_kses') !== false;
	if ($kses) kses_remove_filters();
	try {
		$result = wp_update_post(['ID' => $id, 'post_content' => wp_slash($content)], true);
	} finally {
		if ($kses) kses_init_filters();
	}
	if (is_wp_error($result)) return $result;
	$stored = veeqa_post_content($id);
	if ($stored === null) return veeqa_not_found();
	update_post_meta($id, VEEQA_CONTENT_HASH_META, hash('sha256', $stored));
	return true;
}

/**
 * Applies the heading changes. previous = the post_content before the write, hash = sha256 of the content now stored
 * (the restore's `expectedHash`).
 *
 * @return array{previous: string, hash: string}|WP_Error
 */
function veeqa_write_headings(int $post_id, array $changes) {
	$id = veeqa_resolve_post(['postId' => $post_id]);
	if ($id === 0) return veeqa_not_found();
	$previous = veeqa_post_content($id);
	if ($previous === null) return veeqa_not_found();
	$headings = veeqa_scan_headings($previous);
	foreach ($changes as $c) {
		$h = $headings[$c['index']] ?? null;
		if ($h === null || $h['level'] !== $c['from'] || $h['text'] !== veeqa_heading_text($c['text'])) return veeqa_content_changed();
	}
	// From the last heading to the first, so the offsets of the earlier ones stay valid.
	usort($changes, fn($a, $b) => $b['index'] <=> $a['index']);
	$content = $previous;
	foreach ($changes as $c) {
		$content = veeqa_set_heading_level($content, $headings[$c['index']], $c['to']);
		if ($content === null) return veeqa_content_changed();
	}
	if ($content === $previous) return ['previous' => $previous, 'hash' => hash('sha256', $previous)];
	veeqa_note_previous_content($id, $previous);
	$saved = veeqa_save_post_content($id, $content);
	return is_wp_error($saved) ? $saved : ['previous' => $previous, 'hash' => veeqa_content_hash($id)];
}

/**
 * Puts the earlier post_content back, only while the current content is the one veeqa wrote: with `$expected_hash` (the
 * hash the write answered) the current content must hash to it, so a later veeqa write to the same post is never
 * reverted; without it, to the hash of veeqa's latest write.
 *
 * @return array{previous: string}|WP_Error
 */
function veeqa_restore_post_content(array $target, string $value, ?string $expected_hash = null) {
	$id = veeqa_resolve_post($target);
	if ($id === 0) return veeqa_not_found();
	$current = veeqa_post_content($id);
	if ($current === null) return veeqa_not_found();
	$hash = $expected_hash ?? get_post_meta($id, VEEQA_CONTENT_HASH_META, true);
	if (!is_string($hash) || $hash === '' || !hash_equals($hash, hash('sha256', $current))) return veeqa_content_changed();
	if (!veeqa_is_known_previous_content($id, $value)) return veeqa_content_changed();
	$saved = veeqa_save_post_content($id, $value);
	if (is_wp_error($saved)) return $saved;
	delete_post_meta($id, VEEQA_CONTENT_HASH_META);
	return ['previous' => $current];
}
