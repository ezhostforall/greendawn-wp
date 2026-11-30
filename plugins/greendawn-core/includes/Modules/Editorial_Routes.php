<?php
/**
 * Exact legacy editorial URLs, without redirecting native blog categories or posts.
 *
 * @package Greendawn_Core
 */

namespace Greendawn_Core\Modules;

defined( 'ABSPATH' ) || exit;

/** Route changes use native record identities and current public permalinks. */
final class Editorial_Routes implements Module_Interface {

	/** Run before optional SEO redirects and WordPress's approximate URL guessing. */
	public function register(): void {
		add_action( 'template_redirect', array( $this, 'redirect' ), 0 );
		add_filter( 'do_redirect_guess_404_permalink', array( $this, 'allow_guess' ) );
	}

	/**
	 * A missing legacy Guide must not be guessed to hidden or unrelated content.
	 *
	 * @param bool $allow Existing WordPress decision.
	 */
	public function allow_guess( bool $allow ): bool {
		return is_404() && preg_match( '~^guides/[^/]+/?$~D', $GLOBALS['wp']->request ) ? false : $allow;
	}

	/** The assigned Posts page owns the index URL, independently of its slug. */
	public static function posts_url(): string {
		$id = (int) get_option( 'page_for_posts' );
		return $id && 'publish' === get_post_status( $id ) ? get_permalink( $id ) : home_url( '/blog/' );
	}

	/**
	 * Only unresolved exact legacy paths qualify; existing public routes win.
	 *
	 * @param string $path WordPress-relative request path, without query parameters.
	 */
	public function destination( string $path ): string {
		if ( ! is_404() || ! get_option( 'permalink_structure' ) ) {
			return '';
		}
		$path = trim( $path, '/' );
		if ( preg_match( '~^guides/([a-z0-9-]+)$~D', $path, $match ) ) {
			$post = get_page_by_path( $match[1], OBJECT, Guides::TYPE );
			if ( $post && 'publish' === $post->post_status && '' === $post->post_password ) {
				return get_permalink( $post );
			}
		}
		if ( preg_match( '~^blog(?:/page/([1-9][0-9]*))?$~D', $path, $match ) ) {
			$id = (int) get_option( 'page_for_posts' );
			if ( 'page' !== get_option( 'show_on_front' ) || ! $id || 'publish' !== get_post_status( $id ) || get_post_field( 'post_password', $id ) || 'blog' === get_page_uri( $id ) ) {
				return '';
			}
			$url = get_permalink( $id );
			return empty( $match[1] ) || '1' === $match[1] ? $url : user_trailingslashit( trailingslashit( $url ) . 'page/' . $match[1], 'paged' );
		}
		return '';
	}

	/** Preserve attribution on direct local 301s; never redirect submissions or feeds. */
	public function redirect(): void {
		if ( is_admin() || is_preview() || is_feed() || ! in_array( $_SERVER['REQUEST_METHOD'] ?? '', array( 'GET', 'HEAD' ), true ) ) {
			return;
		}
		$target = $this->destination( $GLOBALS['wp']->request );
		if ( ! $target || wp_parse_url( $target, PHP_URL_HOST ) !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only query preserved on a verified local URL; wp_safe_redirect sanitises the header.
		$query = wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_QUERY );
		if ( is_string( $query ) && '' !== $query && ! preg_match( '/[\r\n]/', $query ) ) {
			$target .= ( str_contains( $target, '?' ) ? '&' : '?' ) . $query;
		}
		wp_safe_redirect( $target, 301, 'Greendawn editorial routes' );
		exit;
	}
}
