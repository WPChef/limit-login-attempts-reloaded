<?php

namespace LLAR\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PasswordHealthCheck {

	const OPTION_NAME = 'password_health_check';

	const META_SCORE     = 'llar_password_score';
	const META_SET_AT    = 'llar_password_set_at';
	const META_DISMISSED = 'llar_password_notice_dismissed_at';
	const META_HASH      = 'llar_password_hash_fp';

	const WEAK_SCORE_MAX      = 2;
	const MAX_PASSWORD_LENGTH = 128;
	const MIN_PHP_VERSION_ID  = 70200;

	/*
	 * Profile fields are user controlled and core puts no length limit on them
	 * (a biographical info can be megabytes). The rating runs inside the login
	 * request, so both the field size and the resulting word count are capped.
	 */
	const MAX_INPUT_VALUE_LENGTH = 256;
	const MAX_USER_INPUTS        = 64;

	const DISMISS_ACTION = 'llar_password_health_dismiss';
	const DISMISS_NONCE  = 'llar_password_health_dismiss_admin_nonce';

	/* Front-end dismissal: a plain link on the account page, no JavaScript. */
	const DISMISS_QUERY_ARG   = 'llar_pw_dismiss';
	const DISMISS_FRONT_NONCE = 'llar_password_health_dismiss_front';

	private static $zxcvbn = null;

	private static $vendor_ready = null;

	/**
	 * Wire the feature's hooks, gated on the setting.
	 *
	 * When the option is off nothing is attached at all (no evaluation, no meta
	 * writes). The front-end channel is registered by the integrations, which do
	 * not know this option, so its handlers re-check is_enabled() themselves.
	 */
	public function register() {
		if ( ! Config::get( self::OPTION_NAME ) ) {
			return;
		}

		add_action( 'llar_password_verified', array( $this, 'record_password_check' ), 10, 2 );
		add_action( 'profile_update', array( $this, 'record_password_change' ), 10, 2 );
		add_action( 'after_password_reset', array( $this, 'record_password_reset' ) );
		add_action( 'user_register', array( $this, 'record_password_set' ) );
		add_action( 'admin_notices', array( $this, 'render_notice' ) );
		add_action( 'admin_post_' . self::DISMISS_ACTION, array( $this, 'handle_dismiss' ) );
		add_action( 'init', array( $this, 'guard_front_end_cache' ) );
		add_action( 'template_redirect', array( $this, 'handle_front_end_dismiss' ) );
	}

	/**
	 * Keep pages that can carry the front-end notice out of the page cache.
	 *
	 * The notice is per user and its dismiss link carries a per-user nonce, so a
	 * cached copy would show another visitor's verdict with a dead link. Cache
	 * plugins honour DONOTCACHEPAGE while they decide what to serve, which is
	 * before a template renders, hence the guard runs on init. A cache primed
	 * before the verdict existed still needs its own purge; release notes say so.
	 *
	 * @return void
	 */
	public function guard_front_end_cache() {
		if ( is_admin() || null === $this->get_notice_state( get_current_user_id() ) ) {
			return;
		}

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
	}

	/**
	 * Rate the password of a just-verified login.
	 *
	 * Runs on llar_password_verified. Fail-open: an exception during the rating
	 * is swallowed, so this listener can never break the authentication flow.
	 *
	 * @param \WP_User $user     Authenticated user.
	 * @param string   $password Plaintext password; read here only.
	 */
	public function record_password_check( $user, $password ) {
		if ( ! ( $user instanceof \WP_User ) || ! is_string( $password ) || '' === $password ) {
			return;
		}

		if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
			return;
		}

