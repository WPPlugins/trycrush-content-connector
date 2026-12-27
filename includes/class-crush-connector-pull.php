<?php
/**
 * Talking to Crush over outbound HTTPS: pairing with the owner's code, the hello
 * that tells Crush how to reach the site, and pull mode (WP-Cron collects jobs
 * when the site refuses inbound requests, such as behind Cloudflare's bot check
 * or a firewall). Every request is signed; jobs run only from an answer Crush
 * signed for that very request.
 *
 * @package CrushConnector
 */

defined( 'ABSPATH' ) || exit;

/**
 * Outbound calls to Crush.
 */
class Crush_Connector_Pull {

	const HOOK_POLL  = 'crush_connector_poll';
	const HOOK_DAILY = 'crush_connector_daily';

	/** The code of Crush's answer (HTTP 410) once the owner disconnected this site in Crush. */
	const PAIRING_REVOKED = 'PAIRING_REVOKED';

	/**
	 * Crush's API address for a route.
	 *
	 * @param string $route Such as /website/wp/jobs.
	 * @return string
	 */
	private static function api( $route ) {
		return untrailingslashit( CRUSH_CONNECTOR_API_BASE ) . $route;
	}

	/**
	 * Schedules the next poll in $seconds (one event at a time).
	 *
	 * @param int $seconds Delay.
	 */
	public static function schedule( $seconds ) {
		$seconds = max( 60, min( DAY_IN_SECONDS, (int) $seconds ) );
		wp_clear_scheduled_hook( self::HOOK_POLL );
		wp_schedule_single_event( time() + $seconds, self::HOOK_POLL );
		if ( ! wp_next_scheduled( self::HOOK_DAILY ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK_DAILY );
		}
	}

