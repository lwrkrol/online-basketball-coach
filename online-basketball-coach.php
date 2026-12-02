<?php
/**
 * Plugin Name:       Online Basketball Coach
 * Plugin URI:        https://onlinebasketballcoach.nl
 * Description:       Remake van onlinebasketballcoach.nl op basis van TC Manager, voor zelfstandige basketbalcoaches: opleidingsplan, vaardigheden, oefeningen met tekentool, trainingen en playbooks. Clubcoaches gebruiken TC Portaal (tcportaal.nl).
 * Version:           1.0.0
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Author:            De NAK
 * License:           GPL-2.0-or-later
 * Text Domain:       online-basketball-coach
 * Domain Path:       /languages
 */

defined( 'ABSPATH' ) || exit;

define( 'OBC_VERSION', '1.0.0' );
define( 'OBC_FILE', __FILE__ );
define( 'OBC_DIR', plugin_dir_path( __FILE__ ) );
define( 'OBC_URL', plugin_dir_url( __FILE__ ) );

spl_autoload_register(
	static function ( string $class ): void {
		if ( ! str_starts_with( $class, 'OBC\\' ) || str_starts_with( $class, 'OBC\\Vendor\\' ) ) {
			return;
		}
		$path = OBC_DIR . 'includes/' . str_replace( '\\', '/', substr( $class, 4 ) ) . '.php';
		if ( is_readable( $path ) ) {
			require_once $path;
		}
	}
);

register_activation_hook( __FILE__, [ \OBC\Plugin::class, 'activate' ] );
register_deactivation_hook( __FILE__, [ \OBC\Plugin::class, 'deactivate' ] );
add_action( 'plugins_loaded', [ \OBC\Plugin::class, 'boot' ] );

/**
 * URL of the page that hosts the [online_basketball_coach] app.
 */
function obc_app_url( array $args = [] ): string {
	$page = (int) get_option( 'obc_app_page_id', 0 );
	$url  = $page ? get_permalink( $page ) : home_url( '/coach/' );
	return $args ? add_query_arg( $args, $url ) : $url;
}

/**
 * The name the site goes by in texts: the address of the site (e.g. "coachapp.com"), or the setting "Naam in teksten"
 * (Basketball Coach → Settings). Filter: obc_brand.
 */
function obc_brand(): string {
	static $b = null;
	if ( null === $b ) {
		$own = trim( (string) get_option( 'obc_brand', '' ) );
		$b   = (string) apply_filters( 'obc_brand', '' !== $own ? $own : preg_replace( '/^www\./i', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
	}
	return $b;
}

/**
 * A text with the name of the product ("Online Basketball Coach", and the old address onlinebasketballcoach.nl as a
 * name) replaced by obc_brand(). Web addresses and e-mail addresses are left alone.
 */
function obc_brand_text( string $s ): string {
	if ( false === stripos( $s, 'basketball' ) ) {
		return $s;
	}
	$b = obc_brand();
	if ( '' === $b ) {
		return $s;
	}
	$s = str_replace( 'Online Basketball Coach', $b, $s );
	return (string) preg_replace( '#(?<![\w/.@-])onlinebasketballcoach\.nl(?![\w/-])#i', $b, $s );
}

/** Texts about the old site itself (where the drills are imported from) keep its address. */
const OBC_BRAND_KEEP = [
	'Afbeeldingen worden gedownload van onlinebasketballcoach.nl; die site moet bereikbaar zijn.',
	'Oefeningen van onlinebasketballcoach.nl',
	'De oefeningen van de oude site, met doel, organisatie, uitvoering per stap, variatie en progressie. De diagrammen zijn omgezet naar bewerkbare diagrammen; waar dat niet lukte, komt het plaatje mee. Ze komen in de oefeningenbank en zijn dus voor alle coaches zichtbaar.',
];

add_filter( 'gettext_online-basketball-coach', static fn( $t, $text ) => in_array( $text, OBC_BRAND_KEEP, true ) ? $t : obc_brand_text( (string) $t ), 10, 2 );
add_filter( 'ngettext_online-basketball-coach', static fn( $t ) => obc_brand_text( (string) $t ), 10, 1 );

/**
 * The logo of the website is the only logo: in the app, on prints and in pdfs. Set in the theme (Appearance → Theme
 * settings), or as Site Logo / custom logo. $dark: the version for a dark background when there is one.
 */
function obc_site_logo_id( bool $dark = false ): int {
	$ids = array_merge( $dark ? [ (int) get_option( 'obc_coach_logo_dark', 0 ) ] : [], [ (int) get_option( 'obc_coach_logo', 0 ), (int) get_option( 'site_logo', 0 ), (int) get_theme_mod( 'custom_logo', 0 ) ] );
	foreach ( $ids as $id ) {
		if ( $id > 0 && str_starts_with( (string) get_post_mime_type( $id ), 'image/' ) ) {
			return $id;
		}
	}
	return 0;
}

function obc_site_logo_url( bool $dark = false ): ?string {
	$id = obc_site_logo_id( $dark );
	return $id ? ( wp_get_attachment_image_url( $id, 'medium' ) ?: wp_get_attachment_url( $id ) ?: null ) : null;
}
