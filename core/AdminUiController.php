<?php

namespace LLAR\Core;

use LLAR\Core\Digest\DigestUiController;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin menus, assets, and options page handling.
 */
class AdminUiController {

	/** Options page slug registered by the plugin. */
	const OPTIONS_PAGE_SLUG = 'limit-login-attempts';

	/** @var LimitLoginAttempts */
	private $plugin;

	/** Config option: curated extension slugs already seen site-wide. */
	private const EXTENSIONS_SEEN_OPTION = 'extensions_seen_slugs';

	/** @var string */
	private $options_page_slug;

	public function __construct( LimitLoginAttempts $plugin ) {
		$this->plugin            = $plugin;
		$this->options_page_slug = self::OPTIONS_PAGE_SLUG;

		// Before admin-header.php reads $title.
		add_action( 'admin_init', array( $this, 'ensure_options_screen_title' ) );
	}

	public function enqueue()
	{
		$plugin_data = get_plugin_data( LLA_PLUGIN_DIR . 'limit-login-attempts-reloaded.php' );

		wp_enqueue_style( 'lla-main', LLA_PLUGIN_URL . 'assets/css/limit-login-attempts.css', array(), $plugin_data['Version'] );

		if ( ! empty( $_REQUEST['page'] ) && $_REQUEST['page'] === $this->options_page_slug ) {

			$auto_update                = wp_create_nonce( 'llar-toggle-auto-update' );
			$app_setup                  = wp_create_nonce( 'llar-app-setup' );
			$account_policies           = wp_create_nonce( 'llar-strong-account-policies' );
			$block_country              = wp_create_nonce( 'llar-block_by_country' );
			$onboarding_reset           = wp_create_nonce( 'llar-action-onboarding-reset' );
			$dismiss_onboarding_popup   = wp_create_nonce( 'llar-dismiss-onboarding-popup' );
			$subscribe_email            = wp_create_nonce( 'llar-subscribe-email' );
			$close_premium_message      = wp_create_nonce( 'llar-close-premium-message' );
			$extension_install          = wp_create_nonce( 'llar-extension-install' );
			wp_enqueue_script( 'lla-main', LLA_PLUGIN_URL . 'assets/js/limit-login-attempts.js', array('jquery'), $plugin_data['Version'], false );
			wp_localize_script('lla-main', 'llar_vars', array(
				'nonce_auto_update'               => $auto_update,
				'nonce_app_setup'                 => $app_setup,
				'nonce_account_policies'          => $account_policies,
				'nonce_block_by_country'          => $block_country,
				'nonce_onboarding_reset'          => $onboarding_reset,
				'nonce_dismiss_onboarding_popup'  => $dismiss_onboarding_popup,
				'nonce_subscribe_email'           => $subscribe_email,
				'nonce_close_premium_message'     => $close_premium_message,
				// Used by onboarding reset so the redirect follows the registered page (admin.php vs options-general.php).
				'dashboard_url'                   => $this->get_options_page_uri( 'dashboard' ),
				'nonce_extension_install'         => $extension_install,
				'extension_installing_text'        => __( 'Installing...', 'limit-login-attempts-reloaded' ),
				'extension_active_text'            => __( 'Active', 'limit-login-attempts-reloaded' ),
				'msg_network_error'               => __( 'Network error', 'limit-login-attempts-reloaded' ),
			));

			global $wp_scripts, $wp_styles;
				
			if($wp_scripts && $wp_scripts->registered) {
				foreach($wp_scripts->registered as $handle => $script) {
					if(strpos($handle, 'jquery-confirm') !== false) {
						wp_dequeue_script($handle);
					}
				}
			}
				
			if($wp_styles && $wp_styles->registered) {
				foreach($wp_styles->registered as $handle => $style) {
					if(strpos($handle, 'jquery-confirm') !== false) {
						wp_dequeue_style($handle);
					}
				}
			}

			wp_enqueue_style( 'lla-jquery-confirm', LLA_PLUGIN_URL . 'assets/css/jquery-confirm.min.css' );
			wp_enqueue_script( 'lla-jquery-confirm', LLA_PLUGIN_URL . 'assets/js/jquery-confirm.min.js' );

			// Thickbox + plugin-install for the Extensions tab "Info" modal
			// (same pattern as Plugins → Add New details popup).
			wp_enqueue_script( 'plugin-install' );
			wp_enqueue_style( 'thickbox' );
			add_thickbox();
		}

	}

	public function login_page_enqueue()
	{
		if ( ! Config::get( 'gdpr' ) || isset( $_REQUEST['interim-login'] ) ) return;

		$plugin_data = get_plugin_data( LLA_PLUGIN_DIR . 'limit-login-attempts-reloaded.php' );

		wp_enqueue_style( 'llar-login-page-styles', LLA_PLUGIN_URL . 'assets/css/login-page-styles.css', array(), $plugin_data['Version'] );
		wp_enqueue_script( 'jquery' );
	}

