<?php
/**
 * Full-screen page for the app: no theme header, footer or content width, only wp_head/wp_footer
 * (so plugins such as SEO, cookie banners and analytics keep working). Off with the filter obc_full_screen.
 */
defined( 'ABSPATH' ) || exit;
?><!doctype html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?php wp_head(); ?>
<style>html,body{margin:0;padding:0;background:#f5f5f5}</style>
</head>
<body <?php body_class( 'obc-canvas' ); ?>>
<?php wp_body_open(); ?>
<?php
while ( have_posts() ) {
	the_post();
	echo do_shortcode( '[online_basketball_coach]' ); // phpcs:ignore WordPress.Security.EscapeOutput -- the shortcode escapes its output
}
?>
<?php wp_footer(); ?>
</body>
</html>
