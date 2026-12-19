<?php
namespace OBC\Domain\Core;

use OBC\Infrastructure\ApiException;
use OBC\Infrastructure\Audit\AuditLogger;
use OBC\Infrastructure\Authorization\Policy;
use OBC\Infrastructure\Context;
use OBC\Infrastructure\Db;
use OBC\Infrastructure\Input;

defined( 'ABSPATH' ) || exit;

/**
 * Leeftijdscategorieën (kolommen van het opleidingsplan) en teams per seizoen met hun trainers.
 * De coach is trainer van zijn eigen teams; een training en een playbook horen altijd bij een team.
 */
final class TeamService {

	public function __construct( private Context $ctx ) {}

	/* ---------- age categories ---------- */

	public function categories(): array {
		return [ 'items' => array_map( [ self::class, 'present_category' ], $this->ctx->repo( 'categories' )->all() ), 'can_manage' => $this->ctx->can( 'category.manage' ) ];
	}

	public function create_category( array $in ): array {
		$this->ctx->need( 'category.manage' );
		$id = $this->ctx->repo( 'categories' )->insert( $this->category_fields( $in, null ) + [ 'custom' => 1, 'sort' => Input::int( $in, 'sort' ) ] );
		AuditLogger::log( $this->ctx->club, 'category.created', 'category', $id );
		return [ 'item' => self::present_category( $this->ctx->repo( 'categories' )->get( $id ) ) ];
	}

	public function update_category( int $id, array $in ): array {
		$this->ctx->need( 'category.manage' );
		$this->ctx->repo( 'categories' )->get( $id );
		$this->ctx->repo( 'categories' )->update( $id, $this->category_fields( $in, $id ) );
		AuditLogger::log( $this->ctx->club, 'category.updated', 'category', $id );
		return [ 'item' => self::present_category( $this->ctx->repo( 'categories' )->get( $id ) ) ];
	}

	/** A category with teams or skills in a plan cannot be deleted. */
	public function delete_category( int $id ): array {
		$this->ctx->need( 'category.manage' );
		$this->ctx->repo( 'categories' )->get( $id );
		if ( $this->ctx->repo( 'teams' )->count( [ 'category_id' => $id ] ) || $this->ctx->repo( 'plan_skills' )->count( [ 'category_id' => $id ] ) ) {
			throw ApiException::conflict( 'category_in_use', __( 'Deze leeftijdscategorie heeft teams of vaardigheden in een opleidingsplan en kan niet weg.', 'online-basketball-coach' ) );
		}
		$this->ctx->repo( 'categories' )->delete( $id );
		AuditLogger::log( $this->ctx->club, 'category.deleted', 'category', $id );
		return [ 'deleted' => true ];
	}

	public function defaults(): array {
		$this->ctx->need( 'category.manage' );
		ClubService::seed_categories( $this->ctx );
		return $this->categories();
	}

	private function category_fields( array $in, ?int $except ): array {
		$min = Input::int( $in, 'age_min' );
		$max = Input::int( $in, 'age_max' );
		if ( $min < 0 || $max > 99 || $max < $min ) {
			throw ApiException::invalid( 'invalid_age_range', __( 'Maximumleeftijd moet groter zijn dan minimumleeftijd.', 'online-basketball-coach' ), [ 'field' => 'age_max' ] );
		}
		$gender = Input::enum( $in, 'gender', [ 'male', 'female', 'mixed' ] );
		$name   = Input::required( Input::str( $in, 'name', 64 ), 'name' );
		$code   = Input::str( $in, 'code', 16 ) ?: mb_substr( strtoupper( preg_replace( '/[^A-Za-z0-9]+/', '', remove_accents( $name ) ) ), 0, 16 );
		$code   = Input::required( $code, 'code' );
		foreach ( $this->ctx->repo( 'categories' )->all() as $c ) {
			if ( (int) $c['id'] !== $except && ( 0 === strcasecmp( $c['name'], $name ) || 0 === strcasecmp( $c['code'], $code ) ) ) {
				/* translators: %s: category */
				throw ApiException::invalid( 'category_exists', sprintf( __( 'Er is al een leeftijdscategorie %s.', 'online-basketball-coach' ), $c['name'] . ' (' . $c['code'] . ')' ), [ 'field' => 0 === strcasecmp( $c['name'], $name ) ? 'name' : 'code' ] );
			}
		}
		return [ 'name' => $name, 'code' => $code, 'age_min' => $min, 'age_max' => $max, 'gender' => $gender ];
	}

	public static function present_category( array $c ): array {
		return [ 'id' => (int) $c['id'], 'name' => $c['name'], 'code' => $c['code'], 'age_min' => (int) $c['age_min'], 'age_max' => (int) $c['age_max'], 'gender' => $c['gender'] ?: null, 'custom' => (bool) (int) ( $c['custom'] ?? 0 ) ];
	}

