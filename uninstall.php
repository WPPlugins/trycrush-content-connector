<?php
/**
 * Uninstall: removes everything the plugin stored. Posts Crush wrote stay (they
 * are the owner's content); only the plugin's own meta on them goes.
 *
 * @package CrushConnector
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Another copy of the plugin (the trycrush.ai download beside the WordPress.org one) uses the same settings, table and
// fields: deleting this copy leaves them for it.
foreach ( array( 'crush-connector', 'trycrush-content-connector' ) as $crush_connector_copy ) {
	if ( basename( __DIR__ ) !== $crush_connector_copy && file_exists( ( defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : dirname( __DIR__ ) ) . '/' . $crush_connector_copy . '/crush-connector.php' ) ) {
		return;
	}
}

/**
 * Cleans one site.
 */
function crush_connector_uninstall_site() {
	global $wpdb;
	$options = array(
		'crush_connector_key_id',
		'crush_connector_secret',
		'crush_connector_acting_user',
		'crush_connector_mode',
		'crush_connector_status',
		'crush_connector_llms_enabled',
		'crush_connector_llms_content',
		'crush_connector_indexnow_key',
		'crush_connector_db_version',
		'crush_connector_revoked',
		'crush_connector_suggested',
	);
	foreach ( $options as $option ) {
		delete_option( $option );
	}
	delete_transient( 'crush_connector_polling' );
	wp_clear_scheduled_hook( 'crush_connector_poll' );
	wp_clear_scheduled_hook( 'crush_connector_daily' );
	foreach ( array( '_crush_article_id', '_crush_idempotency_key', '_crush_seo_title', '_crush_seo_description', '_crush_source_url', '_crush_faq', '_crush_author_name', '_crush_language' ) as $meta_key ) {
		delete_post_meta_by_key( $meta_key );
	}
	// Nonce markers and locks of signed requests (short-lived, but none should outlive the plugin).
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time cleanup.
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'crush\\_cn\\_%' OR option_name LIKE '\\_transient\\_crush\\_cn\\_%' OR option_name LIKE '\\_transient\\_timeout\\_crush\\_cn\\_%' OR option_name LIKE 'crush\\_lock\\_%'" );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}crush_redirects" );
}

if ( is_multisite() ) {
	// number 0: every site (get_sites returns 100 by default).
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $crush_connector_site_id ) {
		switch_to_blog( $crush_connector_site_id );
		crush_connector_uninstall_site();
		restore_current_blog();
	}
} else {
	crush_connector_uninstall_site();
}