	/**
	 * Add admin options page
	 */
	public function network_admin_menu()
	{
		if ( ! $this->plugin->has_capability ) return;

		add_submenu_page(
			'settings.php',
			'Limit Login Attempts',
			'Limit Login Attempts' . $this->menu_alert_icon() . $this->menu_mc_exhausted_icon() . $this->extensions_alert_icon(),
			LimitLoginAttempts::$capabilities,
			$this->options_page_slug,
			array( $this, 'options_page' ) );
	}

	private function get_submenu_items()
	{
		$active_app           = Config::get( Config::OPTION_ACTIVE_APP );
		$is_cloud_app_enabled = $active_app === 'custom';

		$submenu_items = array(
			array(
				'id'    => 'dashboard',
				'name'  => __( 'Dashboard', 'limit-login-attempts-reloaded' ),
				'url'   => '&tab=dashboard'
			),
			array(
				'id'    => 'settings',
				'name'  => __( 'Settings', 'limit-login-attempts-reloaded' ),
				'url'   => '&tab=settings'
			),
			array(
				'id'    => 'mfa',
				'name'  => __( '2FA', 'limit-login-attempts-reloaded' ),
				'url'   => '&tab=mfa'
			),
			array(
				'id'    => ContentProtectionPresenter::TAB_SLUG,
				'name'  => __( 'Content Protection', 'limit-login-attempts-reloaded' ),
				'url'   => '&tab=' . ContentProtectionPresenter::TAB_SLUG
			),
			$is_cloud_app_enabled
				? array(
				'id'    => 'logs-custom',
				'name'  => __( 'Login Firewall', 'limit-login-attempts-reloaded' ),
				'url'   => '&tab=logs-custom'
			)
				: array(
				'id'    => 'logs-local',
				'name'  => __( 'Logs', 'limit-login-attempts-reloaded' ),
				'url'   => '&tab=logs-local'
			),
			array(
				'id'    => 'debug',
				'name'  => __( 'Debug', 'limit-login-attempts-reloaded' ),
				'url'   => '&tab=debug'
			),
			array(
				'id'    => 'help',
				'name'  => __( 'Help', 'limit-login-attempts-reloaded' ),
				'url'   => '&tab=help'
			)
		);

		$submenu_items[] = array(
			'id'    => 'extensions',
			'name'  => __( 'Extensions', 'limit-login-attempts-reloaded' ) . $this->extensions_alert_icon(),
			'url'   => '&tab=extensions',
		);

		if ( ! $is_cloud_app_enabled ) {
			$submenu_items[] = array(
				'id'    => 'premium',
				'name'  => __( 'Premium', 'limit-login-attempts-reloaded' ),
				'url'   => '&tab=premium',
			);
		}

		return $submenu_items;
	}

	public function admin_menu()
	{
		if ( ! $this->plugin->has_capability ) return;

		global $submenu;

		switch ( true ) {
			case (bool) Config::get( 'show_top_level_menu_item' ):
				add_menu_page(
					'Limit Login Attempts',
					'Limit Login Attempts' . $this->menu_alert_icon() . $this->menu_mc_exhausted_icon() . $this->extensions_alert_icon(),
					LimitLoginAttempts::$capabilities,
					$this->options_page_slug,
					array( $this, 'options_page' ),
					'data:image/svg+xml;base64,' . base64_encode( $this->get_svg_logo_content() ),
					74
				);

				$is_cloud_app_enabled = Config::get( Config::OPTION_ACTIVE_APP ) === 'custom';
				$submenu_items = $this->get_submenu_items();

				$index = 1;
				foreach ( $submenu_items as $item ) {
					add_submenu_page(
						$this->options_page_slug,
						$item['name'],
						$item['name'],
						LimitLoginAttempts::$capabilities,
						$this->options_page_slug . $item['url'],
						array( $this, 'options_page' )
					);

					if ( ! empty ( $_GET['page'] ) && $_GET['page'] === $this->options_page_slug && ! empty( $_GET['tab'] ) && $_GET['tab'] === $item['id'] ) {
						$submenu[$this->options_page_slug][$index][4] = 'current';
					}
					$index++;
				}

				remove_submenu_page( $this->options_page_slug, $this->options_page_slug );

				if ( ! $is_cloud_app_enabled && isset( $submenu[$this->options_page_slug] ) ) {
					// Highlight the Premium submenu item (… Help, Extensions, Premium).
					$premium_key = null;

					foreach ( $submenu[$this->options_page_slug] as $key => $item ) {
						if ( ! empty( $item[2] ) && false !== strpos( $item[2], '&tab=premium' ) ) {
							$premium_key = $key;
							break;
						}
					}

					if ( null !== $premium_key ) {
						$submenu[$this->options_page_slug][$premium_key][4] =
							! empty( $submenu[$this->options_page_slug][$premium_key][4] )
								? $submenu[$this->options_page_slug][$premium_key][4] . ' llar-submenu-premium-item'
								: 'llar-submenu-premium-item';
					}
				}
				break;

			default:
				add_options_page(
					'Limit Login Attempts',
					'Limit Login Attempts' . $this->menu_alert_icon() . $this->menu_mc_exhausted_icon() . $this->extensions_alert_icon(),
					LimitLoginAttempts::$capabilities,
					$this->options_page_slug,
					array( $this, 'options_page' )
				);
				break;
		}
	}

