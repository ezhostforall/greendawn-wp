<?php
/**
 * Administrative preflight, finalisation and recovery UI for the Guides importer.
 *
 * @package Greendawn_Core
 */

namespace Greendawn_Core\Modules;

defined( 'ABSPATH' ) || exit;

/** Native WordPress forms; no public API or additional JavaScript application. */
final class Guide_Import_Admin {
	/**
	 * Shared native-import and recovery service.
	 *
	 * @var Guide_Import
	 */
	private Guide_Import $importer;
	/**
	 * Use the shared import hook owner.
	 *
	 * @param Guide_Import $importer Shared import hook owner.
	 */
	public function __construct( Guide_Import $importer ) {
		$this->importer = $importer;
	}
	/**
	 * Register protected admin actions.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_post_greendawn_guides_import', array( $this, 'action' ) );
	}
	/**
	 * Place the workflow beside WordPress's native Import screen.
	 */
	public function menu(): void {
		add_management_page( __( 'Greendawn Guides Import', 'greendawn' ), __( 'Greendawn Guides Import', 'greendawn' ), 'manage_options', 'greendawn-guides-import', array( $this, 'render' ) );
	}

	/**
	 * Validate the uploaded bytes or re-use a previously parsed administrative batch.
	 */
	public function action(): void {
		if ( ! Guide_Import::permitted() ) {
			wp_die( esc_html__( 'Import administration permission is required.', 'greendawn' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'greendawn_guides_import' );
		$operation = sanitize_key( wp_unslash( $_POST['operation'] ?? '' ) );
		$id        = sanitize_text_field( wp_unslash( $_POST['batch'] ?? '' ) );
		if ( 'report' === $operation ) {
			$batch = $this->importer->batch( $id );
			if ( is_wp_error( $batch ) ) {
				wp_die( esc_html( $batch->get_error_message() ) );
			}
			nocache_headers();
			header( 'Content-Type: application/json; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="Greendawn_Guides_Report_' . $id . '.json"' );
			echo wp_json_encode( $batch, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
			exit; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON download with a dedicated content type, never HTML.
		}
		if ( 'prepare' === $operation ) {
			if ( $id ) {
				$previous = $this->importer->batch( $id );
				$package  = is_wp_error( $previous ) ? $previous : $previous['package'];
			} else {
				$file  = $_FILES['package'] ?? array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Uploaded bytes are parsed and strictly validated below.
				$error = self::upload_error( $file );
				if ( $error ) {
					wp_die(
						esc_html( $error->get_error_message() ),
						'',
						array(
							'response'  => 400,
							'back_link' => true,
						)
					);
				}
				$package = Guide_Import_Package::parse( file_get_contents( $file['tmp_name'], false, null, 0, Guide_Import_Package::MAX_BYTES + 1 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verified PHP upload only; no arbitrary filesystem or remote path.
			}
			if ( is_wp_error( $package ) ) {
				wp_die( esc_html( $package->get_error_message() ) );
			}
				$mapping = array();
			foreach ( (array) wp_unslash( $_POST['mapping'] ?? array() ) as $key => $value ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Allowlisted keys and scalar values below.
				if ( isset( $package['records'][ $key ] ) && is_string( $value ) ) {
					$mapping[ $key ] = 'create' === $value ? 'create' : absint( $value );
				}
			}
				$migrations = array_intersect( array_keys( $package['records'] ), array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['migrations'] ?? array() ) ) );
				$result     = $this->importer->prepare( $package, $mapping, $migrations );
		} elseif ( in_array( $operation, array( 'apply', 'rollback' ), true ) ) {
			if ( empty( $_POST['backup_acknowledged'] ) ) {
				wp_die( esc_html__( 'Confirm that the batch and backup have been reviewed before applying or restoring content.', 'greendawn' ) );
			}
			$result = 'rollback' === $operation ? $this->importer->rollback( $id ) : $this->importer->apply( $id, ! empty( $_POST['publish'] ), ! empty( $_POST['keep_changes'] ) );
		} else {
			wp_die( esc_html__( 'Unknown import operation.', 'greendawn' ) );
		}
		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ) );
		}
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'  => 'greendawn-guides-import',
					'batch' => $result['id'],
				),
				admin_url( 'tools.php' )
			)
		);
		exit;
	}

	/**
	 * Explain the actual upload failure while retaining every file validation guard.
	 *
	 * @param mixed $file PHP upload metadata, never an arbitrary readable file.
	 */
	private static function upload_error( $file ): ?\WP_Error {
		if ( ! is_array( $file ) || ! isset( $file['error'] ) ) {
			return new \WP_Error( 'greendawn_upload_missing', __( 'No file was received. Select the XML file again and retry preflight.', 'greendawn' ) );
		}
		if ( ! is_int( $file['error'] ) ) {
			return new \WP_Error( 'greendawn_upload_metadata', __( 'The upload metadata is invalid. Select a single XML file and retry.', 'greendawn' ) );
		}
		$messages = array(
			UPLOAD_ERR_INI_SIZE   => sprintf(
				/* translators: %s: the configured PHP upload limit. */
				__( 'PHP rejected the file because it exceeds the hosting upload limit (%s; upload error 1). This is separate from the importer’s 2 MB limit.', 'greendawn' ),
				(string) ini_get( 'upload_max_filesize' )
			),
			UPLOAD_ERR_FORM_SIZE  => __( 'A form upload limit rejected the file (PHP upload error 2). The importer accepts XML files up to 2 MB.', 'greendawn' ),
			UPLOAD_ERR_PARTIAL    => __( 'Only part of the file reached the server (PHP upload error 3). Select the XML file again and retry.', 'greendawn' ),
			UPLOAD_ERR_NO_FILE    => __( 'No file was received (PHP upload error 4). Select the XML file again and retry preflight.', 'greendawn' ),
			UPLOAD_ERR_NO_TMP_DIR => __( 'PHP has no temporary upload folder (upload error 6). Ask your hosting provider to check PHP file uploads.', 'greendawn' ),
			UPLOAD_ERR_CANT_WRITE => __( 'PHP could not write the uploaded file (upload error 7). Ask your hosting provider to check temporary upload storage and disk space.', 'greendawn' ),
			UPLOAD_ERR_EXTENSION  => __( 'A server-side PHP extension stopped the upload (upload error 8). Ask your hosting provider to check its upload filters.', 'greendawn' ),
		);
		if ( UPLOAD_ERR_OK !== $file['error'] ) {
			return new \WP_Error(
				'greendawn_upload_php',
				$messages[ $file['error'] ] ?? sprintf(
					/* translators: %d: the PHP upload error code. */
					__( 'PHP reported upload error %d. Ask your hosting provider to check upload handling.', 'greendawn' ),
					$file['error']
				)
			);
		}
		if ( ! isset( $file['name'], $file['tmp_name'], $file['size'] ) || ! is_string( $file['name'] ) || ! is_string( $file['tmp_name'] ) || ! is_int( $file['size'] ) || $file['size'] < 0 ) {
			return new \WP_Error( 'greendawn_upload_metadata', __( 'The upload metadata is invalid. Select a single XML file and retry.', 'greendawn' ) );
		}
		if ( $file['size'] > Guide_Import_Package::MAX_BYTES ) {
			return new \WP_Error(
				'greendawn_upload_size',
				sprintf(
					/* translators: %d: uploaded file size in bytes. */
					__( 'The selected file is %d bytes. Choose an XML file no larger than 2 MB.', 'greendawn' ),
					$file['size']
				)
			);
		}
		if ( 'xml' !== strtolower( pathinfo( $file['name'], PATHINFO_EXTENSION ) ) ) {
			return new \WP_Error(
				'greendawn_upload_extension',
				sprintf(
					/* translators: %s: the filename received from the browser. Escaped when displayed. */
					__( 'The filename must end in .xml. The browser sent: %s', 'greendawn' ),
					$file['name']
				)
			);
		}
		if ( ! $file['size'] ) {
			return new \WP_Error( 'greendawn_upload_empty', __( 'The uploaded XML file is empty. Download the content pack again and select that file.', 'greendawn' ) );
		}
		if ( ! is_uploaded_file( $file['tmp_name'] ) || ! is_readable( $file['tmp_name'] ) ) {
			return new \WP_Error( 'greendawn_upload_receipt', __( 'PHP could not verify a readable temporary HTTP upload. Select the file again; if this repeats, ask your hosting provider to check temporary upload handling.', 'greendawn' ) );
		}
		return null;
	}

	/**
	 * Open a nonce-protected native administration form.
	 *
	 * @param string $operation Submitted administrative action.
	 * @param string $id Record or batch identity.
	 */
	private function form( string $operation, string $id = '' ): void {
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'greendawn_guides_import' );
		echo '<input type="hidden" name="action" value="greendawn_guides_import"><input type="hidden" name="operation" value="' . esc_attr( $operation ) . '"><input type="hidden" name="batch" value="' . esc_attr( $id ) . '">';
	}

	/**
	 * Administrative reports show actual route owners and the staged operations.
	 */
	public function render(): void {
		if ( ! Guide_Import::permitted() ) {
			wp_die( esc_html__( 'Import administration permission is required.', 'greendawn' ) );
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Greendawn Guides Import', 'greendawn' ) . '</h1><p>' . esc_html__( 'Preflight a reviewed XML file, import it with the WordPress importer, then finalise its SCF fields here. New content stays in draft until you choose publication. Existing published content is changed only by finalisation.', 'greendawn' ) . '</p>';
		if ( ! function_exists( 'update_field' ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Activate Secure Custom Fields before preflight or finalisation.', 'greendawn' ) . '</p></div>';
		}
		$this->form( 'prepare' );
		echo '<label for="greendawn-guide-package">' . esc_html__( 'Pilot or full WXR package', 'greendawn' ) . '</label> <input id="greendawn-guide-package" name="package" type="file" accept=".xml" required>';
		submit_button( __( 'Run read-only preflight', 'greendawn' ) );
		echo '</form>';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only selection of an authorised report.
		$selected = sanitize_text_field( wp_unslash( $_GET['batch'] ?? '' ) );
		$batch    = $selected ? $this->importer->batch( $selected ) : null;
		if ( is_array( $batch ) ) {
			echo '<h2>' . esc_html__( 'Batch report', 'greendawn' ) . '</h2><p><code>' . esc_html( $batch['id'] ) . '</code> — <strong>' . esc_html( $batch['status'] ) . '</strong></p>';
			foreach ( $batch['errors'] as $error ) {
				echo '<p class="notice notice-error">' . esc_html( $error ) . '</p>';
			}
			foreach ( $batch['conflicts'] as $key => $fields ) {
				echo '<p class="notice notice-warning">' . esc_html( $key . ': ' . implode( ', ', $fields ) ) . '</p>';
			}
			foreach ( $batch['log'] as $message ) {
				echo '<p>' . esc_html( $message ) . '</p>';
			}
			$this->form( 'prepare', $batch['id'] );
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Record', 'greendawn' ) . '</th><th>' . esc_html__( 'Current → proposed URL', 'greendawn' ) . '</th><th>' . esc_html__( 'Decision', 'greendawn' ) . '</th></tr></thead><tbody>';
			foreach ( $batch['plan'] as $key => $plan ) {
				echo '<tr><td><strong>' . esc_html( $batch['package']['records'][ $key ]['title'] ) . '</strong><br><code>' . esc_html( $key ) . '</code><br>' . esc_html( $plan['action'] ) . '</td><td>' . esc_html( $plan['from'] ? $plan['from'] : '—' ) . '<br>→ ' . esc_html( $plan['to'] ) . '</td><td>';
				echo '<label>' . esc_html__( 'Existing record ID, or create', 'greendawn' ) . '<br><input name="mapping[' . esc_attr( $key ) . ']" value="' . esc_attr( $plan['id'] ? $plan['id'] : '' ) . '" pattern="[0-9]+|create"></label>';
				foreach ( $plan['candidates'] as $candidate ) {
					echo '<br><a href="' . esc_url( get_edit_post_link( $candidate ) ) . '">' . esc_html( $candidate . ': ' . get_the_title( $candidate ) . ' (' . get_post_type( $candidate ) . ')' ) . '</a>';
				}
				echo '<p><label><input type="checkbox" name="migrations[]" value="' . esc_attr( $key ) . '"> ' . esc_html__( 'Approve this type/URL migration and its direct redirect', 'greendawn' ) . '</label></p></td></tr>';
			}
			echo '</tbody></table><p>' . esc_html__( 'Review exact-route collisions and matching legacy Posts. Enter an existing ID to reuse/migrate it, or create to keep a matching legacy Post and create a separate Guide. A real route collision must be resolved; automatic -2 slugs are blocked. The Areas record is a routing parent: an existing Page is reused without changing it, otherwise a draft parent is created.', 'greendawn' ) . '</p>';
			submit_button( __( 'Preflight these record mappings', 'greendawn' ), 'secondary' );
			echo '</form>';
			if ( 'prepared' === $batch['status'] ) {
				// phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- The native importer identifier is case-sensitive.
				echo '<p><strong>' . esc_html__( 'Next: open the WordPress importer and upload the same XML. Assign ownership to an existing administrator. The adapter handles its verified local photo.', 'greendawn' ) . '</strong> <a href="' . esc_url( admin_url( 'admin.php?import=wordpress' ) ) . '">' . esc_html__( 'Open WordPress Import', 'greendawn' ) . '</a></p>';
			}
			if ( in_array( $batch['status'], array( 'imported', 'applied', 'conflicted' ), true ) ) {
				$this->form( 'apply', $batch['id'] );
				echo '<p><label><input type="checkbox" name="keep_changes" value="1"> ' . esc_html__( 'Keep conflicting site fields and apply only the other supported changes', 'greendawn' ) . '</label></p><p><label><input type="checkbox" name="publish" value="1"> ' . esc_html__( 'Publish complete new/draft content after validation. Existing published/private/scheduled statuses are preserved.', 'greendawn' ) . '</label></p><p><label><input type="checkbox" name="backup_acknowledged" value="1" required> ' . esc_html__( 'I have reviewed this batch and retained a database/uploads backup.', 'greendawn' ) . '</label></p>';
				submit_button( __( 'Finalise reviewed batch', 'greendawn' ) );
				echo '</form>';
			}
			if ( $batch['after'] || ! empty( $batch['working'] ) ) {
				$this->form( 'rollback', $batch['id'] );
				echo '<p>' . esc_html__( 'Restore the recorded existing values and move new content to draft. Records edited after the checkpoint are reported rather than overwritten. Shared media and topics are retained.', 'greendawn' ) . '</p><label><input type="checkbox" name="backup_acknowledged" value="1" required> ' . esc_html__( 'I have reviewed the restore and retained a backup.', 'greendawn' ) . '</label>';
				submit_button( __( 'Restore this batch', 'greendawn' ), 'secondary' );
				echo '</form>';
			}
			$this->form( 'report', $batch['id'] );
			submit_button( __( 'Download private batch report', 'greendawn' ), 'secondary' );
			echo '</form>';
		}
		echo '<h2>' . esc_html__( 'Recent batches', 'greendawn' ) . '</h2><ul>';
		foreach ( $this->importer->batches() as $recent ) {
			echo '<li><a href="' . esc_url(
				add_query_arg(
					array(
						'page'  => 'greendawn-guides-import',
						'batch' => $recent['id'],
					),
					admin_url( 'tools.php' )
				)
			) . '">' . esc_html( gmdate( 'Y-m-d H:i', $recent['created'] ) . ' — ' . $recent['status'] . ' — ' . substr( $recent['id'], 0, 8 ) ) . '</a></li>';
		}
		echo '</ul></div>';
	}
}
