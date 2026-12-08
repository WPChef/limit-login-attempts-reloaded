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

		return ( $whitelisted === true );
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

		return ( $blacklisted === true );
	}

	/**
	 * Determine if the submitted login identifier is on the local allowlist.
	 *
	 * Matches the submitted string only (case-insensitive). No email → user_login
	 * mapping and no $user->user_login matching: username and email are
	 * independent list entities (mirrors the denylist semantics of 85e61dd).
	 * Add both entries when both login forms must be trusted.
	 *
	 * This is the single source of truth for the allowlist username match; call
	 * sites that also need the IP check should use
	 * LocalLockoutManager::is_login_allowlisted().
	 *
	 * @param string        $username Submitted login value (username or email).
	 * @param \WP_User|null $user     Unused; retained for signature compatibility.
	 * @return bool
	 */
	public function is_local_allowlisted_username( $username, $user = null ) {
		$username = trim( (string) $username );

		return '' !== $username && $this->is_username_whitelisted( $username );
	}

	/**
	 * Determine if the submitted login identifier is on the local denylist.
	 *
	 * Always matches the submitted string (case-insensitive via the blacklist
	 * filter). Email login stays independent of a username denylist entry
	 * (PR #313): logging in with the account email is allowed unless that email
	 * itself is listed.
	 *
	 * For non-email submissions, also match the canonical user_login of the
	 * account WordPress actually resolves. MySQL utf8mb4_unicode_520_ci (and
	 * similar) treats some Unicode forms as equal to ASCII letters or ignores
	 * zero-width / NBSP characters, so strcasecmp() on the raw input alone can
	 * miss a deny-listed account that still authenticates (fullwidth letters,
	 * U+200B, U+200D, U+00A0, …). Prefer a passed $user; otherwise look up by
	 * login the same way core auth does.
	 *
	 * @param string        $username Submitted login value (username or email).
	 * @param \WP_User|null $user     Resolved account when already known.
	 * @return bool
	 */
	public function is_local_blacklisted_username( $username, $user = null ) {
		$username = trim( (string) $username );
		if ( '' === $username ) {
			return false;
		}

		if ( $this->is_username_blacklisted( $username ) ) {
			return true;
		}

		// Email identifiers are literal list entries only (no user_login mapping).
		if ( function_exists( 'is_email' ) && is_email( $username ) ) {
			return false;
		}

		if ( ! is_a( $user, 'WP_User' ) || empty( $user->user_login ) ) {
			if ( ! function_exists( 'get_user_by' ) ) {
				return false;
			}
			$user = get_user_by( 'login', $username );
			if ( ! is_a( $user, 'WP_User' ) || empty( $user->user_login ) ) {
				return false;
			}
		}

		if ( 0 === strcasecmp( $username, $user->user_login ) ) {
			return false;
		}

		return $this->is_username_blacklisted( $user->user_login );
	}
}