	public function admin_bar_menu( $admin_bar )
	{

		if ( ! $this->plugin->has_capability ) return;

		$root_item_id = 'llar-root';
		$href = $this->plugin->get_options_page_uri();

		$admin_bar->add_node( array(
			'id'    => $root_item_id,
			'title' => __( 'LLAR', 'limit-login-attempts-reloaded' ) . $this->menu_alert_icon() . $this->menu_mc_exhausted_icon() . $this->extensions_alert_icon(),
			'href'  => $href,
		) );

		$submenu_items = $this->get_submenu_items();

		foreach ( $submenu_items as $item ) {

			$admin_bar->add_node( array(
				'parent'    => $root_item_id,
				'id'        => $root_item_id . '-' . $item['id'],
				'title'     => $item['name'],
				'href'      => $href . $item['url'],
			) );
		}

	}

	public function get_svg_logo_content()
	{
		return file_get_contents( LLA_PLUGIN_DIR . 'assets/img/logo.svg' );
	}

	private function menu_alert_icon()
	{

		if (
			! empty( $_COOKIE['llar_menu_alert_icon_shown'] )
			|| Config::get( Config::OPTION_ACTIVE_APP ) !== 'local'
			|| ! Config::get( 'show_warning_badge' )
		) {
			return '';
		}

		$retries_count = 0;
		$retries_stats = Config::get( 'retries_stats' );

		if ( $retries_stats ) {

			foreach ( $retries_stats as $key => $count ) {

				if ( is_numeric( $key ) && $key > strtotime( '-24 hours' ) ) {
					$retries_count += $count;
				} elseif ( ! is_numeric( $key ) && date_i18n( 'Y-m-d' ) === $key ) {
					$retries_count += $count;
				}
			}
		}

		if ( $retries_count < 100 ) {
			return '';
		}

		return ' <span class="update-plugins count-1 llar-alert-icon"><span class="plugin-count">1</span></span>';
	}

	/**
	 * Persist the current curated extension slugs as seen site-wide when any
	 * admin opens the Extensions tab. Must run before menu titles are built so
	 * both the sidebar and tab dots clear on that same request.
	 */
	public function mark_extensions_seen()
	{
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';

		if (
			! $this->plugin->has_capability
			|| $this->options_page_slug !== $page
			|| 'extensions' !== $tab
		) {
			return;
		}

		Config::update( self::EXTENSIONS_SEEN_OPTION, ExtensionsList::get_slugs() );
	}

	/**
	 * Orange unread dot for the LLAR menu / Extensions tab when no admin has
	 * opened Extensions yet or a curated slug is missing from the site-wide
	 * seen list.
	 *
	 * @return string HTML span or empty string
	 */
	private function extensions_alert_icon()
	{
		$seen_slugs = Config::get( self::EXTENSIONS_SEEN_OPTION );

		if ( ! is_array( $seen_slugs ) || array_diff( ExtensionsList::get_slugs(), $seen_slugs ) ) {
			$label = esc_attr__( 'New extensions available', 'limit-login-attempts-reloaded' );

			return ' <span class="llar-extensions-alert-icon" role="img" aria-label="' . $label . '"></span>';
		}

		return '';
	}

	/**
	 * Red dot icon shown while the active Cloud App (Micro Cloud)
	 * reports requests.exhausted, so the admin sees that cloud protection
	 * is paused even outside the plugin pages. Not dismissible and not
	 * gated by the "Display Menu Warning Icon" setting (that one only
	 * controls the local 100-attempts-per-day badge).
	 *
	 * @return string
	 */
	private function menu_mc_exhausted_icon()
	{
		if ( ! is_admin() ) {
			return '';
		}

		if ( Config::get( Config::OPTION_ACTIVE_APP ) !== 'custom' || ! LimitLoginAttempts::$cloud_app ) {
			return '';
		}

		if ( ! $this->plugin->info_is_exhausted() ) {
			return '';
		}

		return ' <span class="llar-mc-exhausted-icon"></span>';
	}

	public function setting_menu_alert_icon()
	{
		global $menu;

		if ( ! Config::get( 'show_top_level_menu_item' ) && ! empty( $menu[80][0] ) ) {

			$menu[80][0] .= $this->menu_alert_icon();
		}
	}

	public function network_setting_menu_alert_icon()
	{
		global $menu;

		if ( ! empty( $menu[25][0] ) ) {

			$menu[25][0] .= $this->menu_alert_icon();
		}
	}

	public function setting_menu_mc_exhausted_icon()
	{
		global $menu;

		if ( ! $this->plugin->has_capability ) return;

		if ( ! Config::get( 'show_top_level_menu_item' ) && ! empty( $menu[80][0] ) ) {

			$menu[80][0] .= $this->menu_mc_exhausted_icon();
		}
	}

	public function network_setting_menu_mc_exhausted_icon()
	{
		global $menu;

		if ( ! $this->plugin->has_capability ) return;

		if ( ! empty( $menu[25][0] ) ) {

			$menu[25][0] .= $this->menu_mc_exhausted_icon();
		}
	}

