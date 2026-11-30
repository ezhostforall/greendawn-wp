<?php
/** Disposable MU fixture: optional SEO/editor plugins are enabled per browser context. */
if ( ! defined( 'ABSPATH' ) || 'local' !== wp_get_environment_type() || 'http://localhost:8080' !== home_url() ) { return; }
add_filter( 'option_active_plugins', static function ( $plugins ) {
	if ( '1' === ( $_COOKIE['gd_test_rankmath'] ?? '' ) ) { $plugins[] = 'seo-by-rank-math/rank-math.php'; }
	if ( '1' === ( $_COOKIE['gd_test_scf'] ?? '' ) ) { $plugins[] = 'secure-custom-fields/secure-custom-fields.php'; }
	return array_values( array_unique( $plugins ) );
} );

// A read-only redirect scenario exercises the real Core redirect without persistent mutations.
add_filter( 'pre_option_greendawn_core_guides_redirects', static function ( $value ) {
	if ( '1' !== ( $_COOKIE['gd_test_import_redirect'] ?? '' ) ) { return $value; }
	$record = get_page_by_path( 'template-guide-1', OBJECT, 'gdguide' );
	return $record ? array( '/legacy-import-guide/' => array( 'id' => $record->ID, 'batch' => 'disposable' ) ) : $value;
} );
