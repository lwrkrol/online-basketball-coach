<?php
namespace OBC\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * Logging in and out in the house style instead of wp-login.php. Logging in, a forgotten password, setting a new password
 * (also from the e-mail for a new account) and logging out all happen on the app page (?obc_auth=…). wp-login.php
 * itself sends visitors there; what other plugins post to it, the session-expired box in wp-admin, password-protected
 * pages and privacy confirmations keep working. Off with add_filter( 'obc_custom_login', '__return_false' ).
 */
final class Auth {

	private const MODES = [ 'login', 'lost', 'sent', 'reset', 'logout' ];

	/** Result of a form post on this request, shown by the form: [mode, error, notice]. */
	private static array $state = [];

	public static function init(): void {
		// The styled forms on the app page always work; the rest sends WordPress's own pages there.
		add_action( 'template_redirect', [ self::class, 'handle' ], 1 );
		// Emergency switch in wp-config.php: define( 'OBC_WP_LOGIN', true ); brings back the normal WordPress login.
		if ( ( defined( 'OBC_WP_LOGIN' ) && OBC_WP_LOGIN ) || ! apply_filters( 'obc_custom_login', true ) ) {
			return;
		}
		add_filter( 'login_url', [ self::class, 'login_url' ], 20, 3 );
		add_filter( 'logout_url', [ self::class, 'logout_url' ], 20, 2 );
		add_filter( 'lostpassword_url', [ self::class, 'lost_url' ], 20, 2 );
		add_filter( 'register_url', [ self::class, 'register_url' ], 20 );
		add_filter( 'site_url', [ self::class, 'reset_link' ], 20, 2 );
		add_filter( 'network_site_url', [ self::class, 'reset_link' ], 20, 2 );
		add_action( 'login_init', [ self::class, 'wp_login' ], 1 );
	}

	/** Only with a published app page; without it everything stays with WordPress (nobody gets locked out). */
	private static function ready(): bool {
		static $ok = null;
		if ( null === $ok ) {
			$page = (int) get_option( 'obc_app_page_id', 0 );
			$ok   = $page > 0 && 'publish' === get_post_status( $page );
		}
		return $ok;
	}

	private static function url( string $mode = '', array $args = [] ): string {
		return obc_app_url( ( $mode && 'login' !== $mode ? [ 'obc_auth' => $mode ] : [] ) + $args );
	}

	/* ---------- the URLs WordPress hands out ---------- */

	public static function login_url( $url, $redirect = '', $force = false ) {
		if ( ! self::ready() ) {
			return $url;
		}
		if ( $force ) {
			return $url; // re-authentication (e.g. wp-admin after a security check) stays with WordPress
		}
		return self::url( 'login', $redirect ? [ 'redirect_to' => rawurlencode( $redirect ) ] : [] );
	}

	public static function logout_url( $url, $redirect = '' ) {
		if ( ! self::ready() ) {
			return $url;
		}
		return self::url( 'logout', [ '_wpnonce' => wp_create_nonce( 'log-out' ) ] + ( $redirect ? [ 'redirect_to' => rawurlencode( $redirect ) ] : [] ) );
	}

	public static function lost_url( $url, $redirect = '' ) {
		if ( ! self::ready() ) {
			return $url;
		}
		return self::url( 'lost' );
	}

	public static function register_url( $url ) {
		if ( ! self::ready() ) {
			return $url;
		}
		$page = (int) get_option( 'obc_signup_page_id' );
		return $page && get_post( $page ) ? get_permalink( $page ) : self::url();
	}

	/** The link in the password e-mails (lost password, new account): to the styled page. */
	public static function reset_link( $url, $path = '' ) {
		if ( ! self::ready() ) {
			return $url;
		}
		$path = (string) $path;
		if ( ! str_starts_with( $path, 'wp-login.php?action=rp' ) && ! str_starts_with( $path, 'wp-login.php?action=resetpass' ) ) {
			return $url;
		}
		$q = [];
		parse_str( (string) wp_parse_url( $path, PHP_URL_QUERY ), $q );
		return self::url( 'reset', [ 'key' => rawurlencode( (string) ( $q['key'] ?? '' ) ), 'login' => rawurlencode( (string) ( $q['login'] ?? '' ) ) ] );
	}

