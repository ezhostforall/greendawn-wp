<?php
/**
 * Strict portable WXR contract. No database writes or remote requests.
 *
 * @package Greendawn_Core
 */

namespace Greendawn_Core\Modules;

defined( 'ABSPATH' ) || exit;

/** Validates the small, explicitly marked Greendawn content pack. */
final class Guide_Import_Package {
	public const META      = '_greendawn_guides_payload';
	public const DATASET   = 'greendawn-guides';
	public const MAX_BYTES = 2097152;

	/**
	 * Hash portable values independently of associative key order.
	 *
	 * @param mixed $value Value to validate or hash.
	 */
	public static function hash( $value ): string {
		$sort = static function ( $item ) use ( &$sort ) {
			if ( is_array( $item ) ) {
				if ( ! array_is_list( $item ) ) {
					ksort( $item );
				}
				$item = array_map( $sort, $item );
			}
			return $item;
		};
		return hash( 'sha256', wp_json_encode( $sort( $value ) ) );
	}

	/**
	 * Read the marked JSON payload from one native WXR item.
	 *
	 * @param array $post Native WXR item.
	 * @return array|\WP_Error
	 */
	public static function payload( array $post ) {
		foreach ( $post['postmeta'] ?? array() as $meta ) {
			if ( self::META === ( $meta['key'] ?? '' ) ) {
				if ( ! is_string( $meta['value'] ) || strlen( $meta['value'] ) > self::MAX_BYTES ) {
					break;
				}
				$data = json_decode( $meta['value'], true, 30 );
				return is_array( $data ) ? $data : new \WP_Error( 'greendawn_import_payload', __( 'The portable payload is not valid JSON.', 'greendawn' ) );
			}
		}
		return new \WP_Error( 'greendawn_import_payload', __( 'Every package item needs its portable payload.', 'greendawn' ) );
	}

	/**
	 * Parse bounded, entity-free WXR without external access.
	 *
	 * @param string $xml Uploaded WXR bytes.
	 * @return array|\WP_Error
	 */
	public static function parse( string $xml ) {
		if ( strlen( $xml ) > self::MAX_BYTES || preg_match( '/<!\s*(DOCTYPE|ENTITY)/i', $xml ) || ! class_exists( '\DOMDocument' ) ) {
			return new \WP_Error( 'greendawn_import_xml', __( 'Use a WXR file under 2 MB, without DTDs or entities. PHP DOM is required.', 'greendawn' ) );
		}
		$previous = libxml_use_internal_errors( true );
		try {
			$document = new \DOMDocument();
			if ( ! $document->loadXML( $xml, LIBXML_NONET ) ) {
				return new \WP_Error( 'greendawn_import_xml', __( 'The XML could not be parsed.', 'greendawn' ) );
			}
			$xpath = new \DOMXPath( $document );
			$xpath->registerNamespace( 'wp', 'http://wordpress.org/export/1.2/' );
			$posts = array();
			foreach ( $xpath->query( '/rss/channel/item' ) as $item ) {
				$meta = array();
				foreach ( $xpath->query( './wp:postmeta', $item ) as $row ) {
					$meta[] = array(
						'key'   => $xpath->evaluate( 'string(wp:meta_key)', $row ),
						'value' => $xpath->evaluate( 'string(wp:meta_value)', $row ),
					);
				}
				$posts[] = array(
					'post_id'   => (int) $xpath->evaluate( 'string(wp:post_id)', $item ),
					'post_type' => $xpath->evaluate( 'string(wp:post_type)', $item ),
					'postmeta'  => $meta,
				);
			}
			return self::from_posts( $posts );
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
		}
	}

