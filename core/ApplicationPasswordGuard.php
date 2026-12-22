<?php

namespace LLAR\Core;

use LLAR\Core\MfaFlow\MfaFlowLoginHandler;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Application Password route: 2FA/lockout policy and REST failure accounting.
 *
 * Core authenticates Application Passwords outside wp_authenticate_user, so the
 * plugin's interactive MFA and lockout decisions have to be repeated for this
 * route. Keeping that policy here leaves LoginAuthenticationHandler focused on
 * the authenticate filter chain.
 */
class ApplicationPasswordGuard {

	/** @var LocalLockoutManager */
	private $local_lockout;

	/** @var MfaFlowLoginHandler */
	private $mfa_flow;

	/**
	 * @param LocalLockoutManager $local_lockout Lockout and allowlist state.
	 * @param MfaFlowLoginHandler $mfa_flow      MFA policy.
	 */
	public function __construct( LocalLockoutManager $local_lockout, MfaFlowLoginHandler $mfa_flow ) {
		$this->local_lockout = $local_lockout;
		$this->mfa_flow      = $mfa_flow;
	}

	/**
	 * Action: refuse an Application Password for a locked-out or 2FA-protected account.
	 *
	 * Application Passwords are authenticated by wp_authenticate_application_password(),
	 * which never runs the wp_authenticate_user filter: the 2FA decision has to be
	 * repeated here. Core fires this action after the password matched, hands over a
	 * WP_Error and fails authentication if that error holds anything afterwards
	 * (four arguments, mutated in place; the return value is ignored, since WP 5.6).
	 *
	 * Hooked at PHP_INT_MAX so a third-party refusal is already visible in the error
	 * and can still be exempted from the credential-failure budget.
	 *
	 * @param WP_Error      $error Authentication error.
	 * @param \WP_User|null $user  User the Application Password belongs to.
	 * @return void
	 */
	public function wp_authenticate_application_password_errors( $error, $user ) {
		if ( ! is_wp_error( $error ) ) {
			return;
		}

		$submitted = LoginAuthenticationHandler::get_api_submitted_login( $user );

		if ( $error->has_errors() ) {
			// This action only runs after the Application Password matched, so an
			// existing error is a post-password policy refusal — not bad credentials.
			if ( '' !== $submitted ) {
				LocalLockoutManager::mark_refusal_in_request( $submitted );
			}
			return;
		}

		// The lockout must gate API authentication too: the interactive chain
		// bails out early on an authenticated user, so without this a locked-out
		// IP could keep using Application Passwords while interactive logins are
		// refused.
		if ( is_a( $user, 'WP_User' ) && ! $this->local_lockout->is_api_auth_allowed( $submitted ) ) {
			$this->refuse_application_password( $error, $submitted );
			return;
		}

		// @todo The MFA policy is reached through the concrete MfaFlowLoginHandler;
		//       extract an interface if a second policy provider ever appears.
		if ( ! $this->mfa_flow->is_mfa_required_for_user( $user, $submitted ) ) {
			return;
		}

		$this->refuse_application_password( $error, $submitted );
	}

	/**
	 * Action: count a failed Application Password attempt toward lockout.
	 *
	 * Core fires this on every refused Application Password, including the plugin's
	 * own MFA refusal, but never fires wp_login_failed for direct REST validation —
	 * and REST Basic auth re-authenticates on every request. Without this hook,
	 * Application Password brute force over REST would escape the lockout entirely.
	 *
	 * XML-RPC is skipped here because wp_authenticate() already reaches
	 * wp_login_failed for the same attempt. REST and XML-RPC are also the only core
	 * app-password routes; the custom wp_authenticate() path is guarded by a separate
	 * per-identity marker to avoid counting the same attempt twice.
	 *
	 * @param WP_Error $error Authentication error.
	 * @return void
	 */
	public function application_password_failed_authentication( $error ) {
		if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
			return;
		}

		$username = LoginAuthenticationHandler::get_api_submitted_login();
		if ( '' === $username ) {
			return;
		}

		// Errors reaching this action without a credential failure code come from
		// policy/configuration (for example application_passwords_disabled), or from
		// a third-party post-password constraint. They must not burn the budget for
		// a password check that was never wrong. Plugin refusals from
		// wp_authenticate_application_password_errors use the per-identity mark.
		if (
			! is_wp_error( $error )
			|| ! array_intersect( LoginAuthenticationHandler::auth_failure_codes(), $error->get_error_codes() )
		) {
			return;
		}

		if ( LocalLockoutManager::is_application_password_failure_counted( $username ) ) {
			return;
		}

		// A plugin's own refusal is not a completed credential failure, so only a
		// genuinely processed attempt may block later accounting for this identity.
		$already_refused = LocalLockoutManager::was_refusal_marked_in_request( $username );
		$this->local_lockout->limit_login_failed( $username, $error );

		if ( ! $already_refused ) {
			LocalLockoutManager::mark_application_password_failure_counted( $username );
		}
	}

	/**
	 * Add core's own wrong-password verdict and exempt the attempt from counting.
	 *
	 * @param WP_Error $error     Authentication error.
	 * @param string   $submitted Submitted identifier.
	 * @return void
	 */
	private function refuse_application_password( $error, $submitted ) {
		$error->add(
			'incorrect_password',
			__( 'The provided password is an invalid application password.' )
		);

		if ( '' !== $submitted ) {
			LocalLockoutManager::mark_refusal_in_request( $submitted );
		}
	}
}
