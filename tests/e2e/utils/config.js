const path = require( 'path' );

module.exports = {
	SLUG: 'axle-review',
	// Each plugin has its own port, so its site can run next to the others.
	// WP_PORT moves it (start the site with the same WP_PORT), WP_BASE_URL points the tests elsewhere.
	BASE_URL: process.env.WP_BASE_URL || `http://localhost:${ process.env.WP_PORT || 8915 }`,
	// Test-only credentials for the throwaway Docker site.
	USERNAME: process.env.WP_USERNAME || 'admin',
	PASSWORD: process.env.WP_PASSWORD || 'admin',
	STORAGE_STATE: path.join( __dirname, '..', '.auth', 'admin.json' ),
	// This plugin's own Docker site by default. A shared site can be used by pointing WP_COMPOSE_DIR at its compose folder.
	COMPOSE_DIR: process.env.WP_COMPOSE_DIR || path.join( __dirname, '..', 'env' ),
	// Options the plugin stores, cleared before each run.
	OPTIONS: ['axle_review_settings', 'axle_review_paused', 'axle_review_slack', 'axle_review_slack_status', 'axle_review_cache_warning', 'axle_rv_fixture_mail', 'axle_rv_fixture_no_revisions', 'axle_rv_fixture_no_unfiltered', 'axle_rv_fixture_trust_proxy'],
};