	/**
	 * Append the Extensions unread dot to the parent Settings menu when LLAR
	 * is nested there. Independent of "Display Menu Warning Icon".
	 */
	public function setting_menu_extensions_alert_icon()
	{
		global $menu;

		if ( ! $this->plugin->has_capability ) {
			return;
		}

		if ( ! Config::get( 'show_top_level_menu_item' ) && ! empty( $menu[80][0] ) ) {

			$menu[80][0] .= $this->extensions_alert_icon();
		}
	}

	/**
	 * Network-admin counterpart of setting_menu_extensions_alert_icon().
	 */
	public function network_setting_menu_extensions_alert_icon()
	{
		global $menu;

		if ( ! $this->plugin->has_capability ) {
			return;
		}

		if ( ! empty( $menu[25][0] ) ) {

			$menu[25][0] .= $this->extensions_alert_icon();
		}
	}

	/**
	 * Build the options page URI for a slug and optional tab.
	 *
	 * Shared by the instance getter and static callers (e.g. TrialLanding) so
	 * the admin.php vs options-general.php decision lives in one place.
	 *
	 * @param string       $options_page_slug Options page slug.
	 * @param string|false $tab               Optional tab slug; may carry a "#fragment"
	 *                                        suffix that is appended unencoded. Pass
	 *                                        false for the base options page URI.
	 * @return string
	 */
	public static function build_options_page_uri( $options_page_slug, $tab = false )
	{
		switch ( true ) {
			case is_network_admin():
				$uri = network_admin_url( 'settings.php?page=' . $options_page_slug );
				break;
			case (bool) Config::get( 'show_top_level_menu_item' ):
				$uri = admin_url( 'admin.php?page=' . $options_page_slug );
				break;
			default:
				// add_options_page registers under Settings → options-general.php
				$uri = admin_url( 'options-general.php?page=' . $options_page_slug );
				break;
		}

		if ( ! empty( $tab ) ) {
			$fragment = '';
			$parts    = explode( '#', $tab, 2 );

			if ( isset( $parts[1] ) ) {
				$tab      = $parts[0];
				$fragment = $parts[1];
			}

			if ( '' !== $tab ) {
				$uri = add_query_arg( 'tab', $tab, $uri );
			}

			if ( '' !== $fragment ) {
				$uri .= '#' . $fragment;
			}
		}

		return $uri;
	}

	/**
	 * Get the correct options page URI
	 *
	 * @param string|false $tab Optional tab slug; may carry a "#fragment" suffix
	 *                          that is appended unencoded. Pass false for the
	 *                          base options page URI.
	 * @return string
	 */
	public function get_options_page_uri( $tab = false )
	{
		return self::build_options_page_uri( $this->options_page_slug, $tab );
	}


	/**
	 * Fires after successful login
	 *
	 * @param $username
	 * @param $user
	 *
	 */
	public function limit_login_success( $username, $user ) {

		if ( ! LimitLoginAttempts::$cloud_app ) {
			return;
		}

		if ( ! empty( $username ) ) {

			$clean_url = '';
			if ( isset( $_SERVER['HTTP_REFERER'] ) ) {

				$referer_url = $_SERVER['HTTP_REFERER'];
				$referer_parsed = parse_url( $referer_url );

				$clean_url = isset( $referer_parsed['path']) ? $referer_parsed['path'] : '';
				$clean_url = trim( $clean_url, '/' );
			}

			$user = get_user_by('login', $username);

			$data = array(
				'ip'        => Helpers::get_all_ips(),
				'login'     => $username,
				'user_id'   => $user->ID,
				'gateway'   => Helpers::detect_gateway(),
				'roles'     => $user->roles,
				'agent'     => Helpers::sanitize_user_agent(),
				'url'       => $clean_url,
			);

			LimitLoginAttempts::$cloud_app->request( 'login', 'post', $data );
		}
	}


	
	
	/**
	 * Check if it is ok to login
	 *
	 * @param string $username Optional username from the auth hook.
	 * @return bool
	 * @throws Exception
	 */
	public function is_limit_login_ok( $username = '' )
	{
		return $this->local_lockout->is_limit_login_ok( $username );
	}


	/**
	 * Redirect browser to MFA app URL. Clears output buffers, then sends Location header or HTML fallback.
	 *
	 * @param string $url Redirect URL. It is validated and escaped by the handler.
	 */
	public static function mfa_redirect_to_url( $url ) {
		MfaFlowLoginHandler::redirect_to_url( $url );
	}

	/**
	 * For plugin UM
	 */
	public function um_limit_login_failed ()
	{
		global $um_limit_login_failed;

		do_action( 'login_errors', '' );
		$um_limit_login_failed = true;
	}

	/**
	 * Action when login attempt failed
	 *
	 * @param string $username Login username.
	 */
	public function limit_login_failed( $username ) {
		$this->local_lockout->limit_login_failed( $username );
	}

	/**
	 * Handle notification in event of lockout
	 *
	 * @param $user
	 * @return bool|void
	 */
	public function notify( $user ) {
		$this->local_lockout->notify( $user );
	}

