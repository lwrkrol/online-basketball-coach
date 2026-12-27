<?php
namespace OBC;

use OBC\Api\V1\Router;
use OBC\Frontend\App;
use OBC\Infrastructure\Migrations\Migrator;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	public static function activate(): void {
		Migrator::migrate();
		get_role( 'administrator' )?->add_cap( 'obc_platform_admin' );
		\OBC\Domain\Core\ClubService::central_id();
		// A page with the app, so the plugin works right after activation.
		if ( ! get_option( 'obc_app_page_id' ) || ! get_post( (int) get_option( 'obc_app_page_id' ) ) ) {
			$id = wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => __( 'Coach', 'online-basketball-coach' ), 'post_name' => 'coach', 'post_content' => '<!-- wp:shortcode -->[online_basketball_coach]<!-- /wp:shortcode -->' ] );
			if ( $id && ! is_wp_error( $id ) ) {
				update_option( 'obc_app_page_id', (int) $id );
			}
		}
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( 'obc_daily' );
	}

	public static function boot(): void {
		Migrator::maybe_migrate();
		load_plugin_textdomain( 'online-basketball-coach', false, dirname( plugin_basename( OBC_FILE ) ) . '/languages' );
		// Library content filled in another language (Dutch) follows the site language, once.
		add_action( 'init', [ \OBC\Domain\Plans\ContentConvert::class, 'maybe_run' ], 20 );
		add_action( 'rest_api_init', [ Router::class, 'register' ] );
		App::init();
		\OBC\Frontend\AdminLock::init();
		\OBC\Frontend\Auth::init();
		\OBC\Domain\Core\AccountCleanup::init();
		\OBC\Domain\Core\AccountService::init();
		\OBC\Domain\Matches\MatchService::init();
		\OBC\Domain\Billing\Subscription::init();
		\OBC\Domain\Help\HelpContent::init();
		if ( is_admin() ) {
			\OBC\Admin\SettingsAdmin::init();
			\OBC\Admin\BillingAdmin::init();
			\OBC\Admin\HelpAdmin::init();
			\OBC\Admin\LeerlijnAdmin::init();
		}
	}
}
