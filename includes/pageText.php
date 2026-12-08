<?php
defined('ABSPATH') || exit;

/*
 * The first paragraph of a page's post content ("intro"): veeqa sends the text it saw (`before`) and the new text;
 * the plugin replaces the paragraph only while its current text still equals `before` and decides nothing else.
 * Paragraphs are the core/paragraph blocks of block content (the block comment and the <p> tag with its attributes
 * stay, only the text inside changes), or the <p> elements of classic content. The new text is cleaned (tags stripped)
 * and HTML-escaped. The write goes through the shared content save of headings.php: revisions kept, the hash of what
 * was written stored, so the `post-content` restore can tell whether the content still is veeqa's.
 */

const VEEQA_PARAGRAPH_BLOCK_PATTERN   = '/<!--\s+wp:paragraph(?:\s+\{(?:(?!-->).)*\})?\s+-->\s*<p\b[^>]*>(.*?)<\/p\s*>\s*<!--\s+\/wp:paragraph\s+-->/is';
const VEEQA_PARAGRAPH_CLASSIC_PATTERN = '/<p\b[^>]*>(.*?)<\/p\s*>/is';

/** @return array<int, array{offset: int, length: int, text: string}> every paragraph's inner HTML position, in document order */
function veeqa_scan_paragraphs(string $content): array {
	$pattern = preg_match('/<!--\s+wp:paragraph\b/', $content) === 1 ? VEEQA_PARAGRAPH_BLOCK_PATTERN : VEEQA_PARAGRAPH_CLASSIC_PATTERN;
	preg_match_all($pattern, $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
	$found = [];
	foreach ($matches as $m) {
		$found[] = ['offset' => $m[1][1], 'length' => strlen($m[1][0]), 'text' => veeqa_heading_text($m[1][0]), 'hasMarkup' => preg_match('/<[a-z\/!]/i', $m[1][0]) === 1];
	}
	return $found;
}

/**
 * The first paragraph with text: { index (its position among the paragraphs), text, hasMarkup }, or null. hasMarkup: the
 * paragraph holds HTML (links, bold ...), which a rewrite would lose, so veeqa does not suggest one.
 */
function veeqa_content_intro(string $content): ?array {
	foreach (veeqa_scan_paragraphs($content) as $index => $paragraph) {
		if ($paragraph['text'] !== '') return ['index' => $index, 'text' => $paragraph['text'], 'hasMarkup' => $paragraph['hasMarkup']];
	}
	return null;
}

/**
 * Replaces the first paragraph whose text equals $before with $text. previous = the post_content before the write.
 * 409 content_changed when no paragraph matches (the customer edited the page), nothing is written then. Quotes are
 * escaped too, so a match that sits inside an attribute value cannot break out of it (the save runs with kses off).
 *
 * @return array{previous: string}|WP_Error
 */
function veeqa_write_page_text(int $post_id, string $before, string $text) {
	$id = veeqa_resolve_post(['postId' => $post_id]);
	if ($id === 0) return veeqa_not_found();
	$previous = veeqa_post_content($id);
	if ($previous === null) return veeqa_not_found();
	$text   = veeqa_clean_text($text);
	$wanted = veeqa_heading_text($before);
	if ($text === '' || $wanted === '') return veeqa_invalid_request();
	foreach (veeqa_scan_paragraphs($previous) as $paragraph) {
		if ($paragraph['text'] !== $wanted) continue;
		$content = substr_replace($previous, htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $paragraph['offset'], $paragraph['length']);
		if ($content === $previous) return ['previous' => $previous, 'hash' => hash('sha256', $previous)];
		veeqa_note_previous_content($id, $previous);
		$saved = veeqa_save_post_content($id, $content);
		return is_wp_error($saved) ? $saved : ['previous' => $previous, 'hash' => veeqa_content_hash($id)];
	}
	return veeqa_content_changed();
}
