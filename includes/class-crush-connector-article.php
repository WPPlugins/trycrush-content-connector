<?php
/**
 * How an article Crush wrote shows inside the site's own theme: a proper
 * byline, its blocks styled, and its cover printed once.
 *
 * - Byline: when the WordPress user Crush posts as shows under a login or a
 *   system name ("tipoart_manager", "admin"), the post shows the business
 *   name Crush sent with it instead. The site's users are never changed, and
 *   a user with a real name keeps it.
 * - Styles: one small stylesheet for the blocks Crush's articles carry (key
 *   points, contents, product cards...), loaded only on those posts.
 * - Cover: the featured image is always set; when the theme prints none on a
 *   single post, the plugin prints it above the text, once.
 *
 * Only posts Crush wrote are touched, and nothing here runs in the admin.
 *
 * @package CrushConnector
 */

defined( 'ABSPATH' ) || exit;

/**
 * An article on the public page.
 */
class Crush_Connector_Article {

	/**
	 * The post meta with the name shown as the author (the business).
	 */
	const AUTHOR_META = '_crush_author_name';

	/**
	 * The post meta with the article's language (a BCP 47 tag, "de" or "pt-BR").
	 */
	const LANGUAGE_META = '_crush_language';

	/**
	 * The stylesheet's handle.
	 */
	const STYLE_HANDLE = 'crush-connector-article';

	/**
	 * Display names that are a role or a mailbox, not a person or a business.
	 *
	 * @var array
	 */
	private static $account_words = array( 'admin', 'administrator', 'editor', 'author', 'manager', 'webmaster', 'root', 'user', 'test', 'demo', 'wordpress', 'wp', 'owner', 'staff', 'support', 'info', 'office', 'shop', 'store', 'team', 'sales', 'marketing', 'seo' );

	/**
	 * Images the theme asked for while it printed the page body (attachment id => true).
	 *
	 * @var array
	 */
	private static $seen = array();

	/**
	 * Whether the plugin printed the cover on this page already.
	 *
	 * @var bool
	 */
	private static $printed = false;

