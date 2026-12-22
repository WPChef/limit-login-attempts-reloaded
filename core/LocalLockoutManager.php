<?php

namespace LLAR\Core;

use Exception;
use LLAR\Core\Digest\DigestRetriesController;
use LLAR\Core\Utils\RiskLevelMath;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
	 * Local lockout recording, ACL/local allow checks, notifications, and list filters.
	 */
class LocalLockoutManager {

	/**
	 * Guard: failed login already recorded in this request.
	 *
	 * @var bool
	 */
	private static $failed_login_recorded_in_request = false;

	/**
	 * Guard: identities refused in this request for a reason other than bad
	 * credentials (second factor, active lockout), keyed by normalised
	 * login/email, so the lockout does not burn the retry budget on them.
	 *
	 * Per-identity on purpose: a request can carry several authentication
	 * attempts (XML-RPC system.multicall), and a refusal for one account must
	 * never mute counting for the others. WP 7.2 fires wp_login_failed for any
	 * error wp_authenticate() returns, but the Application Password probe on
	 * the authenticate chain rewrites the XML-RPC refusal
	 * (llar_mfa_xmlrpc_required) into a generic incorrect_password before
	 * wp_login_failed sees it. The error-code list in is_mfa_refusal_error()
	 * cannot match then, so the route marks the identity directly.
	 *
	 * This map does not remove the older limitation of
	 * $failed_login_recorded_in_request: the pre-existing guard still records at
	 * most one genuine credential failure in a request. This fix only prevents a
	 * refusal for one identity from muting the first genuine failure for another.
	 *
	 * TODO: this and $failed_login_recorded_in_request are request-scoped
	 * state held in statics (classic WP has no DI container); fold both into a
	 * request-context object if persistent runtimes (Swoole/ReactPHP/franken)
	 * ever need support — a missed reset_request_guards() would leak the marks.
	 *
	 * @var array<string,bool>
	 */
	private static $refused_identities = array();

	/**
	 * Guard: an Application Password failure has already been counted for an
	 * identity in this request.
	 *
	 * Core can fire both application_password_failed_authentication and
	 * wp_login_failed for a custom wp_authenticate() path. The existing
	 * request-scoped $failed_login_recorded_in_request guard prevents the
	 * duplicate only incidentally; this per-identity marker makes the route
	 * accounting explicit and keeps other identities in the same request countable.
	 *
	 * @var array<string,bool>
	 */
	private static $application_password_failures_counted = array();

	/**
	 * Mark an identity as refused for a non-credential reason, so the lockout
	 * does not burn the retry budget on it.
	 *
	 * @param string|array $identifier Login or email submitted for the refused
	 *                                 attempt (array to mark several aliases).
	 * @return void
	 */
	public static function mark_refusal_in_request( $identifier ) {
		self::add_identity_to_map( self::$refused_identities, $identifier );
	}

	/**
	 * Mark that the Application Password failure accounting already handled this
	 * identity in this request, including aliases core may report for it.
	 *
	 * @param string $identifier Login or email submitted for the attempt.
	 * @return void
	 */
	public static function mark_application_password_failure_counted( $identifier ) {
		self::add_identity_to_map( self::$application_password_failures_counted, $identifier );
	}

	/**
	 * @return void
	 */
	public static function reset_refusal_in_request() {
		self::$refused_identities = array();
		self::$application_password_failures_counted = array();
	}

	/**
	 * Whether the given login/email was refused for a non-credential reason in
	 * this request. Resolves login/email aliases so a refusal marked under the
	 * canonical login also matches an email submission and vice versa.
	 *
	 * @param string $identifier Login or email of the failed attempt.
	 * @return bool
	 */
	private static function is_refusal_in_request( $identifier ) {
		return self::identity_in_map( self::$refused_identities, $identifier );
	}

	/**
	 * Whether a non-credential refusal is already marked for this identity.
	 *
	 * The Application Password route uses this to avoid treating a refusal that
	 * was intentionally not counted as a completed credential failure.
	 *
	 * @param string $identifier Login or email.
	 * @return bool
	 */
	public static function was_refusal_marked_in_request( $identifier ) {
		return self::is_refusal_in_request( $identifier );
	}

