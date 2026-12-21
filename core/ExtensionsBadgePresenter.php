<?php

namespace LLAR\Core;

use LLAR\Core\Config;
use LLAR\Core\ExtensionsList;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds the view data for the unread-Extensions badge: the orange dot HTML
 * rendered in the LLAR menu / admin bar / Extensions nav-tab (menu titles are
 * string-built, so the row is returned as HTML like the other icon helpers),
 * and the General Settings row HTML (views/tab-settings.php only echoes it).
 *
 * The dot honors the show_extensions_badge setting; the settings row always
 * renders so the option can be switched back on. Hiding the badge never marks
 * the catalog as seen.
 */
class ExtensionsBadgePresenter {

	/**
	 * Config key of the General Settings checkbox that controls the dot.
	 */
	const SETTING_KEY = 'show_extensions_badge';

	/**
	 * Orange unread dot for the LLAR menu / Extensions tab when no admin has
	 * opened Extensions yet or a curated slug is missing from the site-wide
	 * seen list.
	 *
	 * Gate order: setting first (when off, skip the catalog load entirely),
	 * then the seen check.
	 *
	 * @param array|false $seen_slugs Site-wide seen slug list.
	 * @return string HTML span or empty string
	 */
	public function get_alert_icon_html( $seen_slugs ) {
		if ( ! Config::get( self::SETTING_KEY ) ) {
			return '';
		}

		if ( is_array( $seen_slugs ) && ! array_diff( ExtensionsList::get_slugs(), $seen_slugs ) ) {
			return '';
		}

		$label = esc_attr__( 'New extensions available', 'limit-login-attempts-reloaded' );

		return ' <span class="llar-extensions-alert-icon" role="img" aria-label="' . $label . '"></span>';
	}

	/**
	 * Content of the General Settings row for the badge checkbox: label, help
	 * tooltip, save note and the checked attribute. The view (views/
	 * tab-settings.php) keeps the table markup and outputs these values.
	 *
	 * Contract: values are hardcoded/translatable source strings plus
	 * pre-computed, escaped output (checked() attribute). Do not echo raw
	 * $_POST/$_GET data through the view without escaping it first.
	 *
	 * @return array{label: string, help: string, note: string, checked: string}
	 */
	public function get_setting_row() {
		return [
			'label'   => __( 'Display Extensions Notification Icon', 'limit-login-attempts-reloaded' ),
			'help'    => __( 'We occasionally add new content to the Extensions tab. When we do, a notification icon appears next to Extensions in the menu and disappears once you visit the tab.', 'limit-login-attempts-reloaded' ),
			'note'    => __( '(Save and reload this page to see the changes)', 'limit-login-attempts-reloaded' ),
			'checked' => checked( (bool) Config::get( self::SETTING_KEY ), true, false ),
		];
	}
}
