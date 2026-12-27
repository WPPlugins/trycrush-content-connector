<?php
/**
 * Plugin Name:       TryCrush Content Connector
 * Description:       Connects this site to Crush (trycrush.ai): articles you approve arrive as drafts and go live on their day, and SEO fixes (titles, descriptions, image alt text) are written for you, each one undoable. Redirects and llms.txt wait for you to apply them.
 * Version:           1.3.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Crush
 * Author URI:        https://trycrush.ai
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       trycrush-content-connector
 *
 * @package CrushConnector
 */

defined( 'ABSPATH' ) || exit;

// Another copy is active already (the trycrush.ai download beside the WordPress.org one): this copy stays off and says so.
if ( defined( 'CRUSH_CONNECTOR_VERSION' ) ) {
	add_action(
		'admin_notices',
		static function () {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Two copies of TryCrush Content Connector are active. Deactivate and delete one of them in Plugins: the other keeps the connection and its settings.', 'trycrush-content-connector' ) . '</p></div>';
		}
	);
	return;
}

define( 'CRUSH_CONNECTOR_VERSION', '1.3.0' );
define( 'CRUSH_CONNECTOR_FILE', __FILE__ );
define( 'CRUSH_CONNECTOR_DIR', plugin_dir_path( __FILE__ ) );

// Crush's API. A staging install can point elsewhere from wp-config.php.
if ( ! defined( 'CRUSH_CONNECTOR_API_BASE' ) ) {
	define( 'CRUSH_CONNECTOR_API_BASE', 'https://trycrush.ai/api/core/api' );
}

require_once CRUSH_CONNECTOR_DIR . 'includes/class-crush-connector-signature.php';
require_once CRUSH_CONNECTOR_DIR . 'includes/class-crush-connector-settings.php';
require_once CRUSH_CONNECTOR_DIR . 'includes/class-crush-connector-seo.php';
require_once CRUSH_CONNECTOR_DIR . 'includes/class-crush-connector-article.php';
require_once CRUSH_CONNECTOR_DIR . 'includes/class-crush-connector-head.php';
require_once CRUSH_CONNECTOR_DIR . 'includes/class-crush-connector-faq.php';
require_once CRUSH_CONNECTOR_DIR . 'includes/class-crush-connector-redirects.php';
require_once CRUSH_CONNECTOR_DIR . 'includes/class-crush-connector-jobs.php';
require_once CRUSH_CONNECTOR_DIR . 'includes/class-crush-connector-rest.php';
require_once CRUSH_CONNECTOR_DIR . 'includes/class-crush-connector-pull.php';
require_once CRUSH_CONNECTOR_DIR . 'includes/class-crush-connector-public.php';
require_once CRUSH_CONNECTOR_DIR . 'includes/class-crush-connector-admin.php';
require_once CRUSH_CONNECTOR_DIR . 'includes/class-crush-connector.php';

register_activation_hook( __FILE__, array( 'Crush_Connector', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Crush_Connector', 'deactivate' ) );

Crush_Connector::init();
