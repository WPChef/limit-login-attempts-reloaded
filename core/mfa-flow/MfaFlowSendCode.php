<?php

namespace LLAR\Core\MfaFlow;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * MFA flow: shared logic for sending verification code via the session's provider.
 * Used by both AJAX (admin-ajax.php) and REST API endpoints.
 * Endpoints accept POST with token, secret (send_email_secret), code in request body.
 * The same secret can be used to send the code multiple times (resend) until the session expires.
 * Actual delivery (email, SMS, etc.) is delegated to the provider registered for the session.
 *
 * @return array { 'success' => bool, 'http_status' => int, 'message' => string|null }
 */
class MfaFlowSendCode {

	/**
	 * Execute send-code: validate secret, resolve provider from session, send via provider, save OTP.
	 *
	 * @param string $token   Session token.
	 * @param string $secret  Send_code secret (from request body).
	 * @param string $code    Verification code to send and store.
	 * @param array  $context Optional. Keys: ip, browser, location (from request body).
	 * @return array { 'success' => bool, 'http_status' => int, 'message' => string|null }
	 */
	public static function execute( $token, $secret, $code, $context = array() ) {
		$store = new SessionStore();

		$session       = $store->get_session( $token );
		$stored_secret = $store->get_send_email_secret( $token );

		// Object-cache / multi-node miss can drop the dedicated send-secret
		// transient while the session (which also stores the same secret) remains.
		if ( null === $stored_secret ) {
			$session_secret = ( $session && isset( $session['secret'] ) && is_string( $session['secret'] ) )
				? $session['secret']
				: '';
			if ( '' !== $session_secret ) {
				$stored_secret = $session_secret;
				$store->save_send_email_secret( $token, $stored_secret );
				MfaFlowDebug::recovered( 'session_secret_fallback', $token );
			} else {
				MfaFlowDebug::forbidden(
					'no_send_secret',
					$token,
					array( 'session_present' => $session ? 1 : 0 )
				);
				return array(
					'success'     => false,
					'http_status' => 403,
					'message'     => 'Forbidden',
				);
			}
		}

		if ( ! self::secrets_equal( (string) $stored_secret, (string) $secret ) ) {
			MfaFlowDebug::forbidden( 'secret_mismatch', $token );
			return array(
				'success'     => false,
				'http_status' => 403,
				'message'     => 'Forbidden',
			);
		}

		if ( ! $session ) {
			MfaFlowDebug::forbidden( 'no_session', $token );
			return array(
				'success'     => false,
				'http_status' => 403,
				'message'     => 'Forbidden',
			);
		}

		$user_id = ! empty( $session['user_id'] ) ? (int) $session['user_id'] : 0;
		$user    = $user_id ? get_user_by( 'id', $user_id ) : get_user_by( 'login', isset( $session['username'] ) ? $session['username'] : '' );
		if ( ! $user || ! is_a( $user, 'WP_User' ) ) {
			return array(
				'success'     => true,
				'http_status' => 200,
				'message'     => null,
			);
		}

		$provider_id = isset( $session['provider_id'] ) ? $session['provider_id'] : 'llar';
		$provider    = MfaProviderRegistry::get( $provider_id );
		if ( ! $provider ) {
			return array(
				'success'     => false,
				'http_status' => 500,
				'message'     => 'Provider not available',
			);
		}

		$context = is_array( $context ) ? $context : array();
		$is_test = ! empty( $session['is_test'] );
		if ( $is_test ) {
			$context['subject'] = __( '[TEST] Verify your login', 'limit-login-attempts-reloaded' );
		}
		$result = $provider->send_code( $user, $code, $context );
		if ( ! empty( $result['success'] ) ) {
			if ( $is_test ) {
				// One-shot test: no OTP needed; drop session + admin token pointer.
				$store->delete_session( $token );
				$uid = ! empty( $session['user_id'] ) ? (int) $session['user_id'] : 0;
				if ( $uid > 0 ) {
					\LLAR\Core\MfaConstants::clear_test_email_token_pointer( $uid, (string) $token );
				}
			} else {
				$store->save_otp( $token, $code );
			}
			return array(
				'success'     => true,
				'http_status' => 200,
				'message'     => null,
			);
		}

		$message = isset( $result['message'] ) && is_string( $result['message'] ) ? $result['message'] : 'Failed to send code';
		return array(
			'success'     => false,
			'http_status' => 500,
			'message'     => $message,
		);
	}

	/**
	 * Timing-safe string compare without hash_equals() (PHP 5.6+), for the
	 * repo pre-commit PHPCompatibility 5.4 floor.
	 *
	 * @param string $known Stored secret.
	 * @param string $given Request secret.
	 * @return bool
	 */
	private static function secrets_equal( $known, $given ) {
		$known = (string) $known;
		$given = (string) $given;
		$len   = strlen( $known );
		if ( $len !== strlen( $given ) ) {
			return false;
		}
		$result = 0;
		for ( $i = 0; $i < $len; $i++ ) {
			$result |= ord( $known[ $i ] ) ^ ord( $given[ $i ] );
		}
		return 0 === $result;
	}
}
