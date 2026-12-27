<?php
/**
 * The crush/v1 REST routes. Each answers either a request Crush signed with the
 * shared secret (checked here, with a nonce that works once, a five minute
 * clock window and no query string beside the signed route), or a logged-in
 * administrator, or the user who paired the plugin, with the right capability
 * (the Application Password Crush holds). Pairing takes an administrator only.
 *
 * @package CrushConnector
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers and serves crush/v1.
 */
class Crush_Connector_Rest {

	const NS = 'crush/v1';

	/**
	 * Registers the routes (rest_api_init).
	 */
	public static function register() {
		$edit = static function ( $request ) {
			return self::authorize( $request, 'edit_posts' );
		};
		$id   = array(
			'id' => array(
				'validate_callback' => static function ( $value ) {
					return is_numeric( $value ) && (int) $value > 0;
				},
			),
		);

		register_rest_route(
			self::NS,
			'/health',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'health' ),
				'permission_callback' => $edit,
			)
		);
		register_rest_route(
			self::NS,
			'/articles',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => self::job( 'article.upsert' ),
				'permission_callback' => $edit,
			)
		);
		register_rest_route(
			self::NS,
			'/articles/lookup',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => self::job( 'article.lookup' ),
				'permission_callback' => $edit,
			)
		);
		register_rest_route(
			self::NS,
			'/articles/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => self::job( 'article.read' ),
					'permission_callback' => $edit,
					'args'                => $id,
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => self::job( 'article.update' ),
					'permission_callback' => $edit,
					'args'                => $id,
				),
			)
		);
		register_rest_route(
			self::NS,
			'/seo/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => self::job( 'seo.read' ),
					'permission_callback' => $edit,
					'args'                => $id,
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => self::job( 'seo.write' ),
					'permission_callback' => $edit,
					'args'                => $id,
				),
			)
		);
		register_rest_route(
			self::NS,
			'/media/(?P<id>\d+)/alt',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => self::job( 'media.alt.read' ),
					'permission_callback' => $edit,
					'args'                => $id,
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => self::job( 'media.alt.write' ),
					'permission_callback' => $edit,
					'args'                => $id,
				),
			)
		);
		register_rest_route(
			self::NS,
			'/redirects',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => self::job( 'redirect.write' ),
				'permission_callback' => $edit,
			)
		);
		register_rest_route(
			self::NS,
			'/redirects/lookup',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => self::job( 'redirect.read' ),
				'permission_callback' => $edit,
			)
		);
		register_rest_route(
			self::NS,
			'/llms',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => self::job( 'llms.read' ),
					'permission_callback' => $edit,
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => self::job( 'llms.write' ),
					'permission_callback' => $edit,
				),
			)
		);
		register_rest_route(
			self::NS,
			'/inventory',
			array(
				// POST so the type and page travel in the signed body: a signed request carries no query string.
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => self::job( 'inventory.read' ),
				'permission_callback' => $edit,
			)
		);
		register_rest_route(
			self::NS,
			'/pair',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'pair' ),
				'permission_callback' => static function () {
					// An administrator's own login only: a signature cannot pair (there is no secret yet).
					return current_user_can( 'manage_options' );
				},
			)
		);
		register_rest_route(
			self::NS,
			'/disconnect',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'disconnect' ),
				'permission_callback' => static function ( $request ) {
					return self::authorize( $request, 'edit_posts', true );
				},
			)
		);
	}

	/**
	 * Lets a request in: signed by Crush (then it runs as the user who connected), or a logged-in user who can.
	 *
	 * @param WP_REST_Request $request     The request.
	 * @param string          $capability  What the user needs.
	 * @param bool            $signed_only Only Crush's signature counts.
	 * @return true|WP_Error
	 */
	public static function authorize( $request, $capability, $signed_only = false ) {
		$signature = (string) $request->get_header( 'x-crush-signature' );
		if ( '' !== $signature ) {
			$secret = Crush_Connector_Settings::secret();
			if ( '' === $secret || (string) $request->get_header( 'x-crush-key' ) !== Crush_Connector_Settings::key_id() ) {
				return new WP_Error( 'crush_unknown_key', __( 'This site is not connected to Crush with this key.', 'trycrush-content-connector' ), array( 'status' => 401 ) );
			}
			// The signature covers the route, never a query string, so a signed request carries none (plain permalinks aside).
			$query = (array) $request->get_query_params();
			unset( $query['rest_route'] );
			if ( ! empty( $query ) ) {
				return new WP_Error( 'crush_bad_format', __( 'A signed request carries no query string.', 'trycrush-content-connector' ), array( 'status' => 401 ) );
			}
			$nonce     = (string) $request->get_header( 'x-crush-nonce' );
			$timestamp = (string) $request->get_header( 'x-crush-timestamp' );
			$refusal   = Crush_Connector_Signature::verify_request(
				$secret,
				$request->get_method(),
				$request->get_route(),
				(string) $request->get_body(),
				$timestamp,
				$nonce,
				$signature
			);
			if ( '' !== $refusal ) {
				return new WP_Error( 'crush_' . strtolower( $refusal ), __( 'The signature on this request does not check out.', 'trycrush-content-connector' ), array( 'status' => 401 ) );
			}
			// add_option refuses a name already stored, so of two copies arriving together only one passes (prune_nonces clears old markers).
			if ( ! add_option( Crush_Connector_Settings::NONCE_PREFIX . md5( $nonce ), $timestamp, '', 'no' ) ) {
				return new WP_Error( 'crush_replayed', __( 'This request was already received.', 'trycrush-content-connector' ), array( 'status' => 401 ) );
			}
			$user_id = Crush_Connector_Settings::acting_user();
			if ( ! $user_id ) {
				return new WP_Error( 'crush_no_user', __( 'The WordPress user who connected Crush is gone or may not edit posts. Connect again.', 'trycrush-content-connector' ), array( 'status' => 403 ) );
			}
			// Content work only, whatever the connected user's role (Crush_Connector_Settings::CONTENT_CAPS).
			Crush_Connector_Settings::act_for_crush( $user_id );
			return current_user_can( $capability ) ? true : new WP_Error( 'crush_forbidden', __( 'The WordPress user who connected Crush may not do this.', 'trycrush-content-connector' ), array( 'status' => 403 ) );
		}
		if ( ! $signed_only && is_user_logged_in() ) {
			// Crush's own login: an administrator, or the user who paired the plugin. Not every user who can edit posts.
			$crush_user = current_user_can( 'manage_options' ) || get_current_user_id() === Crush_Connector_Settings::acting_user();
			// Crush's own login with an Application Password works with content capabilities only, as a signed request does.
			if ( $crush_user && function_exists( 'rest_get_authenticated_app_password' ) && rest_get_authenticated_app_password() ) {
				Crush_Connector_Settings::act_for_crush( get_current_user_id() );
			}
			if ( $crush_user && current_user_can( $capability ) ) {
				return true;
			}
			return new WP_Error( 'crush_forbidden', __( 'Only an administrator or the user who connected Crush may do this.', 'trycrush-content-connector' ), array( 'status' => 403 ) );
		}
		return new WP_Error( 'crush_unauthorized', __( 'This request is not signed by Crush.', 'trycrush-content-connector' ), array( 'status' => 401 ) );
	}

	/**
	 * Clears nonce markers older than the clock window (daily). A replay that old
	 * already fails the clock check.
	 */
	public static function prune_nonces() {
		global $wpdb;
		$before = time() - ( 2 * Crush_Connector_Signature::MAX_SKEW + 60 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own markers, none autoloaded.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d", $wpdb->esc_like( Crush_Connector_Settings::NONCE_PREFIX ) . '%', $before ) );
	}

	/**
	 * A route callback that runs one job kind with the request's fields.
	 *
	 * @param string $kind The job kind.
	 * @return callable
	 */
	private static function job( $kind ) {
		return static function ( $request ) use ( $kind ) {
			$payload = $request->get_json_params();
			$payload = is_array( $payload ) ? $payload : array();
			unset( $payload['id'] );
			// The id comes from the signed route only, never from the body or the query.
			$url = (array) $request->get_url_params();
			if ( isset( $url['id'] ) ) {
				$payload['id'] = absint( $url['id'] );
			}
			$result = Crush_Connector_Jobs::run( $kind, $payload, (string) $request->get_header( 'idempotency-key' ) );
			return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
		};
	}

	/**
	 * The site's health for Crush.
	 *
	 * @return WP_REST_Response
	 */
	public static function health() {
		return rest_ensure_response( Crush_Connector_Jobs::health() );
	}

	/**
	 * Crush pairs the plugin itself, logged in with an administrator's Application Password.
	 *
	 * @param WP_REST_Request $request Has key_id and secret.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function pair( $request ) {
		$saved = Crush_Connector_Settings::save_pairing( (string) $request->get_param( 'key_id' ), (string) $request->get_param( 'secret' ), get_current_user_id() );
		if ( ! $saved ) {
			return new WP_Error( 'crush_bad_pairing', __( 'The pairing details are not valid.', 'trycrush-content-connector' ), array( 'status' => 400 ) );
		}
		update_option( Crush_Connector_Settings::MODE, 'rest', false );
		Crush_Connector_Pull::schedule( 60 );
		return rest_ensure_response( array( 'paired' => true ) );
	}

	/**
	 * Crush disconnected this site: forget the pairing here too, and the
	 * settings page says so above the code field.
	 *
	 * @return WP_REST_Response
	 */
	public static function disconnect() {
		Crush_Connector_Settings::revoke();
		Crush_Connector_Pull::unschedule();
		return rest_ensure_response( array( 'disconnected' => true ) );
	}
}
