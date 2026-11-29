<?php
/**
 * Settings Handler
 *
 * @package SEMANTIC_LB
 * @since 0.0.0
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

use SEMANTIC_LB\Installer;

/**
 * Description of Settings
 *
 * @since 0.0.0
 */
class Settings {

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
	 * Construct
	 *
	 * @since 0.0.0
	 */
	public function __construct() {

		$this->namespace = 'linkboss/v1';
		$this->rest_base = 'settings';
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );

		/**
		 * Create Table Hook for MultiSite Network make sure the table is created
		 *
		 * @since 2.2.4
		 */
		$lb_nonce = wp_create_nonce( 'lb-nonce' );
		if ( ! wp_verify_nonce( $lb_nonce, 'lb-nonce' ) ) {
			return;
		}
		$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
		if ( isset( $page ) && 'semantic-linkboss' === $page ) {
			global $wpdb;
			$table_name = $wpdb->prefix . 'linkboss_sync_batch';

			/**
			 * Check if the table exists
			 */
			// phpcs:ignore
			if ( $wpdb->get_var( "SHOW TABLES LIKE '$table_name'" ) !== $table_name ) {
				$installer = new Installer();
				$installer->create_tables();
			}
		}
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
				'callback'            => array( $this, 'get_settings' ),
				'permission_callback' => array( $this, 'get_permissions_check' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/update',
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => array( $this, 'set_settings' ),
				'permission_callback' => array( $this, 'update_permissions_check' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/proxy-sync',
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => array( $this, 'proxy_sync' ),
				'permission_callback' => array( $this, 'update_permissions_check' ),
			)
		);
	}

	/**
	 * Get the settings
	 *
	 * @since 2.7.0
	 */
	public function get_settings( WP_REST_Request $request ) {

		$params = $request->get_params();

		$action = isset( $params['action'] ) ? sanitize_text_field( $params['action'] ) : false;

		if ( ! $action ) {
			return new WP_Error( 'no_settings', esc_html__( 'Oops, Settings is not found.' ), array( 'status' => 404 ) );
		}

		switch ( $action ) {
			case 'connection_status':
				return rest_ensure_response(
					array(
						'connected'         => (bool) get_option( 'linkboss_api_key', false ),
						'site_disconnected' => (bool) get_option( 'linkboss_site_disconnected', false ),
					),
					200
				);

			case 'get_wp_post_types':
				$post_types = self::get_wp_post_types();

				if ( ! $post_types ) {
					return new WP_Error( 'no_post_types', esc_html__( 'Oops, Post types are not found.' ), array( 'status' => 404 ) );
				}

				return rest_ensure_response( $post_types, 200 );

			case 'get_unsynced_post_types':
				return rest_ensure_response( array( 'post_types' => self::get_unsynced_post_types() ), 200 );

			case 'get_custom_query':
				$linkboss_qb = get_option( 'linkboss_custom_query', '' );

				if ( ! $linkboss_qb ) {
					return new WP_Error( 'no_custom_query', esc_html__( 'Oops, Custom Query is not found.' ), array( 'status' => 200 ) );
				}

				/*
				return rest_ensure_response( array(
					'status' => 'success',
					'message' => 'Custom Query fetched successfully',
					'data' => $linkboss_qb,
				), 200 );
				*/

				return rest_ensure_response( $linkboss_qb, 200 );

			case 'get_cats_by_post_type':
				/**
				 * if empty post type, then check if exists in db and return
				 */
				if ( ! isset( $params['post_type'] ) || empty( $params['post_type'] ) ) {
					$linkboss_qb         = get_option( 'linkboss_custom_query', '' );
					$post_sources        = isset( $linkboss_qb['post_sources'] ) ? $linkboss_qb['post_sources'] : array();
					$params['post_type'] = $post_sources;
				}

				/**
				 * Get the categories by post type users input || default post and page
				 */
				$post_types = isset( $params['post_type'] ) && ! empty( $params['post_type'] ) ? (array) $params['post_type'] : array( 'post', 'page' );

				$categories = $this->get_cats_by_post_type( $post_types );

				if ( is_wp_error( $categories ) ) {
					return new WP_Error( 'no_categories', esc_html__( 'Oops, Categories are not found.' ), array( 'status' => 404 ) );
				}

				return $categories;

			case 'get_sync_speed':
				// Snapped to the current choices (default 5, max 30)
				$sync_speed = Sync_Posts::get_sync_speed();

				return rest_ensure_response(
					array(
						'status'     => 'success',
						'message'    => 'Sync Speed fetched successfully',
						'sync_speed' => $sync_speed,
					),
					200
				);

			case 'get_acf_enabled':
				$acf_enabled = get_option( 'linkboss_acf_enabled', false );

				return rest_ensure_response(
					array(
						'status'      => 'success',
						'message'     => 'ACF support status fetched successfully',
						'acf_enabled' => $acf_enabled,
					),
					200
				);

			case 'get_woo_enabled':
				$woo_enabled = get_option( 'linkboss_woo_enabled', false );

				return rest_ensure_response(
					array(
						'status'      => 'success',
						'message'     => 'WooCommerce category sync status fetched successfully',
						'woo_enabled' => $woo_enabled,
					),
					200
				);
				
			case 'get_url_list':
				$linkboss_qb = get_option( 'linkboss_custom_query', '' );
				$url_list = isset( $linkboss_qb['url_list'] ) ? $linkboss_qb['url_list'] : '';

				return rest_ensure_response(
					array(
						'status'   => 'success',
						'message'  => 'URL list fetched successfully',
						'url_list' => $url_list,
					),
					200
				);
				
			case 'get_post_id_from_url':
				$url = isset( $params['url'] ) ? esc_url_raw( $params['url'] ) : '';

				if ( empty( $url ) ) {
					return new WP_Error( 'no_url', esc_html__( 'URL is required.', 'semantic-linkboss' ), array( 'status' => 400 ) );
				}

				// Use the enhanced_url_to_postid function from Sync_Posts class
				$sync_posts = new Sync_Posts();
				$post_id = $sync_posts->enhanced_url_to_postid( $url );

				if ( ! $post_id ) {
					return rest_ensure_response(
						array(
							'status'  => 'error',
							'message' => sprintf( esc_html__( 'No post found for URL: %s', 'semantic-linkboss' ), $url ),
							'post_id' => 0,
						),
						200
					);
				}

				return rest_ensure_response(
					array(
						'status'  => 'success',
						'message' => esc_html__( 'Post ID found successfully', 'semantic-linkboss' ),
						'post_id' => $post_id,
					),
					200
				);

			case 'get_removed_urls':
				$removed_urls = get_option( 'linkboss_removed_urls', array() );

				return rest_ensure_response(
					array(
						'status'  => 'success',
						'message' => 'Removed URLs fetched successfully',
						'urls'    => $removed_urls,
					),
					200
				);

			default:
				return new WP_Error( 'no_settings', esc_html__( 'Oops, Settings is not found.' ), array( 'status' => 404 ) );
		}
	}

	/**
	 * Set the settings
	 *
	 * @since 2.7.0
	 */
	public function set_settings( WP_REST_Request $request ) {

		$params = $request->get_params();

		$action = isset( $params['action'] ) ? sanitize_text_field( $params['action'] ) : false;

		if ( ! $action ) {
			return new WP_Error( 'no_settings', esc_html__( 'Oops, Settings is not found.' ), array( 'status' => 404 ) );
		}

		switch ( $action ) {
			case 'save_query':
				$linkboss_qb = isset( $params['linkboss_qb'] ) ? $params['linkboss_qb'] : false;

				if ( ! $linkboss_qb ) {
					return new WP_Error( 'no_custom_query', esc_html__( 'Oops, Custom Query is not found.' ), array( 'status' => 404 ) );
				}

				$result = $this->save_custom_query( $linkboss_qb );

				if ( ! $result ) {
					return new WP_Error( 'no_custom_query', esc_html__( 'Oops, Custom Query is not saved.' ), array( 'status' => 404 ) );
				}

				/**
				 * Reset the sync table so everything matching the new query syncs again,
				 * but keep that sync an update: a plain Sync now must not remove content
				 * from the app. Only Full resync (force) can do that.
				 */
				$this->reset_sync_batch();
				update_option( 'linkboss_sync_update_only', 1, false );

				return rest_ensure_response(
					array(
						'status'  => 'success',
						'message' => 'Custom Query saved successfully',
						'data'    => $linkboss_qb,
					),
					200
				);

			case 'save_sync_speed':
				$sync_speed = isset( $params['sync_speed'] ) ? sanitize_text_field( $params['sync_speed'] ) : '';

				if ( ! $sync_speed ) {
					return new WP_Error( 'no_sync_speed', esc_html__( 'Oops, Sync Speed is not found.' ), array( 'status' => 404 ) );
				}

				$sync_speed = Sync_Posts::get_sync_speed( $sync_speed );
				update_option( 'linkboss_sync_speed', $sync_speed );

				return rest_ensure_response(
					array(
						'status'  => 'success',
						'message' => 'Sync Speed saved successfully',
						'data'    => $sync_speed,
					),
					200
				);

			case 'save_acf_enabled':
				$acf_enabled = isset( $params['acf_enabled'] ) ? (bool) $params['acf_enabled'] : false;
				update_option( 'linkboss_acf_enabled', $acf_enabled );

				return rest_ensure_response(
					array(
						'status'      => 'success',
						'message'     => 'ACF support setting saved successfully',
						'acf_enabled' => $acf_enabled,
					),
					200
				);

			case 'save_woo_enabled':
				$woo_enabled = isset( $params['woo_enabled'] ) ? (bool) $params['woo_enabled'] : false;
				update_option( 'linkboss_woo_enabled', $woo_enabled );

				return rest_ensure_response(
					array(
						'status'      => 'success',
						'message'     => 'WooCommerce category sync setting saved successfully',
						'woo_enabled' => $woo_enabled,
					),
					200
				);

			case 'reset_sync_batch':
				$this->reset_sync_batch();

				return rest_ensure_response(
					array(
						'status'  => 'success',
						'message' => 'Sync Batch reset successfully',
					),
					200
				);

			case 'save_removed_urls':
				$urls = isset( $params['urls'] ) ? $params['urls'] : array();
				update_option( 'linkboss_removed_urls', $urls );

				/**
				 * Resolve the list & tag excluded rows (sent_status = 'X')
				 * so queued ones are never sent and none count as waiting
				 */
				Sync_Exclusions::rebuild();

				return rest_ensure_response(
					array(
						'status'  => 'success',
						'message' => 'Removed URLs saved successfully',
					),
					200
				);

			case 'restore_excluded_urls':
				$urls_to_restore = isset( $params['urls'] ) ? (array) $params['urls'] : array();

				if ( empty( $urls_to_restore ) ) {
					return new WP_Error(
						'no_urls',
						esc_html__( 'Oops, no URLs were provided to restore.', 'semantic-linkboss' ),
						array( 'status' => 400 )
					);
				}

				$urls_to_restore = array_map(
					static function ( $url ) {
						return esc_url_raw( trim( $url ) );
					},
					$urls_to_restore
				);
				$urls_to_restore = array_filter( $urls_to_restore );

				$current_removed_urls = get_option( 'linkboss_removed_urls', array() );
				if ( ! is_array( $current_removed_urls ) ) {
					$current_removed_urls = array();
				}

				$remaining = array_values( array_diff( $current_removed_urls, $urls_to_restore ) );
				update_option( 'linkboss_removed_urls', $remaining );
				Sync_Exclusions::rebuild();

				$restored_count = count( $current_removed_urls ) - count( $remaining );

				/**
				 * Re-queue the restored posts in the sync batch so the next
				 * "Sync Now" picks them up. Posts already in the batch get
				 * their `sent_status` reset; posts that aren't in the batch
				 * yet are inserted so the next Prepare Data pass doesn't
				 * report them as "new" (which would make the frontend loop
				 * run twice and double-count the still-excluded URLs).
				 */
				global $wpdb;
				$table_name       = $wpdb->prefix . 'linkboss_sync_batch';
				$requeued_count   = 0;
				$unresolved_urls  = array();

				if ( ! empty( $urls_to_restore ) ) {
					$sync_posts = new \SEMANTIC_LB\Classes\Sync_Posts();

					foreach ( $urls_to_restore as $restored_url ) {
						$post_id = $sync_posts->enhanced_url_to_postid( $restored_url );

						if ( $post_id <= 0 ) {
							$unresolved_urls[] = $restored_url;
							continue;
						}

						// phpcs:ignore
						$exists = (int) $wpdb->get_var(
							$wpdb->prepare(
								"SELECT COUNT(*) FROM {$table_name} WHERE post_id = %d",
								$post_id
							)
						);

						if ( $exists ) {
							// phpcs:ignore
							$updated = $wpdb->update(
								$table_name,
								array( 'sent_status' => null ),
								array( 'post_id' => $post_id ),
								array( '%s' ),
								array( '%d' )
							);

							if ( false !== $updated ) {
								$requeued_count++;
							}
						} else {
							$post = get_post( $post_id );
							if ( $post ) {
								$content_size = mb_strlen( $post->post_content, '8bit' );

								// phpcs:ignore
								$inserted = $wpdb->insert(
									$table_name,
									array(
										'post_id'     => $post_id,
										'post_type'   => $post->post_type,
										'post_status' => $post->post_status,
										'sent_status' => null,
										'content_size'=> $content_size,
									),
									array( '%d', '%s', '%s', '%s', '%d' )
								);

								if ( $inserted ) {
									$requeued_count++;
								}
							} else {
								$unresolved_urls[] = $restored_url;
							}
						}
					}
				}

				return rest_ensure_response(
					array(
						'status'           => 'success',
						'message'          => 'Excluded URLs restored successfully',
						'restored_count'   => $restored_count,
						'requeued_count'   => $requeued_count,
						'unresolved_urls'  => $unresolved_urls,
						'remaining'        => $remaining,
					),
					200
				);

			default:
				return new WP_Error( 'no_settings', esc_html__( 'Oops, Settings is not found.' ), array( 'status' => 404 ) );
		}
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
	 * Proxy sync requests to LinkBoss API
	 * This bypasses CORS issues by proxying through WordPress
	 *
	 * @since 2.7.0
	 */
	public function proxy_sync( WP_REST_Request $request ) {
		// Get the request body (posts data)
		$body = $request->get_body();
		
		// Get access token from Auth class
		$access_token = Auth::get_access_token();
		
		if ( ! $access_token ) {
			return new WP_Error( 
				'no_access_token', 
				esc_html__( 'Access token not found. Please authenticate first.', 'semantic-linkboss' ), 
				array( 'status' => 401 ) 
			);
		}
		
		// Prepare headers for the LinkBoss API request
		$headers = array(
			'Content-Type'     => 'application/json',
			'Authorization'    => "Bearer $access_token",
			'X-PLUGIN-VERSION' => defined( 'SEMANTIC_LB_VERSION' ) ? SEMANTIC_LB_VERSION : '1.0.0',
		);
		
		// Make the request to LinkBoss API
		$response = wp_remote_post(
			SEMANTIC_LB_POSTS_SYNC_URL,
			array(
				'headers' => $headers,
				'body'    => $body,
				'timeout' => 30,
			)
		);
		
		// Check for errors
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 
				'proxy_error', 
				$response->get_error_message(), 
				array( 'status' => 500 ) 
			);
		}
		
		// Get response details
		$response_body = wp_remote_retrieve_body( $response );
		$status_code   = wp_remote_retrieve_response_code( $response );
		
		// Handle 401 Unauthorized - try to refresh token
		if ( 401 === $status_code ) {
			Auth::get_tokens_by_auth_code();
			return new WP_Error( 
				'unauthorized', 
				esc_html__( 'Unauthorized. Please try again.', 'semantic-linkboss' ), 
				array( 'status' => 401 ) 
			);
		}
		
		// Decode and return the response
		$decoded_body = json_decode( $response_body, true );
		
		return new WP_REST_Response( $decoded_body, $status_code );
	}

	/**
	 * Get all post types
	 *
	 * @since 2.7.0
	 */
	public static function get_wp_post_types() {
		$post_types = get_post_types( array( 'public' => true ), 'objects' );
		$post_types = array_column( $post_types, 'label', 'name' );

		// also count the number of posts in each post type and add it to the label
		foreach ( $post_types as $post_type => $label ) {
			$count_posts              = wp_count_posts( $post_type );
			$post_types[ $post_type ] = $label . ' (' . $count_posts->publish . ')';
		}

		$ignore_post_types = array(
			'elementor_library' => '',
			'attachment'        => '',
		);

		if ( class_exists( 'WooCommerce' ) ) {
			$post_types['product'] = 'Product (' . wp_count_posts( 'product' )->publish . ')';
		}

		$post_types = array_diff_key( $post_types, $ignore_post_types );
		return $post_types;
	}

	/**
	 * Content types with published items that aren't being synced
	 *
	 * Lets the UI say "we also found Products (124)…" only on sites
	 * that have extra content; posts & pages stay the default.
	 * Nothing to report in URL-sync mode (the list is hand-picked).
	 *
	 * @since 2.8.7
	 * @return array[] { name, label, count }
	 */
	public static function get_unsynced_post_types() {
		$query_data = get_option( 'linkboss_custom_query', false );

		if ( isset( $query_data['sync_by'] ) && 'urls' === $query_data['sync_by'] ) {
			return array();
		}

		$synced = isset( $query_data['post_sources'] ) && ! empty( $query_data['post_sources'] ) ? (array) $query_data['post_sources'] : array( 'post', 'page' );
		$skip   = array_merge( $synced, array( 'post', 'page', 'attachment', 'elementor_library' ) );
		$found  = array();

		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $name => $type ) {
			if ( in_array( $name, $skip, true ) ) {
				continue;
			}

			$count = (int) wp_count_posts( $name )->publish;

			if ( $count > 0 ) {
				$found[] = array(
					'name'  => $name,
					'label' => $type->labels->name,
					'count' => $count,
				);
			}
		}

		return $found;
	}

	/**
	 * Get Categories List by Post Type
	 *
	 * @since 2.7.0
	 */
	public function get_cats_by_post_type( $post_types = array( 'post', 'page' ) ) {

		/**
		 * Remove page from custom post types
		 */
		$post_types = array_diff( $post_types, array( 'page' ) );

		/**
		 * Add WooCommerce product post type if WooCommerce is active
		 */
		if ( class_exists( 'WooCommerce' ) ) {
			$post_types[] = 'product';
		}

		$categories = array();

		foreach ( $post_types as $custom_post_type ) {
			/**
			 * Get the taxonomy associated with the custom post type
	   *
	   *  get_object_taxonomies( $custom_post_type )[0]
	   * Assuming only one taxonomy is associated
			 */
			$taxonomy = get_object_taxonomies( $custom_post_type );

			/**
			 * Get the terms (categories) associated with the taxonomy
			 */
			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => true, // Include empty categories
				)
			);

			/**
			 * Add the terms to the categories array
			 */
			$categories = array_merge( $categories, $terms );
		}

		if ( ! empty( $categories ) && ! is_wp_error( $categories ) ) {
			$categories = array_map(
				function ( $category ) {
					return array(
						'id'       => $category->term_id,
						'slug'     => $category->slug,
						'taxonomy' => $category->taxonomy,
						'name'     => $category->name,
					);
				},
				$categories
			);

			return rest_ensure_response( $categories );
		}
	}

	/**
	 * Save Custom Query
	 *
	 * @since 2.7.0
	 */
	public function save_custom_query( $linkboss_qb ) {
		// Check if we're syncing by URLs
		if ( isset( $linkboss_qb['sync_by'] ) && 'urls' === $linkboss_qb['sync_by'] ) {
			// Store the URL list
			update_option( 'linkboss_custom_query', $linkboss_qb );
			return true;
		}

		$categories   = array();
		$__categories = array();

		if ( isset( $linkboss_qb['categories'] ) && is_array( $linkboss_qb['categories'] ) ) {
			/**
			 * Get the category IDs array
			 */
			$category_ids = $linkboss_qb['categories'];
			/**
			 * Get the corresponding term objects
			 */
			$categories = array_map(
				function ( $category_id ) {
					return (array) get_term( $category_id );
				},
				$category_ids
			);

			$linkboss_qb['_categories'] = $categories;

			/**
			 * Make more easy to access
			 */

			foreach ( $categories as $category ) {
				$taxonomy       = $category['taxonomy'];
				$existing_index = array_search( $taxonomy, array_column( $__categories, 'taxonomy' ) );

				if ( false !== $existing_index ) {
					// Merge terms into existing array
					$__categories[ $existing_index ]['terms'][] = $category['term_id'];
				} else {
					// Add new array to $__categories
					$__categories[] = array(
						'taxonomy' => $taxonomy,
						'field'    => 'term_id',
						'terms'    => array( $category['term_id'] ),
					);
				}
			}

			$linkboss_qb['__categories'] = $__categories;
		}

		update_option( 'linkboss_custom_query', $linkboss_qb );

		if ( isset( $linkboss_qb['post_sources'] ) && empty( $linkboss_qb['post_sources'] ) ) {
			delete_option( 'linkboss_custom_query' );
		}

		return true;
	}

	/**
	 * Reset Sync Batch
	 *
	 * @since 0.0.5
	 */
	public function reset_sync_batch() {
		global $wpdb;
		/**
		 * drop table
		 */
		// phpcs:ignore
		$wpdb->query( "DROP TABLE {$wpdb->prefix}linkboss_sync_batch" );
		/**
		 * create table
		 */
		$installer = new Installer();
		$installer->create_tables();

		return true;
	}
}
