<?php
/**
 * Native posts index for the Page assigned under Settings → Reading.
 *
 * @package Greendawn
 */

defined( 'ABSPATH' ) || exit;

get_header();
$greendawn_posts_page = (int) get_option( 'page_for_posts' );
$greendawn_heading    = $greendawn_posts_page ? get_the_title( $greendawn_posts_page ) : '';
if ( '' === trim( $greendawn_heading ) ) {
	$greendawn_heading = __( 'Insights', 'greendawn' );
}
?>
<div class="blog-index greendawn-editorial">
	<?php
	get_template_part(
		'template-parts/components/page-hero',
		null,
		array(
			'heading' => $greendawn_heading,
		)
	);
	get_template_part( 'template-parts/editorial-listing' );
	?>
</div>
<?php
get_footer();
