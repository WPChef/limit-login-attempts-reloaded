<?php
/**
 * Whitelist and Blacklist Checker Service
 *
 * @package LimitLoginAttempts
 * @since 3.3.0
 */

namespace LLAR\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Checks IP and username against whitelist and blacklist.
 */
class WhitelistBlacklistChecker {

	/**
	 * Per-request cache for get_user_by( 'login' ): username => WP_User|false.
	 * false = looked up, not found (WP does not cache negative hits).
	 *
	 * @var array
	 */
	private static $resolved_login_users = array();

	/**
	 * @var IpAddressResolver
	 */
	private $ip_resolver;

	/**
	 * @param IpAddressResolver $ip_resolver IP resolver.
	 */
	public function __construct( IpAddressResolver $ip_resolver ) {
		$this->ip_resolver = $ip_resolver;
	}

	/**
	 * Clear the login-resolution cache (persistent runtimes / new request).
	 *
	 * @return void
	 */
	public static function reset_resolved_login_users() {
		self::$resolved_login_users = array();
	}

	/**
	 * Check if IP is in whitelist.
	 *
	 * @param bool   $allow Ignored (for filter compatibility).
	 * @param string $ip    IP address.
	 * @return bool
	 */
	public function check_whitelist_ips( $allow, $ip ) {
		return Helpers::ip_in_range( $ip, (array) Config::get( 'whitelist' ) );
	}

