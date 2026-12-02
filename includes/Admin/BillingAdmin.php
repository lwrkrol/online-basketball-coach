<?php
namespace OBC\Admin;

use OBC\Domain\Billing\Mollie;
use OBC\Domain\Billing\Subscription;

defined( 'ABSPATH' ) || exit;

/**
 * Who has paid, at a glance: a column "Abonnement" in Users and a view "Niet betaald". Warnings when people can use the
 * app without paying: the subscription is off while anyone may register, or Mollie runs with a test key.
 */
final class BillingAdmin {

	public static function init(): void {
		add_filter( 'manage_users_columns', [ self::class, 'column' ] );
		add_filter( 'manage_users_custom_column', [ self::class, 'cell' ], 10, 3 );
		add_filter( 'views_users', [ self::class, 'views' ] );
		add_action( 'pre_get_users', [ self::class, 'filter' ] );
		add_action( 'admin_notices', [ self::class, 'notices' ] );
	}

	/** [state, label] of a user: free, paid, expired, unpaid, or '' when the subscription is off. */
	public static function state( int $uid ): array {
		if ( ! Subscription::enabled() ) {
			return [ '', '—' ];
		}
		if ( Subscription::exempt( $uid ) ) {
			return [ 'free', __( 'Gratis toegang', 'online-basketball-coach' ) ];
		}
		$d = Subscription::data( $uid );
		if ( Subscription::active( $uid ) ) {
			/* translators: %s: date */
			return [ 'paid', sprintf( __( 'Betaald t/m %s', 'online-basketball-coach' ), wp_date( get_option( 'date_format' ), strtotime( (string) $d['paid_until'] . ' 12:00:00' ) ) ) ];
		}
		return $d['paid_until'] ? [ 'expired', __( 'Verlopen', 'online-basketball-coach' ) ] : [ 'unpaid', __( 'Niet betaald', 'online-basketball-coach' ) ];
	}

	public static function column( array $cols ): array {
		if ( Subscription::enabled() && current_user_can( 'obc_platform_admin' ) ) {
			$cols['obc_sub'] = __( 'Abonnement', 'online-basketball-coach' );
		}
		return $cols;
	}

	public static function cell( $out, string $col, int $uid ) {
		if ( 'obc_sub' !== $col ) {
			return $out;
		}
		[ $st, $label ] = self::state( $uid );
		$color = [ 'paid' => '#2f6e22', 'free' => '#015c8c', 'expired' => '#b44a0f', 'unpaid' => '#b32d2e' ][ $st ] ?? '#646970';
		return '<span style="color:' . esc_attr( $color ) . ';font-weight:600">' . esc_html( $label ) . '</span>';
	}

	/** Users who signed up but never paid (and are not exempt or site administrators). */
	private static function unpaid_ids(): array {
		$ids = get_users( [ 'fields' => 'ID', 'number' => 5000, 'role__not_in' => [ 'administrator' ] ] );
		return array_values( array_filter( array_map( 'intval', $ids ), static fn( $id ) => 'unpaid' === self::state( $id )[0] ) );
	}

	public static function views( array $views ): array {
		if ( ! Subscription::enabled() || ! current_user_can( 'obc_platform_admin' ) ) {
			return $views;
		}
		$n   = count( self::unpaid_ids() );
		$cur = isset( $_GET['obc_unpaid'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		/* translators: %d: number of users */
		$views['obc_unpaid'] = '<a href="' . esc_url( admin_url( 'users.php?obc_unpaid=1' ) ) . '"' . ( $cur ? ' class="current" aria-current="page"' : '' ) . '>' . esc_html( sprintf( __( 'Niet betaald (%d)', 'online-basketball-coach' ), $n ) ) . '</a>';
		return $views;
	}

	public static function filter( \WP_User_Query $q ): void {
		if ( ! is_admin() || ! isset( $_GET['obc_unpaid'] ) || ! current_user_can( 'obc_platform_admin' ) || ! function_exists( 'get_current_screen' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || 'users' !== $screen->id ) {
			return;
		}
		remove_action( 'pre_get_users', [ self::class, 'filter' ] );
		$ids = self::unpaid_ids();
		add_action( 'pre_get_users', [ self::class, 'filter' ] );
		$q->set( 'include', $ids ?: [ 0 ] );
	}

	public static function notices(): void {
		if ( ! current_user_can( 'obc_platform_admin' ) && ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$link = '<a href="' . esc_url( admin_url( 'admin.php?page=obc#obc-billing' ) ) . '">' . esc_html__( 'Instellingen', 'online-basketball-coach' ) . '</a>';
		if ( ! Subscription::enabled() && get_option( 'users_can_register' ) ) {
			echo '<div class="notice notice-warning"><p><strong>' . esc_html( obc_brand() ) . ':</strong> ' . esc_html__( 'Het betaalde abonnement staat uit en iedereen kan zich registreren. Nieuwe coaches gebruiken de app dan gratis. Zet "Abonnement verplicht" aan als coaches moeten betalen.', 'online-basketball-coach' ) . ' ' . $link . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		if ( Subscription::enabled() && Mollie::configured() && Mollie::test_mode() ) {
			echo '<div class="notice notice-warning"><p><strong>' . esc_html( obc_brand() ) . ':</strong> ' . esc_html__( 'Mollie draait met een testsleutel (test_…). Bij aanmelden kan iedereen in de testbetaling zelf "betaald" kiezen, zonder echt te betalen. Vul de live-sleutel in om echt te laten betalen.', 'online-basketball-coach' ) . ' ' . $link . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
	}
}
