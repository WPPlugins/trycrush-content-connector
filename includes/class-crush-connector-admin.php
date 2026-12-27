<?php
/**
 * Settings > TryCrush Content Connector: the connection status, Connect with the code from
 * Crush, Check connection, Disconnect, and the llms.txt switch. Administrators
 * only; no notices anywhere else in the dashboard. Once Crush lets the site go
 * (the owner disconnected it in Crush), the page says so above the code field.
 *
 * @package CrushConnector
 */

defined( 'ABSPATH' ) || exit;

/**
 * The settings page.
 */
class Crush_Connector_Admin {

	const PAGE = 'crush-connector';

	/**
	 * Hooks the page and its form handlers.
	 */
	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_crush_connector_connect', array( __CLASS__, 'handle_connect' ) );
		add_action( 'admin_post_crush_connector_check', array( __CLASS__, 'handle_check' ) );
		add_action( 'admin_post_crush_connector_disconnect', array( __CLASS__, 'handle_disconnect' ) );
		add_action( 'admin_post_crush_connector_llms', array( __CLASS__, 'handle_llms' ) );
		add_action( 'admin_post_crush_connector_suggestion', array( __CLASS__, 'handle_suggestion' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( CRUSH_CONNECTOR_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Adds the page under Settings.
	 */
	public static function menu() {
		add_options_page(
			__( 'TryCrush Content Connector', 'trycrush-content-connector' ),
			__( 'TryCrush Content Connector', 'trycrush-content-connector' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * A Settings link on the Plugins screen.
	 *
	 * @param string[] $links Existing links.
	 * @return string[]
	 */
	public static function action_links( $links ) {
		$url = admin_url( 'options-general.php?page=' . self::PAGE );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'trycrush-content-connector' ) . '</a>' );
		return $links;
	}

	/**
	 * Only administrators. Each form handler then checks its own nonce
	 * (check_admin_referer), before it reads anything the form sent.
	 */
	private static function require_admin() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to change this.', 'trycrush-content-connector' ), 403 );
		}
	}

	/**
	 * Back to the page with a notice (and a message for this user, when there is one).
	 *
	 * @param string $notice  Notice key.
	 * @param string $message Plain words to show.
	 */
	private static function back( $notice, $message = '' ) {
		if ( '' !== $message ) {
			set_transient( 'crush_connector_notice_' . get_current_user_id(), sanitize_text_field( $message ), 5 * MINUTE_IN_SECONDS );
		}
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'         => self::PAGE,
					'crush-notice' => $notice,
				),
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}

	/**
	 * Connect with the code copied from Crush.
	 */
	public static function handle_connect() {
		self::require_admin();
		check_admin_referer( 'crush_connector_connect' );
		$code = isset( $_POST['crush_code'] ) ? sanitize_text_field( wp_unslash( $_POST['crush_code'] ) ) : '';
		if ( '' === $code ) {
			self::back( 'code-missing' );
		}
		$result = Crush_Connector_Pull::pair( $code );
		if ( is_wp_error( $result ) ) {
			self::back( 'connect-failed', $result->get_error_message() );
		}
		self::back( 'connected' );
	}

	/**
	 * Check connection: a fresh hello.
	 */
	public static function handle_check() {
		self::require_admin();
		check_admin_referer( 'crush_connector_check' );
		$result = Crush_Connector_Pull::hello();
		if ( ! Crush_Connector_Settings::is_connected() ) {
			// Crush let this site go: the page says so above the code field.
			self::back( '' );
		}
		if ( is_wp_error( $result ) ) {
			self::back( 'check-failed', $result->get_error_message() );
		}
		self::back( 'checked' );
	}

	/**
	 * Disconnect from Crush.
	 */
	public static function handle_disconnect() {
		self::require_admin();
		check_admin_referer( 'crush_connector_disconnect' );
		Crush_Connector_Pull::disconnect();
		self::back( 'disconnected' );
	}

	/**
	 * The llms.txt switch.
	 */
	public static function handle_llms() {
		self::require_admin();
		check_admin_referer( 'crush_connector_llms' );
		update_option( Crush_Connector_Settings::LLMS_ENABLED, ! empty( $_POST['crush_llms_enabled'] ), false );
		if ( Crush_Connector_Settings::is_connected() ) {
			// Crush learns the switch with the next hello.
			Crush_Connector_Pull::hello();
		}
		self::back( 'saved' );
	}

	/**
	 * Applies or dismisses one of Crush's suggestions (a redirect, the llms.txt): an administrator's own click.
	 */
	public static function handle_suggestion() {
		self::require_admin();
		check_admin_referer( 'crush_connector_suggestion' );
		$kind      = isset( $_POST['crush_kind'] ) ? sanitize_key( wp_unslash( $_POST['crush_kind'] ) ) : '';
		$apply     = isset( $_POST['crush_apply'] );
		$suggested = Crush_Connector_Settings::suggested();
		if ( 'redirect' === $kind ) {
			// clean_source checks the path itself and keeps a non-Latin address's %xx, as the suggestion was stored.
			$source = isset( $_POST['crush_source'] ) ? Crush_Connector_Redirects::clean_source( wp_unslash( $_POST['crush_source'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- clean_source validates and normalizes the path.
			$item   = isset( $suggested['redirects'][ $source ] ) ? $suggested['redirects'][ $source ] : null;
			if ( $item && $apply ) {
				$saved = Crush_Connector_Redirects::save( $item['source'], $item['target'], (int) $item['status'] );
				if ( is_wp_error( $saved ) ) {
					self::back( 'apply-failed', $saved->get_error_message() );
				}
			}
			unset( $suggested['redirects'][ $source ] );
		} elseif ( 'llms' === $kind ) {
			if ( $suggested['llms'] && $apply ) {
				update_option( Crush_Connector_Settings::LLMS_CONTENT, (string) $suggested['llms']['content'], false );
				update_option( Crush_Connector_Settings::LLMS_ENABLED, true, false );
			}
			$suggested['llms'] = null;
		}
		Crush_Connector_Settings::save_suggested( $suggested );
		if ( Crush_Connector_Settings::is_connected() ) {
			// Crush learns what is live with the next hello.
			Crush_Connector_Pull::hello();
		}
		self::back( 'saved' );
	}

	/**
	 * The page.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks which notice to show.
		$notice  = isset( $_GET['crush-notice'] ) ? sanitize_key( wp_unslash( $_GET['crush-notice'] ) ) : '';
		$message = (string) get_transient( 'crush_connector_notice_' . get_current_user_id() );
		delete_transient( 'crush_connector_notice_' . get_current_user_id() );
		$notices = array(
			'connected'      => array( 'success', __( 'Connected to Crush.', 'trycrush-content-connector' ) ),
			'checked'        => array( 'success', __( 'The connection works.', 'trycrush-content-connector' ) ),
			'disconnected'   => array( 'success', __( 'Disconnected from Crush.', 'trycrush-content-connector' ) ),
			'saved'          => array( 'success', __( 'Saved.', 'trycrush-content-connector' ) ),
			'apply-failed'   => array( 'error', __( 'Could not apply it.', 'trycrush-content-connector' ) ),
			'code-missing'   => array( 'error', __( 'Paste the connection code from Crush first.', 'trycrush-content-connector' ) ),
			'connect-failed' => array( 'error', __( 'Could not connect.', 'trycrush-content-connector' ) ),
			'check-failed'   => array( 'error', __( 'The check did not go through.', 'trycrush-content-connector' ) ),
		);
		$connected = Crush_Connector_Settings::is_connected();
		$status    = Crush_Connector_Settings::status();
		$modes     = array(
			'rest' => __( 'Directly, through WordPress', 'trycrush-content-connector' ),
			'push' => __( 'Directly, through this plugin', 'trycrush-content-connector' ),
			'pull' => __( 'This plugin collects the work every few minutes (your site blocks incoming requests)', 'trycrush-content-connector' ),
		);
		$mode      = Crush_Connector_Settings::mode();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'TryCrush Content Connector', 'trycrush-content-connector' ); ?></h1>
			<?php if ( isset( $notices[ $notice ] ) ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notices[ $notice ][0] ); ?> is-dismissible">
					<p>
						<?php echo esc_html( $notices[ $notice ][1] ); ?>
						<?php if ( '' !== $message ) : ?>
							<?php echo esc_html( $message ); ?>
						<?php endif; ?>
					</p>
				</div>
			<?php endif; ?>
			<?php if ( ! $connected && Crush_Connector_Settings::revoked_at() ) : ?>
				<div class="notice notice-warning">
					<p><?php esc_html_e( 'Crush disconnected this site. To connect it again, open SEO/GEO in Crush, choose Connect WordPress and paste the new code below.', 'trycrush-content-connector' ); ?></p>
				</div>
			<?php endif; ?>

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Connection', 'trycrush-content-connector' ); ?></th>
					<td>
						<strong><?php echo $connected ? esc_html__( 'Connected to Crush', 'trycrush-content-connector' ) : esc_html__( 'Not connected', 'trycrush-content-connector' ); ?></strong>
						<?php if ( $connected && '' !== $mode ) : ?>
							<p class="description"><?php echo esc_html( $modes[ $mode ] ); ?></p>
						<?php endif; ?>
						<?php if ( ! empty( $status['time'] ) ) : ?>
							<p class="description">
								<?php
								/* translators: %s: how long ago, such as "5 minutes". */
								echo esc_html( sprintf( __( 'Last check in: %s ago', 'trycrush-content-connector' ), human_time_diff( (int) $status['time'] ) ) );
								?>
								<?php if ( empty( $status['ok'] ) && ! empty( $status['message'] ) ) : ?>
									<br /><?php echo esc_html( $status['message'] ); ?>
								<?php endif; ?>
							</p>
						<?php endif; ?>
					</td>
				</tr>
			</table>

			<?php if ( ! $connected ) : ?>
				<h2><?php esc_html_e( 'Connect', 'trycrush-content-connector' ); ?></h2>
				<p><?php esc_html_e( 'In Crush, open SEO/GEO and choose Connect WordPress. Copy the connection code and paste it here. The code works for 15 minutes.', 'trycrush-content-connector' ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="crush_connector_connect" />
					<?php wp_nonce_field( 'crush_connector_connect' ); ?>
					<label class="screen-reader-text" for="crush_code"><?php esc_html_e( 'Connection code', 'trycrush-content-connector' ); ?></label>
					<input type="text" class="large-text code" id="crush_code" name="crush_code" autocomplete="off" placeholder="crushwp1..." />
					<?php submit_button( __( 'Connect', 'trycrush-content-connector' ) ); ?>
				</form>
			<?php else : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:8px;">
					<input type="hidden" name="action" value="crush_connector_check" />
					<?php wp_nonce_field( 'crush_connector_check' ); ?>
					<?php submit_button( __( 'Check connection', 'trycrush-content-connector' ), 'secondary', 'submit', false ); ?>
				</form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;" onsubmit="return window.confirm('<?php echo esc_js( __( 'Disconnect this site from Crush? Articles already on your site stay.', 'trycrush-content-connector' ) ); ?>');">
					<input type="hidden" name="action" value="crush_connector_disconnect" />
					<?php wp_nonce_field( 'crush_connector_disconnect' ); ?>
					<?php submit_button( __( 'Disconnect', 'trycrush-content-connector' ), 'delete', 'submit', false ); ?>
				</form>
			<?php endif; ?>

			<h2><?php esc_html_e( 'llms.txt', 'trycrush-content-connector' ); ?></h2>
			<p><?php esc_html_e( 'A short plain-text summary of your business at /llms.txt that some AI tools read. Crush writes it; it shows only while this is on.', 'trycrush-content-connector' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="crush_connector_llms" />
				<?php wp_nonce_field( 'crush_connector_llms' ); ?>
				<label>
					<input type="checkbox" name="crush_llms_enabled" value="1" <?php checked( (bool) get_option( Crush_Connector_Settings::LLMS_ENABLED, false ) ); ?> />
					<?php esc_html_e( 'Serve /llms.txt', 'trycrush-content-connector' ); ?>
				</label>
				<?php $llms = (string) get_option( Crush_Connector_Settings::LLMS_CONTENT, '' ); ?>
				<?php if ( '' !== $llms ) : ?>
					<p><textarea class="large-text code" rows="8" readonly="readonly"><?php echo esc_textarea( $llms ); ?></textarea></p>
				<?php endif; ?>
				<?php submit_button( __( 'Save', 'trycrush-content-connector' ), 'secondary' ); ?>
			</form>

			<?php $suggested = Crush_Connector_Settings::suggested(); ?>
			<?php if ( $suggested['redirects'] || $suggested['llms'] ) : ?>
				<h2><?php esc_html_e( 'Suggested by Crush, waiting for you', 'trycrush-content-connector' ); ?></h2>
				<p><?php esc_html_e( 'Crush never changes how your site answers by itself: a redirect or an llms.txt goes live only when you apply it here.', 'trycrush-content-connector' ); ?></p>
				<?php foreach ( $suggested['redirects'] as $item ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="crush_connector_suggestion" />
						<input type="hidden" name="crush_kind" value="redirect" />
						<input type="hidden" name="crush_source" value="<?php echo esc_attr( $item['source'] ); ?>" />
						<?php wp_nonce_field( 'crush_connector_suggestion' ); ?>
						<p>
							<code><?php echo esc_html( $item['source'] ); ?></code> &rarr; <code><?php echo esc_html( $item['target'] ); ?></code> (<?php echo esc_html( (string) $item['status'] ); ?>)
							<?php submit_button( __( 'Apply', 'trycrush-content-connector' ), 'primary small', 'crush_apply', false ); ?>
							<?php submit_button( __( 'Dismiss', 'trycrush-content-connector' ), 'secondary small', 'crush_dismiss', false ); ?>
						</p>
					</form>
				<?php endforeach; ?>
				<?php if ( $suggested['llms'] ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="crush_connector_suggestion" />
						<input type="hidden" name="crush_kind" value="llms" />
						<?php wp_nonce_field( 'crush_connector_suggestion' ); ?>
						<p><?php esc_html_e( 'A new llms.txt:', 'trycrush-content-connector' ); ?></p>
						<p><textarea class="large-text code" rows="8" readonly="readonly"><?php echo esc_textarea( (string) $suggested['llms']['content'] ); ?></textarea></p>
						<p>
							<?php submit_button( __( 'Apply and serve it', 'trycrush-content-connector' ), 'primary', 'crush_apply', false ); ?>
							<?php submit_button( __( 'Dismiss', 'trycrush-content-connector' ), 'secondary', 'crush_dismiss', false ); ?>
						</p>
					</form>
				<?php endif; ?>
			<?php endif; ?>

			<h2><?php esc_html_e( 'What Crush does here', 'trycrush-content-connector' ); ?></h2>
			<ul class="ul-disc">
				<li><?php esc_html_e( 'Saves the articles approved in Crush as drafts, then publishes them on their day.', 'trycrush-content-connector' ); ?></li>
				<li><?php esc_html_e( 'Writes the SEO fixes approved in Crush: Google titles and descriptions (in Yoast SEO, Rank Math, All in One SEO or SEOPress) and image alt text. Redirects (when you use no redirect plugin) and llms.txt wait above for you to apply.', 'trycrush-content-connector' ); ?></li>
				<li><?php esc_html_e( 'Acts as the user who connected it, with content permissions only: posts, pages, products, media and categories. Never your settings, users, plugins or themes, even when that user is an administrator.', 'trycrush-content-connector' ); ?></li>
				<li><?php esc_html_e( 'Articles go out with the links they had when approved. Some link to another business in your language through Crush\'s link sharing, on by default, which turns off in Crush\'s Settings.', 'trycrush-content-connector' ); ?></li>
				<li><?php esc_html_e( 'Never edits your theme and never deletes your posts. Adds nothing to your pages except FAQ data in the head of articles Crush wrote. Every change shows in Crush and can be undone.', 'trycrush-content-connector' ); ?></li>
			</ul>
			<p>
				<a href="https://trycrush.ai/privacy" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Privacy policy', 'trycrush-content-connector' ); ?></a>
				&middot;
				<a href="https://trycrush.ai/terms" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Terms', 'trycrush-content-connector' ); ?></a>
			</p>
		</div>
		<?php
	}
}
