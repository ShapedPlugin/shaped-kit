/**
 * ESLint for the admin JS: the wp-scripts defaults (kept whole, with their test-file override), plus the
 * browser globals the dashboard runs with. Without this file wp-scripts uses its defaults, which declare no
 * environment, so `localStorage` or `KeyboardEvent` read as undefined.
 */
const defaults = require( '@wordpress/scripts/config/.eslintrc.js' );

module.exports = {
	...defaults,
	env: { browser: true },
};
