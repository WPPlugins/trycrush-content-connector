<?php
/**
 * What search engines, social networks and AI assistants read in the head of
 * an article Crush wrote, on a site with no SEO plugin: the canonical address
 * when WordPress prints none, Open Graph and Twitter tags with the cover, and
 * structured data (schema.org BlogPosting and BreadcrumbList as JSON-LD). The
 * meta description is printed by class-crush-connector-seo.php and the FAQ by
 * class-crush-connector-faq.php.
 *
 * With Yoast SEO, Rank Math, All in One SEO or SEOPress active this class
 * prints nothing: that plugin prints these tags, from the fields Crush wrote
 * into it, and a page never gets them twice.
 *
 * @package CrushConnector
 */

defined( 'ABSPATH' ) || exit;

/**
 * The head of an article.
 */
class Crush_Connector_Head {

	/**
	 * Hooks the head output.
	 */
	public static function register_front_end() {
		add_action( 'wp_head', array( __CLASS__, 'print_tags' ), 2 );
	}

	/**
	 * The post being viewed, when it is a live article Crush wrote that anyone may read.
	 *
	 * @return WP_Post|null
	 */
	public static function article() {
		if ( ! is_singular( 'post' ) ) {
			return null;
		}
		$post = get_post( get_queried_object_id() );
		if ( ! $post || 'publish' !== $post->post_status || ! Crush_Connector_Article::is_crush_post( $post ) || post_password_required( $post ) ) {
			return null;
		}
		return $post;
	}

	/**
	 * Prints the tags of the article being viewed.
	 */
	public static function print_tags() {
		$post = self::article();
		if ( ! $post || null !== Crush_Connector_SEO::active_plugin() ) {
			return;
		}
		/**
		 * Whether the plugin prints the social tags and structured data of a
		 * Crush article on a site with no SEO plugin.
		 *
		 * @param bool    $print True to print them.
		 * @param WP_Post $post  The post.
		 */
		if ( ! apply_filters( 'crush_connector_print_head', true, $post ) ) {
			return;
		}
		echo self::tags( $post ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every value is escaped where the tag is built (esc_attr, esc_url, JSON with < > & as \u escapes).
	}

	/**
	 * Text for a tag: no markup, entities decoded, one space, at most $max characters.
	 *
	 * @param string $text The text.
	 * @param int    $max  The cap.
	 * @return string
	 */
	public static function plain( $text, $max = 300 ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max, 'UTF-8' ) : substr( $text, 0, $max );
	}

	/**
	 * The description of an article: the one Crush wrote, else its excerpt.
	 *
	 * @param WP_Post $post The post.
	 * @return string
	 */
	public static function description( $post ) {
		$own = self::plain( get_post_meta( $post->ID, '_crush_seo_description', true ), 320 );
		return '' !== $own ? $own : self::plain( isset( $post->post_excerpt ) ? $post->post_excerpt : '', 320 );
	}

	/**
	 * The business an article speaks for: the byline name Crush sent, else the site's name.
	 *
	 * @param WP_Post $post The post.
	 * @return string
	 */
	public static function business( $post ) {
		$name = self::plain( get_post_meta( $post->ID, Crush_Connector_Article::AUTHOR_META, true ), 120 );
		return '' !== $name ? $name : self::plain( get_bloginfo( 'name' ), 120 );
	}

	/**
	 * The article's language as a BCP 47 tag: the one Crush sent, else the site's.
	 *
	 * @param WP_Post $post The post.
	 * @return string
	 */
	public static function language( $post ) {
		$own = (string) get_post_meta( $post->ID, Crush_Connector_Article::LANGUAGE_META, true );
		return preg_match( '/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$/', $own ) ? $own : str_replace( '_', '-', (string) get_bloginfo( 'language' ) );
	}

	/**
	 * The cover: its address, size and alt text, or null when the post has none.
	 *
	 * @param WP_Post $post The post.
	 * @return array|null
	 */
	public static function cover( $post ) {
		$id  = (int) get_post_thumbnail_id( $post->ID );
		$src = $id ? wp_get_attachment_image_src( $id, 'full' ) : false;
		if ( ! $src || empty( $src[0] ) ) {
			return null;
		}
		return array(
			'url'    => (string) $src[0],
			'width'  => isset( $src[1] ) ? (int) $src[1] : 0,
			'height' => isset( $src[2] ) ? (int) $src[2] : 0,
			'alt'    => self::plain( get_post_meta( $id, '_wp_attachment_image_alt', true ), 250 ),
		);
	}

	/**
	 * Whether another plugin prints Open Graph tags on this page (Jetpack does when its sharing tags are on).
	 *
	 * @return bool
	 */
	private static function other_open_graph() {
		return false !== has_action( 'wp_head', 'jetpack_og_tags' );
	}

	/**
	 * One meta element.
	 *
	 * @param string $attribute name or property.
	 * @param string $key       The tag.
	 * @param string $value     Its value.
	 * @return string
	 */
	private static function meta( $attribute, $key, $value ) {
		return '' === (string) $value ? '' : '<meta ' . $attribute . '="' . esc_attr( $key ) . '" content="' . esc_attr( $value ) . '" />' . "\n";
	}

