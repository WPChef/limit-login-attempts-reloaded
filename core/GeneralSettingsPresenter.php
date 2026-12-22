<?php

namespace LLAR\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Content for the General Settings rows rendered by views/tab-settings.php.
 * The view keeps the table markup (<tr>/<th>/<td>, tooltip structure) and only
 * outputs the returned values — no translatable strings or option values are
 * hardcoded in the view.
 *
 * Contract: every value here is either a hardcoded translatable source string
 * escaped with esc_html__() or pre-computed, properly escaped output
 * (esc_textarea for the only user-supplied value, checked() for the checkbox
 * attribute). The single exception is the "appended" tooltip that intentionally
 * contains <b> markup (hardcoded source string, trusted like the templates it
 * replaces). Do not feed raw $_POST/$_GET data back through here without
 * escaping it first.
 */
class GeneralSettingsPresenter {

	/**
	 * "Custom Login Error Message" row content: label, help tooltip and the
	 * escaped textarea value appended to the plugin's login error messages.
	 *
	 * @return array{label: string, help: string, value: string}
	 */
	public function get_custom_error_message_row() {
		return [
			'label' => esc_html__( 'Custom Login Error Message', 'limit-login-attempts-reloaded' ),
			// Intentional <b> markup in this hardcoded source string; all other
			// rows escape with esc_html__().
			'help'  => __( 'This message will be <b>appended</b> to other error messages displayed by the plugin.', 'limit-login-attempts-reloaded' ),
			'value' => esc_textarea( stripslashes( (string) Config::get( 'custom_error_message' ) ) ),
		];
	}

	/**
	 * "Display top menu item" row content: label, help tooltip, save note and
	 * the checked attribute for the admin-bar item checkbox.
	 *
	 * @return array{label: string, help: string, note: string, checked: string}
	 */
	public function get_top_menu_item_row() {
		return [
			'label'   => esc_html__( 'Display top menu item', 'limit-login-attempts-reloaded' ),
			'help'    => esc_html__( 'The LLAR plugin displays its item on the top navigation menu, which provides a shortcut to the plugin.', 'limit-login-attempts-reloaded' ),
			'note'    => esc_html__( '(Save and reload this page to see the changes)', 'limit-login-attempts-reloaded' ),
			'checked' => checked( (bool) Config::get( 'show_top_bar_menu_item' ), true, false ),
		];
	}

	/**
	 * "Display left menu item" row content: label, help tooltip, save note and
	 * the checked attribute for the sidebar menu item checkbox.
	 *
	 * @return array{label: string, help: string, note: string, checked: string}
	 */
	public function get_left_menu_item_row() {
		return [
			'label'   => esc_html__( 'Display left menu item', 'limit-login-attempts-reloaded' ),
			'help'    => esc_html__( 'The LLAR plugin displays its item on the left navigation menu, which provides a shortcut to the plugin.', 'limit-login-attempts-reloaded' ),
			'note'    => esc_html__( '(Save and reload this page to see the changes)', 'limit-login-attempts-reloaded' ),
			'checked' => checked( (bool) Config::get( 'show_top_level_menu_item' ), true, false ),
		];
	}

	/**
	 * "Display Menu Warning Icon" row content: label, help tooltip, save note
	 * and the checked attribute for the red warning bubble checkbox.
	 *
	 * @return array{label: string, help: string, note: string, checked: string}
	 */
	public function get_warning_icon_row() {
		return [
			'label'   => esc_html__( 'Display Menu Warning Icon', 'limit-login-attempts-reloaded' ),
			'help'    => esc_html__( 'The warning badge is a red bubble icon displayed next to the LLAR logo on the main vertical navigation menu. It displays a warning if there were more than 100 attempts for a day.', 'limit-login-attempts-reloaded' ),
			'note'    => esc_html__( '(Save and reload this page to see the changes)', 'limit-login-attempts-reloaded' ),
			'checked' => checked( (bool) Config::get( 'show_warning_badge' ), true, false ),
		];
	}

	/**
	 * "Hide Dashboard Widget" row content: label, help tooltip and the checked
	 * attribute for the dashboard widget checkbox.
	 *
	 * @return array{label: string, help: string, checked: string}
	 */
	public function get_hide_dashboard_widget_row() {
		return [
			'label'   => esc_html__( 'Hide Dashboard Widget', 'limit-login-attempts-reloaded' ),
			'help'    => esc_html__( 'The LLAR dashboard widget provides a quick glance of your daily failed login activity on the main WordPress dashboard. You may hide this widget by checking this box.', 'limit-login-attempts-reloaded' ),
			'checked' => checked( (bool) Config::get( 'hide_dashboard_widget' ), true, false ),
		];
	}
}