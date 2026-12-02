<?php
namespace OBC\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * Coaches never see wp-admin: after logging in and whenever they open wp-admin (dashboard, profile) they go to the app;
 * the admin bar is hidden for them. Site administrators (manage_options or obc_platform_admin) keep wp-admin.
 * AJAX, admin-post (forms) and REST keep working. Off with add_filter( 'obc_lock_admin', '__return_false' ).
 */
final class AdminLock {

	public static function init(): void {
		add_filter( 'login_redirect', [ self::class, 'login_redirect' ], 99, 3 );
		add_action( 'admin_init', [ self::class, 'block' ], 1 );
		add_filter( 'show_admin_bar', [ self::class, 'admin_bar' ], 99 );
		add_filter( 'registration_redirect', static fn() => wp_login_url( obc_app_url() ) );
	}

	/** Users who keep wp-admin. */
	public static function is_staff( $user = null ): bool {
		$user = $user instanceof \WP_User ? $user : wp_get_current_user();
		return ! $user || ! $user->exists() || user_can( $user, 'manage_options' ) || user_can( $user, 'obc_platform_admin' ) || ! apply_filters( 'obc_lock_admin', true, $user );
	}

	public static function login_redirect( $to, $requested, $user ) {
		if ( $user instanceof \WP_User && ! self::is_staff( $user ) ) {
			return obc_app_url();
		}
		return $to;
	}

	public static function block(): void {
		if ( wp_doing_ajax() || ( defined( 'DOING_CRON' ) && DOING_CRON ) || ( defined( 'WP_CLI' ) && WP_CLI ) || self::is_staff() ) {
			return;
		}
		$script = basename( (string) ( $_SERVER['SCRIPT_NAME'] ?? '' ) ); // phpcs:ignore
		if ( in_array( $script, [ 'admin-ajax.php', 'admin-post.php', 'async-upload.php' ], true ) ) {
			return;
		}
		wp_safe_redirect( obc_app_url() );
		exit;
	}

	public static function admin_bar( $show ) {
		return self::is_staff() ? $show : false;
	}
}
