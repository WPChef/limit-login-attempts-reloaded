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
 * The dot honors the show_extensions_badge setting and the
 * llar_show_extensions_alert_icon filter; the settings row always renders so
 * the option can be switched back on. Hiding the badge never marks the catalog
 * as seen.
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
	 * Gate order: setting first (when off, skip the catalog load and the
	 * filter), then the seen check, then the developer-facing filter last —
	 * so filter handlers only run when the dot would otherwise render, as
	 * before the setting existed.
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

		/**
		 * Filters the unread-Extensions orange dot shown in the LLAR admin UI.
		 *
		 * Returning false hides the badge regardless of the
		 * show_extensions_badge setting.
		 *
		 * @param bool $show Whether to render the extensions alert icon.
		 */
		if ( ! (bool) apply_filters( 'llar_show_extensions_alert_icon', true ) ) {
			return '';
		}

		$label = esc_attr__( 'New extensions available', 'limit-login-attempts-reloaded' );

		return ' <span class="llar-extensions-alert-icon" role="img" aria-label="' . $label . '"></span>';
	}

	/**
	 * General Settings row (table <tr>) for the badge checkbox; label, help
	 * text and state live here, the view renders the returned HTML.
	 *
	 * Contract: returns _trusted_ HTML. All user-facing strings are
	 * hardcoded/translatable and fully escaped inside this method so the
	 * caller can safely do <code>echo $row;</code>.  Adding any data that
	 * originates from $_POST must go through esc_html()/esc_attr() before
	 * being embedded here.
	 *
	 * @return string
	 */
	public function get_setting_row_html() {
		$label = __( 'Display Extensions Update Icon', 'limit-login-attempts-reloaded' );
		$help  = __( 'We occasionally add new content to the Extensions tab. When we do, a notification icon appears next to Extensions in the menu and disappears once you visit the tab.', 'limit-login-attempts-reloaded' );
		$note  = __( '(Save and reload this page to see the changes)', 'limit-login-attempts-reloaded' );

		$html  = "<tr>\n";
		$html .= '    <th scope="row" valign="top">' . esc_html( $label ) . " &nbsp;\n";
		$html .= "        <span class=\"hint_tooltip-parent\">\n";
		$html .= "            <span class=\"dashicons dashicons-editor-help\"></span>\n";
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
}
