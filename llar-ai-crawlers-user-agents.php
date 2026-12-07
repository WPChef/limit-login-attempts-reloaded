<?php
/**
 * Content Protection: default AI crawler User-Agents.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Default AI crawler User-Agent substrings.
 *
 * @return string[]
 */
function llar_ai_crawlers_user_agents_defaults() {
	return array(
		'GPTBot',
		'ChatGPT-User',
		'ClaudeBot',
		'anthropic-ai',
		'Google-Extended',
		'Bytespider',
		'CCBot',
		'PerplexityBot',
		'Amazonbot',
		'meta-externalagent',
	);
}

/**
 * Parse a UA list string into trimmed unique lines.
 *
 * @param string $raw Newline-separated User-Agent substrings.
 * @return string[]
 */
function llar_parse_ai_crawlers_user_agents( $raw ) {
	$lines = preg_split( '/\r\n|\r|\n/', (string) $raw );
	if ( ! is_array( $lines ) ) {
		return array();
	}

	return llar_normalize_ai_crawlers_user_agents( $lines );
}

/**
 * Trim and unique a list of User-Agent substrings.
 *
 * @param mixed $agents Candidate list.
 * @return string[]
 */
function llar_normalize_ai_crawlers_user_agents( $agents ) {
	if ( ! is_array( $agents ) ) {
		return array();
	}

	$list = array();
	foreach ( $agents as $agent ) {
		$agent = trim( (string) $agent );
		if ( '' !== $agent ) {
			$list[] = $agent;
		}
	}

	return array_values( array_unique( $list ) );
}

/**
 * AI crawler User-Agent substrings (filterable via llar_ai_crawlers_user_agents).
 *
 * @param string[]|null $agents Optional base list; defaults to llar_ai_crawlers_user_agents_defaults().
 * @return string[]
 */
function llar_get_ai_crawlers_user_agents( $agents = null ) {
	if ( null === $agents ) {
		$agents = llar_ai_crawlers_user_agents_defaults();
	}

	$agents = apply_filters( 'llar_ai_crawlers_user_agents', $agents );
	if ( ! is_array( $agents ) ) {
		$agents = llar_ai_crawlers_user_agents_defaults();
	}

	return llar_normalize_ai_crawlers_user_agents( $agents );
}
