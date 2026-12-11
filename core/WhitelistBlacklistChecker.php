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
	 * Whether the submitted login matches the local allowlist.
	 *
	 * Literal case-insensitive match, then (for non-email) the resolved
	 * account's user_login — same canonicalization as the denylist so
	 * "allowlist wins" still holds for Unicode/collation variants.
	 * Email stays an independent list entry (no email → user_login mapping).
	 *
	 * @param string        $username Submitted login value (username or email).
	 * @param \WP_User|null $user     Resolved account when already known.
	 * @return bool
	 */
	public function is_local_allowlisted_username( $username, $user = null ) {
		return $this->matches_local_username_list( $username, $user, true );
	}

	/**
	 * Whether the submitted login matches the local denylist.
	 *
	 * Same matching rules as the allowlist. Email login is independent of a
	 * username denylist entry unless that email itself is listed (PR #313).
	 *
	 * @param string        $username Submitted login value (username or email).
	 * @param \WP_User|null $user     Resolved account when already known.
	 * @return bool
	 */
	public function is_local_blacklisted_username( $username, $user = null ) {
		return $this->matches_local_username_list( $username, $user, false );
	}

	/**
	 * Resolve a non-email login the same way core auth does (cached per request).
	 *
	 * Email identifiers never map to user_login (PR #313): even when a late
	 * auth hook already resolved WP_User, return null so list matchers stay
	 * literal-only for email submissions.
	 *
	 * @param string        $username Submitted login value.
	 * @param \WP_User|null $user     Already-known account, if any.
	 * @return \WP_User|null
	 */
	public function resolve_login_user( $username, $user = null ) {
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

	/**
	 * Literal list match, then canonical user_login for non-email variants.
	 *
	 * MySQL utf8mb4_unicode_520_ci (and similar) can resolve fullwidth /
	 * zero-width / NBSP submissions to an ASCII account while strcasecmp()
	 * on the raw input misses. Prefer a passed $user; otherwise look up by
	 * login the same way core auth does (once per request via cache).
	 *
	 * @param string        $username   Submitted login value.
	 * @param \WP_User|null $user       Resolved account when already known.
	 * @param bool          $allow_list True = allowlist matcher, false = denylist.
	 * @return bool
	 */
	private function matches_local_username_list( $username, $user, $allow_list ) {
		$username = trim( (string) $username );
		if ( '' === $username ) {
			return false;
		}

		if ( $allow_list ? $this->is_username_whitelisted( $username ) : $this->is_username_blacklisted( $username ) ) {
			return true;
		}

		$user = $this->resolve_login_user( $username, $user );
		if ( ! $user ) {
			return false;
		}

		return $allow_list
			? $this->is_username_whitelisted( $user->user_login )
			: $this->is_username_blacklisted( $user->user_login );
	}
}
