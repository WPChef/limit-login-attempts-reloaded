<?php

namespace LLAR\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Content Protection: AI crawler User-Agent helpers.
 *
 * Autoloaded via the classmap; no separate require_once needed.
 * The 'llar_ai_crawlers_user_agents' filter name stays unchanged for
 * backward compatibility.
 */
class AiCrawlersUserAgents {

	/**
	 * Default AI crawler User-Agent substrings.
	 *
	 * @return string[]
	 */
	public static function defaults() {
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
	public static function parse( $raw ) {
		$lines = preg_split( '/\r\n|\r|\n/', (string) $raw );

		return self::normalize( is_array( $lines ) ? $lines : array() );
	}

	/**
	 * Trim and unique a list of User-Agent substrings.
	 *
	 * @param mixed $agents Candidate list.
	 * @return string[]
	 */
	public static function normalize( $agents ) {
		if ( ! is_array( $agents ) ) {
			return array();
		}

		$list = array_map(
			static function ( $agent ) {
				return trim( (string) $agent );
			},
			$agents
		);
		// strlen keeps "0"; empty() / bare array_filter would drop it.
		$list = array_filter( $list, 'strlen' );

		return array_values( array_unique( $list ) );
	}

	/**
	 * AI crawler User-Agent substrings (filterable via llar_ai_crawlers_user_agents).
	 *
	 * @param string[]|null $agents Optional base list; defaults to self::defaults().
	 * @return string[]
	 */
	public static function get_list( $agents = null ) {
		if ( null === $agents ) {
			$agents = self::defaults();
		}

		$filtered = apply_filters( 'llar_ai_crawlers_user_agents', $agents );
		$agents   = is_array( $filtered ) ? $filtered : self::defaults();

		return self::normalize( $agents );
	}
}