	/* ---------- locations ---------- */

	public function locations(): array {
		$this->ctx->need( 'team.read' );
		global $wpdb;
		$used = [];
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT location_id, COUNT(*) AS n FROM ' . Db::table( 'team_sessions' ) . ' WHERE club_id = %d AND location_id IS NOT NULL GROUP BY location_id', $this->ctx->club ), ARRAY_A ) ?: [] as $r ) { // phpcs:ignore
			$used[ (int) $r['location_id'] ] = (int) $r['n'];
		}
		return [ 'items' => array_map( static fn( $l ) => self::present_location( $l ) + [ 'sessions' => $used[ (int) $l['id'] ] ?? 0 ], $this->ctx->repo( 'locations' )->all( [ 'status' => 'active' ], [ 'orderby' => 'name' ] ) ) ];
	}

	public static function present_location( array $l ): array {
		return [ 'id' => (int) $l['id'], 'name' => $l['name'], 'address' => (string) $l['address'] ];
	}

	private function location_fields( array $in, ?int $except ): array {
		$name = Input::required( Input::str( $in, 'name', 120 ), 'name' );
		foreach ( $this->ctx->repo( 'locations' )->all( [ 'status' => 'active' ] ) as $l ) {
			if ( (int) $l['id'] !== $except && 0 === strcasecmp( $l['name'], $name ) ) {
				/* translators: %s: location */
				throw ApiException::invalid( 'location_exists', sprintf( __( 'Er is al een locatie %s.', 'online-basketball-coach' ), $l['name'] ), [ 'field' => 'name', 'existing_id' => (int) $l['id'] ] );
			}
		}
		return [ 'name' => $name, 'address' => Input::str( $in, 'address', 190 ) ?: null ];
	}

	public function create_location( array $in ): array {
		$this->ctx->need( 'team.write' );
		$id = $this->ctx->repo( 'locations' )->insert( $this->location_fields( $in, null ) + [ 'status' => 'active', 'kind' => 'hall', 'fields' => 1 ] );
		AuditLogger::log( $this->ctx->club, 'location.created', 'location', $id );
		return [ 'item' => self::present_location( $this->ctx->repo( 'locations' )->get( $id ) ) ] + $this->locations();
	}

	public function update_location( int $id, array $in ): array {
		$this->ctx->need( 'team.write' );
		$this->ctx->repo( 'locations' )->get( $id );
		$this->ctx->repo( 'locations' )->update( $id, $this->location_fields( $in, $id ) );
		return $this->locations();
	}

	/** A location in use keeps its training times, without location. */
	public function delete_location( int $id ): array {
		$this->ctx->need( 'team.write' );
		$this->ctx->repo( 'locations' )->get( $id );
		foreach ( $this->ctx->repo( 'team_sessions' )->all( [ 'location_id' => $id ] ) as $s ) {
			$this->ctx->repo( 'team_sessions' )->update( (int) $s['id'], [ 'location_id' => null ] );
		}
		$this->ctx->repo( 'locations' )->delete( $id );
		return $this->locations();
	}

	/** Id of the location named in a training time: an existing id, or a new name (created, or found by name). */
	private function location_for( array $s ): ?int {
		$id = Input::int( $s, 'location_id' );
		if ( $id && $this->ctx->repo( 'locations' )->find( $id ) ) {
			return $id;
		}
		$name = Input::str( $s, 'location_name', 120 );
		if ( '' === $name ) {
			return null;
		}
		foreach ( $this->ctx->repo( 'locations' )->all( [ 'status' => 'active' ] ) as $l ) {
			if ( 0 === strcasecmp( $l['name'], $name ) ) {
				return (int) $l['id'];
			}
		}
		return $this->ctx->repo( 'locations' )->insert( [ 'name' => $name, 'status' => 'active', 'kind' => 'hall', 'fields' => 1 ] );
	}

	/** Training times of a team, replaced as a whole: [{weekday 1-7, start_time, end_time, location_id|location_name}]. */
	private function save_sessions( int $team, $raw ): void {
		if ( ! is_array( $raw ) ) {
			return;
		}
		$rows = [];
		foreach ( array_slice( array_values( $raw ), 0, 14 ) as $n => $s ) {
			if ( ! is_array( $s ) ) {
				continue;
			}
			$day   = Input::int( $s, 'weekday' );
			$start = self::time( $s['start_time'] ?? '' );
			$end   = self::time( $s['end_time'] ?? '' );
			if ( $day < 1 || $day > 7 || ! $start || ! $end ) {
				throw ApiException::invalid( 'invalid_session', sprintf( /* translators: %d: row */ __( 'Trainingstijd %d: kies een dag en vul een begin- en eindtijd in.', 'online-basketball-coach' ), $n + 1 ), [ 'field' => 'sessions' ] );
			}
			if ( $end <= $start ) {
				throw ApiException::invalid( 'invalid_period', sprintf( /* translators: %d: row */ __( 'Trainingstijd %d: de eindtijd moet na de begintijd liggen.', 'online-basketball-coach' ), $n + 1 ), [ 'field' => 'sessions' ] );
			}
			$rows[] = [ 'weekday' => $day, 'start_time' => $start, 'end_time' => $end, 's' => $s ];
		}
		Db::transaction(
			function () use ( $team, $rows ) {
				$repo = $this->ctx->repo( 'team_sessions' );
				$repo->delete_where( [ 'team_id' => $team ] );
				foreach ( $rows as $r ) {
					$repo->insert( [ 'team_id' => $team, 'weekday' => $r['weekday'], 'start_time' => $r['start_time'], 'end_time' => $r['end_time'], 'location_id' => $this->location_for( $r['s'] ), 'schedule' => 'main' ] );
				}
			}
		);
	}

	private static function time( $v ): ?string {
		$v = is_scalar( $v ) ? trim( (string) $v ) : '';
		return preg_match( '/^([01]?\d|2[0-3]):([0-5]\d)/', $v, $m ) ? sprintf( '%02d:%02d:00', (int) $m[1], (int) $m[2] ) : null;
	}

	private function sessions_of( int $team, array $locs ): array {
		$out = [];
		foreach ( $this->ctx->repo( 'team_sessions' )->all( [ 'team_id' => $team ], [ 'orderby' => 'weekday' ] ) as $s ) {
			$l     = $s['location_id'] ? ( $locs[ (int) $s['location_id'] ] ?? null ) : null;
			$out[] = [ 'id' => (int) $s['id'], 'weekday' => (int) $s['weekday'], 'start_time' => substr( (string) $s['start_time'], 0, 5 ), 'end_time' => substr( (string) $s['end_time'], 0, 5 ), 'location' => $l ? self::present_location( $l ) : null ];
		}
		usort( $out, static fn( $a, $b ) => [ $a['weekday'], $a['start_time'] ] <=> [ $b['weekday'], $b['start_time'] ] );
		return $out;
	}

	/* ---------- teams ---------- */

	/** GET teams?season_id: teams of the season with category and trainers; a trainer sees only his own. */
	public function list( array $q ): array {
		$this->ctx->need( 'team.read' );
		$season = Input::int( $q, 'season_id' ) ? $this->ctx->repo( 'seasons' )->get( Input::int( $q, 'season_id' ) ) : SeasonService::current( $this->ctx );
		$scope  = $this->ctx->team_scope();
		$cats   = array_column( $this->ctx->repo( 'categories' )->all(), null, 'id' );
		$rows   = $season ? $this->ctx->repo( 'teams' )->all( [ 'season_id' => (int) $season['id'] ], [ 'orderby' => 'name' ] ) : [];
		$items  = [];
		foreach ( $rows as $t ) {
			if ( null !== $scope && ! in_array( (int) $t['id'], $scope, true ) ) {
				continue;
			}
			$items[] = $this->present( $t, $cats );
		}
		return [
			'season'     => $season ? SeasonService::present( $season ) : null,
			'seasons'    => array_map( [ SeasonService::class, 'present' ], $this->ctx->repo( 'seasons' )->all( [], [ 'orderby' => 'start_at', 'order' => 'DESC' ] ) ),
			'items'      => $items,
			'categories' => array_map( [ self::class, 'present_category' ], array_values( $cats ) ),
			'locations'  => $this->locations()['items'],
			'can_manage' => $this->ctx->can( 'team.write' ),
		];
	}

	private function present( array $t, array $cats ): array {
		$trainers = [];
		foreach ( $this->ctx->repo( 'trainer_assignments' )->all( [ 'team_id' => (int) $t['id'] ] ) as $a ) {
			$uid = $a['wp_user_id'] ? (int) $a['wp_user_id'] : 0;
			$p   = $a['person_id'] ? $this->ctx->repo( 'persons' )->find( (int) $a['person_id'] ) : null;
			$u   = $uid ? get_userdata( $uid ) : null;
			$trainers[] = [ 'id' => (int) $a['id'], 'user_id' => $uid ?: ( $p && $p['wp_user_id'] ? (int) $p['wp_user_id'] : null ), 'name' => $u ? $u->display_name : ( $p ? trim( $p['first_name'] . ' ' . $p['last_name'] ) : '' ), 'role' => $a['role'] ];
		}
		$cat = $t['category_id'] ? ( $cats[ (int) $t['category_id'] ] ?? null ) : null;
		return [
			'id'        => (int) $t['id'],
			'name'      => $t['name'],
			'season_id' => (int) $t['season_id'],
			'category'  => $cat ? [ 'id' => (int) $cat['id'], 'name' => $cat['name'] ] : null,
			'level'     => (string) $t['level'],
			'sessions'  => $this->sessions_of( (int) $t['id'], array_column( $this->ctx->repo( 'locations' )->all(), null, 'id' ) ),
			'trainers'  => $trainers,
			'mine'      => $this->ctx->user && in_array( (int) $t['id'], Policy::trainer_teams( $this->ctx->user, $this->ctx->club ), true ),
			'counts'    => [ 'trainings' => $this->ctx->repo( 'trainings' )->count( [ 'team_id' => (int) $t['id'], 'is_template' => 0 ] ), 'plays' => $this->ctx->repo( 'plays' )->count( [ 'team_id' => (int) $t['id'] ] ) ],
		];
	}

	/** POST teams {name, category_id, season_id?, level?}: the coach becomes head trainer. */
	public function create( array $in ): array {
		$this->ctx->need( 'team.write' );
		$season = Input::int( $in, 'season_id' ) ? $this->ctx->repo( 'seasons' )->get( Input::int( $in, 'season_id' ) ) : SeasonService::current( $this->ctx );
		if ( ! $season ) {
			throw ApiException::invalid( 'no_season', __( 'Maak eerst een seizoen aan.', 'online-basketball-coach' ) );
		}
		SeasonService::assert_writable( $this->ctx, (int) $season['id'] );
		$data = $this->fields( $in );
		$id   = $this->ctx->repo( 'teams' )->insert( $data + [ 'season_id' => (int) $season['id'], 'kind' => 'competition', 'status' => 'active', 'capacity' => 0 ] );
		$this->assign( $id, [ 'user_id' => $this->ctx->user ] );
		$this->save_sessions( $id, $in['sessions'] ?? null );
		AuditLogger::log( $this->ctx->club, 'team.created', 'team', $id );
		return [ 'item' => $this->present( $this->ctx->repo( 'teams' )->get( $id ), array_column( $this->ctx->repo( 'categories' )->all(), null, 'id' ) ) ];
	}

	public function update( int $id, array $in ): array {
		$this->ctx->need( 'team.write' );
		$t = $this->ctx->repo( 'teams' )->get( $id );
		SeasonService::assert_writable( $this->ctx, (int) $t['season_id'] );
		$this->ctx->repo( 'teams' )->update( $id, $this->fields( $in ) );
		$this->save_sessions( $id, $in['sessions'] ?? null );
		AuditLogger::log( $this->ctx->club, 'team.updated', 'team', $id );
		return [ 'item' => $this->present( $this->ctx->repo( 'teams' )->get( $id ), array_column( $this->ctx->repo( 'categories' )->all(), null, 'id' ) ) ];
	}

	private function fields( array $in ): array {
		$cat = Input::nullable_int( $in, 'category_id' );
		if ( $cat ) {
			$this->ctx->repo( 'categories' )->get( $cat );
		}
		return [ 'name' => Input::required( Input::str( $in, 'name', 120 ), 'name' ), 'category_id' => $cat, 'level' => Input::str( $in, 'level', 60 ) ?: null ];
	}

	/** DELETE teams/{id}: also its trainings, plays and players' link. */
	public function delete( int $id ): array {
		$this->ctx->need( 'team.write' );
		$this->ctx->repo( 'teams' )->get( $id );
		Db::transaction(
			function () use ( $id ) {
				foreach ( [ 'trainings', 'plays', 'playbooks', 'trainer_assignments', 'team_sessions', 'season_marks', 'season_evals', 'season_handovers' ] as $t ) {
					$this->ctx->repo( $t )->delete_where( [ 'team_id' => $id ] );
				}
				$this->ctx->repo( 'teams' )->delete( $id );
			}
		);
		Policy::flush();
		AuditLogger::log( $this->ctx->club, 'team.deleted', 'team', $id );
		return [ 'deleted' => true ];
	}

	/** The coach is head trainer of every team he creates (trainings and playbooks check this, as in TC Manager). */
	private function assign( int $id, array $in ): void {
		$t   = $this->ctx->repo( 'teams' )->get( $id );
		$uid = Input::int( $in, 'user_id' );
		$pid = ClubService::person_for_user( $this->ctx, $uid );
		$repo = $this->ctx->repo( 'trainer_assignments' );
		if ( ! $repo->count( [ 'team_id' => $id, 'person_id' => $pid ] ) ) {
			$repo->insert( [ 'season_id' => (int) $t['season_id'], 'team_id' => $id, 'person_id' => $pid, 'wp_user_id' => $uid, 'role' => 'head' ] );
		}
		Policy::flush();
	}
}
