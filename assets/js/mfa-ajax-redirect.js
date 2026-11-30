/**
 * Follow MFA redirects returned as JSON from AJAX login forms.
 *
 * Download Manager and similar plugins submit login via XHR. LLAR answers the
 * MFA handshake with { llar_mfa_redirect: "…" } instead of a Location header
 * the XHR would swallow — this listener navigates the top window.
 */
(function ($) {
	'use strict';

	if (typeof $ === 'undefined' || typeof $.fn === 'undefined') {
		return;
	}

	$(document).ajaxComplete(function (_event, xhr) {
		let data = xhr && xhr.responseJSON;
		if (!data && xhr && typeof xhr.responseText === 'string' && xhr.responseText.charAt(0) === '{') {
			try {
				data = JSON.parse(xhr.responseText);
			} catch (e) {
				return;
			}
		}
		if (!data || typeof data.llar_mfa_redirect !== 'string' || !data.llar_mfa_redirect) {
			return;
		}
		window.location.assign(data.llar_mfa_redirect);
	});
})(jQuery);
