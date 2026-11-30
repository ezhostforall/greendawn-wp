<?php
/**
 * Reviewed, restartable WordPress-import adapter for the Guides content pack.
 *
 * @package Greendawn_Core
 */

namespace Greendawn_Core\Modules;

defined( 'ABSPATH' ) || exit;

/** Existing records remain untouched until an authorised finalisation action. */
final class Guide_Import implements Module_Interface {
	public const KEY    = '_greendawn_guides_source_key';
	public const BASE   = '_greendawn_guides_import_base';
	private const INDEX = 'greendawn_core_guide_import_batches';
	private const LOCK  = 'greendawn_core_guide_import_lock';
	/**
	 * Shared hook owner.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;
	/**
	 * Current native import checkpoint.
	 *
	 * @var array|null
	 */
	private ?array $active = null;
	/**
	 * Whether the native import is a marked package.
	 *
	 * @var bool
	 */
	private bool $scoped = false;

	/**
	 * One hook owner shared with the admin workflow and integration fixtures.
	 */
	public static function instance(): self {
		return self::$instance ??= new self();
	}

	/**
	 * Register optional native-import hooks; no import runs on activation.
	 */
	public function register(): void {
		add_action( 'import_start', array( $this, 'start' ), 1 );
		foreach ( array( 'wp_import_categories', 'wp_import_tags', 'wp_import_terms' ) as $hook ) {
			add_filter( $hook, array( $this, 'native_terms' ) );
		}
		add_filter( 'wp_import_posts', array( $this, 'native_posts' ) );
		add_filter( 'wp_import_post_data_raw', array( $this, 'native_raw' ) );
		add_filter( 'wp_import_existing_post', array( $this, 'native_existing' ), 99, 2 );
		add_filter( 'wp_import_post_data_processed', array( $this, 'native_data' ), 99, 2 );
		add_action( 'wp_import_insert_post', array( $this, 'native_inserted' ), 10, 4 );
		foreach ( array( 'wp_import_post_meta', 'wp_import_post_terms', 'wp_import_post_comments' ) as $hook ) {
			add_filter( $hook, array( $this, 'native_terms' ) );
		}
		add_filter( 'import_allow_create_users', array( $this, 'native_permission' ) );
		add_filter( 'import_allow_fetch_attachments', array( $this, 'native_permission' ) );
		add_action( 'import_end', array( $this, 'finish' ), 20 );
		add_action( 'template_redirect', array( $this, 'redirect' ), 1 );
		if ( is_admin() ) {
			( new Guide_Import_Admin( $this ) )->register();
		}
	}

	/**
	 * Import operations are administrative, never anonymous or editor-side saves.
	 */
	public static function permitted(): bool {
		return current_user_can( 'manage_options' ) && current_user_can( 'import' ) && current_user_can( 'edit_pages' ) && current_user_can( 'upload_files' );
	}

	/**
	 * Read an authorised batch report.
	 *
	 * @param string $id Record or batch identity.
	 * @return array|\WP_Error
	 */
	public function batch( string $id ) {
		if ( ! self::permitted() || ! preg_match( '/^[a-f0-9-]{36}$/D', $id ) ) {
			return new \WP_Error( 'greendawn_import_denied', __( 'Import administration permission is required.', 'greendawn' ) );
		}
		$value = get_option( 'greendawn_core_guide_batch_' . $id );
		return is_array( $value ) ? $value : new \WP_Error( 'greendawn_import_batch', __( 'The import batch was not found.', 'greendawn' ) );
	}

	/**
	 * List the recent authorised batch reports.
	 *
	 * @return array
	 */
	public function batches(): array {
		if ( ! self::permitted() ) {
			return array();
		}
		$result = array();
		foreach ( get_option( self::INDEX, array() ) as $id ) {
			$batch = $this->batch( $id );
			if ( ! is_wp_error( $batch ) ) {
				$result[] = $batch;
			}
		}
		return $result;
	}

	/**
	 * Persist a non-autoloaded recovery checkpoint.
	 *
	 * @param array $batch Administrative batch checkpoint.
	 */
	private function save( array $batch ): void {
		update_option( 'greendawn_core_guide_batch_' . $batch['id'], $batch, false );
	}

	/**
	 * Only the shared field contract and import-owned metadata belong to snapshots.
	 *
	 * @param int $id Record or batch identity.
	 */
	private function snapshot( int $id ): array {
		$post = get_post( $id );
		$meta = array();
		foreach ( get_post_meta( $id ) as $key => $values ) {
			if ( Guides::owned_key( $key ) || in_array( $key, array( '_wp_page_template', self::KEY, self::BASE ), true ) ) {
				$meta[ $key ] = array_map( 'maybe_unserialize', $values );
			}
		}
		ksort( $meta );
		return array(
			'post'   => array_intersect_key( (array) $post, array_flip( array( 'post_type', 'post_title', 'post_name', 'post_parent', 'post_status', 'post_content', 'post_excerpt', 'post_password', 'post_date', 'post_date_gmt', 'comment_status', 'ping_status' ) ) ),
			'meta'   => $meta,
			'topics' => wp_get_object_terms( $id, Guides::TAXONOMY, array( 'fields' => 'ids' ) ),
		);
	}

