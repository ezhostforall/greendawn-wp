<?php
/** Exact editorial migrations, checked only in the disposable fixture. */
use Greendawn_Core\Modules\Editorial_Routes;
use Greendawn_Core\Modules\Guides;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || 'local' !== wp_get_environment_type() || 'http://localhost:8080' !== home_url() ) { return; }
function greendawn_routes_check( $condition, $message ) { if ( ! $condition ) { throw new RuntimeException( $message ); } }
wp_set_current_user( get_user_by( 'login', 'admin' )->ID );
$insights = get_page_by_path( 'insights' );
$insights_id = $insights ? $insights->ID : wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Insights', 'post_name' => 'insights' ) );
update_option( 'greendawn_test_insights_page', $insights_id, false );
$native_ids = array();
foreach ( array( 'template-guide-2' => 'guides', 'route-native-editorial' => 'editorial' ) as $slug => $category ) {
	$post = get_page_by_path( $slug, OBJECT, 'post' );
	$id = $post ? $post->ID : wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Retained native ' . $category . ' article', 'post_name' => $slug, 'post_date' => '2010-01-01 12:00:00', 'post_content' => '<p>Retained native blog content.</p>' ) );
	wp_set_post_terms( $id, array( get_category_by_slug( $category )->term_id ), 'category' );
	$native_ids[] = $id;
}
update_option( 'greendawn_test_native_route_posts', $native_ids, false );
$before = get_option( 'page_for_posts' ); $query = $GLOBALS['wp_query'];
try {
	$routes = new Editorial_Routes();
	$GLOBALS['wp_query'] = new WP_Query(); $GLOBALS['wp_query']->set_404();
	update_option( 'page_for_posts', $insights_id );
	greendawn_routes_check( home_url( '/insights/' ) === $routes->destination( 'blog' ), 'The old Posts index did not follow its assigned Page.' );
	greendawn_routes_check( home_url( '/insights/page/2/' ) === $routes->destination( 'blog/page/2' ), 'Old index pagination did not follow its assigned Page.' );
	greendawn_routes_check( '' === $routes->destination( 'blog/not-an-index-page' ) && '' === $routes->destination( 'editorial/route-native-editorial' ), 'A broad editorial redirect was introduced.' );
	greendawn_routes_check( home_url( '/guidance/template-guide-1/' ) === $routes->destination( 'guides/template-guide-1' ), 'An exact public Guide alias did not resolve.' );
	foreach ( array( 'guides', 'guides/page/2', 'guides/template-guide-13', 'guides/template-guide-14', 'guides/template-guide-15', 'guides/no-such-guide' ) as $path ) {
		greendawn_routes_check( '' === $routes->destination( $path ), 'A category, missing or hidden Guide was redirected: ' . $path );
	}
	$GLOBALS['wp_query'] = new WP_Query();
	greendawn_routes_check( '' === $routes->destination( 'guides/template-guide-2' ) && '' === $routes->destination( 'blog' ), 'An existing native route lost priority.' );
	greendawn_routes_check( 'guidance' === get_post_type_object( Guides::TYPE )->rewrite['slug'], 'CPT namespace still conflicts with Guides blog posts.' );
	update_option( 'greendawn_core_guides_rewrite_version', '1', false );
	$flushes = 0; $count = static function () use ( &$flushes ) { ++$flushes; };
	add_action( 'generate_rewrite_rules', $count );
	( new Guides() )->refresh_rewrites(); ( new Guides() )->refresh_rewrites();
	remove_action( 'generate_rewrite_rules', $count );
	greendawn_routes_check( 1 === $flushes && Guides::REWRITES === get_option( 'greendawn_core_guides_rewrite_version' ), 'Rewrite upgrade was absent or repeated.' );
} finally {
	$GLOBALS['wp_query'] = $query; update_option( 'page_for_posts', $before );
}
WP_CLI::success( 'Exact editorial routes and one-time rewrite migration verified.' );
