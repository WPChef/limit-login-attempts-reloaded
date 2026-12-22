<?php

namespace LLAR\Core\MfaFlow;

use LLAR\Core\CloudAclService;
use LLAR\Core\Config;
use LLAR\Core\Helpers;
use LLAR\Core\IpAddressResolver;
use LLAR\Core\LimitLoginAttempts;
use LLAR\Core\LocalLockoutManager;
use LLAR\Core\LoginIdentityHelper;
use LLAR\Core\MfaConstants;
use LLAR\Core\Mfa\MfaUrl;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * MFA login handshake redirect after password verification (wp-login flow).
 *
 * Contract: when MFA is required for the authenticated user, the login may
 * proceed ONLY after the verification step positively succeeds (redirect to
 * the MFA app), except for one deliberate trade-off: while the MFA service
 * itself is unavailable (transport error, 429/5xx, unusable 2xx body) 2FA is
 * disabled for a short window instead of locking every protected account out
 * of the site. Refusals: non-browser auth route (XML-RPC), rate limit,
 * provider missing, a payload that cannot be serialised (attacker-influenced)
 * and a request rejected by the service (4xx) return a WP_Error.
 */
class MfaFlowLoginHandler {

	/**
	 * @var bool
	 */
	private static $mfa_flow_handshake_attempted = false;

	/**
	 * @var IpAddressResolver
	 */
	private $ip_resolver;

	/**
	 * @var LocalLockoutManager
	 */
	private $local_lockout;

	/**
	 * @var CloudAclService
	 */
	private $cloud_acl;

	/**
	 * @param IpAddressResolver   $ip_resolver   Client IP resolver.
	 * @param LocalLockoutManager $local_lockout Local allowlist/denylist and lockout state.
	 * @param CloudAclService     $cloud_acl     Cloud ACL service.
	 */
	public function __construct( IpAddressResolver $ip_resolver, LocalLockoutManager $local_lockout, CloudAclService $cloud_acl ) {
		$this->ip_resolver   = $ip_resolver;
		$this->local_lockout = $local_lockout;
		$this->cloud_acl     = $cloud_acl;
	}

	/**
	 * Reset per-request MFA handshake guard.
	 *
	 * @return void
	 */
	public static function reset_handshake_guard() {
		self::$mfa_flow_handshake_attempted = false;
	}

	/**
	 * Whether the current login attempt is an XHR / admin-ajax request.
	 *
	 * Third-party forms (e.g. Download Manager [wpdm_login_form]) post via
	 * jQuery ajaxSubmit with X-Requested-With: XMLHttpRequest. A bare 302 to
	 * the MFA app never reaches the main frame — the form shows a blank error
	 * or reloads. Detect AJAX so redirect_to_url can return JSON instead.
	 *
	 * @return bool
	 */
	private static function is_ajax_request() {
		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
			return true;
		}
		$xrw = isset( $_SERVER['HTTP_X_REQUESTED_WITH'] )
			? strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_REQUESTED_WITH'] ) ) )
			: '';