	/**
	 * Validate all parsed native items against the portable contract.
	 *
	 * @param array $posts Parsed native WXR records.
	 * @return array|\WP_Error
	 */
	public static function from_posts( array $posts ) {
		if ( ! $posts || count( $posts ) > 60 ) {
			return new \WP_Error( 'greendawn_import_count', __( 'The package needs between one and sixty items.', 'greendawn' ) );
		}
		$records = array();
		$ids     = array();
		$topics  = null;
		foreach ( $posts as $post ) {
			$data = self::payload( $post );
			if ( is_wp_error( $data ) ) {
				return $data;
			}
			foreach ( array( 'key', 'kind', 'title', 'path', 'parent' ) as $required ) {
				if ( ! is_string( $data[ $required ] ?? null ) ) {
					return new \WP_Error( 'greendawn_import_record', __( 'Record identity and routes must be text.', 'greendawn' ) );
				}
			}
			$allowed = array( 'dataset', 'format', 'schema', 'revision', 'topics', 'topic_definitions', 'key', 'kind', 'title', 'path', 'parent', 'fields', 'asset', 'sha256', 'relative', 'source_url', 'alt' );
			if ( array_diff( array( 'key', 'kind', 'title', 'path', 'parent', 'fields', 'topics', 'topic_definitions' ), array_keys( $data ) ) || ! is_string( $data['kind'] ?? null ) || array_diff( array_keys( $data ), $allowed ) || self::DATASET !== ( $data['dataset'] ?? '' ) || 1 !== ( $data['format'] ?? 0 ) || Guide_Fields::VERSION !== ( $data['schema'] ?? '' ) || ! preg_match( '/^(guide:G[0-9]{2}|region:R[0-9]{2}|hub:guides|container:areas|media:engineers)$/D', $data['key'] ?? '' ) || isset( $records[ $data['key'] ] ) || empty( $post['post_id'] ) || (int) $post['post_id'] < 1 || isset( $ids[ $post['post_id'] ] ) ) {
				return new \WP_Error( 'greendawn_import_identity', __( 'Unsupported schema, duplicate identity or unexpected package metadata.', 'greendawn' ) );
			}
			if ( ! is_array( $data['topic_definitions'] ?? null ) || count( $data['topic_definitions'] ) > 20 ) {
				return new \WP_Error( 'greendawn_import_topics', __( 'Invalid package topic definitions.', 'greendawn' ) );
			}
			// Definitions are repeated in each transport item; they must agree exactly.
			if ( null === $topics ) {
				$topics = $data['topic_definitions'];
			} elseif ( self::hash( $topics ) !== self::hash( $data['topic_definitions'] ) ) {
				return new \WP_Error( 'greendawn_import_topics', __( 'Topic definitions disagree across package items.', 'greendawn' ) );
			}
				$expected = 'guide' === $data['kind'] ? Guides::TYPE : ( 'media' === $data['kind'] ? 'attachment' : 'page' );
			if ( $expected !== $post['post_type'] || ! is_string( $data['title'] ?? null ) || '' === trim( $data['title'] ) || strlen( $data['title'] ) > 250 || ! is_array( $data['fields'] ?? null ) ) {
				return new \WP_Error( 'greendawn_import_record', __( 'The item type, title or fields are invalid.', 'greendawn' ) );
			}
				$data['source_id']       = (int) $post['post_id'];
				$ids[ $post['post_id'] ] = true;
				$records[ $data['key'] ] = $data;
		}
		$topic_keys = array();
		foreach ( $topics as $topic ) {
			if ( ! is_array( $topic ) || ! is_string( $topic['key'] ?? null ) || ! is_string( $topic['slug'] ?? null ) || ! is_string( $topic['name'] ?? null ) || strlen( $topic['name'] ) > 200 || array_diff( array_keys( $topic ), array( 'key', 'slug', 'name' ) ) || ! preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $topic['slug'] ?? '' ) || ( 'topic:' . $topic['slug'] ) !== ( $topic['key'] ?? '' ) || empty( $topic['name'] ) || isset( $topic_keys[ $topic['key'] ] ) ) {
				return new \WP_Error( 'greendawn_import_topics', __( 'Invalid or duplicate topic identity.', 'greendawn' ) );
			}
			$topic_keys[ $topic['key'] ] = $topic;
		}
		$paths = array();
		foreach ( $records as $key => $data ) {
			$kind = $data['kind'];
			if ( ! in_array( $kind, array( 'guide', 'region', 'hub', 'container', 'media' ), true ) || ! str_starts_with( $key, $kind . ':' ) ) {
				return new \WP_Error( 'greendawn_import_kind', __( 'The item kind does not match its identity.', 'greendawn' ) );
			}
			if ( 'media' !== $kind ) {
				if ( ! preg_match( '~^/(?:[a-z0-9]+(?:-[a-z0-9]+)*/)+$~D', $data['path'] ?? '' ) || isset( $paths[ $data['path'] ] ) ) {
					return new \WP_Error( 'greendawn_import_route', __( 'Invalid or duplicate target path.', 'greendawn' ) );
				}
				if ( ( 'guide' === $kind && ! preg_match( '~^/' . preg_quote( Guides::BASE, '~' ) . '/[^/]+/$~D', $data['path'] ) ) || ( 'hub' === $kind && '/' . Guides::BASE . '/' !== $data['path'] ) || ( 'container' === $kind && '/areas/' !== $data['path'] ) || ( 'region' === $kind && ! preg_match( '~^/areas/[^/]+/$~D', $data['path'] ) ) ) {
					return new \WP_Error( 'greendawn_import_route', __( 'The route is outside the current content areas. Use the updated pack with the hub and Guides under /guidance/.', 'greendawn' ) );
				}
				$paths[ $data['path'] ] = true;
			}
			if ( 'region' === $kind && ( 'container:areas' !== ( $data['parent'] ?? '' ) || ! isset( $records['container:areas'] ) ) ) {
				return new \WP_Error( 'greendawn_import_parent', __( 'Regional pages need the routing parent record.', 'greendawn' ) );
			}
			if ( 'media' === $kind && ( ! is_string( $data['alt'] ?? null ) || '' === trim( $data['alt'] ?? '' ) || ! is_string( $data['sha256'] ?? null ) || 'engineers' !== ( $data['asset'] ?? '' ) || ! preg_match( '/^[a-f0-9]{64}$/D', $data['sha256'] ?? '' ) || '2026/11/greendawn-engineers-electrical-distribution-1200.webp' !== ( $data['relative'] ?? '' ) ) ) {
				return new \WP_Error( 'greendawn_import_media', __( 'Unrecognised approved media reference.', 'greendawn' ) );
			}
			if ( ! is_array( $data['topics'] ) || array_filter( $data['topics'], static fn( $topic ): bool => ! is_string( $topic ) ) || array_diff( $data['topics'], array_keys( $topic_keys ) ) ) {
				return new \WP_Error( 'greendawn_import_topics', __( 'Unknown assigned topic.', 'greendawn' ) );
			}
			if ( isset( Guide_Fields::PREFIXES[ $kind ] ) ) {
				$errors = self::fields( $data['fields'], Guide_Fields::fields( $kind ), $records, $topic_keys, Guide_Fields::PREFIXES[ $kind ] );
				if ( $errors ) {
					return new \WP_Error( 'greendawn_import_fields', $key . ': ' . implode( ' ', $errors ) );
				}
			} elseif ( $data['fields'] ) {
				return new \WP_Error( 'greendawn_import_fields', __( 'Routing and media records do not accept content fields.', 'greendawn' ) );
			}
		}
		return array(
			'records' => $records,
			'topics'  => $topic_keys,
			'hash'    => self::hash( $records ),
		);
	}

	/**
	 * Validate canonical fields recursively, rejecting arbitrary native IDs and extra row keys.
	 *
	 * @param array  $values Proposed canonical field values.
	 * @param array  $definitions Canonical field definitions.
	 * @param array  $records Portable record map.
	 * @param array  $topics Topic definitions or resolved IDs.
	 * @param string $prefix Top-level canonical field prefix.
	 */
	private static function fields( array $values, array $definitions, array $records, array $topics, string $prefix = '' ): array {
		$errors  = array();
		$allowed = array();
		foreach ( $definitions as $field ) {
			$name      = $prefix ? substr( $field['name'], strlen( $prefix ) ) : $field['name'];
			$allowed[] = $name;
			if ( ! array_key_exists( $name, $values ) ) {
				continue;
			}
			$value = $values[ $name ];
			$type  = $field['type'];
			if ( 'repeater' === $type ) {
				if ( ! is_array( $value ) || count( $value ) > $field['max'] ) {
					$errors[] = $name . ': invalid rows.';
					continue;
				}
				foreach ( $value as $row ) {
					$errors = array_merge( $errors, is_array( $row ) ? self::fields( $row, $field['sub_fields'], $records, $topics ) : array( $name . ': invalid row.' ) );
				}
			} elseif ( 'relationship' === $type || ( 'taxonomy' === $type && ! empty( $field['multiple'] ) ) ) {
				if ( ! is_array( $value ) || count( $value ) > ( $field['max'] ?? 100 ) ) {
					$errors[] = $name . ': invalid reference list.';
					continue;
				}
				foreach ( $value as $ref ) {
					if ( ! self::reference( $ref, 'taxonomy' === $type ? 'topic' : 'guide', $records, $topics ) ) {
						$errors[] = $name . ': unavailable reference.';
					}
				}
			} elseif ( in_array( $type, array( 'image', 'post_object', 'taxonomy' ), true ) ) {
				if ( 0 !== $value && '' !== $value && ! self::reference( $value, 'image' === $type ? 'media' : ( 'taxonomy' === $type ? 'topic' : 'guide' ), $records, $topics ) ) {
					$errors[] = $name . ': invalid portable reference.';
				}
			} elseif ( ! is_string( $value ) || strlen( $value ) > 60000 ) {
				$errors[] = $name . ': invalid text.';
			} elseif ( 'url' === $type && str_starts_with( $value, 'site:/' ) ) {
				if ( ! preg_match( '~^site:/[a-zA-Z0-9/_?&=.#%\~-]*$~D', $value ) ) {
					$errors[] = $name . ': invalid site URL.';
				}
			} else {
				$errors = array_merge( $errors, Guide_Content::field_errors( $value, $field ) );
			}
		}
		if ( array_diff( array_keys( $values ), $allowed ) ) {
			$errors[] = 'Unknown field or row key.';
		}
		return $errors;
	}

	/**
	 * Check a typed portable reference against the package.
	 *
	 * @param mixed  $ref Typed portable reference.
	 * @param string $kind Expected record kind.
	 * @param array  $records Portable record map.
	 * @param array  $topics Topic definitions or resolved IDs.
	 */
	private static function reference( $ref, string $kind, array $records, array $topics ): bool {
		return is_string( $ref ) && str_starts_with( $ref, $kind . ':' ) && ( 'topic' === $kind ? isset( $topics[ $ref ] ) : isset( $records[ $ref ] ) && $records[ $ref ]['kind'] === $kind );
	}
}
