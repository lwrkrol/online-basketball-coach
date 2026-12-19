<?php
namespace OBC\Frontend;

use OBC\Infrastructure\Authorization\Policy;

defined( 'ABSPATH' ) || exit;

/**
 * Mounts the React application (wp.element, no build step) via the [online_basketball_coach] shortcode.
 * Works in any theme and in the block editor (shortcode block). Overgenomen uit TC Manager.
 */
final class App {

	public static function init(): void {
		add_shortcode( 'online_basketball_coach', [ self::class, 'shortcode' ] );
		add_shortcode( 'obc_aanmelden', [ self::class, 'signup_shortcode' ] );
		add_shortcode( 'obc_signup', [ self::class, 'signup_shortcode' ] );
		add_action( 'wp_enqueue_scripts', [ self::class, 'register' ] );
		add_filter( 'body_class', [ self::class, 'body_class' ] );
		add_filter( 'template_include', [ self::class, 'template' ], 99 );
	}

	/** The app page is shown full screen (own sidebar and top bar), unless the filter obc_full_screen says no. */
	public static function template( string $template ): string {
		if ( self::on_app_page() && apply_filters( 'obc_full_screen', true ) ) {
			return OBC_DIR . 'templates/app-canvas.php';
		}
		return $template;
	}

	public static function register(): void {
		$v = static fn( string $rel ) => OBC_VERSION . '.' . ( @filemtime( OBC_DIR . $rel ) ?: '0' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		wp_register_script( 'obc-app', OBC_URL . 'assets/app/app.js', [ 'wp-element', 'wp-api-fetch', 'wp-i18n' ], $v( 'assets/app/app.js' ), true );
		wp_register_style( 'obc-app', OBC_URL . 'assets/app/app.css', [], $v( 'assets/app/app.css' ) );
		wp_set_script_translations( 'obc-app', 'online-basketball-coach', OBC_DIR . 'languages' );
		if ( self::on_app_page() ) {
			wp_enqueue_style( 'obc-app' );
		}
	}

	private static function on_app_page(): bool {
		$post = get_post();
		return is_singular() && $post && has_shortcode( (string) $post->post_content, 'online_basketball_coach' );
	}

	public static function body_class( array $c ): array {
		if ( self::on_app_page() ) {
			$c[] = 'obc-app-page';
		}
		return $c;
	}

	public static function enqueue(): void {
		wp_enqueue_style( 'obc-app' );
		wp_enqueue_script( 'obc-app' );
		wp_add_inline_script( 'obc-app', 'window.OBC_CONFIG = ' . wp_json_encode( self::config() ) . ';', 'before' );
	}

	public static function shortcode(): string {
		if ( ! is_user_logged_in() ) {
			return self::guest();
		}
		$auth = in_array( Auth::mode(), [ 'logout', 'reset' ], true ) && isset( $_GET['obc_auth'] ) ? Auth::card() : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( '' !== $auth ) {
			wp_enqueue_style( 'obc-app' );
			return '<div class="obc-app obc-app--guest"><div class="obc-guestwrap">' . $auth . '</div></div>';
		}
		if ( isset( $_GET['club'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$club = absint( $_GET['club'] ); // phpcs:ignore WordPress.Security.NonceVerification
			if ( Policy::membership( get_current_user_id(), $club ) ) {
				update_user_meta( get_current_user_id(), 'obc_current_club', $club );
			}
		}
		self::enqueue();
		return '<div id="obc-app" class="obc-app"><p class="obc-boot">' . esc_html__( 'Online Basketball Coach wordt geladen…', 'online-basketball-coach' ) . '</p></div>';
	}

	/** Not logged in: log in, or sign up (and pay for a year when the subscription is on). */
	private static function guest(): string {
		wp_enqueue_style( 'obc-app' );
		$card = Auth::card();
		if ( '' !== $card ) {
			return '<div class="obc-app obc-app--guest"><div class="obc-guestwrap">' . $card . '</div></div>';
		}
		$login = Auth::login_card( '' === \OBC\Domain\Plans\ContentI18n::lang() ? '<p class="obc-muted">' . esc_html__( 'Coach je bij een vereniging? Gebruik dan TC Portaal van je club:', 'online-basketball-coach' ) . ' <a href="https://tcportaal.nl" target="_blank" rel="noopener">tcportaal.nl</a></p>' : '' );
		$signup = '';
		$page   = (int) get_option( 'obc_signup_page_id' );
		if ( \OBC\Domain\Billing\Subscription::signup_open() ) {
			$signup = $page && get_post( $page ) && (int) get_the_ID() !== $page
				? '<section class="obc-guest obc-guest--signup"><h2>' . esc_html__( 'Nog geen account?', 'online-basketball-coach' ) . '</h2>' . self::price_block() . '<p><a class="obc-guest__submit obc-guest__cta" href="' . esc_url( get_permalink( $page ) ) . '">' . esc_html__( 'Aanmelden', 'online-basketball-coach' ) . '</a></p></section>'
				: self::signup_form( true );
		} elseif ( get_option( 'users_can_register' ) ) {
			$login = str_replace( '</section>', '<p><a href="' . esc_url( wp_registration_url() ) . '">' . esc_html__( 'Nog geen account? Registreer je hier.', 'online-basketball-coach' ) . '</a></p></section>', $login );
		}
		return '<div class="obc-app obc-app--guest"><div class="obc-guestwrap' . ( $signup ? ' has-signup' : '' ) . '">' . $login . $signup . '</div></div>';
	}

	private static function price_block(): string {
		$S = \OBC\Domain\Billing\Subscription::class;
		if ( ! $S::enabled() ) {
			return '';
		}
		return '<div class="obc-guest__price"><strong>' . esc_html( $S::price_label() ) . '</strong> <span>' . esc_html__( 'per jaar, inclusief btw', 'online-basketball-coach' ) . '</span></div>'
			. '<ul class="obc-guest__list"><li>' . esc_html__( 'Opleidingsplan, planbord, vaardigheden en oefeningenbank', 'online-basketball-coach' ) . '</li><li>' . esc_html__( 'Trainingen voorbereiden en in de zaal gebruiken', 'online-basketball-coach' ) . '</li><li>' . esc_html__( 'Playbooks met getekende plays', 'online-basketball-coach' ) . '</li></ul>';
	}

	/**
	 * [obc_aanmelden]: the sign-up form for a page of its own (title="…" intro="…" login="0").
	 * Logged in: a link to the app, or to paying when the subscription is not paid yet.
	 */
	public static function signup_shortcode( $atts = [] ): string {
		$atts = shortcode_atts( [ 'title' => __( 'Aanmelden', 'online-basketball-coach' ), 'intro' => '', 'login' => '1' ], (array) $atts, 'obc_aanmelden' );
		wp_enqueue_style( 'obc-app' );
		$S = \OBC\Domain\Billing\Subscription::class;
		if ( is_user_logged_in() ) {
			$uid  = get_current_user_id();
			$need = $S::required( $uid ) && ! $S::active( $uid );
			return '<div class="obc-app obc-app--guest obc-app--signup"><div class="obc-guestwrap"><section class="obc-guest"><h2>' . esc_html( sprintf( __( 'Je bent ingelogd als %s', 'online-basketball-coach' ), wp_get_current_user()->display_name ) ) . '</h2>'
				. '<p>' . ( $need ? esc_html__( 'Sluit je jaarabonnement af om verder te gaan.', 'online-basketball-coach' ) : esc_html__( 'Je account is klaar.', 'online-basketball-coach' ) ) . '</p>'
				. '<p><a class="obc-guest__submit obc-guest__cta" href="' . esc_url( obc_app_url() . ( $need ? '#/abonnement' : '' ) ) . '">' . ( $need ? esc_html__( 'Naar betalen', 'online-basketball-coach' ) : esc_html__( 'Naar de app', 'online-basketball-coach' ) ) . '</a></p></section></div></div>';
		}
		if ( ! $S::signup_open() ) {
			return '<div class="obc-app obc-app--guest obc-app--signup"><div class="obc-guestwrap"><section class="obc-guest"><h2>' . esc_html( $atts['title'] ) . '</h2><p>' . esc_html__( 'Aanmelden is op dit moment niet mogelijk.', 'online-basketball-coach' ) . '</p></section></div></div>';
		}
		$login = '1' === (string) $atts['login'] ? '<p class="obc-muted">' . esc_html__( 'Heb je al een account?', 'online-basketball-coach' ) . ' <a href="' . esc_url( obc_app_url() ) . '">' . esc_html__( 'Inloggen', 'online-basketball-coach' ) . '</a></p>' : '';
		return '<div class="obc-app obc-app--guest obc-app--signup"><div class="obc-guestwrap">' . self::signup_form( false, (string) $atts['title'], (string) $atts['intro'], $login ) . '</div></div>';
	}

	/** The form itself; it posts to admin-post (Subscription::signup) and comes back here on an error. */
	private static function signup_form( bool $on_app, string $title = '', string $intro = '', string $after = '' ): string {
		$S     = \OBC\Domain\Billing\Subscription::class;
		$paid  = $S::enabled();
		$err   = sanitize_key( wp_unslash( $_GET['obc_signup'] ?? '' ) ); // phpcs:ignore
		$msgs  = [
			'invalid'  => __( 'Vul je naam en een geldig e-mailadres in.', 'online-basketball-coach' ),
			'weak'     => __( 'Kies een wachtwoord van minstens 10 tekens.', 'online-basketball-coach' ),
			'terms'    => __( 'Ga akkoord met de voorwaarden om verder te gaan.', 'online-basketball-coach' ),
			'start'    => __( 'Geef aan dat je direct wilt beginnen; anders kunnen we je account niet openen.', 'online-basketball-coach' ),
			'exists'   => __( 'Er is al een account met dit e-mailadres. Log in, of vraag een nieuw wachtwoord aan.', 'online-basketball-coach' ),
			'too_many' => __( 'Te veel pogingen. Probeer het over een uur opnieuw.', 'online-basketball-coach' ),
			'expired'  => __( 'Het formulier was verlopen. Probeer het opnieuw.', 'online-basketball-coach' ),
			'closed'   => __( 'Aanmelden is op dit moment niet mogelijk.', 'online-basketball-coach' ),
			'payment'  => __( 'Je account is gemaakt, maar de betaling kon niet worden gestart. Log in en probeer het opnieuw onder Abonnement.', 'online-basketball-coach' ),
		];
		$name    = sanitize_text_field( wp_unslash( $_GET['n'] ?? '' ) ); // phpcs:ignore
		$email   = sanitize_email( wp_unslash( $_GET['e'] ?? '' ) ); // phpcs:ignore
		$terms   = $S::terms_url();
		$privacy = $S::privacy_url();
		$back    = $on_app ? obc_app_url() : (string) get_permalink();
		$link    = static fn( string $url, string $label ) => '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( $label ) . '</a>';
		$agree   = $terms
			? ( $privacy
				/* translators: 1: link terms, 2: link privacy */
				? sprintf( __( 'Ik ga akkoord met de %1$s en heb de %2$s gelezen.', 'online-basketball-coach' ), $link( $terms, __( 'algemene voorwaarden', 'online-basketball-coach' ) ), $link( $privacy, __( 'privacyverklaring', 'online-basketball-coach' ) ) )
				: sprintf( __( 'Ik ga akkoord met de %s.', 'online-basketball-coach' ), $link( $terms, __( 'algemene voorwaarden', 'online-basketball-coach' ) ) ) )
			: '';
		$out  = '<section class="obc-guest obc-guest--signup" id="aanmelden"><h2>' . esc_html( $title ?: __( 'Aanmelden', 'online-basketball-coach' ) ) . '</h2>';
		$out .= $intro ? '<p>' . esc_html( $intro ) . '</p>' : '';
		if ( $paid ) {
			$out .= self::price_block() . '<p class="obc-muted">' . esc_html__( 'Je betaalt direct via Mollie (iDEAL, creditcard of Bancontact). Het abonnement loopt door tot je opzegt; opzeggen kan altijd in de app.', 'online-basketball-coach' ) . '</p>';
		}
		if ( $err && isset( $msgs[ $err ] ) ) {
			$out .= '<p class="obc-guest__error" role="alert">' . esc_html( $msgs[ $err ] ) . '</p>';
		}
		$out .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="obc-guest__form">'
			. '<input type="hidden" name="action" value="obc_signup">' . wp_nonce_field( 'obc_signup', '_wpnonce', false, false )
			. '<input type="hidden" name="back" value="' . esc_url( $back ) . '">'
			. '<p class="obc-hp" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></p>'
			. '<p><label for="obc-su-name">' . esc_html__( 'Naam', 'online-basketball-coach' ) . '</label><input type="text" id="obc-su-name" name="name" required maxlength="120" autocomplete="name" value="' . esc_attr( $name ) . '"></p>'
			. '<p><label for="obc-su-email">' . esc_html__( 'E-mailadres', 'online-basketball-coach' ) . '</label><input type="email" id="obc-su-email" name="email" required autocomplete="email" value="' . esc_attr( $email ) . '"></p>'
			. '<p><label for="obc-su-pass">' . esc_html__( 'Wachtwoord', 'online-basketball-coach' ) . '</label><input type="password" id="obc-su-pass" name="password" required minlength="10" autocomplete="new-password"><span class="obc-muted">' . esc_html__( 'Minstens 10 tekens.', 'online-basketball-coach' ) . '</span></p>'
			. ( $agree ? '<p class="obc-guest__check"><label><input type="checkbox" name="terms" value="1" required> <span>' . wp_kses( $agree, [ 'a' => [ 'href' => [], 'target' => [], 'rel' => [] ] ] ) . '</span></label></p>' : '' )
			. ( $paid ? '<p class="obc-guest__check"><label><input type="checkbox" name="start" value="1" required> <span>' . esc_html__( 'Ik wil direct beginnen. Herroep ik binnen de bedenktijd van 14 dagen, dan betaal ik alleen voor de dagen dat ik de app kon gebruiken.', 'online-basketball-coach' ) . '</span></label></p>' : '' )
			. '<p><button type="submit" class="obc-guest__submit">' . ( $paid ? esc_html( sprintf( __( 'Aanmelden en %s betalen', 'online-basketball-coach' ), $S::price_label() ) ) : esc_html__( 'Account maken', 'online-basketball-coach' ) ) . '</button></p>'
			. ( $paid && \OBC\Domain\Billing\Mollie::test_mode() ? '<p class="obc-muted">' . esc_html__( 'Testmodus: er wordt niet echt betaald.', 'online-basketball-coach' ) . '</p>' : '' )
			. '</form>' . $after . '</section>';
		return $out;
	}

	private static function config(): array {
		$user = wp_get_current_user();
		return [
			'base'        => '/' . \OBC\Api\V1\Router::NS,
			'user'        => [ 'id' => $user->ID, 'name' => $user->display_name ],
			'currentClub' => (int) get_user_meta( $user->ID, 'obc_current_club', true ),
			'logoutUrl'   => wp_logout_url( obc_app_url( [ 'obc_out' => 1 ] ) ),
			'version'     => OBC_VERSION,
			'dateFormat'  => (string) get_option( 'date_format', 'j F Y' ),
			'timeFormat'  => (string) get_option( 'time_format', 'H:i' ),
			'locale'      => str_replace( '_', '-', get_user_locale() ),
			'vendorUrl'   => OBC_URL . 'assets/vendor/',
			'pdfImport'   => is_readable( OBC_DIR . 'assets/vendor/pdfjs/pdf.min.js' ),
			'currency'    => \OBC\Domain\Billing\Subscription::currency(),
			// TC Portaal (for Dutch clubs) is only mentioned on a Dutch site.
			'tcPortaal'   => '' === \OBC\Domain\Plans\ContentI18n::lang(),
			'nbb'         => \OBC\Domain\Plans\ContentI18n::nbb(),
			'leerlijn'    => \OBC\Domain\Leerlijn\Leerlijn::enabled(),
			// The site administrator edits the leerlijn in the app (Leerlijn beheren, in the central bank's menu).
			'lrnAdmin'    => \OBC\Domain\Plans\ContentI18n::nbb() && \OBC\Infrastructure\Authorization\Policy::is_platform_admin( get_current_user_id() ),
			'brand'       => obc_brand(),
			'logo'        => obc_site_logo_url(),
			'logoDark'    => obc_site_logo_id( true ) !== obc_site_logo_id() ? obc_site_logo_url( true ) : null,
		];
	}
}