		return 'xmlhttprequest' === $xrw;
	}

	/**
	 * Redirect browser to MFA app URL.
	 *
	 * For AJAX logins emit JSON with llar_mfa_redirect (consumed by
	 * assets/js/mfa-ajax-redirect.js) instead of a Location header the XHR
	 * would swallow.
	 *
	 * @param string $url Redirect URL.
	 * @return void
	 */
	public static function redirect_to_url( $url ) {
		while ( ob_get_level() ) {
			ob_end_clean();
		}

		$url = esc_url_raw( $url );
		$url_parts = wp_parse_url( $url );
		if ( ! is_array( $url_parts )
			|| empty( $url_parts['scheme'] )
			|| empty( $url_parts['host'] )
			|| ! in_array( strtolower( $url_parts['scheme'] ), array( 'http', 'https' ), true )
			|| ! empty( $url_parts['user'] )
			|| ! empty( $url_parts['pass'] ) ) {
			$url = '';
		}
		if ( '' === $url ) {
			$url = wp_login_url();
		}
		if ( self::is_ajax_request() && $url ) {
			if ( ! headers_sent() ) {
				status_header( 200 );
				header( 'Content-Type: application/json; charset=' . get_option( 'blog_charset', 'UTF-8' ) );
				nocache_headers();
			}
			echo wp_json_encode(
				array(
					'success'           => false,
					'message'           => __( 'Two-factor verification is required. Redirecting…', 'limit-login-attempts-reloaded' ),
					'llar_mfa_redirect' => $url,
				)
			);
			exit;
		}

		if ( ! headers_sent() ) {
			header( 'Location: ' . $url, true, 302 );
			exit;
		}
		echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta http-equiv="refresh" content="0;url=' . esc_attr( $url ) . '"><title>Redirect</title></head><body><p><a href="' . esc_url( $url ) . '">Continue to verification</a></p><script>window.location.replace("' . esc_js( $url ) . '");</script></body></html>';
		exit;
	}

	/**
	 * Error for a login that must be refused because the second factor could
	 * not be positively completed.
	 *
	 * @param string $code WP_Error code.
	 * @return WP_Error
	 */
	/**
	 * Neutral user-facing copy for a refused second factor. It only ever
	 * reaches a user whose password was already verified, so it must not be
	 * rewritten into a password error by the login error presenter.
	 *
	 * @return string
	 */
	public static function refusal_message() {
		return __( '<strong>ERROR</strong>: Two-factor verification is required for this account and could not be completed. Please try again.', 'limit-login-attempts-reloaded' );
	}

	private function mfa_refusal_error( $code ) {
		return new WP_Error( $code, self::refusal_message() );
	}

	/**
	 * @param string        $username             Login identifier for the 2FA decision (canonical user_login when the password was verified).
	 * @param bool          $is_pre_authenticated Password verified.
	 * @param \WP_User|null $authenticated_user   Authenticated user when known.
	 * @param string|null   $submitted_login      Submitted login string for the literal allowlist check; falls back to $username on form-less routes (XML-RPC).
	 * @return WP_Error|null WP_Error when the login must be refused (MFA required
	 *                       but the verification step did not positively succeed,
	 *                       or a protected account authenticating over a
	 *                       non-interactive route such as XML-RPC — also during
	 *                       a provider outage); null when MFA is not required,
	 *                       or when it was temporarily disabled (rescue, or the
	 *                       service being down on interactive routes).
	 */
	public function try_mfa_flow_redirect( $username, $is_pre_authenticated = false, $authenticated_user = null, $submitted_login = null ) {
		// CRITICAL: never fetch or disclose any user info unless password was verified.
		if ( ! $is_pre_authenticated ) {
			return null;
		}
		$ip = $this->ip_resolver->get_address();

		if ( $this->is_mfa_exempt( $authenticated_user, $username, $submitted_login ) ) {
			return null;
		}

		$user = null;
		if ( is_a( $authenticated_user, 'WP_User' ) ) {
			$user = $authenticated_user;
		} elseif ( is_string( $username ) && '' !== $username ) {
			$user = get_user_by( 'login', $username );
			if ( ! $user && function_exists( 'is_email' ) && is_email( $username ) ) {
				$user = get_user_by( 'email', $username );
			}
		}

		$policy                   = $this->resolve_mfa_policy( $user );
		$matched_mfa_role         = $policy['matched_mfa_role'];
		$should_trigger_mfa       = $policy['should_trigger_mfa'];
		$mfa_temporarily_disabled = $policy['temporarily_disabled'];

		// The verification flow is interactive (redirect to the MFA app): it can
		// never complete on a non-browser authentication route such as XML-RPC.
		// A protected account must be refused there, not granted a session. The
		// refusal must also hold during a provider outage: the 60s availability
		// window applies to interactive routes only and must not reopen
		// password-only XML-RPC sessions. A deliberate rescue disable stores a
		// different transient value, so it still lifts the refusal.
		if ( $this->is_required_on_non_interactive_route( $policy )
			&& defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
			// The app-password probe on the authenticate chain rewrites this
			// error into incorrect_password before wp_login_failed fires, so
			// mark the refused identity to keep it out of the lockout. Mark both
			// aliases: the canonical login and the raw submitted identifier.
			LocalLockoutManager::mark_refusal_in_request( array( $username, $submitted_login ) );

			return new WP_Error(
				'llar_mfa_xmlrpc_required',
				__( '<strong>ERROR</strong>: Two-factor verification is required for this account and cannot be completed over XML-RPC.', 'limit-login-attempts-reloaded' )
			);
		}

		if ( ! $should_trigger_mfa ) {
			return null;
		}

		if ( self::$mfa_flow_handshake_attempted ) {
			return $this->mfa_refusal_error( 'llar_mfa_unavailable' );
		}

		$provider_id = defined( 'LLA_MFA_PROVIDER' ) ? LLA_MFA_PROVIDER : 'llar';
		$provider    = MfaProviderRegistry::get( $provider_id );
		if ( ! $provider ) {
			return $this->mfa_refusal_error( 'llar_mfa_unavailable' );
		}

		$rate_key = 'llar_mfa_flow_handshake_' . md5( $ip . ( defined( 'AUTH_SALT' ) ? AUTH_SALT : 'llar' ) );
		$rate     = get_transient( $rate_key );
		$period   = defined( 'LLA_MFA_FLOW_HANDSHAKE_RATE_LIMIT_PERIOD' ) ? (int) LLA_MFA_FLOW_HANDSHAKE_RATE_LIMIT_PERIOD : 60;
		$max      = defined( 'LLA_MFA_FLOW_HANDSHAKE_RATE_LIMIT_MAX' ) ? (int) LLA_MFA_FLOW_HANDSHAKE_RATE_LIMIT_MAX : 5;

		if ( is_array( $rate ) && isset( $rate['t'], $rate['c'] ) ) {
			if ( time() - (int) $rate['t'] >= $period ) {
				$rate = array(
					'c' => 0,
					't' => time(),
				);
			}
		} else {
			$rate = array(
				'c' => 0,
				't' => time(),
			);
		}

		$rate_ok = ( (int) $rate['c'] < $max );
		if ( ! $rate_ok ) {
			$rate['c'] = (int) $rate['c'] + 1;
			set_transient( $rate_key, $rate, $period );
			return $this->mfa_refusal_error( 'llar_mfa_rate_limited' );
		}

		self::$mfa_flow_handshake_attempted = true;
		// Prefer the MFA role that actually matched (may be from another site).
		$user_group = is_string( $matched_mfa_role ) ? $matched_mfa_role : '';
		if ( '' === $user_group && $user && ! empty( $user->roles ) && is_array( $user->roles ) ) {
			$user_group = (string) reset( $user->roles );
		}
		// Roleless privileged accounts (multisite super admin, or caps without a
		// role) reach MFA with an empty role list. The handshake still needs a
		// group label — use administrator, matching the privileged coverage that
		// pulled them under MFA. Guard on $user so an unknown login never gets
		// a fake administrator label.
		if ( '' === $user_group && $user ) {
			$user_group = 'administrator';
		}
		// WP login uses redirect_to; WooCommerce (checkout/global form) uses redirect.
		// is_string() guards: query arrays (redirect[]=x) must never reach esc_url_raw()
		// (ltrim() TypeError on PHP 8 = HTTP 500 on the login form).
		$redirect_to = ( isset( $_REQUEST['redirect_to'] ) && is_string( $_REQUEST['redirect_to'] ) ) ? esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ) : '';
		if ( '' === $redirect_to && isset( $_REQUEST['redirect'] ) && is_string( $_REQUEST['redirect'] ) ) {
			$redirect_to = esc_url_raw( wp_unslash( $_REQUEST['redirect'] ) );
		}
		// Same public base as send_email_url (siteurl or home when Host matches).
		$current_login_url = MfaUrl::request_login_url( Helpers::get_request_uri() );
		// Classic /my-account/ form often has no redirect field; WC then uses referer.
		// After MFA the referer is the MFA app, so persist the login page as destination.
		// WooCommerce contexts only: wp_authenticate_user fires for every wp_signon()
		// call, so capturing the current page for xmlrpc/admin-ajax/REST/custom
		// endpoints would send the user to a dead page after a successful MFA.
		if ( '' === $redirect_to && $this->is_woocommerce_login_request() ) {
			$redirect_to = $current_login_url;
		}
		$cancel_url = add_query_arg( 'llar_mfa_cancelled', '1', wp_login_url() );
		$login_url  = add_query_arg( 'llar_mfa', '1', $current_login_url );
		if ( '' !== $redirect_to ) {
			$login_url = add_query_arg( 'redirect_to', $redirect_to, $login_url );
		}
		$payload = array(
			'user_ip'              => \LLAR\Core\Helpers::get_all_ips(),
			'login_url'            => $login_url,
			'user_group'           => $user_group,
			'is_pre_authenticated' => (bool) $is_pre_authenticated,
		);
		if ( $user ) {
			$payload['user_id'] = (int) $user->ID;
			if ( ! empty( $user->user_email ) && is_string( $user->user_email ) ) {
				$payload['user_email'] = \LLAR\Core\Helpers::obfuscate_email( $user->user_email );
			}
		}

		$result             = $provider->handshake( $payload );
		$has_token          = ! empty( $result['data']['token'] );
		$has_secret         = ! empty( $result['data']['secret'] );
		$redirect_url_value = isset( $result['data']['redirect_url'] ) ? $result['data']['redirect_url'] : ( isset( $result['data']['redirectUrl'] ) ? $result['data']['redirectUrl'] : '' );
		$has_redirect       = ! empty( $redirect_url_value );

		if ( $result['success'] && $has_token && $has_secret && $has_redirect ) {
			$store = new SessionStore();
			$token = (string) $result['data']['token'];
			if ( ! $store->save_send_email_secret( $token, (string) $result['data']['secret'] ) ) {
				MfaFlowDebug::persist_failed( 'send_secret', $token );
			}
			$state            = wp_generate_password( 32, false, false );
			$remember_me      = ! empty( $_REQUEST['rememberme'] );
			$session_username = ( $user && ! empty( $user->user_login ) ) ? $user->user_login : $username;
			if ( ! $store->save_session(
				$token,
				$result['data']['secret'],
				$session_username,
				$user ? (int) $user->ID : 0,
				$redirect_to,
				$cancel_url,
				$provider_id,
				$is_pre_authenticated,
				$remember_me
			) ) {
				MfaFlowDebug::persist_failed( 'session', $token );
			}
			$store->save_callback_state( $state, $token );
			SessionStore::set_state_cookie( $state );
			$mfa_redirect_url = $redirect_url_value;
			if ( $mfa_redirect_url ) {
				self::redirect_to_url( $mfa_redirect_url );
			}
		}

		$rate['c'] = (int) $rate['c'] + 1;
		set_transient( $rate_key, $rate, $period );

		// A payload that cannot be serialised is reachable through request-derived
		// fields, so this path must never fall back to a password-only session:
		// it is the #342 bypass. A missing or non-absolute API base URL is a
		// misconfiguration: refusing (and showing the settings notice) is safer
		// than silently disabling 2FA through repeated availability windows.
		$error_code = isset( $result['error_code'] ) ? (string) $result['error_code'] : '';
		if ( \LLAR\Core\Http\Http::ERROR_PAYLOAD_ENCODING === $error_code
			|| MfaApiClient::ERROR_NOT_CONFIGURED === $error_code ) {
			return $this->mfa_refusal_error( 'llar_mfa_unavailable' );
		}

		$status = isset( $result['status'] ) ? (int) $result['status'] : 0;

		// Service unavailable: transport error (0), rate limited by the provider
		// (429) or provider error (5xx). Disabling 2FA for a short window is the
		// pre-existing availability trade-off — an MFA provider outage must not
		// lock protected accounts out of the site; XML-RPC stays refused inside
		// the window (see the guard above), and sites that need strict 2FA can
		// opt into fail-closed below. A 200 that reaches this point carries no
		// usable handshake (invalid body or incomplete payload): it is refused
		// below instead of opening an availability window.
		if ( 0 === $status || 429 === $status || $status >= 500 ) {
			// Sites that must never trade 2FA for availability can opt in via
			// define( 'LLA_MFA_OUTAGE_FAIL_CLOSED', true ) or the filter below.
			// FILTER_VALIDATE_BOOLEAN on both: a literal 'false'/'0'/'off'
			// string must not enable the strict mode.
			$fail_closed = defined( 'LLA_MFA_OUTAGE_FAIL_CLOSED' )
				? filter_var( LLA_MFA_OUTAGE_FAIL_CLOSED, FILTER_VALIDATE_BOOLEAN )
				: false;
			$fail_closed = filter_var( apply_filters( 'llar_mfa_outage_fail_closed', $fail_closed ), FILTER_VALIDATE_BOOLEAN );
			if ( $fail_closed ) {
				return $this->mfa_refusal_error( 'llar_mfa_unavailable' );
			}

			if ( ! $mfa_temporarily_disabled && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
				// Audit trail for the availability trade-off: logged when the
				// window opens, not on TTL refreshes (concurrent first requests
				// may each log it once), and only when the site enabled debug
				// logging.
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- gated by WP_DEBUG_LOG.
				error_log( 'LLAR: MFA provider handshake failed (status ' . $status . ') - 2FA temporarily disabled for 60 seconds' );
			}
			set_transient( MfaConstants::TRANSIENT_MFA_DISABLED, MfaConstants::TRANSIENT_VALUE_API_UNREACHABLE, 60 );
			return null;
		}

		// The service answered but did not complete the handshake (200 with an
		// unusable body or an incomplete payload, any other 4xx): treat as a
		// hard failure rather than a reason to let the login through.
		return $this->mfa_refusal_error( 'llar_mfa_unavailable' );
	}

	/**
	 * Collect the MFA role match and manage_options status in one network walk.
	 *
	 * Reads active-site capability usermeta and role definitions directly.
	 * This avoids switch_to_blog(), skips deleted/archived/spam sites, and
	 * stops as soon as both answers are known.
	 *
	 * @param \WP_User $user      Authenticated user.
	 * @param array    $mfa_roles Roles selected for 2FA.
	 * @return array{matched_role:?string,has_manage_options:bool}
	 */
	private function get_mfa_role_context( $user, array $mfa_roles ) {
		$mfa_lookup = array();
		foreach ( $mfa_roles as $role_key ) {
			$mfa_lookup[ (string) $role_key ] = true;
		}
		$context = array(
			'matched_role'       => null,
			'has_manage_options' => false,
		);

		if ( ! empty( $user->roles ) && is_array( $user->roles ) ) {
			foreach ( $user->roles as $role ) {
				$role = (string) $role;
				if ( isset( $mfa_lookup[ $role ] ) ) {
					$context['matched_role'] = $role;
				}
			}
		}
		$context['has_manage_options'] = user_can( $user, 'manage_options' );

		if ( ! is_multisite() || $context['matched_role'] ) {
			return $context;
		}

		$blogs = get_blogs_of_user( (int) $user->ID, false );
		if ( empty( $blogs ) ) {
			return $context;
		}

		global $wpdb;
		$current_blog_id = get_current_blog_id();
		foreach ( $blogs as $blog ) {
			$blog_id = isset( $blog->userblog_id ) ? (int) $blog->userblog_id : 0;
			if ( $blog_id < 1 || $blog_id === $current_blog_id ) {
				continue;
			}
			$caps = get_user_meta( (int) $user->ID, $wpdb->get_blog_prefix( $blog_id ) . 'capabilities', true );
			if ( ! is_array( $caps ) ) {
				continue;
			}
			$roles_option = maybe_unserialize(
				$wpdb->get_var(
					$wpdb->prepare(
						// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from the validated numeric blog ID.
						'SELECT option_value FROM ' . $wpdb->get_blog_prefix( $blog_id ) . 'options WHERE option_name = %s',
						$wpdb->get_blog_prefix( $blog_id ) . 'user_roles'
					)
				)
			);
			foreach ( $caps as $key => $granted ) {
				if ( ! $granted ) {
					continue;
				}
				$key = (string) $key;
				if ( isset( $mfa_lookup[ $key ] ) && null === $context['matched_role'] ) {
					$context['matched_role'] = $key;
				}
				if ( 'manage_options' === $key ) {
					$context['has_manage_options'] = true;
				}
				if ( is_array( $roles_option ) && isset( $roles_option[ $key ]['capabilities']['manage_options'] )
					&& $roles_option[ $key ]['capabilities']['manage_options'] ) {
					$context['has_manage_options'] = true;
				}
			}
			if ( $context['matched_role'] && $context['has_manage_options'] ) {
				break;
			}
		}

		return $context;
	}

	/**
	 * Whether an excluded account must still complete 2FA: network super admin,
	 * or an account that holds manage_options on the current site or (multisite)
	 * any active site membership — including a direct capability grant beside
	 * a non-MFA role.
	 *
	 * @param \WP_User $user      Authenticated user.
	 * @param bool     $covers_privileged_roles Whether MFA covers a privileged role.
	 * @param bool     $has_manage_options Whether manage_options is granted.
	 * @return bool
	 */
	private function is_privileged_account_without_matching_role( $user, $covers_privileged_roles, $has_manage_options = false ) {
		if ( ! $covers_privileged_roles ) {
			return false;
		}

		if ( is_multisite() && is_super_admin( (int) $user->ID ) ) {
			return true;
		}

		return (bool) $has_manage_options;
	}

	/**
	 * True when the 2FA role list includes a privileged role (administrator or
	 * any role that carries manage_options).
	 *
	 * @param array $mfa_roles Roles selected for 2FA.
	 * @return bool
	 */
	private function mfa_roles_cover_privileged_accounts( array $mfa_roles ) {
		foreach ( $mfa_roles as $role_key ) {
			if ( 'administrator' === (string) $role_key ) {
				return true;
			}
			$role = get_role( (string) $role_key );
			if ( $role && ! empty( $role->capabilities['manage_options'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the current request is a WooCommerce login form submission.
	 *
	 * WC calls wp_signon() only after verifying the woocommerce-login-nonce
	 * field (WC_Form_Handler::process_login), and every WC login form template
	 * posts it — so its presence is a necessary and sufficient marker of a WC
	 * login context. wp_authenticate_user also fires for non-HTML channels
	 * (xmlrpc/admin-ajax/REST/custom endpoints) that must not be captured as
	 * MFA destinations. Marker check only: the nonce itself was already
	 * verified by WC before wp_signon().
	 *
	 * @return bool
	 */
	private function is_woocommerce_login_request() {
		return isset( $_REQUEST['woocommerce-login-nonce'] );
	}

	/**
	 * Exemptions that skip the second factor on any route.
	 *
	 * The MFA skip binds the allow list to the account that gets the session, in
	 * two parts: (1) the list is matched literally against the submitted login
	 * string — a username entry must not become an account-wide bypass when
	 * logging in with the account email; (2) the submitted string must belong to
	 * the authenticated account, so a spoofed username param on a third-party
	 * login form cannot match the allow list. The ownership check compares
	 * against the account's own identifiers only — it never resolves an email
	 * into a username to match the list. $submitted_login carries the raw string
	 * captured from the authenticate filter, which covers form-less routes
	 * (XML-RPC, REST) as well; the canonical $username fallback only fires on
	 * routes that never went through an authenticate filter at all.
	 *
	 * @param \WP_User|null $authenticated_user Authenticated user when known.
	 * @param string        $username           Canonical login identifier.
	 * @param string|null   $submitted_login    Raw submitted login string, when available.
	 * @return bool
	 */
	private function is_mfa_exempt( $authenticated_user, $username, $submitted_login = null ) {
		$ip = $this->ip_resolver->get_address();

		$allowlist_login = ( null === $submitted_login || '' === $submitted_login ) ? $username : $submitted_login;

		$identity_login = ( is_a( $authenticated_user, 'WP_User' ) && ! empty( $authenticated_user->user_login ) ) ? $authenticated_user->user_login : '';
		$identity_owned = LoginIdentityHelper::submitted_login_belongs_to_user( $allowlist_login, $authenticated_user );
		$identity_username = ( '' !== $identity_login ) ? $identity_login : $username;

		if ( $this->ip_resolver->is_ip_whitelisted( $ip ) || ( $identity_owned && $this->local_lockout->is_local_allowlisted_username( $allowlist_login ) ) ) {
			return true;
		}

		if ( LimitLoginAttempts::$cloud_app ) {
			$acl_response = $this->cloud_acl->get_auth_acl_response( $identity_username );
			if ( is_array( $acl_response ) && ! empty( $acl_response['result'] ) && 'pass' === $acl_response['result'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Resolve the MFA policy for a user: which role matched, and whether the
	 * policy applies — with the interactive relief (rescue, outage) and without
	 * it (routes that can never complete the verification flow).
	 *
	 * @param \WP_User|null $user User, when known.
	 * @return array{matched_mfa_role:string|null,mfa_required_by_config:bool,should_trigger_mfa:bool,temporarily_disabled:bool,outage_window:bool}
	 */
	private function resolve_mfa_policy( $user ) {
		$disable_transient        = get_transient( MfaConstants::TRANSIENT_MFA_DISABLED );
		$mfa_outage_window        = is_string( $disable_transient ) && MfaConstants::TRANSIENT_VALUE_API_UNREACHABLE === $disable_transient;
		$mfa_temporarily_disabled = false !== $disable_transient;
		$mfa_enabled              = (bool) Config::get( 'mfa_enabled' ) && ! $mfa_temporarily_disabled;

		$mfa_roles          = Config::get( 'mfa_roles', array() );
		$mfa_roles          = is_array( $mfa_roles ) ? $mfa_roles : array();
		$has_mfa_groups     = ! empty( $mfa_roles );
		$mfa_enabled_config = (bool) Config::get( 'mfa_enabled' );
		// Multisite: auth cookie is network-wide, so MFA role matching must
		// include roles from other sites - but only when 2FA is actually on.
		// Skip the network walk entirely when MFA is disabled or roles are empty.
		$matched_mfa_role        = null;
		$has_manage_options      = false;
		$covers_privileged_roles = $this->mfa_roles_cover_privileged_accounts( $mfa_roles );
		$privileged_super_admin  = $user && is_multisite() && is_super_admin( (int) $user->ID )
			&& $covers_privileged_roles;
		if ( $user && $mfa_enabled_config && $has_mfa_groups && ! $privileged_super_admin ) {
			$role_context       = $this->get_mfa_role_context( $user, $mfa_roles );
			$matched_mfa_role   = $role_context['matched_role'];
			$has_manage_options = $role_context['has_manage_options'];
		}
		$user_excluded = $user && $has_mfa_groups && null === $matched_mfa_role;
		// Still fail closed for network super admins (and accounts with
		// manage_options outside the MFA role list) when 2FA covers a
		// privileged role.
		if ( $user_excluded && $this->is_privileged_account_without_matching_role( $user, $covers_privileged_roles, $has_manage_options ) ) {
			$user_excluded = false;
		}

		return array(
			'matched_mfa_role'       => $matched_mfa_role,
			'mfa_required_by_config' => $mfa_enabled_config && $has_mfa_groups && ! $user_excluded,
			'should_trigger_mfa'     => $mfa_enabled && $has_mfa_groups && ! $user_excluded,
			'temporarily_disabled'   => $mfa_temporarily_disabled,
			'outage_window'          => $mfa_outage_window,
		);
	}

	/**
	 * Whether the 2FA policy requires the second factor on a route that cannot
	 * complete the verification flow (Application Passwords).
	 *
	 * Same exemptions and the same config decision as try_mfa_flow_redirect():
	 * the interactive availability window does not reopen the route, while a
	 * deliberate rescue disable does.
	 *
	 * Allowlist matching on this route is literal on the SUBMITTED identifier
	 * only (login or email exactly as the client typed it): an allowlist entry
	 * for the account email does not exempt an Application Password request
	 * submitted under the login, and vice versa. Same policy as the
	 * interactive hooks, but API clients must not rely on canonical-name
	 * resolution here.
	 *
	 * @param \WP_User|null $user          Authenticated user (Application Passwords: owner of the matched password).
	 * @param string|null   $submitted_login Identifier the client submitted
	 *                                       (Application Passwords: PHP_AUTH_USER,
	 *                                       login or email). Allowlist matching is
	 *                                       literal on it, as interactively.
	 * @return bool
	 */
	public function is_mfa_required_for_user( $user, $submitted_login = null ) {
		if ( ! is_a( $user, 'WP_User' ) ) {
			return false;
		}

		if ( $this->is_mfa_exempt( $user, $user->user_login, $submitted_login ) ) {
			return false;
		}

		$policy = $this->resolve_mfa_policy( $user );

		return $this->is_required_on_non_interactive_route( $policy );
	}

	/**
	 * Whether the resolved policy demands the second factor on a route that
	 * cannot complete the verification flow (XML-RPC, Application Passwords):
	 * the interactive availability window does not reopen such routes, while a
	 * deliberate rescue disable does.
	 *
	 * @param array $policy Result of resolve_mfa_policy().
	 * @return bool
	 */
	private function is_required_on_non_interactive_route( array $policy ) {
		return $policy['mfa_required_by_config'] && ( ! $policy['temporarily_disabled'] || $policy['outage_window'] );
	}
}
