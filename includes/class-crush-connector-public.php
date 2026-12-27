<?php
/**
 * Two small plain-text files on the public site: the IndexNow key file (so search
 * engines accept Crush's "this page changed" pings for this site) and /llms.txt,
 * only when the owner turned it on. Nothing else is added to public pages: no
 * credits, no links, no code that runs (the articles Crush wrote carry their
 * FAQ data in the page head, class-crush-connector-faq.php).
 *
 * @package CrushConnector
 */

defined( 'ABSPATH' ) || exit;

/**
 * Serves the key file and llms.txt.
 */
class Crush_Connector_Public {

	/**
	 * The request path relative to the site's own address (a site in a subfolder included).
	 *
	 * @return string
	 */
	private static function request_path() {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$base = untrailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
		if ( '' !== $base && ( $path === $base || 0 === strpos( $path, $base . '/' ) ) ) {
			$path = substr( $path, strlen( $base ) );
		}
		return $path;
	}

	/**
	 * Answers /{key}.txt and /llms.txt before WordPress looks for a page (parse_request).
	 */
	public static function maybe_serve() {
		$path = self::request_path();
		$key  = Crush_Connector_Settings::indexnow_key();
		if ( '' !== $key && '/' . $key . '.txt' === $path ) {
			self::send_text( $key );
		}
		if ( '/llms.txt' === $path && get_option( Crush_Connector_Settings::LLMS_ENABLED, false ) ) {
			$content = (string) get_option( Crush_Connector_Settings::LLMS_CONTENT, '' );
			if ( '' !== $content ) {
				self::send_text( $content );
			}
		}
	}

	/**
	 * Sends a plain-text answer and stops.
	 *
	 * @param string $text Sanitized when saved (sanitize_textarea_field); plain text, so no HTML escaping.
	 */
	private static function send_text( $text ) {
		status_header( 200 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a text/plain body, sanitized on save.
		exit;
	}
}
