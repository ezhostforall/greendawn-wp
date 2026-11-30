<?php
/** Plugin Name: Disposable editorial route scenarios */
if ( ! defined( 'ABSPATH' ) || 'local' !== wp_get_environment_type() || 'http://localhost:8080' !== home_url() ) { return; }

// Per-context options exercise a renamed Posts page without racing other tests.
add_filter( 'pre_option_page_for_posts', static function ( $value ) {
	return isset( $_COOKIE['gd_test_insights'] ) ? (int) get_option( 'greendawn_test_insights_page' ) : $value;
} );
add_filter( 'posts_results', static function ( $posts ) {
	// The renamed scenario has no remaining Page at the former index slug.
	return isset( $_COOKIE['gd_test_insights'] ) ? array_values( array_filter( $posts, static fn( $post ) => 'page' !== $post->post_type || 'blog' !== $post->post_name ) ) : $posts;
} );
add_action( 'pre_get_posts', static function ( $query ) {
	if ( ! is_admin() && ! isset( $_COOKIE['gd_test_category_routes'] ) ) {
		$query->set( 'post__not_in', array_merge( (array) $query->get( 'post__not_in' ), get_option( 'greendawn_test_native_route_posts', array() ) ) );
	}
} );
add_filter( 'pre_option_permalink_structure', static function ( $value ) {
	return isset( $_COOKIE['gd_test_category_routes'] ) ? '/%category%/%postname%/' : $value;
} );
add_filter( 'pre_option_rewrite_rules', static function ( $value ) {
	if ( ! isset( $_COOKIE['gd_test_category_routes'] ) ) { return $value; }
	$GLOBALS['wp_rewrite']->matches = 'matches';
	// Reproduce category-based posts and stripped category archives, keeping the
	// real CPT rule order so the former /guides/ collision fails this scenario.
	return array(
		'guides/?$' => 'index.php?category_name=guides',
		'guides/page/([0-9]+)/?$' => 'index.php?category_name=guides&paged=$matches[1]',
		'editorial/?$' => 'index.php?category_name=editorial',
	) + $GLOBALS['wp_rewrite']->rewrite_rules();
} );
add_filter( 'category_link', static function ( $url, $id ) {
	return isset( $_COOKIE['gd_test_category_routes'] ) ? home_url( '/' . get_term( $id )->slug . '/' ) : $url;
}, 10, 2 );
