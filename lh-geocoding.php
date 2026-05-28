<?php
/**
 * Plugin Name: LH Geocoding
 * Plugin URI:  https://lhero.org
 * Description: Network-level Nominatim geocoding proxy with per-site REST endpoints, shared transient cache, and xProfile field registration.
 * Version:     1.0.0
 * Author:      Peter Shaw
 * Author URI:  https://shawfactor.com
 * Network:     true
 * Text Domain: lh-geocoding
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/includes/profile-save.php';

if ( ! class_exists( 'LH_Geocoding' ) ) :

class LH_Geocoding {

	const VERSION      = '1.0.0';
	const CACHE_PREFIX = 'lh_geo_';
	const CACHE_TTL    = DAY_IN_SECONDS;
	const USER_AGENT   = 'LHGeocoding/1.0 (lhero.org; pete@shawfactor.com)';
	const NOMINATIM    = 'https://nominatim.openstreetmap.org/search';

	// xProfile field group / field names
	const XPROFILE_GROUP   = 'Address';
	const XPROFILE_ADDRESS = 'Address Lookup';
	const XPROFILE_STREET  = 'Street Address';
	const XPROFILE_SUBURB  = 'Suburb';
	const XPROFILE_STATE   = 'State';
	const XPROFILE_POSTCODE = 'Postcode';
	const XPROFILE_COUNTRY = 'Country';

	// Network user meta keys for coordinates
	const META_LAT = 'lh_geo_lat';
	const META_LNG = 'lh_geo_lng';
	const META_DISPLAY = 'lh_geo_display';

	private static $instance = null;

	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'rest_api_init', [ $this, 'register_rest_routes' ] );
		add_action( 'bp_init',       [ $this, 'register_xprofile_fields' ] );
		add_action( 'bp_enqueue_scripts', [ $this, 'enqueue_scripts' ] );
		add_action( 'xprofile_updated_profile', [ $this, 'sync_coordinates_to_usermeta' ], 10, 3 );
	}

	// -------------------------------------------------------------------------
	// Network-level Nominatim proxy
	// -------------------------------------------------------------------------

	/**
	 * Query Nominatim with caching. Called by the REST endpoint.
	 *
	 * @param string $query      Free-form address string.
	 * @param array  $bias_args  Per-site options: countrycodes, viewbox, bounded.
	 * @return array|WP_Error
	 */
	public function nominatim_search( $query, $bias_args = [] ) {

		$query = sanitize_text_field( $query );

		if ( empty( $query ) ) {
			return new WP_Error( 'lh_geocoding_empty', __( 'Query cannot be empty.', 'lh-geocoding' ), [ 'status' => 400 ] );
		}

		$cache_key = self::CACHE_PREFIX . md5( $query . serialize( $bias_args ) );

		$cached = get_site_transient( $cache_key );
		if ( false !== $cached ) {
			return $cached;
		}

		$params = array_merge( [
			'q'              => $query,
			'format'         => 'json',
			'addressdetails' => 1,
			'limit'          => 5,
			'countrycodes'   => 'au',
		], $bias_args );

		$url = add_query_arg( $params, self::NOMINATIM );

		$response = wp_remote_get( $url, [
			'user-agent' => self::USER_AGENT,
			'timeout'    => 8,
			'headers'    => [
				'Referer' => network_home_url(),
			],
		] );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( 200 !== (int) $code ) {
			return new WP_Error(
				'lh_geocoding_upstream',
				sprintf( __( 'Nominatim returned HTTP %d.', 'lh-geocoding' ), $code ),
				[ 'status' => 502 ]
			);
		}

		$body    = wp_remote_retrieve_body( $response );
		$results = json_decode( $body, true );

		if ( ! is_array( $results ) ) {
			return new WP_Error( 'lh_geocoding_parse', __( 'Could not parse Nominatim response.', 'lh-geocoding' ), [ 'status' => 502 ] );
		}

		$normalised = array_map( [ $this, 'normalise_result' ], $results );

		set_site_transient( $cache_key, $normalised, self::CACHE_TTL );

		return $normalised;
	}

	/**
	 * Normalise a single Nominatim result into a consistent shape.
	 */
	private function normalise_result( $item ) {
		$addr = $item['address'] ?? [];
		return [
			'display_name' => $item['display_name'] ?? '',
			'lat'          => (float) ( $item['lat'] ?? 0 ),
			'lng'          => (float) ( $item['lon'] ?? 0 ),
			'street'       => trim( ( $addr['house_number'] ?? '' ) . ' ' . ( $addr['road'] ?? '' ) ),
			'suburb'       => $addr['suburb'] ?? $addr['town'] ?? $addr['village'] ?? '',
			'state'        => $addr['state'] ?? '',
			'postcode'     => $addr['postcode'] ?? '',
			'country'      => $addr['country'] ?? '',
			'country_code' => $addr['country_code'] ?? '',
		];
	}

	// -------------------------------------------------------------------------
	// Per-site REST endpoint
	// -------------------------------------------------------------------------

	public function register_rest_routes() {
		register_rest_route( 'lh-geocoding/v1', '/search', [
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => [ $this, 'rest_search' ],
			'permission_callback' => [ $this, 'rest_permission' ],
			'args'                => [
				'q' => [
					'required'          => true,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
					'minLength'         => 3,
				],
			],
		] );
	}

	public function rest_permission( WP_REST_Request $request ) {
		return is_user_logged_in();
	}

	public function rest_search( WP_REST_Request $request ) {
		$query     = $request->get_param( 'q' );
		$bias_args = $this->get_site_bias_args();
		$results   = $this->nominatim_search( $query, $bias_args );

		if ( is_wp_error( $results ) ) {
			return $results;
		}

		return rest_ensure_response( $results );
	}

	/**
	 * Per-site bias options stored in site options.
	 * Defaults to Australia-wide.
	 */
	private function get_site_bias_args() {
		return array_filter( [
			'countrycodes' => get_option( 'lh_geocoding_countrycodes', 'au' ),
			'viewbox'      => get_option( 'lh_geocoding_viewbox', '' ),
			'bounded'      => get_option( 'lh_geocoding_bounded', '' ),
		] );
	}

	// -------------------------------------------------------------------------
	// xProfile field registration
	// -------------------------------------------------------------------------

	public function register_xprofile_fields() {
		if ( ! function_exists( 'bp_is_active' ) || ! bp_is_active( 'xprofile' ) ) {
			return;
		}

		// Only run once per site on admin requests or profile saves to avoid
		// running on every page load.
		if ( ! is_admin() && ! bp_is_user_profile_edit() ) {
			return;
		}

		$this->maybe_create_xprofile_group_and_fields();
	}

	private function maybe_create_xprofile_group_and_fields() {
		// Find or create the Address group.
		$groups = bp_xprofile_get_groups( [ 'fetch_fields' => false ] );
		$group_id = null;

		foreach ( $groups as $group ) {
			if ( $group->name === self::XPROFILE_GROUP ) {
				$group_id = $group->id;
				break;
			}
		}

		if ( ! $group_id ) {
			$group_id = xprofile_insert_field_group( [
				'name'        => self::XPROFILE_GROUP,
				'description' => __( 'Member address details.', 'lh-geocoding' ),
			] );
		}

		if ( ! $group_id ) {
			return;
		}

		// Fields to register in order.
		$fields = [
			self::XPROFILE_ADDRESS  => 'textbox',
			self::XPROFILE_STREET   => 'textbox',
			self::XPROFILE_SUBURB   => 'textbox',
			self::XPROFILE_STATE    => 'textbox',
			self::XPROFILE_POSTCODE => 'textbox',
			self::XPROFILE_COUNTRY  => 'textbox',
		];

		foreach ( $fields as $name => $type ) {
			if ( ! xprofile_get_field_id_from_name( $name ) ) {
				xprofile_insert_field( [
					'field_group_id' => $group_id,
					'name'           => $name,
					'type'           => $type,
					'is_required'    => false,
				] );
			}
		}
	}

	// -------------------------------------------------------------------------
	// Sync coordinates to network user meta on profile save
	// -------------------------------------------------------------------------

	public function sync_coordinates_to_usermeta( $user_id, $posted_field_ids, $errors ) {

		// We store lat/lng in the hidden xProfile fields; read them back
		// and mirror to network-level user meta for cross-site querying.

		$lat_field_id = xprofile_get_field_id_from_name( 'lh_geo_lat' );
		$lng_field_id = xprofile_get_field_id_from_name( 'lh_geo_lng' );

		// Fall back to reading from user meta if set by JS directly.
		$lat     = get_user_meta( $user_id, self::META_LAT, true );
		$lng     = get_user_meta( $user_id, self::META_LNG, true );
		$display = get_user_meta( $user_id, self::META_DISPLAY, true );

		if ( $lat && $lng ) {
			// Store on main site's usermeta for network-wide access.
			switch_to_blog( get_main_site_id() );
			update_user_meta( $user_id, self::META_LAT,     (float) $lat );
			update_user_meta( $user_id, self::META_LNG,     (float) $lng );
			update_user_meta( $user_id, self::META_DISPLAY, sanitize_text_field( $display ) );
			restore_current_blog();
		}
	}

	// -------------------------------------------------------------------------
	// JS / CSS
	// -------------------------------------------------------------------------

	public function enqueue_scripts() {
		if ( ! bp_is_user_profile_edit() ) {
			return;
		}

		wp_enqueue_script(
			'lh-geocoding',
			plugin_dir_url( __FILE__ ) . 'assets/lh-geocoding.js',
			[ 'jquery' ],
			self::VERSION,
			true
		);

		wp_localize_script( 'lh-geocoding', 'lhGeocodingSettings', [
			'endpoint' => rest_url( 'lh-geocoding/v1/search' ),
			'nonce'    => wp_create_nonce( 'wp_rest' ),
			'fields'   => [
				'lookup'   => self::XPROFILE_ADDRESS,
				'street'   => self::XPROFILE_STREET,
				'suburb'   => self::XPROFILE_SUBURB,
				'state'    => self::XPROFILE_STATE,
				'postcode' => self::XPROFILE_POSTCODE,
				'country'  => self::XPROFILE_COUNTRY,
			],
			'metaKeys' => [
				'lat'     => self::META_LAT,
				'lng'     => self::META_LNG,
				'display' => self::META_DISPLAY,
			],
			'i18n' => [
				'searching'  => __( 'Searching…', 'lh-geocoding' ),
				'no_results' => __( 'No addresses found.', 'lh-geocoding' ),
				'error'      => __( 'Address lookup failed.', 'lh-geocoding' ),
			],
		] );

		wp_enqueue_style(
			'lh-geocoding',
			plugin_dir_url( __FILE__ ) . 'assets/lh-geocoding.css',
			[],
			self::VERSION
		);
	}
}

endif; // class_exists

LH_Geocoding::get_instance();
