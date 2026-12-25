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
		add_action( 'template_redirect', array( $this, 'handle_front_end_dismiss' ) );
	}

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

	public function record_password_reset( $user ) {
		if ( ! ( $user instanceof \WP_User ) ) {
			return;
		}

		$this->mark_password_changed( (int) $user->ID );
	}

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

		if ( ! $this->is_enabled() || is_network_admin() || ! $user_id ) {
			return;
		}

		if ( $this->is_dismissed( $user_id ) ) {
			return;
		}

		$weak  = $this->is_weak( $user_id );
		$stale = $this->is_stale( $user_id );

		if ( ! $weak && ! $stale ) {
			return;
		}

		$message = $this->notice_message( $weak, $stale );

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

		if ( ! $this->is_enabled() || ! $user_id || $this->is_dismissed( $user_id ) ) {
			return null;
		}

		$weak  = $this->is_weak( $user_id );
		$stale = $this->is_stale( $user_id );

		if ( ! $weak && ! $stale ) {
			return null;
		}

		$profile_url = get_edit_profile_url( $user_id );

		if ( ! $profile_url ) {
			return null;
		}

		/*
		 * The notice is per user and the dismiss link carries a per-user nonce,
		 * so the account page must not be served from a page cache. Every major
		 * cache plugin honours DONOTCACHEPAGE.
		 */
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}

		return array(
			'prefix'        => __( 'Limit Login Attempts Reloaded:', 'limit-login-attempts-reloaded' ),
			'message'       => $this->notice_message( $weak, $stale ),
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
		$query = array();

		foreach ( $_GET as $key => $value ) {
			if ( ! is_scalar( $value ) || self::DISMISS_QUERY_ARG === $key || '_wpnonce' === $key ) {
				continue;
			}

			$query[] = rawurlencode( (string) $key ) . '=' . rawurlencode( (string) $value );
		}

		if ( ! empty( $query ) ) {
			$url .= ( false === strpos( $url, '?' ) ? '?' : '&' ) . implode( '&', $query );
		}

		return $url;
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

		if ( $user_id ) {
			$nonce = isset( $_GET['_wpnonce'] ) && is_scalar( $_GET['_wpnonce'] ) ? (string) $_GET['_wpnonce'] : '';

			if ( wp_verify_nonce( $nonce, self::DISMISS_FRONT_NONCE ) ) {
				update_user_meta( $user_id, self::META_DISMISSED, time() );
			}
		}

		wp_safe_redirect( $redirect );
		exit;
	}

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

	private function password_fingerprint( $hash ) {
		return wp_hash( $hash, 'nonce' );
	}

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
	 * autoloader is asked for a class that is not there. A unit test compares it
	 * against the actual vendor tree, so upgrading the library cannot silently
	 * leave the list behind — but the test will demand new files, and every one
	 * of them must compile on PHP 7.2 (the library floor). When you upgrade,
	 * verify the list manually, then run the unit suite to confirm.
	 *
	 * @return string[] Paths relative to the library src/ directory.
	 */
	private function vendor_files() {
		return array(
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
	 * "class not found". Checking the files up front costs a cached stat each.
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
			if ( ! file_exists( $base . $file ) ) {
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

	private function is_weak( $user_id ) {
		$score = get_user_meta( $user_id, self::META_SCORE, true );

		return '' !== $score && (int) $score <= self::WEAK_SCORE_MAX;
	}

	private function is_stale( $user_id ) {
		$set_at = (int) get_user_meta( $user_id, self::META_SET_AT, true );

		return $set_at > 0 && ( time() - $set_at ) > YEAR_IN_SECONDS;
	}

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
