<?php
/**
 * Content Protection post-editor meta box.
 *
 * Rendered by AiCrawlersProtection::render_meta_box() from the model built by
 * ContentProtectionPresenter::get_meta_box_view_vars(); the template only draws
 * the radios and their wrappers.
 *
 * @var array $content_protection_metabox input_name, nonce, nonce_field, field_label, choices, mode.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit();
}

$box = isset( $content_protection_metabox ) && is_array( $content_protection_metabox )
	? $content_protection_metabox
	: array();

$box_input_name  = isset( $box['input_name'] ) ? $box['input_name'] : '';
$box_nonce       = isset( $box['nonce'] ) ? $box['nonce'] : '';
$box_nonce_field = isset( $box['nonce_field'] ) ? $box['nonce_field'] : '';
$box_choices     = isset( $box['choices'] ) && is_array( $box['choices'] ) ? $box['choices'] : array();
$box_mode        = isset( $box['mode'] ) ? (string) $box['mode'] : '';

wp_nonce_field( $box_nonce, $box_nonce_field );
?>
<p class="llar-cp-mb__field-label"><?php echo esc_html( isset( $box['field_label'] ) ? $box['field_label'] : '' ); ?></p>
<div class="llar-cp-mb__choices">
	<?php foreach ( $box_choices as $choice ) : ?>
		<?php
		$choice_value = isset( $choice['value'] ) ? (string) $choice['value'] : '';
		$choice_label = isset( $choice['label'] ) ? (string) $choice['label'] : '';
		$choice_url   = isset( $choice['url'] ) ? (string) $choice['url'] : '';
		?>
		<label class="llar-cp-mb__choice">
			<input
				type="radio"
				name="<?php echo esc_attr( $box_input_name ); ?>"
				value="<?php echo esc_attr( $choice_value ); ?>"
				<?php checked( $box_mode, $choice_value ); ?> />
			<?php if ( '' !== $choice_url ) : ?>
				<a
					class="llar-cp-mb__default-link"
					href="<?php echo esc_url( $choice_url ); ?>"
					target="_blank"
					rel="noopener noreferrer"><?php echo esc_html( $choice_label ); ?></a>
			<?php else : ?>
				<?php echo esc_html( $choice_label ); ?>
			<?php endif; ?>
		</label>
	<?php endforeach; ?>
</div>