	/**
	 * Email notification of lockout to admin (if configured)
	 *
	 * @param $user
	 */
	public function notify_email( $user )
	{
		$this->local_lockout->notify_email( $user );
	}

	/**
	 * Logging of lockout (if configured)
	 *
	 * @param $user_login
	 *
	 * @internal param $user
	 */
	public function notify_log( $user_login )
	{
		$this->local_lockout->notify_log( $user_login );
	}

	/**
	 * Check if IP is whitelisted.
	 *
	 * This function allow external ip whitelisting using a filter. Note that it can
	 * be called multiple times during the login process.
	 *
	 * Whitelisted IPs skip local retry increments and lockouts so they cannot
	 * burn a shared IPv6 /64 budget used by neighbours. Cloud paths likewise
	 * omit lockout_check when the early auth hook removes wp_login_failed.
	 *
	 * Example:
	 * function my_ip_whitelist($allow, $ip) {
	 *    return ($ip == 'my-ip') ? true : $allow;
	 * }
	 * add_filter('limit_login_whitelist_ip', 'my_ip_whitelist', 10, 2);
	 *
	 * @param null $ip
	 *
	 * @return bool
	 */
	public function is_ip_whitelisted( $ip = null )
	{
		return $this->ip_resolver->is_ip_whitelisted( $ip );
	}

	public function is_username_whitelisted( $username )
	{
		return $this->local_lockout->is_username_whitelisted( $username );
	}

	public function is_ip_blacklisted( $ip = null )
	{
		return $this->ip_resolver->is_ip_blacklisted( $ip );
	}

	public function is_username_blacklisted( $username )
	{
		return $this->local_lockout->is_username_blacklisted( $username );
	}

	/**
	 * Filter: allow login attempt? (called from wp_authenticate())
	 *
	 * @param $user WP_User
	 * @param $password
	 *
	 * @return WP_Error|WP_User
	 */
	public function wp_authenticate_user( $user, $password )
	{
		return $this->auth_handler->wp_authenticate_user( $user, $password );
	}

	/**
	 * Filter: add this failure to login page "Shake it!"
	 *
	 * @param $error_codes
	 *
	 * @return array
	 */
	public function failure_shake( $error_codes )
	{
		$error_codes[] = 'too_many_retries';
		$error_codes[] = 'username_blacklisted';

		return $error_codes;
	}

	/**
	 * Keep track of if user or password are empty, to filter errors correctly
	 *
	 * @param $user
	 * @param $username
	 * @param $password
	 */
	public function track_credentials( $user, $username, $password )
	{
		return $this->auth_handler->track_credentials( $user, $username, $password );
	}

	/**
	 * Construct informative error message
	 *
	 * @param string $username Optional username from the auth hook.
	 * @return string
	 * @throws Exception
	 */
	public function error_msg( $username = '' )
	{
		return $this->error_presenter->error_msg( $username );
	}

	/**
	 * When returning from MFA with llar_mfa_error, inject an error so WordPress outputs the red #login_error block.
	 *
	 * @param \WP_Error $errors      WP_Error object passed to login_header().
	 * @param string   $redirect_to  Redirect URL.
	 * @return \WP_Error
	 */
	public function inject_mfa_return_login_error( $errors, $redirect_to ) {
		return $this->error_presenter->inject_mfa_return_login_error( $errors, $redirect_to );
	}

	/**
	 * Fix up the error message before showing it
	 *
	 * @param $content
	 *
	 * @return string
	 */
	public function fixup_error_messages( $content )
	{
		return $this->error_presenter->fixup_error_messages( $content );
	}

	public function fixup_error_messages_wc( \WP_Error $error )
	{
		return $this->error_presenter->fixup_error_messages_wc( $error );
	}

	
	/**
	 * Get correct remote address
	 *
	 * @return string
	 *
	 */
	public function get_address()
	{
		return $this->ip_resolver->get_address();
	}


	/**
	 * Clean up old lockouts and retries, and save supplied arrays
	 *
	 * @param null $retries
	 * @param null $lockouts
	 * @param null $valid
	 */
	public function cleanup( $retries = null, $lockouts = null, $valid = null )
	{
		$this->local_lockout->cleanup( $retries, $lockouts, $valid );
	}

