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
	 * @param string               $reason  Branch id: missing_token, missing_secret, missing_token_and_secret,
	 *                                      no_send_secret, secret_mismatch, no_session.
	 * @param string               $token   Session token (optional; only prefix is logged).
	 * @param array<string, mixed> $context Optional. Extra non-secret fields (e.g. session_present => 0|1).
	 * @return void
	 */
	public static function forbidden( $reason, $token = '', $context = array() ) {
		if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
			return;
		}
		$prefix = self::token_prefix( $token );
		$extra  = self::format_context( $context );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- gated by WP_DEBUG.
		error_log(
			sprintf(
				'LLAR MFA send-code Forbidden: %s (token_prefix=%s%s)',
				is_string( $reason ) ? $reason : 'unknown',
				$prefix,
				$extra
			)
		);
	}

	/**
	 * Log a recoverable miss (e.g. send-secret transient gone, session secret used).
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

	/**
	 * @param array<string, mixed> $context Context map.
	 * @return string Leading ", key=value" fragments (may be empty).
	 */
	private static function format_context( $context ) {
		if ( ! is_array( $context ) || empty( $context ) ) {
			return '';
		}
		$parts = array();
		foreach ( $context as $key => $value ) {
			if ( ! is_string( $key ) || '' === $key ) {
				continue;
			}
			if ( is_bool( $value ) ) {
				$parts[] = $key . '=' . ( $value ? '1' : '0' );
			} elseif ( is_int( $value ) || is_float( $value ) ) {
				$parts[] = $key . '=' . $value;
			} elseif ( is_string( $value ) && '' !== $value ) {
				// Never log values that look like secrets/tokens.
				if ( strlen( $value ) > 32 ) {
					continue;
				}
				$parts[] = $key . '=' . $value;
			}
		}
		return $parts ? ', ' . implode( ', ', $parts ) : '';
	}
}
