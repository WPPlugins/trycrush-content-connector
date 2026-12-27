<?php
/**
 * The plugin's stored settings, in one place so uninstall.php removes them all.
 *
 * @package CrushConnector
 */

defined( 'ABSPATH' ) || exit;

/**
 * Options this plugin keeps.
 */
class Crush_Connector_Settings {

	const KEY_ID        = 'crush_connector_key_id';
	const SECRET        = 'crush_connector_secret';
	const ACTING_USER   = 'crush_connector_acting_user';
	const MODE          = 'crush_connector_mode';
	const STATUS        = 'crush_connector_status';
	const LLMS_ENABLED  = 'crush_connector_llms_enabled';
	const LLMS_CONTENT  = 'crush_connector_llms_content';
	const INDEXNOW_KEY  = 'crush_connector_indexnow_key';
	const DB_VERSION    = 'crush_connector_db_version';
	const REVOKED       = 'crush_connector_revoked';
	const NONCE_PREFIX  = 'crush_cn_';
	const POLL_LOCK     = 'crush_connector_polling';
	const SUGGESTED     = 'crush_connector_suggested';

	/**
	 * What Crush may do on this site while it acts for the user who connected it: content work only
	 * (posts, pages, their SEO fields, media, categories), never a setting, a user, a plugin or a theme,
	 * whatever that user's own role. Redirects and llms.txt are suggestions an administrator applies here.
	 */
	const CONTENT_CAPS = array(
		'read',
		'edit_posts',
		'edit_others_posts',
		'edit_published_posts',
		'edit_private_posts',
		'publish_posts',
		'read_private_posts',
		'edit_pages',
		'edit_others_pages',
		'edit_published_pages',
		'edit_private_pages',
		'publish_pages',
		'read_private_pages',
		'upload_files',
		'manage_categories',
		// WooCommerce products: their titles, descriptions and pictures are content too.
		'edit_products',
		'edit_others_products',
		'edit_published_products',
		'edit_private_products',
		'publish_products',
		'read_private_products',
		'manage_product_terms',
		'edit_product_terms',
		'assign_product_terms',
		'exist',
	);

	/**
	 * Every option name, for uninstall.
	 *
	 * @return string[]
	 */
	public static function all_options() {
		return array( self::KEY_ID, self::SECRET, self::ACTING_USER, self::MODE, self::STATUS, self::LLMS_ENABLED, self::LLMS_CONTENT, self::INDEXNOW_KEY, self::DB_VERSION, self::REVOKED, self::SUGGESTED );
	}

	/**
	 * The public key id Crush gave at pairing.
	 *
	 * @return string
	 */
	public static function key_id() {
		return (string) get_option( self::KEY_ID, '' );
	}

	/**
	 * The shared secret (never shown, never sent anywhere but in signatures).
	 *
	 * @return string
	 */
	public static function secret() {
		return (string) get_option( self::SECRET, '' );
	}

	/**
	 * Whether this site is paired with Crush.
	 *
	 * @return bool
	 */
	public static function is_connected() {
		return '' !== self::key_id() && '' !== self::secret();
	}

	/**
	 * Stores a pairing. The secret is not autoloaded.
	 *
	 * @param string $key_id  Public key id.
	 * @param string $secret  Shared secret.
	 * @param int    $user_id The administrator who connected; Crush's work runs as them.
	 * @return bool
	 */
	public static function save_pairing( $key_id, $secret, $user_id ) {
		if ( ! preg_match( '/^wpk_[0-9a-f]{24}$/', (string) $key_id ) || ! preg_match( '/^[0-9a-f]{64}$/', (string) $secret ) ) {
			return false;
		}
		update_option( self::KEY_ID, $key_id, false );
		update_option( self::SECRET, $secret, false );
		update_option( self::ACTING_USER, (int) $user_id, false );
		delete_option( self::REVOKED );
		return true;
	}

	/**
	 * Forgets the pairing on this site.
	 */
	public static function forget_pairing() {
		delete_option( self::KEY_ID );
		delete_option( self::SECRET );
		delete_option( self::ACTING_USER );
		delete_option( self::MODE );
	}

	/**
	 * Crush ended the pairing on its side (the owner disconnected the site in
	 * Crush): forget it here too, and remember when, so the settings page says
	 * so above the code field until the site is connected again.
	 */
	public static function revoke() {
		self::forget_pairing();
		update_option( self::REVOKED, time(), false );
		self::set_status( false );
	}

	/**
	 * When Crush ended the pairing on its side.
	 *
	 * @return int A timestamp, 0 when it did not.
	 */
	public static function revoked_at() {
		return (int) get_option( self::REVOKED, 0 );
	}

	/**
	 * The user Crush's work runs as, when that user still exists and may edit posts.
	 *
	 * @return int 0 when there is none.
	 */
	public static function acting_user() {
		$user_id = (int) get_option( self::ACTING_USER, 0 );
		if ( $user_id <= 0 ) {
			return 0;
		}
		$user = get_userdata( $user_id );
		return ( $user && user_can( $user, 'edit_posts' ) ) ? $user_id : 0;
	}

	/**
	 * How Crush reaches this site: rest, push or pull (from Crush's last answer).
	 *
	 * @return string
	 */
	public static function mode() {
		$mode = (string) get_option( self::MODE, '' );
		return in_array( $mode, array( 'rest', 'push', 'pull' ), true ) ? $mode : '';
	}

