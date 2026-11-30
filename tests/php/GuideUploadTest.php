<?php
/** Validate upload failures without weakening the genuine-HTTP-upload requirement. */
use Greendawn_Core\Modules\Guide_Import_Admin;
use Greendawn_Core\Modules\Guide_Import_Package;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/plugins/greendawn-core/includes/Modules/Guide_Import_Package.php';
require_once dirname( __DIR__, 2 ) . '/plugins/greendawn-core/includes/Modules/Guide_Import_Admin.php';
if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = '' ) { return $text; }
}

final class GuideUploadTest extends TestCase {
	private function error( $file ): WP_Error {
		$method = new ReflectionMethod( Guide_Import_Admin::class, 'upload_error' );
		$result = $method->invoke( null, $file );
		self::assertInstanceOf( WP_Error::class, $result );
		return $result;
	}

	public function test_php_upload_failures_are_not_reported_as_the_importer_size_limit(): void {
		foreach ( array( 1 => 'hosting upload limit', 2 => 'form upload limit', 3 => 'Only part', 4 => 'No file', 6 => 'temporary upload folder', 7 => 'could not write', 8 => 'PHP extension', 9 => 'upload error 9' ) as $code => $description ) {
			$error = $this->error( array( 'error' => $code ) );
			self::assertSame( 'greendawn_upload_php', $error->get_error_code() );
			self::assertStringContainsString( $description, $error->get_error_message() );
			self::assertStringContainsString( (string) $code, $error->get_error_message() );
		}
	}

	public function test_missing_malformed_and_double_extension_uploads_explain_the_actual_failure(): void {
		self::assertSame( 'greendawn_upload_missing', $this->error( array() )->get_error_code() );
		self::assertSame( 'greendawn_upload_metadata', $this->error( array( 'error' => array( 0 ) ) )->get_error_code() );
		$file = array( 'error' => 0, 'name' => 'Guides.xml.txt', 'size' => 133737, 'tmp_name' => '/not-an-upload' );
		$error = $this->error( $file );
		self::assertSame( 'greendawn_upload_extension', $error->get_error_code() );
		self::assertStringContainsString( 'Guides.xml.txt', $error->get_error_message() );
		$file['name'] = 'Guides.xml'; $file['size'] = Guide_Import_Package::MAX_BYTES + 1;
		self::assertSame( 'greendawn_upload_size', $this->error( $file )->get_error_code() );
		$file['size'] = 0;
		self::assertSame( 'greendawn_upload_empty', $this->error( $file )->get_error_code() );
	}

	public function test_the_full_pack_is_below_the_limit_but_a_local_file_cannot_bypass_http_upload_checks(): void {
		$file = dirname( __DIR__, 2 ) . '/content/guides/import/Greendawn_Guides_Content.xml';
		self::assertLessThan( Guide_Import_Package::MAX_BYTES, filesize( $file ) );
		$error = $this->error( array( 'error' => 0, 'name' => 'Guides.XML', 'size' => filesize( $file ), 'tmp_name' => $file ) );
		self::assertSame( 'greendawn_upload_receipt', $error->get_error_code() );
		self::assertStringNotContainsString( $file, $error->get_error_message() );
	}
}
