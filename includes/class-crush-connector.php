<?php
/**
 * Wires the plugin into WordPress.
 *
 * @package CrushConnector
 */

defined( 'ABSPATH' ) || exit;

/**
 * Bootstrap.
 */
class Crush_Connector {

	/**
	 * Hooks everything.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_meta' ) );
		add_action( 'init', array( 'Crush_Connector_Redirects', 'maybe_install' ) );
		add_action( 'init', array( __CLASS__, 'keep_schedule' ) );
		add_action( 'rest_api_init', array( 'Crush_Connector_Rest', 'register' ) );
		add_action( 'parse_request', array( 'Crush_Connector_Public', 'maybe_serve' ), 0 );
		add_action( 'template_redirect', array( 'Crush_Connector_Redirects', 'maybe_redirect' ), 1 );
		add_action( Crush_Connector_Pull::HOOK_POLL, array( 'Crush_Connector_Pull', 'poll' ) );
		add_action( Crush_Connector_Pull::HOOK_DAILY, array( 'Crush_Connector_Pull', 'hello' ) );
		add_action( Crush_Connector_Pull::HOOK_DAILY, array( 'Crush_Connector_Rest', 'prune_nonces' ) );
		Crush_Connector_SEO::register_front_end();
		Crush_Connector_Head::register_front_end();
		Crush_Connector_Faq::register_front_end();
		Crush_Connector_Article::register_front_end();
		if ( is_admin() ) {
			Crush_Connector_Admin::register();
		}
	}

	/**
	 * The article id and idempotency key Crush stores on its posts, the name
	 * shown as the author, the article's language and its FAQ, writable over
	 * the REST API (so a retried draft is found by key) by a user who may edit
	 * the post and may publish: Crush connects only such a user, and a
	 * contributor's draft can never be made to look like Crush's. Shown in the
	 * edit context only, never in public answers.
	 */
	public static function register_meta() {
		foreach ( array( '_crush_article_id', '_crush_idempotency_key', Crush_Connector_Article::AUTHOR_META, Crush_Connector_Article::LANGUAGE_META ) as $key ) {
			register_post_meta(
				'post',
				$key,
				array(
					'type'              => 'string',
					'single'            => true,
					'show_in_rest'      => array(
						'schema' => array(
							'type'    => 'string',
							'context' => array( 'edit' ),
						),
					),
					'sanitize_callback' => 'sanitize_text_field',
					'auth_callback'     => static function ( $allowed, $meta_key, $post_id ) {
						return current_user_can( 'edit_post', $post_id ) && current_user_can( 'publish_posts' );
					},
				)
			);
		}
		// The article's FAQ, written by Crush over REST when it connects with an Application Password (the same rule).
		register_post_meta(
			'post',
			Crush_Connector_Faq::META_KEY,
			array(
				'type'              => 'array',
				'single'            => true,
				'show_in_rest'      => array(
					'schema' => array(
						'type'    => 'array',
						'context' => array( 'edit' ),
						'items'   => array(
							'type'       => 'object',
							'properties' => array(
								'question' => array( 'type' => 'string' ),
								'answer'   => array( 'type' => 'string' ),
							),
						),
					),
				),
				'sanitize_callback' => array( 'Crush_Connector_Faq', 'sanitize' ),
				'auth_callback'     => static function ( $allowed, $meta_key, $post_id ) {
					return current_user_can( 'edit_post', $post_id ) && current_user_can( 'publish_posts' );
				},
			)
		);
	}

	/**
	 * Activation: the redirect table, and the first check in when already paired.
	 */
	public static function activate() {
		Crush_Connector_Redirects::install();
		if ( Crush_Connector_Settings::is_connected() ) {
			Crush_Connector_Pull::schedule( 60 );
		}
	}

	/**
	 * A connected site with no scheduled check-in (another copy of the plugin was deactivated and cleared the shared
	 * schedule) gets it back: the copy that stays keeps the connection working.
	 */
	public static function keep_schedule() {
		if ( Crush_Connector_Settings::is_connected() && ! wp_next_scheduled( Crush_Connector_Pull::HOOK_DAILY ) ) {
			Crush_Connector_Pull::schedule( 60 );
		}
	}

	/**
	 * Deactivation: no more scheduled calls. Settings and redirects stay until uninstall.
	 */
	public static function deactivate() {
		Crush_Connector_Pull::unschedule();
	}
}
