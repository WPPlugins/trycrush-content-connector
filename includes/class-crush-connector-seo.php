<?php
/**
 * SEO titles and meta descriptions, written into the SEO plugin the site already
 * uses: Yoast SEO, Rank Math, All in One SEO or SEOPress. With none, the plugin
 * keeps its own two fields and prints them on single posts and pages. An
 * article's focus keyword goes into the SEO plugin's own field for it.
 *
 * @package CrushConnector
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes SEO fields.
 */
class Crush_Connector_SEO {

	/**
	 * Post meta keys per SEO plugin: title, description, then the focus
	 * keyword (the plugin's own store has no use for one).
	 *
	 * @var array
	 */
	private static $keys = array(
		'yoast'    => array( '_yoast_wpseo_title', '_yoast_wpseo_metadesc', '_yoast_wpseo_focuskw' ),
		'rankmath' => array( 'rank_math_title', 'rank_math_description', 'rank_math_focus_keyword' ),
		'seopress' => array( '_seopress_titles_title', '_seopress_titles_desc', '_seopress_analysis_target_kw' ),
		'crush'    => array( '_crush_seo_title', '_crush_seo_description', '' ),
	);

	/**
	 * The active SEO plugin, or null.
	 *
	 * @return string|null
	 */
	public static function active_plugin() {
		if ( defined( 'WPSEO_VERSION' ) ) {
			return 'yoast';
		}
		if ( defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath' ) ) {
			return 'rankmath';
		}
		if ( defined( 'AIOSEO_VERSION' ) || function_exists( 'aioseo' ) ) {
			return 'aioseo';
		}
		if ( defined( 'SEOPRESS_VERSION' ) ) {
			return 'seopress';
		}
		return null;
	}

	/**
	 * Where the fields live on this site.
	 *
	 * @return string
	 */
	private static function store() {
		$plugin = self::active_plugin();
		return null === $plugin ? 'crush' : $plugin;
	}

	/**
	 * The title and description a post has now.
	 *
	 * @param int $post_id Post id.
	 * @return array
	 */
	public static function read( $post_id ) {
		$store = self::store();
		if ( 'aioseo' === $store ) {
			$title       = '';
			$description = '';
			if ( class_exists( '\AIOSEO\Plugin\Common\Models\Post' ) ) {
				$row         = \AIOSEO\Plugin\Common\Models\Post::getPost( $post_id );
				$title       = isset( $row->title ) ? (string) $row->title : '';
				$description = isset( $row->description ) ? (string) $row->description : '';
			}
			return array(
				'plugin'      => $store,
				'title'       => '' === $title ? null : $title,
				'description' => '' === $description ? null : $description,
			);
		}
		$keys        = self::$keys[ $store ];
		$title       = (string) get_post_meta( $post_id, $keys[0], true );
		$description = (string) get_post_meta( $post_id, $keys[1], true );
		return array(
			'plugin'      => $store,
			'title'       => '' === $title ? null : $title,
			'description' => '' === $description ? null : $description,
		);
	}

	/**
	 * Writes the fields given (title, description, focus_keyword) and answers what the post holds after.
	 *
	 * @param int   $post_id Post id.
	 * @param array $fields  Keys title, description and focus_keyword, each optional.
	 * @return array
	 */
	public static function write( $post_id, $fields ) {
		$store  = self::store();
		$values = array();
		foreach ( array( 'title', 'description', 'focus_keyword' ) as $field ) {
			if ( isset( $fields[ $field ] ) && is_string( $fields[ $field ] ) ) {
				$values[ $field ] = sanitize_text_field( $fields[ $field ] );
			}
		}
		// An empty focus keyword is no keyword: the SEO plugin's own stays as it is.
		if ( isset( $values['focus_keyword'] ) && '' === $values['focus_keyword'] ) {
			unset( $values['focus_keyword'] );
		}
		if ( empty( $values ) ) {
			return self::read( $post_id );
		}
		if ( 'aioseo' === $store ) {
			if ( isset( $values['focus_keyword'] ) ) {
				$values['keyphrases'] = array( 'focus' => array( 'keyphrase' => $values['focus_keyword'] ) );
				unset( $values['focus_keyword'] );
			}
			if ( class_exists( '\AIOSEO\Plugin\Common\Models\Post' ) ) {
				\AIOSEO\Plugin\Common\Models\Post::savePost( $post_id, $values );
			}
			return self::read( $post_id );
		}
		$keys = self::$keys[ $store ];
		if ( isset( $values['title'] ) ) {
			update_post_meta( $post_id, $keys[0], $values['title'] );
		}
		if ( isset( $values['description'] ) ) {
			update_post_meta( $post_id, $keys[1], $values['description'] );
		}
		if ( isset( $values['focus_keyword'] ) && '' !== $keys[2] ) {
			update_post_meta( $post_id, $keys[2], $values['focus_keyword'] );
		}
		// Never a save of the whole post here: Yoast rebuilds its indexable when one of its own
		// fields changes, and a save would run the owner's page through kses for a user without
		// unfiltered_html (a network's site admin), dropping embeds and scripts from it.
		return self::read( $post_id );
	}

	/**
	 * Prints the plugin's own fields only when no SEO plugin runs, so a page never gets two titles.
	 */
	public static function register_front_end() {
		add_filter( 'pre_get_document_title', array( __CLASS__, 'document_title' ), 20 );
		add_action( 'wp_head', array( __CLASS__, 'meta_description' ), 1 );
		add_filter( 'hello_elementor_description_meta_tag', array( __CLASS__, 'theme_description_tag' ) );
	}

	/**
	 * The Hello Elementor theme prints a post's excerpt as a second meta
	 * description beside the SEO plugin's (wollesangelwelt.shop, Nov 12 2026:
	 * two description tags on one article). On an article Crush wrote the
	 * description comes from the SEO plugin or from this plugin, so the
	 * theme's copy is left out there; every other page keeps the theme's.
	 *
	 * @param bool $print Whether the theme prints its tag.
	 * @return bool
	 */
	public static function theme_description_tag( $print ) {
		return null !== Crush_Connector_Head::article() ? false : $print;
	}

	/**
	 * The title of a single post or page, when Crush wrote one and no SEO plugin runs.
	 *
	 * @param string $title The title WordPress would use.
	 * @return string
	 */
	public static function document_title( $title ) {
		if ( null !== self::active_plugin() || ! is_singular() ) {
			return $title;
		}
		$own = (string) get_post_meta( get_queried_object_id(), '_crush_seo_title', true );
		// WordPress prints a pre_get_document_title answer as it is: escape it here, as it escapes its own titles.
		return '' === $own ? $title : esc_html( $own );
	}

	/**
	 * The meta description of a single post or page, when Crush wrote one and
	 * no SEO plugin runs. An article Crush wrote that has none of its own
	 * (it arrived before the plugin was installed) gets its excerpt.
	 */
	public static function meta_description() {
		if ( null !== self::active_plugin() || ! is_singular() ) {
			return;
		}
		$post_id     = get_queried_object_id();
		$description = (string) get_post_meta( $post_id, '_crush_seo_description', true );
		if ( '' === $description ) {
			$post = Crush_Connector_Head::article();
			if ( $post && (int) $post->ID === (int) $post_id ) {
				$description = Crush_Connector_Head::description( $post );
			}
		}
		if ( '' !== $description ) {
			echo '<meta name="description" content="' . esc_attr( $description ) . '" />' . "\n";
		}
	}
}
