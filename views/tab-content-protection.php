<?php
/**
 * Content Protection tab — draws the model from ContentProtectionPresenter.
 *
 * The tab title, description, the field set and the submit button all come from
 * $content_protection; this template decides only how they are laid out.
 *
 * @var array $content_protection form_action, nonce, page_icon, title, description, fields, submit.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit();
}

$view = isset( $content_protection ) && is_array( $content_protection )
	? $content_protection
	: array();

$view_fields = isset( $view['fields'] ) && is_array( $view['fields'] ) ? $view['fields'] : array();
$view_submit = isset( $view['submit'] ) && is_array( $view['submit'] ) ? $view['submit'] : array();
?>

<div id="llar-setting-page" class="llar-admin">
	<form action="<?php echo esc_url( isset( $view['form_action'] ) ? $view['form_action'] : '' ); ?>" method="post">
		<div class="llar-settings-wrap">
			<h3 class="title_page">
				<img src="<?php echo esc_url( isset( $view['page_icon'] ) ? $view['page_icon'] : '' ); ?>" alt="">
				<?php echo esc_html( isset( $view['title'] ) ? $view['title'] : '' ); ?>
			</h3>
			<div class="description-page"><?php echo esc_html( isset( $view['description'] ) ? $view['description'] : '' ); ?></div>

			<table class="llar-form-table">
				<tr>
					<td>
						<div class="llar-cp-card">
							<?php
							foreach ( $view_fields as $field ) {
								include LLA_PLUGIN_DIR . 'views/content-protection-field.php';
							}
							?>
						</div>
					</td>
				</tr>
			</table>

			<p class="submit">
				<?php wp_nonce_field( isset( $view['nonce'] ) ? $view['nonce'] : '' ); ?>
				<input class="<?php echo esc_attr( isset( $view_submit['class'] ) ? $view_submit['class'] : '' ); ?>"
					name="<?php echo esc_attr( isset( $view_submit['name'] ) ? $view_submit['name'] : '' ); ?>"
					value="<?php echo esc_attr( isset( $view_submit['label'] ) ? $view_submit['label'] : '' ); ?>"
					type="submit"/>
			</p>
		</div>
	</form>
</div>
