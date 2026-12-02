<?php
namespace OBC\Domain\Help;

use OBC\Infrastructure\ApiException;
use OBC\Infrastructure\Authorization\Policy;
use OBC\Infrastructure\Db;
use OBC\Infrastructure\Input;

defined( 'ABSPATH' ) || exit;

/**
 * Help in the app: screen texts, guides and FAQ (editable in wp-admin, see HelpContent), the changelog from
 * data/help/help.json, and a contact form that mails the site administrator. Nothing of a message is stored.
 */
final class HelpService {

	/**
	 * True when the help follows the editable Dutch set (posts and screen texts). For other site languages the
	 * app shows the shipped translation (data/help/help-en.json) as is.
	 */
	public static function dutch(): bool {
		return 0 === strpos( determine_locale(), 'nl' );
	}

	/** The shipped starting set (data/help/help.json, or help-en.json when the site is not in Dutch). */
	public static function json(): array {
		return self::read( self::dutch() ? 'help.json' : 'help-en.json' );
	}

	/** The Dutch set: the source of the editable help posts (HelpContent::sync), whatever the site language. */
	public static function json_nl(): array {
		return self::read( 'help.json' );
	}

	private static function read( string $name ): array {
		static $cache = [];
		if ( ! isset( $cache[ $name ] ) ) {
			$file           = OBC_DIR . 'data/help/' . $name;
			$c              = is_readable( $file ) ? ( json_decode( (string) file_get_contents( $file ), true ) ?: [] ) : []; // phpcs:ignore
			$cache[ $name ] = $c + [ 'screens' => [], 'guides' => [], 'faq' => [], 'changelog' => [] ];
		}
		return $cache[ $name ];
	}

	/** What the app shows: posts for guides and FAQ, screen texts with overrides, changelog from the file. */
	public static function content(): array {
		return self::branded( self::content_raw() );
	}

	/** Every text with the name of the site instead of the product name (see obc_brand_text). */
	private static function branded( $v ) {
		if ( is_array( $v ) ) {
			return array_map( [ self::class, 'branded' ], $v );
		}
		return is_string( $v ) ? obc_brand_text( $v ) : $v;
	}

	private static function content_raw(): array {
		$c = self::json();
		if ( ! self::dutch() ) {
			return $c;
		}
		foreach ( HelpContent::screen_overrides() as $screen => $o ) {
			if ( isset( $c['screens'][ $screen ] ) ) {
				$c['screens'][ $screen ] = array_merge( $c['screens'][ $screen ], array_filter( (array) $o, 'strlen' ) );
			}
		}
		$guides = HelpContent::guides();
		$faq    = HelpContent::faq();
		if ( null !== $guides ) {
			$c['guides'] = $guides;
		}
		if ( null !== $faq ) {
			$c['faq'] = $faq;
		}
		return $c;
	}

	public static function support_email(): string {
		return sanitize_email( (string) get_option( 'obc_support_email', '' ) ) ?: (string) get_option( 'admin_email' );
	}

	/** GET /help */
	public static function get( int $user_id ): array {
		$c = self::content();
		if ( self::dutch() && Policy::is_platform_admin( $user_id ) ) {
			$link        = static fn( array $x ) => isset( $x['id'] ) ? $x + [ 'edit' => get_edit_post_link( $x['id'], 'raw' ) ] : $x;
			$c['guides'] = array_map( $link, $c['guides'] );
			$c['faq']    = array_map( $link, $c['faq'] );
			$c['defaults'] = array_map( static fn( $x ) => [ 'intro' => $x['intro'] ?? '', 'guide' => $x['guide'] ?? '' ], self::json()['screens'] );
			$c['admin']  = [ 'guides' => admin_url( 'edit.php?post_type=' . HelpContent::GUIDE ), 'faq' => admin_url( 'edit.php?post_type=' . HelpContent::FAQ ), 'screens' => admin_url( 'admin.php?page=obc-help-screens' ) ];
		}
		return $c + [ 'version' => OBC_VERSION ];
	}

	/* ---------- editing in the app (site administrator) ---------- */

	private static function need_admin( int $user_id ): void {
		if ( ! Policy::is_platform_admin( $user_id ) ) {
			throw ApiException::forbidden();
		}
		HelpContent::maybe_sync();
		if ( false === get_option( HelpContent::SYNCED, false ) ) {
			HelpContent::sync();
		}
	}

	private static function type( string $kind ): string {
		return 'faq' === $kind ? HelpContent::FAQ : HelpContent::GUIDE;
	}

	/** POST /help/guides, PATCH /help/guides/{id} {title, html}; same for /help/faq {q, html}. */
	public static function save_post( int $user_id, string $kind, ?int $id, array $in ): array {
		self::need_admin( $user_id );
		$type  = self::type( $kind );
		$title = Input::required( Input::str( $in, 'faq' === $kind ? 'q' : 'title', 200 ), 'faq' === $kind ? 'q' : 'title' );
		$html  = wp_kses_post( (string) ( $in['html'] ?? '' ) );
		if ( '' === trim( wp_strip_all_tags( $html ) ) ) {
			throw ApiException::invalid( 'required', 'faq' === $kind ? __( 'Schrijf een antwoord.', 'online-basketball-coach' ) : __( 'Schrijf de tekst van de handleiding.', 'online-basketball-coach' ) );
		}
		if ( $id ) {
			if ( get_post_type( $id ) !== $type ) {
				throw ApiException::not_found();
			}
			$r = wp_update_post( [ 'ID' => $id, 'post_title' => $title, 'post_content' => $html ], true );
		} else {
			$last = get_posts( [ 'post_type' => $type, 'post_status' => 'publish', 'numberposts' => 1, 'orderby' => 'menu_order', 'order' => 'DESC', 'fields' => 'ids' ] );
			$r    = wp_insert_post( [ 'post_type' => $type, 'post_status' => 'publish', 'post_title' => $title, 'post_content' => $html, 'menu_order' => ( $last ? (int) get_post_field( 'menu_order', $last[0] ) : 0 ) + 10 ], true );
		}
		if ( is_wp_error( $r ) ) {
			throw ApiException::invalid( 'help', $r->get_error_message() );
		}
		$out = self::get( $user_id );
		return $out + [ 'saved_id' => (int) $r, 'saved_key' => (string) get_post_field( 'post_name', (int) $r ), 'notice' => __( 'Opgeslagen.', 'online-basketball-coach' ) ];
	}

