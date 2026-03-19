<?php
/**
 * Plugin Name:       CF Easy Purge
 * Plugin URI:
 * Description:       Adds purge shortcuts to the admin toolbar for the Cloudflare plugin.
 * Version:           20260319
 * Author:            Simon Dickson
 * Author URI:        https://simondickson.co.uk
 * Text Domain:
 * Requires Plugins:  cloudflare
 * License:           GPL v2 or later
 * License URI:       http://www.gnu.org/licenses/gpl-2.0.txt
 *
 * @package CFEasyPurge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

add_action( 'admin_bar_menu', 'cf_easy_purge_add_admin_bar_menu', 100 );
add_action( 'admin_post_cf_easy_purge_everything', 'cf_easy_purge_handle_purge_everything' );
add_action( 'admin_post_cf_easy_purge_stylesheet', 'cf_easy_purge_handle_purge_stylesheet' );
add_action( 'admin_notices', 'cf_easy_purge_admin_notice' );

/**
 * Add a Cloudflare purge dropdown to the wp-admin toolbar.
 *
 * @param WP_Admin_Bar $wp_admin_bar Admin bar object.
 */
function cf_easy_purge_add_admin_bar_menu( $wp_admin_bar ) {
	if ( ! is_admin_bar_showing() || ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$wp_admin_bar->add_node(
		array(
			'id'    => 'cf-easy-purge',
			'title' => 'Cloudflare Purge',
			'href'  => false,
		)
	);

	$wp_admin_bar->add_node(
		array(
			'id'     => 'cf-easy-purge-everything',
			'parent' => 'cf-easy-purge',
			'title'  => 'Purge everything',
			'href'   => wp_nonce_url(
				admin_url( 'admin-post.php?action=cf_easy_purge_everything' ),
				'cf_easy_purge_everything'
			),
		)
	);

	$wp_admin_bar->add_node(
		array(
			'id'     => 'cf-easy-purge-stylesheet',
			'parent' => 'cf-easy-purge',
			'title'  => 'Purge stylesheet',
			'href'   => wp_nonce_url(
				admin_url( 'admin-post.php?action=cf_easy_purge_stylesheet' ),
				'cf_easy_purge_stylesheet'
			),
		)
	);
}

/**
 * Handle "Purge everything" toolbar action.
 */
function cf_easy_purge_handle_purge_everything() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You are not allowed to do this.', 'cf-easy-purge' ) );
	}

	check_admin_referer( 'cf_easy_purge_everything' );

	$purge_result = cf_easy_purge_cloudflare_action( 'everything' );
	$ok           = ! is_wp_error( $purge_result ) && true === $purge_result;

	cf_easy_purge_redirect_with_notice( 'everything', $ok );
}

/**
 * Handle "Purge stylesheet" toolbar action.
 */
function cf_easy_purge_handle_purge_stylesheet() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You are not allowed to do this.', 'cf-easy-purge' ) );
	}

	check_admin_referer( 'cf_easy_purge_stylesheet' );

	$purge_result = cf_easy_purge_cloudflare_action( 'stylesheet' );
	$ok           = ! is_wp_error( $purge_result ) && true === $purge_result;

	cf_easy_purge_redirect_with_notice( 'stylesheet', $ok );
}

/**
 * Build and execute Cloudflare purge actions using Cloudflare plugin classes.
 *
 * @param string $action Purge action key.
 * @return bool|WP_Error
 */