	/**
	 * Every tag of an article, as one string.
	 *
	 * @param WP_Post $post The post.
	 * @return string
	 */
	public static function tags( $post ) {
		$url         = (string) get_permalink( $post );
		$own_title   = self::plain( get_post_meta( $post->ID, '_crush_seo_title', true ), 200 );
		$title       = '' !== $own_title ? $own_title : self::plain( $post->post_title, 200 );
		$description = self::description( $post );
		$cover       = self::cover( $post );
		$site        = self::plain( get_bloginfo( 'name' ), 120 );
		$published   = (string) get_post_time( 'c', true, $post );
		$modified    = (string) get_post_modified_time( 'c', true, $post );
		$out         = '';

		// WordPress prints the canonical address of a single post itself; only a site that took that away gets ours.
		if ( false === has_action( 'wp_head', 'rel_canonical' ) ) {
			$out .= '<link rel="canonical" href="' . esc_url( $url ) . '" />' . "\n";
		}

		if ( ! self::other_open_graph() ) {
			$out .= self::meta( 'property', 'og:type', 'article' );
			$out .= self::meta( 'property', 'og:title', $title );
			$out .= self::meta( 'property', 'og:description', $description );
			$out .= '<meta property="og:url" content="' . esc_url( $url ) . '" />' . "\n";
			$out .= self::meta( 'property', 'og:site_name', $site );
			$out .= self::meta( 'property', 'og:locale', (string) get_locale() );
			if ( $cover ) {
				$out .= '<meta property="og:image" content="' . esc_url( $cover['url'] ) . '" />' . "\n";
				$out .= $cover['width'] ? self::meta( 'property', 'og:image:width', (string) $cover['width'] ) : '';
				$out .= $cover['height'] ? self::meta( 'property', 'og:image:height', (string) $cover['height'] ) : '';
				$out .= self::meta( 'property', 'og:image:alt', $cover['alt'] );
			}
			$out .= self::meta( 'property', 'article:published_time', $published );
			$out .= self::meta( 'property', 'article:modified_time', $modified );
			$out .= self::meta( 'name', 'twitter:card', $cover ? 'summary_large_image' : 'summary' );
			$out .= self::meta( 'name', 'twitter:title', $title );
			$out .= self::meta( 'name', 'twitter:description', $description );
			if ( $cover ) {
				$out .= '<meta name="twitter:image" content="' . esc_url( $cover['url'] ) . '" />' . "\n";
			}
		}

		$json = wp_json_encode(
			array(
				'@context' => 'https://schema.org',
				'@graph'   => self::graph( $post ),
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP
		);
		if ( $json ) {
			$out .= '<script type="application/ld+json" data-crush="article-schema">' . $json . '</script>' . "\n";
		}
		return $out;
	}

	/**
	 * The structured data of an article: the business as its author and
	 * publisher, the article itself, and the way to it from the home page.
	 *
	 * @param WP_Post $post The post.
	 * @return array
	 */
	public static function graph( $post ) {
		$url      = (string) get_permalink( $post );
		$home     = (string) home_url( '/' );
		$cover    = self::cover( $post );
		$business = array(
			'@type' => 'Organization',
			'@id'   => $home . '#organization',
			'name'  => self::business( $post ),
			'url'   => $home,
		);
		$logo     = (string) get_site_icon_url( 512 );
		if ( '' !== $logo ) {
			$business['logo'] = array(
				'@type' => 'ImageObject',
				'url'   => $logo,
			);
		}

		$article = array(
			'@type'            => 'BlogPosting',
			'@id'              => $url . '#article',
			'mainEntityOfPage' => $url,
			'url'              => $url,
			'headline'         => self::plain( $post->post_title, 110 ),
			'datePublished'    => (string) get_post_time( 'c', true, $post ),
			'dateModified'     => (string) get_post_modified_time( 'c', true, $post ),
			'inLanguage'       => self::language( $post ),
			'author'           => array( '@id' => $home . '#organization' ),
			'publisher'        => array( '@id' => $home . '#organization' ),
		);
		$description = self::description( $post );
		if ( '' !== $description ) {
			$article['description'] = $description;
		}
		if ( $cover ) {
			$article['image'] = array(
				'@type' => 'ImageObject',
				'url'   => $cover['url'],
			);
			if ( $cover['width'] && $cover['height'] ) {
				$article['image']['width']  = $cover['width'];
				$article['image']['height'] = $cover['height'];
			}
		}

		// Home, the post's category when it has a real one, the post.
		$crumbs     = array(
			array(
				'name' => self::plain( get_bloginfo( 'name' ), 120 ),
				'item' => $home,
			),
		);
		$categories = get_the_category( $post->ID );
		$default    = (int) get_option( 'default_category', 0 );
		if ( is_array( $categories ) ) {
			foreach ( $categories as $category ) {
				if ( (int) $category->term_id === $default && 'uncategorized' === $category->slug ) {
					continue;
				}
				$link = get_category_link( $category->term_id );
				if ( is_string( $link ) && '' !== $link ) {
					$crumbs[]                  = array(
						'name' => self::plain( $category->name, 120 ),
						'item' => $link,
					);
					$article['articleSection'] = self::plain( $category->name, 120 );
				}
				break;
			}
		}
		$crumbs[] = array(
			'name' => self::plain( $post->post_title, 200 ),
			'item' => $url,
		);
		$items    = array();
		foreach ( $crumbs as $index => $crumb ) {
			$items[] = array(
				'@type'    => 'ListItem',
				'position' => $index + 1,
				'name'     => $crumb['name'],
				'item'     => $crumb['item'],
			);
		}

		return array(
			$business,
			$article,
			array(
				'@type'           => 'BreadcrumbList',
				'@id'             => $url . '#breadcrumb',
				'itemListElement' => $items,
			),
		);
	}
}
