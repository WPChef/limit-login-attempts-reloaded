<?php

namespace LLAR\Core\Integrations;

use LLAR\Core\MfaFlow\CallbackHandler;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DokanIntegration extends BaseIntegration {

	/**
	 * Get the name of the plugin this integration supports
	 *
	 * @return string
	 */
	public function get_plugin_name() {
		return 'Dokan';
	}

	/**
	 * Check if Dokan plugin is active
	 *
	 * @return bool
	 */
	public static function is_plugin_active() {
		return function_exists( 'dokan_get_option' ) && function_exists( 'wc_get_page_permalink' );
	}

	/**
	 * Register all hooks and filters for Dokan
	 *
	 * @return void
	 */
	public function register_hooks() {
		if ( ! static::is_plugin_active() ) {
			return;
		}

		// Runs right after Dokan's own callback (priority 1), so later callbacks
		// keep the order they have on a login without MFA.
		add_filter( 'woocommerce_login_redirect', array( $this, 'seller_dashboard_after_mfa' ), 2, 2 );
	}

	/**
	 * Send a seller to the vendor dashboard after an MFA login that started at the
	 * WooCommerce login form, as Dokan does on a login without MFA.
	 *
	 * Dokan decides by $_GET['redirect_to']. The MFA return URL carries the
	 * destination LLAR derived for a WooCommerce form that has no redirect field,
	 * so Dokan returns that login page instead of the dashboard. Dokan's
	 * dashboard rule is applied for that case only; every other login is left
	 * untouched.
	 *
	 * @param string  $redirect_to Redirect destination.
	 * @param WP_User $user        User that has just logged in.
	 * @return string
	 */
	public function seller_dashboard_after_mfa( $redirect_to, $user ) {
		$context = CallbackHandler::get_login_redirect_context();

		if ( 'woocommerce' !== $context['source'] || empty( $context['redirect_to_is_fallback'] ) ) {
			return $redirect_to;
		}

		if ( ! $user || ! user_can( $user, 'dokandar' ) ) {
			return $redirect_to;
		}

		// A seller signing in from checkout stays on checkout.
		if ( wc_get_page_permalink( 'checkout' ) === $redirect_to ) {
			return $redirect_to;
		}

		$dashboard_page = (int) dokan_get_option( 'dashboard', 'dokan_pages' );

		if ( -1 === $dashboard_page ) {
			return $redirect_to;
		}

		$dashboard_url = get_permalink( $dashboard_page );

		return $dashboard_url ? $dashboard_url : $redirect_to;
	}
}
