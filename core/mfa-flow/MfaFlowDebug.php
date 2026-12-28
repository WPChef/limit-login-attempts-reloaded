<?php
/**
 * WP_DEBUG-only diagnostics for the MFA flow.
 *
 * phpcs:disable WordPress.Files.FileName -- PSR-4 class name matches the file.
 */

namespace LLAR\Core\MfaFlow;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Never logs secrets: a session token is reduced to an 8-character prefix.
 */
class MfaFlowDebug {

	/**
	 * Log which send-code branch answered 403.
	 *
	 * @param string   $reason          Branch id: missing_token, missing_secret, missing_token_and_secret,
	 *                                  no_send_secret, secret_mismatch, no_session.
	 * @param string   $token           Session token (optional; only prefix is logged).
	 * @param int|null $session_present Optional. 0|1 when known (e.g. no_send_secret).
	 * @return void
	 */
	public static function forbidden( $reason, $token = '', $session_present = null ) {
		if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
			return;
		}
		$extra = '';
		if ( null !== $session_present ) {
			$extra = ', session_present=' . ( (int) $session_present ? '1' : '0' );
		}
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- gated by WP_DEBUG.
		error_log(
			sprintf(
				'LLAR MFA send-code Forbidden: %s (token_prefix=%s%s)',
				is_string( $reason ) ? $reason : 'unknown',
				self::token_prefix( $token ),
				$extra
			)
		);
	}

	/**
	 * Log a recoverable miss after the request secret matched session['secret'].
	 *
	 * @param string $reason Branch id: session_secret_fallback.
	 * @param string $token  Session token (optional; only prefix is logged).
	 * @return void
	 */
	public static function recovered( $reason, $token = '' ) {
		if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
			return;
		}
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- gated by WP_DEBUG.
		error_log(
			sprintf(
				'LLAR MFA send-code recovered: %s (token_prefix=%s, session_present=1)',
				is_string( $reason ) ? $reason : 'unknown',
				self::token_prefix( $token )
			)
		);
	}

	/**
	 * Log when a transient persist failed during handshake / test-email prepare.
	 *
	 * @param string $what  What failed to persist: send_secret, session.
	 * @param string $token Session token (optional; only prefix is logged).
	 * @return void
	 */
	public static function persist_failed( $what, $token = '' ) {
		if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
			return;
		}
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- gated by WP_DEBUG.
		error_log(
			sprintf(
				'LLAR MFA persist failed: %s (token_prefix=%s)',
				is_string( $what ) ? $what : 'unknown',
				self::token_prefix( $token )
			)
		);
	}

	/**
	 * @param string $token Session token.
	 * @return string
	 */
	private static function token_prefix( $token ) {
		if ( is_string( $token ) && '' !== $token ) {
			return substr( $token, 0, 8 );
		}
		return '';
	}
}
