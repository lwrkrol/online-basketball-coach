<?php
namespace OBC\Domain\Core;

use OBC\Domain\Plans\PlanService;
use OBC\Infrastructure\ApiException;
use OBC\Infrastructure\Audit\AuditLogger;
use OBC\Infrastructure\Authorization\Policy;
use OBC\Infrastructure\Context;
use OBC\Infrastructure\Db;
use OBC\Infrastructure\Input;

defined( 'ABSPATH' ) || exit;

/**
 * Coachomgevingen (in de tabel "clubs", zoals in TC Manager): één omgeving per zelfstandige coach, met de coach als
 * beheerder. Clubcoaches werken met hun vereniging in TC Portaal (tcportaal.nl); daarom zijn er hier geen leden.
 */
final class ClubService {

	/** NBB-leeftijdscategorieën (Wedstrijdreglement B.3), zoals in TC Manager. [naam, code, min, max] */
	public const NBB_CATEGORIES = [
		[ 'U10 (Peanuts)', 'U10', 5, 9 ],
		[ 'U12', 'U12', 10, 11 ],
		[ 'U14', 'U14', 12, 13 ],
		[ 'U16', 'U16', 14, 15 ],
		[ 'U18', 'U18', 16, 17 ],
		[ 'U20', 'U20', 18, 19 ],
		[ 'U22', 'U22', 20, 21 ],
		[ 'Senioren', 'SE', 18, 99 ],
	];

	/* ---------- central exercise bank ---------- */