	/**
	 * Render admin options page
	 */
	public function options_page()
	{
		if ( ! empty( $_GET['tab'] ) && $_GET['tab'] === 'settings' ) {
			Config::use_local_options( ! is_network_admin() );
		}

		$this->plugin->get_local_lockout()->cleanup();

		if ( ! empty( $_POST ) ) {

			check_admin_referer( 'limit-login-attempts-options' );

			switch ( true ) {
				case is_network_admin():
					Config::update( 'allow_local_options', ! empty( $_POST['allow_local_options'] ) );
					break;
				case Helpers::is_network_mode():
					Config::update( 'use_local_options', empty( $_POST['use_global_options'] ) );
					break;
			}

			/* Should we clear log? */
			if ( isset( $_POST[ 'clear_log' ] ) ) {

				Config::update( Config::OPTION_LOGGED, array() );
				$this->plugin->show_message( __( 'Cleared IP log', 'limit-login-attempts-reloaded' ) );
			}

			/* Should we reset counter? */
			if ( isset( $_POST[ 'reset_total' ] ) ) {

				Config::update( 'lockouts_total', 0 );
				$this->plugin->show_message( __( 'Reset lockout count', 'limit-login-attempts-reloaded' ) );
			}

			/* Should we restore current lockouts? */
			if ( isset( $_POST[ 'reset_current' ] ) ) {

				Config::update( Config::OPTION_LOCKOUTS, array() );
				$this->plugin->show_message( __( 'Cleared current lockouts', 'limit-login-attempts-reloaded' ) );
			}

			/* Should we update options? */
			if ( isset( $_POST[ 'llar_update_dashboard' ] ) ) {

				$white_list_ips = ( ! empty( $_POST['lla_whitelist_ips'] ) ) ? explode("\n", str_replace("\r", "", stripslashes( $_POST['lla_whitelist_ips'] ) ) ) : array();

				if ( ! empty( $white_list_ips ) ) {

					foreach( $white_list_ips as $key => $ip ) {

						if( '' == $ip ) {
							unset( $white_list_ips[ $key ] );
						}
					}
				}

				Config::update('whitelist', $white_list_ips );

				$white_list_usernames = ( ! empty( $_POST['lla_whitelist_usernames'] ) ) ? explode("\n", str_replace("\r", "", stripslashes( $_POST['lla_whitelist_usernames'] ) ) ) : array();

				if ( ! empty( $white_list_usernames ) ) {

					foreach( $white_list_usernames as $key => $ip ) {

						if ( '' == $ip ) {

							unset( $white_list_usernames[ $key ] );
						}
					}
				}

				Config::update('whitelist_usernames', $white_list_usernames );

				$black_list_ips = ( ! empty( $_POST['lla_blacklist_ips'] ) ) ? explode("\n", str_replace("\r", "", stripslashes( $_POST['lla_blacklist_ips'] ) ) ) : array();

				if ( ! empty( $black_list_ips ) ) {

					foreach( $black_list_ips as $key => $ip ) {

						$range = array_map('trim', explode( '-', $ip ) );

						if ( count( $range ) > 1 && ( float )sprintf( "%u", ip2long( $range[0] ) ) > ( float )sprintf( "%u",ip2long( $range[1] ) ) ) {

							$this->plugin->show_message( sprintf ( __( 'The %s IP range is invalid', 'limit-login-attempts-reloaded' ), $ip ) );
						}

						if ( '' == $ip ) {

							unset( $black_list_ips[ $key ] );
						}
					}
				}

				Config::update('blacklist', $black_list_ips );

				$black_list_usernames = ( ! empty( $_POST['lla_blacklist_usernames'] ) ) ? explode("\n", str_replace("\r", "", stripslashes( $_POST['lla_blacklist_usernames'] ) ) ) : array();

				if ( ! empty( $black_list_usernames ) ) {

					foreach( $black_list_usernames as $key => $ip ) {

						if ( '' == $ip ) {
							unset( $black_list_usernames[ $key ] );
						}
					}
				}
				Config::update('blacklist_usernames', $black_list_usernames );

				Config::sanitize_options();

				$this->plugin->show_message( __( 'Settings saved.', 'limit-login-attempts-reloaded' ) );

			} elseif ( isset( $_POST[ 'llar_update_settings' ] ) ) {

				/* Should we support GDPR */
				if ( isset( $_POST[ 'gdpr' ] ) ) {

					Config::update( 'gdpr', 1 );
				} else {

					Config::update( 'gdpr', 0 );
				}

				Config::update('show_top_level_menu_item', ( isset( $_POST['show_top_level_menu_item'] ) ? 1 : 0 ) );
				Config::update('show_top_bar_menu_item', ( isset( $_POST['show_top_bar_menu_item'] ) ? 1 : 0 ) );
				Config::update('hide_dashboard_widget', ( isset( $_POST['hide_dashboard_widget'] ) ? 1 : 0 ) );
				Config::update('show_warning_badge', ( isset( $_POST['show_warning_badge'] ) ? 1 : 0 ) );

				Config::update('allowed_retries',           (int)$_POST['allowed_retries'] );
				Config::update('lockout_duration',    (int)$_POST['lockout_duration'] * 60 );
				Config::update('valid_duration',      (int)$_POST['valid_duration'] * 3600 );
				Config::update('allowed_lockouts',          (int)$_POST['allowed_lockouts'] );
				Config::update('long_duration',       (int)$_POST['long_duration'] * 3600 );
				Config::update('notify_email_after',        (int)$_POST['email_after'] );
				Config::update('gdpr_message',              sanitize_textarea_field( Helpers::deslash( $_POST['gdpr_message'] ) ) );
				Config::update('custom_error_message',      sanitize_textarea_field( Helpers::deslash( $_POST['custom_error_message'] ) ) );
				$admin_notify_email = isset( $_POST['admin_notify_email'] ) ? sanitize_email( wp_unslash( $_POST['admin_notify_email'] ) ) : '';
				if ( empty( $admin_notify_email ) ) {
					$this->plugin->show_message( __( 'Please enter a valid admin notification email.', 'limit-login-attempts-reloaded' ), true );
					$admin_notify_email = Config::get( 'admin_notify_email' );
				}
				Config::update('admin_notify_email',        $admin_notify_email );
				DigestUiController::save_settings_from_request();

				Config::update( Config::OPTION_ACTIVE_APP, sanitize_text_field( $_POST['active_app'] ) );

				$trusted_ip_origins = ( ! empty( $_POST['lla_trusted_ip_origins'] ) )
					? array_map( 'trim', explode( ',', sanitize_text_field( $_POST['lla_trusted_ip_origins'] ) ) )
					: array();

				if ( ! in_array( 'REMOTE_ADDR', $trusted_ip_origins ) ) {

					$trusted_ip_origins[] = 'REMOTE_ADDR';
				}

				Config::update('trusted_ip_origins', $trusted_ip_origins );

				$notify_methods = array();

				if ( isset( $_POST[ 'lockout_notify_email' ] ) ) {
					$notify_methods[] = 'email';
				}
				Config::update('lockout_notify', implode( ',', $notify_methods ) );

				Config::sanitize_options();

				if ( ! empty( $_POST['llar_app_settings'] ) && LimitLoginAttempts::$cloud_app ) {

					if ( ( $app_setup_code = Config::get( 'app_setup_code' ) ) && $setup_result = CloudApp::setup( strrev( $app_setup_code ) ) ) {

						if ( $setup_result['success'] && $active_app_config = $setup_result['app_config'] ) {

							foreach ( $_POST['llar_app_settings'] as $key => $value ) {

								if ( array_key_exists( $key, $active_app_config['settings'] ) ) {

									if ( ! empty( $active_app_config['settings'][$key]['options'] ) &&
									     ! in_array( $value, $active_app_config['settings'][$key]['options'] ) ) {

										continue;
									}

									$active_app_config['settings'][$key]['value'] = $value;
								}
							}

							Config::update( 'app_config', $active_app_config );
						}
					}
				}
				$this->plugin->show_message( __( 'Settings saved.', 'limit-login-attempts-reloaded' ) );
				$this->cloud_app_init();
				// App config / active app may have changed: do not reuse the
				// /info data and the exhausted flag fetched earlier in this request.
				$this->plugin->reset_info_cache();
				LimitLoginAttempts::clear_mc_exhausted_cache();
			} elseif ( isset( $_POST['llar_update_mfa_settings'] ) ) {
				// Handle MFA settings submission via controller (capability checked inside)
				if ( $this->mfa_controller ) {
					$show_popup = $this->mfa_controller->handle_settings_submission();
					if ( ! $show_popup ) {
						$this->plugin->show_message( __( 'Settings saved.', 'limit-login-attempts-reloaded' ) );
					}
				}
			}

			/* Should we update Content Protection options? The tab form saves through
			 * its own controller (nonce and capability checked inside), so it gets a
			 * flat branch of its own instead of another elseif here. */
			if ( isset( $_POST[ ContentProtectionPresenter::TAB_SUBMIT_NAME ] ) ) {
				$this->save_content_protection_settings();
			}
		}

		// Prepare roles data for MFA tab (before including view to ensure data is ready)
		// Check if we're on MFA tab (GET or POST with tab parameter, or default after form submit)
		$current_tab = 'settings';
		if ( isset( $_GET['tab'] ) && in_array( $_GET['tab'], LimitLoginAttempts::$allowed_tabs ) ) {
			$current_tab = sanitize_text_field( $_GET['tab'] );
		} elseif ( isset( $_POST['llar_update_mfa_settings'] ) ) {
			// After MFA form submit, we're still on MFA tab
			$current_tab = 'mfa';
		}

		$lockout_notify_items = explode( ',', (string) Config::get( 'lockout_notify' ) );
		$email_checked = in_array( 'email', $lockout_notify_items, true );
		$digest_notification_checkboxes = DigestUiController::get_notification_checkboxes();
		$content_protection = $this->get_content_protection_view_vars();
		$extensions_alert_icon = $this->extensions_alert_icon();

		// MFA tab data comes from get_settings_for_view() (single source in MfaSettingsManager)
		include_once LLA_PLUGIN_DIR . 'views/options-page.php';
	}

