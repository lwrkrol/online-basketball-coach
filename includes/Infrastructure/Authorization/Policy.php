<?php
namespace OBC\Infrastructure\Authorization;

use OBC\Infrastructure\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Central authorization service (overgenomen uit TC Manager, ingekort tot de coachmodules).
 * WordPress capabilities are only used for platform rights (obc_platform_admin); rights within a workspace
 * (club or personal licence) come from obc_club_memberships and are re-read on every request.
 *
 * Online Basketball Coach is voor zelfstandige coaches: elke omgeving heeft één gebruiker met de rol club_admin
 * ("Coach"). De andere rollen blijven bestaan voor compatibiliteit met de TC Manager-code, maar worden niet uitgedeeld.
 */
final class Policy {

	private const CAPS = [
		'club_admin' => [ 'club.settings', 'members.manage', 'season.manage', 'category.manage', 'document.write', 'meeting.manage', 'team.read', 'team.write', 'audit.read' ],
		'tc_member'  => [ 'category.manage', 'document.write', 'meeting.manage', 'team.read', 'team.write' ],
		'trainer'    => [ 'team.read' ],
	];

	private static array $cache       = [];
	private static array $teams_cache = [];

	public static function roles(): array {
		return [
			'club_admin' => __( 'Coach', 'online-basketball-coach' ),
			'tc_member'  => __( 'Coach', 'online-basketball-coach' ),
			'trainer'    => __( 'Trainer/coach', 'online-basketball-coach' ),
		];
	}

	public static function assignable_roles(): array {
		return array_keys( self::CAPS );
	}

	public static function role_caps( string $role ): array {
		return self::CAPS[ $role ] ?? [];
	}

	public static function role_label( string $role ): string {
		return self::roles()[ $role ] ?? $role;
	}

	public static function membership( int $user_id, int $club_id ): ?array {
		if ( $user_id <= 0 || $club_id <= 0 ) {
			return null;
		}
		$key = "{$user_id}:{$club_id}";
		if ( array_key_exists( $key, self::$cache ) ) {
			return self::$cache[ $key ];
		}
		global $wpdb;
		$m   = Db::table( 'club_memberships' );
		$c   = Db::table( 'clubs' );
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT m.*, c.name AS club_name, c.timezone FROM {$m} m JOIN {$c} c ON c.id = m.club_id
				 WHERE m.wp_user_id = %d AND m.club_id = %d AND m.status = 'active' AND c.status = 'active'",
				$user_id,
				$club_id
			),
			ARRAY_A
		);
		return self::$cache[ $key ] = $row ?: null;
	}

	public static function flush(): void {
		self::$cache       = [];
		self::$teams_cache = [];
	}

	public static function can( int $user_id, int $club_id, string $cap ): bool {
		$m = self::membership( $user_id, $club_id );
		if ( ! $m ) {
			return false;
		}
		$allowed = in_array( $cap, self::CAPS[ $m['role_key'] ] ?? [], true );
		return (bool) apply_filters( 'obc_can', $allowed, $user_id, $club_id, $cap, $m['role_key'] );
	}

	public static function caps( int $user_id, int $club_id ): array {
		$m = self::membership( $user_id, $club_id );
		if ( ! $m ) {
			return [];
		}
		return array_values( array_filter( self::CAPS[ $m['role_key'] ] ?? [], static fn( $cap ) => self::can( $user_id, $club_id, $cap ) ) );
	}

	/** Object scope for team-bound roles. Null means "all teams of the workspace". */
	public static function team_scope( int $user_id, int $club_id ): ?array {
		$m = self::membership( $user_id, $club_id );
		if ( ! $m || 'trainer' !== $m['role_key'] ) {
			return null;
		}
		return self::trainer_teams( $user_id, $club_id );
	}

	/** Teams the user trains (any season, any trainer role), via the assignment's user or the linked person. */
	public static function trainer_teams( int $user_id, int $club_id ): array {
		if ( $user_id <= 0 || $club_id <= 0 ) {
			return [];
		}
		$key = "{$user_id}:{$club_id}";
		if ( isset( self::$teams_cache[ $key ] ) ) {
			return self::$teams_cache[ $key ];
		}
		global $wpdb;
		$ta  = Db::table( 'trainer_assignments' );
		$p   = Db::table( 'persons' );
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT ta.team_id FROM {$ta} ta LEFT JOIN {$p} p ON p.id = ta.person_id AND p.club_id = ta.club_id
				 WHERE ta.club_id = %d AND (ta.wp_user_id = %d OR p.wp_user_id = %d)",
				$club_id,
				$user_id,
				$user_id
			)
		) ?: [];
		return self::$teams_cache[ $key ] = array_map( 'intval', $ids );
	}

	public static function clubs_for( int $user_id ): array {
		global $wpdb;
		$m    = Db::table( 'club_memberships' );
		$c    = Db::table( 'clubs' );
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.id, c.name, c.slug, c.sport, c.timezone, c.settings, m.role_key FROM {$m} m JOIN {$c} c ON c.id = m.club_id
				 WHERE m.wp_user_id = %d AND m.status = 'active' AND c.status = 'active' ORDER BY c.name",
				$user_id
			),
			ARRAY_A
		) ?: [];
		return array_map(
			static function ( $r ) use ( $user_id ) {
				$settings = json_decode( (string) $r['settings'], true ) ?: [];
				return [
					'id'          => (int) $r['id'],
					'name'        => $r['name'],
					'slug'        => $r['slug'],
					'sport'       => 'basketball',
					'kind'        => $settings['kind'] ?? 'club',
					'timezone'    => $r['timezone'],
					'role'        => $r['role_key'],
					'role_label'  => self::role_label( $r['role_key'] ),
					'caps'        => self::caps( $user_id, (int) $r['id'] ),
					'trains'      => (bool) self::trainer_teams( $user_id, (int) $r['id'] ),
					'playbook'    => true,
					'season_plan' => \OBC\Domain\Plans\SeasonPlanService::available( \OBC\Infrastructure\Context::system( (int) $r['id'] ) ),
					'menu_hidden' => [],
					'logo_url'    => obc_site_logo_url(),
				];
			},
			$rows
		);
	}

	public static function is_platform_admin( int $user_id ): bool {
		return user_can( $user_id, 'obc_platform_admin' );
	}
}
