<?php
defined('ABSPATH') || exit;

/** What the plugin tells veeqa about the site on connect (also listed in readme.txt, "External services"). */
function veeqa_site_info(): array {
	return [
		'name'          => (string) get_bloginfo('name'),
		'wpVersion'     => (string) get_bloginfo('version'),
		'wooVersion'    => defined('WC_VERSION') ? (string) WC_VERSION : null,
		'pluginVersion' => VEEQA_VERSION,
		'locale'        => veeqa_bcp47((string) get_locale()),
		'languages'     => veeqa_site_languages(),
		'seoPlugin'     => veeqa_seo_plugin(),
		'multilingual'  => veeqa_multilingual_plugin(),
	];
}

/**
 * The active SEO plugin whose fields the plugin writes into; with several active the first wins:
 * Yoast, Rank Math, SEOPress, The SEO Framework, All in One SEO.
 */
function veeqa_seo_plugin(): ?string {
	if (defined('WPSEO_VERSION')) return 'yoast';
	if (defined('RANK_MATH_VERSION')) return 'rankmath';
	if (defined('SEOPRESS_VERSION')) return 'seopress';
	if (defined('THE_SEO_FRAMEWORK_VERSION')) return 'tsf';
	if (defined('AIOSEO_VERSION')) return 'aioseo';
	return null;
}

/** Polylang is checked first: it ships WPML's legacy icl_get_languages() for compatibility. */
function veeqa_multilingual_plugin(): ?string {
	if (function_exists('pll_languages_list') || defined('POLYLANG_VERSION')) return 'polylang';
	if (defined('ICL_SITEPRESS_VERSION')) return 'wpml';
	return null;
}

/** The site's languages as BCP 47 tags (de_DE → de-DE). */
function veeqa_site_languages(): array {
	$locales = [];
	$plugin  = veeqa_multilingual_plugin();
	if ($plugin === 'polylang' && function_exists('pll_languages_list')) {
		$list    = pll_languages_list(['fields' => 'locale']);
		$locales = is_array($list) ? $list : [];
	} elseif ($plugin === 'wpml' && function_exists('icl_get_languages')) {
		$languages = icl_get_languages('skip_missing=0');
		if (is_array($languages)) {
			foreach ($languages as $language) {
				if (is_array($language) && !empty($language['default_locale'])) $locales[] = $language['default_locale'];
			}
		}
	}

	$locales = array_filter($locales, fn($l) => is_string($l) && $l !== '');
	if (!$locales) $locales = [(string) get_locale()];
	return array_values(array_unique(array_map('veeqa_bcp47', $locales)));
}

function veeqa_bcp47(string $locale): string {
	return str_replace('_', '-', $locale);
}
