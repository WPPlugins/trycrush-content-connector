<?php
/**
 * Everything Crush can ask this site to do, in one place. A signed crush/v1
 * request and a job collected in pull mode run the same code, as the user who
 * connected the site, with that user's capabilities.
 *
 * Crush sends content and field values only, never code.
 *
 * @package CrushConnector
 */

defined( 'ABSPATH' ) || exit;

/**
 * Runs Crush's jobs.
 */
class Crush_Connector_Jobs {

	/**
	 * Posts, pages or products answered per inventory page.
	 */
	const INVENTORY_PAGE = 100;

	/**
	 * Pictures listed per post at most (a product's photo and its gallery).
	 */
	const INVENTORY_IMAGES = 20;

	/**
	 * Categories reported to Crush at most (a blog has a handful).
	 */
	const REPORTED_CATEGORIES = 100;

	/**
	 * Slugs tried for one article at most (its own, then the alternatives Crush sent).
	 */
	const SLUG_TRIES = 4;

	/**
	 * Pictures inside one article copied into the media library at most.
	 */
	const MAX_PICTURES = 12;

	/**
	 * The one host Crush keeps its pictures on (its DigitalOcean Spaces
	 * bucket), matched exactly: any other bucket on that service, or any
	 * other name under trycrush.ai, belongs to somebody else.
	 */
	const PICTURE_HOST = 'ads-analytics.nyc3.digitaloceanspaces.com';

	/**
	 * Largest picture downloaded, in bytes (Crush's pictures are a few
	 * hundred KB; the same cap as Crush's own uploads to WordPress).
	 */
	const MAX_PICTURE_BYTES = 10485760;

	/**
	 * What this version can do for an article beyond saving it. Crush reads
	 * the list from the health report and sends the newer fields only to a
	 * plugin that names them; an older plugin reports no list at all.
	 *
	 * @return array
	 */
	public static function capabilities() {
		return array( 'faq', 'article_meta', 'head', 'byline', 'styles', 'cover', 'slug', 'site_facts', 'content_images' );
	}

