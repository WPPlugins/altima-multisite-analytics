<?php
/**
 * Site registry: which GA4 properties appear on the dashboard, their labels,
 * client groups and website URLs, plus each user's own pinned/hidden list.
 *
 * @package AltimaMultisiteAnalytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * All known properties (real or demo), keyed by property id.
 *
 * @return array
 */
function altmsa_all_sites() {
	if ( altmsa_is_demo() ) {
		return altmsa_demo_sites();
	}
	$sites = get_option( 'altmsa_sites', array() );
	return is_array( $sites ) ? $sites : array();
}

/**
 * Save the registry.
 *
 * @param array $sites Keyed by property id.
 */
function altmsa_save_sites( $sites ) {
	update_option( 'altmsa_sites', $sites, false );
}

/**
 * One site by property id, or null.
 *
 * @param string $id Property id.
 * @return array|null
 */
function altmsa_get_site( $id ) {
	$sites = altmsa_all_sites();
	$id    = preg_replace( '/\D/', '', (string) $id );
	return isset( $sites[ $id ] ) ? $sites[ $id ] : null;
}

/**
 * Display name: custom label, else the GA property name.
 *
 * @param array $site Site.
 * @return string
 */
function altmsa_site_name( $site ) {
	return '' !== (string) ( $site['label'] ?? '' ) ? $site['label'] : (string) ( $site['name'] ?? '' );
}

/**
 * Pull the property list from Google and merge it with saved choices.
 * New properties start enabled when there are 25 or fewer in total, so a
 * small agency sees everything immediately; large accounts choose.
 *
 * @return int|WP_Error Number of properties found.
 */
function altmsa_sync_properties() {
	$found = altmsa_google_list_properties();
	if ( is_wp_error( $found ) ) {
		return $found;
	}

	$sites     = altmsa_all_sites();
	$auto_on   = count( $found ) <= 25;
	$seen      = array();

	foreach ( $found as $prop ) {
		$id          = $prop['id'];
		$seen[ $id ] = true;
		$existing    = isset( $sites[ $id ] ) ? $sites[ $id ] : array();

		$sites[ $id ] = array_merge(
			array(
				'enabled' => $auto_on ? 1 : 0,
				'label'   => '',
				'group'   => '',
				'url'     => '',
				'added'   => time(),
			),
			$existing,
			array(
				'id'           => $id,
				'name'         => $prop['name'],
				'account'      => $prop['account'],
				'account_name' => $prop['account_name'],
				'missing'      => 0,
			)
		);

		if ( '' === $sites[ $id ]['url'] ) {
			$sites[ $id ]['url'] = altmsa_google_property_url( $id );
		}
	}

	// Keep settings for properties that disappeared, but flag them.
	foreach ( $sites as $id => $site ) {
		if ( ! isset( $seen[ $id ] ) ) {
			$sites[ $id ]['missing'] = 1;
		}
	}

	uasort(
		$sites,
		static function ( $a, $b ) {
			return strcasecmp( altmsa_site_name( $a ), altmsa_site_name( $b ) );
		}
	);

	altmsa_save_sites( $sites );
	update_option( 'altmsa_last_sync', time(), false );

	// Match Search Console properties too (best effort; never blocks the sync).
	altmsa_gsc_sync();

	return count( $found );
}

/**
 * Sites enabled by the admin.
 *
 * @return array
 */
function altmsa_enabled_sites() {
	return array_filter(
		altmsa_all_sites(),
		static function ( $s ) {
			return ! empty( $s['enabled'] ) && empty( $s['missing'] );
		}
	);
}

/**
 * Client groups in use, for the filter.
 *
 * @return string[]
 */
function altmsa_site_groups() {
	$groups = array();
	foreach ( altmsa_enabled_sites() as $site ) {
		if ( '' !== (string) ( $site['group'] ?? '' ) ) {
			$groups[ $site['group'] ] = true;
		}
	}
	$groups = array_keys( $groups );
	natcasesort( $groups );
	return array_values( $groups );
}

/* -------------------------------------------------------------------------
 * Per-user preferences
 * ---------------------------------------------------------------------- */

/**
 * The current user's pinned and hidden sites.
 *
 * @param int $user_id User id (0 = current).
 * @return array { pinned: string[], hidden: string[] }
 */
function altmsa_user_prefs( $user_id = 0 ) {
	$user_id = $user_id ? $user_id : get_current_user_id();
	$prefs   = get_user_meta( $user_id, 'altmsa_prefs', true );
	$prefs   = is_array( $prefs ) ? $prefs : array();

	return array(
		'pinned' => array_values( array_map( 'strval', (array) ( $prefs['pinned'] ?? array() ) ) ),
		'hidden' => array_values( array_map( 'strval', (array) ( $prefs['hidden'] ?? array() ) ) ),
	);
}

/**
 * Save the current user's preferences, keeping only real enabled site ids.
 *
 * @param array $prefs { pinned, hidden }.
 * @return array Saved prefs.
 */
function altmsa_save_user_prefs( $prefs ) {
	$valid = array_map( 'strval', array_keys( altmsa_enabled_sites() ) );
	$clean = array();

	foreach ( array( 'pinned', 'hidden' ) as $key ) {
		$ids           = array_map( 'strval', (array) ( $prefs[ $key ] ?? array() ) );
		$clean[ $key ] = array_values( array_unique( array_intersect( $ids, $valid ) ) );
	}

	update_user_meta( get_current_user_id(), 'altmsa_prefs', $clean );
	return $clean;
}

/**
 * Sites this user sees on the dashboard, pinned first, in a public shape.
 *
 * @return array List of { id, name, url, group, account_name, pinned, hidden }.
 */
function altmsa_sites_for_user() {
	$prefs = altmsa_user_prefs();
	$out   = array();

	foreach ( altmsa_enabled_sites() as $id => $site ) {
		$out[] = array(
			'id'      => (string) $id,
			'name'    => altmsa_site_name( $site ),
			'gaName'  => (string) ( $site['name'] ?? '' ),
			'url'     => (string) ( $site['url'] ?? '' ),
			'group'   => (string) ( $site['group'] ?? '' ),
			'account' => (string) ( $site['account_name'] ?? '' ),
			'gsc'     => (string) ( $site['gsc'] ?? '' ),
			'pinned'  => in_array( (string) $id, $prefs['pinned'], true ),
			'hidden'  => in_array( (string) $id, $prefs['hidden'], true ),
		);
	}

	usort(
		$out,
		static function ( $a, $b ) {
			if ( $a['pinned'] !== $b['pinned'] ) {
				return $a['pinned'] ? -1 : 1;
			}
			return strcasecmp( $a['name'], $b['name'] );
		}
	);

	return $out;
}
