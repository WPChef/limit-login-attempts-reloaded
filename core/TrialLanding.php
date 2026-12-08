<?php

namespace LLAR\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Optional trial registration landing redirects (Wordfence-style outbound hop).
 *
 * Before leaving for info.php the plugin stores a one-time nonce in a transient
 * (24 h) and embeds it into the url= parameter of the outbound landing link, so
 * only a return from a user-initiated outbound click can auto-activate a
 * setup_code. The active token is reused (not regenerated) while it is still
 * fresh, so page views no longer grow wp_options.
 */
class TrialLanding {

	const INFO_ID_ONBOARDING = 37;
	const INFO_ID_DASHBOARD  = 38;
	// Per-CTA marketing info ids: each entry point gets its own landing tag.
	const INFO_ID_LOGS            = 42;
	const INFO_ID_PREMIUM         = 43;
	const INFO_ID_SETTINGS_LOCAL  = 44;
	const INFO_ID_SETTINGS_CLOUD  = 45;
	const INFO_ID_UPGRADE_LOCAL   = 46;
	const INFO_ID_UPGRADE_CLOUD   = 47;
	const TOKEN_QUERY_ARG    = 'llar_trial_token';
	// Tabs where views/micro-cloud-modal.php is included and can consume a
	// return token. dashboard_return_url() bounces everything else to the
	// dashboard, so a return to a modal-less tab never burns a token.
	const MODAL_TABS         = array( 'dashboard', 'premium', 'settings' );
	const TRANSIENT_PREFIX   = 'llar_trial_land_';
	const TOKEN_TTL          = 86400;
	const LANDING_BASE       = 'https://www.limitloginattempts.com/info.php';
	// Reversed "api.limitloginattempts.com/" marker every cloud setup code ends with.
	const SETUP_CODE_SUFFIX  = '/moc.stpmettanigoltimil.ipa';

	/**
	 * Create (or reuse) the one-time return token for the current admin.
	 *
	 * While a previously issued token is still unconsumed and fresh, it is
	 * reused instead of writing a new transient on every page view.
	 *
	 * @param string $context onboarding|dashboard
	 * @return string Empty string on failure.
	 */
	public static function create_token( $context ) {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return '';
		}

		$context    = self::normalize_context( $context );
		$active_key = self::active_token_key( $user_id, $context );

		$existing = get_transient( $active_key );
		if ( ! empty( $existing )
			&& false !== get_transient( self::TRANSIENT_PREFIX . $existing )
		) {
			return $existing;
		}

		$token = wp_generate_password( 32, false, false );
		$stored  = array(
			'user_id' => (int) $user_id,
			'context' => $context,
			'created' => time(),
		);

		set_transient( self::TRANSIENT_PREFIX . $token, $stored, self::TOKEN_TTL );
		set_transient( $active_key, $token, self::TOKEN_TTL );