	/* ---------- wp-login.php sends visitors to the styled pages ---------- */

	public static function wp_login(): void {
		if ( ! self::ready() ) {
			return;
		}
		$action = sanitize_key( $_REQUEST['action'] ?? 'login' ); // phpcs:ignore WordPress.Security.NonceVerification
		$get    = 'GET' === ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ); // phpcs:ignore
		// Left alone: forms other plugins post here, the session-expired box, protected pages, privacy confirmations.
		if ( isset( $_REQUEST['interim-login'] ) || in_array( $action, [ 'postpass', 'confirmaction', 'confirm_admin_email', 'entered_recovery_mode' ], true ) ) { // phpcs:ignore
			return;
		}
		$args = [];
		if ( ! empty( $_GET['redirect_to'] ) ) { // phpcs:ignore
			$args['redirect_to'] = rawurlencode( wp_unslash( (string) $_GET['redirect_to'] ) ); // phpcs:ignore
		}
		switch ( $action ) {
			case 'logout':
				$to = self::url( 'logout', [ '_wpnonce' => sanitize_text_field( wp_unslash( (string) ( $_GET['_wpnonce'] ?? '' ) ) ) ] + $args ); // phpcs:ignore
				break;
			case 'lostpassword':
			case 'retrievepassword':
				$to = $get ? self::url( 'lost' ) : '';
				break;
			case 'rp':
			case 'resetpass':
				$to = $get ? self::url( 'reset', [ 'key' => rawurlencode( (string) ( $_GET['key'] ?? '' ) ), 'login' => rawurlencode( wp_unslash( (string) ( $_GET['login'] ?? '' ) ) ) ] ) : ''; // phpcs:ignore
				break;
			case 'register':
				$to = $get ? self::register_url( '' ) : '';
				break;
			case 'login':
				if ( $get && isset( $_GET['checkemail'] ) ) { // phpcs:ignore
					$to = self::url( 'sent' );
					break;
				}
				// fall through
			default:
				// GET shows the form; a failed POST from elsewhere comes back with the error (see wp_login_failed).
				$to = $get ? self::url( 'login', $args + ( isset( $_GET['loggedout'] ) ? [ 'obc_out' => 1 ] : [] ) ) : ''; // phpcs:ignore
				if ( ! $get ) {
					add_action( 'wp_login_failed', static function () {
						wp_safe_redirect( self::url( 'login', [ 'obc_err' => 1 ] ) );
						exit;
					} );
				}
		}
		if ( $to ) {
			wp_safe_redirect( $to );
			exit;
		}
	}

	/* ---------- the forms ---------- */

	private static function redirect_to(): string {
		$raw = isset( $_REQUEST['redirect_to'] ) ? wp_unslash( (string) $_REQUEST['redirect_to'] ) : ''; // phpcs:ignore
		return $raw ? wp_validate_redirect( $raw, obc_app_url() ) : obc_app_url();
	}

	public static function mode(): string {
		$m = sanitize_key( $_GET['obc_auth'] ?? 'login' ); // phpcs:ignore
		return in_array( $m, self::MODES, true ) ? $m : 'login';
	}

	public static function handle(): void {
		if ( ! self::ready() ) {
			return;
		}
		$mode = self::mode();
		if ( 'logout' === $mode && isset( $_GET['obc_auth'] ) ) { // phpcs:ignore
			if ( ! is_user_logged_in() ) {
				wp_safe_redirect( home_url( '/' ) );
				exit;
			}
			if ( wp_verify_nonce( (string) ( $_GET['_wpnonce'] ?? '' ), 'log-out' ) ) { // phpcs:ignore
				wp_logout();
				$to = isset( $_GET['redirect_to'] ) ? self::redirect_to() : self::url( 'login', [ 'obc_out' => 1 ] ); // phpcs:ignore
				wp_safe_redirect( $to );
				exit;
			}
			return; // an old link: the page asks to confirm
		}
		if ( is_user_logged_in() && in_array( $mode, [ 'login', 'lost', 'sent' ], true ) && isset( $_GET['obc_auth'] ) ) { // phpcs:ignore
			wp_safe_redirect( obc_app_url() );
			exit;
		}
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || empty( $_POST['obc_auth_do'] ) ) { // phpcs:ignore
			return;
		}
		$do = sanitize_key( (string) $_POST['obc_auth_do'] ); // phpcs:ignore
		if ( ! wp_verify_nonce( (string) ( $_POST['obc_auth_nonce'] ?? '' ), 'obc_auth_' . $do ) ) { // phpcs:ignore
			self::$state = [ $do, __( 'De pagina was verlopen. Probeer het opnieuw.', 'online-basketball-coach' ), '' ];
			return;
		}
		if ( 'login' === $do ) {
			$user = wp_signon(
				[
					'user_login'    => sanitize_user( wp_unslash( (string) ( $_POST['log'] ?? '' ) ) ), // phpcs:ignore
					'user_password' => (string) wp_unslash( $_POST['pwd'] ?? '' ), // phpcs:ignore
					'remember'      => ! empty( $_POST['rememberme'] ), // phpcs:ignore
				],
				''
			);
			if ( is_wp_error( $user ) ) {
				self::$state = [ 'login', __( 'Deze combinatie van gebruikersnaam of e-mailadres en wachtwoord klopt niet.', 'online-basketball-coach' ), '' ];
				return;
			}
			$to = apply_filters( 'login_redirect', self::redirect_to(), self::redirect_to(), $user );
			wp_safe_redirect( $to ?: obc_app_url() );
			exit;
		}
		if ( 'lost' === $do ) {
			$login = trim( wp_unslash( (string) ( $_POST['user_login'] ?? '' ) ) ); // phpcs:ignore
			if ( '' === $login ) {
				self::$state = [ 'lost', __( 'Vul je gebruikersnaam of e-mailadres in.', 'online-basketball-coach' ), '' ];
				return;
			}
			$r = retrieve_password( $login );
			// Same answer whether the account exists or not; only a failing mail server is reported.
			if ( is_wp_error( $r ) && 'retrieve_password_email_failure' === $r->get_error_code() ) {
				self::$state = [ 'lost', __( 'De e-mail kon niet worden verstuurd. Probeer het later opnieuw of neem contact met ons op.', 'online-basketball-coach' ), '' ];
				return;
			}
			wp_safe_redirect( self::url( 'sent' ) );
			exit;
		}
		if ( 'reset' === $do ) {
			$key   = (string) wp_unslash( $_POST['key'] ?? '' ); // phpcs:ignore
			$login = (string) wp_unslash( $_POST['login'] ?? '' ); // phpcs:ignore
			$user  = check_password_reset_key( $key, $login );
			if ( is_wp_error( $user ) ) {
				self::$state = [ 'lost', __( 'Deze link is verlopen of al gebruikt. Vraag hieronder een nieuwe aan.', 'online-basketball-coach' ), '' ];
				return;
			}
			$p1 = (string) wp_unslash( $_POST['pass1'] ?? '' ); // phpcs:ignore
			$p2 = (string) wp_unslash( $_POST['pass2'] ?? '' ); // phpcs:ignore
			$err = mb_strlen( $p1 ) < 8 ? __( 'Kies een wachtwoord van minstens 8 tekens.', 'online-basketball-coach' ) : ( $p1 !== $p2 ? __( 'De twee wachtwoorden zijn niet gelijk.', 'online-basketball-coach' ) : '' );
			if ( $err ) {
				self::$state = [ 'reset', $err, '' ];
				return;
			}
			reset_password( $user, $p1 );
			// Straight in: the coach just proved he owns the e-mail address.
			wp_set_current_user( $user->ID );
			wp_set_auth_cookie( $user->ID, false, is_ssl() );
			do_action( 'wp_login', $user->user_login, $user );
			wp_safe_redirect( apply_filters( 'login_redirect', obc_app_url(), '', $user ) ?: obc_app_url() );
			exit;
		}
	}

	/* ---------- the forms on the app page (not logged in) ---------- */

	private static function field( string $name, string $label, string $type = 'text', string $value = '', string $extra = '' ): string {
		$id = 'obc-auth-' . $name;
		return '<p><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label><input id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" type="' . esc_attr( $type ) . '" value="' . esc_attr( $value ) . '" ' . $extra . '></p>';
	}

	private static function form( string $do, string $body, string $button, string $action = '' ): string {
		return '<form class="obc-guest__form" method="post" action="' . esc_url( $action ?: self::url( $do ) ) . '">'
			. '<input type="hidden" name="obc_auth_do" value="' . esc_attr( $do ) . '">'
			. '<input type="hidden" name="obc_auth_nonce" value="' . esc_attr( wp_create_nonce( 'obc_auth_' . $do ) ) . '">'
			. $body . '<p><button type="submit" class="obc-guest__submit">' . esc_html( $button ) . '</button></p></form>';
	}

	private static function messages( string $mode ): string {
		[ $m, $err, $ok ] = self::$state + [ '', '', '' ];
		$out = '';
		if ( $m === $mode && $err ) {
			$out .= '<p class="obc-guest__error" role="alert">' . esc_html( $err ) . '</p>';
		}
		if ( 'login' === $mode && ! $err && ! empty( $_GET['obc_err'] ) ) { // phpcs:ignore
			$out .= '<p class="obc-guest__error" role="alert">' . esc_html__( 'Deze combinatie van gebruikersnaam of e-mailadres en wachtwoord klopt niet.', 'online-basketball-coach' ) . '</p>';
		}
		if ( 'login' === $mode && ! empty( $_GET['obc_out'] ) ) { // phpcs:ignore
			$out .= '<p class="obc-guest__ok" role="status">' . esc_html__( 'Je bent uitgelogd.', 'online-basketball-coach' ) . '</p>';
		}
		return $out;
	}

	/** The login card (inside the guest page of the app). */
	public static function login_card( string $extra = '' ): string {
		$to   = isset( $_GET['redirect_to'] ) ? wp_validate_redirect( wp_unslash( (string) $_GET['redirect_to'] ), '' ) : ''; // phpcs:ignore
		$log  = isset( $_POST['log'] ) ? sanitize_user( wp_unslash( (string) $_POST['log'] ) ) : ''; // phpcs:ignore
		$body = self::field( 'log', __( 'Gebruikersnaam of e-mailadres', 'online-basketball-coach' ), 'text', $log, 'autocomplete="username" required' )
			. self::field( 'pwd', __( 'Wachtwoord', 'online-basketball-coach' ), 'password', '', 'autocomplete="current-password" required' )
			. '<p class="obc-guest__check"><label><input type="checkbox" name="rememberme" value="1"> <span>' . esc_html__( 'Ingelogd blijven', 'online-basketball-coach' ) . '</span></label></p>'
			. ( $to ? '<input type="hidden" name="redirect_to" value="' . esc_attr( $to ) . '">' : '' );
		return '<section class="obc-guest"><h2>' . esc_html__( 'Inloggen', 'online-basketball-coach' ) . '</h2><p>' . esc_html__( 'Log in om je opleidingsplan, vaardigheden, oefeningen, trainingen en playbooks te gebruiken.', 'online-basketball-coach' ) . '</p>'
			. self::messages( 'login' )
			. self::form( 'login', $body, __( 'Inloggen', 'online-basketball-coach' ), self::url( 'login', $to ? [ 'redirect_to' => rawurlencode( $to ) ] : [] ) )
			. '<p><a href="' . esc_url( self::url( 'lost' ) ) . '">' . esc_html__( 'Wachtwoord vergeten?', 'online-basketball-coach' ) . '</a></p>'
			. $extra . '</section>';
	}

	/** Forgotten password, mail sent, new password, confirm logging out: one card. Empty for the login page. */
	public static function card(): string {
		$mode = self::mode();
		if ( 'login' === $mode ) {
			return '';
		}
		$back = '<p><a href="' . esc_url( self::url() ) . '">← ' . esc_html__( 'Terug naar inloggen', 'online-basketball-coach' ) . '</a></p>';
		if ( 'logout' === $mode ) {
			if ( ! is_user_logged_in() ) {
				return '';
			}
			return '<section class="obc-guest"><h2>' . esc_html__( 'Uitloggen', 'online-basketball-coach' ) . '</h2><p>' . esc_html__( 'Wil je uitloggen?', 'online-basketball-coach' ) . '</p><p><a class="obc-guest__submit obc-guest__cta" href="' . esc_url( self::logout_url( '', self::url( 'login', [ 'obc_out' => 1 ] ) ) ) . '">' . esc_html__( 'Uitloggen', 'online-basketball-coach' ) . '</a></p><p><a href="' . esc_url( obc_app_url() ) . '">' . esc_html__( 'Nee, terug naar de app', 'online-basketball-coach' ) . '</a></p></section>';
		}
		if ( 'sent' === $mode ) {
			return '<section class="obc-guest"><h2>' . esc_html__( 'Kijk in je mail', 'online-basketball-coach' ) . '</h2><p class="obc-guest__ok" role="status">' . esc_html__( 'Als er een account bij dit adres hoort, hebben we een e-mail gestuurd met een link om een nieuw wachtwoord te kiezen. De link is 24 uur geldig.', 'online-basketball-coach' ) . '</p><p class="obc-muted">' . esc_html__( 'Geen mail ontvangen? Kijk ook in je spam of vraag de link opnieuw aan.', 'online-basketball-coach' ) . '</p>' . $back . '</section>';
		}
		if ( 'reset' === $mode && 'lost' !== ( self::$state[0] ?? '' ) ) {
			$key   = (string) wp_unslash( $_REQUEST['key'] ?? '' ); // phpcs:ignore
			$login = (string) wp_unslash( $_REQUEST['login'] ?? '' ); // phpcs:ignore
			$user  = check_password_reset_key( $key, $login );
			if ( ! is_wp_error( $user ) ) {
				$body = '<input type="text" name="user_login_hint" value="' . esc_attr( $user->user_login ) . '" autocomplete="username" hidden>'
					. '<input type="hidden" name="key" value="' . esc_attr( $key ) . '"><input type="hidden" name="login" value="' . esc_attr( $login ) . '">'
					. self::field( 'pass1', __( 'Nieuw wachtwoord', 'online-basketball-coach' ), 'password', '', 'autocomplete="new-password" minlength="8" required' )
					. self::field( 'pass2', __( 'Herhaal het wachtwoord', 'online-basketball-coach' ), 'password', '', 'autocomplete="new-password" minlength="8" required' )
					. '<p class="obc-muted obc-small">' . esc_html__( 'Minstens 8 tekens. Een zin van een paar woorden is sterk en makkelijk te onthouden.', 'online-basketball-coach' ) . '</p>';
				return '<section class="obc-guest"><h2>' . esc_html__( 'Kies een nieuw wachtwoord', 'online-basketball-coach' ) . '</h2>'
					. self::messages( 'reset' )
					. self::form( 'reset', $body, __( 'Wachtwoord opslaan en inloggen', 'online-basketball-coach' ), self::url( 'reset', [ 'key' => rawurlencode( $key ), 'login' => rawurlencode( $login ) ] ) )
					. $back . '</section>';
			}
			self::$state = [ 'lost', __( 'Deze link is verlopen of al gebruikt. Vraag hieronder een nieuwe aan.', 'online-basketball-coach' ), '' ];
		}
		$val  = isset( $_POST['user_login'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['user_login'] ) ) : ''; // phpcs:ignore
		$body = self::field( 'user_login', __( 'Gebruikersnaam of e-mailadres', 'online-basketball-coach' ), 'text', $val, 'autocomplete="username" required' );
		return '<section class="obc-guest"><h2>' . esc_html__( 'Wachtwoord vergeten', 'online-basketball-coach' ) . '</h2><p>' . esc_html__( 'Vul je gebruikersnaam of e-mailadres in. Je krijgt een e-mail met een link om een nieuw wachtwoord te kiezen.', 'online-basketball-coach' ) . '</p>'
			. self::messages( 'lost' )
			. self::form( 'lost', $body, __( 'Stuur de link', 'online-basketball-coach' ), self::url( 'lost' ) )
			. $back . '</section>';
	}
}
