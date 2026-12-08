/**
 * Follow MFA redirects returned as JSON from AJAX login forms.
 *
 * Download Manager and similar plugins submit login via XHR. LLAR answers the
 * MFA handshake with { llar_mfa_redirect: "…" } instead of a Location header
 * the XHR would swallow — this listener navigates the main frame.
 * Only login POST responses with http(s) URLs are followed.
 */
(function ($) {
	'use strict';

	/**
	 * @param {string} value
	 * @return {string}
	 */
	function allowedMfaRedirect(value) {
		if (typeof value !== 'string' || !value) {
			return '';
		}
		try {
			let parsed = new URL(value, window.location.href);
			if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') {
				return '';
			}
			return parsed.href;
		} catch (e) {
			return '';
		}
	}

	/**
	 * @param {object} settings
	 * @return {boolean}
	 */
	function isLoginRequest(settings) {
		if (!settings || 'POST' !== String(settings.type || '').toUpperCase()) {
			return false;
		}
		try {
			let requestUrl = new URL(settings.url || window.location.href, window.location.href);
			let currentUrl = new URL(window.location.href);
			if (requestUrl.origin !== currentUrl.origin) {
				return false;
			}
			// Frontend forms may post to wp-login.php even though this script
			// is enqueued only through the public-page hook.
			return requestUrl.pathname === currentUrl.pathname
				|| /\/wp-login\.php$/.test(requestUrl.pathname)
				|| /\/wp-admin\/admin-ajax\.php$/.test(requestUrl.pathname);
		} catch (e) {
			return false;
		}
	}

	$(document).ajaxComplete(function (_event, xhr, settings) {
		if (!xhr || 200 !== xhr.status || !isLoginRequest(settings)) {
			return;
		}
		let data = xhr && xhr.responseJSON;
		let target = data && false === data.success
			? allowedMfaRedirect(data.llar_mfa_redirect)
			: '';
		if (!target) {
			return;
		}
		window.location.assign(target);
	});
})(jQuery);