	/**
	 * Check if username is in whitelist.
	 *
	 * @param bool   $allow    Ignored (for filter compatibility).
	 * @param string $username Username.
	 * @return bool
	 */
	public function check_whitelist_usernames( $allow, $username ) {
		$username = trim( (string) $username );
		if ( '' === $username ) {
			return false;
		}

		$whitelist_usernames = (array) Config::get( 'whitelist_usernames' );
		foreach ( $whitelist_usernames as $whitelist_username ) {
			if ( 0 === strcasecmp( $username, trim( (string) $whitelist_username ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Check if IP is in blacklist.
	 *
	 * @param bool   $allow Ignored (for filter compatibility).
	 * @param string $ip    IP address.
	 * @return bool
	 */
	public function check_blacklist_ips( $allow, $ip ) {
		return Helpers::ip_in_range( $ip, (array) Config::get( 'blacklist' ) );
	}

	/**
	 * Check if username is in blacklist.
	 *
	 * @param bool   $allow    Ignored (for filter compatibility).
	 * @param string $username Username.
	 * @return bool
	 */
	public function check_blacklist_usernames( $allow, $username ) {
		$username = trim( (string) $username );
		if ( '' === $username ) {
			return false;
		}

		$blacklist_usernames = (array) Config::get( 'blacklist_usernames' );
		foreach ( $blacklist_usernames as $blacklist_username ) {
			if ( 0 === strcasecmp( $username, trim( (string) $blacklist_username ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Check if username is whitelisted.
	 *
	 * @param string $username Username.
	 * @return bool
	 */
	public function is_username_whitelisted( $username ) {
		if ( empty( $username ) ) {
			return false;
		}

		$whitelisted = apply_filters( 'limit_login_whitelist_usernames', false, $username );

		return ( true === $whitelisted );
	}

	/**
	 * Check if username is blacklisted.
	 *
	 * @param string $username Username.
	 * @return bool
	 */
	public function is_username_blacklisted( $username ) {
		if ( empty( $username ) ) {
			return false;
		}

		$blacklisted = apply_filters( 'limit_login_blacklist_usernames', false, $username );

		return ( true === $blacklisted );
	}

	/**
	 * Whether the login needs no collation-canonical resolve: it uses only
	 * WordPress's strict character set (ASCII letters, digits, space, " _ . - @")
	 * and core's own canonicalization leaves it untouched.
	 *
	 * Inside the strict set the MySQL utf8mb4_unicode_520_ci equivalence
	 * classes only collapse ASCII letter case — covered by the literal
	 * strcasecmp pass (trailing spaces, the PAD SPACE exception, by the
	 * trim). And WP_User::get_data_by() queries sanitize_user( $value )
	 * itself, which can also rewrite strict-set strings ('%41'-style
	 * sequences and HTML entities are stripped, contiguous whitespace is
	 * consolidated); when sanitization changes the string, the DB resolves
	 * a different login than the literal pass compared, so such
	 * submissions must not be skipped.
	 *
	 * Accepted residual: a list entry whose user_login itself contains
	 * outside-set characters is only matched literally for strict submissions.
	 *
	 * @param string $username Trimmed submitted login.
	 * @return bool
	 */
	private function is_strict_wp_login( $username ) {
		if ( 1 !== preg_match( '/^[a-zA-Z0-9 ._@\-]+$/', $username ) ) {
			return false;
		}

		return sanitize_user( $username ) === $username;
	}

	/**
	 * Verdict of the local username lists for a submitted login.
	 *
	 * The order is deliberate so the DB resolve runs only when it can still
	 * change the answer:
	 * 1. Literal pass (no DB): allow match → 'allow'; otherwise deny match
	 *    → 'deny' (a literal deny hit is never re-opened by a resolve).
	 * 2. Otherwise canonicalize: the account's user_login is matched the same
	 *    way, allow first, so "allowlist wins" holds for Unicode variants.
	 *
	 * The resolve is skipped when it cannot matter:
	 * - both username lists are empty;
	 * - the submission is an email (never mapped to user_login, PR #313);
	 * - the login is strict-set only (see is_strict_wp_login()).
	 * A $user already resolved by the caller is canonicalized without a query
	 * and bypasses the strict-set skip — it is a known account, not a lookup.
	 *
	 * @param string        $username Submitted login value (username or email).
	 * @param \WP_User|null $user     Resolved account when already known.
	 * @return string|null 'allow', 'deny', or null when neither list matches.
	 */
	public function local_list_verdict( $username, $user = null ) {
		$username = trim( (string) $username );
		if ( '' === $username ) {
			return null;
		}

		if ( $this->is_username_whitelisted( $username ) ) {
			return 'allow';
		}

		if ( $this->is_username_blacklisted( $username ) ) {
			return 'deny';
		}

		$known_user = is_a( $user, 'WP_User' ) && ! empty( $user->user_login );
		if ( ! $known_user ) {
			if ( is_email( $username ) || $this->is_strict_wp_login( $username ) ) {
				return null;
			}

			if ( empty( (array) Config::get( 'whitelist_usernames' ) ) && empty( (array) Config::get( 'blacklist_usernames' ) ) ) {
				return null;
			}
		}

		$user = $this->resolve_list_user( $username, $user );
		if ( ! $user ) {
			return null;
		}

		if ( $this->is_username_whitelisted( $user->user_login ) ) {
			return 'allow';
		}

		if ( $this->is_username_blacklisted( $user->user_login ) ) {
			return 'deny';
		}

		return null;
	}

	/**
	 * Whether the submitted login matches the local allowlist.
	 *
	 * See local_list_verdict() for the matching rules and the DB-lookup gating.
	 *
	 * @param string        $username Submitted login value (username or email).
	 * @param \WP_User|null $user     Resolved account when already known.
	 * @return bool
	 */
	public function is_local_allowlisted_username( $username, $user = null ) {
		return 'allow' === $this->local_list_verdict( $username, $user );
	}

	/**
	 * Whether the submitted login matches the local denylist.
	 *
	 * See local_list_verdict() for the matching rules and the DB-lookup gating;
	 * an allowlist match takes precedence, so this returns false when both lists
	 * match (call sites that block on deny already treat allow as a pass).
	 *
	 * @param string        $username Submitted login value (username or email).
	 * @param \WP_User|null $user     Resolved account when already known.
	 * @return bool
	 */
	public function is_local_blacklisted_username( $username, $user = null ) {
		return 'deny' === $this->local_list_verdict( $username, $user );
	}

	/**
	 * Resolve the account behind a non-email submitted username, for list checks.
	 *
	 * Resolution mirrors core auth (get_user_by( 'login' )) so Unicode/collation
	 * variants canonicalize to the same account. Cached per request.
	 *
	 * Null means "nothing to canonicalize against": an email submission (never
	 * mapped to user_login, PR #313) or no matching account. Email stays
	 * literal-only even when a late auth hook already resolved WP_User.
	 *
	 * The passed $user is trusted as-is (it must originate from the same auth
	 * chain that produced $username); no correspondence check is performed.
	 * Only reached from local_list_verdict(), after its skip gates.
	 *
	 * @param string        $username Submitted login value.
	 * @param \WP_User|null $user     Already-known account, if any.
	 * @return \WP_User|null
	 */
	private function resolve_list_user( $username, $user = null ) {
		$username = trim( (string) $username );
		if ( '' === $username || is_email( $username ) ) {
			return null;
		}

		if ( is_a( $user, 'WP_User' ) && ! empty( $user->user_login ) ) {
			return $user;
		}

		if ( array_key_exists( $username, self::$resolved_login_users ) ) {
			$cached = self::$resolved_login_users[ $username ];

			return false === $cached ? null : $cached;
		}

		$found = get_user_by( 'login', $username );
		if ( is_a( $found, 'WP_User' ) && ! empty( $found->user_login ) ) {
			self::$resolved_login_users[ $username ] = $found;

			return $found;
		}

		self::$resolved_login_users[ $username ] = false;

		return null;
	}
}