		return $token;
	}

	/**
	 * Validate a return token without consuming it.
	 *
	 * The page render only decides whether to open the activation modal.
	 * The token is consumed by the app_setup AJAX handler after a
	 * successful activation, so reloading the page after a failed attempt
	 * retries instead of hitting "invalid or expired".
	 *
	 * @param string $token Token from the return URL.
	 * @return array|false Stored payload or false.
	 */
	public static function verify_token( $token ) {
		$token = sanitize_text_field( $token );
		if ( '' === $token ) {
			return false;
		}

		$data = get_transient( self::TRANSIENT_PREFIX . $token );
		if ( empty( $data ) || ! is_array( $data ) ) {
			return false;
		}

		// Ownership is checked before any delete, so another admin merely
		// opening the link can not burn the token.
		$user_id = get_current_user_id();
		if ( ! $user_id || (int) $data['user_id'] !== (int) $user_id ) {
			return false;
		}

		return $data;
	}

	/**
	 * Validate and consume a return token (single use).
	 *
	 * @param string $token Token from the return URL.
	 * @return array|false Stored payload or false.
	 */
	public static function consume_token( $token ) {
		$data = self::verify_token( $token );
		if ( ! $data ) {
			return false;
		}

		$token = sanitize_text_field( $token );
		delete_transient( self::TRANSIENT_PREFIX . $token );

		$active_key = self::active_token_key( (int) $data['user_id'], self::normalize_context( $data['context'] ) );
		if ( get_transient( $active_key ) === $token ) {
			delete_transient( $active_key );
		}

		return $data;
	}

	/**
	 * Transient key holding the reusable active token for a user + context.
	 *
	 * @param int    $user_id User ID.
	 * @param string $context onboarding|dashboard
	 * @return string
	 */
	private static function active_token_key( $user_id, $context ) {
		return self::TRANSIENT_PREFIX . 'active_' . (int) $user_id . '_' . $context;
	}

	/**
	 * Build the outbound info.php URL.
	 *
	 * The one-time nonce is embedded into the url= parameter (not passed
	 * separately), so the landing only has to send the user back to that
	 * url verbatim for the nonce to survive the round trip.
	 *
	 * The admin email is never put here: the landing asks for it on its own
	 * consent form, so an outbound link can not leak it.
	 *
	 * @param int    $info_id    Landing id (37 onboarding, 38 dashboard).
	 * @param string $return_url Absolute URL the landing should send the user back to.
	 * @param string $context    onboarding|dashboard
	 * @param string $token      Optional pre-created token; created when empty.
	 * @return string
	 */
	public static function build_url( $info_id, $return_url, $context, $token = '' ) {
		if ( '' === $token ) {
			$token = self::create_token( $context );
		}

		$return_url = self::with_token( $return_url, $token );

		return self::LANDING_BASE
			. '?id=' . (int) $info_id
			. '&url=' . rawurlencode( $return_url );
	}

	/**
	 * Embed the one-time nonce into a return URL.
	 *
	 * add_query_arg() replaces an existing value, so calling this on a URL
	 * that already carries the nonce never duplicates it.
	 *
	 * @param string $return_url Absolute return URL.
	 * @param string $token      Nonce to embed (skipped when empty).
	 * @return string
	 */
	private static function with_token( $return_url, $token ) {
		if ( '' === $token ) {
			return $return_url;
		}

		return add_query_arg( self::TOKEN_QUERY_ARG, $token, $return_url );
	}

	/**
	 * Options page URI for trial return links.
	 *
	 * Prefers AdminUiController::build_options_page_uri when present. Jetpack Sync
	 * (and other cron callers of plugin_action_links_*) can hit this while an
	 * older AdminUiController is still loaded — OPcache skew or MU + plugins
	 * dual install — so a missing method must not fatal the request.
	 *
	 * @param string|false $tab Optional tab slug; may carry a "#fragment" suffix.
	 * @return string
	 */
	private static function options_page_uri( $tab = false ) {
		$slug = 'limit-login-attempts';
		if ( defined( 'LLAR\\Core\\AdminUiController::OPTIONS_PAGE_SLUG' ) ) {
			$slug = AdminUiController::OPTIONS_PAGE_SLUG;
		}

		if ( is_callable( array( 'LLAR\\Core\\AdminUiController', 'build_options_page_uri' ) ) ) {
			return AdminUiController::build_options_page_uri( $slug, $tab );
		}

		return self::build_options_page_uri_fallback( $slug, $tab );
	}

	/**
	 * Inline copy of AdminUiController::build_options_page_uri().
	 *
	 * Kept in sync by OptionsPageUriParityTest. Exists so TrialLanding still
	 * builds correct return URLs when AdminUiController bytecode is stale.
	 *
	 * @param string       $options_page_slug Options page slug.
	 * @param string|false $tab               Optional tab; may include "#fragment".
	 * @return string
	 */
	private static function build_options_page_uri_fallback( $options_page_slug, $tab = false ) {
		switch ( true ) {
			case is_network_admin():
				$uri = network_admin_url( 'settings.php?page=' . $options_page_slug );
				break;
			case (bool) Config::get( 'show_top_level_menu_item' ):
				$uri = admin_url( 'admin.php?page=' . $options_page_slug );
				break;
			default:
				$uri = admin_url( 'options-general.php?page=' . $options_page_slug );
				break;
		}

		if ( ! empty( $tab ) ) {
			$fragment = '';
			$parts    = explode( '#', $tab, 2 );

			if ( isset( $parts[1] ) ) {
				$tab      = $parts[0];
				$fragment = $parts[1];
			}

			if ( '' !== $tab ) {
				$uri = add_query_arg( 'tab', $tab, $uri );
			}

			if ( '' !== $fragment ) {
				$uri .= '#' . $fragment;
			}
		}

		return $uri;
	}

	/**
	 * Return URL for onboarding outbound hop (includes onboarding=true).
	 *
	 * @param string $token Optional one-time nonce to embed in the URL.
	 * @return string
	 */
	public static function onboarding_return_url( $token = '' ) {
		$base = self::options_page_uri( 'dashboard' );
		$base = add_query_arg( 'onboarding', 'true', $base );

		return self::with_token( $base, $token );
	}

	/**
	 * Return URL for dashboard / settings outbound hop (no onboarding=trial).
	 *
	 * @param string $tab   Plugin tab slug; tabs without the activation modal
	 *                      (see MODAL_TABS) are bounced to the dashboard.
	 * @param string $token Optional nonce embedded into the URL.
	 * @return string
	 */
	public static function dashboard_return_url( $tab = 'dashboard', $token = '' ) {
		$tab = sanitize_key( $tab );
		if ( '' === $tab ) {
			$tab = 'dashboard';
		}

		if ( ! in_array( $tab, self::MODAL_TABS, true ) ) {
			$tab = 'dashboard';
		}

		return self::with_token(
			self::options_page_uri( $tab ),
			$token
		);
	}

	/**
	 * Ready-made outbound dashboard landing URL.
	 *
	 * Keeps every "start the free trial" link on the same contract
	 * (info id, return tab, context). The email is never pre-filled here:
	 * the trial start popup collects it after the consent click.
	 *
	 * @param string $tab   Plugin tab slug to return to.
	 * @param string $token Optional pre-created token.
	 * @return string
	 */
	public static function dashboard_landing_url( $tab = 'dashboard', $token = '' ) {
		return self::build_url(
			self::INFO_ID_DASHBOARD,
			self::dashboard_return_url( $tab ),
			'dashboard',
			$token
		);
	}

	/**
	 * Ready-made outbound landing URL for a specific CTA info id.
	 *
	 * Non-dashboard CTAs (logs, premium, settings) open the trial start
	 * popup, so the admin email is never pre-filled here — the landing
	 * asks for it after the consent click.
	 *
	 * @param int    $info_id Marketing info id of the CTA.
	 * @param string $tab     Deprecated, ignored: every trial CTA returns to the dashboard.
	 * @return string
	 */
	public static function cta_landing_url( $info_id, $tab = 'dashboard' ) {
		unset( $tab );

		return self::build_url(
			(int) $info_id,
			self::dashboard_return_url( 'dashboard' ),
			'dashboard',
			''
		);
	}

	/**
	 * Whether a setup code was issued by the LLAR cloud.
	 *
	 * Every real cloud setup code ends with the reversed-domain marker, so an
	 * arbitrary string in the return URL can never auto-activate a trial.
	 *
	 * @param string $setup_code Raw setup code from the return URL.
	 * @return bool
	 */
	public static function is_trusted_setup_code( $setup_code ) {
		$setup_code = (string) $setup_code;
		if ( strlen( $setup_code ) <= strlen( self::SETUP_CODE_SUFFIX ) ) {
			return false;
		}

		return substr( $setup_code, -strlen( self::SETUP_CODE_SUFFIX ) ) === self::SETUP_CODE_SUFFIX;
	}

	/**
	 * Message shown when a trial return link cannot be used.
	 *
	 * @return string
	 */
	public static function invalid_return_message() {
		return __( 'The link you\'re using to activate your trial period is invalid or has expired. You can still start the trial manually: copy the setup code from the email and enter it in Settings → App → Setup Code.', 'limit-login-attempts-reloaded' );
	}

	/**
	 * Best-effort admin notification email for the client payload.
	 *
	 * @return string
	 */
	public static function resolve_email() {
		$admin_notify_email = Config::get( 'admin_notify_email' );
		if ( ! empty( $admin_notify_email ) && is_email( $admin_notify_email ) ) {
			return $admin_notify_email;
		}

		$email = is_multisite() ? get_site_option( 'admin_email' ) : get_option( 'admin_email' );
		return is_email( $email ) ? $email : '';
	}

	/**
	 * Cached parse of the current request (token verified, not consumed —
	 * it is burned by the app_setup AJAX handler after a successful
	 * activation, so a failed attempt leaves the link retryable).
	 *
	 * @var array|null
	 */
	private static $parsed_return = null;

	/**
	 * Parse inbound return query args for the LLAR admin screen.
	 *
	 * Token is required only when setup_code is present (activation path).
	 * onboarding=trial alone re-opens step 3 without consuming a token.
	 *
	 * @return array {
	 *     @type bool   $open_trial_step Jump onboarding to step 3.
	 *     @type string $setup_code      Setup code to activate (empty if none).
	 *     @type string $context         onboarding|dashboard|''.
	 *     @type bool   $can_activate    Token valid, setup code trusted and site has no setup code yet.
	 *     @type bool   $return_error    Setup code was returned but the token or the setup code is invalid/expired.
	 * }
	 */
	public static function parse_return_request() {
		if ( null !== self::$parsed_return ) {
			return self::$parsed_return;
		}

		$result = array(
			'open_trial_step' => false,
			'setup_code'      => '',
			'context'         => '',
			'can_activate'    => false,
			'return_error'    => false,
			'token'           => '',
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public return URL from external landing.
		$onboarding = isset( $_GET['onboarding'] ) ? sanitize_text_field( wp_unslash( $_GET['onboarding'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$setup_code = isset( $_GET['setup_code'] ) ? sanitize_text_field( wp_unslash( $_GET['setup_code'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce rides inside the url= the landing returns to.
		$token = isset( $_GET[ self::TOKEN_QUERY_ARG ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::TOKEN_QUERY_ARG ] ) ) : '';

		if ( 'trial' === $onboarding ) {
			$result['open_trial_step'] = true;
			$result['context']         = 'onboarding';
		}

		if ( '' === $setup_code ) {
			self::$parsed_return = $result;
			return self::$parsed_return;
		}

		// Already activated — ignore inbound setup_code entirely.
		if ( ! empty( Config::get( 'app_setup_code' ) ) ) {
			self::$parsed_return = $result;
			return self::$parsed_return;
		}

		// Only setup codes issued by the LLAR cloud may auto-activate.
		if ( ! self::is_trusted_setup_code( $setup_code ) ) {
			$result['return_error'] = true;
			self::$parsed_return  = $result;
			return self::$parsed_return;
		}

		$token_data = self::verify_token( $token );
		if ( empty( $token_data ) ) {
			$result['return_error'] = true;
			self::$parsed_return = $result;
			return self::$parsed_return;
		}

		$result['setup_code']   = $setup_code;
		$result['context']      = self::normalize_context( $token_data['context'] );
		$result['can_activate'] = true;
		$result['token']        = $token;

		if ( 'onboarding' === $result['context'] ) {
			$result['open_trial_step'] = true;
		}

		self::$parsed_return = $result;
		return self::$parsed_return;
	}

	/**
	 * Server-side activation for a plain dashboard return (no onboarding=trial).
	 *
	 * A valid setup_code + return token carried to the dashboard activates the
	 * trial during page load and schedules the one-shot success toast, instead
	 * of opening the Micro Cloud activation modal. The onboarding return keeps
	 * its own multi-step flow (see the app_setup AJAX handler).
	 *
	 * A failed activation leaves the link retryable: the token is consumed
	 * only after success, mirroring the AJAX contract.
	 */
	public static function maybe_activate_dashboard_return() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public return URL from external landing.
		if ( empty( $_GET['page'] ) || 'limit-login-attempts' !== $_GET['page'] ) {
			return;
		}

		$return = self::parse_return_request();
		if ( empty( $return['can_activate'] ) || 'dashboard' !== $return['context'] ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$key_result = CloudApp::activate_license_key( $return['setup_code'] );
		if ( empty( $key_result['success'] ) ) {
			return;
		}

		self::consume_token( $return['token'] );

		// Same completion state as an onboarding-scoped activation: the
		// dashboard renders the one-shot success toast (cleared on admin_footer).
		Config::update( 'onboarding_popup_shown', true );
		Config::update( 'onboarding_complete_toast', Config::ONBOARDING_TOAST_TRIAL );

		// Post/Redirect/Get: the cloud app is instantiated early in the plugin
		// bootstrap, so the current request would still render the local
		// dashboard. A fresh request picks up the activated state, renders the
		// trial dashboard with the toast, and drops the one-time URL params.
		wp_safe_redirect( self::dashboard_return_url( 'dashboard' ) );
		exit;
	}

	/**
	 * @param string $context Raw context.
	 * @return string onboarding|dashboard
	 */
	private static function normalize_context( $context ) {
		$context = sanitize_key( $context );
		if ( 'onboarding' === $context ) {
			return 'onboarding';
		}

		return 'dashboard';
	}
}
