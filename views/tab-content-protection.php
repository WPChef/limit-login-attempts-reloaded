<?php
/**
 * Content Protection tab
 */

use LLAR\Core\AiCrawlersProtection;
use LLAR\Core\Config;

if ( ! defined( 'ABSPATH' ) ) {
	exit();
}

/**
 * @var $this LLAR\Core\LimitLoginAttempts
 */

$ai_enabled = (int) Config::get( 'ai_crawlers_protection' ) === 1;
$ai_uas     = Config::get( 'ai_crawlers_user_agents' );
if ( ! is_string( $ai_uas ) || '' === $ai_uas ) {
	$ai_uas = AiCrawlersProtection::get_default_user_agents();
}
?>

<div id="llar-setting-page" class="llar-admin">
	<form action="<?php echo esc_url( $this->get_options_page_uri( 'content-protection' ) ); ?>" method="post">
		<div class="llar-settings-wrap">
			<h3 class="title_page">
				<img src="<?php echo esc_url( LLA_PLUGIN_URL . 'assets/css/images/icon-gears.png' ); ?>" alt="">
				<?php esc_html_e( 'Content Protection', 'limit-login-attempts-reloaded' ); ?>
			</h3>
			<div class="description-page">
				<?php esc_html_e( 'Protect post and page content from known AI crawlers using User-Agent matching.', 'limit-login-attempts-reloaded' ); ?>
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
							<?php esc_html_e( 'Block matching AI crawlers on posts and pages (global default)', 'limit-login-attempts-reloaded' ); ?>
						</label>
						<p class="description">
							<?php esc_html_e( 'Off by default. Individual posts can override this with On / Off / Default.', 'limit-login-attempts-reloaded' ); ?>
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
