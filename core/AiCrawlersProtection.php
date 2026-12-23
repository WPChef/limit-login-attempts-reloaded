<?php

namespace LLAR\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Content Protection: block known AI crawlers by User-Agent.
 *
 * Scope: public singular HTML (attachment excluded), REST reads of the same
 * post types (wp/v2 posts/pages/CPTs) and oEmbed. REST collections strip the
 * content of per-post "On" items when the global toggle is off. Feeds,
 * archives, search and home stay open. Requests with an empty User-Agent are
 * treated as blocked (browsers always send one). Empty UA option falls back
 * to filterable defaults — clearing the textarea does not mean "block
 * nothing"; turn the global toggle off for that. UA matching is
 * substring-based and trivial to spoof; page caches should Vary by
 * User-Agent if they front this response.
 */
class AiCrawlersProtection {

	const META_KEY = '_llar_block_ai_crawlers';
	const META_DEFAULT = 'default';
	const META_ON = 'on';
	const META_OFF = 'off';
	const COLUMN_KEY = 'llar_ai_crawlers';
	const BLOCKED_MESSAGE = 'This page is not available.';
	const FINGERPRINT_ICON = 'assets/img/icon-fingerprint.svg';

	/**
	 * Per-request cache of the parsed User-Agent list.
	 *
	 * @var string[]|null
	 */
	private $ua_list_cache = null;

	/**
	 * Allowed per-post modes (validation only, no translations).
	 *
	 * @return string[]
	 */
	private static function post_modes() {
		return array( self::META_DEFAULT, self::META_ON, self::META_OFF );
	}

	/**
	 * Public singular content types to protect (all public except attachment).
	 *
	 * @return string[]
	 */
	private function get_protected_post_types() {
		$types = get_post_types( array( 'public' => true ), 'names' );
		if ( ! is_array( $types ) ) {
			return array( 'post', 'page' );
		}

		unset( $types['attachment'] );

		return array_values( $types );
	}

	/**
	 * Whether the global Content Protection toggle is on.
	 *
	 * @return bool
	 */
	private function is_globally_enabled() {
		return (int) Config::get( 'ai_crawlers_protection' ) === 1;
	}

	/**
	 * URL of the plugin Content Protection tab (linked from per-post controls).
	 *
	 * @return string
	 */
	private function get_content_protection_tab_url() {
		return add_query_arg(
			array(
				'page' => AdminUiController::OPTIONS_PAGE_SLUG,
				'tab'  => 'content-protection',
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'template_redirect', array( $this, 'maybe_block_request' ), 9 );
		add_filter( 'rest_pre_dispatch', array( $this, 'maybe_block_rest' ), 10, 3 );
		add_action( 'rest_api_init', array( $this, 'register_rest_content_filter' ) );
		add_action( 'add_meta_boxes', array( $this, 'register_meta_box' ) );
		add_action( 'save_post', array( $this, 'save_post_meta' ) );
		add_action( 'admin_init', array( $this, 'register_list_columns' ) );
	}

	/**
	 * Attach list-table columns after post types are registered.
	 *
	 * @return void
	 */
	public function register_list_columns() {
		foreach ( $this->get_protected_post_types() as $post_type ) {
			add_filter( "manage_{$post_type}_posts_columns", array( $this, 'add_posts_column' ) );
			add_action( "manage_{$post_type}_posts_custom_column", array( $this, 'render_posts_column' ), 10, 2 );
		}
	}

	/**
	 * Data for views/tab-content-protection.php.
	 *
	 * @param string $form_action Form action URL.
	 * @return array
	 */
	public function get_settings_for_view( $form_action = '' ) {
		// Show the stored value (or canonical defaults) so the textarea is not
		// rewritten with the runtime-filtered list; matching still uses get_ua_list().
		$stored = Config::get( 'ai_crawlers_user_agents' );
		if ( ! is_string( $stored ) || '' === $stored ) {
			$stored = implode( "\n", AiCrawlersUserAgents::defaults() );
		}

		return array(
			'form_action'             => $form_action,
			'ai_crawlers_protection'  => $this->is_globally_enabled(),
			'ai_crawlers_user_agents' => $stored,
		);
	}

	/**
	 * Persist Content Protection settings from POST.
	 *
	 * @return void
	 */
	public function handle_settings_submission() {
		if ( ! isset( $_POST['llar_update_content_protection'] ) ) {
			return;
		}

		check_admin_referer( 'limit-login-attempts-options' );

		if ( ! current_user_can( 'manage_options' )
			&& ! current_user_can( LimitLoginAttempts::$capabilities ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'limit-login-attempts-reloaded' ) );
		}

		Config::update( 'ai_crawlers_protection', ! empty( $_POST['ai_crawlers_protection'] ) ? 1 : 0 );

		$ua_raw = isset( $_POST['ai_crawlers_user_agents'] )
			? sanitize_textarea_field( Helpers::deslash( $_POST['ai_crawlers_user_agents'] ) )
			: '';
		Config::update( 'ai_crawlers_user_agents', $ua_raw );
	}

