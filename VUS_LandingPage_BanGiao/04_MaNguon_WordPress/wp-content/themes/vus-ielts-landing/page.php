<?php defined( 'ABSPATH' ) || exit; ?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
<?php wp_body_open(); ?>
<main style="max-width:1100px;margin:40px auto;padding:0 24px">
	<p><a href="<?php echo esc_url( home_url( '/' ) ); ?>">VUS IELTS — Trang chủ</a></p>
	<?php
	if ( function_exists( 'is_woocommerce' ) && is_woocommerce() ) {
		woocommerce_content();
	} else {
		while ( have_posts() ) {
			the_post();
			the_title( '<h1>', '</h1>' );
			the_content();
		}
	}
	?>
</main>
<?php wp_footer(); ?>
</body>
</html>
