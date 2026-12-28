<?php
/**
 * Inner markup of the front-end Password Health Check notice.
 *
 * Each integration wraps this fragment in its own native container: the
 * WooCommerce info notice, the Ultimate Member um-notice, the MemberPress
 * account message. Everything here is escaped, so the wrapper can be printed
 * by a plugin that kses-filters its notices (WooCommerce does).
 *
 * @var string $prefix        Notice prefix, already translated.
 * @var string $message       Plain-text reason, already translated.
 * @var string $cta_url       Native password screen of the integration.
 * @var string $cta_label     Call to action label.
 * @var string $dismiss_url   Current page plus the dismissal nonce.
 * @var string $dismiss_label Dismiss label.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<span class="llar-password-health-notice llar-password-health-notice--front">
	<strong><?php echo esc_html( $prefix ); ?></strong>
	<?php echo esc_html( $message ); ?>
	<a class="llar-password-health-notice-cta" href="<?php echo esc_url( $cta_url ); ?>"><?php echo esc_html( $cta_label ); ?></a>
	<a class="llar-password-health-notice-dismiss" href="<?php echo esc_url( $dismiss_url ); ?>"><?php echo esc_html( $dismiss_label ); ?></a>
</span>