		try {
			$this->store_check_result( $user, $password );
		} catch ( \Exception $e ) {
			return;
		}
	}

	/**
	 * Refresh the age bookkeeping when the profile form changes the password.
	 *
	 * profile_update passes the pre-update object, so the hashes are compared;
	 * editing any other profile field must not reset the one-year clock.
	 *
	 * @param int      $user_id       Updated user id.
	 * @param \WP_User $old_user_data Pre-update user object.
	 */
	public function record_password_change( $user_id, $old_user_data ) {
		if ( ! is_object( $old_user_data ) || empty( $old_user_data->user_pass ) ) {
			return;
		}

		$user = get_userdata( (int) $user_id );

		if ( ! $user || empty( $user->user_pass ) || $old_user_data->user_pass === $user->user_pass ) {
			return;
		}

		$this->mark_password_changed( (int) $user_id );
	}

	/**
	 * Refresh the age bookkeeping after a core reset (after_password_reset).
	 *
	 * @param \WP_User $user User whose password was reset.
	 */
	public function record_password_reset( $user ) {
		if ( ! ( $user instanceof \WP_User ) ) {
			return;
		}

		$this->mark_password_changed( (int) $user->ID );
	}

	/**
	 * Record the age timestamp when a user is created (user_register).
	 *
	 * Initial observation only: the password is rated on the first login.
	 *
	 * @param int $user_id New user id.
	 */
	public function record_password_set( $user_id ) {
		$this->mark_password_changed( (int) $user_id );
	}

	/**
	 * Render the wp-admin notice.
	 *
	 * Deliberately not routed through AdminNoticesController: that controller
	 * renders the LLAR options-page notices from a single shared view, while
	 * this one is site-wide, per user (not per browser like the php-vulnerable
	 * cookie) and its dismissal must be reset server-side at the next verified
	 * login. Front-end delivery lives in the WC/UM/MP integrations, which wrap
	 * the same copy in their own native notice markup (see get_front_end_notice).
	 *
	 * @return void
	 */
	public function render_notice() {
		$user_id = get_current_user_id();

		if ( is_network_admin() ) {
			return;
		}

		$state = $this->get_notice_state( $user_id );

		if ( null === $state ) {
			return;
		}

		$message = $this->notice_message( $state['weak'], $state['stale'] );

		$profile_url = get_edit_profile_url( $user_id );

		if ( ! $profile_url ) {
			return;
		}

		$view = LLA_PLUGIN_DIR . 'views/admin-notice-password-health.php';

		if ( ! is_readable( $view ) ) {
			return;
		}

		$profile_url = $profile_url . '#password';
		$dismiss_url = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DISMISS_ACTION ), self::DISMISS_NONCE );

		include $view;
	}

	/**
	 * The verdict every channel acts on, or null when there is nothing to tell.
	 *
	 * One place for the option, dismissal, strength and age guards so the
	 * wp-admin notice, the front-end payload and the cache guard cannot drift
	 * apart. Both notice channels still re-check the option through here because
	 * the Settings form can turn the feature off while a page is being built.
	 *
	 * @param int $user_id User id.
	 *
	 * @return array|null { weak, stale } booleans, or null when no notice applies.
	 */
	private function get_notice_state( $user_id ) {
		if ( ! $this->is_enabled() || ! $user_id || $this->is_dismissed( $user_id ) ) {
			return null;
		}

		$weak  = $this->is_weak( $user_id );
		$stale = $this->is_stale( $user_id );

		if ( ! $weak && ! $stale ) {
			return null;
		}

		return array(
			'weak'  => $weak,
			'stale' => $stale,
		);
	}

	/**
	 * The approved copy for the current verdict, shared by every channel.
	 *
	 * @param bool $weak  Password rated at or below WEAK_SCORE_MAX.
	 * @param bool $stale Password older than a year.
	 *
	 * @return string
	 */
	private function notice_message( $weak, $stale ) {
		if ( $weak && $stale ) {
			return __( 'Your password is weak and hasn\'t been changed in over a year. Please consider updating it.', 'limit-login-attempts-reloaded' );
		}

		if ( $weak ) {
			return __( 'Your password is weak and can be easily guessed. Please consider updating it.', 'limit-login-attempts-reloaded' );
		}

		return __( 'Your password hasn\'t been changed in over a year. Please consider updating it.', 'limit-login-attempts-reloaded' );
	}

	/**
	 * Payload for the front-end channels (WooCommerce / Ultimate Member /
	 * MemberPress account pages). Those plugins keep non-administrators out of
	 * wp-admin, so without a front-end channel the notice would never reach
	 * them. The integrations render it in their own native markup and replace
	 * 'cta_url' with their own password screen.
	 *
	 * @return array|null Null when this user has nothing to be told right now.
	 */
	public function get_front_end_notice() {
		if ( is_admin() ) {
			return null;
		}

		$user_id = get_current_user_id();
		$state   = $this->get_notice_state( $user_id );

		if ( null === $state ) {
			return null;
		}

		$profile_url = get_edit_profile_url( $user_id );

		if ( ! $profile_url ) {
			return null;
		}

		return array(
			'prefix'        => __( 'Limit Login Attempts Reloaded:', 'limit-login-attempts-reloaded' ),
			'message'       => $this->notice_message( $state['weak'], $state['stale'] ),
			'cta_url'       => $profile_url . '#password',
			'cta_label'     => __( 'Update Password', 'limit-login-attempts-reloaded' ),
			'dismiss_url'   => $this->front_end_dismiss_url(),
			'dismiss_label' => __( 'Dismiss', 'limit-login-attempts-reloaded' ),
		);
	}

	/**
	 * Dismiss link for the front-end channels: the current page plus a nonce.
	 *
	 * @return string
	 */
	private function front_end_dismiss_url() {
		$url = $this->current_front_end_url();

		$separator = false === strpos( $url, '?' ) ? '?' : '&';

		return wp_nonce_url(
			$url . $separator . self::DISMISS_QUERY_ARG . '=1',
			self::DISMISS_FRONT_NONCE
		);
	}

	/**
	 * Current front-end URL without our own dismiss arguments.
	 *
	 * Built from the site address and the parsed request rather than from the
	 * Host header, so a spoofed Host cannot end up in a rendered link.
	 *
	 * @return string
	 */
	private function current_front_end_url() {
		global $wp;

		$path = ( isset( $wp->request ) && is_string( $wp->request ) ) ? trim( $wp->request, '/' ) : '';

		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '';
		$uri_path    = false === strpos( $request_uri, '?' ) ? $request_uri : substr( $request_uri, 0, strpos( $request_uri, '?' ) );

		if ( '' !== $path && '/' === substr( $uri_path, -1 ) ) {
			$path .= '/';
		}

		$url   = home_url( '/' . $path );
		$query = $this->front_end_query( (array) wp_unslash( $_GET ) );

		if ( '' !== $query ) {
			$url .= ( false === strpos( $url, '?' ) ? '?' : '&' ) . $query;
		}

		return $url;
	}

	/**
	 * Query string of the current page, without our own dismiss arguments.
	 *
	 * WordPress slashes the superglobals, so the values have to be unslashed
	 * before they are encoded: a baked-in backslash survives the round trip and
	 * every click on the dismiss link adds another one. Lists keep their bracket
	 * notation instead of being dropped, so the redirect does not lose them.
	 *
	 * @param array  $values Query values, as WordPress left them in $_GET.
	 * @param string $enclosing Encoded name of the enclosing argument, if any.
	 * @return string
	 */
	private function front_end_query( $values, $enclosing = '' ) {
		$pairs = array();

		foreach ( $values as $key => $value ) {
			$name = rawurlencode( stripslashes( (string) $key ) );

			if ( '' !== $enclosing ) {
				// Explicit indexes round trip to the same array a bracket list did.
				$name = $enclosing . '%5B' . $name . '%5D';
			} elseif ( self::DISMISS_QUERY_ARG === $key || '_wpnonce' === $key ) {
				continue;
			}

			if ( is_array( $value ) ) {
				$nested = $this->front_end_query( $value, $name );

				if ( '' !== $nested ) {
					$pairs[] = $nested;
				}

				continue;
			}

			if ( ! is_scalar( $value ) ) {
				continue;
			}

			$pairs[] = $name . '=' . rawurlencode( (string) $value );
		}

		return implode( '&', $pairs );
	}

	/**
	 * Dismissal from a front-end account page.
	 *
	 * Runs on template_redirect (not on admin_post) because WooCommerce,
	 * Ultimate Member and MemberPress sites routinely keep non-administrators
	 * out of wp-admin entirely. An invalid nonce — a cached page can serve a
	 * stale link — redirects back without changing any state instead of dying.
	 *
	 * @return void
	 */
	public function handle_front_end_dismiss() {
		// Presence check only; the nonce below is what authorises the write.
		if ( is_admin() || ! isset( $_GET[ self::DISMISS_QUERY_ARG ] ) ) {
			return;
		}

		$redirect = $this->current_front_end_url();
		$user_id  = get_current_user_id();

		if ( $user_id && $this->is_enabled() ) {
			$nonce = isset( $_GET['_wpnonce'] ) && is_scalar( $_GET['_wpnonce'] ) ? (string) $_GET['_wpnonce'] : '';

			if ( wp_verify_nonce( $nonce, self::DISMISS_FRONT_NONCE ) ) {
				update_user_meta( $user_id, self::META_DISMISSED, time() );
			}
		}

		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Dismissal from wp-admin (admin-post route).
	 *
	 * check_admin_referer() authorises the write; only the current user's meta is
	 * touched, then the request returns to the referring admin screen.
	 */
	public function handle_dismiss() {
		check_admin_referer( self::DISMISS_NONCE );

		$user_id = get_current_user_id();

		if ( ! $user_id ) {
			return;
		}

		update_user_meta( $user_id, self::META_DISMISSED, time() );

		$redirect = wp_get_referer();

		if ( ! $redirect ) {
			$redirect = admin_url();
		}

		wp_safe_redirect( wp_validate_redirect( $redirect, admin_url() ) );
		exit;
	}

	/**
	 * Core work of a verified login: reconcile the hash fingerprint, re-arm the
	 * per-login notice, then rate the password and store the verdict.
	 *
	 * @param \WP_User $user     Authenticated user.
	 * @param string   $password Plaintext password; read here only.
	 */
	private function store_check_result( \WP_User $user, $password ) {
		$user_id = (int) $user->ID;

		if ( $this->sync_password_fingerprint( $user_id, $user->user_pass ) ) {
			$this->mark_password_changed( $user_id );
		}

		if ( $this->is_dismissed( $user_id ) ) {
			delete_user_meta( $user_id, self::META_DISMISSED );
		}

		$score     = $this->rate_password( $password, $user );
		$old_score = get_user_meta( $user_id, self::META_SCORE, true );

		if ( null === $score ) {
			if ( '' !== $old_score ) {
				delete_user_meta( $user_id, self::META_SCORE );
			}

			return;
		}

		if ( (string) $score !== (string) $old_score ) {
			update_user_meta( $user_id, self::META_SCORE, $score );
		}
	}

	/**
	 * Reset the age clock and the verdict after an observed password change.
	 *
	 * Strength is deliberately not evaluated here: login-time only.
	 *
	 * @param int $user_id User id.
	 */
	private function mark_password_changed( $user_id ) {
		update_user_meta( $user_id, self::META_SET_AT, time() );
		delete_user_meta( $user_id, self::META_SCORE );

		$user = get_userdata( $user_id );

		if ( $user ) {
			update_user_meta( $user_id, self::META_HASH, $this->password_fingerprint( $user->user_pass ) );
		}
	}

	/**
	 * Remember which password hash the age timestamp belongs to.
	 *
	 * WooCommerce and Ultimate Member change the password with a direct
	 * wp_set_password() call, which fires no hook, so a differing hash on the
	 * next verified login is the only way to notice the change.
	 *
	 * Note that the fingerprint is keyed with the site salts: regenerating them
	 * (standard incident response) makes every stored fingerprint differ, so
	 * each user's one-year clock restarts on their next login. Lenient, and the
	 * same effect a WordPress re-hash has.
	 *
	 * @param int    $user_id User id.
	 * @param string $hash    Stored password hash seen at login.
	 *
	 * @return bool True when the hash differs from the one the age belongs to.
	 */
	private function sync_password_fingerprint( $user_id, $hash ) {
		$fingerprint = $this->password_fingerprint( $hash );
		$known       = get_user_meta( $user_id, self::META_HASH, true );

		if ( $known === $fingerprint ) {
			return false;
		}

		update_user_meta( $user_id, self::META_HASH, $fingerprint );

		if ( '' === $known ) {
			if ( '' === get_user_meta( $user_id, self::META_SET_AT, true ) ) {
				update_user_meta( $user_id, self::META_SET_AT, time() );
			}

			return false;
		}

		return true;
	}

	/**
	 * Keyed fingerprint of a stored hash (wp_hash with the 'nonce' scheme).
	 *
	 * Detects hook-less password changes; cannot be reversed into the password.
	 *
	 * @param string $hash Stored password hash.
	 * @return string
	 */
	private function password_fingerprint( $hash ) {
		return wp_hash( $hash, 'nonce' );
	}

	/**
	 * zxcvbn score, or null when the password is not rateable.
	 *
	 * Fail-open to "acceptable" (null) for over-long, non-UTF-8 or
	 * un-met-prerequisite input, so a missing library never weakens a login.
	 *
	 * @param string   $password Plaintext password.
	 * @param \WP_User $user     User whose profile fields feed the meter.
	 * @return int|null zxcvbn score 0-4, or null when not rateable.
	 */
	private function rate_password( $password, \WP_User $user ) {
		if ( self::MAX_PASSWORD_LENGTH < strlen( $password ) || self::MIN_PHP_VERSION_ID > PHP_VERSION_ID || ! preg_match( '//u', $password ) ) {
			return null;
		}

		if ( ! extension_loaded( 'mbstring' ) || ! $this->vendor_files_present() || ! class_exists( 'ZxcvbnPhp\Zxcvbn' ) ) {
			return null;
		}

		if ( null === self::$zxcvbn ) {
			self::$zxcvbn = new \ZxcvbnPhp\Zxcvbn();
		}

		$result = self::$zxcvbn->passwordStrength( $password, $this->get_user_inputs( $user ) );

		return isset( $result['score'] ) ? (int) $result['score'] : null;
	}

	/**
	 * Every file of the vendored strength library that a rating loads.
	 *
	 * Kept as an explicit list so an incomplete upload is detected before the
	 * autoloader is asked for a class that is not there. The two JSON
	 * dictionaries belong here as well: DictionaryMatch reads them lazily during
	 * the first rating, and under the library's declare( strict_types=1 ) a
	 * missing file makes file_get_contents() return false, which json_decode()
	 * rejects with a TypeError. First-party code stays PHP 5.4 compatible and
	 * cannot catch that, so the guard has to see the files up front.
	 *
	 * A unit test compares the list against the actual vendor tree, so upgrading
	 * the library cannot silently leave it behind — but the test will demand new
	 * files, and every PHP one must compile on PHP 7.2 (the library floor). When
	 * you upgrade, verify the list manually, then run the unit suite to confirm.
	 *
	 * @return string[] Paths relative to the library src/ directory.
	 */
	private function vendor_files() {
		return array(
			'Matchers/adjacency_graphs.json',
			'Matchers/frequency_lists.json',
			'Feedback.php',
			'Matcher.php',
			'Scorer.php',
			'TimeEstimator.php',
			'Zxcvbn.php',
			'Matchers/BaseMatch.php',
			'Matchers/Bruteforce.php',
			'Matchers/DateMatch.php',
			'Matchers/DictionaryMatch.php',
			'Matchers/L33tMatch.php',
			'Matchers/MatchInterface.php',
			'Matchers/RepeatMatch.php',
			'Matchers/ReverseDictionaryMatch.php',
			'Matchers/SequenceMatch.php',
			'Matchers/SpatialMatch.php',
			'Matchers/YearMatch.php',
			'Math/Binomial.php',
			'Math/BinomialProvider.php',
			'Math/Impl/AbstractBinomialProvider.php',
			'Math/Impl/AbstractBinomialProviderWithFallback.php',
			'Math/Impl/BinomialProviderFloat64.php',
			'Math/Impl/BinomialProviderInt64.php',
			'Math/Impl/BinomialProviderPhp73Gmp.php',
		);
	}

	/**
	 * Fail open on an incomplete vendor tree.
	 *
	 * First-party code in this repository stays PHP 5.4 compatible and
	 * PHPCompatibility rejects both catch (\Throwable) and catch (\Error), so an
	 * engine error thrown inside the authenticate filter cannot be caught and
	 * would break the login. Validating the input first (string, valid UTF-8,
	 * capped length) removes the TypeError path; the remaining one is a partially
	 * uploaded vendor directory, where constructing Zxcvbn would die with
	 * "class not found" and a truncated dictionary would die inside the first
	 * rating. Checking the files up front costs a cached stat each, and a zero
	 * byte file is treated as missing because an interrupted transfer leaves
	 * exactly that behind.
	 *
	 * @return bool True when the vendored library tree is complete.
	 */
	private function vendor_files_present() {
		if ( null !== self::$vendor_ready ) {
			return self::$vendor_ready;
		}

		$base = LLA_PLUGIN_DIR . 'lib/vendor/bjeavons/zxcvbn-php/src/';

		self::$vendor_ready = true;

		foreach ( $this->vendor_files() as $file ) {
			$path = $base . $file;

			if ( ! is_readable( $path ) || 0 >= (int) filesize( $path ) ) {
				self::$vendor_ready = false;
				break;
			}
		}

		return self::$vendor_ready;
	}

	/**
	 * Words the strength meter must penalise, mirroring core's
	 * wp.passwordStrength.userInputDisallowedList(): site title, site URL, the
	 * profile fields and the admin e-mail, split on non-word characters, words
	 * shorter than four characters and duplicates dropped.
	 *
	 * Unlike the browser-side list this runs inside the login request, and core
	 * puts no length limit on a profile field (a biographical info can be
	 * megabytes), so each value and the total word count are capped. A megabyte
	 * bio otherwise costs tens of seconds of CPU and more than the WordPress
	 * memory floor on every successful login of that user.
	 *
	 * @param \WP_User $user User being rated.
	 *
	 * @return string[]
	 */
	private function get_user_inputs( \WP_User $user ) {
		$raw_values = array(
			get_option( 'blogname' ),
			home_url(),
			$user->user_login,
			$user->first_name,
			$user->last_name,
			$user->nickname,
			$user->display_name,
			$user->user_email,
			get_option( 'admin_email' ),
			$user->user_url,
			$user->description,
		);

		$inputs = array();
		$seen   = array();

		foreach ( $raw_values as $raw_value ) {
			if ( ! is_string( $raw_value ) || '' === $raw_value ) {
				continue;
			}

			$raw_value = substr( $raw_value, 0, self::MAX_INPUT_VALUE_LENGTH );

			$words = preg_replace( '/[^A-Za-z0-9_]/', ' ', $raw_value );

			if ( ! is_string( $words ) ) {
				continue;
			}

			foreach ( preg_split( '/\s+/', $words ) as $word ) {
				if ( 4 > strlen( $word ) || isset( $seen[ $word ] ) ) {
					continue;
				}

				$seen[ $word ] = true;
				$inputs[]      = $word;

				if ( self::MAX_USER_INPUTS <= count( $inputs ) ) {
					return $inputs;
				}
			}
		}

		return $inputs;
	}

	/**
	 * Whether the stored verdict is at or below the weak threshold.
	 *
	 * @param int $user_id User id.
	 * @return bool
	 */
	private function is_weak( $user_id ) {
		$score = get_user_meta( $user_id, self::META_SCORE, true );

		return '' !== $score && (int) $score <= self::WEAK_SCORE_MAX;
	}

	/**
	 * Whether the password has not changed for over a year.
	 *
	 * @param int $user_id User id.
	 * @return bool
	 */
	private function is_stale( $user_id ) {
		$set_at = (int) get_user_meta( $user_id, self::META_SET_AT, true );

		return $set_at > 0 && ( time() - $set_at ) > YEAR_IN_SECONDS;
	}

	/**
	 * Whether this login has dismissed the notice.
	 *
	 * @param int $user_id User id.
	 * @return bool
	 */
	private function is_dismissed( $user_id ) {
		return '' !== get_user_meta( $user_id, self::META_DISMISSED, true );
	}

	/**
	 * Whether the feature is switched on right now.
	 *
	 * register() already gates the wp-admin hooks, but the front-end channel is
	 * registered by the integrations, which know nothing about this option, and
	 * the Settings form can turn the option off during a request that goes on to
	 * render notices. Both channels therefore ask here.
	 *
	 * @return bool
	 */
	private function is_enabled() {
		return (bool) Config::get( self::OPTION_NAME );
	}
}
