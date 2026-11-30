<?php
/** Real WXR import lifecycle; restricted to the disposable WordPress fixture. */
use Greendawn_Core\Modules\Guide_Content;
use Greendawn_Core\Modules\Guide_Import;
use Greendawn_Core\Modules\Guide_Import_Package;
use Greendawn_Core\Modules\Guides;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || 'local' !== wp_get_environment_type() || 'http://localhost:8080' !== home_url() ) { return; }
function greendawn_import_check( $condition, $message ) { if ( ! $condition ) { throw new RuntimeException( $message ); } }
function greendawn_import_native( string $file ): void {
	if ( ! class_exists( 'WP_Import' ) ) {
		if ( ! defined( 'WP_LOAD_IMPORTERS' ) ) { define( 'WP_LOAD_IMPORTERS', true ); }
		require_once ABSPATH . 'wp-admin/includes/import.php'; require_once ABSPATH . 'wp-admin/includes/class-wp-importer.php';
		$directory = WP_PLUGIN_DIR . '/wordpress-importer/';
		require_once $directory . 'compat.php'; require_once $directory . 'php-toolkit/load.php'; require_once $directory . 'parsers/class-wxr-parser.php';
		foreach ( glob( $directory . 'parsers/class-wxr-parser-*.php' ) as $parser ) { require_once $parser; }
		require_once $directory . 'class-wp-import.php';
	}
	$GLOBALS['wp_import'] = new WP_Import(); $GLOBALS['wp_import']->id = 0;
	$_POST['imported_authors'] = array( 'greendawn-content' ); $_POST['user_map'] = array( get_current_user_id() );
	ob_start();
	try { $GLOBALS['wp_import']->import( $file ); } finally { ob_end_clean(); unset( $_POST['imported_authors'], $_POST['user_map'] ); }
}
function greendawn_import_snapshot( int $id ): array {
	$meta = array();
	foreach ( get_post_meta( $id ) as $key => $values ) { if ( Guides::owned_key( $key ) || in_array( $key, array( '_wp_page_template', Guide_Import::KEY, Guide_Import::BASE ), true ) ) { $meta[ $key ] = array_map( 'maybe_unserialize', $values ); } }
	return array( 'post' => get_post( $id, ARRAY_A ), 'meta' => $meta, 'topics' => wp_get_object_terms( $id, Guides::TAXONOMY, array( 'fields' => 'ids' ) ) );
}
function greendawn_import_restore_fixture( int $id, array $snapshot ): void {
	wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) );
	foreach ( array_keys( get_post_meta( $id ) ) as $key ) { if ( Guides::owned_key( $key ) || in_array( $key, array( '_wp_page_template', Guide_Import::KEY, Guide_Import::BASE ), true ) ) { delete_post_meta( $id, $key ); } }
	foreach ( $snapshot['meta'] as $key => $values ) { foreach ( $values as $value ) { add_post_meta( $id, $key, wp_slash( $value ) ); } }
	wp_set_object_terms( $id, $snapshot['topics'], Guides::TAXONOMY );
	wp_update_post( wp_slash( $snapshot['post'] ) );
	if ( function_exists( 'acf_flush_value_cache' ) ) { foreach ( \Greendawn_Core\Modules\Guide_Fields::fields( Guide_Content::kind( $id ) ) as $field ) { acf_flush_value_cache( $id, $field['name'] ); } }
	Guides::commit( $id );
}
function greendawn_import_changed_xml( string $xml, string $key, callable $change ): string {
	$document = new DOMDocument(); $document->loadXML( $xml, LIBXML_NONET );
	$xpath = new DOMXPath( $document ); $xpath->registerNamespace( 'wp', 'http://wordpress.org/export/1.2/' );
	foreach ( $xpath->query( '//wp:postmeta[wp:meta_key="_greendawn_guides_payload"]/wp:meta_value' ) as $node ) {
		$data = json_decode( $node->textContent, true );
		if ( $data['key'] === $key ) { $data = $change( $data ); while ( $node->firstChild ) { $node->removeChild( $node->firstChild ); } $node->appendChild( $document->createCDATASection( wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) ); }
	}
	return $document->saveXML();
}
$directory = is_dir( dirname( __DIR__, 2 ) . '/content/guides/import' ) ? dirname( __DIR__, 2 ) . '/content/guides/import' : '/tmp/greendawn-guides/import';
$pilot_path = $directory . '/Greendawn_Guides_Pilot.xml'; $full_path = $directory . '/Greendawn_Guides_Content.xml';
$pilot_xml = file_get_contents( $pilot_path ); $full_xml = file_get_contents( $full_path );
$admin = get_user_by( 'login', 'admin' )->ID; wp_set_current_user( $admin );
$engine = Guide_Import::instance(); $cleanup = array(); $batch_ids = array(); $temporary_files = array();
$index_before = get_option( 'greendawn_core_guide_import_batches', array() );
$hub = get_page_by_path( 'guidance' )->ID; $hub_before = greendawn_import_snapshot( $hub );
$redirects_before = get_option( 'greendawn_core_guides_redirects', array() );
try {
	set_error_handler( static function ( $severity, $message, $file, $line ) { if ( error_reporting() & $severity ) { throw new ErrorException( $message, 0, $severity, $file, $line ); } return false; } );
	$pilot = Guide_Import_Package::parse( $pilot_xml ); $full = Guide_Import_Package::parse( $full_xml );
	greendawn_import_check( ! is_wp_error( $pilot ) && 6 === count( $pilot['records'] ) && ! is_wp_error( $full ) && 20 === count( $full['records'] ), 'Pilot/full package counts or parsing failed.' );
	greendawn_import_check( is_wp_error( Guide_Import_Package::parse( '<!DOCTYPE rss [<!ENTITY x SYSTEM "file:///etc/passwd">]><rss>&x;</rss>' ) ), 'External XML entity accepted.' );
	foreach ( array(
		static function ( $data ) { $data['schema'] = '999'; return $data; },
		static function ( $data ) { $data['path'] = '/guides/can-my-building-handle-ev-charging/'; return $data; },
		static function ( $data ) { $data['fields']['sections'][0]['unknown_row_key'] = 'bad'; return $data; },
		static function ( $data ) { $data['fields']['image'] = 1; return $data; },
		static function ( $data ) { $data['key'] = array( 'not-text' ); return $data; },
	) as $change ) { greendawn_import_check( is_wp_error( Guide_Import_Package::parse( greendawn_import_changed_xml( $pilot_xml, 'guide:G03', $change ) ) ), 'Unsupported portable data was accepted.' ); }
	wp_set_current_user( 0 ); greendawn_import_check( is_wp_error( $engine->prepare( $pilot ) ), 'Anonymous preflight accepted.' ); wp_set_current_user( $admin );
	// The same native importer must keep unmarked imports and their metadata intact.
	$ordinary_xml = '<?xml version="1.0"?><rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:content="http://purl.org/rss/1.0/modules/content/"><channel><title>Unrelated import</title><wp:wxr_version>1.2</wp:wxr_version><item><title>PR5 ordinary import</title><dc:creator>greendawn-content</dc:creator><content:encoded>Ordinary body.</content:encoded><wp:post_id>88700</wp:post_id><wp:post_name>pr5-ordinary-import</wp:post_name><wp:post_type>post</wp:post_type><wp:status>draft</wp:status><wp:postmeta><wp:meta_key>ordinary_import_meta</wp:meta_key><wp:meta_value>retained</wp:meta_value></wp:postmeta></item></channel></rss>';
	$ordinary_file = wp_tempnam( 'ordinary-import.xml' ); file_put_contents( $ordinary_file, $ordinary_xml ); $temporary_files[] = $ordinary_file;
	greendawn_import_native( $ordinary_file ); $ordinary = get_page_by_path( 'pr5-ordinary-import', OBJECT, 'post' );
	if ( $ordinary ) { $cleanup[] = $ordinary->ID; }
	greendawn_import_check( $ordinary && 'Ordinary body.' === $ordinary->post_content && 'retained' === get_post_meta( $ordinary->ID, 'ordinary_import_meta', true ), 'The scoped adapter changed an unrelated native import.' );
	$before_count = (int) wp_count_posts( Guides::TYPE )->draft;
	greendawn_import_native( $pilot_path );
	greendawn_import_check( $before_count === (int) wp_count_posts( Guides::TYPE )->draft, 'A marked import bypassed mandatory preflight.' );
	$region = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'pr5-existing-region', 'post_title' => 'Existing regional page', 'post_content' => 'Existing regional copy.' ) ); $cleanup[] = $region;
	$migration = wp_insert_post( wp_slash( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_name' => 'pr5-migration-source', 'post_title' => 'Existing migration article', 'post_content' => '<p>Original path \\ retained.</p>', 'post_date' => '2000-01-01 12:00:00', 'post_date_gmt' => '2000-01-01 12:00:00' ) ) ); $cleanup[] = $migration;
	update_post_meta( $migration, 'greendawn_unrelated_fixture', 'untouched' );
	$mapping = array( 'hub:guides' => $hub, 'region:R01' => $region, 'guide:G04' => $migration );
	$batch = $engine->prepare( $pilot, $mapping ); $batch_ids[] = $batch['id'];
	greendawn_import_check( 'prepared' === $batch['status'] && $batch['plan']['region:R01']['to'] === home_url( '/pr5-existing-region/' ), 'Preflight must preserve an explicitly mapped regional Page URL.' );
	greendawn_import_check( $hub_before === greendawn_import_snapshot( $hub ) && 'Existing regional copy.' === get_post_field( 'post_content', $region ), 'Preflight changed existing content.' );
	$interrupted = false;
	$interrupt_native = static function ( $id, $source, $native, $post ) use ( &$interrupted ) {
		$payload = Guide_Import_Package::payload( $post );
		if ( ! $interrupted && ! is_wp_error( $payload ) && 'guide:G02' === $payload['key'] ) { $interrupted = true; throw new RuntimeException( 'Deliberate native import interruption.' ); }
	};
	add_action( 'wp_import_insert_post', $interrupt_native, 20, 4 );
	try { greendawn_import_native( $pilot_path ); } catch ( RuntimeException $expected ) { greendawn_import_check( $interrupted, 'Unexpected native import failure.' ); }
	remove_action( 'wp_import_insert_post', $interrupt_native, 20 ); wp_suspend_cache_invalidation( false ); wp_defer_term_counting( false ); wp_defer_comment_counting( false );
	$partial = $engine->batch( $batch['id'] ); $cleanup = array_merge( $cleanup, array_values( $partial['created_ids'] ) );
	greendawn_import_check( 'importing' === $partial['status'] && ! empty( $partial['ids']['guide:G02'] ), 'Interrupted native import lost its recovery checkpoint.' );
	greendawn_import_native( $pilot_path ); $batch = $engine->batch( $batch['id'] );
	greendawn_import_check( $batch['ids']['guide:G02'] === $partial['ids']['guide:G02'], 'Resuming native import created a duplicate.' );
	$cleanup = array_merge( $cleanup, array_values( $batch['created_ids'] ) );
	greendawn_import_check( 'imported' === $batch['status'] && 'Existing regional copy.' === get_post_field( 'post_content', $region ), 'Native staging changed an existing published Page.' );
	foreach ( $batch['created_ids'] as $key => $id ) { greendawn_import_check( 'draft' === get_post_status( $id ) && $id !== $pilot['records'][ $key ]['source_id'], 'Native staging published a record or assumed a source ID.' ); }
	$batch = $engine->apply( $batch['id'] );
	greendawn_import_check( 'applied' === $batch['status'], 'Pilot finalisation failed: ' . wp_json_encode( $batch['errors'] ) );
	$g03 = $batch['ids']['guide:G03']; $g02 = $batch['ids']['guide:G02'];
	greendawn_import_check( 'draft' === get_post_status( $g03 ) && 'publish' === get_post_status( $region ) && Guide_Content::read( $g03 )['related'] === array( $g02 ), 'Draft references or original published status were lost.' );
	greendawn_import_check( true === Guide_Content::write( $g03, array( 'intro' => Guide_Content::read( $g03 )['intro'] ) ), 'Imported drafts with draft relationships cannot be edited.' );
	greendawn_import_check( '' === Guide_Content::read( $g03 )['reviewed_on'] && '' === get_post_field( 'post_content', $g03 ) && wp_attachment_is_image( Guide_Content::read( $g03 )['image'] ), 'Review date, native body or local image contract failed.' );
	$batch = $engine->apply( $batch['id'], true );
	greendawn_import_check( 'applied' === $batch['status'] && 'publish' === get_post_status( $g03 ) && 'publish' === get_post_status( $g02 ), 'Pilot publication failed.' );
	$pilot_ids = $batch['ids'];
	$repeat = $engine->prepare( $pilot, $mapping ); $batch_ids[] = $repeat['id']; greendawn_import_native( $pilot_path );
	$repeat = $engine->apply( $repeat['id'], true );
	greendawn_import_check( 'applied' === $repeat['status'] && Guide_Import_Package::hash( $repeat['ids'] ) === Guide_Import_Package::hash( $pilot_ids ), 'Unchanged repeat import duplicated records or references.' );
	$full_batch = $engine->prepare( $full, $mapping, array( 'guide:G04' ) ); $batch_ids[] = $full_batch['id'];
	greendawn_import_check( 'prepared' === $full_batch['status'], 'Full preflight failed: ' . implode( ' ', $full_batch['errors'] ) );
	greendawn_import_native( $full_path ); $full_batch = $engine->batch( $full_batch['id'] ); $cleanup = array_merge( $cleanup, array_values( $full_batch['created_ids'] ) );
	greendawn_import_check( 'post' === get_post_type( $migration ) && 'Existing migration article' === get_the_title( $migration ), 'Native import applied a migration before finalisation.' );
	$full_batch = $engine->apply( $full_batch['id'], true );
	greendawn_import_check( 'applied' === $full_batch['status'], 'Full finalisation failed: ' . implode( ' ', $full_batch['errors'] ) );
	greendawn_import_check( $full_batch['ids']['guide:G03'] === $g03 && $full_batch['ids']['guide:G02'] === $g02 && $full_batch['ids']['guide:G04'] === $migration, 'Pilot/full import changed existing identities.' );
	greendawn_import_check( Guides::TYPE === get_post_type( $migration ) && '' === get_post_field( 'post_content', $migration ) && 'untouched' === get_post_meta( $migration, 'greendawn_unrelated_fixture', true ), 'Migration changed unrelated metadata or retained a duplicate body.' );
	$redirects = get_option( 'greendawn_core_guides_redirects' );
	greendawn_import_check( $redirects['/pr5-migration-source/']['id'] === $migration && home_url( '/pr5-existing-region/' ) === get_permalink( $region ), 'Direct migration redirect or regional URL preservation failed.' );
	foreach ( $full['records'] as $key => $record ) {
		if ( in_array( $record['kind'], array( 'guide', 'hub', 'region' ), true ) ) { $id = $full_batch['ids'][ $key ]; greendawn_import_check( 'publish' === get_post_status( $id ), 'Supported content did not publish: ' . $key ); }
	}
	$baseline_g03 = greendawn_import_snapshot( $g03 );
	$baseline_fields = Guide_Content::read( $g03 );
	greendawn_import_check( true === Guide_Content::write( $g03, array( 'intro' => 'An editor’s deliberately retained introduction.' ) ), 'Could not set the editorial conflict fixture.' );
	$unchanged = $engine->prepare( $full, $mapping, array( 'guide:G04' ) ); $batch_ids[] = $unchanged['id']; greendawn_import_native( $full_path );
	add_option( 'greendawn_core_guide_import_lock', array( 'batch' => $unchanged['id'], 'time' => time() ), '', false );
	greendawn_import_check( is_wp_error( $engine->apply( $unchanged['id'], true ) ), 'Concurrent finalisation bypassed the import lock.' );
	delete_option( 'greendawn_core_guide_import_lock' );
	$unchanged = $engine->apply( $unchanged['id'], true );
	greendawn_import_check( 'applied' === $unchanged['status'] && 'An editor’s deliberately retained introduction.' === Guide_Content::read( $g03 )['intro'] && empty( $unchanged['after'] ), 'An unchanged payload overwrote an editor edit or claimed a new checkpoint.' );
	$changed_xml = greendawn_import_changed_xml( $full_xml, 'guide:G03', static function ( $data ) {
		$data['fields']['intro'] = 'Incoming revised introduction.';
		$data['fields']['sections'] = array(
			array( 'heading' => 'Reordered section', 'body' => 'Literal C:\\sites and "quoted" text & ampersands.', 'list_style' => 'checklist', 'list_items' => array( array( 'text' => 'Second item first.' ), array( 'text' => 'First item second.' ) ) ),
			array( 'heading' => 'Nested table', 'body' => 'A technical planning table.', 'table_caption' => 'Edited table', 'columns' => array( array( 'label' => 'A & B' ), array( 'label' => 'C' ) ), 'table_rows' => array( array( 'cells' => array( array( 'text' => 'Left \\ value' ), array( 'text' => 'Right "value"' ) ) ) ) ),
		);
		return $data;
	} );
	$changed_file = wp_tempnam( 'greendawn-guide-change.xml' ); file_put_contents( $changed_file, $changed_xml ); $temporary_files[] = $changed_file;
	$changed_package = Guide_Import_Package::parse( $changed_xml );
	$changed = $engine->prepare( $changed_package, $mapping, array( 'guide:G04' ) ); $batch_ids[] = $changed['id']; greendawn_import_native( $changed_file );
	$changed = $engine->apply( $changed['id'], true );
	greendawn_import_check( 'conflicted' === $changed['status'] && in_array( 'intro', $changed['conflicts']['guide:G03'], true ) && $baseline_fields['sections'] === Guide_Content::read( $g03 )['sections'], 'Changed payload did not stop safely at an editor conflict.' );
	$changed = $engine->apply( $changed['id'], true, true ); $edited = Guide_Content::read( $g03 );
	greendawn_import_check( 'applied' === $changed['status'] && 'An editor’s deliberately retained introduction.' === $edited['intro'] && 2 === count( $edited['sections'] ) && 'Reordered section' === $edited['sections'][0]['heading'], 'Keep-site decision or repeater deletion/reordering failed.' );
	greendawn_import_check( 'Left \\ value' === $edited['sections'][1]['table_rows'][0]['cells'][0]['text'] && ! metadata_exists( 'post', $g03, 'greendawn_guide_sections_7_heading' ), 'Nested storage lost literal text or left stale repeater rows.' );
	Guide_Content::write( $g03, array( 'answer' => 'A legitimate edit made after import.' ) );
	$conflicted_restore = $engine->rollback( $changed['id'] );
	greendawn_import_check( 'rollback-conflicted' === $conflicted_restore['status'] && 'A legitimate edit made after import.' === Guide_Content::read( $g03 )['answer'], 'Rollback overwrote a later editor change.' );
	greendawn_import_restore_fixture( $g03, $baseline_g03 );
	// A mismatched approved-media fingerprint fails before changing published content.
	$bad_xml = greendawn_import_changed_xml( $full_xml, 'media:engineers', static function ( $data ) { $data['sha256'] = str_repeat( '0', 64 ); return $data; } );
	$bad_file = wp_tempnam( 'greendawn-guide-media.xml' ); file_put_contents( $bad_file, $bad_xml ); $temporary_files[] = $bad_file;
	$bad = $engine->prepare( Guide_Import_Package::parse( $bad_xml ), $mapping, array( 'guide:G04' ) ); $batch_ids[] = $bad['id']; greendawn_import_native( $bad_file );
	$bad = $engine->apply( $bad['id'], true );
	greendawn_import_check( 'interrupted' === $bad['status'] && $baseline_fields === Guide_Content::read( $g03 ) && 'publish' === get_post_status( $g03 ), 'Media failure changed published content.' );
	// Interrupt a completed field checkpoint; recovery must restore the old published data.
	$interrupt_xml = greendawn_import_changed_xml( $full_xml, 'guide:G03', static function ( $data ) { $data['fields']['intro'] = 'Interrupted incoming revision.'; return $data; } );
	$interrupt_file = wp_tempnam( 'greendawn-guide-interrupt.xml' ); file_put_contents( $interrupt_file, $interrupt_xml ); $temporary_files[] = $interrupt_file;
	$interrupt_batch = $engine->prepare( Guide_Import_Package::parse( $interrupt_xml ), $mapping, array( 'guide:G04' ) ); $batch_ids[] = $interrupt_batch['id']; greendawn_import_native( $interrupt_file );
	$interrupt_apply = static function ( $batch_id, $key, $id ) { if ( 'guide:G03' === $key ) { throw new RuntimeException( 'Deliberate completed-field interruption.' ); } };
	add_action( 'greendawn_core_guides_import_applied', $interrupt_apply, 10, 3 );
	$interrupted_apply = $engine->apply( $interrupt_batch['id'], true ); remove_action( 'greendawn_core_guides_import_applied', $interrupt_apply, 10 );
	greendawn_import_check( 'rolled-back' === $interrupted_apply['status'] && $baseline_fields === Guide_Content::read( $g03 ) && 'publish' === get_post_status( $g03 ), 'Interrupted finalisation did not restore the published checkpoint.' );
	$restored = $engine->rollback( $full_batch['id'] );
	greendawn_import_check( 'rolled-back' === $restored['status'] && 'post' === get_post_type( $migration ) && '<p>Original path \\ retained.</p>' === get_post_field( 'post_content', $migration ) && ! isset( get_option( 'greendawn_core_guides_redirects' )['/pr5-migration-source/'] ), 'Scoped rollback failed to restore the migration.' );
	$engine->rollback( $repeat['id'] ); $engine->rollback( $batch['id'] );
	WP_CLI::success( 'Native pilot/full import, interrupted recovery, draft editing, portable references, editor conflicts, nested repeaters, media failure and rollback verified.' );
} catch ( Throwable $error ) { $failure = $error->getMessage(); }
finally {
	restore_error_handler(); wp_set_current_user( $admin );
	greendawn_import_restore_fixture( $hub, $hub_before );
	foreach ( array_unique( $cleanup ) as $id ) { if ( $id !== $hub ) { wp_delete_post( $id, true ); } }
	foreach ( $batch_ids as $id ) { delete_option( 'greendawn_core_guide_batch_' . $id ); }
	update_option( 'greendawn_core_guide_import_batches', $index_before, false ); update_option( 'greendawn_core_guides_redirects', $redirects_before, false ); delete_option( 'greendawn_core_guide_import_lock' );
	foreach ( $temporary_files as $file ) { wp_delete_file( $file ); }
}
if ( isset( $failure ) ) { WP_CLI::error( $failure ); }