	public static function delete_post( int $user_id, string $kind, int $id ): array {
		self::need_admin( $user_id );
		if ( get_post_type( $id ) !== self::type( $kind ) ) {
			throw ApiException::not_found();
		}
		wp_trash_post( $id );
		return self::get( $user_id ) + [ 'notice' => __( 'Verwijderd. Je vindt het terug in de prullenbak in WordPress.', 'online-basketball-coach' ) ];
	}

	/** POST /help/order {type: guide|faq, ids: [...]}: the order in the app. */
	public static function order( int $user_id, array $in ): array {
		self::need_admin( $user_id );
		$type = self::type( (string) ( $in['type'] ?? '' ) );
		foreach ( array_values( array_map( 'intval', (array) ( $in['ids'] ?? [] ) ) ) as $i => $id ) {
			if ( get_post_type( $id ) === $type ) {
				wp_update_post( [ 'ID' => $id, 'menu_order' => ( $i + 1 ) * 10 ] );
			}
		}
		return self::get( $user_id );
	}

	/** PUT /help/screens {screens: {key: {intro, guide}}}: empty fields fall back to help.json. */
	public static function save_screens( int $user_id, array $in ): array {
		self::need_admin( $user_id );
		$known = self::json()['screens'];
		$out   = [];
		foreach ( (array) ( $in['screens'] ?? [] ) as $key => $o ) {
			$key = sanitize_key( (string) $key );
			if ( ! isset( $known[ $key ] ) ) {
				continue;
			}
			$o     = (array) $o;
			$intro = mb_substr( sanitize_textarea_field( (string) ( $o['intro'] ?? '' ) ), 0, 600 );
			$guide = sanitize_title( (string) ( $o['guide'] ?? '' ) );
			$row   = array_filter( [ 'intro' => $intro === ( $known[ $key ]['intro'] ?? '' ) ? '' : $intro, 'guide' => $guide === ( $known[ $key ]['guide'] ?? '' ) ? '' : $guide ], 'strlen' );
			if ( $row ) {
				$out[ $key ] = $row;
			}
		}
		update_option( HelpContent::SCREENS, $out, false );
		return self::get( $user_id ) + [ 'notice' => __( 'Schermteksten opgeslagen.', 'online-basketball-coach' ) ];
	}

	/** POST /support {subject, message, route}: mails the site administrator; never stored. */
	public static function send( int $user_id, array $in ): array {
		$subject = Input::required( Input::str( $in, 'subject', 120 ), 'subject' );
		$message = Input::required( Input::text( $in, 'message', 5000 ), 'message' );
		$route   = mb_substr( sanitize_text_field( (string) ( $in['route'] ?? '' ) ), 0, 120 );
		$key     = 'obc_support_rl_' . $user_id;
		$n       = (int) get_transient( $key );
		if ( $n >= 10 ) {
			throw ApiException::conflict( 'too_many', __( 'Je hebt het afgelopen uur al een paar vragen gestuurd. Probeer het later opnieuw.', 'online-basketball-coach' ) );
		}
		set_transient( $key, $n + 1, HOUR_IN_SECONDS );
		global $wpdb;
		$club  = (int) get_user_meta( $user_id, 'obc_current_club', true );
		$name  = $club ? (string) $wpdb->get_var( $wpdb->prepare( 'SELECT name FROM ' . Db::table( 'clubs' ) . ' WHERE id = %d', $club ) ) : ''; // phpcs:ignore
		$user  = get_userdata( $user_id );
		$lines = [
			$message,
			'',
			'---',
			sprintf( __( 'Coach: %1$s <%2$s> (#%3$d)', 'online-basketball-coach' ), $user ? $user->display_name : '?', $user ? $user->user_email : '?', $user_id ),
			sprintf( __( 'Coachomgeving: %1$s (#%2$d)', 'online-basketball-coach' ), $name ?: '-', $club ),
			sprintf( __( 'Scherm: #/%s', 'online-basketball-coach' ), $route ?: 'dashboard' ),
			sprintf( __( 'Versie: %s', 'online-basketball-coach' ), OBC_VERSION ),
			sprintf( __( 'Browser: %s', 'online-basketball-coach' ), mb_substr( sanitize_text_field( (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ) ), 0, 200 ) ), // phpcs:ignore
		];
		$headers = [ 'Content-Type: text/plain; charset=UTF-8' ];
		if ( $user && is_email( $user->user_email ) ) {
			$headers[] = 'Reply-To: ' . $user->display_name . ' <' . $user->user_email . '>';
		}
		$ok = wp_mail( self::support_email(), '[' . obc_brand() . '] ' . $subject, implode( "\n", $lines ), $headers );
		if ( ! $ok ) {
			throw ApiException::conflict( 'mail_failed', __( 'Je vraag kon niet worden verstuurd. Probeer het later opnieuw.', 'online-basketball-coach' ) );
		}
		return [ 'notice' => __( 'Je vraag is verstuurd. Je krijgt antwoord per e-mail.', 'online-basketball-coach' ) ];
	}
}