	/**
	 * Derive pretty paths even for draft records, without allocating or changing slugs.
	 *
	 * @param int $id Record or batch identity.
	 */
	private function path( int $id ): string {
		$post = get_post( $id );
		if ( ! $post ) {
			return '';
		}
		if ( Guides::TYPE === $post->post_type ) {
			return '/' . Guides::BASE . '/' . $post->post_name . '/';
		}
		if ( 'page' === $post->post_type ) {
			return '/' . trim( get_page_uri( $post ), '/' ) . '/';
		}
		$url = get_permalink( $id );
		return str_starts_with( $url, home_url() ) ? substr( $url, strlen( home_url() ) ) : '';
	}

	/**
	 * Find records by their protected portable identity.
	 *
	 * @param string $key Stable portable identity.
	 * @return int[]
	 */
	private function matches( string $key ): array {
		// phpcs:ignore WordPress.DB.SlowDBQuery -- At most twenty exact source-key lookups during explicit administration.
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'      => array( 'page', 'post', Guides::TYPE, 'attachment' ),
					'post_status'    => array( 'publish', 'draft', 'private', 'future', 'pending', 'trash', 'inherit' ),
					'posts_per_page' => 3,
					'fields'         => 'ids',
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Exact administrative identity lookup.
					'meta_key'       => self::KEY,
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Exact administrative identity lookup.
					'meta_value'     => $key,
				)
			)
		);
	}

	/**
	 * Find existing owners of a proposed route.
	 *
	 * @param string $path Proposed local path.
	 * @return int[]
	 */
	private function occupants( string $path ): array {
		$ids  = array();
		$page = get_page_by_path( trim( $path, '/' ), OBJECT, 'page' );
		if ( $page ) {
			$ids[] = $page->ID;
		}
		if ( preg_match( '~^/' . preg_quote( Guides::BASE, '~' ) . '/([^/]+)/$~D', $path, $parts ) ) {
			$guides = get_posts(
				array(
					'post_type'      => Guides::TYPE,
					'post_status'    => array( 'publish', 'draft', 'private', 'future', 'pending', 'trash' ),
					'name'           => $parts[1],
					'posts_per_page' => 5,
					'fields'         => 'ids',
				)
			);
			$ids    = array_merge( $ids, $guides );
		}
		return array_values( array_unique( array_map( 'intval', $ids ) ) );
	}

	/**
	 * Read-only route/content preflight. A mapping is an explicit existing-record decision.
	 *
	 * @param array $package Validated portable package.
	 * @param array $mapping Explicit existing-record decisions.
	 * @param array $migrations Approved conversion and redirect identities.
	 * @return array|\WP_Error
	 */
	public function prepare( array $package, array $mapping = array(), array $migrations = array() ) {
		if ( ! self::permitted() || ! function_exists( 'update_field' ) ) {
			return new \WP_Error( 'greendawn_import_denied', __( 'Import administration and Secure Custom Fields are required.', 'greendawn' ) );
		}
		if ( empty( $package['hash'] ) || empty( $package['records'] ) ) {
			return new \WP_Error( 'greendawn_import_package', __( 'Preflight requires a validated package.', 'greendawn' ) );
		}
		$batch = array(
			'id'          => wp_generate_uuid4(),
			'created'     => time(),
			'user'        => get_current_user_id(),
			'status'      => 'prepared',
			'package'     => $package,
			'plan'        => array(),
			'ids'         => array(),
			'created_ids' => array(),
			'errors'      => array(),
			'conflicts'   => array(),
			'before'      => array(),
			'after'       => array(),
			'working'     => array(),
			'log'         => array(),
		);
		if ( ! get_option( 'permalink_structure' ) || ! isset( wp_get_theme()->get_page_templates()['templates/greendawn-guides.php'], wp_get_theme()->get_page_templates()['templates/greendawn-region.php'] ) ) {
			$batch['errors'][] = 'Install the matching theme templates and enable pretty permalinks before import.';
		}
		$importer_file    = WP_PLUGIN_DIR . '/wordpress-importer/wordpress-importer.php';
		$importer_version = is_readable( $importer_file ) ? get_file_data( $importer_file, array( 'version' => 'Version' ) )['version'] : '';
		if ( ! in_array( $importer_version, array( '0.9.4', '0.9.7' ), true ) ) {
			$batch['errors'][] = 'Install a verified WordPress Importer version (0.9.7 or 0.9.4). Detected: ' . ( $importer_version ? $importer_version : 'not installed' );
		}
		$claimed = array();
		foreach ( $package['records'] as $key => $record ) {
			if ( 'media' === $record['kind'] ) {
				continue;
			}
			$matches   = $this->matches( $key );
			$occupants = $this->occupants( $record['path'] );
			$choice    = $mapping[ $key ] ?? null;
			$id        = count( $matches ) === 1 ? $matches[0] : ( is_numeric( $choice ) ? absint( $choice ) : 0 );
			if ( count( $matches ) > 1 ) {
				$batch['errors'][] = $key . ': duplicate source identities.';
			}
			if ( 'container' === $record['kind'] && ! $id && count( $occupants ) === 1 ) {
				$id = $occupants[0];
			}
			$candidates = array();
			if ( 'guide' === $record['kind'] ) {
				$candidates = get_posts(
					array(
						'post_type'      => 'post',
						'post_status'    => array( 'publish', 'draft', 'private', 'future', 'pending' ),
						'name'           => basename( trim( $record['path'], '/' ) ),
						'posts_per_page' => 5,
						'fields'         => 'ids',
					)
				);
				if ( ! $id && $candidates && 'create' !== $choice ) {
					$batch['errors'][] = $key . ': review the matching legacy Post and choose migration or separate creation.';
				}
			}
			if ( 'region' === $record['kind'] && $id && 'page' === get_post_type( $id ) ) {
				$occupants = $this->occupants( $this->path( $id ) ); }
			if ( array_diff( $occupants, $id ? array( $id ) : array() ) ) {
				$batch['errors'][] = $key . ': target route is already occupied; map its owner explicitly.';
			}
			if ( $id && ( ! current_user_can( 'edit_post', $id ) || isset( $claimed[ $id ] ) || ! in_array( get_post_type( $id ), array( 'post', 'page', Guides::TYPE ), true ) || 'trash' === get_post_status( $id ) || get_post_field( 'post_password', $id ) ) ) {
				$batch['errors'][] = $key . ': target is unavailable, protected or mapped more than once.';
			}
			if ( $id && get_post_meta( $id, self::KEY, true ) && get_post_meta( $id, self::KEY, true ) !== $key ) {
				$batch['errors'][] = $key . ': target belongs to another source record.';
			}
			$expected_type = 'guide' === $record['kind'] ? Guides::TYPE : 'page';
			$target_path   = 'region' === $record['kind'] && $id && 'page' === get_post_type( $id ) ? $this->path( $id ) : $record['path'];
			$conversion    = $id && 'container' !== $record['kind'] && ( get_post_type( $id ) !== $expected_type || $this->path( $id ) !== $target_path );
			if ( $conversion && ! in_array( $key, $migrations, true ) ) {
				$batch['errors'][] = $key . ': approve the displayed type/route migration before importing.';
			}
			if ( $id ) {
				$claimed[ $id ]          = true;
				$batch['ids'][ $key ]    = $id;
				$batch['before'][ $key ] = $this->snapshot( $id );
			}
			$batch['plan'][ $key ] = array(
				'id'         => $id,
				'action'     => $id ? ( 'container' === $record['kind'] ? 'reuse parent without changes' : ( $conversion ? 'migrate' : 'update' ) ) : 'create draft',
				'from'       => $id ? get_permalink( $id ) : '',
				'to'         => home_url( $target_path ),
				'path'       => $target_path,
				'candidates' => array_values( array_unique( array_merge( $occupants, array_map( 'intval', $candidates ) ) ) ),
				'conversion' => (bool) $conversion,
			);
		}
		$batch['status'] = $batch['errors'] ? 'blocked' : 'prepared';
		$this->save( $batch );
		$index = array_values( array_unique( array_merge( array( $batch['id'] ), get_option( self::INDEX, array() ) ) ) );
		update_option( self::INDEX, array_slice( $index, 0, 20 ), false );
		return $batch;
	}

	/**
	 * Detect a marked import before native terms, users or content can change.
	 */
	public function start(): void {
		global $wp_import;
		$this->active = null;
		$this->scoped = false;
		$posts        = isset( $wp_import->posts ) && is_array( $wp_import->posts ) ? $wp_import->posts : array();
		foreach ( $posts as $post ) {
			foreach ( $post['postmeta'] ?? array() as $meta ) {
				if ( Guide_Import_Package::META === $meta['key'] ) {
					$this->scoped = true;
				}
			}
		}
		if ( ! $this->scoped ) {
			return;
		}
		$package = Guide_Import_Package::from_posts( $posts );
		if ( self::permitted() && function_exists( 'update_field' ) && ! is_wp_error( $package ) ) {
			foreach ( $this->batches() as $batch ) {
				if ( get_current_user_id() === $batch['user'] && $batch['package']['hash'] === $package['hash'] && in_array( $batch['status'], array( 'prepared', 'importing', 'imported' ), true ) && time() - $batch['created'] < DAY_IN_SECONDS ) {
					$this->active = $batch;
					break;
				}
			}
		}
		if ( ! $this->active ) {
			echo '<p><strong>' . esc_html__( 'This Guides package was blocked. Run its preflight under Tools → Greendawn Guides Import first.', 'greendawn' ) . '</strong></p>';
			return;
		}
		$this->active['status'] = 'importing';
		$this->save( $this->active );
	}

	/**
	 * Leave unrelated imports intact and suppress scoped native metadata changes.
	 *
	 * @param array $items Native import values.
	 */
	public function native_terms( array $items ): array {
		return $this->scoped ? array() : $items;
	}
	/**
	 * Restrict user and remote-media creation for a marked package.
	 *
	 * @param bool $allowed Existing permission decision.
	 */
	public function native_permission( bool $allowed ): bool {
		return $this->scoped ? false : $allowed;
	}
	/**
	 * Select the prepared native content records.
	 *
	 * @param array $posts Parsed native WXR records.
	 */
	public function native_posts( array $posts ): array {
		if ( ! $this->scoped ) {
			return $posts;
		}
		if ( ! $this->active ) {
			return array();
		}
		return array_values(
			array_filter(
				$posts,
				static function ( array $post ): bool {
					$payload = Guide_Import_Package::payload( $post );
					return ! is_wp_error( $payload ) && 'media' !== $payload['kind'];
				}
			)
		);
	}

	/**
	 * Keep existing record types unchanged during native draft staging.
	 *
	 * @param array $post Native WXR item.
	 */
	public function native_raw( array $post ): array {
		if ( $this->active ) {
			$data = Guide_Import_Package::payload( $post );
			$id   = $this->active['ids'][ $data['key'] ] ?? 0;
			if ( $id ) {
				$post['post_type'] = get_post_type( $id );
			}
		}
		return $post;
	}

	/**
	 * Use the reviewed identity map instead of title and date matching.
	 *
	 * @param int   $existing Native title and date match.
	 * @param array $post Native WXR item.
	 */
	public function native_existing( int $existing, array $post ): int {
		if ( ! $this->active ) {
			return $existing;
		}
		$data = Guide_Import_Package::payload( $post );
		return $this->active['ids'][ $data['key'] ] ?? 0;
	}

	/**
	 * Create an empty draft with a stable protected identity.
	 *
	 * @param array $native Native insert values.
	 * @param array $post Native WXR item.
	 */
	public function native_data( array $native, array $post ): array {
		if ( ! $this->active ) {
			return $native;
		}
		$data = Guide_Import_Package::payload( $post );
		return array(
			'post_type'      => 'guide' === $data['kind'] ? Guides::TYPE : 'page',
			'post_title'     => $data['title'],
			'post_name'      => basename( trim( $this->active['plan'][ $data['key'] ]['path'], '/' ) ),
			'post_status'    => 'draft',
			'post_author'    => get_current_user_id(),
			'post_content'   => '',
			'post_excerpt'   => '',
			'comment_status' => 'closed',
			'ping_status'    => 'closed',
			'post_parent'    => $this->active['ids'][ $data['parent'] ] ?? 0,
			'meta_input'     => array( self::KEY => $data['key'] ),
		);
	}

	/**
	 * Record target IDs immediately after native draft creation.
	 *
	 * @param mixed $id Record or batch identity.
	 * @param int   $source WXR transport ID.
	 * @param array $native Native insert values.
	 * @param array $post Native WXR item.
	 */
	public function native_inserted( $id, int $source, array $native, array $post ): void {
		if ( ! $this->active || is_wp_error( $id ) || ! $id ) {
			return;
		}
		$data                                = Guide_Import_Package::payload( $post );
		$key                                 = $data['key'];
		$this->active['ids'][ $key ]         = (int) $id;
		$this->active['created_ids'][ $key ] = (int) $id;
		$this->active['before'][ $key ]      = $this->snapshot( (int) $id );
		$this->save( $this->active );
	}

	/**
	 * Finish only native draft creation. SCF changes and publication require a separate action.
	 */
	public function finish(): void {
		if ( $this->active ) {
			foreach ( $this->active['plan'] as $key => $plan ) {
				if ( empty( $this->active['ids'][ $key ] ) ) {
					$this->active['errors'][] = $key . ': native record import did not finish.';
				}
			}
			$this->active['status'] = $this->active['errors'] ? 'interrupted' : 'imported';
			$this->save( $this->active );
			echo '<p>' . esc_html__( 'Guides drafts are staged. Return to Tools → Greendawn Guides Import to review and finalise the batch.', 'greendawn' ) . '</p>';
		}
		$this->active = null;
		$this->scoped = false;
	}

	/**
	 * Verified local image reuse/copy, with no arbitrary remote fetch or editor-alt overwrite.
	 *
	 * @param array $record Validated portable record.
	 * @return int|\WP_Error
	 */
	private function media( array $record ) {
		$uploads = wp_get_upload_dir();
		$source  = get_theme_file_path( '/assets/home/greendawn-engineers-electrical-distribution-1200.webp' );
		if ( ! is_readable( $source ) || ! hash_equals( $record['sha256'], hash_file( 'sha256', $source ) ) ) {
			return new \WP_Error( 'greendawn_import_media', __( 'The approved photo is missing or does not match the installed theme. Install matching candidate packages.', 'greendawn' ) );
		}
		// phpcs:ignore WordPress.DB.SlowDBQuery -- Exact attachment provenance lookup during explicit import only.
		$ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'fields'         => 'ids',
				'posts_per_page' => -1,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Exact administrative identity lookup.
				'meta_key'       => '_wp_attached_file',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Exact administrative identity lookup.
				'meta_value'     => $record['relative'],
			)
		);
		$ids = array_merge( $this->matches( $record['key'] ), $ids );
		foreach ( array_unique( $ids ) as $id ) {
			$file = get_attached_file( $id );
			if ( wp_attachment_is_image( $id ) && is_readable( $file ) && hash_equals( $record['sha256'], hash_file( 'sha256', $file ) ) ) {
				return (int) $id;
			}
		}
		$upload = wp_upload_bits( basename( $record['relative'] ), null, file_get_contents( $source ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Fixed, verified bundled image only.
		if ( $upload['error'] ) {
			return new \WP_Error( 'greendawn_import_media', $upload['error'] );
		}
		$id = wp_insert_attachment(
			array(
				'post_title'     => $record['title'],
				'post_mime_type' => 'image/webp',
				'post_status'    => 'inherit',
			),
			$upload['file'],
			0,
			true
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$metadata = wp_generate_attachment_metadata( $id, $upload['file'] );
		if ( empty( $metadata['width'] ) || empty( $metadata['height'] ) ) {
			return new \WP_Error( 'greendawn_import_media', __( 'The photo was copied but WordPress could not generate usable image metadata.', 'greendawn' ) ); }
		wp_update_attachment_metadata( $id, $metadata );
		update_post_meta( $id, '_wp_attachment_image_alt', $record['alt'] );
		update_post_meta( $id, self::KEY, $record['key'] );
		return $id;
	}

	/**
	 * Resolve portable values recursively through the canonical field definitions.
	 *
	 * @param array  $values Proposed canonical field values.
	 * @param array  $definitions Canonical field definitions.
	 * @param array  $ids Resolved target record IDs.
	 * @param array  $topics Topic definitions or resolved IDs.
	 * @param string $prefix Top-level canonical field prefix.
	 */
	private function resolve( array $values, array $definitions, array $ids, array $topics, string $prefix = '' ): array {
		$result = array();
		foreach ( $definitions as $field ) {
			$name = $prefix ? substr( $field['name'], strlen( $prefix ) ) : $field['name'];
			if ( ! array_key_exists( $name, $values ) ) {
				continue;
			}
			$value = $values[ $name ];
			$type  = $field['type'];
			if ( 'repeater' === $type ) {
				$value = array_map( fn( array $row ): array => $this->resolve( $row, $field['sub_fields'], $ids, $topics ), $value );
			} elseif ( 'relationship' === $type || ( 'taxonomy' === $type && ! empty( $field['multiple'] ) ) ) {
				$value = array_map( static fn( string $key ): int => $ids[ $key ] ?? $topics[ $key ] ?? 0, $value );
			} elseif ( in_array( $type, array( 'image', 'post_object', 'taxonomy' ), true ) ) {
				$value = $value ? ( $ids[ $value ] ?? $topics[ $value ] ?? 0 ) : 0;
			} elseif ( is_string( $value ) ) {
				$value = preg_replace_callback( '~site:(/[a-zA-Z0-9/_?&=.#%\~-]*)~', static fn( array $parts ): string => home_url( $parts[1] ), $value );
				if ( 'url' === $type && in_array( wp_parse_url( $value, PHP_URL_HOST ), array( 'greendawn.co.uk', 'www.greendawn.co.uk' ), true ) ) {
						$value = home_url( wp_parse_url( $value, PHP_URL_PATH ) ? wp_parse_url( $value, PHP_URL_PATH ) : '/' );
				}
			}
					$result[ $name ] = Guide_Content::normalise( $value, $field );
		}
		return $result;
	}

	/**
	 * Native values and canonical SCF values form the editor-change comparison surface.
	 *
	 * @param int $id Record or batch identity.
	 */
	private function model( int $id ): array {
		return array_merge(
			Guide_Content::read( $id ),
			array(
				'@title'  => get_post_field( 'post_title', $id ),
				'@path'   => $this->path( $id ),
				'@topics' => wp_get_object_terms( $id, Guides::TAXONOMY, array( 'fields' => 'ids' ) ),
			)
		);
	}

	/**
	 * Acquire.
	 *
	 * @param array $batch Administrative batch checkpoint.
	 * @return true|\WP_Error
	 */
	private function acquire( array $batch ) {
		return add_option(
			self::LOCK,
			array(
				'batch' => $batch['id'],
				'time'  => time(),
			),
			'',
			false
		) ? true : new \WP_Error( 'greendawn_import_locked', __( 'Another import is running or needs recovery. Check its report before retrying.', 'greendawn' ) );
	}

	/**
	 * Validate and deliberately apply the pending batch; preserve manual changes by default.
	 *
	 * @param string $batch_id Batch identity.
	 * @param bool   $publish Publish complete new or draft content.
	 * @param bool   $keep_changes Preserve conflicting editor changes.
	 * @throws \RuntimeException Internally caught to trigger batch recovery.
	 * @return array|\WP_Error
	 */
	public function apply( string $batch_id, bool $publish = false, bool $keep_changes = false ) {
		$batch = $this->batch( $batch_id );
		if ( is_wp_error( $batch ) ) {
			return $batch;
		}
		if ( ! function_exists( 'update_field' ) || ! in_array( $batch['status'], array( 'imported', 'applied', 'conflicted' ), true ) ) {
			return new \WP_Error( 'greendawn_import_state', __( 'Import the prepared drafts before finalising, with SCF active.', 'greendawn' ) );
		}
		$lock = $this->acquire( $batch );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		$guide_ids          = array_values( array_intersect_key( $batch['ids'], array_filter( $batch['package']['records'], static fn( array $record ): bool => 'guide' === $record['kind'] ) ) );
		$references         = static fn( bool $allowed, int $id ): bool => $allowed || ( in_array( $id, $guide_ids, true ) && in_array( get_post_status( $id ), array( 'draft', 'publish' ), true ) && '' === get_post_field( 'post_password', $id ) );
		add_filter( 'greendawn_core_guide_import_reference', $references, 10, 2 );
		$changes            = array();
		$batch['conflicts'] = array();
		$batch['errors']    = array();
		$touched            = array();
		try {
			$topics = array();
			foreach ( $batch['package']['topics'] as $key => $definition ) {
				$term     = get_term_by( 'slug', $definition['slug'], Guides::TAXONOMY );
				$inserted = $term ? array( 'term_id' => $term->term_id ) : wp_insert_term( $definition['name'], Guides::TAXONOMY, array( 'slug' => $definition['slug'] ) );
				if ( is_wp_error( $inserted ) ) {
					throw new \RuntimeException( $inserted->get_error_message() );
				} $topics[ $key ] = (int) $inserted['term_id'];
			}
			foreach ( $batch['package']['records'] as $key => $record ) {
				if ( 'media' === $record['kind'] ) {
					$image = $this->media( $record );
					if ( is_wp_error( $image ) ) {
						throw new \RuntimeException( $image->get_error_message() );
					} $batch['ids'][ $key ] = $image;
				}
			}
			foreach ( $batch['package']['records'] as $key => $record ) {
				if ( ! isset( Guide_Fields::PREFIXES[ $record['kind'] ] ) ) {
					continue;
				}
				$id = $batch['ids'][ $key ] ?? 0;
				if ( ! $id || ! current_user_can( 'edit_post', $id ) ) {
					throw new \RuntimeException( $key . ': target unavailable.' );
				}
				if ( isset( $batch['before'][ $key ] ) && ! $batch['after'] && Guide_Import_Package::hash( $this->snapshot( $id ) ) !== Guide_Import_Package::hash( $batch['before'][ $key ] ) ) {
					throw new \RuntimeException( $key . ': the site changed after preflight. Prepare a fresh batch.' );
				}
				$occupants = $this->occupants( $batch['plan'][ $key ]['path'] );
				if ( array_diff( $occupants, array( $id ) ) ) {
					throw new \RuntimeException( $key . ': route ownership changed.' );
				}
				$incoming     = $this->resolve( $record['fields'], Guide_Fields::fields( $record['kind'] ), $batch['ids'], $topics, Guide_Fields::PREFIXES[ $record['kind'] ] );
				$assigned     = array_map( static fn( string $topic ): int => $topics[ $topic ], $record['topics'] );
				$incoming     = array_merge(
					$incoming,
					array(
						'@title'  => $record['title'],
						'@path'   => $batch['plan'][ $key ]['path'],
						'@topics' => $assigned,
					)
				);
				$current      = $this->model( $id );
				$base         = get_post_meta( $id, self::BASE, true );
				$payload_hash = Guide_Import_Package::hash( $record );
				if ( is_array( $base ) && ( $base['payload_hash'] ?? '' ) === $payload_hash ) {
					$merged = $current;
					$noop   = true;
				} else {
					$merged = $current;
					$noop   = false;
					foreach ( $incoming as $field => $value ) {
						if ( is_array( $base ) && array_key_exists( $field, $base['state'] ?? array() ) && Guide_Import_Package::hash( $current[ $field ] ?? null ) !== Guide_Import_Package::hash( $base['state'][ $field ] ) && Guide_Import_Package::hash( $current[ $field ] ?? null ) !== Guide_Import_Package::hash( $value ) ) {
							$batch['conflicts'][ $key ][] = $field;
						} else {
							$merged[ $field ] = $value;
						}
					}
				}
					$fields = array_diff_key( $merged, array_flip( array( '@title', '@path', '@topics' ) ) );
					$errors = Guide_Content::validate( $record['kind'], $fields, true, $merged['@topics'] );
				if ( ! trim( $merged['@title'] ) || $errors ) {
					throw new \RuntimeException( $key . ': ' . implode( ' ', $errors ) );
				}
					$changes[ $key ] = array(
						'id'           => $id,
						'values'       => $merged,
						'noop'         => $noop,
						'base'         => $base,
						'payload_hash' => $payload_hash,
						'status'       => in_array( get_post_status( $id ), array( 'publish', 'private', 'future' ), true ) ? get_post_status( $id ) : ( $publish ? 'publish' : 'draft' ),
					);
			}
			if ( $batch['conflicts'] && ! $keep_changes ) {
				$batch['status'] = 'conflicted';
				$this->save( $batch );
				return $batch;
			}
			$batch['status'] = 'applying';
			$this->save( $batch );
			foreach ( $changes as $key => $change ) {
				$id     = $change['id'];
				$record = $batch['package']['records'][ $key ];
				if ( $change['noop'] && get_post_status( $id ) === $change['status'] ) {
					continue; }
				if ( ! $change['noop'] ) {
					$batch['working'] = array(
						'key'    => $key,
						'id'     => $id,
						'values' => $change['values'],
						'status' => 'draft',
					);
					$this->save( $batch );
					$post_values = array(
						'ID'           => $id,
						'post_status'  => 'draft',
						'post_type'    => 'guide' === $record['kind'] ? Guides::TYPE : 'page',
						'post_title'   => $change['values']['@title'],
						'post_name'    => basename( trim( $change['values']['@path'], '/' ) ),
						'post_parent'  => 'region' === $record['kind'] && ! str_starts_with( $change['values']['@path'], '/areas/' ) ? (int) get_post_field( 'post_parent', $id ) : ( $batch['ids'][ $record['parent'] ] ?? 0 ),
						'post_content' => '',
						'post_excerpt' => '',
					);
					$post        = wp_update_post( wp_slash( $post_values ), true );
					if ( is_wp_error( $post ) ) {
						throw new \RuntimeException( $post->get_error_message() );
					}
					if ( 'guide' !== $record['kind'] ) {
						update_post_meta( $id, '_wp_page_template', Guides::TEMPLATES[ $record['kind'] ] );
					}
					wp_set_object_terms( $id, $change['values']['@topics'], Guides::TAXONOMY );
					$result = Guide_Content::write( $id, array_diff_key( $change['values'], array_flip( array( '@title', '@path', '@topics' ) ) ) );
					if ( is_wp_error( $result ) ) {
						throw new \RuntimeException( $result->get_error_message() );
					}
					update_post_meta( $id, self::KEY, $key );
					$state = $this->model( $id );
					foreach ( $batch['conflicts'][ $key ] ?? array() as $field ) {
						$state[ $field ] = $change['base']['state'][ $field ];
					}
					update_post_meta(
						$id,
						self::BASE,
						wp_slash(
							array(
								'payload_hash' => $change['payload_hash'],
								'state'        => $state,
							)
						)
					);
				}
				unset( $batch['working'] );
				$touched[ $key ]        = true;
				$batch['after'][ $key ] = Guide_Import_Package::hash( $this->snapshot( $id ) );
				$this->save( $batch );
				do_action( 'greendawn_core_guides_import_applied', $batch['id'], $key, $id );
			}
			foreach ( $changes as $key => $change ) {
				$id     = $change['id'];
				$status = $change['status'];
				if ( $change['noop'] && get_post_status( $id ) === $status ) {
					continue; }
				if ( get_post_status( $id ) !== $status ) {
					$update = array(
						'ID'          => $id,
						'post_status' => $status,
					);
					if ( isset( $batch['created_ids'][ $key ] ) && 'publish' === $status ) {
						$update['post_date']     = current_time( 'mysql' );
						$update['post_date_gmt'] = current_time( 'mysql', true );
					}
					$batch['working'] = array(
						'key'    => $key,
						'id'     => $id,
						'values' => $this->model( $id ),
						'status' => $status,
					);
					$this->save( $batch );
					wp_update_post( $update );
					if ( get_post_status( $id ) !== $status ) {
						throw new \RuntimeException( $key . ': publication validation blocked the record.' );
					}
				}
				unset( $batch['working'] );
				Guides::commit( $id );
				$batch['after'][ $key ] = Guide_Import_Package::hash( $this->snapshot( $id ) );
				$this->save( $batch );
			}
			$redirects = get_option( 'greendawn_core_guides_redirects', array() );
			foreach ( $batch['plan'] as $key => $plan ) {
				if ( $plan['conversion'] && 'publish' === get_post_status( $batch['ids'][ $key ] ) && 'publish' === $batch['before'][ $key ]['post']['post_status'] ) {
					$from = wp_parse_url( $plan['from'], PHP_URL_PATH );
					$to   = wp_parse_url( get_permalink( $batch['ids'][ $key ] ), PHP_URL_PATH );
					if ( $from && $from !== $to ) {
						$redirects[ $from ] = array(
							'id'    => $batch['ids'][ $key ],
							'batch' => $batch['id'],
						);
					}
				}
			}
			update_option( 'greendawn_core_guides_redirects', $redirects, false );
			$batch['status'] = 'applied';
			$batch['log'][]  = $publish ? 'Complete records published; existing protected statuses preserved.' : 'Fields finalised as drafts; existing published records retain their prior status.';
			$this->save( $batch );
			return $batch;
		} catch ( \Throwable $error ) {
			$batch['errors'][] = $error->getMessage();
			$batch['status']   = 'interrupted';
			$this->save( $batch );
			if ( $touched || ! empty( $batch['working'] ) ) {
				$batch = $this->restore( $batch, array_keys( $touched ) );
			}
			return $batch;
		} finally {
			remove_filter( 'greendawn_core_guide_import_reference', $references, 10 );
			delete_option( self::LOCK );
		}
	}

	/**
	 * Restore only records whose managed values still match the batch's last checkpoint.
	 *
	 * @param array $batch Administrative batch checkpoint.
	 * @param array $keys Record identities to restore.
	 */
	private function restore( array $batch, array $keys ): array {
		if ( ! empty( $batch['working'] ) ) {
			$working       = $batch['working'];
			$key           = $working['key'];
			$id            = $working['id'];
			$kind          = $batch['package']['records'][ $key ]['kind'];
			$expected_type = 'guide' === $kind ? Guides::TYPE : 'page';
			if ( Guide_Import_Package::hash( $this->model( $id ) ) === Guide_Import_Package::hash( $working['values'] ) && get_post_type( $id ) === $expected_type && get_post_status( $id ) === $working['status'] && '' === get_post_field( 'post_content', $id ) && '' === get_post_field( 'post_excerpt', $id ) ) {
				$batch['after'][ $key ] = Guide_Import_Package::hash( $this->snapshot( $id ) );
				$keys[]                 = $key;
				unset( $batch['working'] );
			} elseif ( Guide_Import_Package::hash( $this->snapshot( $id ) ) === Guide_Import_Package::hash( $batch['before'][ $key ] ) ) {
				unset( $batch['working'] );
			} else {
				$batch['conflicts'][ $key ][] = 'interrupted field write: review the original snapshot before restoring this record'; }
		}
		$restored_ids = array();
		foreach ( array_reverse( array_unique( $keys ) ) as $key ) {
			$id = $batch['ids'][ $key ];
			if ( ! isset( $batch['after'][ $key ] ) || Guide_Import_Package::hash( $this->snapshot( $id ) ) !== $batch['after'][ $key ] ) {
				$batch['conflicts'][ $key ][] = 'rollback: record changed after the checkpoint';
				continue;
			}
			$before = $batch['before'][ $key ];
			if ( isset( $batch['created_ids'][ $key ] ) ) {
				wp_update_post(
					array(
						'ID'          => $id,
						'post_status' => 'draft',
					)
				);
				if ( 'draft' !== get_post_status( $id ) ) {
					$batch['conflicts'][ $key ][] = 'rollback: could not return the created record to draft';
					continue;
				}
				$restored_ids[]         = $id;
				$batch['after'][ $key ] = Guide_Import_Package::hash( $this->snapshot( $id ) );
				continue;
			}
			$restore_post = array_merge(
				array(
					'ID'          => $id,
					'post_status' => 'draft',
				),
				array_diff_key( $before['post'], array_flip( array( 'post_status' ) ) )
			);
			wp_update_post( wp_slash( $restore_post ) );
			foreach ( array_keys( get_post_meta( $id ) ) as $meta ) {
				if ( Guides::owned_key( $meta ) || in_array( $meta, array( '_wp_page_template', self::KEY, self::BASE ), true ) ) {
					delete_post_meta( $id, $meta );
				}
			}
			foreach ( $before['meta'] as $meta => $values ) {
				foreach ( $values as $value ) {
					add_post_meta( $id, $meta, wp_slash( $value ) );
				}
			}
			wp_set_object_terms( $id, $before['topics'], Guides::TAXONOMY );
			if ( function_exists( 'acf_flush_value_cache' ) ) {
				foreach ( Guide_Fields::fields( Guide_Content::kind( $id ) ) as $field ) {
					acf_flush_value_cache( $id, $field['name'] );
				}
			}
			wp_update_post(
				array(
					'ID'          => $id,
					'post_status' => $before['post']['post_status'],
				)
			);
			if ( Guide_Import_Package::hash( $this->snapshot( $id ) ) !== Guide_Import_Package::hash( $before ) ) {
				$batch['conflicts'][ $key ][] = 'rollback: restored values did not match the original snapshot';
				continue;
			}
			$restored_ids[] = $id;
			Guides::commit( $id );
		}
		$redirects = get_option( 'greendawn_core_guides_redirects', array() );
		foreach ( $redirects as $path => $redirect ) {
			if ( $redirect['batch'] === $batch['id'] && in_array( $redirect['id'], $restored_ids, true ) ) {
				unset( $redirects[ $path ] );
			}
		}
		update_option( 'greendawn_core_guides_redirects', $redirects, false );
		$batch['status'] = $batch['conflicts'] ? 'rollback-conflicted' : 'rolled-back';
		$this->save( $batch );
		return $batch;
	}

	/**
	 * Restore an authorised batch with concurrent-edit protection.
	 *
	 * @param string $batch_id Batch identity.
	 * @return array|\WP_Error
	 */
	public function rollback( string $batch_id ) {
		$batch = $this->batch( $batch_id );
		if ( is_wp_error( $batch ) ) {
			return $batch;
		}
		$existing = get_option( self::LOCK );
		if ( $existing && ( $existing['batch'] !== $batch_id || time() - $existing['time'] < 600 ) ) {
			return new \WP_Error( 'greendawn_import_locked', __( 'Wait for the active import. Recovery is available after ten minutes for an interrupted batch.', 'greendawn' ) );
		}
		if ( $existing ) {
			delete_option( self::LOCK );
		}
		$lock = $this->acquire( $batch );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		try {
			return $this->restore( $batch, array_keys( $batch['after'] ) );
		} finally {
			delete_option( self::LOCK );
		}
	}

	/**
	 * Approved exact old paths redirect directly to the current public destination.
	 */
	public function redirect(): void {
		if ( ! in_array( $_SERVER['REQUEST_METHOD'] ?? '', array( 'GET', 'HEAD' ), true ) || is_admin() ) {
			return;
		}
		$path     = wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact lookup only; never rendered or used as a target.
		$redirect = get_option( 'greendawn_core_guides_redirects', array() )[ $path ] ?? null;
		if ( ! $redirect || 'publish' !== get_post_status( $redirect['id'] ) || get_post_field( 'post_password', $redirect['id'] ) ) {
			return;
		}
		$target = get_permalink( $redirect['id'] );
		if ( wp_parse_url( $target, PHP_URL_PATH ) === $path || wp_parse_url( $target, PHP_URL_HOST ) !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
			return;
		}
		$query = wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_QUERY ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Preserved as a query on a verified local target; wp_safe_redirect sanitises the header.
		if ( is_string( $query ) && ! preg_match( '/[\r\n]/', $query ) && '' !== $query ) {
			$target .= ( str_contains( $target, '?' ) ? '&' : '?' ) . $query; }
		wp_safe_redirect( $target, 301, 'Greendawn Guides' );
		exit;
	}
}
