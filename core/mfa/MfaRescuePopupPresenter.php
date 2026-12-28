<?php
/**
 * MFA Rescue Popup Presenter
 *
 * Builds copy and flags for views/mfa-rescue-popup.php.
 * Template stays markup-only.
 *
 * @package LimitLoginAttempts
 */

namespace LLAR\Core\Mfa;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * View-model builder for the MFA rescue confirmation popup.
 */
class MfaRescuePopupPresenter {

	/**
	 * Build view variables for the rescue popup template.
	 *
	 * @param string $user_email Current user email (may be empty).
	 * @param string $profile_url Absolute URL to the user profile screen.
	 * @param string $site_domain Host of the site home URL.
	 * @return array{
	 *     site_domain: string,
	 *     has_email: bool,
	 *     email_test_copy_html: string
	 * }
	 */
	public static function get_view_vars( $user_email, $profile_url, $site_domain ) {
		$user_email  = is_string( $user_email ) ? $user_email : '';
		$profile_url = is_string( $profile_url ) ? $profile_url : '';
		$site_domain = is_string( $site_domain ) ? $site_domain : '';
		$has_email   = '' !== $user_email;

		if ( $has_email ) {
			$email_test_copy_html = wp_kses(
				sprintf(
					/* translators: 1: email address, 2: opening link tag to user profile, 3: closing link tag. */
					__( 'Send a test email to %1$s. You can %2$schange this address in your profile%3$s.', 'limit-login-attempts-reloaded' ),
					'<strong>' . esc_html( $user_email ) . '</strong>',
					'<a href="' . esc_url( $profile_url ) . '" target="_blank" rel="noopener noreferrer">',
					'</a>'
				),
				array(
					'strong' => array(),
					'a'      => array(
						'href'   => array(),
						'target' => array(),
						'rel'    => array(),
					),
				)
			);
		} else {
			$email_test_copy_html = esc_html__(
				'Your account has no email address. Please set an email in your profile; 2FA requires it to send codes.',
				'limit-login-attempts-reloaded'
			);
		}

		return array(
			'site_domain'          => $site_domain,
			'has_email'            => $has_email,
			'email_test_copy_html' => $email_test_copy_html,
		);
	}
}
