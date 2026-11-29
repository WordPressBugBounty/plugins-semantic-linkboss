<?php
/**
 * App Dashboard Proxy
 *
 * Read-only bridge to the LinkBoss app dashboard data,
 * so the plugin can show the same dashboard as the app.
 *
 * @package SEMANTIC_LB
 * @since 2.9.0
 */

namespace SEMANTIC_LB\Classes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_REST_Server;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

/**
 * App Dashboard Proxy
 *
 * @since 2.9.0
 */
class App_Dashboard {

	/**
	 * Resources the browser may ask for, mapped to LinkBoss API paths
	 *
	 * @var array
	 */
	const RESOURCES = array(
		'context'                       => 'dashboard/context',
		'project'                       => 'dashboard/project',
		'overview'                      => 'dashboard/overview',
		'link-health'                   => 'dashboard/link-health',
		'health-exclusions'             => 'dashboard/health-exclusions',
		'gsc/performance'               => 'dashboard/gsc/performance',
		'gsc/opportunity'               => 'dashboard/gsc/opportunity',
		'gsc/rank'                      => 'dashboard/gsc/rank',
		'gsc/keyword-cannibalization'   => 'dashboard/gsc/keyword-cannibalization/preview',
		'phrases'                       => 'dashboard/phrases',
	);

	/**
	 * Query params passed through to the API
	 *
	 * @var array
	 */
	const PARAMS = array( 'type', 'duration', 'limit', 'text', 'page' );

	/**
	 * Construct
	 */
	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
	}

	/**
	 * Register REST routes
	 *
	 * @since 2.9.0
	 */
	public function register_rest_routes() {
		register_rest_route(
			'linkboss/v1',
			'/app-dashboard',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'proxy' ),
				'permission_callback' => array( $this, 'permissions_check' ),
				'args'                => array(
					'resource' => array(
						'required' => true,
						'type'     => 'string',
						'enum'     => array_keys( self::RESOURCES ),
					),
				),
			)
		);
	}

	/**
	 * Permissions check
	 */
	public function permissions_check() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Forward a dashboard request to the LinkBoss API
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function proxy( WP_REST_Request $request ) {
		$resource = $request->get_param( 'resource' );

		$query = array();
		foreach ( self::PARAMS as $param ) {
			$value = $request->get_param( $param );
			if ( null !== $value && '' !== $value ) {
				$query[ $param ] = sanitize_text_field( wp_unslash( $value ) );
			}
		}

		$url = add_query_arg( rawurlencode_deep( $query ), SEMANTIC_LB_REMOTE_URL . self::RESOURCES[ $resource ] );

		$response = $this->remote_get( $url );

		// Token expired: get a new one once and retry.
		if ( ! is_wp_error( $response ) && 401 === wp_remote_retrieve_response_code( $response ) ) {
			Auth::refresh_access_token();
			$response = $this->remote_get( $url );
		}

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'proxy_error', $response->get_error_message(), array( 'status' => 502 ) );
		}

		$status = wp_remote_retrieve_response_code( $response );
		$body   = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 'context' === $resource && 200 === $status && ! empty( $body['projectId'] ) ) {
			update_option( 'linkboss_project_id', sanitize_text_field( $body['projectId'] ), false );
		}

		return new WP_REST_Response( $body, $status );
	}

	/**
	 * GET a LinkBoss API URL as this site
	 *
	 * @param string $url URL.
	 */
	private function remote_get( $url ) {
		$access_token = Auth::get_access_token();

		if ( ! $access_token ) {
			return new WP_Error( 'no_access_token', esc_html__( 'Access token not found. Please connect first.', 'semantic-linkboss' ) );
		}

		return wp_remote_get(
			$url,
			array(
				'headers' => array(
					'Content-Type'     => 'application/json',
					'Authorization'    => "Bearer $access_token",
					'X-PLUGIN-VERSION' => SEMANTIC_LB_VERSION,
				),
				'timeout' => 30,
			)
		);
	}
}
