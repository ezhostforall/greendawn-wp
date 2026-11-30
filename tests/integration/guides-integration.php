<?php
/** Integration assertions for optional SEO, existing selectors and disclosure boundaries. */
use Greendawn_Core\Modules\Guide_Content;
use Greendawn_Core\Modules\Guide_Integration;
use Greendawn_Core\Modules\Guides;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || 'local' !== wp_get_environment_type() || 'http://localhost:8080' !== home_url() ) { return; }
function greendawn_integration_check( $condition, $message ) { if ( ! $condition ) { WP_CLI::error( $message ); } }
function greendawn_integration_query( $id ) {
	global $wp_query, $post;
	$wp_query = new WP_Query( array( 'p' => $id, 'post_type' => get_post_type( $id ) ) );
	$post = get_post( $id ); setup_postdata( $post );
}
$fixture = get_option( 'greendawn_templates_fixture' );
$adapter = new Guide_Integration();
wp_set_current_user( get_user_by( 'login', 'admin' )->ID );
foreach ( array( 'about', 'workplace', 'fleet', 'public', 'aftercare' ) as $module ) {
	$field = acf_get_field( 'field_greendawn_' . $module . '_posts' );
	greendawn_integration_check( array( 'post', Guides::TYPE ) === $field['post_type'] && in_array( 'post_type', $field['filters'], true ), 'Mixed article selector missing: ' . $module );
}
$native = get_page_by_path( 'integration-native-article', OBJECT, 'post' );
$native_id = $native ? $native->ID : wp_insert_post( array( 'post_type' => 'post', 'post_name' => 'integration-native-article', 'post_title' => 'Integration native article', 'post_status' => 'publish' ) );
// Keep this unrelated curation record behind the existing blog pagination fixtures.
wp_update_post( array( 'ID' => $native_id, 'post_date' => '2000-01-01 00:00:00', 'post_date_gmt' => '2000-01-01 00:00:00' ) );
$selected = array( $fixture['guides'][3], $native_id, $fixture['guides'][13], $fixture['guides'][14], $fixture['guides'][15], $fixture['guides'][1] );
greendawn_integration_check( array( $fixture['guides'][3], $native_id, $fixture['guides'][1] ) === wp_list_pluck( greendawn_page_records( $selected, array( 'post', Guides::TYPE ) ), 'ID' ), 'Public mixed records must retain order without hidden records.' );
greendawn_integration_check( array() === greendawn_page_records( array(), array( 'post', Guides::TYPE ) ), 'Saved blank selection must remain empty.' );
$page = get_page_by_path( 'integration-mixed-articles' );
$page_id = $page ? $page->ID : wp_insert_post( array( 'post_type' => 'page', 'post_name' => 'integration-mixed-articles', 'post_title' => 'Integration mixed articles', 'post_status' => 'publish' ) );
update_post_meta( $page_id, '_wp_page_template', 'templates/greendawn-about.php' );
update_post_meta( $page_id, 'greendawn_about_posts', $selected );
update_post_meta( $page_id, 'greendawn_about_team_members', array() );

// Approved legacy slugs also resolve when content has migrated into the new CPT.
$migrated = wp_insert_post( array( 'post_type' => Guides::TYPE, 'post_status' => 'draft', 'post_name' => 'ev-charger-earthing', 'post_title' => 'Temporary migrated guide' ) );
wp_set_object_terms( $migrated, array( $fixture['topics']['template-power'] ), Guides::TAXONOMY );
Guide_Content::write( $migrated, Guide_Content::read( $fixture['guides'][1] ) );
wp_update_post( array( 'ID' => $migrated, 'post_status' => 'publish' ) );
$unset_page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Temporary unset selectors' ) );
foreach ( array( 'About', 'Workplace', 'Fleet', 'Public_Charging', 'Aftercare' ) as $class ) {
	$class = '\\Greendawn_Core\\Modules\\Greendawn_' . $class;
	$module = new $class(); $field = $module->fields()['posts'];
	greendawn_integration_check( in_array( $migrated, $module->load_default( null, $unset_page, $field ), true ), 'Migrated Guide missing from unsaved defaults: ' . $class );
	update_post_meta( $unset_page, $field['name'], array() );
	greendawn_integration_check( array() === $module->load_default( array(), $unset_page, $field ), 'Saved blank restored default articles: ' . $class );
}
wp_delete_post( $migrated, true ); wp_delete_post( $unset_page, true );

