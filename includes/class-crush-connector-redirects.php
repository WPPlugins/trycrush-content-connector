<?php
/**
 * A small redirect table for sites with no redirect plugin. A redirect only ever
 * answers a URL that would otherwise be a 404, so it never hides a live page,
 * and only to an address on this site.
 *
 * @package CrushConnector
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stores and serves redirects.
 */
class Crush_Connector_Redirects {

	const DB_VERSION = '1';

	/**
	 * The table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'crush_redirects';
	}

	/**
	 * Creates or updates the table (on activation and after an update).
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				source varchar(191) NOT NULL,
				target varchar(1000) NOT NULL,
				status smallint(3) unsigned NOT NULL DEFAULT 301,
				hits bigint(20) unsigned NOT NULL DEFAULT 0,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY source (source)
			) {$charset};"
		);
		update_option( Crush_Connector_Settings::DB_VERSION, self::DB_VERSION, false );
	}

	/**
	 * Installs the table when this version needs it (plugin updates skip the activation hook).
	 */
	public static function maybe_install() {
		if ( self::DB_VERSION !== get_option( Crush_Connector_Settings::DB_VERSION ) ) {
			self::install();
		}
	}

	/**
	 * Another plugin that manages redirects, if one runs; Crush then adds none of its own.
	 *
	 * @return string|null
	 */
	public static function manager() {
		if ( defined( 'REDIRECTION_VERSION' ) || class_exists( 'Red_Item' ) ) {
			return 'redirection';
		}
		if ( defined( 'WPSEO_PREMIUM_VERSION' ) ) {
			return 'yoast_premium';
		}
		if ( class_exists( '\RankMath\Helper' ) && method_exists( '\RankMath\Helper', 'is_module_active' ) && \RankMath\Helper::is_module_active( 'redirections' ) ) {
			return 'rank_math_redirections';
		}
		if ( defined( 'SRM_VERSION' ) || class_exists( 'SRM_Redirect' ) ) {
			return 'safe_redirect_manager';
		}
		if ( class_exists( 'Simple301Redirects' ) ) {
			return 'simple_301_redirects';
		}
		return null;
	}

	/**
	 * A source path, normalized: starts with one slash, no query, no trailing
	 * slash, and letters outside ASCII percent-encoded in lower case, the way
	 * WordPress writes its own links (/%d0%bf...), whether they arrive written
	 * out, as %D0%BF or as %d0%bf. A stored source and a visitor's address
	 * then compare alike.
	 *
	 * @param string $source The path.
	 * @return string '' when it is not a path on this site.
	 */
	public static function clean_source( $source ) {
		$source = trim( (string) $source );
		if ( '' === $source || '/' !== $source[0] || 0 === strpos( $source, '//' ) || preg_match( '/[\s<>"]/', $source ) ) {
			return '';
		}
		// Encoded before parsing: parse_url turns some bytes of a written-out letter into "_".
		$source = (string) preg_replace_callback(
			'/[\x80-\xff]|%[0-9A-Fa-f]{2}/',
			static function ( $match ) {
				return 1 === strlen( $match[0] ) ? sprintf( '%%%02x', ord( $match[0] ) ) : strtolower( $match[0] );
			},
			$source
		);
		$path   = (string) wp_parse_url( $source, PHP_URL_PATH );
		$path   = untrailingslashit( $path );
		if ( strlen( $path ) > 191 ) {
			return '';
		}
		return '' === $path ? '/' : $path;
	}

	/**
	 * A target on this site (a path, or a full address on this host).
	 *
	 * @param string $target The target.
	 * @return string '' when it leaves the site.
	 */
	public static function clean_target( $target ) {
		$target = trim( (string) $target );
		if ( '' === $target || strlen( $target ) > 1000 || preg_match( '/[\s<>"]/', $target ) ) {
			return '';
		}
		if ( '/' === $target[0] && 0 !== strpos( $target, '//' ) ) {
			return $target;
		}
		$valid = wp_validate_redirect( $target, '' );
		return '' === $valid ? '' : esc_url_raw( $valid );
	}

	/**
	 * The redirect stored for a source.
	 *
	 * @param string $source The path.
	 * @return array|null
	 */
	public static function find( $source ) {
		global $wpdb;
		$source = self::clean_source( $source );
		if ( '' === $source ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own small table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT source, target, status FROM %i WHERE source = %s', self::table(), $source ), ARRAY_A );
		return $row ? $row : null;
	}

	/**
	 * A redirect as save() would store it, or why it cannot be one: from a path on this site to a page on
	 * this site, and no other plugin managing redirects here.
	 *
	 * @param string $source Path.
	 * @param string $target Target on this site.
	 * @param int    $status 301 or 302.
	 * @return array|WP_Error
	 */
	public static function check( $source, $target, $status ) {
		if ( null !== self::manager() ) {
			return new WP_Error( 'redirect_manager_present', __( 'Another plugin manages redirects on this site.', 'trycrush-content-connector' ), array( 'status' => 409 ) );
		}
		$clean_source = self::clean_source( $source );
		$clean_target = self::clean_target( $target );
		if ( '' === $clean_source || '' === $clean_target ) {
			return new WP_Error( 'bad_redirect', __( 'A redirect goes from a path on this site to a page on this site.', 'trycrush-content-connector' ), array( 'status' => 400 ) );
		}
		return array(
			'source' => $clean_source,
			'target' => $clean_target,
			'status' => 302 === (int) $status ? 302 : 301,
		);
	}

	/**
	 * Adds or changes a redirect.
	 *
	 * @param string $source Path.
	 * @param string $target Target on this site.
	 * @param int    $status 301 or 302.
	 * @return array|WP_Error
	 */
	public static function save( $source, $target, $status ) {
		global $wpdb;
		$checked = self::check( $source, $target, $status );
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}
		$clean_source = $checked['source'];
		$clean_target = $checked['target'];
		$status       = $checked['status'];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a write to the plugin's own small table; find() reads it uncached.
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (source, target, status, updated_at) VALUES (%s, %s, %d, %s) ON DUPLICATE KEY UPDATE target = VALUES(target), status = VALUES(status), updated_at = VALUES(updated_at)',
				self::table(),
				$clean_source,
				$clean_target,
				$status,
				current_time( 'mysql', true )
			)
		);
		return array(
			'source' => $clean_source,
			'target' => $clean_target,
			'status' => $status,
		);
	}

	/**
	 * Serves a stored redirect for a URL that would be a 404.
	 */
	public static function maybe_redirect() {
		if ( ! is_404() || null !== self::manager() ) {
			return;
		}
		// esc_url_raw keeps an address's percent-encoded letters (sanitize_text_field drops them,
		// so /%d1%81... became /- and a redirect from a non-Latin address never answered).
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$home = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		// On a site in a subfolder, stored sources are relative to the site's own address.
		$base = untrailingslashit( $home );
		if ( '' !== $base && ( $path === $base || 0 === strpos( $path, $base . '/' ) ) ) {
			$path = substr( $path, strlen( $base ) );
		}
		$redirect = self::find( '' === $path ? '/' : $path );
		if ( ! $redirect ) {
			return;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a hit counter on the plugin's own table.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET hits = hits + 1 WHERE source = %s', self::table(), $redirect['source'] ) );
		$target = $redirect['target'];
		if ( '/' === $target[0] ) {
			$target = home_url( $target );
		}
		wp_safe_redirect( $target, (int) $redirect['status'] );
		exit;
	}
}
