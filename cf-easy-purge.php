<?php
/**
 * Plugin Name:       CF Easy Purge
 * Plugin URI:
 * Description:       Adds purge shortcuts to the admin toolbar for the Cloudflare plugin.
 * Version:           20260319
 * Author:            Simon Dickson
 * Author URI:        https://simondickson.co.uk
 * Text Domain:       cf-easy-purge
 * Requires Plugins:  cloudflare
 * License:           MIT
 * License URI:       https://opensource.org/licenses/MIT
 *
 * @package CFEasyPurge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

add_action( 'admin_bar_menu', 'cf_easy_purge_add_admin_bar_menu', 100 );
add_action( 'admin_post_cf_easy_purge_everything', 'cf_easy_purge_handle_purge_everything' );
add_action( 'admin_post_cf_easy_purge_stylesheet', 'cf_easy_purge_handle_purge_stylesheet' );
add_action( 'admin_post_cf_easy_purge_post', 'cf_easy_purge_handle_purge_post' );
add_action( 'admin_notices', 'cf_easy_purge_admin_notice' );

/**
 * Load plugin textdomain for translations.
 */
function cf_easy_purge_load_textdomain() {
	load_plugin_textdomain( 'cf-easy-purge', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
}
add_action( 'init', 'cf_easy_purge_load_textdomain' );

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
			'title' => esc_html__( 'Cloudflare Purge', 'cf-easy-purge' ),
			'href'  => false,
		)
	);

	$wp_admin_bar->add_node(
		array(
			'id'     => 'cf-easy-purge-everything',
			'parent' => 'cf-easy-purge',
			'title'  => esc_html__( 'Purge everything', 'cf-easy-purge' ),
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
			'title'  => esc_html__( 'Purge stylesheet', 'cf-easy-purge' ),
			'href'   => wp_nonce_url(
				admin_url( 'admin-post.php?action=cf_easy_purge_stylesheet' ),
				'cf_easy_purge_stylesheet'
			),
		)
	);

	if ( is_singular() ) {
		$post_id = get_queried_object_id();

		$wp_admin_bar->add_node(
			array(
				'id'     => 'cf-easy-purge-post',
				'parent' => 'cf-easy-purge',
				'title'  => esc_html__( 'Purge this post', 'cf-easy-purge' ),
				'href'   => wp_nonce_url(
					add_query_arg(
						array(
							'action'  => 'cf_easy_purge_post',
							'post_id' => $post_id,
						),
						admin_url( 'admin-post.php' )
					),
					'cf_easy_purge_post_' . $post_id
				),
			)
		);
	}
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
 * Handle "Purge this post" toolbar action.
 */
function cf_easy_purge_handle_purge_post() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You are not allowed to do this.', 'cf-easy-purge' ) );
	}

	$post_id = isset( $_GET['post_id'] ) ? absint( $_GET['post_id'] ) : 0;
	check_admin_referer( 'cf_easy_purge_post_' . $post_id );

	$purge_result = cf_easy_purge_cloudflare_action( 'post', $post_id );
	$ok           = ! is_wp_error( $purge_result ) && true === $purge_result;

	cf_easy_purge_redirect_with_notice( 'post', $ok );
}

/**
 * Build and execute Cloudflare purge actions using Cloudflare plugin classes.
 *
 * @param string $action  Purge action key.
 * @param int    $post_id Post ID for the post action.
 * @return bool|WP_Error
 */
function cf_easy_purge_cloudflare_action( $action, $post_id = 0 ) {
	if ( ! class_exists( '\\Cloudflare\\APO\\WordPress\\WordPressClientAPI' ) ) {
		return new WP_Error( 'cloudflare_not_loaded', __( 'Cloudflare plugin classes are not available.', 'cf-easy-purge' ) );
	}

	if ( ! defined( 'CLOUDFLARE_PLUGIN_DIR' ) ) {
		return new WP_Error( 'cloudflare_not_configured', __( 'Cloudflare plugin is not configured.', 'cf-easy-purge' ) );
	}

	$config_file = trailingslashit( CLOUDFLARE_PLUGIN_DIR ) . 'config.json';
	if ( ! file_exists( $config_file ) ) {
		return new WP_Error( 'cloudflare_config_missing', __( 'Cloudflare config file was not found.', 'cf-easy-purge' ) );
	}

	$config_data = wp_json_file_decode( $config_file, array( 'associative' => true ) );
	if ( ! is_array( $config_data ) ) {
		return new WP_Error( 'cloudflare_config_invalid', __( 'Cloudflare config file is invalid.', 'cf-easy-purge' ) );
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
		return new WP_Error( 'cloudflare_domain_missing', __( 'Cloudflare domain cache is empty.', 'cf-easy-purge' ) );
	}

	$zone_tag = $client_api->getZoneTag( $domain_list[0] );
	if ( empty( $zone_tag ) ) {
		return new WP_Error( 'cloudflare_zone_missing', __( 'Cloudflare zone tag could not be resolved.', 'cf-easy-purge' ) );
	}

	if ( 'everything' === $action ) {
		return $client_api->zonePurgeCache( $zone_tag );
	}

	if ( 'stylesheet' === $action ) {
		$stylesheet_url = get_stylesheet_uri();
		if ( empty( $stylesheet_url ) ) {
			return new WP_Error( 'stylesheet_missing', __( 'Stylesheet URL could not be determined.', 'cf-easy-purge' ) );
		}

		return $client_api->zonePurgeFiles( $zone_tag, array( $stylesheet_url ) );
	}

	if ( 'post' === $action ) {
		$post_url = get_permalink( $post_id );
		if ( empty( $post_url ) ) {
			return new WP_Error( 'post_url_missing', __( 'Post URL could not be determined.', 'cf-easy-purge' ) );
		}

		return $client_api->zonePurgeFiles( $zone_tag, array( $post_url ) );
	}

	return new WP_Error( 'invalid_action', __( 'Unknown purge action.', 'cf-easy-purge' ) );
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

	if ( ! in_array( $action, array( 'everything', 'stylesheet', 'post' ), true ) || ! in_array( $status, array( 'success', 'error' ), true ) ) {
		return;
	}

	$messages = array(
		'everything' => array(
			'success' => __( 'Cloudflare cache purged: everything.', 'cf-easy-purge' ),
			'error'   => __( 'Cloudflare cache purge failed: everything.', 'cf-easy-purge' ),
		),
		'stylesheet' => array(
			'success' => __( 'Cloudflare cache purged: stylesheet.', 'cf-easy-purge' ),
			'error'   => __( 'Cloudflare cache purge failed: stylesheet.', 'cf-easy-purge' ),
		),
		'post'       => array(
			'success' => __( 'Cloudflare cache purged: this post.', 'cf-easy-purge' ),
			'error'   => __( 'Cloudflare cache purge failed: this post.', 'cf-easy-purge' ),
		),
	);

	$notice_class = ( 'success' === $status ) ? 'notice notice-success is-dismissible' : 'notice notice-error is-dismissible';

	echo '<div class="' . esc_attr( $notice_class ) . '"><p>' . esc_html( $messages[ $action ][ $status ] ) . '</p></div>';
}
