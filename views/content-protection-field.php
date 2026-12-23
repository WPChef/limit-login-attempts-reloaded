<?php
/**
 * One Content Protection settings field: label with tooltip, then its control.
 *
 * Included once per element of $content_protection['fields'] by
 * views/tab-content-protection.php. Which fields exist, how they are named and
 * what they say comes from ContentProtectionPresenter — this file only knows
 * how a field is drawn.
 *
 * @var array $field Field descriptor (type, name, label, hint, plus control args).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit();
}

$field       = isset( $field ) && is_array( $field ) ? $field : array();
$field_type  = isset( $field['type'] ) ? (string) $field['type'] : '';
$field_name  = isset( $field['name'] ) ? (string) $field['name'] : '';
$field_label = isset( $field['label'] ) ? (string) $field['label'] : '';
$field_hint  = isset( $field['hint'] ) ? (string) $field['hint'] : '';
?>
<div class="llar-cp-field<?php echo empty( $field['stacked'] ) ? '' : ' llar-cp-field--stack'; ?>">
	<span class="llar-cp-field__label">
		<?php echo esc_html( $field_label ); ?>
		<?php if ( '' !== $field_hint ) : ?>
			<span class="hint_tooltip-parent">
				<span class="dashicons dashicons-editor-help dashicons-secondary"></span>
				<div class="hint_tooltip">
					<div class="hint_tooltip-content"><?php echo esc_html( $field_hint ); ?></div>
				</div>
			</span>
		<?php endif; ?>
	</span>
	<?php
	switch ( true ) {
		case 'switch' === $field_type:
			?>
			<label class="llar-cp-switch">
				<span class="screen-reader-text"><?php echo esc_html( $field_label ); ?></span>
				<input
					type="checkbox"
					id="llar_<?php echo esc_attr( $field_name ); ?>"
					name="<?php echo esc_attr( $field_name ); ?>"
					value="1"
					<?php checked( ! empty( $field['checked'] ) ); ?> />
				<span class="llar-cp-switch__track"></span>
				<span class="llar-cp-switch__thumb"></span>
			</label>
			<?php
			break;
		case 'textarea' === $field_type:
			?>
			<textarea
				name="<?php echo esc_attr( $field_name ); ?>"
				rows="<?php echo esc_attr( isset( $field['rows'] ) ? $field['rows'] : 10 ); ?>"
				cols="<?php echo esc_attr( isset( $field['cols'] ) ? $field['cols'] : 20 ); ?>"
				class="<?php echo esc_attr( isset( $field['input_class'] ) ? $field['input_class'] : '' ); ?>"
				aria-label="<?php echo esc_attr( $field_label ); ?>"><?php echo esc_textarea( isset( $field['value'] ) ? $field['value'] : '' ); ?></textarea>
			<?php
			break;
	}
	?>
</div>
