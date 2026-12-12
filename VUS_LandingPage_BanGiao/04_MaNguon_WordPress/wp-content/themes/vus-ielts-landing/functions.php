<?php
/**
 * Setup for the VUS IELTS student-project landing theme.
 */

add_action( 'after_setup_theme', function () {
	add_theme_support( 'title-tag' );
	add_theme_support( 'woocommerce' );
} );

add_action( 'wp_enqueue_scripts', function () {
	$version = wp_get_theme()->get( 'Version' );

	wp_enqueue_style( 'vus-ielts-landing', get_stylesheet_uri(), array(), $version );
	wp_enqueue_script(
		'vus-ielts-landing',
		get_theme_file_uri( 'assets/landing.js' ),
		array(),
		$version,
		array( 'strategy' => 'defer', 'in_footer' => true )
	);
} );

add_filter( 'pre_get_document_title', function ( $title ) {
	return is_front_page() ? 'Luyện thi IELTS 4.0–6.0 | VUS – Đồ án UIT' : $title;
} );
