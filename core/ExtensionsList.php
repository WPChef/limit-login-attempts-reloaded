<?php // phpcs:ignore WordPress.Files.FileName -- PSR-4 class name matches the file; autoload maps Core\ExtensionsList here.

namespace LLAR\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Curated Extensions catalog from resources/extensions-list.php.
 */
class ExtensionsList {

	/** @var array<int, array>|null */
	private static $list = null;

	/** @var string[]|null */
	private static $slugs = null;

	/**
	 * Full curated list (install state is ignored).
	 *
	 * @return array<int, array>
	 */
	public static function all() {
		if ( null === self::$list ) {
			$list       = require LLA_PLUGIN_DIR . '/resources/extensions-list.php';
			self::$list = is_array( $list ) ? $list : array();
		}

		return self::$list;
	}

	/**
	 * Sanitized slugs from the curated list.
	 *
	 * @return string[]
	 */
	public static function get_slugs() {
		if ( null === self::$slugs ) {
			self::$slugs = array_values(
				array_filter(
					array_map(
						static function ( $extension ) {
							return isset( $extension['slug'] ) ? sanitize_title( $extension['slug'] ) : '';
						},
						self::all()
					)
				)
			);
		}

		return self::$slugs;
	}
}
