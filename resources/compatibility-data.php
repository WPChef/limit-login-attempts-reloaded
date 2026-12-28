<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Compatibility data for the Debug tab.
 *
 * Shows which LLAR features work with which third-party plugins.
 * Values reflect the integration code in core/integrations/, the hooks in
 * core/LimitLoginAttempts.php and the "Compatible With" list in readme.txt.
 *
 * - 'both'  : compatible (green check). Also used when a feature is not
 *             applicable to a plugin (e.g. the plugin has no registration
 *             page of its own and keeps the WordPress core flow intact),
 *             because such a plugin cannot conflict with the feature.
 * - 'cloud' : compatible in Cloud mode only. Password recovery protection
 *             is cloud-only for every plugin. 2FA is not cloud-only.
 * - ''      : not supported yet (custom plugin flow replaces the form).
 *
 * 'password_health' is the Password Health Check notice shown after login.
 * WooCommerce and Ultimate Member are 'both' because their integrations render
 * the notice natively on their own account page — the wp-admin notice alone
 * never reaches their members, who are kept out of wp-admin — and both are
 * exercised end to end. MemberPress is 'both' for the same reason but was only
 * reviewed against its 1.12.10 sources: the plugin is commercial and absent
 * from the test stack. Wordfence, Sucuri and WPS Hide Login are 'both' because
 * they have no account page of their own to conflict with; that state is
 * reasoned from their code and is not covered by an end-to-end scenario.
 *
 * @return array
 */
return array(
	'WooCommerce'     => array(
		'login'           => 'both',
		'register'        => 'cloud',
		'password'        => 'cloud',
		'password_health' => 'both',
		'2fa'             => 'both',
		'gdpr'            => '',
		'error'           => 'both',
	),
	'MemberPress'     => array(
		'login'           => 'both',
		'register'        => '',
		'password'        => '',
		'password_health' => 'both',
		'2fa'             => 'both',
		'gdpr'            => '',
		'error'           => 'both',
	),
	'Ultimate Member' => array(
		'login'           => 'both',
		'register'        => '',
		'password'        => '',
		'password_health' => 'both',
		'2fa'             => 'both',
		'gdpr'            => '',
		'error'           => 'both',
	),
	'Wordfence'       => array(
		'login'           => 'both',
		'register'        => 'both',
		'password'        => 'cloud',
		'password_health' => 'both',
		'2fa'             => 'both',
		'gdpr'            => 'both',
		'error'           => 'both',
	),
	'Sucuri'          => array(
		'login'           => 'both',
		'register'        => 'both',
		'password'        => 'cloud',
		'password_health' => 'both',
		'2fa'             => 'both',
		'gdpr'            => 'both',
		'error'           => 'both',
	),
	'WPS Hide Login'  => array(
		'login'           => 'both',
		'register'        => 'both',
		'password'        => 'cloud',
		'password_health' => 'both',
		'2fa'             => 'both',
		'gdpr'            => 'both',
		'error'           => 'both',
	),
);
