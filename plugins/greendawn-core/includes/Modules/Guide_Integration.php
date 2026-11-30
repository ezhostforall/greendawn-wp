<?php
/**
 * Guides SEO and navigation adapters. Rank Math remains the sole SEO renderer.
 *
 * @package Greendawn_Core
 */

namespace Greendawn_Core\Modules;

defined( 'ABSPATH' ) || exit;

/** Scoped integration hooks; no output, stored SEO settings or new endpoints. */
final class Guide_Integration implements Module_Interface {
	/** Register optional integrations without requiring Rank Math to be installed. */
	public function register(): void {
		add_filter( 'rank_math/json_ld', array( $this, 'schema' ), 99 );
		add_filter( 'rank_math/schema/add_global_entities', array( $this, 'global_entities' ) );
		add_filter( 'rank_math/frontend/description', array( $this, 'description' ), 99 );
		add_filter( 'rank_math/frontend/robots', array( $this, 'robots' ), 99 );
		add_filter( 'rank_math/frontend/canonical', array( $this, 'canonical' ), 99 );
		add_filter( 'rank_math/frontend/breadcrumb/items', array( $this, 'breadcrumbs' ) );
		add_filter( 'greendawn_breadcrumb_items', array( $this, 'breadcrumbs' ) );
		add_filter( 'rank_math/sitemap/entry', array( $this, 'sitemap_entry' ), 10, 3 );
		add_filter( 'rank_math/opengraph/facebook/image_array', array( $this, 'social_image' ), 99 );
		add_filter( 'rank_math/opengraph/twitter/image_array', array( $this, 'social_image' ), 99 );
		add_filter( 'rank_math/opengraph/facebook/article_author', array( $this, 'social_author' ), 99 );
		add_filter( 'rank_math/opengraph/twitter/twitter_creator', array( $this, 'social_author' ), 99 );
		add_filter( 'rank_math/acf/config', array( $this, 'analysis_config' ) );
	}

	/** Public current-record data only, including when an editor is signed in. */
	private function context(): array {
		if ( ! is_singular( array( Guides::TYPE, 'page' ) ) || is_preview() ) {
			return array();
		}
		$id   = get_queried_object_id();
		$post = get_post( $id );
		$kind = Guide_Content::kind( $id );
		if ( ! $kind || ! $post || 'publish' !== $post->post_status || '' !== $post->post_password ) {
			return array();
		}
		$data = 'guide' === $kind ? Guide_Content::public_data( $id ) : Guide_Content::read( $id );
		return array_merge(
			$data,
			array(
				'_kind' => $kind,
				'_id'   => $id,
			)
		);
	}