	/**
	 * Persist the Content Protection tab via its controller (nonce and
	 * capability are checked inside handle_settings_submission()).
	 *
	 * @return void
	 */
	private function save_content_protection_settings() {
		if ( ! $this->ai_crawlers_controller ) {
			return;
		}

		$this->ai_crawlers_controller->handle_settings_submission();
		$this->plugin->show_message( __( 'Settings saved.', 'limit-login-attempts-reloaded' ) );
	}

	/**
	 * View data for views/tab-dashboard.php. Delegates to DashboardRiskRenderer.
	 *
	 * @param string $active_app          Active app slug ('local'|'custom').
	 * @param bool   $is_active_app_custom Whether the cloud app is active.
	 * @param string $block_sub_group     Cloud plan name.
	 * @param bool   $is_exhausted        Cloud quota exhausted flag.
	 *
	 * @return array
	 */
	public function get_dashboard_view_vars( $active_app, $is_active_app_custom, $block_sub_group, $is_exhausted ) {
		return $this->plugin->get_dashboard_view_vars( $active_app, $is_active_app_custom, $block_sub_group, $is_exhausted );
	}

	/**
	 * View data for views/tab-logs-local.php.
	 *
	 * @return array
	 */
	public function get_logs_local_view_vars() {
		return ( new LocalLogsPresenter() )->get_view_vars();
	}

