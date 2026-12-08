<?php

namespace LLAR\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Content Protection: block known AI crawlers by User-Agent.
 */
class AiCrawlersProtection {

	const META_KEY = '_llar_block_ai_crawlers';
	const META_DEFAULT = 'default';
	const META_ON = 'on';
	const META_OFF = 'off';
	const COLUMN_KEY = 'llar_ai_crawlers';

	/**
	 * Allowed per-post modes, keyed for validation.
	 *
	 * @return string[] mode => mode
	 */
	private static function post_modes() {
		return array(
			self::META_DEFAULT => self::META_DEFAULT,
			self::META_ON      => self::META_ON,
			self::META_OFF     => self::META_OFF,
		);
	}

	/**
	 * Labels for the post editor select.
	 *
	 * @return string[] mode => label
	 */
	private static function post_mode_labels() {
		return array(
			self::META_DEFAULT => __( 'Default', 'limit-login-attempts-reloaded' ),
			self::META_ON      => __( 'On', 'limit-login-attempts-reloaded' ),
			self::META_OFF     => __( 'Off', 'limit-login-attempts-reloaded' ),
		);
	}

	/**
	 * Default known AI crawler UA substrings (one per line).
	 * Uses llar_ai_crawlers_user_agents_defaults() via llar_get_ai_crawlers_user_agents().
	 *
	 * @return string
	 */
	public static function get_default_user_agents() {
		return implode( "\n", llar_get_ai_crawlers_user_agents() );
	}

	/**
	 * Public singular content types to protect (all public except attachment).
	 *
	 * @return string[]
	 */
	public function get_protected_post_types() {
		$types = get_post_types( array( 'public' => true ), 'names' );
		if ( ! is_array( $types ) ) {
			return array( 'post', 'page' );
		}

		unset( $types['attachment'] );
		$types = array_values( $types );

		return $types ? $types : array( 'post', 'page' );
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'template_redirect', array( $this, 'maybe_block_request' ), 9 );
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
		$ua_list = Config::get( 'ai_crawlers_user_agents' );
		if ( ! is_string( $ua_list ) || '' === $ua_list ) {
			$ua_list = self::get_default_user_agents();
		}

		return array(
			'form_action'             => $form_action,
			'ai_crawlers_protection'   => (int) Config::get( 'ai_crawlers_protection' ) === 1,
			'ai_crawlers_user_agents'  => $ua_list,
			'protected_post_types'     => $this->get_protected_post_types(),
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

		Config::update( 'ai_crawlers_protection', ! empty( $_POST['ai_crawlers_protection'] ) ? 1 : 0 );

		$ua_raw = isset( $_POST['ai_crawlers_user_agents'] )
			? sanitize_textarea_field( Helpers::deslash( wp_unslash( $_POST['ai_crawlers_user_agents'] ) ) )
			: '';
		Config::update( 'ai_crawlers_user_agents', $ua_raw );
	}

	/**
	 * Parse UA list from Config into non-empty trimmed lines.
	 *
	 * @return string[]
	 */
	public function get_ua_list() {
		$raw = Config::get( 'ai_crawlers_user_agents' );
		$parsed = is_string( $raw ) ? llar_parse_ai_crawlers_user_agents( $raw ) : array();

		return llar_get_ai_crawlers_user_agents( $parsed ? $parsed : null );
	}

