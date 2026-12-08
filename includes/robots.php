<?php
defined('ABSPATH') || exit;

/*
 * robots.txt: veeqa sends the exact allow groups (User-agent + Allow lines) it computed; the plugin only stores them and
 * adds them to WordPress's virtual robots.txt (the `robots_txt` filter). A physical robots.txt in the web root is served
 * by the web server before WordPress runs: it is never written, writes answer 409 robots_physical_file. The filter also
 * removes the Disallow lines matching `/` of the agents named in veeqa's groups from the earlier groups (only those
 * agents, every other rule and line stays). The plugin decides nothing about which crawler is allowed.
 */

const VEEQA_ROBOTS_OPTION = 'veeqa_robots_groups';

function veeqa_robots_physical(): bool {
	if (file_exists(ABSPATH . 'robots.txt')) return true;
	// WordPress in a subdirectory: the web server serves the robots.txt of the document root.
	$root = isset($_SERVER['DOCUMENT_ROOT']) ? sanitize_text_field(wp_unslash($_SERVER['DOCUMENT_ROOT'])) : '';
	return is_string($root) && $root !== '' && file_exists(rtrim($root, '/\\') .'/robots.txt');
}

/** The stored groups; '' when the option holds anything veeqa_robots_groups_valid() refuses (e.g. stored by 0.4.2 or older). */
function veeqa_robots_groups(): string {
	$groups = get_option(VEEQA_ROBOTS_OPTION, '');
	return is_string($groups) && veeqa_robots_groups_valid($groups) ? $groups : '';
}

/**
 * True when $groups is empty or only User-agent and Allow lines (blank lines between groups) whose first line is a
 * User-agent line; never for the agent `*`. A leading Allow line would join the group printed before veeqa's groups
 * (blank lines do not end a group), e.g. a `User-agent: *` group with `Disallow: /`, and override it for every crawler.
 */
function veeqa_robots_groups_valid(string $groups): bool {
	$first = true;
	foreach (preg_split('/\r\n|\r|\n/', $groups) as $line) {
		if (trim($line) === '') continue;
		if (!preg_match('/^(?:User-agent|Allow):[ \t]*[^\s#][^\r\n]*$/i', $line)) return false;
		if (preg_match('/^User-agent:[ \t]*\*/i', $line)) return false;
		if ($first && !preg_match('/^User-agent:/i', $line)) return false;
		$first = false;
	}
	return true;
}

function veeqa_robots_invalid(): WP_Error {
	return new WP_Error('invalid_request', __('The robots.txt groups must be User-agent and Allow lines that start with a User-agent line.', 'veeqa'), ['status' => 400]);
}

/** The groups with line endings unified and surrounding blank lines removed. */
function veeqa_robots_normalize(string $groups): string {
	return trim(preg_replace('/\r\n|\r/', "\n", $groups));
}

/** The lower-cased agent names of the User-agent lines of $text. @return string[] */
function veeqa_robots_agents(string $text): array {
	preg_match_all('/^[ \t]*User-agent:[ \t]*(\S+)/im', $text, $found);
	return array_values(array_unique(array_map('strtolower', $found[1])));
}

/** The virtual robots.txt as currently served (veeqa's groups included), or null when a physical file is served. */
function veeqa_robots_virtual(): ?string {
	if (veeqa_robots_physical()) return null;
	// Core's default output run through the same filter chain as do_robots() (which would also send headers).
	$path   = (string) (wp_parse_url(site_url(), PHP_URL_PATH) ?? '');
	$public = get_option('blog_public', '1');
	$output = "User-agent: *\n" . ($public == '0' ? "Disallow: /\n" : "Disallow: $path/wp-admin/\nAllow: $path/wp-admin/admin-ajax.php\n");
	// Core's own hook (do_robots() applies it the same way), not a hook of this plugin.
	$output = apply_filters('robots_txt', $output, $public); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
	return is_string($output) ? $output : '';
}

/** A robots.txt line as [lower-cased field, value] with its comment removed, or null when it is no `field: value` line. */
function veeqa_robots_record(string $line): ?array {
	$line = trim(preg_replace('/#.*$/', '', $line));
	if (!preg_match('/^([A-Za-z-]+)\s*:\s*(.*)$/', $line, $m)) return null;
	return [strtolower($m[1]), trim($m[2])];
}

/** Does a robots path pattern (prefix match, `*` wildcard, `$` end anchor) match the path "/"? (mirror of page-texts) */
function veeqa_robots_matches_root(string $pattern): bool {
	if ($pattern === '' || ($pattern[0] !== '/' && $pattern[0] !== '*')) return false;
	$anchored = substr($pattern, -1) === '$';
	$body     = $anchored ? substr($pattern, 0, -1) : $pattern;
	$regex    = '/^' . str_replace('\\*', '.*', preg_quote($body, '/')) . ($anchored ? '$' : '') . '/';
	return preg_match($regex, '/') === 1;
}

/**
 * The lines of a robots.txt split into segments as RFC 9309 (and parseRobots in packages/page-texts) group them: the
 * first User-agent line and every User-agent line after an Allow/Disallow line start a group, blank lines do not end
 * one. Lines before the first group form a segment of their own. @return array<int, array{group: bool, lines: string[]}>
 */