	/**
	 * Whether the Application Password accounting already handled this identity.
	 *
	 * @param string $identifier Login or email of the failed attempt.
	 * @return bool
	 */
	public static function is_application_password_failure_counted( $identifier ) {
		return self::identity_in_map( self::$application_password_failures_counted, $identifier );
	}

	/**
	 * @param array  $map        Identity key => true.
	 * @param string $identifier Login or email.
	 * @return bool
	 */
	private static function identity_in_map( array $map, $identifier ) {
		if ( empty( $map ) ) {
			return false;
		}

		$identifier = trim( (string) $identifier );
		if ( '' === $identifier ) {
			return false;
		}

		if ( isset( $map[ strtolower( $identifier ) ] ) ) {
			return true;
		}

		foreach ( self::expand_refusal_identifiers( $identifier ) as $id ) {
			if ( isset( $map[ $id ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array          $map        Identity key => true (by reference).
	 * @param string|array   $identifier Login or email (or a list of them).
	 * @return void
	 */
	private static function add_identity_to_map( array &$map, $identifier ) {
		foreach ( self::expand_refusal_identifiers( $identifier ) as $id ) {
			$map[ $id ] = true;
		}
	}

	/**
	 * Normalise a login/email (or a list of them) and add the owning user's
	 * canonical login and email, so every alias core may report for the same
	 * account matches an identity-scoped request mark.
	 *
	 * @param string|array $identifier Login or email.
	 * @return array
	 */
	private static function expand_refusal_identifiers( $identifier ) {
		if ( is_array( $identifier ) ) {
			$ids = array();
			foreach ( $identifier as $item ) {
				$ids = array_merge( $ids, self::expand_refusal_identifiers( $item ) );
			}

			return array_values( array_unique( $ids ) );
		}

		$identifier = trim( (string) $identifier );
		if ( '' === $identifier ) {
			return array();
		}

		$ids = array( strtolower( $identifier ) );

		$user = get_user_by( 'login', $identifier );
		if ( ! $user && function_exists( 'is_email' ) && is_email( $identifier ) ) {
			$user = get_user_by( 'email', $identifier );
		}
		if ( $user ) {
			if ( ! empty( $user->user_login ) ) {
				$ids[] = strtolower( $user->user_login );
			}
			if ( ! empty( $user->user_email ) ) {
				$ids[] = strtolower( $user->user_email );
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * @var IpAddressResolver
	 */
	private $ip_resolver;

	/**
	 * @var CloudAclService
	 */
	private $cloud_acl;

	/**
	 * @var LimitLoginAttempts
	 */
	private $plugin;

	/**
	 * @var WhitelistBlacklistChecker
	 */
	private $whitelist_checker;

	/**
	 * @var LockoutNotificationService
	 */
	private $notification_service;

	/**
	 * @var LockoutCleanupService
	 */
	private $cleanup_service;

	/**
	 * @param IpAddressResolver          $ip_resolver          IP resolution.
	 * @param CloudAclService            $cloud_acl            Cloud ACL cache.
	 * @param LimitLoginAttempts         $plugin               Plugin facade.
	 * @param WhitelistBlacklistChecker  $whitelist_checker    Whitelist/blacklist checker.
	 * @param LockoutNotificationService $notification_service Notification service.
	 * @param LockoutCleanupService      $cleanup_service      Cleanup service.
	 */
	public function __construct(
		IpAddressResolver $ip_resolver,
		CloudAclService $cloud_acl,
		LimitLoginAttempts $plugin,
		WhitelistBlacklistChecker $whitelist_checker,
		LockoutNotificationService $notification_service,
		LockoutCleanupService $cleanup_service
	) {
		$this->ip_resolver          = $ip_resolver;
		$this->cloud_acl            = $cloud_acl;
		$this->plugin               = $plugin;
		$this->whitelist_checker    = $whitelist_checker;
		$this->notification_service = $notification_service;
		$this->cleanup_service      = $cleanup_service;
	}

	/**
	 * Reset per-request failed-login guard (persistent runtimes).
	 *
	 * @return void
	 */
	public static function reset_failed_login_recorded_in_request() {
		self::$failed_login_recorded_in_request = false;
	}

	/**
	 * Whether a failed login was already recorded in this request.
	 *
	 * @return bool
	 */
	public static function is_failed_login_recorded_in_request() {
		return self::$failed_login_recorded_in_request;
	}

	/**
	 * Get failed login attempts count for the last 24 hours in local mode.
	 *
	 * @return int
	 */
	public function get_local_retries_count_for_last_day() {
		$retries_count = 0;
		$retries_stats = Config::get( 'retries_stats' );

		if ( $retries_stats ) {
			$cutoff_ts = time() - DAY_IN_SECONDS;
			foreach ( $retries_stats as $key => $count ) {
				if ( is_numeric( $key ) && (int) $key > $cutoff_ts ) {
					$retries_count += $count;
				} elseif ( ! is_numeric( $key ) && date_i18n( 'Y-m-d' ) === $key ) {
					$retries_count += $count;
				}
			}
		}

		return (int) $retries_count;
	}

	/**
	 * @param bool   $allow Ignored.
	 * @param string $ip    IP address.
	 * @return bool
	 */
	public function check_whitelist_ips( $allow, $ip ) {
		return $this->whitelist_checker->check_whitelist_ips( $allow, $ip );
	}

	/**
	 * @param bool   $allow    Ignored.
	 * @param string $username Username.
	 * @return bool
	 */
	public function check_whitelist_usernames( $allow, $username ) {
		return $this->whitelist_checker->check_whitelist_usernames( $allow, $username );
	}

	/**
	 * @param bool   $allow Ignored.
	 * @param string $ip    IP address.
	 * @return bool
	 */
	public function check_blacklist_ips( $allow, $ip ) {
		return $this->whitelist_checker->check_blacklist_ips( $allow, $ip );
	}

	/**
	 * @param bool   $allow    Ignored.
	 * @param string $username Username.
	 * @return bool
	 */
	public function check_blacklist_usernames( $allow, $username ) {
		return $this->whitelist_checker->check_blacklist_usernames( $allow, $username );
	}

	/**
	 * Check if it is ok to login.
	 *
	 * @param string $username Optional username from the auth hook.
	 * @return bool
	 * @throws Exception
	 */
	public function is_limit_login_ok( $username = '' ) {
		$raw_ip = $this->ip_resolver->get_address();

		if ( $this->ip_resolver->is_ip_whitelisted( $raw_ip ) ) {
			return true;
		}

		$cloud_allowed = $this->is_cloud_login_allowed( $username );
		if ( null !== $cloud_allowed ) {
			return $cloud_allowed;
		}

		$lockouts = Config::get( Config::OPTION_LOCKOUTS );
		$until    = Helpers::get_active_lockout_until( $lockouts, $raw_ip );

		return $until <= time();
	}

	/**
	 * Whether API authentication (Application Passwords) may proceed for the
	 * submitted identifier.
	 *
	 * Mirrors the interactive chain: cloud ACL `deny` wins over local allowlist
	 * and IP whitelist; a non-deny cloud answer is authoritative for the lockout
	 * (local rules are failover only); when cloud has no answer, the local
	 * allowlist wins over the local denylist, and the local username/IP denylist
	 * gates the lockout check. This is deliberately not
	 * `is_login_allowlisted() || is_limit_login_ok()`, which would let a local
	 * whitelist entry silently mask a fresh cloud deny.
	 *
	 * @param string $submitted Submitted login identifier (literal list match).
	 * @return bool
	 * @throws Exception
	 */
	public function is_api_auth_allowed( $submitted ) {
		$cloud_allowed = $this->is_cloud_login_allowed( $submitted );
		if ( null !== $cloud_allowed ) {
			return $cloud_allowed;
		}

		if ( $this->is_login_allowlisted( $submitted ) ) {
			return true;
		}

		if (
			$this->is_local_blacklisted_username( $submitted )
			|| $this->ip_resolver->is_ip_blacklisted()
		) {
			return false;
		}

		return $this->is_limit_login_ok( $submitted );
	}

	/**
	 * Action when login attempt failed.
	 *
	 * @param string         $username Login username.
	 * @param \WP_Error|null $error    Authentication error, when core provides it.
	 * @return void
	 */
	public function limit_login_failed( $username, $error = null ) {
		// The wp_login_failed contract passes a username string, but off-spec
		// do_action callers forward their WP_Error instead (support topic
		// error-1978). Scalar semantics mirror DigestStorage::to_safe_string():
		// anything else counts as an empty username instead of fataling the
		// digest tracking on the (string) cast (PHP 8).
		$username = is_scalar( $username ) ? (string) $username : '';

		// A refusal caused by the second factor is not an authentication
		// failure (the password was correct): counting it would burn the retry
		// budget and lock the IP out — e.g. while the MFA service is down.
		// The identity mark covers refusals that answer with core's generic
		// incorrect_password verdict (see ApplicationPasswordGuard::refuse_application_password()).
		if (
			self::is_mfa_refusal_error( $error )
			|| self::is_refusal_in_request( $username )
			|| self::is_application_password_failure_counted( $username )
		) {
			return;
		}

		// @temporary WP 7.0 compat — prevent double-recording when late authenticate fallback already fired.
		// TODO: Remove after WP 7.1 release or when auth flow is stable.
		if ( self::$failed_login_recorded_in_request ) {
			return;
		}

		$this->record_failed_login_attempt( $username );
	}

	/**
	 * Whether an authentication error was raised by the MFA flow (correct
	 * password, second factor could not be completed).
	 *
	 * @param mixed $error Error passed by core to wp_login_failed.
	 * @return bool
	 */
	private static function is_mfa_refusal_error( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return false;
		}

		// Explicit codes only: a future llar_mfa_* error code must not
		// silently exempt its logins from lockout counting unless it is
		// deliberately added here. The Application Password refusal is NOT in
		// the list on purpose: it answers with core's generic
		// incorrect_password verdict (oracle defence, see
		// ApplicationPasswordGuard::refuse_application_password) and is
		// exempted through the per-identity mark_refusal_in_request() map.
		$refusal_codes = array(
			'llar_mfa_unavailable',
			'llar_mfa_rate_limited',
			'llar_mfa_xmlrpc_required',
		);

		foreach ( $error->get_error_codes() as $code ) {
			if ( in_array( $code, $refusal_codes, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Handle notification in event of lockout.
	 *
	 * @param mixed $user Username string or user object.
	 * @return bool|void
	 */
	public function notify( $user ) {
		$this->notification_service->notify( $user );
	}

	/**
	 * Email notification of lockout to admin (if configured).
	 *
	 * @param string $user Login username.
	 * @return void
	 */
	public function notify_email( $user ) {
		$this->notification_service->notify_email( $user );
	}

	/**
	 * Logging of lockout (if configured).
	 *
	 * @param string $user_login Login username.
	 * @return void
	 */
	public function notify_log( $user_login ) {
		$this->notification_service->notify_log( $user_login );
	}

	/**
	 * Check if username is whitelisted.
	 *
	 * @param string $username Username.
	 * @return bool
	 */
	public function is_username_whitelisted( $username ) {
		return $this->whitelist_checker->is_username_whitelisted( $username );
	}

	/**
	 * Check if username is blacklisted.
	 *
	 * @param string $username Username.
	 * @return bool
	 */
	public function is_username_blacklisted( $username ) {
		return $this->whitelist_checker->is_username_blacklisted( $username );
	}

	/**
	 * Check submitted identifier against the local allowlist (literal match only).
	 *
	 * @param string        $username Submitted login value.
	 * @param \WP_User|null $user     Unused; retained for signature compatibility.
	 * @return bool
	 */
	public function is_local_allowlisted_username( $username, $user = null ) {
		return $this->whitelist_checker->is_local_allowlisted_username( $username, $user );
	}

	/**
	 * Whether the current request's login is allowlisted.
	 *
	 * Single policy question for every call site: a whitelisted IP trusts the
	 * whole request, otherwise the submitted login string is matched literally
	 * against the allowlist. Never maps username to email.
	 *
	 * @param string $username Submitted login value.
	 * @return bool
	 */
	public function is_login_allowlisted( $username ) {
		return $this->ip_resolver->is_ip_whitelisted() || $this->is_local_allowlisted_username( $username );
	}

	/**
	 * Check submitted identifier against the local denylist (literal match only).
	 *
	 * @param string        $username Submitted login value.
	 * @param \WP_User|null $user     Unused; retained for signature compatibility.
	 * @return bool
	 */
	public function is_local_blacklisted_username( $username, $user = null ) {
		return $this->whitelist_checker->is_local_blacklisted_username( $username, $user );
	}

	/**
	 * Clean up old lockouts and retries, and save supplied arrays.
	 *
	 * @param array|null $retries  Retries array or null to load from config.
	 * @param array|null $lockouts Lockouts array or null to load from config.
	 * @param array|null $valid    Valid-until array or null to load from config.
	 * @return void
	 */
	public function cleanup( $retries = null, $lockouts = null, $valid = null ) {
		$this->cleanup_service->cleanup( $retries, $lockouts, $valid );
	}

	/**
	 * Record one failed login attempt: Cloud lockout_check and/or local retries, lockout, notify.
	 *
	 * @param string $username Login username.
	 * @return void
	 */
	public function record_failed_login_attempt( $username ) {
		$raw_ip = $this->ip_resolver->get_address();

		// REST has no login-form state to carry. Creating the login-flow cookie
		// here would make a counted incorrect Application Password observably
		// different from an uncounted second-factor refusal (Set-Cookie oracle),
		// while the refusal itself still answers with core's generic verdict.
		$is_rest_api = defined( 'REST_REQUEST' ) && REST_REQUEST;

		// A refusal for a non-credential reason (second factor, active lockout)
		// must never burn the retry budget — no matter which code path does the
		// counting: wp_login_failed, the @temporary WP 7.x fallbacks and the
		// late lockout check all call this method directly. Such refusals
		// answer with core's generic incorrect_password verdict (oracle
		// defence, see ApplicationPasswordGuard::refuse_application_password()),
		// so the code-based exemption in is_mfa_refusal_error() cannot see them;
		// the per-identity mark can. Identity-scoped marks prevent one refusal
		// from muting another account's failure, although the legacy
		// $failed_login_recorded_in_request guard still allows one genuine
		// credential recording per request.
		if ( self::is_refusal_in_request( $username ) ) {
			return;
		}

		// Allowlisted logins are never recorded and must not burn the shared
		// rate-limit budget (especially the IPv6 /64 key shared with
		// neighbours). The list is re-checked per attempt, so other identities
		// in the same request (XML-RPC system.multicall) are never muted.
		// Early auth already removes wp_login_failed for allow-list hits;
		// late WP 7.x fallbacks still call this method directly.
		if ( $this->is_login_allowlisted( $username ) ) {
			return;
		}

		self::$failed_login_recorded_in_request = true;

		if ( ! $is_rest_api ) {
			LoginFlowTransientStore::ensure_token();
			LoginFlowTransientStore::merge( array( 'login_attempts_left' => 0 ) );
		}

		if ( LimitLoginAttempts::$cloud_app && $response = LimitLoginAttempts::$cloud_app->lockout_check(
			array(
				'ip'      => Helpers::get_all_ips(),
				'login'   => $username,
				'gateway' => Helpers::detect_gateway(),
			)
		) ) {

			if ( $response['result'] === 'allow' ) {
				if ( ! $is_rest_api ) {
					LoginFlowTransientStore::merge(
						array(
							'login_attempts_left' => (int) $response['attempts_left'],
						)
					);
				}
			} elseif ( $response['result'] === 'deny' ) {
				global $limit_login_just_lockedout;
				$limit_login_just_lockedout = true;

				$err = __( '<strong>ERROR</strong>: Too many failed login attempts.', 'limit-login-attempts-reloaded' );

				$time_left = ( ! empty( $response['time_left'] ) ) ? $response['time_left'] : 0;

				if ( $time_left > 60 ) {
					$time_left = ceil( $time_left / 60 );
					$err      .= ' ' . sprintf( _n( 'Please try again in %d hour.', 'Please try again in %d hours.', $time_left, 'limit-login-attempts-reloaded' ), $time_left );
				} else {
					$err .= ' ' . sprintf( _n( 'Please try again in %d minute.', 'Please try again in %d minutes.', $time_left, 'limit-login-attempts-reloaded' ), $time_left );
				}

				LimitLoginAttempts::$cloud_app->add_error( $err );
				if ( ! $is_rest_api ) {
					LoginFlowTransientStore::merge( array( 'errors_in_early_hook' => false ) );
				}
			}
		} else {
			$ip       = $this->ip_resolver->get_rate_limit_key( $raw_ip );
			$lockouts = Config::get( Config::OPTION_LOCKOUTS );

			if ( ! is_array( $lockouts ) ) {
				$lockouts = array();
			}

			// Honour both the /64 key and a legacy full-address lockout.
			if ( Helpers::get_active_lockout_until( $lockouts, $raw_ip ) > time() ) {
				return;
			}

			$retries       = Config::get( 'retries' );
			$valid         = Config::get( 'retries_valid' );
			$retries_stats = Config::get( 'retries_stats' );

			if ( ! is_array( $retries ) ) {
				$retries = array();
				Config::add( 'retries', $retries );
			}

			if ( ! is_array( $valid ) ) {
				$valid = array();
				Config::add( 'retries_valid', $valid );
			}

			if ( ! is_array( $retries_stats ) ) {
				$retries_stats = array();
				Config::add( 'retries_stats', $retries_stats );
			}

			$date_key = strtotime( date( 'Y-m-d H:00:00' ) );
			if ( ! empty( $retries_stats[ $date_key ] ) ) {
				$retries_stats[ $date_key ]++;
			} else {
				$retries_stats[ $date_key ] = 1;
			}
			$retries_stats = RiskLevelMath::prune_retries_stats_old_buckets( $retries_stats );
			Config::update( 'retries_stats', $retries_stats );
			// Digest keeps the raw client IP for forensics; rate-limit tables use $ip.
			DigestRetriesController::save_failed_attempt( $raw_ip, $username );

			if ( isset( $retries[ $ip ] ) && isset( $valid[ $ip ] ) && time() < $valid[ $ip ] ) {
				$retries[ $ip ]++;
			} else {
				// After upgrade: seed /64 from a still-valid legacy full-IP
				// counter (plain or hashed) so display (max) and enforcement
				// do not diverge for valid_duration.
				$prior = 0;
				if ( $ip !== $raw_ip ) {
					$legacy_window_open = (
						( isset( $valid[ $raw_ip ] ) && time() < (int) $valid[ $raw_ip ] )
						|| ( isset( $valid[ md5( $raw_ip ) ] ) && time() < (int) $valid[ md5( $raw_ip ) ] )
					);
					if ( $legacy_window_open ) {
						$prior = Helpers::get_effective_retries_count( $retries, $raw_ip );
					}
				}
				$retries[ $ip ] = $prior > 0 ? $prior + 1 : 1;
			}
			$valid[ $ip ] = time() + Config::get( 'valid_duration' );

			if ( 0 != $retries[ $ip ] % Config::get( 'allowed_retries' ) ) {
				$this->cleanup( $retries, null, $valid );

				if ( ! $is_rest_api ) {
					LoginFlowTransientStore::merge(
						array(
							'login_attempts_left' => $this->calculate_retries_remaining(),
						)
					);
				}

				return;
			}

			// Allow-listed callers already returned above; remaining traffic locks.
			$retries_long               = Config::get( 'allowed_retries' ) * Config::get( 'allowed_lockouts' );
			global $limit_login_just_lockedout;
			$limit_login_just_lockedout = true;

			if ( ( isset( $retries[ $ip ] ) ? $retries[ $ip ] : 0 ) >= $retries_long ) {
				$lockouts[ $ip ] = time() + Config::get( 'long_duration' );
				unset( $retries[ $ip ] );
				unset( $valid[ $ip ] );
			} else {
				$lockouts[ $ip ] = time() + Config::get( 'lockout_duration' );
			}

			DigestRetriesController::save_lockout( $raw_ip );

			$this->cleanup( $retries, $lockouts, $valid );
			$this->notify( $username );

			$total = Config::get( 'lockouts_total' );
			if ( false === $total || ! is_numeric( $total ) ) {
				Config::add( 'lockouts_total', 1 );
			} else {
				Config::update( 'lockouts_total', $total + 1 );
			}
		}
	}

	/**
	 * Resolve login identifier for cloud ACL checks.
	 *
	 * @param string $username Optional username from the auth hook.
	 * @return string
	 */
	private function resolve_login_username( $username = '' ) {
		if ( '' !== $username ) {
			return $username;
		}

		if ( isset( $_REQUEST['log'] ) ) {
			return sanitize_text_field( wp_unslash( $_REQUEST['log'] ) );
		}

		if ( method_exists( $this->plugin, 'get_integration_login_identifier' ) ) {
			return $this->plugin->get_integration_login_identifier();
		}

		return '';
	}

	/**
	 * Cloud ACL lockout state for the current request.
	 *
	 * @param string $username Optional username from the auth hook.
	 * @return bool|null True when login is allowed, false when denied, null when local check applies.
	 * @throws Exception
	 */
	private function is_cloud_login_allowed( $username = '' ) {
		if ( ! LimitLoginAttempts::$cloud_app ) {
			return null;
		}

		$username = $this->resolve_login_username( $username );
		if ( '' === $username ) {
			return null;
		}

		$response = $this->cloud_acl->get_auth_acl_response( $username );
		if ( ! $response ) {
			return null;
		}

		return ( 'deny' !== $response['result'] );
	}

	/**
	 * Attempts left in the current window for UI / email copy.
	 *
	 * Effective count is max(plain legacy, plain /64, hashed legacy, hashed /64).
	 * Deliberately not the pre-IPv6 ($plain + $hashed) sum — that double-counted
	 * when both keys held the same logical counter. Hashed entries still count
	 * when they are the only source of the attempt total.
	 *
	 * @return int
	 */
	private function calculate_retries_remaining() {
		$raw_ip  = $this->ip_resolver->get_address();
		$ip      = $this->ip_resolver->get_rate_limit_key( $raw_ip );
		$retries = Config::get( 'retries' );
		$valid   = Config::get( 'retries_valid' );

		if ( ! is_array( $retries ) || ! is_array( $valid ) ) {
			return 0;
		}

		$attempts    = Helpers::get_effective_retries_count( $retries, $raw_ip );
		$valid_until = max(
			$this->check_key( $valid, $ip ),
			$this->check_key( $valid, $raw_ip ),
			$this->check_key( $valid, $this->get_hash( $ip ) ),
			$this->check_key( $valid, $this->get_hash( $raw_ip ) )
		);

		return Helpers::retries_remaining(
			$attempts,
			$valid_until,
			(int) Config::get( 'allowed_retries' )
		);
	}

	/**
	 * @param string $str IP or other string.
	 * @return string
	 */
	public function get_hash( $str ) {
		return md5( $str );
	}

	/**
	 * @param array  $arr Array.
	 * @param string $k   Key.
	 * @return int
	 */
	public function check_key( $arr, $k ) {
		return isset( $arr[ $k ] ) ? $arr[ $k ] : 0;
	}
}