	/** Published hub Page, never an assumed or competing archive URL. */
	private function hub(): ?\WP_Post {
		$pages = get_posts(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'has_password'   => false,
				'posts_per_page' => 1,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Scoped hub lookup.
				'meta_key'       => '_wp_page_template',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Scoped hub lookup.
				'meta_value'     => Guides::TEMPLATES['hub'],
			)
		); // phpcs:ignore WordPress.DB.SlowDBQuery -- One public template lookup, cached by WordPress.
		return $pages ? $pages[0] : null;
	}

	/**
	 * Shared visible and Rank Math breadcrumb context, without thin topic archives.
	 *
	 * @param array $items Existing breadcrumb items.
	 */
	public function breadcrumbs( array $items ): array {
		if ( ! is_singular( Guides::TYPE ) ) {
			return $items;
		}
		$hub = $this->hub();
		if ( ! $hub ) {
			return $items;
		}
		$url = get_permalink( $hub );
		foreach ( $items as $item ) {
			if ( ! empty( $item[1] ) && untrailingslashit( $item[1] ) === untrailingslashit( $url ) ) {
				return $items;
			}
		}
		array_splice( $items, max( 0, count( $items ) - 1 ), 0, array( array( get_the_title( $hub ), $url ) ) );
		return $items;
	}

	/** Hub query variants are navigation states, not separate indexable pages. */
	private function filtered_hub(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only URL state; never changes content.
		return is_page_template( Guides::TEMPLATES['hub'] ) && ( isset( $_GET['guide_search'] ) || isset( $_GET['guide_topic'] ) || isset( $_GET['guide_page'] ) );
	}

	/**
	 * Add noindex without weakening staging or editor-configured restrictions.
	 *
	 * @param array $robots Rank Math directives.
	 */
	public function robots( array $robots ): array {
		if ( $this->filtered_hub() ) {
			$robots['index'] = 'noindex';
		}
		return $robots;
	}

	/**
	 * Canonicalise filters to the owning Page; preserve explicit Rank Math overrides.
	 *
	 * @param string $canonical Rank Math canonical.
	 */
	public function canonical( string $canonical ): string {
		return $this->filtered_hub() && ! get_post_meta( get_queried_object_id(), 'rank_math_canonical_url', true ) ? get_permalink( get_queried_object_id() ) : $canonical;
	}

	/**
	 * SCF intro is only a fallback when Rank Math has no description to use.
	 *
	 * @param string $description Existing SEO description.
	 */
	public function description( string $description ): string {
		$data = $this->context();
		return '' === trim( $description ) && $data ? wp_strip_all_tags( $data['intro'] ?? '' ) : $description;
	}

	/**
	 * SCF image fallback; explicit social images and native thumbnails retain priority.
	 *
	 * @param mixed $attachment Existing image metadata, or an empty string.
	 * @return mixed
	 */
	public function social_image( $attachment ) {
		$data = $this->context();
		if ( ! $data || empty( $data['image'] ) || has_post_thumbnail( $data['_id'] ) || get_post_meta( $data['_id'], 'rank_math_facebook_image', true ) || get_post_meta( $data['_id'], 'rank_math_twitter_image', true ) || get_post_meta( $data['_id'], 'rank_math_facebook_image_id', true ) || get_post_meta( $data['_id'], 'rank_math_twitter_image_id', true ) ) {
			return $attachment;
		}
		$image = wp_get_attachment_image_src( $data['image'], 'full' );
		return $image ? array(
			'url'    => $image[0],
			'width'  => $image[1],
			'height' => $image[2],
			'alt'    => get_post_meta( $data['image'], '_wp_attachment_image_alt', true ),
		) : $attachment;
	}

	/**
	 * Use configured company profiles rather than the publishing editor's accounts.
	 *
	 * @param mixed $profile Native author profile.
	 * @return mixed
	 */
	public function social_author( $profile ) {
		if ( ! $this->context() ) {
			return $profile;
		}
		if ( ! class_exists( '\\RankMath\\Helper' ) ) {
			return '';
		}
		if ( 'rank_math/opengraph/twitter/twitter_creator' === current_filter() ) {
			$handle = \RankMath\Helper::get_settings( 'titles.twitter_author_names', '' );
			return is_string( $handle ) && '' !== trim( $handle ) ? '@' . ltrim( trim( $handle ), '@' ) : '';
		}
		return \RankMath\Helper::get_settings( 'titles.facebook_author_urls', '' );
	}

	/**
	 * Defence in depth for public sitemap entries, regardless of the current user.
	 *
	 * @param mixed  $url Sitemap entry or false.
	 * @param string $type Sitemap object kind.
	 * @param mixed  $record Record represented by this entry.
	 * @return mixed
	 */
	public function sitemap_entry( $url, string $type, $record ) {
		if ( 'post' === $type && $record instanceof \WP_Post && Guide_Content::kind( $record->ID ) && ( 'publish' !== $record->post_status || '' !== $record->post_password ) ) {
			return false;
		}
		return $url;
	}

	/**
	 * Use Rank Math's native SCF/ACF analyser; label existing field headings correctly.
	 *
	 * @param array $config Native analyser configuration.
	 */
	public function analysis_config( array $config ): array {
		if ( ! Guide_Content::kind( (int) get_the_ID() ) ) {
			return $config;
		}
		$headings = array(
			'field_greendawn_guide_sections_heading'     => 2,
			'field_greendawn_guides_hub_heading'         => 1,
			'field_greendawn_guides_hub_trust_heading'   => 2,
			'field_greendawn_guides_hub_enquiry_heading' => 2,
			'field_greendawn_region_heading'             => 1,
			'field_greendawn_region_considerations_heading' => 3,
			'field_greendawn_region_services_title'      => 3,
			'field_greendawn_region_proof_heading'       => 2,
		);
		foreach ( array_values( Guide_Fields::PREFIXES ) as $prefix ) {
			$headings[ 'field_' . $prefix . 'cta_heading' ] = 2;
		}
		$config['headlines'] = array_merge( $config['headlines'] ?? array(), $headings );
		return $config;
	}

	/**
	 * Corporate author/provider uses the existing organisation node where available.
	 *
	 * @param array $graph Rank Math graph, modified in place only within our scope.
	 */
	private function organisation( array &$graph ): array {
		foreach ( $graph as &$entity ) {
			if ( is_array( $entity ) && array_intersect( array( 'Organization', 'Corporation', 'LocalBusiness' ), (array) ( $entity['@type'] ?? array() ) ) && ! empty( $entity['@id'] ) ) {
				if ( in_array( 'Person', (array) $entity['@type'], true ) ) {
					$entity['@type'] = array_values( array_diff( (array) $entity['@type'], array( 'Person' ) ) );
					$entity['name']  = Guide_Content::AUTHOR;
				}
				$entity['legalName'] = Guide_Content::AUTHOR;
				return array(
					'@id'  => $entity['@id'],
					'name' => Guide_Content::AUTHOR,
				);
			}
		}
		unset( $entity );
		$graph['greendawnOrganization'] = array(
			'@type' => 'Organization',
			'@id'   => home_url( '/#organization' ),
			'name'  => Guide_Content::AUTHOR,
			'url'   => home_url( '/' ),
		);
		return array(
			'@id'  => $graph['greendawnOrganization']['@id'],
			'name' => Guide_Content::AUTHOR,
		);
	}

	/**
	 * Let Rank Math supply its native site/publisher graph for the new CPT.
	 *
	 * @param mixed $enabled Existing plugin decision.
	 * @return mixed
	 */
	public function global_entities( $enabled ) {
		$data = $this->context();
		return $data && 'off' !== get_post_meta( $data['_id'], 'rank_math_rich_snippet', true ) ? true : $enabled;
	}

	/**
	 * Extend one Rank Math graph; replace incompatible primary schema on our records.
	 *
	 * @param array $graph Rank Math entities.
	 */
	public function schema( array $graph ): array {
		$data = $this->context();
		if ( ! $data || 'off' === get_post_meta( $data['_id'], 'rank_math_rich_snippet', true ) ) {
			return $graph;
		}
		$id           = $data['_id'];
		$kind         = $data['_kind'];
		$organisation = $this->organisation( $graph );
		foreach ( $graph as $key => $entity ) {
			if ( 'ProfilePage' === $key || ( is_array( $entity ) && array_intersect( array( 'Person', 'Article', 'BlogPosting', 'NewsArticle', 'Service', 'Product', 'Event' ), (array) ( $entity['@type'] ?? array() ) ) ) ) {
				unset( $graph[ $key ] );
			}
		}
		if ( isset( $graph['WebSite'] ) ) {
			$graph['WebSite']['publisher'] = $organisation;
		}
		$page = $graph['WebPage'] ?? array(
			'@type' => 'WebPage',
			'@id'   => get_permalink( $id ) . '#webpage',
			'url'   => get_permalink( $id ),
			'name'  => get_the_title( $id ),
		);
		$url  = $page['url'] ?? get_permalink( $id );
		unset( $page['author'] );
		$image = ! empty( $data['image'] ) ? wp_get_attachment_image_src( $data['image'], 'full' ) : false;
		if ( $image ) {
			$graph['primaryImage']      = array(
				'@type'  => 'ImageObject',
				'@id'    => $url . '#primaryimage',
				'url'    => $image[0],
				'width'  => $image[1],
				'height' => $image[2],
			);
			$page['primaryImageOfPage'] = array( '@id' => $graph['primaryImage']['@id'] );
		}
		if ( 'hub' === $kind ) {
			$page['@type'] = 'CollectionPage';
			unset( $page['mainEntity'] );
		} elseif ( 'guide' === $kind ) {
			$entity = array(
				'@type'            => 'Article',
				'@id'              => $url . '#article',
				'headline'         => get_the_title( $id ),
				'description'      => $data['intro'],
				'author'           => $organisation,
				'publisher'        => $organisation,
				'mainEntityOfPage' => array( '@id' => $page['@id'] ),
				'datePublished'    => get_post_time( DATE_W3C, true, $id ),
				'dateModified'     => get_post_modified_time( DATE_W3C, true, $id ),
			);
			if ( $image ) {
				$entity['image'] = array( '@id' => $graph['primaryImage']['@id'] );
			}
			$sources = array_values( array_filter( array_column( $data['sources'], 'url' ) ) );
			if ( $sources ) {
				$entity['citation'] = $sources;
			}
			if ( Guide_Content::valid_date( $data['reviewed_on'] ) ) {
				$page['lastReviewed'] = substr( $data['reviewed_on'], 0, 4 ) . '-' . substr( $data['reviewed_on'], 4, 2 ) . '-' . substr( $data['reviewed_on'], 6, 2 );
			}
			$graph['greendawnGuide'] = $entity;
			$page['author']          = $organisation;
			$page['mainEntity']      = array( '@id' => $entity['@id'] );
		} else {
			$entity                    = array(
				'@type'            => 'Service',
				'@id'              => $url . '#service',
				'url'              => $url,
				'name'             => $data['heading'],
				'description'      => $data['intro'],
				'provider'         => $organisation,
				'areaServed'       => array(
					'@type' => 'AdministrativeArea',
					'name'  => $data['name'],
				),
				'mainEntityOfPage' => array( '@id' => $page['@id'] ),
			);
			$graph['greendawnService'] = $entity;
			$page['mainEntity']        = array( '@id' => $entity['@id'] );
		}
		$graph['WebPage'] = $page;
		return $graph;
	}
}
