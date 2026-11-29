<?php
/**
 * Sync Posts API Class
 *
 * @package SEMANTIC_LB
 * @since 2.0.3
 */

namespace SEMANTIC_LB\Classes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_REST_Controller;
use WP_REST_Server;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

use SEMANTIC_LB\Classes\Auth;
use SEMANTIC_LB\Traits\Global_Functions;

/**
 * Sync Posts API Class
 *
 * @since 2.0.3
 */
class Sync_Posts_Api extends Sync_Posts {

	use Global_Functions;

		/**
		 * Namespace
		 *
		 * @var string
		 */
	protected $namespace;

	/**
	 * Rest Base
	 *
	 * @var string
	 */

	protected $rest_base;

	/**
	 * Class constructor
	 *
	 * @since 2.0.3
	 */
	public function __construct() {
		$this->namespace = 'linkboss/v1';
		$this->rest_base = 'sync';
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
	}

	/**
	 * Register the routes
	 *
	 * @since 2.7.0
	 */
	public function register_rest_routes() {

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => array( $this, 'handle_sync' ),
				'permission_callback' => array( $this, 'update_permissions_check' ),
				// 'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Check the permissions for getting the settings
	 *
	 * @since 2.7.0
	 */
	public function get_permissions_check() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Check the permissions for updating the settings
	 *
	 * @since 2.7.0
	 */
	public function update_permissions_check() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Set Sync
	 *
	 * @since 2.7.0
	 */
	public function handle_sync( WP_REST_Request $request ) {
		$params = $request->get_params();

		$action = isset( $params['action'] ) ? sanitize_text_field( $params['action'] ) : false;

		if ( ! $action ) {
			return new WP_Error( 'no_init', esc_html__( 'Oops, Init is not found.' ), array( 'status' => 404 ) );
		}

		switch ( $action ) {
			case 'sync_init':
				return $this->sync_init( $params );
			case 'sync_finish':
				return $this->sync_finish();
			case 'prepare_batch_for_sync':
				return $this->prepare_batch_for_sync();
			default:
				return new WP_Error( 'no_action', esc_html__( 'Oops, Action is not found.' ), array( 'status' => 404 ) );
		}
	}

	/**
	 * Call Batch Process for Sync
	 */
	public function get_batch_process( $params ) {

		if ( isset( $params['force_data'] ) && ( 'yes' === sanitize_text_field( wp_unslash( $params['force_data'] ) ) ) ) {
			self::$force_data = true;
		}

		$batches = $this->ready_batch_for_process();

		$response = array(
			'status'  => 'success',
			'batches' => $batches,
		);

		update_option( 'linkboss_sync_batch', $batches );

		return $batches;
		/*
		return rest_ensure_response(
			array(
				'status' => 'success',
				'data'   => $response,
			),
			200
		);
		*/
	}

	/**
	 * Prepare the content of categories for sync.
	 */
	public function ready_wp_category_contents_for_sync() {
		// Check if WooCommerce category sync is enabled
		$woo_enabled = get_option( 'linkboss_woo_enabled', false );

		if ( ! $woo_enabled ) {
			return;
		}

		$taxonomies = array( 'category', 'product_cat' ); // Include 'product_cat' for WooCommerce
		$categories_data = array();

		foreach ( $taxonomies as $taxonomy ) {
			$categories = get_terms( array(
				'taxonomy'   => $taxonomy,
				'orderby'    => 'name',
				'order'      => 'ASC',
				'hide_empty' => false,
			) );

			// product_cat doesn't exist without WooCommerce: skip it, still send the regular categories
			if ( is_wp_error( $categories ) ) {
				continue;
			}

			foreach ( $categories as $category ) {
				if ( ! empty( $category->description ) ) {
					// Prepare the data in the specified format
					$categories_data[] = array(
						'_postId'    => $category->term_id,
						'category'   => wp_json_encode( array( $category->term_id ) ),
						'title'      => $category->name,
						'content'    => $category->description,
						'postType'   => 'Category Archive',
						'postStatus' => 'publish',
						'createdAt'  => current_time( 'c', true ),
						'updatedAt'  => current_time( 'c', true ),
						'url'        => get_term_link( $category ),
						'builder'    => 'classic',
						'meta'       => null,
					);
				}
			}
		}

		if ( ! empty( $categories_data ) ) {
			$response = $this->send_group( $categories_data, '', false );

			if ( is_wp_error( $response ) ) {
				return;
			}
		}
	}

	/**
	 * Aggregate category sync methods
	 */
	public function trigger_category_sync() {
		// Check if WooCommerce category sync is enabled
		$woo_enabled = get_option( 'linkboss_woo_enabled', false );

		if ( ! $woo_enabled ) {
			return;
		}

		$this->ready_wp_category_contents_for_sync();
	}

	public function prepare_batch_for_sync() {

		/**
		 * Restore force_data from option to ensure it persists across REST requests
		 */
		if ( get_option( 'linkboss_force_sync', false ) ) {
			self::$force_data = true;
		}

		self::$show_msg = true;
		/**
		 * Data Idea
		 * $batches = [ [ 1, 2, 3, 4 ], [ 5, 6, 7, 8 ], [ 9, 10, 11, 12 ] ];
		 * $batches = [ [ 5, 6, 7, 8 ], [ 9, 10, 11, 12 ] ];
		 * $batches    = [ [ 9, 10, 11, 12 ] ];
		 */
		$batches = get_option( 'linkboss_sync_batch', array() );

		$sent_batch = isset( $batches[0] ) ? $batches[0] : array();
		$next_batch = array_slice( $batches, 1 );

		$res = $this->ready_wp_posts_for_sync( $sent_batch );

		$response = array(
			'status'       => 'success',
			'sent_batch'   => $sent_batch,
			'next_batches' => count( $next_batch ) > 0 ? $next_batch : false,
			'batch_length' => count( $next_batch ),
			'has_batch'    => count( $next_batch ) > 0 ? 'yes' : false,
			'srv_status'   => $res,
		);

		update_option( 'linkboss_sync_batch', $next_batch );

		return rest_ensure_response(
			array(
				'status' => 'success',
				'data'   => $response,
			)
		);
	}

	/**
	 * Ready WordPress Posts as JSON
	 * Ready posts by Batch
	 *
	 * @since 2.0.3
	 */
	public function ready_wp_posts_for_sync( $batch ) {
		/**
		 * $batch is an array of post_id
		 * Example: [ 3142, 3141, 3140 ]
		 * $batch = [ 3653, 4025, 4047 ];
		 */

		$posts = $this->get_post_pages( false, $batch, -1, array( 'publish', 'trash' ) );

		$prepared_posts = $this->prepared_posts_for_sync( $posts );

		/**
		 * Remove null values and reindex the array
		 * Because of Oxygen Builder
		 */
		$prepared_posts = array_values( array_filter( $prepared_posts ) );

		if ( count( $prepared_posts ) <= 0 ) {
			return array(
				'status' => 200,
				'title'  => 'Success',
				'msg'    => esc_html__( 'Posts are up to date.', 'semantic-linkboss' ),
			);
		}

		return self::send_group( $prepared_posts, $batch, false );
	}

	/**
	 * Send Categories as JSON on last batch
	 *
	 * @since 2.0.3
	 */
	public function ready_wp_categories_for_sync() {
		// Check if WooCommerce category sync is enabled
		$woo_enabled = get_option( 'linkboss_woo_enabled', false );

		// Get regular WordPress categories
		$categories = get_categories(
			array(
				'orderby' => 'name',
				'order'   => 'ASC',
			)
		);

		// Get WooCommerce product categories if enabled
		if ( $woo_enabled && taxonomy_exists( 'product_cat' ) ) {
			$product_categories = get_terms(
				array(
					'taxonomy'   => 'product_cat',
					'orderby'    => 'name',
					'order'      => 'ASC',
					'hide_empty' => false,
				)
			);

			// Merge categories if product categories exist and no error occurred
			if ( ! is_wp_error( $product_categories ) && ! empty( $product_categories ) ) {
				$categories = array_merge( $categories, $product_categories );
			}
		}

		$categories_data = array_map(
			function ( $category ) {
				return array(
					'categoryId' => $category->term_id,
					'name'       => $category->name,
					'slug'       => $category->slug,
				);
			},
			$categories
		);

		self::$show_msg = true;
		$response       = $this->send_group( $categories_data, '', true );

		return $response;
	}

	/**
	 * Sync Init
	 *
	 * @since 2.2.0
	 */
	public function sync_init( $params ) {
		$posts      = isset( $params['posts'] ) ? (int) sanitize_text_field( wp_unslash( $params['posts'] ) ) : 0;
		$pages      = isset( $params['pages'] ) ? (int) sanitize_text_field( wp_unslash( $params['pages'] ) ) : 0;
		$sync_done  = isset( $params['sync_done'] ) ? (int) sanitize_text_field( wp_unslash( $params['sync_done'] ) ) : 0;
		$force_data = isset( $params['force_data'] ) ? sanitize_text_field( wp_unslash( $params['force_data'] ) ) : false;
		$sync_method = isset( $params['sync_method'] ) ? sanitize_text_field( wp_unslash( $params['sync_method'] ) ) : 'post_types';

		// Check if we're using URL-based syncing
		$is_url_sync = ($sync_method === 'urls');
		
		// For URL-based syncing, we need to ensure posts is not 0
		if ($is_url_sync && $posts <= 0) {
			return new WP_Error( 'error', esc_html__( 'You can not sync 0 URLs! Prepare the data first!', 'semantic-linkboss' ), array( 'status' => 400 ) );
		}

		// Check if WooCommerce category sync is enabled
		$woo_enabled = get_option( 'linkboss_woo_enabled', false );

		global $wpdb;

		// Get category count based on WooCommerce toggle setting
		if ( $woo_enabled ) {
			/**
			 * Count only the archives ready_wp_category_contents_for_sync() sends (those with a
			 * description). /sync/fin compares received with announced; announcing more stops the
			 * app from removing posts the site no longer has after a force sync.
			 */
			$category_posts_query = $wpdb->prepare(
				"SELECT term_id FROM {$wpdb->term_taxonomy} WHERE ( taxonomy = %s OR taxonomy = %s ) AND description <> ''",
				'category',
				'product_cat'
			);
		} else {
			// Original query for just regular categories
			$category_posts_query = $wpdb->prepare(
				"SELECT term_id FROM {$wpdb->terms} WHERE term_id IN (SELECT term_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s)",
				'category'
			);
		}

		$category = count( $wpdb->get_results( $category_posts_query ) );

		$status  = ( 0 === $sync_done ) ? 'complete' : 'partial';
		$status  = ( 'yes' === $force_data ) ? 'complete' : $status;

		/**
		 * Reset & Full Sync: re-send everything as an update. A partial sync never removes
		 * anything from the app, even though the reset left sync_done at 0.
		 */
		$keep_missing = isset( $params['keep_missing'] ) && 'yes' === sanitize_text_field( wp_unslash( $params['keep_missing'] ) );

		/**
		 * Saved Advanced Sync Settings reset the table too: the sync after
		 * that stays an update unless the user chose Full resync.
		 */
		if ( get_option( 'linkboss_sync_update_only' ) && 'yes' !== $force_data ) {
			$keep_missing = true;
		}

		if ( $keep_missing ) {
			$status     = 'partial';
			$force_data = 'no';
		}
		$api_url = SEMANTIC_LB_SYNC_INIT;

		$access_token = Auth::get_access_token();

		$headers = array(
			'Content-Type'     => 'application/json',
			'Authorization'    => "Bearer $access_token",
			'X-PLUGIN-VERSION' => SEMANTIC_LB_VERSION,
		);

		$body = array(
			'posts'    => $is_url_sync ? $posts : ($woo_enabled ? $posts + $category : $posts), // For URL sync, use the URL count directly
			'pages'    => $is_url_sync ? 0 : $pages, // For URL sync, pages is always 0
			'category' => $is_url_sync ? 0 : $category, // For URL sync, category is always 0
			'status'   => $status,
			'sync_method' => $sync_method, // Include the sync method in the API call
		);

		$arg = array(
			'headers' => $headers,
			'body'    => wp_json_encode( $body ),
			'method'  => 'POST',
		);

		$response = wp_remote_post( $api_url, $arg );
		$res_body = json_decode( wp_remote_retrieve_body( $response ) );

		self::sync_log(
			sprintf(
				'init: status=%s method=%s posts=%d pages=%d category=%d force=%s -> HTTP %s %s',
				$body['status'],
				$sync_method,
				$body['posts'],
				$body['pages'],
				$body['category'],
				$force_data,
				wp_remote_retrieve_response_code( $response ),
				isset( $res_body->message ) ? $res_body->message : ''
			)
		);

		if ( 401 === wp_remote_retrieve_response_code( $response ) ) {
			Auth::get_tokens_by_auth_code();
		}

		if ( wp_remote_retrieve_response_code( $response ) !== 200 ) {
			$msg = isset( $res_body->message ) ? $res_body->message : '';
			return new WP_Error( 'error', esc_html( $msg . '. Error Code - ' . wp_remote_retrieve_response_code( $response ) ), array( 'status' => 400 ) );
		}

		/**
		 * Ensure batch processing completes before returning response
		 *
		 * First get the batch process for sync with App Server
		 */
		$batch = $this->get_batch_process( array( 'force_data' => $force_data ) );

		/**
		 * Store force_data in option for persistence across REST requests
		 */
		update_option( 'linkboss_force_sync', 'yes' === $force_data );

		/**
		 * Validate batch result if necessary
		 */
		if ( empty( $batch ) ) {
			return new WP_Error( 'error', esc_html__( 'There is no waiting Batch, all data sync already.', 'semantic-linkboss' ), array( 'status' => 400 ) );
		}

		return rest_ensure_response(
			array(
				'status'  => 'success',
				'message' => esc_html( $res_body->message ),
				'batch'   => $batch,
			),
			200
		);
	}


	/**
	 * Sync Finished
	 *
	 * @since 2.2.0
	 */
	public function sync_finish() {
		// Check if WooCommerce category sync is enabled
		$woo_enabled = get_option( 'linkboss_woo_enabled', false );

		// Sync WooCommerce product category contents if enabled
		if ( $woo_enabled ) {
			$this->ready_wp_category_contents_for_sync();
		}

		/**
		 * Request Categories Sync
		 */
		$categories_res = $this->ready_wp_categories_for_sync();

		if ( 200 !== $categories_res['status'] && 201 !== $categories_res['status'] ) {
			return rest_ensure_response(
				array(
					'status' => 'error',
					'title'  => esc_html( 'Error - ' . $categories_res['status'] ),
					'msg'    => esc_html( $categories_res['msg'] ),
				)
			);
		}

		$api_url      = SEMANTIC_LB_SYNC_FINISH;
		$access_token = Auth::get_access_token();

		if ( ! $access_token ) {
			return Auth::get_tokens_by_auth_code();
		}

		$headers = array(
			'Content-Type'     => 'application/json',
			'Authorization'    => "Bearer $access_token",
			'X-PLUGIN-VERSION' => SEMANTIC_LB_VERSION,
		);

		$body = array();

		$arg = array(
			'headers' => $headers,
			'body'    => wp_json_encode( $body ),
			'method'  => 'POST',
		);

		$response = wp_remote_post( $api_url, $arg );
		$res_body = json_decode( wp_remote_retrieve_body( $response ) );

		// The app answers some failures ("Some posts are missing!") with HTTP 200, so log the message too
		self::sync_log(
			sprintf(
				'fin -> HTTP %s %s%s',
				wp_remote_retrieve_response_code( $response ),
				isset( $res_body->message ) ? $res_body->message : '',
				isset( $res_body->remain ) ? ' (remaining: ' . $res_body->remain . ')' : ''
			)
		);

		/**
		 * The app answers "Some posts are missing!" with HTTP 200 (+ remain): not everything
		 * arrived, so it removed nothing. Report it instead of a successful sync.
		 */
		if ( 200 === wp_remote_retrieve_response_code( $response ) && isset( $res_body->remain ) ) {
			return rest_ensure_response(
				array(
					'status' => 'error',
					'title'  => esc_html__( 'Some content did not reach LinkBoss', 'semantic-linkboss' ),
					'msg'    => esc_html__( 'Not everything arrived, so nothing was removed from LinkBoss. Please run the sync again.', 'semantic-linkboss' ),
				)
			);
		}

		if ( wp_remote_retrieve_response_code( $response ) !== 200 ) {
			$msg    = isset( $res_body->message ) ? $res_body->message : '';
			$remain = isset( $res_body->remain ) ? $res_body->remain : 0;
			$notify = isset( $res_body->notify ) ? $res_body->notify : false;

			if ( $notify ) {
				return rest_ensure_response(
					array(
						'status' => 'error',
						'title'  => esc_html( 'Error - ' . wp_remote_retrieve_response_code( $response ) ),
						'msg'    => esc_html( $msg . '. Remaining Contents- ' . $remain ),
					),
					400
				);
			}
		}

		/**
		 * Clear force_sync option after sync completes
		 */
		delete_option( 'linkboss_force_sync' );
		delete_option( 'linkboss_sync_update_only' );

		/**
		 * Remember the first completed sync (gates the data
		 * sharing opt-in until the user has seen it work)
		 */
		if ( ! get_option( 'linkboss_first_sync_done' ) ) {
			update_option( 'linkboss_first_sync_done', time(), false );
		}
		update_option( 'linkboss_last_sync_done', time(), false );

		return rest_ensure_response(
			array(
				'status'  => 'success',
				'title'   => 'Sync Finished!',
				// 'message' => esc_html( $res_body->message ),
				'message' => esc_html__( 'If you need to re-sync, follow this guide - ', 'semantic-linkboss' ) . '<a href="https://www.youtube.com/watch?v=3VnCHXizv1U" target="_blank">https://www.youtube.com/watch?v=3VnCHXizv1U</a>',
			),
			200
		);
	}
}