$base_graph = array(
	'publisher' => array( '@type' => 'Organization', '@id' => home_url( '/#existing-publisher' ), 'name' => 'Greendawn', 'logo' => array( '@id' => 'retained-logo' ) ),
	'WebSite' => array( '@type' => 'WebSite', '@id' => home_url( '/#website' ) ),
	'WebPage' => array( '@type' => 'WebPage', '@id' => 'https://example.test/canonical/#webpage', 'url' => 'https://example.test/canonical/' ),
	'ProfilePage' => array( '@type' => 'Person', '@id' => home_url( '/author/admin/' ), 'name' => 'Private editor' ),
	'richSnippet' => array( '@type' => 'BlogPosting' ),
);
foreach ( array( $fixture['guides'][1] => 'Article', $fixture['pages']['guides'] => 'CollectionPage', $fixture['pages']['template-region'] => 'Service' ) as $id => $type ) {
	greendawn_integration_query( $id );
	$graph = $adapter->schema( $base_graph );
	$encoded = wp_json_encode( $graph );
	greendawn_integration_check( $graph['publisher']['logo']['@id'] === 'retained-logo' && ! str_contains( $encoded, 'Private editor' ) && ! isset( $graph['richSnippet'] ), 'Schema must reuse publisher and remove personal/duplicate primary entities.' );
	if ( 'Article' === $type ) {
		greendawn_integration_check( $graph['greendawnGuide']['author']['name'] === Guide_Content::AUTHOR && $graph['greendawnGuide']['author']['@id'] === $base_graph['publisher']['@id'], 'Guide requires the corporate author reference.' );
		greendawn_integration_check( ! isset( $graph['WebPage']['lastReviewed'] ) && get_post_time( DATE_W3C, true, $id ) === $graph['greendawnGuide']['datePublished'], 'Review dates must not be invented.' );
		greendawn_integration_check( $graph['greendawnGuide']['@id'] === 'https://example.test/canonical/#article' && $graph['greendawnGuide']['citation'] === array( 'https://www.gov.uk/' ), 'Canonical/source references lost.' );
	} elseif ( 'Service' === $type ) {
		greendawn_integration_check( 'Midlands' === $graph['greendawnService']['areaServed']['name'] && ! str_contains( $encoded, 'address' ) && ! str_contains( $encoded, 'Offer' ), 'Coverage must not imply an office or pricing.' );
	} else { greendawn_integration_check( 'CollectionPage' === $graph['WebPage']['@type'], 'Hub schema type incorrect.' ); }
	greendawn_integration_check( 'Manual description' === $adapter->description( 'Manual description' ), 'Explicit SEO description overridden.' );
	update_post_meta( $id, 'rank_math_rich_snippet', 'off' );
	greendawn_integration_check( $base_graph === $adapter->schema( $base_graph ) && false === $adapter->global_entities( false ), 'Explicit schema disable must be honoured.' );
	delete_post_meta( $id, 'rank_math_rich_snippet' );
}
foreach ( array( 13, 14, 15 ) as $index ) { greendawn_integration_check( false === $adapter->sitemap_entry( array( 'loc' => 'hidden' ), 'post', get_post( $fixture['guides'][ $index ] ) ), 'Non-public Guide exposed in sitemap.' ); }

greendawn_integration_query( $fixture['pages']['guides'] );
$_GET['guide_topic'] = 'template-power';
greendawn_integration_check( array( 'index' => 'noindex', 'follow' => 'nofollow' ) === $adapter->robots( array( 'index' => 'noindex', 'follow' => 'nofollow' ) ), 'Staging/editor restrictions were weakened.' );
greendawn_integration_check( get_permalink( $fixture['pages']['guides'] ) === $adapter->canonical( 'query-state' ), 'Filtered hub canonical incorrect.' );
update_post_meta( $fixture['pages']['guides'], 'rank_math_canonical_url', 'https://example.test/manual/' );
greendawn_integration_check( 'https://example.test/manual/' === $adapter->canonical( 'https://example.test/manual/' ), 'Explicit canonical overridden.' );
delete_post_meta( $fixture['pages']['guides'], 'rank_math_canonical_url' );
unset( $_GET['guide_topic'] );

// Real-plugin browser fixtures use one genuine review date and explicit SEO overrides.
Guide_Content::write( $fixture['guides'][2], array( 'reviewed_on' => '20261001' ) );
update_post_meta( $fixture['guides'][2], 'rank_math_description', 'Manually written integration description.' );
update_post_meta( $fixture['guides'][2], 'rank_math_canonical_url', home_url( '/guidance/manual-canonical/' ) );
update_post_meta( $fixture['guides'][2], 'rank_math_facebook_image', wp_get_attachment_url( $fixture['image'] ) );
update_post_meta( $fixture['guides'][2], 'rank_math_facebook_image_id', $fixture['image'] );
update_option( 'rank_math_registration_skip', true );
update_option( 'rank_math_modules', array( 'acf', 'rich-snippet', 'sitemap' ) );
$general = get_option( 'rank-math-options-general', array() ); $general['breadcrumbs'] = 'on'; update_option( 'rank-math-options-general', $general );
$titles = get_option( 'rank-math-options-titles', array() ); $titles['knowledgegraph_type'] = 'company'; $titles['knowledgegraph_name'] = Guide_Content::AUTHOR; $titles['twitter_author_names'] = 'greendawn-test'; $titles['facebook_author_urls'] = 'https://www.facebook.com/greendawn-test/'; update_option( 'rank-math-options-titles', $titles );
update_user_meta( get_current_user_id(), 'twitter', 'personal-editor-test' );
update_user_meta( get_current_user_id(), 'facebook', 'https://www.facebook.com/personal-editor-test/' );
WP_CLI::success( 'Guide SEO, public selectors and metadata boundaries verified.' );
