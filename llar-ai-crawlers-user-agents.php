<?php
/**
 * Content Protection: default AI crawler User-Agents.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Default AI crawler User-Agent substrings (one per line).
 * Extend via the llar_ai_crawlers_user_agents filter (see llar_get_ai_crawlers_user_agents()).
 * Stored as a string so define() stays PHP 5.4-safe under the project hooks.
 */
defined( 'LLA_AI_CRAWLERS_USER_AGENTS' ) || define(
	'LLA_AI_CRAWLERS_USER_AGENTS',
	"GPTBot\nChatGPT-User\nClaudeBot\nanthropic-ai\nGoogle-Extended\nBytespider\nCCBot\nPerplexityBot\nAmazonbot\nmeta-externalagent"
);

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

	$list = array();
	foreach ( $lines as $line ) {
		$line = trim( (string) $line );
		if ( '' !== $line ) {
			$list[] = $line;
		}
	}

	return array_values( array_unique( $list ) );
}

/**
 * AI crawler User-Agent substrings (filterable).
 *
 * @param string[]|null $agents Optional base list; defaults to LLA_AI_CRAWLERS_USER_AGENTS.
 * @return string[]
 */
function llar_get_ai_crawlers_user_agents( $agents = null ) {
	if ( null === $agents ) {
		$agents = llar_parse_ai_crawlers_user_agents( LLA_AI_CRAWLERS_USER_AGENTS );
	}

	$agents = apply_filters( 'llar_ai_crawlers_user_agents', $agents );
	if ( ! is_array( $agents ) ) {
		$agents = llar_parse_ai_crawlers_user_agents( LLA_AI_CRAWLERS_USER_AGENTS );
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
