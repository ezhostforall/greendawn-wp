<?php
/** Disposable MU fixture: optional SEO/editor plugins are enabled per browser context. */
if ( ! defined( 'ABSPATH' ) || 'local' !== wp_get_environment_type() || 'http://localhost:8080' !== home_url() ) { return; }
add_filter( 'option_active_plugins', static function ( $plugins ) {
	if ( '1' === ( $_COOKIE['gd_test_rankmath'] ?? '' ) ) { $plugins[] = 'seo-by-rank-math/rank-math.php'; }
	if ( '1' === ( $_COOKIE['gd_test_scf'] ?? '' ) ) { $plugins[] = 'secure-custom-fields/secure-custom-fields.php'; }
	return array_values( array_unique( $plugins ) );
} );
