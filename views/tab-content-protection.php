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
				<?php esc_html_e( 'Protect public singular content and its REST API (posts/pages/oEmbed) from known AI crawlers using User-Agent matching. Requests without a User-Agent are blocked too. Feeds and archives are not blocked.', 'limit-login-attempts-reloaded' ); ?>
			</div>

			<h3 class="title_page">
				<?php esc_html_e( 'AI Crawlers Protection', 'limit-login-attempts-reloaded' ); ?>
			</h3>

			<table class="llar-form-table">
				<tr>
					<th scope="row" valign="middle">
						<?php esc_html_e( 'Enable protection', 'limit-login-attempts-reloaded' ); ?>
					</th>
					<td>
						<label>
							<input type="checkbox"
								name="ai_crawlers_protection"
								value="1"
								<?php checked( $ai_enabled ); ?> />
							<?php esc_html_e( 'Block matching AI crawlers on public content (global default)', 'limit-login-attempts-reloaded' ); ?>
						</label>
						<p class="description">
							<?php esc_html_e( 'Off by default. Applies to HTML singulars and REST reads of the same post types. Individual items can override with On / Off / Default. Feeds stay open.', 'limit-login-attempts-reloaded' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row" valign="top">
						<?php esc_html_e( 'Known User-Agents', 'limit-login-attempts-reloaded' ); ?>
					</th>
					<td>
						<textarea name="ai_crawlers_user_agents"
							rows="12"
							cols="50"
							class="large-text code"
							style="width:100%;max-width:560px;"><?php echo esc_textarea( $ai_uas ); ?></textarea>
						<p class="description">
							<?php esc_html_e( 'One User-Agent substring per line. Matching is case-insensitive.', 'limit-login-attempts-reloaded' ); ?>
						</p>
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