	/**
	 * The central exercise bank: a workspace of the site (kind "central") whose exercises every coach sees.
	 * Site administrators (obc_platform_admin) are its members. Created on first use, with the skills of the
	 * Masterplan template so its exercises can be linked to the same skills coaches have.
	 */
	public static function central_id( bool $create = true ): int {
		global $wpdb;
		$id = (int) get_option( 'obc_central_club', 0 );
		if ( $id && $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Db::table( 'clubs' ) . ' WHERE id = %d', $id ) ) ) { // phpcs:ignore
			return $id;
		}
		if ( ! $create ) {
			return 0;
		}
		$id = self::create_club( __( 'Centrale oefeningenbank', 'online-basketball-coach' ), 'central', 0 );
		update_option( 'obc_central_club', $id, false );
		$ctx = Context::system( $id );
		$tpl = PlanService::templates( $ctx );
		$rows = $tpl ? array_values( (array) ( reset( $tpl )['skills'] ?? [] ) ) : [];
		if ( $rows ) {
			$lib = new \OBC\Domain\Plans\SkillLibrary( $ctx );
			$lib->import( [ 'rows' => array_map( static fn( $row, $n ) => $row + [ '_line' => $n + 1 ], $rows, array_keys( $rows ) ), 'dry_run' => false, 'update_existing' => false, 'source' => 'template' ] );
			$lib->link_related_by_title( $rows );
		}
		CentralBank::sync();
		return $id;
	}

	/** A site administrator is a member (administrator) of the central bank. */
	public static function ensure_central_member( int $user_id ): void {
		if ( ! Policy::is_platform_admin( $user_id ) ) {
			return;
		}
		$club = self::central_id();
		if ( Policy::membership( $user_id, $club ) ) {
			return;
		}
		global $wpdb;
		$m = Db::table( 'club_memberships' );
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$m} (club_id, wp_user_id, role_key, status, created_at) VALUES (%d, %d, 'club_admin', 'active', %s) ON DUPLICATE KEY UPDATE status = 'active', role_key = 'club_admin'", $club, $user_id, Db::now() ) ); // phpcs:ignore
		Policy::flush();
		self::person_for_user( Context::system( $club ), $user_id );
	}

	/* ---------- the current user ---------- */

	public static function me( int $user_id ): array {
		self::ensure_central_member( $user_id );
		$u     = get_userdata( $user_id );
		$clubs = Policy::clubs_for( $user_id );
		return [
			'user'           => [ 'id' => $user_id, 'name' => $u ? $u->display_name : '', 'email' => $u ? $u->user_email : '' ],
			'clubs'          => $clubs,
			'current_club'   => (int) get_user_meta( $user_id, 'obc_current_club', true ),
			'can_create'     => self::may_create_workspace( $user_id ),
			'platform_admin' => Policy::is_platform_admin( $user_id ),
			'billing'        => \OBC\Domain\Billing\Subscription::state( $user_id ),
		];
	}

	public static function set_current( int $user_id, int $club ): array {
		if ( ! Policy::membership( $user_id, $club ) ) {
			throw ApiException::forbidden();
		}
		update_user_meta( $user_id, 'obc_current_club', $club );
		return [ 'current_club' => $club ];
	}

	public static function update_me( int $user_id, array $in ): array {
		$name = Input::str( $in, 'name', 120 );
		if ( '' !== $name ) {
			wp_update_user( [ 'ID' => $user_id, 'display_name' => $name ] );
		}
		return self::me( $user_id );
	}

	/** Self-service: every logged-in coach may start one environment of his own (setting); platform admins always. */
	public static function may_create_workspace( int $user_id ): bool {
		if ( Policy::is_platform_admin( $user_id ) ) {
			return true;
		}
		if ( ! get_option( 'obc_allow_signup', 1 ) ) {
			return false;
		}
		global $wpdb;
		$own = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::table( 'club_memberships' ) . " WHERE wp_user_id = %d AND role_key = 'club_admin' AND club_id <> %d", $user_id, self::central_id( false ) ) ); // phpcs:ignore
		return 0 === $own;
	}

	/**
	 * POST /clubs {name}: the coach's own environment with the user as administrator, the NBB age categories,
	 * the default skill categories and the current season.
	 */
	public static function create_workspace( int $user_id, array $in ): array {
		if ( ! self::may_create_workspace( $user_id ) ) {
			throw ApiException::forbidden();
		}
		if ( \OBC\Domain\Billing\Subscription::required( $user_id ) && ! \OBC\Domain\Billing\Subscription::active( $user_id ) ) {
			throw new ApiException( 'subscription_required', __( 'Sluit eerst een abonnement af.', 'online-basketball-coach' ), 402 );
		}
		$name = Input::required( Input::str( $in, 'name', 190 ), 'name' );
		$kind = 'personal';
		$id   = self::create_club( $name, $kind, $user_id );
		update_user_meta( $user_id, 'obc_current_club', $id );
		// A new coach starts with the skills of the central bank; its exercises he sees directly, linked to them.
		self::central_id( true );
		$ctx = new Context( $user_id, $id );
		CentralBank::copy_to( $ctx );
		// A basic planning on the planbord from those skills; the coach changes it as he likes.
		try {
			\OBC\Domain\Plans\SeasonPlanService::seed_basis( $ctx );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		// And a draft development plan, ready to adapt: on a Dutch site the Masterplan (its skills from the central
		// bank, its exercises, and its planning on the planbord), elsewhere the basic plan.
		try {
			$tpls = PlanService::templates( $ctx );
			$key  = \OBC\Domain\Plans\ContentI18n::nbb() && isset( $tpls['nbb-masterplan-2026'] ) ? 'nbb-masterplan-2026' : \OBC\Domain\Plans\BasisTemplate::KEY;
			( new PlanService( $ctx ) )->create( [ 'template' => $key ] );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		AuditLogger::log( $id, 'club.created', 'club', $id, [ 'kind' => $kind ] );
		return self::me( $user_id ) + [ 'created' => $id ];
	}

	/** Creates a workspace with defaults; also used by wp-admin. Returns the id. */
	public static function create_club( string $name, string $kind, int $admin_user ): int {
		global $wpdb;
		$slug = sanitize_title( $name ) ?: 'werkruimte';
		$base = $slug;
		$n    = 1;
		while ( $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Db::table( 'clubs' ) . ' WHERE slug = %s', $slug ) ) ) { // phpcs:ignore
			$slug = $base . '-' . ( ++$n );
		}
		$now = Db::now();
		$wpdb->insert( Db::table( 'clubs' ), [ 'slug' => $slug, 'name' => $name, 'sport' => 'basketball', 'timezone' => wp_timezone_string() ?: 'Europe/Amsterdam', 'locale' => get_locale(), 'status' => 'active', 'settings' => wp_json_encode( [ 'kind' => $kind ] ), 'created_at' => $now, 'updated_at' => $now ] );
		$id = (int) $wpdb->insert_id;
		if ( $admin_user ) {
			$wpdb->insert( Db::table( 'club_memberships' ), [ 'club_id' => $id, 'wp_user_id' => $admin_user, 'role_key' => 'club_admin', 'status' => 'active', 'created_at' => $now ] );
		}
		Policy::flush();
		$ctx = Context::system( $id );
		self::seed_categories( $ctx );
		PlanService::types_for( $ctx );
		if ( 'central' !== $kind ) {
			$season = SeasonService::default_for();
			$ctx->repo( 'seasons' )->insert( $season + [ 'status' => 'active' ] );
		}
		if ( $admin_user ) {
			self::person_for_user( $ctx, $admin_user );
		}
		return $id;
	}

	public static function seed_categories( Context $ctx ): void {
		$repo = $ctx->repo( 'categories' );
		$have = array_map( 'strtoupper', array_column( $repo->all(), 'code' ) );
		foreach ( self::NBB_CATEGORIES as $n => [ $name, $code, $min, $max ] ) {
			if ( ! in_array( $code, $have, true ) ) {
				$repo->insert( [ 'name' => \OBC\Domain\Plans\ContentI18n::category( $name ), 'code' => $code, 'age_min' => $min, 'age_max' => $max, 'gender' => 'mixed', 'custom' => 0, 'sort' => $n + 1 ] );
			}
		}
	}

	/** The person record of a member (trainers are linked to teams through a person). Created when missing. */
	public static function person_for_user( Context $ctx, int $user_id ): int {
		$repo = $ctx->repo( 'persons' );
		$p    = $repo->first( [ 'wp_user_id' => $user_id ] );
		if ( $p ) {
			return (int) $p['id'];
		}
		$u     = get_userdata( $user_id );
		$first = $u ? ( $u->first_name ?: $u->display_name ) : '';
		$last  = $u ? (string) $u->last_name : '';
		return $repo->insert( [ 'kind' => 'trainer', 'is_trainer' => 1, 'first_name' => mb_substr( $first ?: __( 'Trainer', 'online-basketball-coach' ), 0, 80 ), 'last_name' => mb_substr( $last, 0, 120 ), 'email' => $u ? $u->user_email : null, 'wp_user_id' => $user_id, 'status' => 'active' ] );
	}

	/* ---------- settings ---------- */

	public static function settings( Context $ctx ): array {
		global $wpdb;
		$c = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::table( 'clubs' ) . ' WHERE id = %d', $ctx->club ), ARRAY_A ); // phpcs:ignore
		if ( ! $c ) {
			throw ApiException::not_found();
		}
		$s = json_decode( (string) $c['settings'], true ) ?: [];
		return [
			'name'     => $c['name'],
			'city'     => (string) $c['city'],
			'logo_url' => obc_site_logo_url(),
			'can_edit' => $ctx->can( 'club.settings' ),
		];
	}

	public static function update_settings( Context $ctx, array $in ): array {
		$ctx->need( 'club.settings' );
		global $wpdb;
		$c    = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::table( 'clubs' ) . ' WHERE id = %d', $ctx->club ), ARRAY_A ); // phpcs:ignore
		$s    = json_decode( (string) $c['settings'], true ) ?: [];
		$data = [ 'updated_at' => Db::now() ];
		if ( isset( $in['name'] ) ) {
			$data['name'] = Input::required( Input::str( $in, 'name', 190 ), 'name' );
		}
		if ( isset( $in['city'] ) ) {
			$data['city'] = Input::str( $in, 'city', 120 );
		}
		$data['settings'] = wp_json_encode( $s );
		$wpdb->update( Db::table( 'clubs' ), $data, [ 'id' => $ctx->club ] );
		AuditLogger::log( $ctx->club, 'club.updated', 'club', $ctx->club );
		return self::settings( $ctx );
	}

	/** Local path of the website logo for PDF headers (null without logo). */
	public static function logo_path( int $club ): ?string { // phpcs:ignore -- $club: the website logo is the same for every workspace
		$id = obc_site_logo_id();
		$f  = $id ? get_attached_file( $id ) : null;
		// Raster images only: the pdf headers read the image size.
		return $f && is_readable( $f ) && preg_match( '/\.(png|jpe?g|gif|webp)$/i', $f ) ? $f : null;
	}

	/* ---------- dashboard ---------- */

	/** The newest pages of the wiki for all coaches (central workspace), for the dashboard. */
	private static function latest_site_wiki( Context $ctx, int $n = 5 ): array {
		$central = self::central_id( false );
		if ( ! $central || $central === (int) $ctx->club ) {
			return [];
		}
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, title, body, created_at, updated_at, updated_by FROM ' . Db::table( 'wiki_pages' ) . ' WHERE club_id = %d ORDER BY updated_at DESC, id DESC LIMIT %d', $central, $n ), ARRAY_A ); // phpcs:ignore
		$week = gmdate( 'Y-m-d H:i:s', time() - 14 * DAY_IN_SECONDS );
		return array_map(
			static function ( $r ) use ( $week ) {
				$text = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( preg_replace( '/\[\[(?:[^\]|]*\|)?([^\]]*)\]\]/', '$1', (string) $r['body'] ) ) ) );
				$u    = $r['updated_by'] ? get_userdata( (int) $r['updated_by'] ) : null;
				return [
					'id'         => (int) $r['id'],
					'title'      => $r['title'],
					'excerpt'    => mb_strlen( $text ) > 140 ? rtrim( mb_substr( $text, 0, 137 ) ) . '…' : $text,
					'updated_at' => $r['updated_at'],
					'by'         => $u ? $u->display_name : null,
					'new'        => $r['created_at'] >= $week,
					'changed'    => $r['created_at'] < $week && $r['updated_at'] >= $week,
				];
			},
			$rows
		);
	}

	public static function dashboard( Context $ctx ): array {
		$season = SeasonService::current( $ctx );
		$plan   = PlanService::leading( $ctx );
		$mine   = $ctx->user ? Policy::trainer_teams( $ctx->user, $ctx->club ) : [];
		$teams  = $season ? $ctx->repo( 'teams' )->all( [ 'season_id' => (int) $season['id'] ], [ 'orderby' => 'name' ] ) : [];
		$mine_t = array_values( array_filter( $teams, static fn( $t ) => in_array( (int) $t['id'], $mine, true ) ) );
		$next   = [];
		if ( $mine_t ) {
			$today = current_time( 'Y-m-d' );
			foreach ( $ctx->repo( 'trainings' )->all( [ 'team_id' => array_map( static fn( $t ) => (int) $t['id'], $mine_t ), 'is_template' => 0 ], [ 'orderby' => 'date' ] ) as $t ) {
				if ( $t['date'] && $t['date'] >= $today ) {
					$next[] = [ 'id' => (int) $t['id'], 'date' => $t['date'], 'start_time' => $t['start_time'] ? substr( (string) $t['start_time'], 0, 5 ) : null, 'title' => $t['title'], 'team' => ( array_column( $mine_t, 'name', 'id' ) )[ (int) $t['team_id'] ] ?? '' ];
				}
				if ( count( $next ) >= 5 ) {
					break;
				}
			}
		}
		$central = self::central_id( false );
		$bank    = $central && $central !== (int) $ctx->club ? \OBC\Infrastructure\Repositories\Repository::for( 'exercises', $central )->count() : 0;
		return [
			'season'   => $season ? [ 'id' => (int) $season['id'], 'name' => $season['name'] ] : null,
			'plan'     => $plan ? [ 'id' => (int) $plan['id'], 'title' => $plan['title'], 'status' => $plan['status'] ] : null,
			'counts'   => [
				'skills'    => $ctx->repo( 'skill_library' )->count(),
				'goals'     => count( \OBC\Domain\Leerlijn\Leerlijn::goals() ),
				'exercises' => $ctx->repo( 'exercises' )->count(),
				'trainings' => $ctx->repo( 'trainings' )->count( [ 'is_template' => 0 ] ),
				'plays'     => $ctx->repo( 'plays' )->count(),
				'teams'     => count( $teams ),
				'bank'      => $bank,
				'categories' => $ctx->repo( 'categories' )->count(),
				'planned'   => $season ? $ctx->repo( 'season_skills' )->count( [ 'season_id' => (int) $season['id'] ] ) : 0,
			],
			'my_teams' => array_map( static fn( $t ) => [ 'id' => (int) $t['id'], 'name' => $t['name'] ], $mine_t ),
			'next'     => $next,
			'wiki'     => self::latest_site_wiki( $ctx ),
		];
	}
}
