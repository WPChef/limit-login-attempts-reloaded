<?php

namespace LLAR\Core;

use Exception;
use LLAR\Core\MfaConstants;
use LLAR\Core\MfaFlow\MfaFlowLoginHandler;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WordPress authenticate filter chain (ACL, blacklist, late lockout).
 */
class LoginAuthenticationHandler {

	/**
	 * @temporary WP 7.0 compat auth failure codes.
	 * @return array
	 */
	public static function auth_failure_codes() {
		return array( 'invalid_username', 'invalid_email', 'incorrect_password', 'authentication_failed' );
	}

	/** @var LimitLoginAttempts */
	private $plugin;

	/** @var CloudAclService */
	private $cloud_acl;

	/** @var LocalLockoutManager */
	private $local_lockout;

	/** @var IpAddressResolver */
	private $ip_resolver;

	/** @var MfaFlowLoginHandler */
	private $mfa_flow;

	/** @var LoginErrorPresenter */
	private $error_presenter;

	/**
	 * Raw login string submitted to the authenticate filter. Form-less routes
	 * (XML-RPC, REST, application passwords) never populate $_REQUEST['log'],
	 * but the authenticate filter always receives the submitted identifier —
	 * captured here at priority -9999 so later hooks (wp_authenticate_user)
	 * can run the literal allowlist check on the real submitted string.
	 *
	 * @var string
	 */
	private static $request_login = '';

	/**
	 * The raw login string submitted to the authenticate filter, when known.
	 *
	 * @return string
	 */
	public static function get_request_login() {
		return self::$request_login;
	}

	/**
	 * Reset per-request captured login (persistent runtimes).
	 *
	 * @return void
	 */
	public static function reset_request_login() {
		self::$request_login = '';
	}

	public function __construct(
		LimitLoginAttempts $plugin,
		CloudAclService $cloud_acl,
		LocalLockoutManager $local_lockout,
		IpAddressResolver $ip_resolver,
		MfaFlowLoginHandler $mfa_flow,
		LoginErrorPresenter $error_presenter
	) {
		$this->plugin = $plugin;
		$this->cloud_acl = $cloud_acl;
		$this->local_lockout = $local_lockout;
		$this->ip_resolver = $ip_resolver;
		$this->mfa_flow = $mfa_flow;
		$this->error_presenter = $error_presenter;
	}