function veeqa_robots_segments(string $text): array {
	$segments   = [];
	$collecting = false;
	foreach (explode("\n", $text) as $line) {
		$field = veeqa_robots_record($line)[0] ?? null;
		if ($field === 'user-agent') {
			if ($segments === [] || !$segments[count($segments) - 1]['group'] || !$collecting) $segments[] = ['group' => true, 'lines' => []];
			$collecting = true;
		} elseif ($field === 'allow' || $field === 'disallow') {
			$collecting = false;
		}
		if ($segments === []) $segments[] = ['group' => false, 'lines' => []];
		$segments[count($segments) - 1]['lines'][] = $line;
	}
	return $segments;
}

/** $lines without the blank lines at the start and the end, joined. */
function veeqa_robots_join(array $lines): string {
	while ($lines !== [] && preg_match('/^[ \t]*$/', $lines[0]) === 1) array_shift($lines);
	while ($lines !== [] && preg_match('/^[ \t]*$/', $lines[count($lines) - 1]) === 1) array_pop($lines);
	return implode("\n", $lines);
}

/**
 * Handler of the `robots_txt` filter: veeqa's groups appended, every Disallow line of the veeqa agents that matches `/`
 * (`/`, `/*`, `/$`, `/*$` ...) removed from the earlier groups. Groups are split like RFC 9309 (a User-agent line after a
 * rule starts a group, with or without a blank line). A group of veeqa agents only keeps its other rules, and is
 * dropped when no Allow/Disallow rule but one matching `/` is left (veeqa's own group replaces it; its Sitemap lines
 * stay); a group shared with other agents loses only the veeqa agents' User-agent lines. Every other group and every
 * line outside groups stays. The shared vectors (packages/cms-connection/src/pluginContractVectors.json, robotsFilter)
 * pin this behaviour for the PHP and the TypeScript side.
 */
function veeqa_filter_robots_txt($output, $public = true) {
	$groups = veeqa_robots_groups();
	// "Discourage search engines" (blog_public 0) stays a Disallow for every crawler: no allow groups added.
	if (!is_string($output) || $groups === '' || $public === '0' || $public === 0 || $public === false) return $output;
	$agents = array_values(array_diff(veeqa_robots_agents($groups), ['*']));
	if ($agents === []) return $output;

	$kept = [];
	foreach (veeqa_robots_segments(preg_replace('/\r\n|\r/', "\n", $output)) as $segment) {
		$lines   = $segment['lines'];
		$records = array_map('veeqa_robots_record', $lines);
		$ua      = array_keys(array_filter($records, fn($r) => ($r[0] ?? null) === 'user-agent'));
		$own     = array_values(array_filter($ua, fn($i) => in_array(strtolower($records[$i][1]), $agents, true)));
		if (!$segment['group'] || $own === []) {
			$kept[] = veeqa_robots_join($lines);
			continue;
		}
		if (count($own) < count($ua)) {
			// Shared with other agents: they keep the group, the veeqa agents get their own group below.
			$kept[] = veeqa_robots_join(array_values(array_diff_key($lines, array_flip($own))));
			continue;
		}
		$rest = [];
		$rule = false;
		foreach ($lines as $i => $line) {
			[$field, $value] = $records[$i] ?? [null, ''];
			if ($field === 'disallow' && veeqa_robots_matches_root($value)) continue;
			if ($field === 'disallow' || ($field === 'allow' && !veeqa_robots_matches_root($value))) $rule = true;
			$rest[] = $i;
		}
		if ($rule) {
			$kept[] = veeqa_robots_join(array_map(fn($i) => $lines[$i], $rest));
		} else {
			$kept[] = veeqa_robots_join(array_values(array_filter($lines, fn($l) => (veeqa_robots_record($l)[0] ?? null) === 'sitemap')));
		}
	}
	$base = implode("\n\n", array_filter($kept, fn($b) => $b !== ''));
	return ($base === '' ? '' : $base . "\n\n") . $groups . "\n";
}

/** Stores veeqa's groups (empty = none); 400 for groups veeqa_robots_groups_valid() refuses. @return array{previous: string}|WP_Error */
function veeqa_write_robots(string $groups) {
	if (!veeqa_robots_groups_valid($groups)) return veeqa_robots_invalid();
	if (veeqa_robots_physical()) {
		return new WP_Error('robots_physical_file', __('This site serves a physical robots.txt file, which veeqa does not change.', 'veeqa'), ['status' => 409]);
	}
	$previous = veeqa_robots_groups();
	update_option(VEEQA_ROBOTS_OPTION, veeqa_robots_normalize($groups), false);
	return ['previous' => $previous];
}

/** Puts an earlier value of the groups back (no physical-file check: only the option changes), checked like a write. @return array{previous: string}|WP_Error */
function veeqa_restore_robots(string $groups) {
	if (!veeqa_robots_groups_valid($groups)) return veeqa_robots_invalid();
	$previous = veeqa_robots_groups();
	update_option(VEEQA_ROBOTS_OPTION, veeqa_robots_normalize($groups), false);
	return ['previous' => $previous];
}
