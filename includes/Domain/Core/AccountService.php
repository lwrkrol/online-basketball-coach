<?php
namespace OBC\Domain\Core;

use OBC\Infrastructure\ApiException;
use OBC\Infrastructure\Authorization\Policy;
use OBC\Infrastructure\Db;
use OBC\Infrastructure\Input;

defined( 'ABSPATH' ) || exit;

/**
 * The coach's own account (#/account): name, e-mail address, password and deleting the account.
 * Changing the e-mail address, the password or deleting asks for the current password.
 * Deleting goes through wp_delete_user, so AccountCleanup removes the coach's own workspace.
 */
final class AccountService {

	/** GET /account */
	public static function get( int $user_id ): array {
		$u = get_userdata( $user_id );
		if ( ! $u ) {
			throw ApiException::not_found();
		}
		global $wpdb;
		$central = ClubService::central_id( false );
		$rows    = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT c.id, c.name, m.role_key FROM ' . Db::table( 'club_memberships' ) . ' m JOIN ' . Db::table( 'clubs' ) . ' c ON c.id = m.club_id WHERE m.wp_user_id = %d AND c.id <> %d ORDER BY c.name', $user_id, $central ), ARRAY_A ); // phpcs:ignore
		$counts  = static function ( int $club ) use ( $wpdb ): array {
			$n = static fn( string $t, string $extra = '' ) => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::table( $t ) . ' WHERE club_id = %d' . $extra, $club ) ); // phpcs:ignore
			return [ 'teams' => $n( 'teams' ), 'trainings' => $n( 'trainings' ), 'exercises' => $n( 'exercises' ), 'skills' => $n( 'skill_library' ) ];
		};
		$admin = Policy::is_platform_admin( $user_id );
		return [
			'name'         => $u->display_name,
			'first_name'   => (string) $u->first_name,
			'last_name'    => (string) $u->last_name,
			'email'        => $u->user_email,
			'login'        => $u->user_login,
			'registered'   => substr( (string) $u->user_registered, 0, 10 ),
			'pending'      => self::pending( $user_id ),
			'workspaces'   => array_map( static fn( $r ) => [ 'id' => (int) $r['id'], 'name' => $r['name'], 'role' => $r['role_key'], 'own' => 'club_admin' === $r['role_key'], 'counts' => $counts( (int) $r['id'] ) ], $rows ),
			'site_admin'   => $admin,
			'can_delete'   => ! $admin,
			'reset_url'    => wp_lostpassword_url(),
			'billing'      => \OBC\Domain\Billing\Subscription::state( $user_id ),
		];
	}

	/** PATCH /account {first_name, last_name, name}: profile only. */
	public static function update( int $user_id, array $in ): array {
		$data = [ 'ID' => $user_id ];
		foreach ( [ 'first_name', 'last_name' ] as $k ) {
			if ( array_key_exists( $k, $in ) ) {
				$data[ $k ] = Input::str( $in, $k, 60 );
			}
		}
		if ( array_key_exists( 'name', $in ) ) {
			$data['display_name'] = Input::required( Input::str( $in, 'name', 120 ), 'name' );
		}
		$r = wp_update_user( $data );
		if ( is_wp_error( $r ) ) {
			throw ApiException::invalid( 'account', $r->get_error_message() );
		}
		return self::get( $user_id ) + [ 'notice' => __( 'Je gegevens zijn opgeslagen.', 'online-basketball-coach' ) ];
	}

	private static function check_password( int $user_id, array $in ): void {
		$u  = get_userdata( $user_id );
		$pw = (string) ( $in['password'] ?? '' );
		if ( ! $u || '' === $pw || ! wp_check_password( $pw, $u->user_pass, $user_id ) ) {
			throw ApiException::invalid( 'wrong_password', __( 'Je huidige wachtwoord klopt niet.', 'online-basketball-coach' ), [ 'fields' => [ 'password' => __( 'Klopt niet.', 'online-basketball-coach' ) ] ] );
		}
	}

	/**
	 * POST /account/email {email, password}: the new address only takes effect after the coach clicks the link
	 * sent to it, so a typo never locks him out.
	 */
	public static function change_email( int $user_id, array $in ): array {
		self::check_password( $user_id, $in );
		$email = sanitize_email( (string) ( $in['email'] ?? '' ) );
		if ( ! is_email( $email ) ) {
			throw ApiException::invalid( 'email', __( 'Vul een geldig e-mailadres in.', 'online-basketball-coach' ), [ 'fields' => [ 'email' => __( 'Ongeldig.', 'online-basketball-coach' ) ] ] );
		}
		$u = get_userdata( $user_id );
		if ( strtolower( $email ) === strtolower( $u->user_email ) ) {
			throw ApiException::invalid( 'email', __( 'Dit is al je e-mailadres.', 'online-basketball-coach' ) );
		}
		$other = email_exists( $email );
		if ( $other && (int) $other !== $user_id ) {
			throw ApiException::invalid( 'email_taken', __( 'Dit e-mailadres is al in gebruik.', 'online-basketball-coach' ) );
		}
		$hash = wp_generate_password( 32, false );
		update_user_meta( $user_id, 'obc_new_email', [ 'hash' => $hash, 'email' => $email, 'until' => time() + DAY_IN_SECONDS ] );
		$url = add_query_arg( [ 'obc_email' => $hash, 'u' => $user_id ], self::app_url() );
		$msg = sprintf(
			/* translators: 1: name, 2: link */
			__( "Hallo %1\$s,\n\nJe wilt je e-mailadres bij Online Basketball Coach wijzigen naar dit adres. Klik binnen 24 uur op deze link om het te bevestigen:\n\n%2\$s\n\nHeb je dit niet zelf gedaan? Dan kun je deze e-mail negeren.", 'online-basketball-coach' ),
			$u->display_name,
			$url
		);
		if ( ! wp_mail( $email, __( '[Online Basketball Coach] Bevestig je nieuwe e-mailadres', 'online-basketball-coach' ), $msg ) ) {
			throw ApiException::conflict( 'mail_failed', __( 'De bevestigingsmail kon niet worden verstuurd. Probeer het later opnieuw.', 'online-basketball-coach' ) );
		}
		return self::get( $user_id ) + [
			/* translators: %s: e-mail address */
			'notice' => sprintf( __( 'We hebben een bevestigingslink gestuurd naar %s. Je e-mailadres verandert pas na het klikken op die link.', 'online-basketball-coach' ), $email ),
		];
	}

	/** DELETE /account/email: cancels a pending change. */
	public static function cancel_email( int $user_id ): array {
		delete_user_meta( $user_id, 'obc_new_email' );
		return self::get( $user_id );
	}

	private static function pending( int $user_id ): ?string {
		$p = get_user_meta( $user_id, 'obc_new_email', true );
		return is_array( $p ) && (int) ( $p['until'] ?? 0 ) > time() ? (string) $p['email'] : null;
	}

	/** The link from the confirmation mail (?obc_email=…&u=…), handled on init. */
	public static function confirm_link(): void {
		if ( empty( $_GET['obc_email'] ) || empty( $_GET['u'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$user_id = (int) $_GET['u']; // phpcs:ignore WordPress.Security.NonceVerification
		$hash    = sanitize_text_field( wp_unslash( $_GET['obc_email'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$p       = get_user_meta( $user_id, 'obc_new_email', true );
		$ok      = is_array( $p ) && (int) ( $p['until'] ?? 0 ) > time() && hash_equals( (string) $p['hash'], $hash );
		if ( $ok ) {
			$other = email_exists( $p['email'] );
			$ok    = ! $other || (int) $other === $user_id;
		}
		if ( $ok ) {
			$r  = wp_update_user( [ 'ID' => $user_id, 'user_email' => $p['email'] ] );
			$ok = ! is_wp_error( $r );
			delete_user_meta( $user_id, 'obc_new_email' );
		}
		wp_safe_redirect( remove_query_arg( [ 'obc_email', 'u' ], self::app_url() ) . '#/account/' . ( $ok ? 'email-ok' : 'email-fout' ) );
		exit;
	}

	/** POST /account/password {password, new_password}: logs out other devices; this browser stays logged in. */
	public static function change_password( int $user_id, array $in ): array {
		self::check_password( $user_id, $in );
		$new = (string) ( $in['new_password'] ?? '' );
		if ( mb_strlen( $new ) < 10 ) {
			throw ApiException::invalid( 'weak_password', __( 'Kies een wachtwoord van minstens 10 tekens.', 'online-basketball-coach' ), [ 'fields' => [ 'new_password' => __( 'Te kort.', 'online-basketball-coach' ) ] ] );
		}
		if ( $new === (string) $in['password'] ) {
			throw ApiException::invalid( 'same_password', __( 'Je nieuwe wachtwoord is hetzelfde als je huidige.', 'online-basketball-coach' ) );
		}
		// wp_update_user sends WordPress' "password changed" mail and gives this browser a new login (new session token).
		$keep = wp_get_session_token();
		$grab = static function ( $cookie, $expire, $expiration, $uid, $scheme, $token ) use ( &$keep ) {
			$keep = (string) $token;
		};
		add_action( 'set_logged_in_cookie', $grab, 10, 6 );
		$r = wp_update_user( [ 'ID' => $user_id, 'user_pass' => $new ] );
		remove_action( 'set_logged_in_cookie', $grab, 10 );
		if ( is_wp_error( $r ) ) {
			throw ApiException::invalid( 'account', $r->get_error_message() );
		}
		\WP_Session_Tokens::get_instance( $user_id )->destroy_others( $keep );
		return [ 'notice' => __( 'Je wachtwoord is gewijzigd. Op andere apparaten moet je opnieuw inloggen.', 'online-basketball-coach' ), 'reload' => true ];
	}

	/** POST /account/delete {password, confirm: "VERWIJDER"}: deletes the WP user and the own workspace. */
	public static function delete( int $user_id, array $in ): array {
		if ( Policy::is_platform_admin( $user_id ) ) {
			throw ApiException::conflict( 'site_admin', __( 'Een sitebeheerder kan zijn account niet hier verwijderen.', 'online-basketball-coach' ) );
		}
		self::check_password( $user_id, $in );
		// The word the screen asks for: VERWIJDER, or DELETE on an English site (both always work).
		if ( ! in_array( strtoupper( trim( (string) ( $in['confirm'] ?? '' ) ) ), [ 'VERWIJDER', 'DELETE' ], true ) ) {
			throw ApiException::invalid( 'confirm', __( 'Typ VERWIJDER om te bevestigen.', 'online-basketball-coach' ), [ 'fields' => [ 'confirm' => __( 'Typ VERWIJDER.', 'online-basketball-coach' ) ] ] );
		}
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$to = home_url( '/' );
		wp_logout();
		if ( ! wp_delete_user( $user_id ) ) {
			throw ApiException::conflict( 'delete_failed', __( 'Je account kon niet worden verwijderd. Neem contact op met de sitebeheerder.', 'online-basketball-coach' ) );
		}
		return [ 'deleted' => true, 'redirect' => $to ];
	}

	private static function app_url(): string {
		$page = (int) get_option( 'obc_app_page_id' );
		return $page && get_post( $page ) ? (string) get_permalink( $page ) : home_url( '/' );
	}

	public static function init(): void {
		add_action( 'init', [ self::class, 'confirm_link' ] );
	}
}