	private function check_login_blocked( $username, $password, &$error_message ) {
		if ( empty( $username ) || empty( $password ) ) {
			return false;
		}

		if ( LimitLoginAttempts::$cloud_app && $response = $this->cloud_acl->get_auth_acl_response( $username ) ) {
			if ( 'deny' === $response['result'] ) {
				$time_left = ! empty( $response['time_left'] ) ? (int) $response['time_left'] : 0;
				$error_message = $this->error_presenter->build_lockout_error_message( $time_left );

				LimitLoginAttempts::$cloud_app->add_error( $error_message );
				$this->log_security_event( 'cloud_acl_deny', $username, $this->ip_resolver->get_address(), array( 'time_left' => $time_left ) );
				LoginFlowTransientStore::ensure_token();
				LoginFlowTransientStore::merge(
					array(
						'errors_in_early_hook'           => true,
						'llar_early_hook_error_message' => $error_message,
						'login_attempts_left'            => null,
					)
				);
				$this->plugin->all_errors_array['early_hook_errors'] = $error_message;

				if ( defined('XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
					header('HTTP/1.0 403 Forbidden' );
					exit;
				}

				$this->detach_error_message_fixup();
				remove_filter( 'wp_login_failed', array( $this->plugin, 'limit_login_failed' ) );
				remove_filter( 'wp_authenticate_user', array( $this->plugin, 'wp_authenticate_user' ), 99999 );

				return true;
			}

			// Cloud ACL allowed the login — in cloud mode the local blacklist is failover only.
			return false;
		}

		$ip = $this->ip_resolver->get_address();
		if ( $this->local_lockout->is_login_allowlisted( $username ) ) {
			return false;
		}

		if ( $this->local_lockout->is_local_blacklisted_username( $username ) || $this->ip_resolver->is_ip_blacklisted( $ip ) ) {
			$error_message = $this->error_presenter->build_lockout_error_message();
				$this->log_security_event( 'local_blacklist_block', $username, $ip );
			LoginFlowTransientStore::ensure_token();
			LoginFlowTransientStore::merge(
				array(
					'errors_in_early_hook' => true,
					'login_attempts_left'  => null,
				)
			);
			$this->plugin->all_errors_array['early_hook_errors'] = $error_message;

			$this->detach_error_message_fixup();
			remove_filter( 'wp_login_failed', array( $this->plugin, 'limit_login_failed' ) );
			remove_filter( 'wp_authenticate_user', array( $this->plugin, 'wp_authenticate_user' ), 99999 );

			if ( defined('XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
				header('HTTP/1.0 403 Forbidden' );
				exit;
			}

			return true;
		}

		return false;
	}

	/**
	 * Create standardized lockout WP_Error.
	 *
	 * @param string $error_message
	 * @return WP_Error
	 */
	private function create_username_blacklisted_error( $error_message ) {
		return new WP_Error( 'username_blacklisted', $error_message );
	}

	/**
	 * Detach fixup_error_messages() for the rest of the request.
	 *
	 * It (hooked on login_errors) masks whatever LLAR already produced, so every
	 * definitive verdict — denylist block, allowlist pass, recorded lockout —
	 * detaches it. remove_filter() is idempotent.
	 *
	 * @return void
	 */
	private function detach_error_message_fixup() {
		remove_filter( 'login_errors', array( $this->plugin, 'fixup_error_messages' ) );
	}

	private function log_security_event( $event_type, $username, $ip, $details = array() ) {
		if ( ! defined( 'WP_DEBUG_LOG' ) || ! WP_DEBUG_LOG ) {
			return;
		}

		error_log(
			'[LLAR Security] ' . wp_json_encode(
				array(
					'event'    => $event_type,
					'username' => $this->mask_username_for_log( $username ),
					'ip'       => $this->mask_ip_for_log( $ip ),
					'gateway'  => Helpers::detect_gateway(),
					'details'  => $this->sanitize_security_log_details( $details ),
				)
			)
		);
	}

	/**
	 * Allow only non-sensitive detail keys in security logs.
	 *
	 * @param array $details Raw details.
	 * @return array
	 */
	private function sanitize_security_log_details( $details ) {
		if ( empty( $details ) || ! is_array( $details ) ) {
			return array();
		}

		$allowed = apply_filters(
			'llar_security_log_detail_keys',
			array( 'time_left', 'attempts', 'reason', 'window' )
		);
		if ( ! is_array( $allowed ) ) {
			$allowed = array( 'time_left', 'attempts', 'reason', 'window' );
		}

		$safe = array();
		foreach ( $details as $key => $value ) {
			if ( in_array( (string) $key, $allowed, true ) ) {
				$safe[ $key ] = $value;
			}
		}

		return $safe;
	}

	/**
	 * Mask username in logs to reduce sensitive data exposure.
	 *
	 * @param string $username
	 * @return string
	 */
	private function mask_username_for_log( $username ) {
		$username = (string) $username;
		$length = strlen( $username );
		if ( $length <= 0 ) {
			return '';
		}
		if ( $length <= 2 ) {
			return str_repeat( '*', $length );
		}

		return substr( $username, 0, 2 ) . str_repeat( '*', $length - 2 );
	}

	/**
	 * Reduce IP precision in debug logs (privacy).
	 *
	 * @param string $ip
	 * @return string
	 */
	private function mask_ip_for_log( $ip ) {
		$ip = (string) $ip;
		if ( '' === $ip ) {
			return '';
		}

		// Same unmapping as rate-limit keys (::ffff:/compatible → IPv4).
		$normalized = Helpers::normalize_ip_for_rate_limit( $ip );

		if ( filter_var( $normalized, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return preg_replace( '/\.\d+$/', '.0', $normalized );
		}

		if ( filter_var( $normalized, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			if ( '::1' === $normalized ) {
				return '::1';
			}
			// Privacy: never log finer than /64, even if rate-limit prefix is larger.
			$prefix    = min( 64, Helpers::ipv6_rate_limit_prefix() );
			$masked_ip = Helpers::ipv6_network_address( $normalized, $prefix );
			if ( false !== $masked_ip ) {
				return $masked_ip . '/' . $prefix;
			}
		}

		if ( function_exists( 'wp_hash' ) ) {
			return wp_hash( $ip );
		}

		return '***';
	}

	public function authenticate_filter( $user, $username, $password )
	{
		LoginFlowTransientStore::ensure_token();
		if ( ! is_wp_error( $user ) ) {
			LoginFlowTransientStore::merge( array( 'errors_in_early_hook' => false ) );
		}

		$error_message = '';
		if ( $this->check_login_blocked( $username, $password, $error_message ) ) {
			return $this->create_username_blacklisted_error( $error_message );
		}

		if ( ! empty( $username ) && ! empty( $password ) ) {
			$ip = $this->ip_resolver->get_address();

			if ( LimitLoginAttempts::$cloud_app && $response = $this->cloud_acl->get_auth_acl_response( $username ) ) {
				if ( 'pass' === $response['result'] ) {
					$this->detach_error_message_fixup();

					// @temporary WP 7.0 compat — on WP 7.0+ keep all hooks active; late safety net handles recording and lockout.
					// TODO: Remove after WP 7.1 release or when auth flow is stable.
					// On older WP, preserve original hook removal logic.
					if ( ! LimitLoginAttempts::is_wp_at_least( '7.0' ) ) {
						$mfa_effectively_enabled = Config::get( 'mfa_enabled' ) && ( false === get_transient( MfaConstants::TRANSIENT_MFA_DISABLED ) );
						if ( ! $mfa_effectively_enabled ) {
							remove_filter( 'wp_login_failed', array( $this->plugin, 'limit_login_failed' ) );
						}
						remove_filter( 'wp_authenticate_user', array( $this->plugin, 'wp_authenticate_user' ), 99999 );
					}
				}
			} else {

				$ip = $this->ip_resolver->get_address();

				// Check if username is blacklisted
				if (
					! $this->local_lockout->is_login_allowlisted( $username )
					&& ( $this->local_lockout->is_local_blacklisted_username( $username ) || $this->ip_resolver->is_ip_blacklisted( $ip ) )
				) {

					LoginFlowTransientStore::merge( array( 'login_attempts_left' => null ) );

					$this->detach_error_message_fixup();
					remove_filter( 'wp_login_failed', array( $this->plugin, 'limit_login_failed' ) );
					remove_filter( 'wp_authenticate_user', array( $this->plugin, 'wp_authenticate_user' ), 99999 );

					// Remove default WP authentication filters
					remove_filter( 'authenticate', 'wp_authenticate_username_password', 20 );
					remove_filter( 'authenticate', 'wp_authenticate_email_password', 20 );

					$user = new WP_Error();
					$err = __( '<strong>ERROR</strong>: Too many failed login attempts.', 'limit-login-attempts-reloaded' );

					$err = ! empty( $err ) ? '<span>' . $err . '</span>' : '';

					$user->add( 'username_blacklisted', $err );

					LoginFlowTransientStore::merge( array( 'errors_in_early_hook' => true ) );
					$this->plugin->all_errors_array['early_hook_errors'] = $err;

					if ( defined('XMLRPC_REQUEST') && XMLRPC_REQUEST ) {

						header('HTTP/1.0 403 Forbidden');
						exit;
					}

				} elseif ( $this->local_lockout->is_login_allowlisted( $username ) ) {
					// Recording self-mutes for allowlisted logins in
					// record_failed_login_attempt(); dropping wp_login_failed here
					// just avoids a needless cloud lockout_check call.
					remove_filter( 'wp_login_failed', array( $this->plugin, 'limit_login_failed' ) );
					$mfa_effectively_enabled = Config::get( 'mfa_enabled' ) && ( false === get_transient( MfaConstants::TRANSIENT_MFA_DISABLED ) );
					if ( ! $mfa_effectively_enabled ) {
						remove_filter( 'wp_authenticate_user', array( $this->plugin, 'wp_authenticate_user' ), 99999 );
					}
					$this->detach_error_message_fixup();

				} elseif ( LimitLoginAttempts::$cloud_app && LimitLoginAttempts::$cloud_app->last_response_code === 403 ) {
					add_action('wp_login', array( $this->plugin, 'cloud_app_null' ), 999);
				}
			}
		}

		return $user;
	}

	public function authenticate_guard_filter( $user, $username, $password ) {

		// Capture the raw submitted identifier before anything else: form-less
		// routes never expose it through $_REQUEST, and the literal allowlist
		// semantics need the submitted string, not the resolved user_login.
		self::$request_login = (string) $username;

		$error_message = '';
		if ( $this->check_login_blocked( $username, $password, $error_message ) ) {
			remove_filter( 'authenticate', 'wp_authenticate_username_password', 20 );
			remove_filter( 'authenticate', 'wp_authenticate_email_password', 20 );
			return $this->create_username_blacklisted_error( $error_message );
		}

		return $user;
	}

	public function authenticate_filter_errors_fix( $user, $username, $password )
	{
		if ( ! empty( $username ) && ! empty( $password ) ) {

			if ( is_wp_error( $user ) ) {

				// @temporary WP 7.0 compat — fallback recording for auth flows where wp_login_failed is unreliable.
				// TODO: Remove after WP 7.1 release or when auth flow is stable.
				if ( LimitLoginAttempts::is_wp_at_least( '7.0' ) ) {
					$error_codes = $user->get_error_codes();
					if (
						! LocalLockoutManager::is_failed_login_recorded_in_request()
						&& array_intersect( LoginAuthenticationHandler::auth_failure_codes(), $error_codes )
					) {
						$this->local_lockout->record_failed_login_attempt( $username );
					}
				}

				// BuddyPress errors
				if ( in_array('bp_account_not_activated', $user->get_error_codes() ) ) {

					$this->plugin->other_login_errors[] = $user->get_error_message('bp_account_not_activated');
				} elseif ( in_array('wfls_captcha_verify', $user->get_error_codes() ) ) { // Wordfence errors

					$this->plugin->other_login_errors[] = $user->get_error_message( 'wfls_captcha_verify' );
				}
			}

		}
		return $user;
	}

	public function authenticate_late_lockout_check( $user, $username, $password ) {
		if ( empty( $username ) || empty( $password ) ) {
			return $user;
		}

		// Successful auth already validated by earlier guards — do not override.
		if ( $user instanceof \WP_User ) {
			return $user;
		}

		if ( is_wp_error( $user ) ) {
			$error_codes = $user->get_error_codes();

			if (
				in_array( 'too_many_retries', $error_codes, true )
				|| in_array( 'username_blacklisted', $error_codes, true )
			) {
				return $user;
			}

			if ( ! LocalLockoutManager::is_failed_login_recorded_in_request() ) {
				if ( array_intersect( LoginAuthenticationHandler::auth_failure_codes(), $error_codes ) ) {
					$this->local_lockout->record_failed_login_attempt( $username );
				}
			}
		}

		if (
			! $this->local_lockout->is_login_allowlisted( $username )
			&& ! $this->local_lockout->is_limit_login_ok( $username )
		) {
			global $limit_login_my_error_shown;
			$limit_login_my_error_shown = true;

			$error = new WP_Error();
			$error->add( 'too_many_retries', $this->error_presenter->error_msg( $username ) );
			LoginFlowTransientStore::merge( array( 'errors_in_early_hook' => false ) );

			return $error;
		}

		return $user;
	}

	public function wp_authenticate_user( $user, $password )
	{
		// Prefer the raw string captured from the authenticate filter. Form-less
		// routes (XML-RPC, REST, application passwords) never populate
		// $_REQUEST['log']; when MFA keeps this hook attached, the literal
		// allowlist check must still see the submitted identifier or a locked
		// IP wrongly returns too_many_retries for an allowlisted login.
		$username = '';
		if ( '' !== self::$request_login ) {
			$username = sanitize_text_field( self::$request_login );
		} elseif ( isset( $_REQUEST['log'] ) ) {
			$username = sanitize_text_field( wp_unslash( $_REQUEST['log'] ) );
		}
		if ( '' === $username && $this->plugin->get_integration_manager() ) {
			$username = $this->plugin->get_integration_manager()->get_login_identifier();
		}
		if ( empty( $password ) && $this->plugin->get_integration_manager() ) {
			$integration_credentials = $this->plugin->get_integration_manager()->get_login_credentials();
			if ( is_array( $integration_credentials ) && ! empty( $integration_credentials['password'] ) ) {
				$password = $integration_credentials['password'];
			}
		}
		$ip       = $this->ip_resolver->get_address();
		$not_locked_out = $this->local_lockout->is_login_allowlisted( $username ) || $this->local_lockout->is_limit_login_ok( $username );

		if ( is_wp_error( $user ) ) {
			return $user;
		}

		// is_pre_authenticated must reflect actual password check: WP may pass valid $user by username before password is verified.
		$password_ok = false;
		if ( is_a( $user, 'WP_User' ) && ! empty( $password ) ) {
			$password_ok = wp_check_password( $password, $user->user_pass, $user->ID );
		}

		// If locked out, do not run MFA flow — return lockout error so blocked user cannot bypass via correct password + MFA.
		if ( ! $not_locked_out ) {
			$error = new WP_Error();
			global $limit_login_my_error_shown;
			$limit_login_my_error_shown = true;
			$error->add( 'too_many_retries', $this->error_presenter->error_msg( $username ) );
			LoginFlowTransientStore::merge( array( 'errors_in_early_hook' => false ) );
			return $error;
		}

		// Trigger MFA flow (for selected roles). Only treat as pre-authenticated if password was verified.
		// The 2FA decision must be made from the authenticated user object, not
		// from a login-form field: form-less password-auth routes (e.g. XML-RPC)
		// never supply the log parameter, and keying the trigger on it let them
		// skip the second factor entirely.
		$mfa_username = $username;
		if ( $password_ok && is_a( $user, 'WP_User' ) ) {
			$mfa_username = $user->user_login;
		}
		if ( $mfa_username !== '' ) {
			$auth_user_for_mfa = ( $password_ok && is_a( $user, 'WP_User' ) ) ? $user : null;
			// Allowlist runs on the raw submitted string (captured from the
			// authenticate filter), never on the canonical user_login.
			$submitted_login = '' !== self::$request_login ? self::$request_login : $username;
			$mfa_error       = $this->mfa_flow->try_mfa_flow_redirect( $mfa_username, $password_ok, $auth_user_for_mfa, $submitted_login );
			if ( is_wp_error( $mfa_error ) ) {
				global $limit_login_my_error_shown;
				$limit_login_my_error_shown = true;
				// The refusal reaches a user whose password was already
				// verified: publish the two-factor message through the
				// early-hook channel so fixup_error_messages() cannot
				// rewrite it into "incorrect username or password".
				LoginFlowTransientStore::merge(
					array(
						'errors_in_early_hook'          => false,
						'llar_early_hook_error_message' => $mfa_error->get_error_message(),
					)
				);

				return $mfa_error;
			}
		}

		// In cloud mode the local deny list is failover only: when the cloud ACL
		// answered with a non-deny result, the late hook must not enforce it
		// (mirrors the early hook in check_login_blocked()).
		$cloud_acl_allowed = false;
		if ( LimitLoginAttempts::$cloud_app ) {
			$cloud_acl_response = $this->cloud_acl->get_auth_acl_response( $username );
			if ( $cloud_acl_response && 'deny' !== $cloud_acl_response['result'] ) {
				$cloud_acl_allowed = true;
			}
		}

		// Enforce the deny list BEFORE the not-locked-out early return.
		// Allowlist always wins: skip the denylist for allowlisted logins/IPs,
		// mirroring the early authenticate hook logic.
		if (
			! $cloud_acl_allowed
			&& ! $this->local_lockout->is_login_allowlisted( $username )
			&& ( $this->local_lockout->is_local_blacklisted_username( $username ) || $this->ip_resolver->is_ip_blacklisted( $ip ) )
		) {

			$error = new WP_Error();

			global $limit_login_my_error_shown;
			$limit_login_my_error_shown = true;

			$err = $this->error_presenter->build_lockout_error_message();

			$error->add( 'username_blacklisted', $err );
			$this->plugin->all_errors_array['late_hook_errors'] = $err;

			// Prevent fixup_error_messages() from masking the deny-list error with a
			// generic "incorrect" message when the IP is not yet locked out.
			$this->detach_error_message_fixup();

			LoginFlowTransientStore::merge( array( 'errors_in_early_hook' => false ) );

			return $error;
		}

		// Reaching this point means the user is neither locked out nor deny-listed
		// ($not_locked_out above, denylist block above), so there is nothing left
		// to enforce. Allowlisted logins only need the recording hooks detached:
		// record_failed_login_attempt() would skip them anyway, but wp_login_failed
		// would make a needless cloud lockout_check call.
		if ( $this->local_lockout->is_login_allowlisted( $username ) ) {
			remove_filter( 'wp_login_failed', array( $this->plugin, 'limit_login_failed' ) );
			$this->detach_error_message_fixup();
		}

		return $user;
	}

	/**
	 * Action: refuse an Application Password for a 2FA-protected account.
	 *
	 * Application Passwords are authenticated by wp_authenticate_application_password(),
	 * which never runs the wp_authenticate_user filter: the 2FA decision has to be
	 * repeated here. Core fires this action after the password matched, hands over a
	 * WP_Error and fails the authentication if that error holds anything afterwards
	 * (four arguments, mutated in place; the return value is ignored, since WP 5.6).
	 *
	 * @param WP_Error $error Authentication error.
	 * @param \WP_User $user  User the Application Password belongs to.
	 * @return void
	 */
	public function wp_authenticate_application_password_errors( $error, $user ) {
		if ( ! is_wp_error( $error ) || $error->has_errors() ) {
			// Another plugin refused first: leave its verdict untouched.
			return;
		}

		// Core resolves the Application Password owner from the submitted
		// identifier (PHP_AUTH_USER on REST, the XML-RPC body credentials on
		// XML-RPC) by login OR email. The allowlist policy is literal on the
		// SUBMITTED identifier (LocalLockoutManager::is_login_allowlisted:
		// "never maps username to email"), so the same string gates the
		// lockout and the 2FA exemption here — matching the interactive hooks.
		// Reading $user->user_login instead would drop email allowlist entries
		// and grant login entries to email submissions.
		$submitted = $this->get_api_submitted_login( $user );
		if ( '' === $submitted && is_a( $user, 'WP_User' ) ) {
			$submitted = $user->user_login;
		}

		// The lockout must gate API authentication too: the interactive chain
		// bails out early on an authenticated user, so without this a locked-out
		// IP could keep guessing Application Passwords (or use a correct one)
		// while interactive logins are refused.
		if ( is_a( $user, 'WP_User' )
			&& '' !== $submitted
			&& ! $this->local_lockout->is_api_auth_allowed( $submitted ) ) {
			$this->add_generic_app_password_refusal( $error );

			// Already refused for lockout: do not count it again.
			LocalLockoutManager::mark_refusal_in_request( $submitted );

			return;
		}

		// @todo The MFA policy is reached through the concrete
		//       MfaFlowLoginHandler; extract an interface if a second policy
		//       provider ever appears.
		if ( ! $this->mfa_flow->is_mfa_required_for_user( $user, $submitted ) ) {
			return;
		}

		$this->add_generic_app_password_refusal( $error );

		// The password matched: this is a second-factor refusal, not a failed
		// login. Keep it out of the lockout budget — the refusal answers with
		// core's generic verdict on purpose (see
		// add_generic_app_password_refusal()), so the per-identity mark, not
		// the error code, is what exempts it from the counting.
		LocalLockoutManager::mark_refusal_in_request( $submitted );
	}

	/**
	 * Refuse an Application Password with core's own wrong-password verdict.
	 *
	 * Deliberately indistinguishable from a failed password check: same code,
	 * same message, and core's text domain so every locale matches byte for
	 * byte (wp_authenticate_application_password() adds exactly this pair when
	 * the hash comparison fails). Core fires
	 * wp_authenticate_application_password_errors only AFTER the password
	 * matched, so any distinct answer here is an oracle — it would confirm to
	 * a probing client that the password is valid, and that the account
	 * carries 2FA or an active lockout. The real refusal reason stays
	 * internal: the per-identity request mark keeps it out of the lockout budget.
	 *
	 * @param WP_Error $error Authentication error to add the refusal to.
	 * @return void
	 */
	private function add_generic_app_password_refusal( $error ) {
		$error->add(
			'incorrect_password',
			__( 'The provided password is an invalid application password.' )
		);
	}

	/**
	 * The login identifier the client submitted for Application Password
	 * authentication.
	 *
	 * XML-RPC passes the body credentials through wp_authenticate(), so the
	 * identifier core actually verified is the one captured from the
	 * authenticate filter (self::$request_login). PHP_AUTH_USER only describes
	 * the Basic header: when a client sends both, it may name a different
	 * account (or alias) than the one being authenticated, and trusting it
	 * would let a bogus header satisfy the literal allowlist check.
	 *
	 * REST validates via wp_validate_application_password() directly, without
	 * the authenticate filter, so there PHP_AUTH_USER (then the Basic
	 * Authorization header for FastCGI/CGI setups where PHP does not populate
	 * PHP_AUTH_*) is the submitted identifier.
	 *
	 * Empty string when none is available: the caller falls back to the
	 * account's canonical login.
	 *
	 * @param \WP_User|null $user User the Application Password belongs to.
	 * @return string
	 */
	private function get_api_submitted_login( $user = null ) {
		if ( '' !== self::$request_login && is_a( $user, 'WP_User' ) ) {
			$is_owner = ( 0 === strcasecmp( self::$request_login, $user->user_login ) )
				|| ( ! empty( $user->user_email ) && 0 === strcasecmp( self::$request_login, $user->user_email ) );
			if ( $is_owner ) {
				return self::$request_login;
			}
		}

		if ( isset( $_SERVER['PHP_AUTH_USER'] ) ) {
			return (string) wp_unslash( $_SERVER['PHP_AUTH_USER'] );
		}

		foreach ( array( 'HTTP_AUTHORIZATION', 'HTTP_X_AUTHORIZATION' ) as $header ) {
			if ( ! empty( $_SERVER[ $header ] ) && 0 === stripos( $_SERVER[ $header ], 'Basic ' ) ) {
				$decoded = base64_decode( substr( $_SERVER[ $header ], 6 ), true );
				if ( false !== $decoded && false !== strpos( $decoded, ':' ) ) {
					list( $login ) = explode( ':', $decoded, 2 );

					return (string) wp_unslash( $login );
				}
			}
		}

		return '';
	}

	public function track_credentials( $user, $username, $password )
	{
		global $limit_login_nonempty_credentials;

		$limit_login_nonempty_credentials = ( ! empty( $username ) && ! empty( $password ) );

		return $user;
	}

}