	/**
	 * Whether the request User-Agent matches any listed substring.
	 *
	 * @param string $user_agent Raw User-Agent.
	 * @return bool
	 */
	public function ua_matches( $user_agent ) {
		$haystack = strtolower( (string) $user_agent );
		if ( '' === $haystack ) {
			return false;
		}

		foreach ( $this->get_ua_list() as $needle ) {
			if ( false !== strpos( $haystack, strtolower( $needle ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Normalize a raw mode to default|on|off.
	 *
	 * @param mixed $mode Candidate mode.
	 * @return string
	 */
	public function sanitize_post_mode( $mode ) {
		$modes = self::post_modes();
		return isset( $modes[ $mode ] ) ? $modes[ $mode ] : self::META_DEFAULT;
	}

	/**
	 * Read per-post mode: default|on|off.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	public function get_post_mode( $post_id ) {
		return $this->sanitize_post_mode( get_post_meta( (int) $post_id, self::META_KEY, true ) );
	}

	/**
	 * Whether AI crawler blocking is effective for this post.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public function is_enabled_for_post( $post_id ) {
		$override = array(
			self::META_OFF => false,
			self::META_ON  => true,
		);
		$mode = $this->get_post_mode( $post_id );

		if ( array_key_exists( $mode, $override ) ) {
			return $override[ $mode ];
		}

		return (int) Config::get( 'ai_crawlers_protection' ) === 1;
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
		if ( $post_id <= 0
			|| ( is_user_logged_in() && current_user_can( 'edit_post', $post_id ) )
			|| ! $this->is_enabled_for_post( $post_id ) ) {
			return;
		}

		$user_agent = isset( $_SERVER['HTTP_USER_AGENT'] )
			? (string) wp_unslash( $_SERVER['HTTP_USER_AGENT'] )
			: '';
		if ( ! $this->ua_matches( $user_agent ) ) {
			return;
		}

		$this->send_blocked_response();
	}

	/**
	 * Front-end singular request that Content Protection may inspect.
	 *
	 * @return bool
	 */
	private function is_blockable_request() {
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}

		$post_types = $this->get_protected_post_types();
		return ! empty( $post_types ) && is_singular( $post_types );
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
		echo 'This page is not available.';
		exit;
	}

	/**
	 * Register the side meta box on protected post types.
	 *
	 * @return void
	 */
	public function register_meta_box() {
		foreach ( $this->get_protected_post_types() as $post_type ) {
			add_meta_box(
				'llar_ai_crawlers_protection',
				__( 'AI Crawlers Protection', 'limit-login-attempts-reloaded' ),
				array( $this, 'render_meta_box' ),
				$post_type,
				'side',
				'default'
			);
		}
	}

	/**
	 * Meta box markup: Default / On / Off.
	 *
	 * @param \WP_Post $post Post.
	 * @return void
	 */
	public function render_meta_box( $post ) {
		$mode = $this->get_post_mode( $post->ID );
		wp_nonce_field( 'llar_ai_crawlers_meta', 'llar_ai_crawlers_meta_nonce' );
		?>
		<p>
			<label for="llar_block_ai_crawlers">
				<?php esc_html_e( 'Block AI Crawlers', 'limit-login-attempts-reloaded' ); ?>
			</label>
		</p>
		<select name="llar_block_ai_crawlers" id="llar_block_ai_crawlers" style="width:100%;">
			<?php foreach ( self::post_mode_labels() as $value => $label ) : ?>
				<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $mode, $value ); ?>>
					<?php echo esc_html( $label ); ?>
				</option>
			<?php endforeach; ?>
		</select>
		<p class="description">
			<?php esc_html_e( 'Default follows the global Content Protection toggle.', 'limit-login-attempts-reloaded' ); ?>
		</p>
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
	 * Add LLAR AI column to list tables.
	 *
	 * @param array $columns Existing columns.
	 * @return array
	 */
	public function add_posts_column( $columns ) {
		$columns[ self::COLUMN_KEY ] = '<span class="dashicons dashicons-shield" title="' . esc_attr__( 'Block AI Crawlers', 'limit-login-attempts-reloaded' ) . '" aria-label="' . esc_attr__( 'Block AI Crawlers', 'limit-login-attempts-reloaded' ) . '"></span>';
		return $columns;
	}

	/**
	 * Render AI column cell.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Post ID.
	 * @return void
	 */
	public function render_posts_column( $column, $post_id ) {
		if ( self::COLUMN_KEY !== $column ) {
			return;
		}

		$styles = array(
			1 => 'color:#f07c3b;opacity:1;',
			0 => 'color:#646970;opacity:0.45;',
		);
		$style = $styles[ (int) $this->is_enabled_for_post( (int) $post_id ) ];

		printf(
			'<span class="dashicons dashicons-shield llar-ai-crawlers-col" style="%s" title="%s" aria-label="%s"></span>',
			esc_attr( $style ),
			esc_attr__( 'Block AI Crawlers', 'limit-login-attempts-reloaded' ),
			esc_attr__( 'Block AI Crawlers', 'limit-login-attempts-reloaded' )
		);
	}
}
