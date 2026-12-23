<?php

namespace LLAR\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Content Protection presentation model: settings tab, editor meta box, list column.
 *
 * Templates render what this class returns; they do not decide which controls
 * exist or what they say (SRP: AiCrawlersProtection keeps hooks, storage and
 * blocking, views keep markup).
 */
class ContentProtectionPresenter {

	const TAB_SLUG          = 'content-protection';
	const TAB_NONCE_ACTION  = 'limit-login-attempts-options';
	const TAB_SUBMIT_NAME   = 'llar_update_content_protection';
	const PROTECTION_INPUT  = 'ai_crawlers_protection';
	const USER_AGENTS_INPUT = 'ai_crawlers_user_agents';
	const META_NONCE_ACTION = 'llar_ai_crawlers_meta';
	const META_NONCE_FIELD  = 'llar_ai_crawlers_meta_nonce';
	const META_INPUT_NAME   = 'llar_block_ai_crawlers';
	const PAGE_ICON         = 'assets/css/images/icon-gears.png';
	const FINGERPRINT_ICON  = 'assets/img/icon-fingerprint.svg';

	/**
	 * Feature name shared by the tab title and the meta box heading.
	 *
	 * @return string
	 */
	public static function tab_label() {
		return __( 'Content Protection', 'limit-login-attempts-reloaded' );
	}

	/**
	 * View vars for views/tab-content-protection.php.
	 *
	 * @param string $form_action Form action URL (carries the tab parameter).
	 * @param array  $settings    Stored values: ai_crawlers_protection, ai_crawlers_user_agents.
	 * @return array
	 */
	public function get_tab_view_vars( $form_action, array $settings ) {
		$block_label = __( 'Block AI Crawlers', 'limit-login-attempts-reloaded' );

		return array(
			'form_action' => (string) $form_action,
			'nonce'       => self::TAB_NONCE_ACTION,
			'page_icon'   => LLA_PLUGIN_URL . self::PAGE_ICON,
			'title'       => self::tab_label(),
			'description' => __( 'On this page, you can choose how your content is protected by default. You can override these settings when editing individual posts or pages.', 'limit-login-attempts-reloaded' ),
			'fields'      => array(
				array(
					'type'    => 'switch',
					'name'    => self::PROTECTION_INPUT,
					'label'   => $block_label,
					'hint'    => __( 'AI crawlers are bots that visit websites to collect content for AI services. Enable this option to block known AI crawlers from accessing your content.', 'limit-login-attempts-reloaded' ),
					'checked' => ! empty( $settings[ self::PROTECTION_INPUT ] ),
				),
				array(
					'type'        => 'textarea',
					'name'        => self::USER_AGENTS_INPUT,
					'label'       => __( 'AI Crawler User-Agent Keywords', 'limit-login-attempts-reloaded' ),
					'hint'        => __( 'Visitors will be blocked if their User-Agent contains any of the keywords listed here. You can add or remove keywords as needed. One keyword per line.', 'limit-login-attempts-reloaded' ),
					'value'       => isset( $settings[ self::USER_AGENTS_INPUT ] ) ? (string) $settings[ self::USER_AGENTS_INPUT ] : '',
					'stacked'     => true,
					'rows'        => 12,
					'cols'        => 50,
					'input_class' => 'large-text code textarea_border',
				),
			),
			'submit'      => array(
				'name'  => self::TAB_SUBMIT_NAME,
				'label' => __( 'Save Settings', 'limit-login-attempts-reloaded' ),
				'class' => 'button menu__item col button__orange',
			),
		);
	}

	/**
	 * View vars for views/content-protection-metabox.php.
	 *
	 * Choice values mirror the stored meta values (AiCrawlersProtection::META_*);
	 * they are passed in $mode, so only the label texts live here.
	 *
	 * @param string $mode             Stored per-post mode: default|on|off.
	 * @param bool   $global_enabled   Whether the global toggle is on.
	 * @param string $tab_url          Content Protection tab URL for the Default option.
	 * @return array
	 */
	public function get_meta_box_view_vars( $mode, $global_enabled, $tab_url ) {
		$on = __( 'On', 'limit-login-attempts-reloaded' );

		return array(
			'input_name'  => self::META_INPUT_NAME,
			'nonce'       => self::META_NONCE_ACTION,
			'nonce_field' => self::META_NONCE_FIELD,
			'field_label' => __( 'Block AI Crawlers', 'limit-login-attempts-reloaded' ),
			'choices'     => array(
				array(
					'value' => 'default',
					// The link shows what "Default" currently means, e.g. "Default (On)".
					'label' => sprintf(
						/* translators: %s: On/Off — the global Content Protection value. */
						__( 'Default (%s)', 'limit-login-attempts-reloaded' ),
						$global_enabled ? $on : __( 'Off', 'limit-login-attempts-reloaded' )
					),
					'url'   => $tab_url,
				),
				array(
					'value' => 'on',
					'label' => $on,
					'url'   => '',
				),
				array(
					'value' => 'off',
					'label' => __( 'Off', 'limit-login-attempts-reloaded' ),
					'url'   => '',
				),
			),
			'mode'        => (string) $mode,
		);
	}

	/**
	 * Meta box heading (the fingerprint is CSS, so the text stays plain).
	 *
	 * @return string
	 */
	public function get_meta_box_title() {
		return self::tab_label();
	}

	/**
	 * List-table header cell: fingerprint icon only, text in title/aria-label.
	 *
	 * @return string
	 */
	public function get_column_header_html() {
		return sprintf(
			'<span class="llar-cp-col llar-cp-col--header" title="%1$s" aria-label="%1$s"><img src="%2$s" alt=""></span>',
			esc_attr__( 'Content Protection', 'limit-login-attempts-reloaded' ),
			esc_url( LLA_PLUGIN_URL . self::FINGERPRINT_ICON )
		);
	}

	/**
	 * Print the list-table cell: robot glyph, green when the post is protected.
	 *
	 * Escaping happens inline so the template output stays sniff-clean.
	 *
	 * @param bool $is_protected Whether blocking is effective for the post.
	 * @return void
	 */
	public function print_column_cell( $is_protected ) {
		printf(
			'<span class="llar-cp-col llar-cp-col--%1$s" title="%2$s" aria-label="%2$s"><span class="llar-cp-col__bot"></span></span>',
			$is_protected ? 'on' : 'off',
			esc_attr__( 'Block AI Crawlers', 'limit-login-attempts-reloaded' )
		);
	}
}
