<?php
/**
 * Content Protection tab
 *
 * @var array $content_protection_settings
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit();
}

$settings = ( isset( $content_protection_settings ) && is_array( $content_protection_settings ) )
	? $content_protection_settings
	: array();

$form_action = (string) ( isset( $settings['form_action'] ) ? $settings['form_action'] : '' );
$ai_enabled  = ! empty( $settings['ai_crawlers_protection'] );
$ai_uas      = (string) ( isset( $settings['ai_crawlers_user_agents'] ) ? $settings['ai_crawlers_user_agents'] : '' );
?>

<div id="llar-setting-page" class="llar-admin">
	<form action="<?php echo esc_url( $form_action ); ?>" method="post">
		<div class="llar-settings-wrap">
			<h3 class="title_page">
				<img src="<?php echo esc_url( LLA_PLUGIN_URL . 'assets/css/images/icon-gears.png' ); ?>" alt="">
				<?php esc_html_e( 'Content Protection', 'limit-login-attempts-reloaded' ); ?>
			</h3>
			<div class="description-page">
				<?php esc_html_e( 'On this page, you can choose how your content is protected by default. You can override these settings when editing individual posts or pages.', 'limit-login-attempts-reloaded' ); ?>
			</div>

			<table class="llar-form-table">
				<tr>
					<td>
						<div class="llar-cp-card">
							<div class="llar-cp-field">
								<span class="llar-cp-field__label">
									<?php esc_html_e( 'Block AI Crawlers', 'limit-login-attempts-reloaded' ); ?>
									<span class="hint_tooltip-parent">
										<span class="dashicons dashicons-editor-help dashicons-secondary"></span>
										<div class="hint_tooltip">
											<div class="hint_tooltip-content">
												<?php esc_html_e( 'AI crawlers are bots that visit websites to collect content for AI services. Enable this option to block known AI crawlers from accessing your content.', 'limit-login-attempts-reloaded' ); ?>
											</div>
										</div>
									</span>
								</span>
								<label class="llar-cp-switch">
									<span class="screen-reader-text"><?php esc_html_e( 'Block AI Crawlers', 'limit-login-attempts-reloaded' ); ?></span>
									<input
										type="checkbox"
										id="llar_ai_crawlers_protection"
										name="ai_crawlers_protection"
										value="1"
										<?php checked( $ai_enabled ); ?> />
									<span class="llar-cp-switch__track"></span>
									<span class="llar-cp-switch__thumb"></span>
								</label>
							</div>
							<div class="llar-cp-field llar-cp-field--stack">
								<span class="llar-cp-field__label">
									<?php esc_html_e( 'AI Crawler User-Agent Keywords', 'limit-login-attempts-reloaded' ); ?>
									<span class="hint_tooltip-parent">
										<span class="dashicons dashicons-editor-help dashicons-secondary"></span>
										<div class="hint_tooltip">
											<div class="hint_tooltip-content">
												<?php esc_html_e( 'Visitors will be blocked if their User-Agent contains any of the keywords listed here. You can add or remove keywords as needed. One keyword per line.', 'limit-login-attempts-reloaded' ); ?>
											</div>
										</div>
									</span>
								</span>
								<textarea
									name="ai_crawlers_user_agents"
									rows="12"
									cols="50"
									class="large-text code textarea_border"
									aria-label="<?php esc_attr_e( 'AI Crawler User-Agent Keywords', 'limit-login-attempts-reloaded' ); ?>"><?php echo esc_textarea( $ai_uas ); ?></textarea>
							</div>
						</div>
					</td>
				</tr>
			</table>

			<p class="submit">
				<?php wp_nonce_field( 'limit-login-attempts-options' ); ?>
				<input class="button menu__item col button__orange"
					name="llar_update_content_protection"
					value="<?php esc_attr_e( 'Save Settings', 'limit-login-attempts-reloaded' ); ?>"
					type="submit"/>
			</p>
		</div>
	</form>
</div>
