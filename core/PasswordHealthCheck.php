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

	const DISMISS_ACTION = 'llar_password_health_dismiss';
	const DISMISS_NONCE  = 'llar_password_health_dismiss';

	private static $zxcvbn = null;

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

	public function render_notice() {
		$user_id = get_current_user_id();

		if ( is_network_admin() || ! $user_id ) {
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

		if ( $weak && $stale ) {
			$message = __( 'Your password is weak and hasn\'t been changed in over a year. Please consider updating it.', 'limit-login-attempts-reloaded' );
		} elseif ( $weak ) {
			$message = __( 'Your password is weak and can be easily guessed. Please consider updating it.', 'limit-login-attempts-reloaded' );
		} else {
			$message = __( 'Your password hasn\'t been changed in over a year. Please consider updating it.', 'limit-login-attempts-reloaded' );
		}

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

		if ( ! extension_loaded( 'mbstring' ) || ! class_exists( 'ZxcvbnPhp\Zxcvbn' ) ) {
			return null;
		}

		if ( null === self::$zxcvbn ) {
			self::$zxcvbn = new \ZxcvbnPhp\Zxcvbn();
		}

		$result = self::$zxcvbn->passwordStrength( $password, $this->get_user_inputs( $user ) );

		return isset( $result['score'] ) ? (int) $result['score'] : null;
	}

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
			$user->user_url,
			$user->description,
		);

		$inputs = array();

		foreach ( $raw_values as $raw_value ) {
			if ( ! is_string( $raw_value ) || '' === $raw_value ) {
				continue;
			}

			$words = preg_replace( '/[^A-Za-z0-9_]/', ' ', $raw_value );

			if ( ! is_string( $words ) ) {
				continue;
			}

			foreach ( preg_split( '/\s+/', $words ) as $word ) {
				if ( 4 <= strlen( $word ) && ! in_array( $word, $inputs, true ) ) {
					$inputs[] = $word;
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
}
