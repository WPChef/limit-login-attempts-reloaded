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
 * Both outputs honor the show_extensions_badge setting and the
 * llar_show_extensions_alert_icon filter; hiding the badge never marks the
 * catalog as seen.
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
	 * @param array|false $seen_slugs Site-wide seen slug list.
	 * @return string HTML span or empty string
	 */
	public function get_alert_icon_html( $seen_slugs ) {
		if ( is_array( $seen_slugs ) && ! array_diff( ExtensionsList::get_slugs(), $seen_slugs ) ) {
			return '';
		}

		if ( ! $this->badge_enabled() ) {
			return '';
		}

		$label = esc_attr__( 'New extensions available', 'limit-login-attempts-reloaded' );

		return ' <span class="llar-extensions-alert-icon" role="img" aria-label="' . $label . '"></span>';
	}

	/**
	 * General Settings row (table <tr>) for the badge checkbox; label, help
	 * text and state live here, the view renders the returned HTML.
	 *
	 * @return string
	 */
	public function get_setting_row_html() {
		$label = __( 'Display Extensions Update Icon', 'limit-login-attempts-reloaded' );
		$help  = __( 'The extensions update icon is an orange dot displayed next to the Limit Login Attempts menu item and on the Extensions tab. It notifies that the curated extensions list changed. Uncheck this box to hide it.', 'limit-login-attempts-reloaded' );
		$note  = __( '(Save and reload this page to see the changes)', 'limit-login-attempts-reloaded' );

		$html  = "<tr>\n";
		$html .= '    <th scope="row" valign="top">' . esc_html( $label ) . " &nbsp;\n";
		$html .= '        <span class="hint_tooltip-parent">\n';
		$html .= '            <span class="dashicons dashicons-editor-help"></span>\n';
		$html .= '            <div class="hint_tooltip"><div class="hint_tooltip-content">' . esc_html( $help ) . "</div></div>\n";
		$html .= "        </span>\n";
		$html .= "    </th>\n";
		$html .= "    <td>\n";
		$html .= '        <input type="checkbox" name="' . self::SETTING_KEY . '" ' . checked( (bool) Config::get( self::SETTING_KEY ), true, false ) . " >\n";
		$html .= '        ' . esc_html( $note ) . "\n";
		$html .= "    </td>\n";
		$html .= "</tr>";

		return $html;
	}

	/**
	 * Whether the badge may render at all: the setting first, then the
	 * developer-facing filter (llar_show_extensions_alert_icon) so both paths
	 * disable the dot independently.
	 *
	 * @return bool
	 */
	public function badge_enabled() {
		if ( ! Config::get( self::SETTING_KEY ) ) {
			return false;
		}

		/**
		 * Filters the unread-Extensions orange dot shown in the LLAR admin UI.
		 *
		 * Returning false hides the badge regardless of the
		 * show_extensions_badge setting.
		 *
		 * @param bool $show Whether to render the extensions alert icon.
		 */
		return (bool) apply_filters( 'llar_show_extensions_alert_icon', true );
	}
}