	/**
	 * Parse UA list from Config into non-empty trimmed lines.
	 *
	 * Empty / missing option → filterable defaults (not an empty allow-list).
	 *
	 * @return string[]
	 */
	private function get_ua_list() {
		if ( null === $this->ua_list_cache ) {
			$raw    = Config::get( 'ai_crawlers_user_agents' );
			$parsed = is_string( $raw ) ? AiCrawlersUserAgents::parse( $raw ) : array();

			$this->ua_list_cache = AiCrawlersUserAgents::get_list( $parsed ? $parsed : null );
		}

		return $this->ua_list_cache;
	}

	/**
	 * Whether the request User-Agent matches any listed substring.
	 *
	 * @param string $user_agent Raw User-Agent.
	 * @return bool
	 */
	private function ua_matches( $user_agent ) {
		$haystack = strtolower( (string) $user_agent );
		if ( '' === $haystack ) {
			return false;
		}

		foreach ( array_map( 'strtolower', $this->get_ua_list() ) as $needle ) {
			if ( '' !== $needle && false !== strpos( $haystack, $needle ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the current request looks like a blocked client.
	 *
	 * An empty User-Agent is treated as a bot: real browsers always send one,
	 * and no-UA clients are the easiest crawler to spoof with.
	 *
	 * @return bool
	 */
	private function is_blocked_user_agent() {
		$user_agent = $this->request_user_agent();

		return '' === trim( $user_agent ) || $this->ua_matches( $user_agent );
	}

	/**
	 * Whether blocking applies to a post for the current request.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private function should_block_post( $post_id ) {
		if ( is_user_logged_in() && current_user_can( 'edit_post', $post_id ) ) {
			return false;
		}

		return $this->is_enabled_for_post( $post_id );
	}

	/**
	 * REST variant of is_blocked_user_agent().
	 *
	 * An empty User-Agent only counts for real HTTP REST calls, so in-process
	 * rest_do_request() consumers (cron, WP-CLI, other plugins) are not blocked.
	 *
	 * @return bool
	 */
	private function is_rest_blocked_user_agent() {
		$user_agent = $this->request_user_agent();
		if ( '' === trim( $user_agent ) ) {
			return defined( 'REST_REQUEST' ) && REST_REQUEST;
		}

		return $this->ua_matches( $user_agent );
	}

	/**
	 * Normalize a raw mode to default|on|off.
	 *
	 * @param mixed $mode Candidate mode.
	 * @return string
	 */
	private function sanitize_post_mode( $mode ) {
		return in_array( $mode, self::post_modes(), true ) ? $mode : self::META_DEFAULT;
	}

	/**
	 * Read per-post mode: default|on|off.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private function get_post_mode( $post_id ) {
		return $this->sanitize_post_mode( get_post_meta( (int) $post_id, self::META_KEY, true ) );
	}

	/**
	 * Whether AI crawler blocking is effective for this post.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private function is_enabled_for_post( $post_id ) {
		$override = array(
			self::META_OFF => false,
			self::META_ON  => true,
		);
		$mode = $this->get_post_mode( $post_id );

		if ( array_key_exists( $mode, $override ) ) {
			return $override[ $mode ];
		}

		return $this->is_globally_enabled();
	}

	/**
	 * Block matching AI crawlers on singular public content.
	 *
	 * @return void
	 */
	public function maybe_block_request() {
		if ( ! $this->is_blockable_request() ) {
			return;
		}

		$post_id = (int) get_queried_object_id();
		if ( $post_id <= 0 || ! $this->should_block_post( $post_id ) ) {
			return;
		}

		if ( ! $this->is_blocked_user_agent() ) {
			return;
		}

		$this->send_blocked_response();
	}

	/**
	 * Block matching AI crawlers on REST reads of protected post types.
	 *
	 * Single items (and oEmbed) follow per-post On/Off/Default. Collections
	 * are rejected only when the global toggle is on; per-post "On" items
	 * have their content stripped later in strip_rest_content_for_crawlers().
	 * Non-content REST routes are untouched.
	 *
	 * @param mixed                 $result  Short-circuit value.
	 * @param \WP_REST_Server       $server  REST server.
	 * @param \WP_REST_Request|null $request Request.
	 * @return mixed|\WP_Error
	 */
	public function maybe_block_rest( $result, $server, $request ) {
		unset( $server );

		if ( null !== $result || ! $request instanceof \WP_REST_Request ) {
			return $result;
		}

		$post_id = $this->resolve_rest_content_post_id( $request );
		if ( null === $post_id ) {
			return $result;
		}

		if ( ! $this->is_rest_blocked_user_agent() ) {
			return $result;
		}

		// Item and oEmbed: per-post mode wins. Collection ($post_id === 0):
		// only the global toggle decides; per-post items inside it are
		// handled in strip_rest_content_for_crawlers().
		$should_block = 0 === $post_id
			? $this->is_globally_enabled()
			: $this->should_block_post( $post_id );

		if ( ! $should_block ) {
			return $result;
		}

		return new \WP_Error(
			'llar_ai_crawler_blocked',
			self::BLOCKED_MESSAGE,
			array( 'status' => 403 )
		);
	}

	/**
	 * Front-end singular request that Content Protection may inspect.
	 *
	 * @return bool
	 */
	private function is_blockable_request() {
		if ( is_admin() || wp_doing_ajax() || ! is_singular() || is_feed() ) {
			return false;
		}

		// REST reads are handled in maybe_block_rest() / rest_prepare filters.
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return false;
		}

		return in_array( get_post_type(), $this->get_protected_post_types(), true );
	}

	/**
	 * Map a REST request to a protected content post ID.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return int|null Post ID for items, 0 for collections, null if out of scope.
	 */
	private function resolve_rest_content_post_id( $request ) {
		$method = strtoupper( (string) $request->get_method() );
		if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
			return null;
		}

		$route = (string) $request->get_route();

		if ( preg_match( '#^/oembed/1\.0/embed/?$#', $route ) ) {
			$post_id = (int) url_to_postid( (string) $request->get_param( 'url' ) );
			if ( $post_id <= 0 ) {
				return null;
			}

			if ( ! in_array( (string) get_post_type( $post_id ), $this->get_protected_post_types(), true ) ) {
				return null;
			}

			// Drafts and private posts are not exposed by oEmbed anyway.
			return 'publish' === get_post_status( $post_id ) ? $post_id : null;
		}

		foreach ( $this->get_protected_rest_routes() as $route_parts ) {
			$prefix = '#^/' . preg_quote( $route_parts['namespace'], '#' )
				. '/' . preg_quote( $route_parts['base'], '#' );

			if ( preg_match( $prefix . '/?$#', $route ) ) {
				return 0;
			}

			if ( preg_match( $prefix . '/(\d+)/?$#', $route, $matches ) ) {
				return (int) $matches[1];
			}
		}

		return null;
	}

	/**
	 * REST namespace + base pairs for protected public post types.
	 *
	 * @return array<int, array{namespace:string,base:string}>
	 */
	private function get_protected_rest_routes() {
		$routes = array();

		foreach ( $this->get_protected_post_types() as $post_type ) {
			$obj = get_post_type_object( $post_type );
			if ( ! $obj || empty( $obj->show_in_rest ) ) {
				continue;
			}

			$namespace = ! empty( $obj->rest_namespace ) ? $obj->rest_namespace : 'wp/v2';
			$base      = ! empty( $obj->rest_base ) ? $obj->rest_base : $post_type;

			$routes[] = array(
				'namespace' => trim( (string) $namespace, '/' ),
				'base'      => trim( (string) $base, '/' ),
			);
		}

		return $routes;
	}

	/**
	 * Strip content from REST collection items that opt in per post.
	 *
	 * Single items are already rejected in maybe_block_rest(); this closes the
	 * collection read when the global toggle is off but a post opts in.
	 *
	 * @return void
	 */
	public function register_rest_content_filter() {
		foreach ( $this->get_protected_post_types() as $post_type ) {
			add_filter( "rest_prepare_{$post_type}", array( $this, 'strip_rest_content_for_crawlers' ), 10, 3 );
		}
	}

	/**
	 * Replace content/excerpt for protected posts read by a blocked client.
	 *
	 * @param \WP_REST_Response $response Response.
	 * @param \WP_Post          $post     Post.
	 * @param \WP_REST_Request  $request  Request.
	 * @return \WP_REST_Response
	 */
	public function strip_rest_content_for_crawlers( $response, $post, $request ) {
		if ( ! $response instanceof \WP_REST_Response
			|| ! $post instanceof \WP_Post
			|| null === $this->resolve_rest_content_post_id( $request )
			|| ! $this->is_rest_blocked_user_agent()
			|| ! $this->should_block_post( (int) $post->ID ) ) {
			return $response;
		}

		$data = $response->get_data();
		if ( is_array( $data ) ) {
			if ( isset( $data['content'] ) ) {
				$data['content'] = array(
					'rendered'  => self::BLOCKED_MESSAGE,
					'protected' => true,
				);
			}
			if ( isset( $data['excerpt'] ) ) {
				$data['excerpt'] = array(
					'rendered'  => '',
					'protected' => true,
				);
			}
			$response->set_data( $data );
		}

		return $response;
	}

	/**
	 * Raw request User-Agent from $_SERVER.
	 *
	 * @return string
	 */
	private function request_user_agent() {
		return isset( $_SERVER['HTTP_USER_AGENT'] )
			? (string) wp_unslash( $_SERVER['HTTP_USER_AGENT'] )
			: '';
	}

	/**
	 * Plain-text block page for matched AI crawlers.
	 *
	 * @return void
	 */
	private function send_blocked_response() {
		nocache_headers();
		status_header( 403 );
		if ( ! headers_sent() ) {
			header( 'Content-Type: text/plain; charset=utf-8' );
		}
		echo self::BLOCKED_MESSAGE;
		exit;
	}

	/**
	 * Register the side meta box on protected post types.
	 *
	 * The fingerprint icon before the title is CSS (::before), so the plain
	 * title text stays clean in Screen Options / panel lists.
	 *
	 * @return void
	 */
	public function register_meta_box() {
		foreach ( $this->get_protected_post_types() as $post_type ) {
			add_meta_box(
				'llar_ai_crawlers_protection',
				__( 'Content Protection', 'limit-login-attempts-reloaded' ),
				array( $this, 'render_meta_box' ),
				$post_type,
				'side',
				'default'
			);
		}
	}

	/**
	 * Meta box markup: Default / On / Off radios.
	 *
	 * The Default label links to the plugin Content Protection tab in a new
	 * window and shows the current global value, e.g. "Default (On)".
	 *
	 * @param \WP_Post $post Post.
	 * @return void
	 */
	public function render_meta_box( $post ) {
		$mode          = $this->get_post_mode( $post->ID );
		$default_label = sprintf(
			/* translators: %s: On/Off — the global Content Protection value. */
			__( 'Default (%s)', 'limit-login-attempts-reloaded' ),
			$this->is_globally_enabled() ? __( 'On', 'limit-login-attempts-reloaded' ) : __( 'Off', 'limit-login-attempts-reloaded' )
		);
		$choices = array(
			self::META_DEFAULT => $default_label,
			self::META_ON      => __( 'On', 'limit-login-attempts-reloaded' ),
			self::META_OFF     => __( 'Off', 'limit-login-attempts-reloaded' ),
		);

		wp_nonce_field( 'llar_ai_crawlers_meta', 'llar_ai_crawlers_meta_nonce' );
		?>
		<p class="llar-cp-mb__field-label"><?php esc_html_e( 'Block AI Crawlers', 'limit-login-attempts-reloaded' ); ?></p>
		<div class="llar-cp-mb__choices">
			<?php foreach ( $choices as $value => $label ) : ?>
				<label class="llar-cp-mb__choice">
					<input
						type="radio"
						name="llar_block_ai_crawlers"
						value="<?php echo esc_attr( $value ); ?>"
						<?php checked( $mode, $value ); ?> />
					<?php if ( self::META_DEFAULT === $value ) : ?>
						<a
							class="llar-cp-mb__default-link"
							href="<?php echo esc_url( $this->get_content_protection_tab_url() ); ?>"
							target="_blank"
							rel="noopener noreferrer"><?php echo esc_html( $label ); ?></a>
					<?php else : ?>
						<?php echo esc_html( $label ); ?>
					<?php endif; ?>
				</label>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * Persist per-post mode.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public function save_post_meta( $post_id ) {
		if ( ! $this->can_save_post_meta( $post_id ) ) {
			return;
		}

		$mode = $this->sanitize_post_mode(
			isset( $_POST['llar_block_ai_crawlers'] )
				? sanitize_text_field( wp_unslash( $_POST['llar_block_ai_crawlers'] ) )
				: self::META_DEFAULT
		);

		if ( self::META_DEFAULT === $mode ) {
			delete_post_meta( $post_id, self::META_KEY );
			return;
		}

		update_post_meta( $post_id, self::META_KEY, $mode );
	}

	/**
	 * Capability / nonce / type checks for save_post_meta.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private function can_save_post_meta( $post_id ) {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return false;
		}

		if ( empty( $_POST['llar_ai_crawlers_meta_nonce'] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['llar_ai_crawlers_meta_nonce'] ) ), 'llar_ai_crawlers_meta' ) ) {
			return false;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return false;
		}

		return in_array( get_post_type( $post_id ), $this->get_protected_post_types(), true );
	}

	/**
	 * Add the LLAR Content Protection column (fingerprint icon in the header).
	 *
	 * @param array $columns Existing columns.
	 * @return array
	 */
	public function add_posts_column( $columns ) {
		$tip = esc_attr__( 'Content Protection', 'limit-login-attempts-reloaded' );
		$columns[ self::COLUMN_KEY ] = sprintf(
			'<span class="llar-cp-col llar-cp-col--header" title="%1$s" aria-label="%1$s"><img src="%2$s" alt=""></span>',
			$tip,
			esc_url( LLA_PLUGIN_URL . self::FINGERPRINT_ICON )
		);

		return $columns;
	}

	/**
	 * Render AI column cell: robot icon, green when the post is protected.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Post ID.
	 * @return void
	 */
	public function render_posts_column( $column, $post_id ) {
		if ( self::COLUMN_KEY !== $column ) {
			return;
		}

		$state = $this->is_enabled_for_post( (int) $post_id ) ? 'on' : 'off';
		$tip   = esc_attr__( 'Block AI Crawlers', 'limit-login-attempts-reloaded' );

		printf(
			'<span class="llar-cp-col llar-cp-col--%1$s" title="%2$s" aria-label="%2$s"><span class="llar-cp-col__bot"></span></span>',
			esc_attr( $state ),
			$tip
		);
	}
}
