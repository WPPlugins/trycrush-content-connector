<?php
/**
 * The questions and answers of an article Crush wrote, as structured data
 * (schema.org FAQPage, JSON-LD) in the page head, so search engines and AI
 * assistants read them. Crush sends them as data, never as a script inside
 * the post: WordPress saves post content through kses, which drops a script
 * tag and would leave its code on the page as text.
 *
 * @package CrushConnector
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps and prints the FAQ data.
 */
class Crush_Connector_Faq {

	/**
	 * The post meta that holds the list of questions and answers.
	 */
	const META_KEY = '_crush_faq';

	/**
	 * Questions kept per article at most.
	 */
	const MAX_ITEMS = 10;

	/**
	 * Whether the site's SEO plugin put a FAQPage into the structured data of this page.
	 *
	 * @var bool
	 */
	private static $seo_plugin_printed = false;

	/**
	 * Hooks the head output. The SEO plugins build their own structured data
	 * first (wp_head, priority 1): a FAQPage in it is noted, so a page never
	 * carries two.
	 */
	public static function register_front_end() {
		add_filter( 'wpseo_schema_graph', array( __CLASS__, 'note_graph' ), 99 );
		add_filter( 'rank_math/json_ld', array( __CLASS__, 'note_graph' ), 999 );
		add_filter( 'aioseo_schema_output', array( __CLASS__, 'note_graph' ), 99 );
		add_action( 'wp_head', array( __CLASS__, 'print_schema' ), 5 );
	}

	/**
	 * Notes a FAQPage in the structured data an SEO plugin is about to print. Changes nothing.
	 *
	 * @param mixed $graph The plugin's data.
	 * @return mixed
	 */
	public static function note_graph( $graph ) {
		if ( self::has_faq_page( $graph, 0 ) ) {
			self::$seo_plugin_printed = true;
		}
		return $graph;
	}

	/**
	 * Forgets what one page view noted (tests, and workers that serve many pages).
	 */
	public static function reset() {
		self::$seo_plugin_printed = false;
	}

	/**
	 * Whether structured data names a FAQPage anywhere in its first levels.
	 *
	 * @param mixed $data  The data.
	 * @param int   $depth How deep this call is.
	 * @return bool
	 */
	private static function has_faq_page( $data, $depth ) {
		if ( ! is_array( $data ) || $depth > 4 ) {
			return false;
		}
		if ( isset( $data['@type'] ) && in_array( 'FAQPage', (array) $data['@type'], true ) ) {
			return true;
		}
		foreach ( $data as $value ) {
			if ( is_array( $value ) && self::has_faq_page( $value, $depth + 1 ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the site's SEO plugin already prints a FAQPage for this post: it
	 * put one in its structured data, the post's text holds that plugin's own
	 * FAQ block, or the owner added a FAQ schema in Rank Math.
	 *
	 * @param WP_Post $post The post.
	 * @return bool
	 */
	public static function seo_plugin_prints_faq( $post ) {
		if ( null === Crush_Connector_SEO::active_plugin() ) {
			return false;
		}
		if ( self::$seo_plugin_printed ) {
			return true;
		}
		$content = isset( $post->post_content ) ? (string) $post->post_content : '';
		if ( preg_match( '#<!--\s+wp:(?:yoast|rank-math|aioseo|seopress|wpseopress)/faq#', $content ) ) {
			return true;
		}
		// Rank Math keeps a schema the owner added as an array in post meta.
		$own = get_post_meta( $post->ID, 'rank_math_schema_FAQPage', true );
		return ! empty( $own );
	}

	/**
	 * What Crush sent, as plain-text pairs: both parts present, capped, ten at most.
	 *
	 * @param mixed $value A list of arrays with question and answer.
	 * @return array
	 */
	public static function sanitize( $value ) {
		$items = array();
		if ( ! is_array( $value ) ) {
			return $items;
		}
		foreach ( $value as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['question'], $item['answer'] ) || ! is_string( $item['question'] ) || ! is_string( $item['answer'] ) ) {
				continue;
			}
			$question = self::cap( sanitize_text_field( $item['question'] ), 300 );
			$answer   = self::cap( sanitize_textarea_field( $item['answer'] ), 1500 );
			if ( '' === $question || '' === $answer ) {
				continue;
			}
			$items[] = array(
				'question' => $question,
				'answer'   => $answer,
			);
			if ( count( $items ) >= self::MAX_ITEMS ) {
				break;
			}
		}
		return $items;
	}

	/**
	 * Saves the article's FAQ with its post (an empty list removes it).
	 *
	 * @param int   $post_id The post.
	 * @param mixed $value   What Crush sent.
	 */
	public static function save( $post_id, $value ) {
		$items = self::sanitize( $value );
		if ( empty( $items ) ) {
			delete_post_meta( $post_id, self::META_KEY );
			return;
		}
		update_post_meta( $post_id, self::META_KEY, $items );
	}

	/**
	 * Prints the FAQ data of the post being viewed, when it is a live article Crush wrote.
	 */
	public static function print_schema() {
		if ( ! is_singular( 'post' ) ) {
			return;
		}
		echo self::json_ld( get_post( get_queried_object_id() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON encoded with < > & as \u escapes, so nothing in it can close the element.
	}

	/**
	 * The script element for a post, or '' when it has nothing to say: only a
	 * published post Crush wrote, never one behind a password (its text is
	 * hidden, so its answers are too), and only the questions and answers its
	 * text still shows (the owner may have edited one away).
	 *
	 * @param WP_Post|null $post The post.
	 * @return string
	 */
	public static function json_ld( $post ) {
		if ( ! $post || 'publish' !== $post->post_status || '' === (string) get_post_meta( $post->ID, '_crush_article_id', true ) ) {
			return '';
		}
		if ( post_password_required( $post ) ) {
			return '';
		}
		// Never a second FAQPage on a page whose SEO plugin prints one.
		if ( self::seo_plugin_prints_faq( $post ) ) {
			return '';
		}
		$visible  = self::plain( isset( $post->post_content ) ? $post->post_content : '' );
		$entities = array();
		foreach ( self::sanitize( get_post_meta( $post->ID, self::META_KEY, true ) ) as $item ) {
			if ( false === strpos( $visible, self::plain( $item['question'] ) ) || false === strpos( $visible, self::plain( $item['answer'] ) ) ) {
				continue;
			}
			$entities[] = array(
				'@type'          => 'Question',
				'name'           => $item['question'],
				'acceptedAnswer' => array(
					'@type' => 'Answer',
					'text'  => $item['answer'],
				),
			);
		}
		if ( empty( $entities ) ) {
			return '';
		}
		$json = wp_json_encode(
			array(
				'@context'   => 'https://schema.org',
				'@type'      => 'FAQPage',
				'mainEntity' => $entities,
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP
		);
		return $json ? '<script type="application/ld+json" data-crush="faq-schema">' . $json . '</script>' . "\n" : '';
	}

	/**
	 * Text as a reader sees it, for comparing: no tags, entities decoded, one space, lower case.
	 *
	 * @param string $html HTML or text.
	 * @return string
	 */
	private static function plain( $html ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
	}

	/**
	 * At most $max characters.
	 *
	 * @param string $text The text.
	 * @param int    $max  The cap.
	 * @return string
	 */
	private static function cap( $text, $max ) {
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max, 'UTF-8' ) : substr( $text, 0, $max );
	}
}