	/**
	 * Stops every scheduled call (deactivation, disconnect).
	 */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK_POLL );
		wp_clear_scheduled_hook( self::HOOK_DAILY );
	}

	/**
	 * A signed request to Crush. The answer is trusted only when Crush signed it
	 * for this request, with one exception: an answer of HTTP 410 with code
	 * PAIRING_REVOKED (the owner disconnected this site in Crush, so Crush no
	 * longer holds the secret to sign with) makes the plugin forget its pairing
	 * and show the code field again. That answer can only disconnect, and it
	 * comes from Crush's own HTTPS address.
	 *
	 * @param string            $method GET or POST.
	 * @param string            $route  Such as /website/wp/jobs.
	 * @param array|object|null $data   The JSON body.
	 * @return array|WP_Error Keys status, data, signed; the error crush_pairing_revoked once Crush ended the pairing.
	 */
	private static function signed( $method, $route, $data = null ) {
		$body    = null === $data ? '' : (string) wp_json_encode( $data );
		$secret  = Crush_Connector_Settings::secret();
		$headers = Crush_Connector_Signature::request_headers( Crush_Connector_Settings::key_id(), $secret, $method, $route, $body );
		if ( '' !== $body ) {
			$headers['Content-Type'] = 'application/json';
		}
		$response = wp_remote_request(
			self::api( $route ),
			array(
				'method'  => $method,
				'headers' => $headers,
				'body'    => '' === $body ? null : $body,
				'timeout' => 15,
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$raw    = (string) wp_remote_retrieve_body( $response );
		$signed = Crush_Connector_Signature::verify_response(
			$secret,
			$headers['X-Crush-Nonce'],
			$raw,
			(string) wp_remote_retrieve_header( $response, 'x-crush-timestamp' ),
			(string) wp_remote_retrieve_header( $response, 'x-crush-signature' )
		);
		$decoded = json_decode( $raw, true );
		$status  = (int) wp_remote_retrieve_response_code( $response );
		if ( 410 === $status && is_array( $decoded ) && isset( $decoded['code'] ) && self::PAIRING_REVOKED === $decoded['code'] ) {
			Crush_Connector_Settings::revoke();
			self::unschedule();
			return new WP_Error( 'crush_pairing_revoked', __( 'Crush disconnected this site. Connect it again with a new code from Crush.', 'trycrush-content-connector' ) );
		}
		return array(
			'status' => $status,
			'data'   => is_array( $decoded ) ? $decoded : array(),
			'signed' => $signed,
		);
	}

	/**
	 * Whether an answer says Crush ended the pairing (nothing to retry, nothing to schedule).
	 *
	 * @param mixed $answer What signed() returned.
	 * @return bool
	 */
	private static function revoked( $answer ) {
		return is_wp_error( $answer ) && 'crush_pairing_revoked' === $answer->get_error_code();
	}

	/**
	 * Pairs with Crush using the code the owner pasted (an outbound call this site starts).
	 *
	 * @param string $code The code from Crush.
	 * @return true|WP_Error
	 */
	public static function pair( $code ) {
		$response = wp_remote_post(
			self::api( '/website/wp/plugin/pair' ),
			array(
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode(
					array(
						'code'           => $code,
						'home_url'       => home_url(),
						'rest_url'       => get_rest_url(),
						'plugin_version' => CRUSH_CONNECTOR_VERSION,
						'wp_version'     => get_bloginfo( 'version' ),
					)
				),
				'timeout' => 20,
			)
		);
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'crush_unreachable', __( 'This site could not reach Crush. Try again in a minute.', 'trycrush-content-connector' ) );
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) || ! is_array( $data ) ) {
			$message = is_array( $data ) && isset( $data['message'] ) ? sanitize_text_field( (string) $data['message'] ) : __( 'Crush did not accept this code.', 'trycrush-content-connector' );
			return new WP_Error( 'crush_pair_refused', $message );
		}
		$key_id = isset( $data['key_id'] ) ? (string) $data['key_id'] : '';
		$secret = isset( $data['secret'] ) ? (string) $data['secret'] : '';
		if ( ! Crush_Connector_Settings::save_pairing( $key_id, $secret, get_current_user_id() ) ) {
			return new WP_Error( 'crush_pair_refused', __( 'Crush sent pairing details this plugin cannot use. Update the plugin.', 'trycrush-content-connector' ) );
		}
		self::hello();
		return true;
	}

	/**
	 * Tells Crush how the site is (versions, SEO plugin, redirect plugin, llms.txt) and learns how Crush reaches it.
	 *
	 * @return true|WP_Error
	 */
	public static function hello() {
		if ( ! Crush_Connector_Settings::is_connected() ) {
			return new WP_Error( 'crush_not_connected', __( 'This site is not connected to Crush.', 'trycrush-content-connector' ) );
		}
		$answer = self::signed( 'POST', '/website/wp/plugin/hello', array( 'health' => Crush_Connector_Jobs::health() ) );
		if ( self::revoked( $answer ) ) {
			return $answer;
		}
		if ( is_wp_error( $answer ) ) {
			Crush_Connector_Settings::set_status( false, __( 'Could not reach Crush.', 'trycrush-content-connector' ) );
			self::schedule( 15 * MINUTE_IN_SECONDS );
			// Plain words on the settings page, as Connect says it, never the HTTP library's own error text.
			return new WP_Error( 'crush_unreachable', __( 'This site could not reach Crush. Try again in a minute.', 'trycrush-content-connector' ) );
		}
		if ( 200 !== $answer['status'] || ! $answer['signed'] ) {
			$message = isset( $answer['data']['message'] ) ? (string) $answer['data']['message'] : __( 'Crush refused the check in.', 'trycrush-content-connector' );
			Crush_Connector_Settings::set_status( false, $message );
			return new WP_Error( 'crush_hello_refused', $message );
		}
		$data = $answer['data'];
		if ( isset( $data['mode'] ) && in_array( $data['mode'], array( 'rest', 'push', 'pull' ), true ) ) {
			update_option( Crush_Connector_Settings::MODE, $data['mode'], false );
		}
		if ( isset( $data['indexnow_key'] ) && is_string( $data['indexnow_key'] ) && preg_match( '/^[A-Za-z0-9-]{8,128}$/', $data['indexnow_key'] ) ) {
			update_option( Crush_Connector_Settings::INDEXNOW_KEY, $data['indexnow_key'], false );
		}
		Crush_Connector_Settings::set_status( true );
		self::schedule( isset( $data['poll_after'] ) ? (int) $data['poll_after'] : HOUR_IN_SECONDS );
		return true;
	}

	/**
	 * One WP-Cron run: collect the jobs waiting for this site, run them, answer each.
	 */
	public static function poll() {
		if ( ! Crush_Connector_Settings::is_connected() ) {
			return;
		}
		// One poll at a time (WP-Cron can start twice); Crush leases jobs too.
		if ( false !== get_transient( Crush_Connector_Settings::POLL_LOCK ) ) {
			return;
		}
		set_transient( Crush_Connector_Settings::POLL_LOCK, 1, 2 * MINUTE_IN_SECONDS );
		$next = HOUR_IN_SECONDS;
		try {
			$answer = self::signed( 'GET', '/website/wp/jobs' );
			if ( self::revoked( $answer ) ) {
				return;
			}
			if ( is_wp_error( $answer ) ) {
				Crush_Connector_Settings::set_status( false, __( 'Could not reach Crush.', 'trycrush-content-connector' ) );
				$next = 15 * MINUTE_IN_SECONDS;
				return;
			}
			if ( 200 !== $answer['status'] || ! $answer['signed'] ) {
				// An unsigned answer is never acted on; only its status is shown.
				$message = isset( $answer['data']['message'] ) ? (string) $answer['data']['message'] : __( 'Crush refused the check in.', 'trycrush-content-connector' );
				Crush_Connector_Settings::set_status( false, $message );
				$next = 30 * MINUTE_IN_SECONDS;
				return;
			}
			$data = $answer['data'];
			if ( isset( $data['mode'] ) && in_array( $data['mode'], array( 'rest', 'push', 'pull' ), true ) ) {
				update_option( Crush_Connector_Settings::MODE, $data['mode'], false );
			}
			$next    = isset( $data['poll_after'] ) ? (int) $data['poll_after'] : HOUR_IN_SECONDS;
			$jobs    = isset( $data['jobs'] ) && is_array( $data['jobs'] ) ? array_slice( $data['jobs'], 0, 5 ) : array();
			$user_id = Crush_Connector_Settings::acting_user();
			if ( $jobs && ! $user_id ) {
				Crush_Connector_Settings::set_status( false, __( 'The WordPress user who connected Crush is gone or may not edit posts. Connect again.', 'trycrush-content-connector' ) );
				return;
			}
			if ( $jobs ) {
				// Content work only, whatever the connected user's role; the user before is back after the jobs.
				$before = Crush_Connector_Settings::act_for_crush( $user_id );
				try {
					foreach ( $jobs as $job ) {
						// An answer on the way may say Crush ended the pairing: the rest of the work stops here.
						if ( ! Crush_Connector_Settings::is_connected() ) {
							return;
						}
						self::run_and_ack( $job );
					}
				} finally {
					Crush_Connector_Settings::stop_acting( $before );
				}
			}
			Crush_Connector_Settings::set_status( true );
		} finally {
			delete_transient( Crush_Connector_Settings::POLL_LOCK );
			// A site Crush let go is not asked about again.
			if ( Crush_Connector_Settings::is_connected() ) {
				self::schedule( $next );
			}
		}
	}

	/**
	 * Runs one pulled job and answers Crush with exactly ok, result and error.
	 *
	 * @param array $job Id, kind, key, payload.
	 */
	private static function run_and_ack( $job ) {
		if ( ! is_array( $job ) || empty( $job['id'] ) || ! preg_match( '/^[0-9a-f]{24}$/', (string) $job['id'] ) ) {
			return;
		}
		$kind    = isset( $job['kind'] ) ? (string) $job['kind'] : '';
		$key     = isset( $job['key'] ) ? (string) $job['key'] : '';
		$payload = isset( $job['payload'] ) && is_array( $job['payload'] ) ? $job['payload'] : array();
		$result  = Crush_Connector_Jobs::run( $kind, $payload, $key );
		if ( is_wp_error( $result ) ) {
			$ack = array(
				'ok'    => false,
				'error' => array(
					'code'    => $result->get_error_code(),
					'message' => $result->get_error_message(),
				),
			);
		} else {
			$ack = array(
				'ok'     => true,
				'result' => (object) $result,
			);
		}
		self::signed( 'POST', '/website/wp/jobs/' . $job['id'] . '/ack', $ack );
	}

	/**
	 * The owner's Disconnect: tell Crush (best effort), then forget the pairing here.
	 */
	public static function disconnect() {
		if ( Crush_Connector_Settings::is_connected() ) {
			self::signed( 'POST', '/website/wp/plugin/disconnect', (object) array() );
		}
		Crush_Connector_Settings::forget_pairing();
		// The owner's own choice here: no note that Crush let the site go.
		delete_option( Crush_Connector_Settings::REVOKED );
		self::unschedule();
		Crush_Connector_Settings::set_status( false, __( 'Disconnected from Crush.', 'trycrush-content-connector' ) );
	}
}