	/**
	 * Runs one job.
	 *
	 * @param string $kind    The job kind (article.upsert, seo.write, ...).
	 * @param array  $payload Its fields.
	 * @param string $key     Its idempotency key.
	 * @return array|WP_Error
	 */
	public static function run( $kind, $payload, $key = '' ) {
		$payload = is_array( $payload ) ? $payload : array();
		switch ( (string) $kind ) {
			case 'article.lookup':
				$post = self::find_by_key( isset( $payload['key'] ) ? (string) $payload['key'] : (string) $key );
				return $post ? array(
					'found' => true,
					'post'  => self::post_view( $post ),
				) : array( 'found' => false );

			case 'article.upsert':
				return self::upsert( $payload, $key );

			case 'article.read':
				$id   = isset( $payload['id'] ) ? absint( $payload['id'] ) : 0;
				$post = $id ? get_post( $id ) : null;
				if ( ! $post || 'trash' === $post->post_status ) {
					return array( 'post' => self::missing( $id ) );
				}
				return current_user_can( 'read_post', $post->ID ) ? array( 'post' => self::post_view( $post ) ) : self::forbidden();

			case 'article.update':
				return self::update( $payload );

			case 'seo.read':
			case 'seo.write':
				$post = self::editable_post( $payload );
				if ( is_wp_error( $post ) ) {
					return $post;
				}
				return 'seo.read' === $kind ? Crush_Connector_SEO::read( $post->ID ) : Crush_Connector_SEO::write( $post->ID, $payload );

			case 'media.alt.read':
			case 'media.alt.write':
				return self::media_alt( $kind, $payload );

			case 'redirect.read':
			case 'redirect.write':
				if ( ! current_user_can( 'edit_pages' ) ) {
					return self::forbidden();
				}
				$source = isset( $payload['source'] ) ? (string) $payload['source'] : '';
				if ( 'redirect.write' === $kind ) {
					// A redirect changes how the site answers: Crush only suggests it, an administrator applies it here.
					$checked = Crush_Connector_Redirects::check( $source, isset( $payload['target'] ) ? (string) $payload['target'] : '', isset( $payload['status'] ) ? (int) $payload['status'] : 301 );
					if ( is_wp_error( $checked ) ) {
						return $checked;
					}
					$suggested                                       = Crush_Connector_Settings::suggested();
					$suggested['redirects'][ $checked['source'] ] = $checked + array( 'at' => time() );
					Crush_Connector_Settings::save_suggested( $suggested );
				}
				$found     = Crush_Connector_Redirects::find( $source );
				$waiting   = Crush_Connector_Settings::suggested()['redirects'];
				$key       = Crush_Connector_Redirects::clean_source( $source );
				return array(
					'source'    => $source,
					'target'    => $found ? $found['target'] : null,
					'status'    => $found ? (int) $found['status'] : null,
					'suggested' => isset( $waiting[ $key ] ) ? $waiting[ $key ]['target'] : null,
				);

			case 'llms.read':
			case 'llms.write':
				if ( ! current_user_can( 'edit_pages' ) ) {
					return self::forbidden();
				}
				if ( 'llms.write' === $kind ) {
					// A file at the site's root: Crush only suggests it, an administrator applies it here.
					// Plain text, tags out; a link's %xx stays (sanitize_textarea_field drops it, breaking links to non-Latin pages).
					$content = trim( wp_check_invalid_utf8( wp_strip_all_tags( isset( $payload['content'] ) ? (string) $payload['content'] : '' ) ) );
					// A summary, never a whole site: anything longer is refused (an llms.txt is a few hundred words).
					if ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $content ) : strlen( $content ) ) > 20000 ) {
						return new WP_Error( 'llms_too_long', __( 'An llms.txt is a short summary: this one is too long.', 'trycrush-content-connector' ), array( 'status' => 400 ) );
					}
					if ( '' !== $content ) {
						$suggested         = Crush_Connector_Settings::suggested();
						$suggested['llms'] = array(
							'content' => $content,
							'at'      => time(),
						);
						Crush_Connector_Settings::save_suggested( $suggested );
					}
				}
				$waiting = Crush_Connector_Settings::suggested()['llms'];
				return array(
					'content'   => (string) get_option( Crush_Connector_Settings::LLMS_CONTENT, '' ),
					'enabled'   => (bool) get_option( Crush_Connector_Settings::LLMS_ENABLED, false ),
					'suggested' => $waiting ? (string) $waiting['content'] : null,
				);

			case 'inventory.read':
				return self::inventory( $payload );
		}
		return new WP_Error( 'unknown_job', __( 'Crush asked for something this version of the plugin does not know. Update the plugin.', 'trycrush-content-connector' ), array( 'status' => 400 ) );
	}

	/**
	 * What the plugin reports about the site (hello and the health route).
	 *
	 * @return array
	 */
	public static function health() {
		return array(
			'ok'               => true,
			'version'          => CRUSH_CONNECTOR_VERSION,
			'wp_version'       => get_bloginfo( 'version' ),
			'php_version'      => PHP_VERSION,
			'seo_plugin'       => Crush_Connector_SEO::active_plugin(),
			'redirect_manager' => Crush_Connector_Redirects::manager(),
			'llms_enabled'     => (bool) get_option( Crush_Connector_Settings::LLMS_ENABLED, false ),
			'indexnow_key'     => '' !== Crush_Connector_Settings::indexnow_key(),
			'indexnow_plugin'  => self::indexnow_plugin_active(),
			'permalinks'       => get_option( 'permalink_structure' ) ? 'pretty' : 'plain',
			'cron_disabled'    => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			'rest_url'         => get_rest_url(),
			'home_url'         => home_url(),
			'capabilities'     => self::capabilities(),
			// The site's name (it follows a title in the title tag), its theme, and its categories with the default one,
			// so Crush files each article in the category that fits and never leaves one in "Uncategorized".
			'site_name'        => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			'theme'            => (string) get_stylesheet(),
			'default_category' => (int) get_option( 'default_category', 0 ),
			'categories'       => self::categories(),
		);
	}

	/**
	 * The site's post categories, the most used first: id, name, slug and how many posts each holds.
	 *
	 * @return array
	 */
	public static function categories() {
		$terms = get_terms(
			array(
				'taxonomy'   => 'category',
				'hide_empty' => false,
				'number'     => self::REPORTED_CATEGORIES,
				'orderby'    => 'count',
				'order'      => 'DESC',
			)
		);
		$out   = array();
		if ( ! is_array( $terms ) ) {
			return $out;
		}
		foreach ( $terms as $term ) {
			$out[] = array(
				'id'    => (int) $term->term_id,
				'name'  => wp_specialchars_decode( (string) $term->name, ENT_QUOTES ),
				'slug'  => (string) $term->slug,
				'count' => (int) $term->count,
			);
		}
		return $out;
	}

	/**
	 * One page of the site's published posts, pages or WooCommerce products,
	 * for the fixes Crush proposes: each one's id, address and title, the SEO
	 * title and description the site's SEO plugin keeps (or this plugin's own
	 * two fields), and its pictures with their alt text (the featured image,
	 * and a product's gallery). Only what the connecting user may read; it
	 * changes nothing.
	 *
	 * @param array $payload type (post, page or product) and page (from 1).
	 * @return array|WP_Error
	 */
	private static function inventory( $payload ) {
		$type = isset( $payload['type'] ) ? (string) $payload['type'] : '';
		if ( ! in_array( $type, array( 'post', 'page', 'product' ), true ) ) {
			return new WP_Error( 'bad_type', __( 'Crush lists posts, pages and products only.', 'trycrush-content-connector' ), array( 'status' => 400 ) );
		}
		if ( ! current_user_can( 'edit_posts' ) ) {
			return self::forbidden();
		}
		$page = max( 1, isset( $payload['page'] ) ? absint( $payload['page'] ) : 1 );
		$none = array(
			'type'       => $type,
			'page'       => $page,
			'pages'      => 0,
			'seo_plugin' => Crush_Connector_SEO::active_plugin(),
			'items'      => array(),
		);
		// Products are WooCommerce's: a site without it has none.
		if ( ! post_type_exists( $type ) ) {
			return $none;
		}
		$query = new WP_Query(
			array(
				'post_type'           => $type,
				'post_status'         => 'publish',
				'posts_per_page'      => self::INVENTORY_PAGE,
				'paged'               => $page,
				'orderby'             => 'ID',
				'order'               => 'ASC',
				'ignore_sticky_posts' => true,
				// The whole site as it is: a translation or membership plugin's filter would hide posts from the list.
				'suppress_filters'    => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- a read-only list of the site's own published posts, a page of 100 at a time, about once a week.
			)
		);
		$items = array();
		foreach ( $query->posts as $post ) {
			if ( ! current_user_can( 'read_post', $post->ID ) ) {
				continue;
			}
			$seo     = Crush_Connector_SEO::read( $post->ID );
			$items[] = array(
				'id'              => (int) $post->ID,
				'type'            => $type,
				'link'            => (string) get_permalink( $post ),
				'title'           => (string) $post->post_title,
				'slug'            => (string) $post->post_name,
				'modified_gmt'    => self::gmt_date( $post->post_modified_gmt ),
				'seo_title'       => $seo['title'],
				'seo_description' => $seo['description'],
				'images'          => self::images_of( $post, $type ),
			);
		}
		return array_merge( $none, array( 'pages' => (int) $query->max_num_pages, 'items' => $items ) );
	}

	/**
	 * A post's pictures: the featured image, then a product's gallery, each with its id, alt text and address.
	 *
	 * @param WP_Post $post The post.
	 * @param string  $type Its type.
	 * @return array
	 */
	private static function images_of( $post, $type ) {
		$ids = array( (int) get_post_thumbnail_id( $post->ID ) );
		if ( 'product' === $type ) {
			$gallery = (string) get_post_meta( $post->ID, '_product_image_gallery', true );
			$ids     = array_merge( $ids, array_map( 'absint', explode( ',', $gallery ) ) );
		}
		$out = array();
		foreach ( array_slice( array_values( array_unique( array_filter( $ids ) ) ), 0, self::INVENTORY_IMAGES ) as $id ) {
			$url = wp_get_attachment_url( $id );
			if ( ! $url ) {
				continue;
			}
			$out[] = array(
				'id'  => $id,
				'alt' => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
				'url' => (string) $url,
			);
		}
		return $out;
	}

	/**
	 * Whether another plugin already pings IndexNow for this site (Microsoft's
	 * IndexNow plugin, or Rank Math with its Instant Indexing module on), so
	 * Crush leaves the pings to it.
	 *
	 * @return bool
	 */
	public static function indexnow_plugin_active() {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( is_plugin_active( 'indexnow/indexnow-url-submission.php' ) ) {
			return true;
		}
		$modules = get_option( 'rank_math_modules', array() );
		return is_plugin_active( 'seo-by-rank-math/rank-math.php' ) && is_array( $modules ) && in_array( 'instant-indexing', $modules, true );
	}

	/**
	 * A post as Crush sees it.
	 *
	 * @param WP_Post $post The post.
	 * @return array
	 */
	public static function post_view( $post ) {
		return array(
			'id'           => (int) $post->ID,
			'status'       => (string) $post->post_status,
			'link'         => (string) get_permalink( $post ),
			'slug'         => (string) $post->post_name,
			// The change stamp Crush compares before it publishes a draft again (a save in the admin moves it), as the REST API writes it.
			'modified_gmt' => self::gmt_date( $post->post_modified_gmt ),
			'date_gmt'     => self::gmt_date( $post->post_date_gmt ),
		);
	}

	/**
	 * A GMT date as the REST API writes it ("2026-10-25T10:00:00"), null for
	 * WordPress's empty date (a draft that was never scheduled).
	 *
	 * @param string $mysql The date as WordPress stores it.
	 * @return string|null
	 */
	private static function gmt_date( $mysql ) {
		if ( empty( $mysql ) || '0000-00-00 00:00:00' === $mysql ) {
			return null;
		}
		return mysql_to_rfc3339( $mysql );
	}

	/**
	 * A post that is not on the site (deleted or in the trash).
	 *
	 * @param int $id The id Crush asked about.
	 * @return array
	 */
	private static function missing( $id ) {
		return array(
			'id'     => (int) $id,
			'status' => 'missing',
			'link'   => null,
			'slug'   => null,
		);
	}

	/**
	 * The error for work the connecting user may not do.
	 *
	 * @return WP_Error
	 */
	private static function forbidden() {
		return new WP_Error( 'crush_forbidden', __( 'The WordPress user who connected Crush may not do this.', 'trycrush-content-connector' ), array( 'status' => 403 ) );
	}

	/**
	 * The post an idempotency key made (in the trash counts as gone): one the
	 * user Crush runs as may edit, written by someone who may publish. A
	 * contributor's draft carrying Crush's key is never taken for Crush's.
	 *
	 * @param string $key The key.
	 * @return WP_Post|null
	 */
	public static function find_by_key( $key ) {
		if ( '' === (string) $key ) {
			return null;
		}
		$posts = get_posts(
			array(
				'post_type'        => 'post',
				'post_status'      => array( 'draft', 'pending', 'future', 'publish', 'private' ),
				'meta_key'         => '_crush_idempotency_key', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one exact key, once per article.
				'meta_value'       => (string) $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- one exact key, once per article.
				'posts_per_page'   => 10,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'no_found_rows'    => true,
			)
		);
		foreach ( $posts as $post ) {
			if ( current_user_can( 'edit_post', $post->ID ) && user_can( (int) $post->post_author, 'publish_posts' ) ) {
				return $post;
			}
		}
		return null;
	}

	/**
	 * Creates the draft for a key, or answers the one the key already made.
	 *
	 * @param array  $payload Key and article.
	 * @param string $key     The key from the request header, when the payload has none.
	 * @return array|WP_Error
	 */
	private static function upsert( $payload, $key ) {
		$key = isset( $payload['key'] ) ? (string) $payload['key'] : (string) $key;
		if ( ! preg_match( '/^[A-Za-z0-9:_.\-]{1,190}$/', $key ) ) {
			return new WP_Error( 'bad_key', __( 'This article has no valid key.', 'trycrush-content-connector' ), array( 'status' => 400 ) );
		}
		if ( ! current_user_can( 'edit_posts' ) ) {
			return self::forbidden();
		}
		$existing = self::find_by_key( $key );
		if ( $existing ) {
			return array(
				'existing' => true,
				'post'     => self::post_view( $existing ),
			);
		}
		// add_option fails when the name exists, so two copies of one job never both create a post.
		$lock = 'crush_lock_' . md5( $key );
		if ( ! add_option( $lock, time(), '', 'no' ) ) {
			if ( (int) get_option( $lock, 0 ) > time() - 120 ) {
				return new WP_Error( 'busy', __( 'This article is being saved right now.', 'trycrush-content-connector' ), array( 'status' => 409 ) );
			}
			// A lock left by a crash two minutes ago is taken over.
			update_option( $lock, time(), false );
		}
		try {
			$existing = self::find_by_key( $key );
			if ( $existing ) {
				return array(
					'existing' => true,
					'post'     => self::post_view( $existing ),
				);
			}
			$article = isset( $payload['article'] ) && is_array( $payload['article'] ) ? $payload['article'] : array();
			$title   = sanitize_text_field( isset( $article['title'] ) ? (string) $article['title'] : '' );
			$post_id = wp_insert_post(
				array(
					'post_type'    => 'post',
					'post_status'  => 'draft',
					'post_title'   => $title,
					'post_content' => self::localize_pictures( wp_kses_post( isset( $article['content'] ) ? (string) $article['content'] : '' ), 0, $title ),
					'post_excerpt' => sanitize_textarea_field( isset( $article['excerpt'] ) ? (string) $article['excerpt'] : '' ),
					'post_name'    => self::free_slug( $article ),
					'post_author'  => get_current_user_id(),
					'meta_input'   => array(
						'_crush_article_id'      => sanitize_text_field( isset( $article['article_id'] ) ? (string) $article['article_id'] : '' ),
						'_crush_idempotency_key' => $key,
					),
				),
				true
			);
			if ( is_wp_error( $post_id ) ) {
				return $post_id;
			}
			self::apply_extras( $post_id, $article );
			return array(
				'existing' => false,
				'post'     => self::post_view( get_post( $post_id ) ),
			);
		} finally {
			delete_option( $lock );
		}
	}

	/**
	 * The address of a new article: its own slug, or the first of the
	 * alternatives Crush sent that nothing on the site holds. A draft keeps any
	 * slug, and WordPress would number a held one ("slug-2") only on the day the
	 * post goes live, so each is asked about as if the post were public. When
	 * every one is held, the article's own goes and WordPress numbers it.
	 *
	 * @param array $article Has slug and, from Crush, slug_alternatives.
	 * @return string
	 */
	public static function free_slug( $article ) {
		$wanted = array( isset( $article['slug'] ) ? (string) $article['slug'] : '' );
		if ( isset( $article['slug_alternatives'] ) && is_array( $article['slug_alternatives'] ) ) {
			foreach ( $article['slug_alternatives'] as $alternative ) {
				if ( is_string( $alternative ) ) {
					$wanted[] = $alternative;
				}
			}
		}
		$first = '';
		foreach ( array_slice( $wanted, 0, self::SLUG_TRIES ) as $slug ) {
			$slug = sanitize_title( $slug );
			if ( '' === $slug ) {
				continue;
			}
			if ( '' === $first ) {
				$first = $slug;
			}
			if ( wp_unique_post_slug( $slug, 0, 'publish', 'post', 0 ) === $slug ) {
				return $slug;
			}
		}
		return $first;
	}

	/**
	 * A post Crush wrote, that the connecting user may edit. Crush never changes the owner's other posts this way.
	 *
	 * @param array $payload Has the id.
	 * @return WP_Post|WP_Error
	 */
	private static function crush_post( $payload ) {
		$id   = isset( $payload['id'] ) ? absint( $payload['id'] ) : 0;
		$post = $id ? get_post( $id ) : null;
		if ( ! $post || 'trash' === $post->post_status ) {
			return new WP_Error( 'not_found', __( 'That post is not on the site any more.', 'trycrush-content-connector' ), array( 'status' => 404 ) );
		}
		if ( '' === (string) get_post_meta( $post->ID, '_crush_article_id', true ) ) {
			return new WP_Error( 'not_crush_post', __( 'Crush only changes posts it wrote.', 'trycrush-content-connector' ), array( 'status' => 403 ) );
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return self::forbidden();
		}
		return $post;
	}

	/**
	 * Any post or page the connecting user may edit (for approved SEO fixes).
	 *
	 * @param array $payload Has the id.
	 * @return WP_Post|WP_Error
	 */
	private static function editable_post( $payload ) {
		$id   = isset( $payload['id'] ) ? absint( $payload['id'] ) : 0;
		$post = $id ? get_post( $id ) : null;
		if ( ! $post || 'attachment' === $post->post_type ) {
			return new WP_Error( 'not_found', __( 'That page is not on the site any more.', 'trycrush-content-connector' ), array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return self::forbidden();
		}
		return $post;
	}

	/**
	 * Changes a post Crush wrote: its status (publish, a scheduled date, back to draft) or its content.
	 *
	 * @param array $payload Id and the fields to change.
	 * @return array|WP_Error
	 */
	private static function update( $payload ) {
		$post = self::crush_post( $payload );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$fields = array( 'ID' => $post->ID );
		if ( isset( $payload['title'] ) ) {
			$fields['post_title'] = sanitize_text_field( (string) $payload['title'] );
		}
		if ( isset( $payload['content'] ) ) {
			$title                  = isset( $fields['post_title'] ) ? $fields['post_title'] : (string) $post->post_title;
			$fields['post_content'] = self::localize_pictures( wp_kses_post( (string) $payload['content'] ), $post->ID, $title );
		}
		if ( isset( $payload['excerpt'] ) ) {
			$fields['post_excerpt'] = sanitize_textarea_field( (string) $payload['excerpt'] );
		}
		if ( isset( $payload['status'] ) ) {
			$status = (string) $payload['status'];
			if ( ! in_array( $status, array( 'draft', 'publish', 'future' ), true ) ) {
				return new WP_Error( 'bad_status', __( 'Crush can only publish, schedule or unpublish.', 'trycrush-content-connector' ), array( 'status' => 400 ) );
			}
			if ( 'draft' !== $status && ! current_user_can( 'publish_post', $post->ID ) ) {
				return new WP_Error( 'rest_cannot_publish', __( 'The WordPress user who connected Crush may not publish posts.', 'trycrush-content-connector' ), array( 'status' => 403 ) );
			}
			$fields['post_status'] = $status;
			if ( 'future' === $status ) {
				$date = isset( $payload['date_gmt'] ) ? (string) $payload['date_gmt'] : '';
				if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/', $date ) ) {
					return new WP_Error( 'bad_date', __( 'A scheduled post needs its date.', 'trycrush-content-connector' ), array( 'status' => 400 ) );
				}
				$gmt                     = gmdate( 'Y-m-d H:i:s', (int) strtotime( str_replace( 'T', ' ', $date ) . ' UTC' ) );
				$fields['post_date_gmt'] = $gmt;
				$fields['post_date']     = get_date_from_gmt( $gmt );
				$fields['edit_date']     = true;
			}
		}
		$result = wp_update_post( $fields, true );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		self::apply_extras( $post->ID, $payload );
		clean_post_cache( $post->ID );
		return array( 'post' => self::post_view( get_post( $post->ID ) ) );
	}

	/**
	 * Tags, the category, the cover, the SEO fields, the FAQ, the byline name and the language of an article.
	 *
	 * @param int   $post_id The post.
	 * @param array $article Fields: tags, category, cover_url, cover_alt, title, seo_title, seo_description, focus_keyword, faq, author_name, language.
	 */
	private static function apply_extras( $post_id, $article ) {
		// New tags and categories only for a user who may make terms (as WordPress's own screens); existing ones are assigned.
		$make_terms = current_user_can( 'manage_categories' );
		if ( isset( $article['tags'] ) && is_array( $article['tags'] ) ) {
			$names = array_slice( array_filter( array_map( 'sanitize_text_field', array_map( 'strval', $article['tags'] ) ) ), 0, 10 );
			if ( ! $make_terms ) {
				$names = array_filter(
					$names,
					static function ( $name ) {
						return (bool) term_exists( $name, 'post_tag' );
					}
				);
			}
			wp_set_post_terms( $post_id, array_values( $names ), 'post_tag', false );
		}
		if ( ! empty( $article['category'] ) && is_string( $article['category'] ) ) {
			$name = sanitize_text_field( $article['category'] );
			$term = term_exists( $name, 'category' );
			if ( ! $term && $make_terms ) {
				$term = wp_insert_term( $name, 'category' );
			}
			if ( $term && ! is_wp_error( $term ) && isset( $term['term_id'] ) ) {
				wp_set_post_categories( $post_id, array( (int) $term['term_id'] ), false );
			}
		}
		// The cover goes into the media library: only for a user who may upload.
		if ( ! empty( $article['cover_url'] ) && current_user_can( 'upload_files' ) ) {
			$alt   = isset( $article['cover_alt'] ) ? (string) $article['cover_alt'] : '';
			$title = isset( $article['title'] ) ? (string) $article['title'] : '';
			self::set_cover( $post_id, (string) $article['cover_url'], $alt, $title );
		}
		$seo = array();
		if ( isset( $article['seo_title'] ) && is_string( $article['seo_title'] ) && '' !== $article['seo_title'] ) {
			$seo['title'] = $article['seo_title'];
		}
		if ( isset( $article['seo_description'] ) && is_string( $article['seo_description'] ) && '' !== $article['seo_description'] ) {
			$seo['description'] = $article['seo_description'];
		}
		if ( isset( $article['focus_keyword'] ) && is_string( $article['focus_keyword'] ) && '' !== $article['focus_keyword'] ) {
			$seo['focus_keyword'] = $article['focus_keyword'];
		}
		if ( ! empty( $seo ) ) {
			Crush_Connector_SEO::write( $post_id, $seo );
		}
		// The name shown as the author when the WordPress user's own is a login (an empty one removes it), and the language.
		if ( array_key_exists( 'author_name', $article ) ) {
			$name = is_string( $article['author_name'] ) ? sanitize_text_field( $article['author_name'] ) : '';
			if ( '' === $name ) {
				delete_post_meta( $post_id, Crush_Connector_Article::AUTHOR_META );
			} else {
				update_post_meta( $post_id, Crush_Connector_Article::AUTHOR_META, $name );
			}
		}
		if ( isset( $article['language'] ) && is_string( $article['language'] ) && preg_match( '/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$/', $article['language'] ) ) {
			update_post_meta( $post_id, Crush_Connector_Article::LANGUAGE_META, $article['language'] );
		}
		// The FAQ as data (printed in the page head), never as a script in the content; a payload without it leaves it as it is.
		if ( array_key_exists( 'faq', $article ) ) {
			Crush_Connector_Faq::save( $post_id, $article['faq'] );
		}
	}

	/**
	 * Sets the featured image from Crush's storage, once per image (a retry
	 * reuses it, and so does a cover that is also a picture inside the article).
	 *
	 * @param int    $post_id The post.
	 * @param string $url     https address of the image.
	 * @param string $alt     Its alt text.
	 * @param string $title   The post title, for the media library.
	 */
	private static function set_cover( $post_id, $url, $alt, $title ) {
		$url = esc_url_raw( $url );
		if ( '' === $url || 0 !== strpos( $url, 'https://' ) || ! self::cover_source_allowed( $url ) ) {
			return;
		}
		$current = (int) get_post_thumbnail_id( $post_id );
		if ( $current && get_post_meta( $current, '_crush_source_url', true ) === $url ) {
			update_post_meta( $current, '_wp_attachment_image_alt', sanitize_text_field( $alt ) );
			return;
		}
		$attachment_id = self::picture_attachment( $url, $alt, $title, $post_id, '' );
		if ( $attachment_id ) {
			update_post_meta( $attachment_id, '_wp_attachment_image_alt', sanitize_text_field( $alt ) );
			set_post_thumbnail( $post_id, $attachment_id );
		}
	}

	/**
	 * The media library's copy of one picture of Crush's: the one made before
	 * (found by the address it came from, kept in its meta), else a fresh
	 * download. 0 when it cannot be had; the caller goes on without it.
	 *
	 * @param string $url     https address of the picture (already checked by the caller).
	 * @param string $alt     Its alt text.
	 * @param string $title   A title for the media library.
	 * @param int    $post_id The post it belongs to (0 while the post is being made).
	 * @param string $name    A file name without extension, or '' for the name it has on Crush's storage.
	 * @return int
	 */
	private static function picture_attachment( $url, $alt, $title, $post_id, $name ) {
		$found = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => array( 'inherit' ),
				'meta_key'       => '_crush_source_url', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one exact address, once per picture of an article.
				'meta_value'     => $url, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- one exact address, once per picture of an article.
				'posts_per_page' => 1,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			)
		);
		if ( ! empty( $found ) && wp_get_attachment_url( $found[0]->ID ) ) {
			return (int) $found[0]->ID;
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$tmp = self::download_picture( $url );
		if ( '' === $tmp ) {
			return 0;
		}
		$original  = sanitize_file_name( wp_basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) );
		$extension = strtolower( (string) pathinfo( $original, PATHINFO_EXTENSION ) );
		$named     = '' !== $name && '' !== $extension ? sanitize_file_name( $name . '.' . $extension ) : $original;
		$file      = array(
			'name'     => '' === $named ? 'cover.jpg' : $named,
			'tmp_name' => $tmp,
		);
		$attachment_id = media_handle_sideload( $file, $post_id, sanitize_text_field( $title ) );
		if ( is_wp_error( $attachment_id ) ) {
			wp_delete_file( $tmp );
			return 0;
		}
		update_post_meta( $attachment_id, '_wp_attachment_image_alt', sanitize_text_field( $alt ) );
		update_post_meta( $attachment_id, '_crush_source_url', $url );
		return (int) $attachment_id;
	}

	/**
	 * Downloads one picture into a temporary file: no local or private
	 * addresses (wp_safe_remote_get), no redirect (a redirect could lead to
	 * any host, so the host checked is the host read), an answer of 200 only,
	 * and at most MAX_PICTURE_BYTES, by the Content-Length header and by the
	 * bytes actually read (the transfer stops one byte past the cap). The
	 * media library then checks the file's type as it does for any upload.
	 *
	 * @param string $url https address of the picture (already checked by the caller).
	 * @return string The temporary file, or '' when the picture cannot be had.
	 */
	private static function download_picture( $url ) {
		$tmp = wp_tempnam( $url );
		if ( ! $tmp ) {
			return '';
		}
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 20,
				'redirection'         => 0,
				'stream'              => true,
				'filename'            => $tmp,
				'limit_response_size' => self::MAX_PICTURE_BYTES + 1,
			)
		);
		$length = is_wp_error( $response ) ? '' : wp_remote_retrieve_header( $response, 'content-length' );
		$length = is_array( $length ) ? max( array_map( 'intval', $length ) ) : (int) $length;
		clearstatcache( true, $tmp );
		$size = file_exists( $tmp ) ? (int) filesize( $tmp ) : 0;
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) || $length > self::MAX_PICTURE_BYTES || $size < 1 || $size > self::MAX_PICTURE_BYTES ) {
			wp_delete_file( $tmp );
			return '';
		}
		return $tmp;
	}

	/**
	 * An article's text with its pictures in this site's media library. Crush
	 * keeps the pictures of an article on its own storage; left there, they
	 * load from another site on every visit (and browsers that block trackers
	 * stop them, by that storage's name). Each one is copied once (a second
	 * article, a retry or an update reuses the copy) and the text points at
	 * the copy, with WordPress's own class on it, so WordPress adds the
	 * smaller sizes for phones. Only pictures on Crush's storage are copied;
	 * one that cannot be copied stays as it is, and the article is saved all
	 * the same. Before that, a picture from anywhere but Crush's storage or
	 * this site itself is dropped (drop_foreign_pictures), whoever saves.
	 *
	 * @param string $html    The text, already through wp_kses_post.
	 * @param int    $post_id The post (0 while it is being made).
	 * @param string $title   The article's title, for a picture with no alt text.
	 * @return string
	 */
	public static function localize_pictures( $html, $post_id, $title ) {
		$html = self::drop_foreign_pictures( $html );
		if ( false === stripos( $html, '<img' ) || ! class_exists( 'WP_HTML_Tag_Processor' ) || ! current_user_can( 'upload_files' ) ) {
			return $html;
		}
		$tags   = new WP_HTML_Tag_Processor( $html );
		$copies = array();
		while ( $tags->next_tag( 'img' ) ) {
			$src = trim( (string) $tags->get_attribute( 'src' ) );
			if ( '' === $src || ! self::on_crush_storage( $src ) ) {
				continue;
			}
			if ( ! array_key_exists( $src, $copies ) ) {
				if ( count( $copies ) >= self::MAX_PICTURES ) {
					continue;
				}
				$alt            = sanitize_text_field( (string) $tags->get_attribute( 'alt' ) );
				$copies[ $src ] = self::picture_attachment( $src, '' !== $alt ? $alt : $title, '' !== $alt ? $alt : $title, $post_id, sanitize_title( $alt ) );
			}
			$address = $copies[ $src ] ? wp_get_attachment_url( $copies[ $src ] ) : false;
			if ( ! $address ) {
				continue;
			}
			$tags->set_attribute( 'src', esc_url_raw( $address ) );
			// A list of sizes written for the old address would still load from Crush's storage.
			$tags->remove_attribute( 'srcset' );
			$tags->remove_attribute( 'sizes' );
			$tags->add_class( 'wp-image-' . (int) $copies[ $src ] );
		}
		return $tags->get_updated_html();
	}

	/**
	 * An article's text without any picture that would load from another
	 * site (Nov 12 2026 security review, P1-1): Crush sends pictures only
	 * from its own storage (copied here by localize_pictures) and this
	 * site's own photos, so a picture pointing anywhere else was not placed
	 * by Crush and would let that site see every reader. Each picture's
	 * address is read by WordPress's own tag processor; one not allowed
	 * (picture_allowed) is marked and then taken out whole, with the link
	 * around it when the link holds nothing else (a product card's photo
	 * link would stay as an empty <a>: critic 3, Nov 12 2026). Without the
	 * tag processor every picture goes, the same way.
	 *
	 * @param string $html The text, already through wp_kses_post (no raw > inside a tag).
	 * @return string
	 */
	public static function drop_foreign_pictures( $html ) {
		$html = (string) $html;
		if ( false === stripos( $html, '<img' ) ) {
			return $html;
		}
		if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			return (string) preg_replace( '/<img\b[^>]*>/i', '', (string) preg_replace( '/<a\b[^>]*>\s*(?:<img\b[^>]*>\s*)+<\/a>/i', '', $html ) );
		}
		$tags = new WP_HTML_Tag_Processor( $html );
		$drop = false;
		while ( $tags->next_tag( 'img' ) ) {
			$src    = $tags->get_attribute( 'src' );
			$srcset = $tags->get_attribute( 'srcset' );
			if ( ! is_string( $src ) || ! self::picture_allowed( $src ) ) {
				$tags->set_attribute( 'data-crush-drop', '1' );
				$drop = true;
				continue;
			}
			if ( is_string( $srcset ) && '' !== trim( $srcset ) ) {
				foreach ( explode( ',', $srcset ) as $candidate ) {
					$address = preg_split( '/\s+/', trim( $candidate ) );
					if ( '' !== trim( $candidate ) && ! self::picture_allowed( (string) $address[0] ) ) {
						$tags->remove_attribute( 'srcset' );
						$tags->remove_attribute( 'sizes' );
						break;
					}
				}
			}
		}
		$html = $tags->get_updated_html();
		if ( ! $drop ) {
			return $html;
		}
		$html = (string) preg_replace( '/<a\b[^>]*>\s*(?:<img\b[^>]*\sdata-crush-drop="1"[^>]*>\s*)+<\/a>/i', '', $html );
		return (string) preg_replace( '/<img\b[^>]*\sdata-crush-drop="1"[^>]*>/i', '', $html );
	}

	/**
	 * Whether a picture may load from an address: Crush's storage, a path on
	 * this site, or http(s) to this site's own host (its home, its WordPress
	 * address or its uploads, with or without www) with no user name or
	 * port, or Jetpack's image CDN (i0, i1 or i2.wp.com) serving a photo of
	 * this site's own host (its path starts with that host: critic 3, Nov 12
	 * 2026, every product photo of a Jetpack site was dropped). A site whose
	 * photos live on another CDN of its own adds that host with the
	 * crush_connector_picture_hosts filter.
	 *
	 * @param string $src A picture's address, as WordPress read it.
	 * @return bool
	 */
	private static function picture_allowed( $src ) {
		$src = trim( (string) $src );
		if ( '' === $src || preg_match( '/[\s\\\\]/', $src ) ) {
			return false;
		}
		if ( self::on_crush_storage( $src ) ) {
			return true;
		}
		if ( '/' === $src[0] ) {
			return ! isset( $src[1] ) || '/' !== $src[1];
		}
		$parts = wp_parse_url( $src );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['port'] ) ) {
			return false;
		}
		$scheme = isset( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) : '';
		if ( 'https' !== $scheme && 'http' !== $scheme ) {
			return false;
		}
		$host = strtolower( (string) $parts['host'] );
		$own  = self::own_picture_hosts();
		if ( in_array( $host, $own, true ) ) {
			return true;
		}
		$path = isset( $parts['path'] ) ? (string) $parts['path'] : '';
		return 1 === preg_match( '/^i[0-2]\.wp\.com$/', $host ) && 1 === preg_match( '#^/([a-z0-9.-]+)/#i', $path, $named ) && in_array( strtolower( $named[1] ), $own, true );
	}

	/**
	 * This site's own hosts for pictures: its home, its WordPress address and
	 * its uploads, each with and without www, and any the site adds.
	 *
	 * @return string[]
	 */
	private static function own_picture_hosts() {
		$urls = array( home_url() );
		if ( function_exists( 'site_url' ) ) {
			$urls[] = site_url();
		}
		if ( function_exists( 'wp_upload_dir' ) ) {
			$uploads = wp_upload_dir( null, false );
			$urls[]  = is_array( $uploads ) && isset( $uploads['baseurl'] ) ? (string) $uploads['baseurl'] : '';
		}
		$hosts = array();
		foreach ( $urls as $url ) {
			$host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
			if ( '' === $host ) {
				continue;
			}
			$bare    = preg_replace( '/^www\./', '', $host );
			$hosts[] = $bare;
			$hosts[] = 'www.' . $bare;
		}
		/**
		 * The hosts a picture inside a Crush article may load from, beside
		 * Crush's storage: this site's own by default. Add a CDN that serves
		 * this site's own photos here.
		 *
		 * @param string[] $hosts Lower-case host names.
		 */
		$hosts = apply_filters( 'crush_connector_picture_hosts', array_values( array_unique( $hosts ) ) );
		return array_map( 'strtolower', array_filter( (array) $hosts, 'is_string' ) );
	}

	/**
	 * Whether an address is on Crush's picture storage: https, then exactly
	 * PICTURE_HOST, then a path. Matched as written, so a sibling bucket, a
	 * longer host that starts with the same name, a user name or a port
	 * before the path, http, or the host in capitals are all refused.
	 *
	 * @param string $url An address.
	 * @return bool
	 */
	private static function on_crush_storage( $url ) {
		$url = (string) $url;
		if ( 0 !== strpos( $url, 'https://' . self::PICTURE_HOST . '/' ) ) {
			return false;
		}
		$parts = wp_parse_url( $url );
		return is_array( $parts ) && isset( $parts['host'] ) && self::PICTURE_HOST === $parts['host'] && ! isset( $parts['user'] ) && ! isset( $parts['pass'] ) && ! isset( $parts['port'] );
	}

	/**
	 * Where a cover may come from: Crush's picture storage (on_crush_storage),
	 * or this site itself (a shop's product photo Crush chose as the cover).
	 * Anything else is never downloaded.
	 *
	 * @param string $url An https address.
	 * @return bool
	 */
	private static function cover_source_allowed( $url ) {
		if ( self::on_crush_storage( $url ) ) {
			return true;
		}
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$bare = static function ( $name ) {
			return preg_replace( '/^www\./', '', $name );
		};
		$own  = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		return '' !== $host && '' !== $own && $bare( $host ) === $bare( $own );
	}

	/**
	 * Reads or writes an image's alt text.
	 *
	 * @param string $kind    media.alt.read or media.alt.write.
	 * @param array  $payload Id and alt.
	 * @return array|WP_Error
	 */
	private static function media_alt( $kind, $payload ) {
		$id   = isset( $payload['id'] ) ? absint( $payload['id'] ) : 0;
		$item = $id ? get_post( $id ) : null;
		if ( ! $item || 'attachment' !== $item->post_type ) {
			return new WP_Error( 'not_found', __( 'That image is not on the site any more.', 'trycrush-content-connector' ), array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return self::forbidden();
		}
		if ( 'media.alt.write' === $kind ) {
			update_post_meta( $id, '_wp_attachment_image_alt', sanitize_text_field( isset( $payload['alt'] ) ? (string) $payload['alt'] : '' ) );
		}
		return array(
			'id'  => $id,
			'alt' => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
		);
	}
}