function cf_easy_purge_cloudflare_action( $action ) {
	if ( ! class_exists( '\\Cloudflare\\APO\\WordPress\\WordPressClientAPI' ) ) {
		return new WP_Error( 'cloudflare_not_loaded', 'Cloudflare plugin classes are not available.' );
	}

	if ( ! defined( 'CLOUDFLARE_PLUGIN_DIR' ) ) {
		return new WP_Error( 'cloudflare_not_configured', 'Cloudflare plugin is not configured.' );
	}

	$config_file = trailingslashit( CLOUDFLARE_PLUGIN_DIR ) . 'config.json';
	if ( ! file_exists( $config_file ) ) {
		return new WP_Error( 'cloudflare_config_missing', 'Cloudflare config file was not found.' );
	}

	$config_data = wp_json_file_decode( $config_file, array( 'associative' => true ) );
	if ( ! is_array( $config_data ) ) {
		return new WP_Error( 'cloudflare_config_invalid', 'Cloudflare config file is invalid.' );
	}

	$config_content = wp_json_encode( $config_data );
	$config         = new \Cloudflare\APO\Integration\DefaultConfig( $config_content );
	$logger         = new \Cloudflare\APO\Integration\DefaultLogger( $config->getValue( 'debug' ) );
	$data_store     = new \Cloudflare\APO\WordPress\DataStore( $logger );
	$integration    = new \Cloudflare\APO\WordPress\WordPressAPI( $data_store );
	$context        = new \Cloudflare\APO\Integration\DefaultIntegration( $config, $integration, $data_store, $logger );
	$client_api     = new \Cloudflare\APO\WordPress\WordPressClientAPI( $context );

	$domain_list = $integration->getDomainList();
	if ( empty( $domain_list ) ) {
		return new WP_Error( 'cloudflare_domain_missing', 'Cloudflare domain cache is empty.' );
	}

	$zone_tag = $client_api->getZoneTag( $domain_list[0] );
	if ( empty( $zone_tag ) ) {
		return new WP_Error( 'cloudflare_zone_missing', 'Cloudflare zone tag could not be resolved.' );
	}

	if ( 'everything' === $action ) {
		return $client_api->zonePurgeCache( $zone_tag );
	}

	if ( 'stylesheet' === $action ) {
		$stylesheet_url = get_stylesheet_uri();
		if ( empty( $stylesheet_url ) ) {
			return new WP_Error( 'stylesheet_missing', 'Stylesheet URL could not be determined.' );
		}

		return $client_api->zonePurgeFiles( $zone_tag, array( $stylesheet_url ) );
	}

	return new WP_Error( 'invalid_action', 'Unknown purge action.' );
}

/**
 * Redirect back and add a status notice flag.
 *
 * @param string $action Purge action key.
 * @param bool   $ok     Whether action succeeded.
 */
function cf_easy_purge_redirect_with_notice( $action, $ok ) {
	$redirect_url = wp_get_referer();
	if ( ! $redirect_url ) {
		$redirect_url = admin_url();
	}

	$redirect_url = add_query_arg(
		array(
			'cf_easy_purge_action'       => $action,
			'cf_easy_purge_status'       => $ok ? 'success' : 'error',
			'cf_easy_purge_notice_nonce' => wp_create_nonce( 'cf_easy_purge_notice' ),
		),
		$redirect_url
	);

	wp_safe_redirect( $redirect_url );
	exit;
}

/**
 * Show success/error notice after purge actions.
 */
function cf_easy_purge_admin_notice() {
	if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$notice_nonce = isset( $_GET['cf_easy_purge_notice_nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['cf_easy_purge_notice_nonce'] ) ) : '';
	if ( ! $notice_nonce || ! wp_verify_nonce( $notice_nonce, 'cf_easy_purge_notice' ) ) {
		return;
	}

	$action = isset( $_GET['cf_easy_purge_action'] ) ? sanitize_key( wp_unslash( $_GET['cf_easy_purge_action'] ) ) : '';
	$status = isset( $_GET['cf_easy_purge_status'] ) ? sanitize_key( wp_unslash( $_GET['cf_easy_purge_status'] ) ) : '';

	if ( ! in_array( $action, array( 'everything', 'stylesheet' ), true ) || ! in_array( $status, array( 'success', 'error' ), true ) ) {
		return;
	}

	$messages = array(
		'everything' => array(
			'success' => 'Cloudflare cache purged: everything.',
			'error'   => 'Cloudflare cache purge failed: everything.',
		),
		'stylesheet' => array(
			'success' => 'Cloudflare cache purged: stylesheet.',
			'error'   => 'Cloudflare cache purge failed: stylesheet.',
		),
	);

	$notice_class = ( 'success' === $status ) ? 'notice notice-success is-dismissible' : 'notice notice-error is-dismissible';

	echo '<div class="' . esc_attr( $notice_class ) . '"><p>' . esc_html( $messages[ $action ][ $status ] ) . '</p></div>';
}
