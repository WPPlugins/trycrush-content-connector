<?php
/**
 * HMAC signatures between this site and Crush, in both directions.
 *
 * The TypeScript twin is apps/api-core/src/website/destinations/wordpress/wordpress-signing.ts;
 * both check tests/signature-vectors.json. No WordPress functions here, so the
 * tests run without WordPress.
 *
 *   request:  crush-v1\n{METHOD}\n{route}\n{timestamp}\n{nonce}\n{sha256 hex of body}
 *   response: crush-v1-response\n{request nonce}\n{timestamp}\n{sha256 hex of body}
 *   header:   v1={hex HMAC-SHA256(secret, canonical)}
 *
 * The route is the route itself (/crush/v1/articles, /website/wp/jobs), never the
 * full URL, so /wp-json/ and ?rest_route= sign alike.
 *
 * @package CrushConnector
 */

defined( 'ABSPATH' ) || exit;

/**
 * Signs and checks requests and answers.
 */
class Crush_Connector_Signature {

	/**
	 * A signed request older or newer than this many seconds is refused.
	 */
	const MAX_SKEW = 300;

	/**
	 * The canonical text of a request.
	 *
	 * @param string $method    HTTP method.
	 * @param string $route     The route, such as /website/wp/jobs.
	 * @param string $timestamp Unix seconds.
	 * @param string $nonce     Random, used once.
	 * @param string $body      The exact body bytes.
	 * @return string
	 */
	public static function canonical_request( $method, $route, $timestamp, $nonce, $body ) {
		return implode( "\n", array( 'crush-v1', strtoupper( (string) $method ), (string) $route, (string) $timestamp, (string) $nonce, hash( 'sha256', (string) $body ) ) );
	}

	/**
	 * The canonical text of an answer to the request that carried $request_nonce.
	 *
	 * @param string $request_nonce The nonce of the request answered.
	 * @param string $timestamp     Unix seconds.
	 * @param string $body          The exact body bytes.
	 * @return string
	 */
	public static function canonical_response( $request_nonce, $timestamp, $body ) {
		return implode( "\n", array( 'crush-v1-response', (string) $request_nonce, (string) $timestamp, hash( 'sha256', (string) $body ) ) );
	}

	/**
	 * The signature header value.
	 *
	 * @param string $secret    The shared secret.
	 * @param string $canonical The canonical text.
	 * @return string
	 */
	public static function sign( $secret, $canonical ) {
		return 'v1=' . hash_hmac( 'sha256', $canonical, $secret );
	}

	/**
	 * A fresh nonce: 16 random bytes as 32 hex characters.
	 *
	 * @return string
	 */
	public static function new_nonce() {
		return bin2hex( random_bytes( 16 ) );
	}

	/**
	 * Headers for a signed request.
	 *
	 * @param string   $key_id Names the secret.
	 * @param string   $secret The shared secret.
	 * @param string   $method HTTP method.
	 * @param string   $route  The route.
	 * @param string   $body   The exact body.
	 * @param int|null $now    Unix seconds, for tests.
	 * @return array
	 */
	public static function request_headers( $key_id, $secret, $method, $route, $body, $now = null ) {
		$timestamp = (string) ( null === $now ? time() : (int) $now );
		$nonce     = self::new_nonce();
		return array(
			'X-Crush-Key'       => $key_id,
			'X-Crush-Timestamp' => $timestamp,
			'X-Crush-Nonce'     => $nonce,
			'X-Crush-Signature' => self::sign( $secret, self::canonical_request( $method, $route, $timestamp, $nonce, $body ) ),
		);
	}

	/**
	 * Checks a signed request. Returns '' when it is valid, else the reason:
	 * MISSING_HEADERS, BAD_FORMAT, CLOCK_SKEW or BAD_SIGNATURE. Whether the
	 * nonce was seen before is the caller's check, made after this passes.
	 *
	 * @param string   $secret    The shared secret.
	 * @param string   $method    HTTP method.
	 * @param string   $route     The route.
	 * @param string   $body      The exact body.
	 * @param string   $timestamp Header value.
	 * @param string   $nonce     Header value.
	 * @param string   $signature Header value.
	 * @param int|null $now       Unix seconds, for tests.
	 * @return string
	 */
	public static function verify_request( $secret, $method, $route, $body, $timestamp, $nonce, $signature, $now = null ) {
		if ( '' === (string) $timestamp || '' === (string) $nonce || '' === (string) $signature ) {
			return 'MISSING_HEADERS';
		}
		if ( ! preg_match( '/^\d{9,11}$/', (string) $timestamp ) || ! preg_match( '/^[A-Za-z0-9_-]{16,64}$/', (string) $nonce ) || ! preg_match( '/^v1=[0-9a-f]{64}$/', (string) $signature ) ) {
			return 'BAD_FORMAT';
		}
		$now = null === $now ? time() : (int) $now;
		if ( abs( $now - (int) $timestamp ) > self::MAX_SKEW ) {
			return 'CLOCK_SKEW';
		}
		$expected = self::sign( $secret, self::canonical_request( $method, $route, $timestamp, $nonce, $body ) );
		return hash_equals( $expected, (string) $signature ) ? '' : 'BAD_SIGNATURE';
	}

	/**
	 * Checks Crush's signature on an answer. Jobs run only from a signed answer.
	 *
	 * @param string   $secret        The shared secret.
	 * @param string   $request_nonce The nonce this site sent.
	 * @param string   $body          The exact body received.
	 * @param string   $timestamp     Header value.
	 * @param string   $signature     Header value.
	 * @param int|null $now           Unix seconds, for tests.
	 * @return bool
	 */
	public static function verify_response( $secret, $request_nonce, $body, $timestamp, $signature, $now = null ) {
		if ( ! preg_match( '/^\d{9,11}$/', (string) $timestamp ) || ! preg_match( '/^v1=[0-9a-f]{64}$/', (string) $signature ) ) {
			return false;
		}
		$now = null === $now ? time() : (int) $now;
		if ( abs( $now - (int) $timestamp ) > self::MAX_SKEW ) {
			return false;
		}
		$expected = self::sign( $secret, self::canonical_response( $request_nonce, $timestamp, $body ) );
		return hash_equals( $expected, (string) $signature );
	}
}
