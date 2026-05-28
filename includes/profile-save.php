<?php
/**
 * LH Geocoding — profile save handler
 *
 * Processes the hidden lh_geo[] inputs posted with the xProfile edit form
 * and writes lat/lng/display to user meta before xprofile_updated_profile fires.
 *
 * Loaded by the main plugin file via:
 *   require_once __DIR__ . '/includes/profile-save.php';
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fires early in the BuddyPress profile save flow, before xprofile_updated_profile.
 * bp_core_save_profile_fields runs at bp_actions priority 1.
 */
add_action( 'bp_actions', 'lh_geocoding_handle_profile_save', 5 );

function lh_geocoding_handle_profile_save() {
	if ( ! bp_is_user_profile_edit() ) {
		return;
	}

	if ( empty( $_POST['lh_geo'] ) || ! is_array( $_POST['lh_geo'] ) ) {
		return;
	}

	$user_id = bp_displayed_user_id();

	if ( ! $user_id || ! current_user_can( 'edit_user', $user_id ) ) {
		return;
	}

	$geo = wp_unslash( $_POST['lh_geo'] );

	$lat     = isset( $geo[ LH_Geocoding::META_LAT ] )     ? (float) $geo[ LH_Geocoding::META_LAT ]                       : null;
	$lng     = isset( $geo[ LH_Geocoding::META_LNG ] )     ? (float) $geo[ LH_Geocoding::META_LNG ]                       : null;
	$display = isset( $geo[ LH_Geocoding::META_DISPLAY ] ) ? sanitize_text_field( $geo[ LH_Geocoding::META_DISPLAY ] ) : '';

	if ( $lat && $lng ) {
		// Write to current site's user meta — xprofile_updated_profile will
		// mirror to network (main site) user meta.
		update_user_meta( $user_id, LH_Geocoding::META_LAT,     $lat );
		update_user_meta( $user_id, LH_Geocoding::META_LNG,     $lng );
		update_user_meta( $user_id, LH_Geocoding::META_DISPLAY, $display );
	}
}
