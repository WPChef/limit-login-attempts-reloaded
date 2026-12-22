<?php

namespace LLAR\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Login-identifier ownership rules shared by the authentication layers.
 */
class LoginIdentityHelper {

	/**
	 * Whether a submitted login string is one of the owning user's identifiers.
	 *
	 * The local allowlist is literal on the submitted string (login OR email),
	 * but it must never be granted to an account that does not own that string.
	 * This is the ownership half of that policy: no alias resolution and no
	 * username/email mapping beyond the account's own stored identifiers.
	 *
	 * @param string $submitted Raw submitted identifier.
	 * @param mixed  $user      Candidate user.
	 * @return bool
	 */
	public static function submitted_login_belongs_to_user( $submitted, $user ) {
		if ( ! is_a( $user, 'WP_User' ) ) {
			return false;
		}

		$submitted = trim( (string) $submitted );
		if ( '' === $submitted ) {
			return false;
		}

		if ( ! empty( $user->user_login ) && 0 === strcasecmp( $submitted, $user->user_login ) ) {
			return true;
		}

		return ! empty( $user->user_email ) && 0 === strcasecmp( $submitted, $user->user_email );
	}
}