	/**
	 * View data for views/tab-content-protection.php (single source in ContentProtectionPresenter).
	 *
	 * @return array
	 */
	public function get_content_protection_view_vars() {
		if ( ! $this->ai_crawlers_controller ) {
			return array();
		}

		return $this->ai_crawlers_controller->get_settings_for_view(
			$this->get_options_page_uri( ContentProtectionPresenter::TAB_SLUG )
		);
	}

	/**
	 * View data for views/onboarding-popup.php.
	 *
	 * @return array
	 */
	public function get_onboarding_popup_view_vars() {
		return ( new OnboardingPopupPresenter() )->get_view_vars();
	}

	/**
	 * View data for views/micro-cloud-modal.php.
	 *
	 * @param string $tab Current plugin tab.
	 * @return array
	 */
	public function get_micro_cloud_modal_view_vars( $tab = 'dashboard' ) {
		return ( new MicroCloudModalPresenter() )->get_view_vars( $tab );
	}

	/**
	 * View data for views/app-widgets/login-attempts.php.
	 *
	 * @param bool $is_tab_dashboard Whether the widget renders on the dashboard tab.
	 *
	 * @return array
	 */
	public function get_login_attempts_widget_view_vars( $is_tab_dashboard ) {
		return ( new LoginAttemptsWidgetPresenter( $this->plugin ) )->get_view_vars( $is_tab_dashboard );
	}

	/**
	 * Render an admin notice view by key (e.g. 'auto-update', 'mfa-no-ssl').
	 *
	 * @param string $notice_key Notice identifier.
	 * @param array  $args       Variables to pass to the notice view.
	 * @return void
	 */

	/**
	 * Magic method: delegate method calls to the plugin instance
	 * for methods used in views (options-page.php, tab-*.php, etc.)
	 * that were originally on LimitLoginAttempts.
	 *
	 * @param string $name      Method name.
	 * @param array  $arguments Method arguments.
	 * @return mixed
	 */
	public function __call( $name, $arguments ) {
		if ( method_exists( $this->plugin, $name ) ) {
			return call_user_func_array( array( $this->plugin, $name ), $arguments );
		}
		trigger_error(
			sprintf( 'Call to undefined method %s::%s()', __CLASS__, esc_html( $name ) ),
			E_USER_ERROR
		);
	}

	/**
	 * Magic isset: delegate to plugin instance for properties accessible via __get.
	 *
	 * @param string $name Property name.
	 * @return bool
	 */
	public function __isset( $name ) {
		return property_exists( $this, $name ) || property_exists( $this->plugin, $name );
	}

	/**
	 * Magic setter: delegate property writes to the plugin instance.
	 *
	 * @param string $name  Property name.
	 * @param mixed  $value Property value.
	 * @return void
	 */
	public function __set( $name, $value ) {
		if ( property_exists( $this, $name ) ) {
			$ref = new \ReflectionProperty( $this, $name );
			$ref->setAccessible( true );
			$ref->setValue( $this, $value );
			return;
		}
		$this->plugin->$name = $value;
	}

	/**
	 * Magic getter: delegate to plugin instance for methods/properties
	 * used in views that were originally on LimitLoginAttempts.
	 *
	 * Uses reflection to access private properties of both this controller
	 * and the plugin instance.
	 *
	 * @param string $name Property name.
	 * @return mixed
	 */
	public function __get( $name ) {
		// First check own properties (e.g. $plugin reference for views)
		if ( property_exists( $this, $name ) ) {
			$ref = new \ReflectionProperty( $this, $name );
			$ref->setAccessible( true );
			return $ref->getValue( $this );
		}
		// Then delegate to plugin instance
		if ( property_exists( $this->plugin, $name ) ) {
			$ref = new \ReflectionProperty( $this->plugin, $name );
			$ref->setAccessible( true );
			return $ref->getValue( $this->plugin );
		}
		trigger_error(
			sprintf( 'Undefined property: %s::$%s', __CLASS__, esc_html( $name ) ),
			E_USER_NOTICE
		);
	}

	/**
	 * Set the screen title before admin-header.php calls strip_tags().
	 *
	 * The left menu registers this page on admin.php. Opening the same slug
	 * on another admin entry (options-general.php, or index.php after
	 * activation redirect) then leaves the global $title null, and
	 * PHP 8.1+ deprecates strip_tags( null ).
	 */
	public function ensure_options_screen_title() {
		global $title, $plugin_page;

		if ( empty( $plugin_page ) || $this->options_page_slug !== $plugin_page ) {
			return;
		}

		if ( ! empty( $title ) ) {
			return;
		}

		$title = __( 'Limit Login Attempts', 'limit-login-attempts-reloaded' );
	}

}
