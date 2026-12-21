<?php // phpcs:ignore WordPress.Files.FileName -- legacy CamelCase filename kept for BC; autoload/includes map it explicitly.

namespace LLAR\Core;

use Exception;
use IXR_Error;
use LLAR\Core\Digest\DigestDispatcher;
use LLAR\Core\Digest\DigestRetriesController;
use LLAR\Core\Digest\DigestScheduler;
use LLAR\Core\Digest\DigestUiController;
use LLAR\Core\Http\Http;
use LLAR\Core\Dashboard\DashboardRiskRenderer;
use LLAR\Core\Integrations\BaseIntegration;
use LLAR\Core\Integrations\IntegrationManager;
use LLAR\Core\MfaFlow\MfaFlowLoginHandler;
use LLAR\Core\MfaFlow\MfaRestApi;
use LLAR\Core\Interfaces\OptionsPageUriProvider;
use WP_Error;
use WP_User;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LimitLoginAttempts implements OptionsPageUriProvider {

	/**
	 * Cookie the leave-review script sets before the option is persisted.
	 */
	const REVIEW_NOTICE_COOKIE = 'llar_review_notice_shown';

	/**
	 * Admin options page slug
	 * @var string
	 */
	private $options_page_slug = 'limit-login-attempts';

	/**
	 * Errors messages
	 *
	 * @var array
	 */
	public $_errors = array(); // phpcs:ignore PSR2.Classes.PropertyDeclaration.Underscore -- underscore name kept for BC; public property on the global plugin object.

	public $all_errors_array = array();

	/**
	 * custom error
	 * @var string
	 */
	public $custom_error = '';

	/**
	 * User blocking
	 * @var boolean
	 */
	public $user_blocking = false;
	public $user_empty    = false;

	/**
	 * Registration error messages
	 * @var string
	 */
	public $error_messages = '';

	/**
	 * Additional login errors messages that we need to show
	 *
	 * @var array
	 */
	public $other_login_errors = array();

	/**
	 * Current app object
	 *
	 * @var CloudApp
	 */
	public static $cloud_app = null;

	/**
	 * Integration manager for third-party plugins
	 *
	 * @var IntegrationManager
	 */
	private $integration_manager = null;

	private $info_data      = array();
	private $info_attempted = false;

	/**
	 * MFA manager instance (MfaManager: MfaBackupCodes, MfaEndpoint, MfaSettings, MfaValidator).
	 *
	 * @var \LLAR\Core\Mfa\MfaManager
	 */
	private $mfa_controller = null;

	/**
	 * Admin notices controller (renders notice views for options page).
	 *
	 * @var \LLAR\Core\AdminNoticesController
	 */
	private $admin_notices_controller = null;

	/**
	 * Detects a page-cached / optimizer-stripped login page (probe + AJAX + self-check).
	 *
	 * @var LoginPageCacheDetector
	 */
	private $login_page_cache_detector = null;

	/** @var IpAddressResolver */
	private $ip_resolver = null;

	/** @var CloudAclService */
	private $cloud_acl = null;

	/** @var LocalLockoutManager */
	private $local_lockout = null;

	/** @var DashboardRiskRenderer */
	private $dashboard_renderer = null;

	/** @var LoginAuthenticationHandler */
	private $auth_handler = null;

	/** @var MfaFlowLoginHandler */
	private $mfa_flow_login = null;

	/** @var LoginErrorPresenter */
	private $error_presenter = null;

	/** @var RegistrationLimiter */
	private $registration_limiter = null;

	/** @var AdminUiController */
	private $admin_ui = null;

	/**
	 * Request-scoped cache: hook callback -> reflection file path (avoids repeated Reflection API).
	 *
	 * @var array
	 */
	private static $hook_callback_source_file_cache = array();

	/**
	 * Request-scoped cache: normalized source file path -> plugin metadata (avoids repeated get_plugins scans).
	 *
	 * @var array
	 */
	private static $hook_source_file_plugin_cache = array();

	/**
	 * Pending flash message to display on options page (e.g. "Settings saved").
	 * Rendered via AdminNoticesController when options-page is loaded.
	 *
	 * @var array|null Keys: 'msg', 'is_error'. Null when none.
	 */
	public $pending_admin_message = null;

	/**
	 * Class instance accessible in other classes
	 *
	 * @var LimitLoginAttempts
	 */
	public static $instance;

	/**
	 * Capabilities to work with a plugin
	 *
	 * @var string
	 */
	public static $capabilities = 'llar_admin';
	public $has_capability      = false;


	/**
	 * Priority for the late authenticate safety net.
	 *
	 * @temporary WP 7.0 compat — remove after WP 7.1 release or when auth flow is stable.
	 */
	const LATE_AUTH_PRIORITY = 99990;

	/**
	 * @temporary WP 7.0 compat — single source of truth for auth failure WP_Error codes.
	 * TODO: Remove after WP 7.1 release or when auth flow is stable.
	 *
	 * @var array
	 */
	private static $auth_failure_codes = array( 'invalid_username', 'invalid_email', 'incorrect_password', 'authentication_failed' );

	/**
	 * Cached results of WP version checks.
	 *
	 * @var array
	 */
	private static $wp_version_cache = array();

	/**
	 * Check whether the current WordPress version is at least $version. Result is cached.
	 *
	 * @param string $version Minimum version to compare against (e.g. '6.9', '7.0').
	 * @return bool
	 */
	public static function is_wp_at_least( $version ) {
		if ( ! isset( self::$wp_version_cache[ $version ] ) ) {
			$current                            = preg_replace( '/[^0-9.].*/', '', Helpers::get_wordpress_version() );
			self::$wp_version_cache[ $version ] = version_compare( $current, $version, '>=' );
		}
		return self::$wp_version_cache[ $version ];
	}

	/**
	 * Reset per-request static guards for persistent PHP runtimes (Swoole, FrankenPHP).
	 * $wp_version_cache is intentionally NOT reset — WP version does not change between requests.
	 */
	public static function reset_request_guards() {
		LocalLockoutManager::reset_failed_login_recorded_in_request();
		LocalLockoutManager::reset_refusal_in_request();
		LoginAuthenticationHandler::reset_request_login();
		MfaFlowLoginHandler::reset_handshake_guard();

		if ( self::$instance ) {
			self::$instance->reset_info_cache();
		}
	}


	/**
	 * Allowed tabs for options page
	 */
	public static $allowed_tabs = array( 'logs-local', 'logs-custom', 'settings', 'mfa', 'debug', 'premium', 'extensions', 'help' );

	/**
	 * Check if a role is an admin role
	 *
	 * @param string $role_key Role key (e.g., 'administrator')
	 * @param string $role_name Role display name (e.g., 'Administrator') - optional, deprecated, not used
	 * @return bool True if role is admin-related
	 */
	public static function is_admin_role( $role_key, $role_name = '' ) {
		// Validate input
		if ( ! is_string( $role_key ) || empty( $role_key ) ) {
			return false;
		}

		// Primary check: exact match for administrator role
		if ( 'administrator' === $role_key ) {
			return true;
		}

		// Secondary check: verify role has admin capabilities (most reliable method)
		$role = get_role( $role_key );
		if ( $role && $role->has_cap( 'manage_options' ) ) {
			return true;
		}

		// Fallback: check if role key is exactly 'admin' (common custom admin role name)
		// Note: We don't check $role_name to avoid false positives (e.g., 'admin_peter' user name)
		if ( 'admin' === strtolower( $role_key ) ) {
			return true;
		}

		return false;
	}

	private $plans = array(
		'default'    => array(
			'name' => 'Free',
			'rate' => 10,
		),
		'free'       => array(
			'name' => 'Micro Cloud',
			'rate' => 20,
		),
		'trial'      => array(
			'rate' => 20,
		),
		'personal'   => array(
			'name' => 'Personal',
			'rate' => 25,
		),
		'premium'    => array(
			'name' => 'Premium',
			'rate' => 30,
		),
		'plus'       => array(
			'name' => 'Premium +',
			'rate' => 40,
		),
		'pro'        => array(
			'name' => 'Professional',
			'rate' => 50,
		),
		'business'   => array(
			'name' => 'Business',
			'rate' => 55,
		),
		'agency_pro' => array(
			'name' => 'Agency',
			'rate' => 60,
		),
	);

	public function __construct() {
		self::$instance = $this;

		// The trial plan name derives from TRIAL_DAYS (property initializers
		// cannot call methods, so it is set here).
		$this->plans['trial']['name'] = self::trial_plan_name();

		Config::init();
		Http::init();

		// Initialize integrations manager
		$this->integration_manager = new IntegrationManager( $this );

		$this->admin_notices_controller = new AdminNoticesController();
		$this->ip_resolver              = new IpAddressResolver();
		$this->cloud_acl                = new CloudAclService();
		$whitelist_checker              = new WhitelistBlacklistChecker( $this->ip_resolver );
		$notification_service           = new LockoutNotificationService( $this->ip_resolver, $this );
		$cleanup_service                = new LockoutCleanupService();
		$this->local_lockout            = new LocalLockoutManager(
			$this->ip_resolver,
			$this->cloud_acl,
			$this,
			$whitelist_checker,
			$notification_service,
			$cleanup_service
		);
		$this->error_presenter          = new LoginErrorPresenter( $this, $this->cloud_acl, $this->local_lockout, $this->ip_resolver );
		$this->mfa_flow_login           = new MfaFlowLoginHandler( $this->ip_resolver, $this->local_lockout, $this->cloud_acl );
		$this->auth_handler             = new LoginAuthenticationHandler(
			$this,
			$this->cloud_acl,
			$this->local_lockout,
			$this->ip_resolver,
			$this->mfa_flow_login,
			$this->error_presenter
		);
		$this->dashboard_renderer       = new DashboardRiskRenderer( $this, $this->local_lockout );
		$this->registration_limiter     = new RegistrationLimiter( $this );
		$this->admin_ui                 = new AdminUiController( $this );

		$this->hooks_init();
		$this->setup();
		$this->cloud_app_init();

		// Initialize MFA (dependency injection: MfaBackupCodes, MfaEndpoint, MfaSettings)
		$payload_storage      = \LLAR\Core\Mfa\RescuePayloadStorage\RescuePayloadStorageSelector::get_storage();
		$mfa_backup_codes     = new \LLAR\Core\Mfa\MfaBackupCodes( $payload_storage );
		$mfa_endpoint         = new \LLAR\Core\Mfa\MfaEndpoint( $mfa_backup_codes, $payload_storage );
		$mfa_settings         = new \LLAR\Core\Mfa\MfaSettings();
		$this->mfa_controller = new \LLAR\Core\Mfa\MfaManager( $mfa_backup_codes, $mfa_endpoint, $mfa_settings, $payload_storage );
		$this->mfa_controller->register();

		( new Shortcodes() )->register();
		( new Ajax() )->register();

		$this->login_page_cache_detector = new LoginPageCacheDetector();
		$this->login_page_cache_detector->register();
	}

	/**
	 * @return IntegrationManager|null
	 */
	public function get_integration_manager() {
		return $this->integration_manager;
	}

	/**
	 * Login identifier from active integration (MemberPress, Woo, etc.).
	 *
	 * @return string
	 */
	public function get_integration_login_identifier() {
		if ( $this->integration_manager ) {
			return $this->integration_manager->get_login_identifier();
		}
		return '';
	}

	/**
	 * @return AdminNoticesController
	 */
	public function get_admin_notices_controller() {
		return $this->admin_notices_controller;
	}

	/**
	 * @return LoginPageCacheDetector
	 */
	public function get_login_page_cache_detector() {
		return $this->login_page_cache_detector;
	}

	/**
	 * @return LocalLockoutManager
	 */
	public function get_local_lockout() {
		return $this->local_lockout;
	}

	/**
	 * Register wp hooks and filters
	 */
	public function hooks_init() {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ), 999 );
		add_action( 'login_enqueue_scripts', array( $this, 'login_page_enqueue' ) );
		add_filter( 'limit_login_whitelist_ip', array( $this, 'check_whitelist_ips' ), 10, 2 );
		add_filter( 'limit_login_whitelist_usernames', array( $this, 'check_whitelist_usernames' ), 10, 2 );
		add_filter( 'limit_login_blacklist_ip', array( $this, 'check_blacklist_ips' ), 10, 2 );
		add_filter( 'limit_login_blacklist_usernames', array( $this, 'check_blacklist_usernames' ), 10, 2 );

		add_filter( 'illegal_user_logins', array( $this, 'register_user_blacklist' ), 999 );
		add_filter( 'um_custom_authenticate_error_codes', array( $this, 'ultimate_member_register_error_codes' ) );

		// TODO: Temporary turn off the holiday warning.
		//add_action( 'admin_notices', array( $this, 'show_enable_notify_notice' ) );

		add_action( 'admin_notices', array( $this, 'render_leave_review_admin_notice' ) );
		add_action( 'admin_init', array( $this, 'consume_review_notice_cookie' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_leave_review_notice_script' ) );
		add_action( 'admin_notices', array( $this, 'render_php_vulnerable_admin_notice' ) );
		add_action( 'network_admin_notices', array( $this, 'render_php_vulnerable_admin_notice' ) );

		add_action( 'admin_print_scripts-toplevel_page_limit-login-attempts', array( $this, 'load_admin_scripts' ) );
		add_action( 'admin_print_scripts-settings_page_limit-login-attempts', array( $this, 'load_admin_scripts' ) );
		add_action( 'admin_print_scripts-index.php', array( $this, 'load_admin_scripts' ) );

		add_action( 'admin_init', array( $this, 'dashboard_page_redirect' ), 9999 );
		add_action( 'admin_init', array( $this, 'onboarding_redirect_to_dashboard' ), 5 );
		add_action( 'admin_init', array( $this, 'setup_cookie' ), 10 );

		add_action( 'login_footer', array( $this, 'login_page_gdpr_message' ) );

		add_action( 'login_footer', array( $this, 'login_page_render_js' ), 9999 );
		add_action( 'wp_footer', array( $this, 'login_page_render_js' ), 9999 );

		if ( ! Config::get( 'hide_dashboard_widget' ) ) {
			add_action( 'wp_dashboard_setup', array( $this, 'register_dashboard_widgets' ) );
		}

		add_action( 'login_form_register', array( $this, 'llar_submit_login_form_register' ), 10 );
		add_filter( 'registration_errors', array( $this, 'llar_submit_registration_errors' ), 10, 3 );

		register_activation_hook( LLA_PLUGIN_FILE, array( $this, 'activation' ) );

		add_action( 'upgrader_process_complete', array( $this, 'after_plugin_update' ), 10, 2 );
	}

	/**
	 * Runs when the plugin is activated
	 */
	public function activation() {
		Helpers::persist_stored_plugin_version();

		if ( ! Config::exists( 'activation_timestamp' ) ) {
			set_transient( 'llar_dashboard_redirect', true, 30 );
		}

		Config::apply_digest_defaults_on_fresh_activation();
	}

	/**
	 * After this plugin is updated from wp-admin, persist the new file version.
	 *
	 * @param \WP_Upgrader $upgrader Upgrader instance (unused).
	 * @param array        $options  Context: action, type, plugins, etc.
	 * @return void
	 */
	public function after_plugin_update( $upgrader, $options ) {
		if ( ! isset( $options['type'], $options['action'] ) || 'update' !== $options['action'] || 'plugin' !== $options['type'] ) {
			return;
		}
		if ( empty( $options['plugins'] ) || ! is_array( $options['plugins'] ) ) {
			return;
		}
		if ( ! in_array( LLA_PLUGIN_BASENAME, $options['plugins'], true ) ) {
			return;
		}

		$old_version = (string) Config::get( 'plugin_version' );
		Helpers::persist_stored_plugin_version();
		$new_version = (string) Config::get( 'plugin_version' );

		if ( $old_version !== $new_version ) {
			if ( '' !== $old_version ) {
				Config::ensure_digest_defaults_for_existing_site();
			}

			/**
			 * Fires after LLAR plugin version is persisted post-update.
			 *
			 * @param string $old_version Previously stored version (may be empty).
			 * @param string $new_version Newly stored version.
			 */
			do_action( 'llar_plugin_version_updated', $old_version, $new_version );
		}
	}


	public function setup_cookie() {
		if ( empty( $_GET['page'] ) || $_GET['page'] !== $this->options_page_slug ) { // phpcs:ignore WordPress.Security.NonceVerification -- read-only routing check, no state change.

			return;
		}

		$cookie_name = 'llar_menu_alert_icon_shown';

		if ( empty( $_COOKIE[ $cookie_name ] ) ) {
			setcookie( $cookie_name, '1', strtotime( 'tomorrow' ) );
		}
	}

	public function register_dashboard_widgets() {

		if ( ! $this->has_capability ) {
			return;
		}

		wp_add_dashboard_widget(
			'llar_stats_widget',
			__( 'Limit Login Attempts Reloaded', 'limit-login-attempts-reloaded' ),
			array( $this, 'dashboard_widgets_content' ),
			null,
			null,
			'normal',
			'high'
		);
	}

	public function dashboard_widgets_content() {
		$vars = $this->dashboard_renderer->build_dashboard_widget_vars();
		extract( $vars, EXTR_SKIP ); // phpcs:ignore WordPress.PHP.DontExtract -- template variables for the dashboard widget view, EXTR_SKIP prevents overwriting locals.
		include LLA_PLUGIN_DIR . 'views/admin-dashboard-widgets.php';
	}





	/**
	 * Get failed login attempts count for the last 24 hours in local mode.
	 *
	 * @return int
	 */
	public function get_local_retries_count_for_last_day() {
		return $this->local_lockout->get_local_retries_count_for_last_day();
	}






	/**
	 * Build data for failed attempts circle widget.
	 *
	 * Local mode: risk color bands by retries (0 / 1–99 / 100–299 / 300+). Custom Cloud: always green
	 * indicator; retries count only (no risk band styling).
	 *
	 * @param bool        $is_active_app_custom Cloud mode flag.
	 * @param bool|string $is_exhausted         Cloud exhausted flag (unused for donut styling; kept for callers).
	 * @param string      $block_sub_group      Cloud plan name (unused for donut styling; kept for callers).
	 * @param string      $setup_code           App setup code.
	 * @param string      $upgrade_premium_url  Premium upgrade URL.
	 * @param bool|array  $api_stats            Cloud API stats.
	 * @param bool        $info_has_valid_data  Whether cloud plan data is valid.
	 *
	 * @return array
	 */
	public function get_failed_attempts_circle_data( $is_active_app_custom, $is_exhausted, $block_sub_group, $setup_code, $upgrade_premium_url, $api_stats, $info_has_valid_data = false ) {
		return $this->dashboard_renderer->get_failed_attempts_circle_data( $is_active_app_custom, $is_exhausted, $block_sub_group, $setup_code, $upgrade_premium_url, $api_stats, $info_has_valid_data );
	}

	/**
	 * View data for the dashboard tab template (views/tab-dashboard.php).
	 *
	 * @param string $active_app           Active app slug ('local'|'custom').
	 * @param bool   $is_active_app_custom Whether the cloud app is active.
	 * @param string $block_sub_group      Cloud plan name.
	 * @param bool   $is_exhausted         Cloud quota exhausted flag.
	 *
	 * @return array
	 */
	public function get_dashboard_view_vars( $active_app, $is_active_app_custom, $block_sub_group, $is_exhausted ) {
		return $this->dashboard_renderer->build_dashboard_tab_vars( $active_app, $is_active_app_custom, $block_sub_group, $is_exhausted );
	}

	/**
	 * Redirect to dashboard page after installed
	 */
	public function dashboard_page_redirect() {
		if (
			! get_transient( 'llar_dashboard_redirect' )
			|| isset( $_GET['activate-multi'] ) || is_network_admin() // phpcs:ignore WordPress.Security.NonceVerification -- plugin activation request, no nonce exists at activation time.
		) {
			return;
		}

		delete_transient( 'llar_dashboard_redirect' );

		wp_safe_redirect( admin_url( 'index.php?page=' . $this->options_page_slug ) );
		exit();
	}

	/**
	 * Redirect to dashboard when onboarding is not completed yet (so onboarding can start on any plugin page).
	 * Runs on admin_init before any output to avoid "headers already sent" when using wp_safe_redirect().
	 */
	public function onboarding_redirect_to_dashboard() {
		if ( empty( $_GET['page'] ) || $this->options_page_slug !== $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification -- read-only routing check, no state change.
			return;
		}
		$tab = isset( $_GET['tab'] ) ? sanitize_text_field( wp_unslash( $_GET['tab'] ) ) : 'dashboard'; // phpcs:ignore WordPress.Security.NonceVerification -- read-only tab routing.
		if ( 'dashboard' === $tab ) {
			return;
		}
		if ( Config::get( 'onboarding_popup_shown' ) ) {
			return;
		}
		if ( 'custom' === Config::get( Config::OPTION_ACTIVE_APP ) && self::$cloud_app ) {
			return;
		}
		$setup_code = Config::get( 'app_setup_code' );
		if ( ! empty( $setup_code ) ) {
			return;
		}
		wp_safe_redirect( $this->get_options_page_uri( 'dashboard' ) );
		exit;
	}

	/**
	 * Hook 'plugins_loaded'
	 */
	public function setup() {
		$activation_timestamp = Config::get( 'activation_timestamp' );
		if ( ! $activation_timestamp ) {

			// Write time when the plugin is activated
			Config::update( 'activation_timestamp', time() );
		}

		$notify_notice_timestamp = Config::get( 'notice_enable_notify_timestamp' );
		if ( ! $notify_notice_timestamp ) {

			// Write time when the plugin is activated
			Config::update( 'notice_enable_notify_timestamp', strtotime( '-32 day' ) );
		}

		if ( ! self::is_wp_at_least( '5.5' ) ) {
			Config::update( 'auto_update_choice', 0 );
		}

		// Load translations and defaults in a WP-version-safe way.
		add_action( 'init', array( $this, 'load_plugin_textdomain_in_time' ) );

		// Reset per-request static guards for persistent runtimes (Swoole/FrankenPHP).
		add_action( 'init', array( __CLASS__, 'reset_request_guards' ), 0 );

		$this->register_mfa_providers();
		DigestScheduler::bootstrap();
		DigestDispatcher::bootstrap();

		// Check if installed old plugin
		$this->check_original_installed();

		// Setup default plugin options // phpcs:ignore Squiz.PHP.CommentedOutCode -- prose comment, not commented-out code.
		//$this->sanitize_options();

		// Must run before admin_menu builds titles (admin_init is too late).
		add_action( 'admin_menu', array( $this, 'mark_extensions_seen' ), 1 );
		add_action( 'network_admin_menu', array( $this, 'mark_extensions_seen' ), 1 );

		add_action( 'wp_login_failed', array( $this, 'limit_login_failed' ), 10, 2 );
		add_filter( 'wp_authenticate_user', array( $this, 'wp_authenticate_user' ), 99999, 2 );
		add_action( 'wp_authenticate_application_password_errors', array( $this, 'wp_authenticate_application_password_errors' ), 99999, 2 );
		add_action( 'application_password_failed_authentication', array( $this, 'application_password_failed_authentication' ), 10, 1 );
		add_action( 'wp_login', array( $this, 'limit_login_success' ), 10, 2 );

		add_filter( 'shake_error_codes', array( $this, 'failure_shake' ) );
		add_filter( 'wp_login_errors', array( $this, 'inject_mfa_return_login_error' ), 10, 2 );
		add_filter( 'wp_login_errors', array( $this, 'normalize_login_error_code' ), 20, 2 );
		add_action( 'login_errors', array( $this, 'fixup_error_messages' ) );
		// hook for the plugin UM
		add_action( 'um_submit_form_errors_hook_login', array( $this, 'um_limit_login_failed' ) );

		if ( Helpers::is_network_mode() ) {
			add_action( 'network_admin_menu', array( $this, 'network_admin_menu' ) );

			add_action( 'network_admin_menu', array( $this, 'network_setting_menu_mc_exhausted_icon' ), 11 );
			add_action( 'network_admin_menu', array( $this, 'network_setting_menu_extensions_alert_icon' ), 11 );

			if ( Config::get( 'show_warning_badge' ) ) {
				add_action( 'network_admin_menu', array( $this, 'network_setting_menu_alert_icon' ) );
			}
		}

		if ( Helpers::allow_local_options() ) {
			add_action( 'admin_menu', array( $this, 'admin_menu' ) );

			add_action( 'admin_menu', array( $this, 'setting_menu_mc_exhausted_icon' ), 11 );
			add_action( 'admin_menu', array( $this, 'setting_menu_extensions_alert_icon' ), 11 );

			if ( Config::get( 'show_top_bar_menu_item' ) ) {
				add_action( 'admin_bar_menu', array( $this, 'admin_bar_menu' ), 999 );
			}

			if ( Config::get( 'show_warning_badge' ) ) {
				add_action( 'admin_menu', array( $this, 'setting_menu_alert_icon' ) );
			}
		}

		// Add notices for XMLRPC request
		add_filter( 'xmlrpc_login_error', array( $this, 'xmlrpc_error_messages' ) );

		/*
		 * Primary auth chain: guard at lowest priority, then early ACL/blacklist,
		 * credentials tracking, late error fallback, and final lockout safety net.
		 */
		add_filter( 'authenticate', array( $this, 'authenticate_guard_filter' ), -9999, 3 );
		add_action( 'authenticate', array( $this, 'track_credentials' ), 1, 3 ); // to replace the deprecated wp_authenticate hook
		add_action( 'authenticate', array( $this, 'authenticate_filter' ), 0, 3 );

		/**
		 * BuddyPress unactivated user account message fix
		 * Wordfence error message fix
		 */
		add_action( 'authenticate', array( $this, 'authenticate_filter_errors_fix' ), 35, 3 );

		// @temporary WP 7.0 compat — late safety net.
		// TODO: Remove after WP 7.1 release or when auth flow is stable.
		if ( self::is_wp_at_least( '7.0' ) ) {
			add_filter( 'authenticate', array( $this, 'authenticate_late_lockout_check' ), self::LATE_AUTH_PRIORITY, 3 );
		}

		add_filter( 'plugin_action_links_' . LLA_PLUGIN_BASENAME, array( $this, 'add_action_links' ) );

		// "Start Your 7-Day Free Trial" popup behind every non-onboarding CTA.
		TrialStartPopup::init();

		// Plain dashboard return: server-side activation + success toast.
		add_action( 'admin_init', array( 'LLAR\Core\TrialLanding', 'maybe_activate_dashboard_return' ) );

		// MFA flow callback: llar_mfa=1&token=...&code=... // phpcs:ignore Squiz.PHP.CommentedOutCode -- query-string documentation, not commented-out code.
		add_action( 'init', array( $this, 'mfa_flow_callback' ), 1 );
		add_action( 'init', array( 'LLAR\Core\Digest\DigestStorage', 'register_post_type' ) );
		add_filter( 'query_vars', array( $this, 'add_mfa_flow_query_var' ) );
		MfaRestApi::register();

		$role = get_role( 'administrator' );

		if ( $role && ! $role->has_cap( self::$capabilities ) ) {

			$role->add_cap( self::$capabilities );
		}

		$this->has_capability = ( current_user_can( 'manage_options' ) || current_user_can( self::$capabilities ) );
	}


	/**
	 * Initialize i18n and plugin defaults.
	 *
	 * WordPress 6.9+ (including 7.x) uses JIT translation loading and no longer needs
	 * explicit `load_plugin_textdomain()` calls. Older WordPress versions still rely on it.
	 *
	 * @return void
	 */
	public function load_plugin_textdomain_in_time() {
		if ( ! self::is_wp_at_least( '6.9' ) ) {
			load_plugin_textdomain( 'limit-login-attempts-reloaded', false, basename( LLA_PLUGIN_DIR ) . '/languages' );
		}

		Config::init_defaults();
	}

	public function login_page_gdpr_message() {

		if ( ! Config::get( 'gdpr' ) || isset( $_REQUEST['interim-login'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- read-only display condition on the login page.
			return;
		}

		?>
		<div id="llar-login-page-gdpr">
			<div class="llar-login-page-gdpr__message"><?php echo do_shortcode( stripslashes( Config::get( 'gdpr_message' ) ) ); ?></div>
			<div class="llar-login-page-gdpr__close" onclick="document.getElementById('llar-login-page-gdpr').style.display = 'none';">
				&times;
			</div>
		</div>
		<?php
	}

	public function login_page_render_js() {
		// Never render the attempts-left counter for allowlisted logins.
		$render_login = isset( $_REQUEST['log'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['log'] ) ) : '';
		if ( $this->local_lockout->is_login_allowlisted( $render_login ) ) {
			return;
		}
		global $limit_login_just_lockedout, $limit_login_nonempty_credentials, $um_limit_login_failed;

		$llar_mfa_error = isset( $_GET['llar_mfa_error'] ) ? sanitize_text_field( wp_unslash( $_GET['llar_mfa_error'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- sanitized read-only error flag set by this plugin's own redirect.
		// Same error output as failed login for any MFA redirect (session_expired, code_invalid, etc.).
		$show_mfa_return_error = ( '' !== $llar_mfa_error );

		if ( Config::get( Config::OPTION_ACTIVE_APP ) === 'local' && ! $limit_login_nonempty_credentials && ! $show_mfa_return_error ) {
			return;
		}

		$custom_error         = Config::get( 'custom_error_message' );
		$late_hook_errors     = ! empty( $this->all_errors_array['late_hook_errors'] ) ? $this->all_errors_array['late_hook_errors'] : false;
		$is_wp_login_page     = isset( $_POST['log'] ); // phpcs:ignore WordPress.Security.NonceVerification -- wp-login form POST, presence check only; core login form has no nonce.
		$is_custom_login_page = $this->integration_manager->is_custom_login_page();

		// Only shown for llar_mfa_error returns: the visitor already passed the
		// password step, so the two-factor copy must not claim a wrong password.
		$mfa_return_message = MfaFlowLoginHandler::refusal_message();
		if ( ( $limit_login_nonempty_credentials && ( $is_wp_login_page || $is_custom_login_page || $um_limit_login_failed ) ) || $show_mfa_return_error ) :
			ob_start();
			?>
				;( function( $ ) {
					let ajaxUrlObj = new URL( <?php echo wp_json_encode( esc_url_raw( admin_url( 'admin-ajax.php' ) ) ); ?> );
					let um_limit_login_failed = `<?php echo esc_js( isset( $um_limit_login_failed ) ? $um_limit_login_failed : '' ); ?>`;
					let late_hook_errors = <?php echo wp_json_encode( wp_kses_post( ( $late_hook_errors ) ) ); ?>;
					let custom_error = <?php echo wp_json_encode( nl2br( esc_html( $custom_error ) ) ); ?>;
					let llar_mfa_return_error = <?php echo $show_mfa_return_error ? 'true' : 'false'; ?>;
					let llar_mfa_return_message = <?php echo wp_json_encode( wp_kses_post( $mfa_return_message ) ); ?>;

					ajaxUrlObj.protocol = location.protocol;

					$.post( ajaxUrlObj.toString(), {
						action: 'get_remaining_attempts_message',
						sec: '<?php echo esc_js( wp_create_nonce( 'llar-get-remaining-attempts-message' ) ); ?>'
					}, function( response ) {
						if ( llar_mfa_return_error ) {
							if ( response.success && response.data ) {
								notification_login_page( response.data + ( custom_error.length ? '<br /><br />' + custom_error : '' ) );
							} else {
								notification_login_page( llar_mfa_return_message + ( custom_error.length ? '<br /><br />' + custom_error : '' ) );
							}
							return;
						}
						if ( response.success && response.data ) {

							if ( custom_error.length ) {

								custom_error = '<br /><br />' + custom_error;
							}
							notification_login_page( response.data + custom_error );

						} else if ( um_limit_login_failed ) {

							if ( late_hook_errors === false || late_hook_errors === '' ) {

								notification_login_page( custom_error );
							} else {

								if ( custom_error.length ) {
									custom_error = '<br /><br />' + custom_error;
								}

								notification_login_page( late_hook_errors + custom_error );
							}

						} else {

							if ( custom_error.length ) {
								notification_login_page(custom_error);
							}
						}
					} ).fail( function() {
						if ( llar_mfa_return_error ) {
							notification_login_page( llar_mfa_return_message + ( custom_error.length ? '<br /><br />' + custom_error : '' ) );
						}
					} );

					function notification_login_page( message ) {

						if ( ! message.length ) {
							return false;
						}
						let css = '.llar_notification_login_page { position: fixed; top: 50%; left: 50%; font-size: 120%; line-height: 1.5; width: 365px; z-index: 999999; background: #fffbe0; padding: 20px; color: rgb(121, 121, 121); text-align: center; border-radius: 10px; transform: translate(-50%, -50%); box-shadow: 10px 10px 14px 0 #72757B99;} .llar_notification_login_page h4 { color: rgb(255, 255, 255); margin-bottom: 1.5rem; } .llar_notification_login_page .close-button {position: absolute; top: 0; right: 5px; cursor: pointer; line-height: 1;}';
						let style = document.createElement('style');
						style.appendChild(document.createTextNode(css));
						document.head.appendChild(style);

						$( 'body' ).prepend( '<div class="llar_notification_login_page"><div class="close-button">&times;</div>' + message + '</div>' );

						setTimeout(function () {
							$('.llar_notification_login_page').hide();
						}, 10000);

						$('.llar_notification_login_page').on( 'click', '.close-button', function () {
							$('.llar_notification_login_page').hide();
						});

						$( 'body' ).on('click', function(event) {
							if (!$(event.target).closest('.llar_notification_login_page').length) {
								$('.llar_notification_login_page').hide();
							}
						});
					}

				} )(jQuery)
			<?php
			$script = ob_get_clean();

			echo function_exists( 'wp_get_inline_script_tag' )
				? wp_get_inline_script_tag( $script ) // phpcs:ignore WordPress.Security.EscapeOutput -- trusted plugin-generated inline script for the login page.
				: '<script>' . $script . '</script>'; // phpcs:ignore WordPress.Security.EscapeOutput -- trusted plugin-generated inline script for the login page.
		endif;
	}

	public function add_action_links( $actions ) {
		$actions = array_merge(
			array(
				'<a href="' . $this->get_options_page_uri() . '">' . __( 'Dashboard', 'limit-login-attempts-reloaded' ) . '</a>',
				'<a href="' . $this->get_options_page_uri( 'settings' ) . '">' . __( 'Settings', 'limit-login-attempts-reloaded' ) . '</a>',
			),
			$actions
		);

		if ( Config::get( Config::OPTION_ACTIVE_APP ) === 'local' ) {

			$setup_code = Config::get( 'app_setup_code' );
			if ( empty( $setup_code ) ) {

				// No email in the fallback href — the trial start popup collects
				// the email + consent right before leaving the site.
				$landing_url = TrialLanding::dashboard_landing_url( 'dashboard', '' );

				$actions = array_merge(
					array(
						'<a href="' . esc_url( $landing_url ) . '" data-llar-info-id="' . esc_attr( TrialLanding::INFO_ID_DASHBOARD ) . '" class="llar-trial-start-cta" style="font-weight: bold;">' . __( 'Free Upgrade', 'limit-login-attempts-reloaded' ) . '</a>',
					),
					$actions
				);
			} else {

				$url_site = 'https://www.limitloginattempts.com/info.php?from=plugin-plugins';

				$actions = array_merge(
					array(
						'<a href="' . esc_html( $url_site ) . '" target="_blank" style="font-weight: bold;">' . __( 'Upgrade to Premium', 'limit-login-attempts-reloaded' ) . '</a>',
					),
					$actions
				);
			}
		}

		return $actions;
	}

	/**
	 * Add llar_mfa to public query vars for MFA flow callback.
	 *
	 * @param array $vars Existing query vars.
	 * @return array
	 */
	public function add_mfa_flow_query_var( $vars ) {
		$vars[] = 'llar_mfa';
		return $vars;
	}

	/**
	 * MFA flow callback: handle llar_mfa=1&token=...&code=... and exit if handled.
	 */
	public function mfa_flow_callback() {
		\LLAR\Core\MfaFlow\CallbackHandler::maybe_handle();
	}

	public function cloud_app_init() {
		$app_config = Config::get( 'app_config' );
		if ( Config::get( Config::OPTION_ACTIVE_APP ) === 'custom' && $app_config ) {

			self::$cloud_app = new CloudApp( $app_config );
		}
	}

	public function load_admin_scripts() {
		if ( ! empty( $_REQUEST['page'] ) && $_REQUEST['page'] !== $this->options_page_slug ) { // phpcs:ignore WordPress.Security.NonceVerification -- read-only routing check, no state change.
			return;
		}

		$plugin_data = get_plugin_data( LLA_PLUGIN_FILE );

		wp_enqueue_script( 'jquery-ui-accordion' );
		wp_enqueue_style( 'llar-jquery-ui', LLA_PLUGIN_URL . 'assets/css/jquery-ui.css', array(), $plugin_data['Version'] );

		// Charts must load in the head: the dashboard widget views run inline
		// chart initialization scripts that require Chart.js to be defined.
		wp_enqueue_script( 'llar-charts', LLA_PLUGIN_URL . 'assets/js/chart.umd.js', array(), $plugin_data['Version'], false );
	}

	public function check_whitelist_ips( $allow, $ip ) {
		return $this->local_lockout->check_whitelist_ips( $allow, $ip );
	}

	public function check_whitelist_usernames( $allow, $username ) {
		return $this->local_lockout->check_whitelist_usernames( $allow, $username );
	}

	public function check_blacklist_ips( $allow, $ip ) {
		return $this->local_lockout->check_blacklist_ips( $allow, $ip );
	}

	public function check_blacklist_usernames( $allow, $username ) {
		return $this->local_lockout->check_blacklist_usernames( $allow, $username );
	}

	/**
	 * @param $blacklist
	 * @return array|null
	 */
	public function register_user_blacklist( $blacklist ) {

		$black_list_usernames = Config::get( 'blacklist_usernames' );

		if ( ! empty( $black_list_usernames ) && is_array( $black_list_usernames ) ) {
			$blacklist += $black_list_usernames;
		}

		return $blacklist;
	}

	/**
	 * @param $error IXR_Error
	 *
	 * @return IXR_Error
	 */
	public function xmlrpc_error_messages( $error ) {
		if ( ! class_exists( 'IXR_Error' ) ) {
			return $error;
		}

		$login_error = $this->error_presenter->get_message();
		if ( $login_error ) {

			return new IXR_Error( 403, wp_strip_all_tags( $login_error ) );
		}

		return $error;
	}


	/**
	 * @param $user
	 * @param $username
	 * @param $password
	 *
	 * @return WP_Error | WP_User
	 * @throws Exception
	 */
	public function authenticate_filter( $user, $username, $password ) {
		return $this->auth_handler->authenticate_filter( $user, $username, $password );
	}

	/**
	 * Run ACL / blacklist checks before third-party late authenticate hooks.
	 *
	 * @param mixed  $user
	 * @param string $username
	 * @param string $password
	 * @return mixed
	 */
	public function authenticate_guard_filter( $user, $username, $password ) {
		return $this->auth_handler->authenticate_guard_filter( $user, $username, $password );
	}

	/**
	 * Delete the CloudApp object
	 */
	public function cloud_app_null() {
		self::$cloud_app = null;
	}

	/**
	 * Fix displaying the errors of other plugins
	 *
	 * @param $user
	 * @param $username
	 * @param $password
	 * @return mixed
	 */
	public function authenticate_filter_errors_fix( $user, $username, $password ) {
		return $this->auth_handler->authenticate_filter_errors_fix( $user, $username, $password );
	}

	/**
	 * Late authenticate safety net for WP 7.0+ compatibility.
	 *
	 * @temporary WP 7.0 compat — remove after WP 7.1 release or when auth flow is stable.
	 *
	 * Runs at a very high priority on the authenticate filter to catch
	 * failed logins that were not recorded by earlier hooks (e.g. when
	 * wp_login_failed does not fire or core auth runs at changed priorities)
	 * and to enforce lockout even when the wp_authenticate_user filter
	 * inside wp_authenticate_username_password is not reached.
	 *
	 * @param mixed  $user
	 * @param string $username
	 * @param string $password
	 * @return mixed
	 */
	public function authenticate_late_lockout_check( $user, $username, $password ) {
		return $this->auth_handler->authenticate_late_lockout_check( $user, $username, $password );
	}

	public function ultimate_member_register_error_codes( $codes ) {
		if ( ! is_array( $codes ) ) {
			return $codes;
		}

		$codes[] = 'too_many_retries';
		$codes[] = 'username_blacklisted';

		return $codes;
	}

	/**
	 * Register MFA flow providers (e.g. LlarMfaProvider).
	 */
	private function register_mfa_providers() {
		\LLAR\Core\MfaFlow\MfaProviderRegistry::register( new \LLAR\Core\MfaFlow\Providers\Email\LlarMfaProvider() );
	}

	/**
	 * Check if the original plugin is installed
	 */
	private function check_original_installed() {
		require_once ABSPATH . '/wp-admin/includes/plugin.php';
		if ( is_plugin_active( 'limit-login-attempts/limit-login-attempts.php' ) ) {

			deactivate_plugins( 'limit-login-attempts/limit-login-attempts.php', true );
			remove_action( 'plugins_loaded', 'limit_login_setup', 99999 );
		}
	}

	/**
	 * Enqueue js and css
	 */
	public function enqueue() {
		return $this->admin_ui->enqueue();
	}

	/**
	 * Enqueue scripts on login page
	 */
	public function login_page_enqueue() {
		return $this->admin_ui->login_page_enqueue();
	}

	/**
	 * Add admin options page
	 */
	public function admin_menu() {
		return $this->admin_ui->admin_menu();
	}

	/**
	 * Add admin bar menu item
	 *
	 * @param WP_Admin_Bar $bar WordPress admin bar object.
	 */
	public function admin_bar_menu( $bar ) {
		return $this->admin_ui->admin_bar_menu( $bar );
	}

	/**
	 * Mark curated Extensions as seen for the current admin (see AdminUiController).
	 */
	public function mark_extensions_seen() {
		$this->admin_ui->mark_extensions_seen();
	}

	/**
	 * Add network admin options page
	 */
	public function network_admin_menu() {
		return $this->admin_ui->network_admin_menu();
	}
	public function setting_menu_alert_icon() {
		$this->admin_ui->setting_menu_alert_icon();
	}
	public function network_setting_menu_alert_icon() {
		$this->admin_ui->network_setting_menu_alert_icon();
	}
	public function setting_menu_mc_exhausted_icon() {
		$this->admin_ui->setting_menu_mc_exhausted_icon();
	}
	public function network_setting_menu_mc_exhausted_icon() {
		$this->admin_ui->network_setting_menu_mc_exhausted_icon();
	}
	public function setting_menu_extensions_alert_icon() {
		$this->admin_ui->setting_menu_extensions_alert_icon();
	}
	public function network_setting_menu_extensions_alert_icon() {
		$this->admin_ui->network_setting_menu_extensions_alert_icon();
	}
	/**
	 * Get the correct options page URI
	 *
	 * @param bool $tab
	 * @return mixed
	 */
	public function get_options_page_uri( $tab = false ) {
		return $this->admin_ui->get_options_page_uri( $tab );
	}

	/**
	 * Fires after successful login
	 *
	 * @param $username
	 * @param $user
	 *
	 */
	public function limit_login_success( $username, $user ) {

		if ( ! self::$cloud_app ) {
			return;
		}

		if ( ! empty( $username ) ) {

			$clean_url = '';
			if ( isset( $_SERVER['HTTP_REFERER'] ) ) {

				$referer_url    = $_SERVER['HTTP_REFERER'];
				$referer_parsed = wp_parse_url( $referer_url );

				$clean_url = isset( $referer_parsed['path'] ) ? $referer_parsed['path'] : '';
				$clean_url = trim( $clean_url, '/' );
			}

			$user = get_user_by( 'login', $username );

			$data = array(
				'ip'      => Helpers::get_all_ips(),
				'login'   => $username,
				'user_id' => $user->ID,
				'gateway' => Helpers::detect_gateway(),
				'roles'   => $user->roles,
				'agent'   => Helpers::sanitize_user_agent(),
				'url'     => $clean_url,
			);

			self::$cloud_app->request( 'login', 'post', $data );
		}
	}




	/**
	 * Check if it is ok to login
	 *
	 * @param string $username Optional username from the auth hook.
	 * @return bool
	 * @throws Exception
	 */
	public function is_limit_login_ok( $username = '' ) {
		return $this->local_lockout->is_limit_login_ok( $username );
	}


	/**
	 * Redirect browser to MFA app URL. Clears output buffers, then sends Location header or HTML fallback.
	 *
	 * @param string $url Redirect URL (already escaped).
	 */
	public static function mfa_redirect_to_url( $url ) {
		MfaFlowLoginHandler::redirect_to_url( $url );
	}

	/**
	 * For plugin UM
	 */
	public function um_limit_login_failed() {
		global $um_limit_login_failed;

		do_action( 'login_errors', '' );
		$um_limit_login_failed = true;
	}

	/**
	 * Whether lockout messaging must stay hidden for a whitelisted username.
	 *
	 * Mirrors the username branch of the wp-login.php authenticate chain
	 * (wp_authenticate_user + authenticate_late_lockout_check): whitelisted
	 * usernames never see the lockout error even while their IP is locked.
	 * IP whitelisting is intentionally not checked here: callers only reach this
	 * method when is_limit_login_ok() is false, and that method already returns
	 * true for whitelisted IPs.
	 *
	 * Used by MemberPress fallback when is_login_allowed() is false (IP lockout only).
	 *
	 * @param string $username Submitted login identifier.
	 * @return bool
	 */
	public function is_lockout_error_suppressed( $username = '' ) {
		if ( '' === $username ) {
			return false;
		}

		return $this->is_username_whitelisted( $username );
	}

	/**
	 * Handle a failed login from the wp_login_failed hook.
	 *
	 * @param string        $username Login username.
	 * @param \WP_Error|null $error    Authentication error, when core provides it.
	 */
	public function limit_login_failed( $username, $error = null ) {
		$this->local_lockout->limit_login_failed( $username, $error );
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
	public function notify_email( $user ) {
		$this->local_lockout->notify_email( $user );
	}

	/**
	 * Logging of lockout (if configured)
	 *
	 * @param $user_login
	 *
	 * @internal param $user
	 */
	public function notify_log( $user_login ) {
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
	public function is_ip_whitelisted( $ip = null ) {
		return $this->ip_resolver->is_ip_whitelisted( $ip );
	}

	public function is_username_whitelisted( $username ) {
		return $this->local_lockout->is_username_whitelisted( $username );
	}

	public function is_ip_blacklisted( $ip = null ) {
		return $this->ip_resolver->is_ip_blacklisted( $ip );
	}

	public function is_username_blacklisted( $username ) {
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
	public function wp_authenticate_user( $user, $password ) {
		return $this->auth_handler->wp_authenticate_user( $user, $password );
	}

	/**
	 * Action: refuse Application Passwords for 2FA-protected accounts (called from wp_authenticate_application_password()).
	 *
	 * @param WP_Error      $error
	 * @param \WP_User|null $user
	 *
	 * @return void
	 */
	public function wp_authenticate_application_password_errors( $error, $user ) {
		$this->auth_handler->wp_authenticate_application_password_errors( $error, $user );
	}

	/**
	 * Action: count a failed Application Password attempt toward lockout.
	 *
	 * Core fires this on every refused Application Password, including the
	 * plugin's own MFA refusal, but never fires wp_login_failed for REST — and
	 * REST Basic auth re-authenticates on every request, so without this hook
	 * Application Password brute force would escape the lockout entirely.
	 *
	 * Only REST is counted here. On XML-RPC the failure already reaches
	 * wp_login_failed (wp_authenticate() fires it for any error), so counting
	 * in both places would burn the retry budget twice — the per-request
	 * double-recording guard in LocalLockoutManager is marked @temporary and
	 * must not be load-bearing for this. The plugin's own refusals (second
	 * factor, active lockout) are exempt inside limit_login_failed() via the
	 * per-identity request mark: they answer with core's generic incorrect_password
	 * verdict on purpose, so the error-code list cannot tell them apart.
	 *
	 * @param WP_Error $error Authentication error.
	 * @return void
	 */
	public function application_password_failed_authentication( $error ) {
		if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
			return;
		}

		// REST is the only remaining route through the application-password
		// chain, and core never attempts it without PHP_AUTH_USER
		// (wp_validate_application_password).
		if ( ! isset( $_SERVER['PHP_AUTH_USER'] ) ) {
			return;
		}

		$this->limit_login_failed( (string) wp_unslash( $_SERVER['PHP_AUTH_USER'] ), $error );
	}

	/**
	 * Filter: add this failure to login page "Shake it!"
	 *
	 * @param $error_codes
	 *
	 * @return array
	 */
	public function failure_shake( $error_codes ) {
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
	public function track_credentials( $user, $username, $password ) {
		return $this->auth_handler->track_credentials( $user, $username, $password );
	}

	/**
	 * Construct informative error message
	 *
	 * @param string $username Optional username from the auth hook.
	 * @return string
	 * @throws Exception
	 */
	public function error_msg( $username = '' ) {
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
	 * Normalize the login error code so wp-login.php keeps the submitted username.
	 *
	 * @param \WP_Error $errors      WP_Error object passed to login_header().
	 * @param string    $redirect_to Redirect URL.
	 * @return \WP_Error
	 */
	public function normalize_login_error_code( $errors, $redirect_to = '' ) {
		return $this->error_presenter->normalize_login_error_code( $errors, $redirect_to );
	}

	/**
	 * Fix up the error message before showing it
	 *
	 * @param $content
	 *
	 * @return string
	 */
	public function fixup_error_messages( $content ) {
		return $this->error_presenter->fixup_error_messages( $content );
	}

	public function fixup_error_messages_wc( \WP_Error $error ) {
		return $this->error_presenter->fixup_error_messages_wc( $error );
	}


	/**
	 * Get correct remote address
	 *
	 * @return string
	 *
	 */
	public function get_address() {
		return $this->ip_resolver->get_address();
	}


	/**
	 * Clean up old lockouts and retries, and save supplied arrays
	 *
	 * @param null $retries
	 * @param null $lockouts
	 * @param null $valid
	 */
	public function cleanup( $retries = null, $lockouts = null, $valid = null ) {
		$this->local_lockout->cleanup( $retries, $lockouts, $valid );
	}

	/**
	 * Render admin options page
	 */
	public function options_page() {
		$this->admin_ui->options_page();
	}
	/**
	 * Render an admin notice view by key (e.g. 'auto-update', 'mfa-no-ssl').
	 *
	 * @param string $notice_key Notice identifier.
	 * @param array  $args       Variables to pass to the notice view.
	 * @return void
	 */
	public function render_admin_notice( $notice_key, array $args = array() ) {
		if ( null === $this->admin_notices_controller ) {
			$this->admin_notices_controller = new AdminNoticesController();
		}
		$this->admin_notices_controller->render( $notice_key, $args );
	}

	/**
	 * Show warning when MFA is enabled and rescue links need attention: no rescue payload transients,
	 * or latest payload expiry is within RESCUE_NOTICE_THRESHOLD. Uses a short-lived cache for the
	 * max-expiry query to avoid scanning wp_options on every admin page load.
	 *
	 * @return bool
	 */
	public function should_show_mfa_recovery_links_expired_notice() {
		if ( ! (bool) Config::get( 'mfa_enabled' ) ) {
			return false;
		}

		$seconds_left = $this->mfa_controller->get_rescue_links_seconds_left();
		if ( null === $seconds_left ) {
			return true;
		}

		return $seconds_left <= MfaConstants::RESCUE_NOTICE_THRESHOLD;
	}
	public function show_message( $msg, $is_error = false ) {
		$this->pending_admin_message = array(
			'msg'      => $msg,
			'is_error' => $is_error,
		);
	}




	private function plan_name_match( $plan = 'default' ) {
		if ( ! array_key_exists( $plan, $this->plans ) ) {
			$plan = 'default';
		}

		return $this->plans[ $plan ]['name'];
	}


	public function array_name_plans() {
		$plans = array();

		foreach ( $this->plans as $plan ) {

			$plans[ $plan['name'] ] = $plan['rate'];
		}

		return $plans;
	}

	/**
	 * Free trial length in days — the single source of truth for every
	 * trial string in the plugin (titles, buttons, banners, plan name).
	 */
	const TRIAL_DAYS = 7;

	/**
	 * Canonical (untranslated) trial plan name. Doubles as the logic key
	 * compared against plan_name_match() output, so it must stay literal.
	 *
	 * @return string
	 */
	public static function trial_plan_name() {
		return sprintf( '%d Day Trial', self::TRIAL_DAYS );
	}

	/**
	 * Translated CTA label for trial buttons (buttons only).
	 *
	 * @return string
	 */
	public static function trial_label() {
		return __( 'Try Premium Free', 'limit-login-attempts-reloaded' );
	}

	/**
	 * Translated plan name for plan/state contexts (banners, table headers).
	 *
	 * @return string
	 */
	public static function plan_label() {
		return __( 'Free Trial', 'limit-login-attempts-reloaded' );
	}

	private function info() {
		if ( $this->info_attempted ) {
			return $this->info_data;
		}

		if ( self::$cloud_app ) {
			$this->info_attempted = true;
			$this->info_data      = self::$cloud_app->info();
		}

		return $this->info_data;
	}

	/**
	 * Drop the per-request /info memo so the next call reflects updated config.
	 */
	public function reset_info_cache() {
		$this->info_data      = array();
		$this->info_attempted = false;
	}

	public function info_is_exhausted() {
		if ( Config::get( Config::OPTION_ACTIVE_APP ) !== 'custom' || ! self::$cloud_app ) {
			return false;
		}

		if ( is_array( $this->info_data ) && ! empty( $this->info_data ) ) {
			return $this->parse_mc_exhausted( $this->info_data );
		}

		$cached = $this->is_plugin_ui_request() ? false : get_transient( self::mc_exhausted_cache_key() );

		if ( false !== $cached ) {
			return '1' === $cached;
		}

		$info = $this->info();

		if ( is_array( $info ) && ! empty( $info ) ) {
			return $this->parse_mc_exhausted( $info );
		}

		return false;
	}

	private function parse_mc_exhausted( $info ) {
		$exhausted = isset( $info['requests']['exhausted'] )
			? filter_var( $info['requests']['exhausted'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE )
			: false;

		$exhausted = null === $exhausted ? false : (bool) $exhausted;

		$this->cache_mc_exhausted( $exhausted );

		return $exhausted;
	}

	private function cache_mc_exhausted( $exhausted ) {
		$key   = self::mc_exhausted_cache_key();
		$value = $exhausted ? '1' : '0';

		if ( get_transient( $key ) === $value ) {
			return;
		}

		set_transient( $key, $value, $exhausted ? 12 * HOUR_IN_SECONDS : 15 * MINUTE_IN_SECONDS );
	}

	/**
	 * Drop the cached MC-exhausted flag (e.g. after the cloud app config changed).
	 *
	 * @param array|null $app_config Config to build the key for; the current one by default.
	 */
	public static function clear_mc_exhausted_cache( $app_config = null ) {
		delete_transient( self::mc_exhausted_cache_key( $app_config ) );
	}

	private static function mc_exhausted_cache_key( $app_config = null ) {
		$app_config = is_array( $app_config ) ? $app_config : Config::get( 'app_config' );
		$app_id     = is_array( $app_config ) && ! empty( $app_config['id'] ) ? (string) $app_config['id'] : 'unknown';

		return 'limit_login_mc_exhausted_' . md5( $app_id . '|' . get_current_blog_id() );
	}

	private function is_plugin_ui_request() {
		if ( ! is_admin() || ! $this->has_capability ) {
			return false;
		}

		if ( ! empty( $_REQUEST['page'] ) && $_REQUEST['page'] === $this->options_page_slug ) { // phpcs:ignore WordPress.Security.NonceVerification -- read-only routing check, no state change.
			return true;
		}

		global $pagenow;

		return 'index.php' === $pagenow && ! Config::get( 'hide_dashboard_widget' );
	}

	/**
	 * Whether /info reports the Micro Cloud quota as almost exhausted.
	 *
	 * @return bool
	 */
	public function info_is_almost_exhausted() {
		$info = $this->info();

		return isset( $info['requests']['almost_exhausted'] ) ? filter_var( $info['requests']['almost_exhausted'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE ) : false;
	}

	/**
	 * Whether /info returned usable quota and plan data for the dashboard UI.
	 *
	 * @return bool
	 */
	public function info_has_valid_data() {
		$info = $this->info();

		if ( empty( $info ) || ! is_array( $info ) ) {
			return false;
		}

		if ( empty( $info['requests'] ) || ! is_array( $info['requests'] ) ) {
			return false;
		}

		return array_key_exists( 'quota', $info['requests'] )
			&& '' !== (string) $info['requests']['quota'];
	}

	/**
	 * Cloud API responded to /info but access is denied (e.g. quota exhausted or unpaid domain).
	 *
	 * @return bool
	 */
	public function info_is_cloud_unavailable() {
		if ( ! self::$cloud_app ) {
			return false;
		}

		if ( $this->info_has_valid_data() ) {
			return false;
		}

		return ! self::$cloud_app->is_info_network_failure();
	}


	public function info_requests() {
		$info = $this->info();

		return ( ! empty( $info ) && ! empty( $info['requests'] ) ) ? $info['requests'] : '';
	}


	public function info_sub_group() {
		$info = $this->info();
		$data = ( ! empty( $info ) && ! empty( $info['sub_group'] ) ) ? $info['sub_group'] : '';

		return $this->plan_name_match( $data );
	}


	public function info_upgrade_url() {
		$info = $this->info();

		return ( ! empty( $info ) && ! empty( $info['upgrade_url'] ) ) ? $info['upgrade_url'] : '';
	}


	public function info_block_by_country() {
		$info = $this->info();

		return ( ! empty( $info ) && ! empty( $info['block_by_country'] ) ) ? $info['block_by_country'] : '';
	}








	/**
	 * Public wrapper for llar_api_response to allow integrations to use it
	 * Only allows calls from integration classes within this plugin
	 *
	 * @param string $user_data User data to check
	 * @param BaseIntegration|null $integration Integration instance (optional, for security validation)
	 * @return array API response
	 */
	public function check_registration_api( $user_data, $integration = null ) {
		return $this->registration_limiter->check_registration_api( $user_data, $integration );
	}



	/**
	 * Register new user standard WP
	 */
	public function llar_submit_login_form_register() {
		$this->registration_limiter->llar_submit_login_form_register();
	}


	/**
	 * Correcting errors in the presence of a registration prohibition marker
	 * @param $errors
	 * @param $sanitized_user_login
	 * @param $user_email
	 *
	 * @return mixed
	 */
	public function llar_submit_registration_errors( $errors, $sanitized_user_login, $user_email ) {
		return $this->registration_limiter->llar_submit_registration_errors( $errors, $sanitized_user_login, $user_email );
	}

	/**
	 * Debug tab: foreign authenticate filter callbacks.
	 *
	 * @return array
	 */
	public static function get_foreign_authenticate_hooks() {
		return AuthenticateHooksInspector::get_foreign_authenticate_hooks();
	}

	/**
	 * Whether the leave-review notice should show on the current admin screen.
	 *
	 * Side-effect free (no cookie consumption), so it can gate both the
	 * admin_notices render and the admin_enqueue_scripts asset loading.
	 *
	 * Network and user admin screens fire network_admin_notices/user_admin_notices
	 * instead of admin_notices, so the notice never renders there and its
	 * script must not be enqueued either.
	 *
	 * @return bool
	 */
	private function is_leave_review_notice_visible() {
		$screen = get_current_screen();
		if (
			! $this->has_capability
			|| is_network_admin()
			|| is_user_admin()
			|| Config::get( 'review_notice_shown' )
			|| ! $screen
			|| ! in_array( $screen->base, array( 'dashboard', 'plugins', 'toplevel_page_limit-login-attempts', 'settings_page_limit-login-attempts' ), true )
		) {
			return false;
		}
		$activation_timestamp = Config::get( 'activation_timestamp' );
		return $activation_timestamp && $activation_timestamp < strtotime( '-1 month' );
	}

	/**
	 * Enqueue and localize the external review-notice dismiss script on admin
	 * screens where the notice shows. The notice markup ships no inline JS:
	 * kses-based output filters strip <script> tags but keep their body, which
	 * printed the JS as plain text on the dashboard (PR #303 follow-up).
	 *
	 * @return void
	 */
	public function enqueue_leave_review_notice_script() {
		if ( ! $this->is_leave_review_notice_visible() ) {
			return;
		}
		$plugin_data = get_plugin_data( LLA_PLUGIN_FILE );
		wp_enqueue_script(
			'llar-admin-review-notice',
			LLA_PLUGIN_URL . 'assets/js/llar-admin-review-notice.js',
			array( 'jquery' ),
			isset( $plugin_data['Version'] ) ? $plugin_data['Version'] : '',
			true
		);
		wp_localize_script(
			'llar-admin-review-notice',
			'llarReviewNotice',
			array(
				'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
				'nonce'      => wp_create_nonce( 'llar-dismiss-review' ),
				'cookieName' => self::REVIEW_NOTICE_COOKIE,
			)
		);
	}

	/**
	 * Persist the client-side review-notice dismissal on the first admin
	 * request that carries the cookie.
	 *
	 * Runs on admin_init, which fires before both admin_enqueue_scripts and
	 * admin_notices, so is_leave_review_notice_visible() never sees stale
	 * Config state and the dismiss script is not enqueued on the very load
	 * that consumes the cookie.
	 *
	 * admin-ajax.php fires the same hook for any action, with no login, and
	 * headers are already sent. Without a capability check that request
	 * would hide the notice site-wide and could not clear the cookie.
	 *
	 * @return void
	 */
	public function consume_review_notice_cookie() {
		if ( ! $this->has_capability ) {
			return;
		}

		if ( ! isset( $_COOKIE[ self::REVIEW_NOTICE_COOKIE ] ) ) {
			return;
		}
		Config::update( 'review_notice_shown', true );
		if ( ! headers_sent() ) {
			setcookie( self::REVIEW_NOTICE_COOKIE, '', time() - 3600, '/' );
		}
	}

	/**
	 * Admin notice: leave a review (dashboard/plugins/LLAR screens).
	 *
	 * @return void
	 */
	public function render_leave_review_admin_notice() {
		if ( ! $this->is_leave_review_notice_visible() ) {
			return;
		}
		$this->admin_notices_controller->render( 'leave-review' );
	}

	/**
	 * Site-wide admin notice when PHP_VERSION is below a known PHP2Shell fix.
	 *
	 * Upstream version compare only (see PhpVulnerabilityChecker). Hidden when the
	 * current browser has dismissed it (cookie, no user meta) or when PHP_VERSION
	 * reaches the branch minimum. Admins only.
	 *
	 * @return void
	 */
	public function render_php_vulnerable_admin_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! PhpVulnerabilityChecker::is_vulnerable() ) {
			return;
		}
		$cookie = 'llar_php_vuln_dismissed_' . (int) get_current_user_id();
		if ( isset( $_COOKIE[ $cookie ] ) && '1' === sanitize_text_field( wp_unslash( $_COOKIE[ $cookie ] ) ) ) {
			return;
		}
		$this->admin_notices_controller->render( 'php-vulnerable' );
	}
}
