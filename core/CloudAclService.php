<?php

namespace LLAR\Core;

use Exception;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cached Cloud ACL checks during authenticate.
 */
class CloudAclService {

	/**
	 * @var array
	 */
	private $auth_acl_response_cache = array();

	/**
	 * @var int
	 */
	private $auth_acl_response_cache_max_size = 50;

	/**
	 * Default lifetime of the cross-request ACL cache in seconds.
	 *
	 * Applies to non-interactive API routes only (see
	 * is_non_interactive_request()): Application Passwords re-authenticate on
	 * every REST/XML-RPC request, so without a persistent cache each API call
	 * would pay a cloud round-trip. Set to 0 to disable (always ask the cloud).
	 *
	 * @var int
	 */
	const RESPONSE_CACHE_TTL = 60;

	/**
	 * Whether the current request is a non-interactive API route (REST / XML-RPC).
	 *
	 * Only these routes get the cross-request (transient) ACL cache: that is
	 * where Application Passwords re-authenticate on every request and the
	 * round-trip matters. Interactive login (wp-login.php, admin-post) must ask
	 * the cloud on every attempt — a cached allow there would delay the PR #300
	 * failover to local rules by up to the TTL once the cloud goes down, which
	 * is exactly the regression the cross-request cache reintroduced.
	 *
	 * @return bool
	 */
	private function is_non_interactive_request() {
		return ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST );
	}

	/**
	 * @param string $username Login identifier.
	 * @return array|false
	 * @throws Exception
	 */
	public function get_auth_acl_response( $username ) {
		if ( ! LimitLoginAttempts::$cloud_app ) {
			return false;
		}

		$payload = array(
			'ip'      => Helpers::get_all_ips(),
			'login'   => $username,
			'gateway' => Helpers::detect_gateway(),
		);
		$cache_key = md5( wp_json_encode( $payload ) );

		if ( isset( $this->auth_acl_response_cache[ $cache_key ] ) ) {
			return $this->auth_acl_response_cache[ $cache_key ];
		}

		// Cross-request (transient) cache is scoped to non-interactive API
		// routes; interactive login always asks the cloud so a stale allow
		// cannot mask the local-rule failover (PR #300).
		$ttl = $this->is_non_interactive_request()
			? (int) apply_filters( 'llar_cloud_acl_cache_ttl', self::RESPONSE_CACHE_TTL )
			: 0;
		$transient_key = 'llar_acl_' . $cache_key;
		if ( $ttl > 0 ) {
			$cached = get_transient( $transient_key );
			if ( false !== $cached ) {
				$this->auth_acl_response_cache[ $cache_key ] = $cached;
				return $cached;
			}
		}

		$response = LimitLoginAttempts::$cloud_app->acl_check( $payload );

		// false (no cloud answer) is indistinguishable from a cache miss in
		// get_transient(), so only cache actual responses.
		if ( $ttl > 0 && is_array( $response ) ) {
			set_transient( $transient_key, $response, $ttl );
		}

		if ( $this->auth_acl_response_cache_max_size <= count( $this->auth_acl_response_cache ) ) {
			array_shift( $this->auth_acl_response_cache );
		}
		$this->auth_acl_response_cache[ $cache_key ] = $response;

		return $response;
	}

	/**
	 * Whether cloud ACL allows login for username.
	 *
	 * @param string $username Username.
	 * @return bool
	 * @throws Exception
	 */
	public function is_cloud_login_allowed( $username = '' ) {
		if ( ! LimitLoginAttempts::$cloud_app ) {
			return true;
		}

		$response = $this->get_auth_acl_response( $username );
		if ( ! $response ) {
			return true;
		}

		return ( 'pass' === $response['result'] || 'allow' === $response['result'] );
	}
}