	/**
	 * Hooks the public page. Nothing is hooked in the admin: its lists show the real user.
	 */
	public static function register_front_end() {
		if ( is_admin() ) {
			return;
		}
		add_filter( 'the_author', array( __CLASS__, 'filter_the_author' ), 20 );
		add_filter( 'get_the_author_display_name', array( __CLASS__, 'filter_display_name' ), 20, 2 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_styles' ) );
		add_filter( 'post_thumbnail_html', array( __CLASS__, 'saw_thumbnail' ), 10, 3 );
		add_filter( 'wp_get_attachment_image_src', array( __CLASS__, 'saw_image_src' ), 10, 2 );
		add_filter( 'the_content', array( __CLASS__, 'filter_content' ), 20 );
	}

	/**
	 * Forgets what one page view saw (tests, and long-running workers that serve many pages).
	 */
	public static function reset() {
		self::$seen    = array();
		self::$printed = false;
	}

	/**
	 * Whether a post is an article Crush wrote.
	 *
	 * @param WP_Post|null $post The post.
	 * @return bool
	 */
	public static function is_crush_post( $post ) {
		return $post && 'post' === $post->post_type && '' !== (string) get_post_meta( $post->ID, '_crush_article_id', true );
	}

	/**
	 * Whether a post carries Crush's blocks: one Crush wrote, or one whose text
	 * still has them (an article that arrived before the plugin was installed).
	 *
	 * @param WP_Post|null $post The post.
	 * @return bool
	 */
	public static function has_crush_blocks( $post ) {
		if ( ! $post || 'post' !== $post->post_type ) {
			return false;
		}
		$content = isset( $post->post_content ) ? (string) $post->post_content : '';
		return self::is_crush_post( $post ) || false !== strpos( $content, 'class="crush-' ) || false !== strpos( $content, 'data-crush="' );
	}

	// ------------------------------------------------------------------ byline

	/**
	 * Whether a display name is a login or a system account rather than a name
	 * a reader should see as the author.
	 *
	 * @param string       $display The user's display name.
	 * @param object|false $user    The user (user_login, user_nicename, user_email), when known.
	 * @return bool
	 */
	public static function looks_like_account( $display, $user = false ) {
		$name = trim( (string) $display );
		if ( '' === $name ) {
			return true;
		}
		$lower = function_exists( 'mb_strtolower' ) ? mb_strtolower( $name, 'UTF-8' ) : strtolower( $name );
		if ( $user ) {
			foreach ( array( 'user_login', 'user_nicename', 'user_email' ) as $field ) {
				if ( isset( $user->$field ) && '' !== (string) $user->$field && strtolower( (string) $user->$field ) === $lower ) {
					return true;
				}
			}
		}
		if ( false !== strpos( $name, '@' ) || in_array( $lower, self::$account_words, true ) ) {
			return true;
		}
		// One word with an underscore, a digit or a dot in it: "tipoart_manager", "shop2024", "j.smith".
		return ! preg_match( '/\s/u', $name ) && (bool) preg_match( '/[_0-9.]/', $name );
	}

	/**
	 * The name to show as the author of a post instead of its WordPress user's,
	 * or '' when the user's own name stays: only on a post Crush wrote that
	 * carries a byline name, and only when the user's name is an account name.
	 *
	 * @param WP_Post|null $post The post.
	 * @return string
	 */
	public static function byline_for( $post ) {
		if ( ! self::is_crush_post( $post ) ) {
			return '';
		}
		$name = trim( (string) get_post_meta( $post->ID, self::AUTHOR_META, true ) );
		if ( '' === $name ) {
			return '';
		}
		$user = get_userdata( (int) $post->post_author );
		if ( $user && ! self::looks_like_account( isset( $user->display_name ) ? (string) $user->display_name : '', $user ) ) {
			return '';
		}
		return $name;
	}

	/**
	 * The author name themes print (the_author, get_the_author).
	 *
	 * @param string $name The user's display name.
	 * @return string
	 */
	public static function filter_the_author( $name ) {
		$byline = self::byline_for( get_post() );
		return '' === $byline ? $name : $byline;
	}

	/**
	 * The author's display name read another way (get_the_author_meta), for the author of the post being shown.
	 *
	 * @param string $value   The display name.
	 * @param int    $user_id The user asked about.
	 * @return string
	 */
	public static function filter_display_name( $value, $user_id = 0 ) {
		$post = get_post();
		if ( ! $post || (int) $post->post_author !== (int) $user_id ) {
			return $value;
		}
		$byline = self::byline_for( $post );
		return '' === $byline ? $value : $byline;
	}

	// ------------------------------------------------------------------ styles

	/**
	 * Loads the stylesheet on a single post that carries Crush's blocks, and nowhere else.
	 */
	public static function enqueue_styles() {
		if ( ! is_singular( 'post' ) || ! self::has_crush_blocks( get_post( get_queried_object_id() ) ) ) {
			return;
		}
		wp_enqueue_style( self::STYLE_HANDLE, plugins_url( 'assets/crush-article.css', CRUSH_CONNECTOR_FILE ), array(), CRUSH_CONNECTOR_VERSION );
	}

	// ------------------------------------------------------------------ cover

	/**
	 * Whether WordPress is printing the page's body now. A classic theme
	 * prints the head first; a block theme builds the whole body before the
	 * head. What SEO plugins read while the head is printed (the featured
	 * image for their social tags, the text for a description) never counts.
	 *
	 * @return bool
	 */
	public static function in_page_body() {
		if ( is_admin() || is_feed() || ! did_action( 'template_redirect' ) || doing_action( 'wp_head' ) ) {
			return false;
		}
		if ( did_action( 'wp_head' ) ) {
			return true;
		}
		return function_exists( 'wp_is_block_theme' ) && wp_is_block_theme();
	}

	/**
	 * Notes a featured image the theme printed (the_post_thumbnail and the featured image block).
	 *
	 * @param string $html         The image element.
	 * @param int    $post_id      The post.
	 * @param int    $thumbnail_id The attachment.
	 * @return string
	 */
	public static function saw_thumbnail( $html, $post_id = 0, $thumbnail_id = 0 ) {
		if ( '' !== (string) $html && $thumbnail_id && self::in_page_body() ) {
			self::$seen[ (int) $thumbnail_id ] = true;
		}
		return $html;
	}

	/**
	 * Notes an image whose address the theme asked for (a page builder's featured image, a header background).
	 *
	 * @param array|false $image         The address, width and height.
	 * @param int         $attachment_id The attachment.
	 * @return array|false
	 */
	public static function saw_image_src( $image, $attachment_id = 0 ) {
		if ( $image && $attachment_id && self::in_page_body() ) {
			self::$seen[ (int) $attachment_id ] = true;
		}
		return $image;
	}

	/**
	 * The cover of a post Crush wrote, as a figure, or '' when the page shows it
	 * already: the theme printed the featured image above, or the text itself
	 * carries it.
	 *
	 * @param WP_Post $post    The post.
	 * @param string  $content Its text as it is about to print.
	 * @return string
	 */
	public static function cover_html( $post, $content ) {
		$id = (int) get_post_thumbnail_id( $post->ID );
		if ( ! $id || isset( self::$seen[ $id ] ) ) {
			return '';
		}
		$url  = (string) wp_get_attachment_url( $id );
		$file = '' === $url ? '' : (string) preg_replace( '/\.[A-Za-z0-9]+$/', '', wp_basename( $url ) );
		if ( false !== strpos( $content, 'wp-image-' . $id ) || ( '' !== $file && false !== strpos( $content, '/' . $file ) ) ) {
			return '';
		}
		// The first picture of the page: loaded at once, never lazily.
		$image = wp_get_attachment_image(
			$id,
			'large',
			false,
			array(
				'class'         => 'crush-cover-image',
				'loading'       => 'eager',
				'fetchpriority' => 'high',
				'decoding'      => 'async',
			)
		);
		return '' === (string) $image ? '' : '<figure class="crush-cover">' . $image . '</figure>' . "\n";
	}

	/**
	 * Prints the cover above the text of a post Crush wrote, once, when the
	 * theme printed no featured image before the text. Never in an excerpt, a
	 * feed, a list of posts or another post's text on the same page.
	 *
	 * @param string $content The post's text.
	 * @return string
	 */
	public static function filter_content( $content ) {
		if ( self::$printed || ! is_singular( 'post' ) || ! is_main_query() || doing_filter( 'get_the_excerpt' ) || ! self::in_page_body() ) {
			return $content;
		}
		$post = get_post();
		if ( ! $post || (int) $post->ID !== (int) get_queried_object_id() || ! self::is_crush_post( $post ) || post_password_required( $post ) ) {
			return $content;
		}
		/**
		 * Whether the plugin may print the cover of a Crush article above its
		 * text when the theme prints no featured image.
		 *
		 * @param bool    $print True to print it.
		 * @param WP_Post $post  The post.
		 */
		if ( ! apply_filters( 'crush_connector_print_cover', true, $post ) ) {
			return $content;
		}
		// Set before the image is built: building it asks for the image's address, which must not count as the theme's.
		self::$printed = true;
		return self::cover_html( $post, (string) $content ) . $content;
	}
}