	/**
	 * Remembers the latest check-in, for the settings page.
	 *
	 * @param bool   $ok      Whether it worked.
	 * @param string $message Plain words when it did not.
	 */
	public static function set_status( $ok, $message = '' ) {
		update_option(
			self::STATUS,
			array(
				'ok'      => (bool) $ok,
				'message' => sanitize_text_field( $message ),
				'time'    => time(),
			),
			false
		);
	}

	/**
	 * The latest check-in.
	 *
	 * @return array
	 */
	public static function status() {
		$status = get_option( self::STATUS, array() );
		return is_array( $status ) ? $status : array();
	}

	/**
	 * The site's IndexNow key, as Crush assigned it.
	 *
	 * @return string
	 */
	public static function indexnow_key() {
		$key = (string) get_option( self::INDEXNOW_KEY, '' );
		return preg_match( '/^[A-Za-z0-9-]{8,128}$/', $key ) ? $key : '';
	}

	/**
	 * Runs what follows as the user who connected Crush, with content capabilities only
	 * (CONTENT_CAPS): a signed request or a pulled job can never act as an administrator.
	 *
	 * @param int $user_id The user who connected Crush (acting_user()).
	 * @return int The user who was current before, for stop_acting().
	 */
	public static function act_for_crush( $user_id ) {
		$before = get_current_user_id();
		// The limits first: setting the user runs kses_init, which must already see no unfiltered_html.
		if ( false === has_filter( 'user_has_cap', array( __CLASS__, 'content_caps_only' ) ) ) {
			add_filter( 'user_has_cap', array( __CLASS__, 'content_caps_only' ), PHP_INT_MAX, 4 );
		}
		// A multisite super admin passes every check before user_has_cap runs: map_meta_cap holds for them too.
		if ( false === has_filter( 'map_meta_cap', array( __CLASS__, 'content_meta_caps' ) ) ) {
			add_filter( 'map_meta_cap', array( __CLASS__, 'content_meta_caps' ), PHP_INT_MAX, 4 );
		}
		wp_set_current_user( (int) $user_id );
		// The same user as before (an Application Password login) sets nothing, so kses reads the limits here.
		if ( (int) $before === (int) $user_id && function_exists( 'kses_init' ) ) {
			kses_init();
		}
		return (int) $before;
	}

	/**
	 * Ends act_for_crush(): the capability limit goes and the user before is current again.
	 *
	 * @param int $before The user act_for_crush() returned.
	 */
	public static function stop_acting( $before ) {
		remove_filter( 'user_has_cap', array( __CLASS__, 'content_caps_only' ), PHP_INT_MAX );
		remove_filter( 'map_meta_cap', array( __CLASS__, 'content_meta_caps' ), PHP_INT_MAX );
		wp_set_current_user( (int) $before );
	}

	/**
	 * The map_meta_cap filter of act_for_crush(): for the current user, a check that needs any capability outside
	 * CONTENT_CAPS is not allowed, even for a multisite super admin.
	 *
	 * @param string[] $caps    The primitive capabilities the check needs.
	 * @param string   $cap     The capability asked for.
	 * @param int      $user_id The user.
	 * @param array    $args    The check's arguments.
	 * @return string[]
	 */
	public static function content_meta_caps( $caps, $cap, $user_id, $args ) {
		if ( (int) $user_id !== (int) get_current_user_id() ) {
			return $caps;
		}
		foreach ( (array) $caps as $primitive ) {
			if ( ! in_array( $primitive, self::CONTENT_CAPS, true ) ) {
				return array( 'do_not_allow' );
			}
		}
		return $caps;
	}

	/**
	 * The user_has_cap filter of act_for_crush(): the current user keeps only CONTENT_CAPS.
	 *
	 * @param array   $allcaps The user's capabilities.
	 * @param array   $caps    The primitive capabilities asked for.
	 * @param array   $args    The capability check's arguments.
	 * @param WP_User $user    The user.
	 * @return array
	 */
	public static function content_caps_only( $allcaps, $caps, $args, $user ) {
		if ( ! is_object( $user ) || (int) $user->ID !== (int) get_current_user_id() ) {
			return $allcaps;
		}
		return array_intersect_key( (array) $allcaps, array_flip( self::CONTENT_CAPS ) );
	}

	/**
	 * What Crush suggested and waits for an administrator here: redirects (by source path) and an llms.txt.
	 *
	 * @return array{redirects: array, llms: ?array}
	 */
	public static function suggested() {
		$saved = get_option( self::SUGGESTED, array() );
		$saved = is_array( $saved ) ? $saved : array();
		return array(
			'redirects' => isset( $saved['redirects'] ) && is_array( $saved['redirects'] ) ? $saved['redirects'] : array(),
			'llms'      => isset( $saved['llms'] ) && is_array( $saved['llms'] ) ? $saved['llms'] : null,
		);
	}

	/**
	 * Keeps Crush's suggestions (suggested()).
	 *
	 * @param array $suggested What suggested() returns, changed.
	 */
	public static function save_suggested( $suggested ) {
		$redirects = array_slice( (array) $suggested['redirects'], -50, 50, true );
		if ( empty( $redirects ) && empty( $suggested['llms'] ) ) {
			delete_option( self::SUGGESTED );
			return;
		}
		update_option(
			self::SUGGESTED,
			array(
				'redirects' => $redirects,
				'llms'      => $suggested['llms'],
			),
			false
		);
	}
}
