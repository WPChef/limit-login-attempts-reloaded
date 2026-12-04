<?php
/**
 * @var string $message     Plain-text reason, already translated.
 * @var string $profile_url Edit profile URL, password section anchor.
 * @var string $dismiss_url admin-post URL carrying the dismiss nonce.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="notice notice-warning llar-password-health-notice">
	<p>
		<strong><?php esc_html_e( 'Limit Login Attempts Reloaded:', 'limit-login-attempts-reloaded' ); ?></strong>
		<?php echo esc_html( $message ); ?>
		<a class="button button-primary" href="<?php echo esc_url( $profile_url ); ?>"><?php esc_html_e( 'Update Password', 'limit-login-attempts-reloaded' ); ?></a>
		<a class="button button-link llar-password-health-notice-dismiss" href="<?php echo esc_url( $dismiss_url ); ?>"><?php esc_html_e( 'Dismiss', 'limit-login-attempts-reloaded' ); ?></a>
	</p>
</div>
