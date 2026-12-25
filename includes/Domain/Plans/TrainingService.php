<?php
namespace OBC\Domain\Plans;

use OBC\Domain\Core\SeasonService;
use OBC\Infrastructure\ApiException;
use OBC\Infrastructure\Audit\AuditLogger;
use OBC\Infrastructure\Context;
use OBC\Infrastructure\Db;
use OBC\Infrastructure\Input;
use OBC\Domain\Leerlijn\Leerlijn;
use OBC\Domain\Leerlijn\Trained;

defined( 'ABSPATH' ) || exit;

/**
 * Trainings: a trainer composes a training for one of his teams on a date, in blocks (default warming-up, core,
 * game form, cool-down; renamable, more can be added) with exercises from the club's bank or free parts with a short
 * text. Blocks are stored as JSON on the training. After the training the trainer marks it as given and ticks off the
 * skills of that week in the season planning.
 * A training can be copied to another date or team, or saved as a personal template (team-less, no date).
 *
 * Rights: every trainer of the team (head or assistant) edits; the TC (document.write) reads all trainings;
 * templates belong to the user who made them.
 */
final class TrainingService {

	public const MAX_BLOCKS = 10;
	public const MAX_ITEMS  = 15;

	private ?array $mine = null;

	public function __construct( private Context $ctx ) {}

	public static function default_blocks(): array {
		return [
			[ 'name' => __( 'Warming-up', 'online-basketball-coach' ), 'minutes' => 15, 'items' => [] ],
			[ 'name' => __( 'Kern', 'online-basketball-coach' ), 'minutes' => 40, 'items' => [] ],
			[ 'name' => __( 'Partijvorm', 'online-basketball-coach' ), 'minutes' => 25, 'items' => [] ],
			[ 'name' => __( 'Afsluiting', 'online-basketball-coach' ), 'minutes' => 10, 'items' => [] ],
		];
	}

	/* ---------- rights ---------- */

	/** Teams the current user trains (any role), via the assignment's user or the linked person. */
	private function my_teams(): array {
		if ( null === $this->mine ) {
			$this->mine = $this->ctx->user ? \OBC\Infrastructure\Authorization\Policy::trainer_teams( (int) $this->ctx->user, (int) $this->ctx->club ) : [];
		}
		return $this->mine;
	}

	private function trains( int $team ): bool {
		return in_array( $team, $this->my_teams(), true );
	}

	private function reads_all(): bool {
		return $this->ctx->can( 'document.write' );
	}

	private function may_edit( array $row ): bool {
		if ( (int) $row['is_template'] ) {
			return (int) $row['created_by'] === $this->ctx->user;
		}
		return $this->trains( (int) $row['team_id'] );
	}

	private function may_read( array $row ): bool {
		return $this->may_edit( $row ) || ( ! (int) $row['is_template'] && $this->reads_all() );
	}

	private function row( int $id ): array {
		$row = $this->ctx->repo( 'trainings' )->get( $id );
		if ( ! $this->may_read( $row ) ) {
			throw ApiException::not_found();
		}
		return $row;
	}

	private function need_edit( array $row ): void {
		if ( ! $this->may_edit( $row ) ) {
			throw ApiException::forbidden();
		}
	}

	/* ---------- dates and times ---------- */

	private static function time( $v ): ?string {
		$v = is_scalar( $v ) ? substr( trim( (string) $v ), 0, 5 ) : '';
		return preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $v ) ? $v . ':00' : null;
	}

	/** The next training dates of a team from its weekly schedule (field or hall period), from today. */
	public function next_dates( array $team, int $n = 6 ): array {
		$season   = $this->ctx->repo( 'seasons' )->find( (int) $team['season_id'] );
		$sessions = $this->ctx->repo( 'team_sessions' )->all( [ 'team_id' => (int) $team['id'] ] );
		if ( ! $sessions ) {
			return [];
		}
		$out = [];
		$day = current_time( 'Y-m-d' );
		$end = $season ? substr( (string) $season['end_at'], 0, 10 ) : '9999-12-31';
		for ( $i = 0; $i < 60 && count( $out ) < $n && $day <= $end; $i++ ) {
			$hall = $season && $season['hall_from'] && $season['hall_to'] && $day >= $season['hall_from'] && $day <= $season['hall_to'];
			$want = $hall ? 'hall' : 'main';
			$list = array_filter( $sessions, static fn( $s ) => ( (string) ( $s['schedule'] ?? 'main' ) ?: 'main' ) === $want ) ?: $sessions;
			$wd   = (int) gmdate( 'N', strtotime( $day . ' 12:00:00' ) );
			foreach ( $list as $s ) {
				if ( (int) $s['weekday'] === $wd ) {
					$out[] = [ 'date' => $day, 'start_time' => substr( (string) $s['start_time'], 0, 5 ), 'end_time' => substr( (string) $s['end_time'], 0, 5 ), 'location_id' => $s['location_id'] ? (int) $s['location_id'] : null ];
				}
			}
			$day = gmdate( 'Y-m-d', strtotime( $day . ' 12:00:00' ) + DAY_IN_SECONDS );
		}
		usort( $out, static fn( $a, $b ) => [ $a['date'], $a['start_time'] ] <=> [ $b['date'], $b['start_time'] ] );
		return array_slice( $out, 0, $n );
	}

	/* ---------- location and notes ---------- */

	/** Note fields of a training: before (announcements, absent, points of attention) and the reflection afterwards. */
	public const NOTE_KEYS = [ 'announcements', 'absent', 'focus', 'learned', 'good', 'better' ];

	private static function notes_out( $raw ): array {
		$n   = json_decode( (string) $raw, true );
		$n   = is_array( $n ) ? $n : [];
		$out = [];
		foreach ( self::NOTE_KEYS as $k ) {
			$out[ $k ] = (string) ( $n[ $k ] ?? '' );
		}
		return $out;
	}

	private static function notes_in( $raw, $old ): string {
		$n = self::notes_out( $old );
		foreach ( self::NOTE_KEYS as $k ) {
			if ( is_array( $raw ) && array_key_exists( $k, $raw ) ) {
				$n[ $k ] = mb_substr( trim( sanitize_textarea_field( (string) $raw[ $k ] ) ), 0, 4000 );
			}
		}
		return (string) wp_json_encode( $n );
	}

	/** Active locations of the workspace, for the choice in a training. */
	private function locations(): array {
		return array_map( static fn( $l ) => [ 'id' => (int) $l['id'], 'name' => $l['name'] ], $this->ctx->repo( 'locations' )->all( [ 'status' => 'active' ], [ 'orderby' => 'name' ] ) );
	}

	private function location_in( array $in ): ?int {
		$id = Input::int( $in, 'location_id' );
		if ( ! $id ) {
			return null;
		}
		$this->ctx->repo( 'locations' )->get( $id );
		return $id;
	}

	/** The previous training of the team (before this date), for its points of attention and reflection. */
	private function previous( array $r ): ?array {
		if ( ! $r['team_id'] || ! $r['date'] ) {
			return null;
		}
		global $wpdb;
		$p = $wpdb->get_row( $wpdb->prepare( 'SELECT id, date, notes FROM ' . \OBC\Infrastructure\Db::table( 'trainings' ) . ' WHERE club_id = %d AND team_id = %d AND is_template = 0 AND id <> %d AND ( date < %s OR ( date = %s AND id < %d ) ) ORDER BY date DESC, id DESC LIMIT 1', $this->ctx->club, (int) $r['team_id'], (int) $r['id'], $r['date'], $r['date'], (int) $r['id'] ), ARRAY_A ); // phpcs:ignore
		if ( ! $p ) {
			return null;
		}
		$n = self::notes_out( $p['notes'] );
		return [ 'id' => (int) $p['id'], 'date' => $p['date'], 'better' => $n['better'], 'focus' => $n['focus'], 'good' => $n['good'] ];
	}

	/* ---------- blocks ---------- */

	/** Blocks from the app, cleaned: names, minutes, items with an existing exercise or a title. */
	private function blocks( $raw ): array {
		if ( ! is_array( $raw ) ) {
			throw ApiException::invalid( 'invalid_blocks', __( 'De opbouw van de training kon niet worden gelezen.', 'online-basketball-coach' ), [ 'field' => 'blocks' ] );
		}
		if ( count( $raw ) > self::MAX_BLOCKS ) {
			/* translators: %d: maximum */
			throw ApiException::invalid( 'too_many_blocks', sprintf( __( 'Maximaal %d blokken per training.', 'online-basketball-coach' ), self::MAX_BLOCKS ), [ 'field' => 'blocks' ] );
		}
		$have = ExerciseService::visible_ids( $this->ctx );
		$min  = static fn( $v ) => is_numeric( $v ) ? max( 0, min( 240, (int) $v ) ) : 0;
		$out  = [];
		foreach ( array_values( $raw ) as $n => $b ) {
			if ( ! is_array( $b ) ) {
				continue;
			}
			$items = [];
			foreach ( array_slice( is_array( $b['items'] ?? null ) ? array_values( $b['items'] ) : [], 0, self::MAX_ITEMS ) as $it ) {
				if ( ! is_array( $it ) ) {
					continue;
				}
				$eid  = (int) ( $it['exercise_id'] ?? 0 );
				$note = Input::text( $it, 'note', 500 );
				$mins = $min( $it['minutes'] ?? 0 );
				if ( $eid ) {
					if ( in_array( $eid, $have, true ) ) {
						$items[] = [ 'exercise_id' => $eid, 'note' => $note, 'minutes' => $mins ];
					}
					continue;
				}
				$title = Input::str( $it, 'title', 160 );
				if ( '' === $title ) {
					continue;
				}
				$dg = [];
				foreach ( array_slice( is_array( $it['diagrams'] ?? null ) ? array_values( $it['diagrams'] ) : [], 0, ExerciseService::MAX_DIAGRAMS ) as $d ) {
					$dg[] = ExerciseService::diagram( $d );
				}
				$items[] = [ 'exercise_id' => null, 'title' => $title, 'text' => Input::text( $it, 'text', 4000 ), 'note' => $note, 'minutes' => $mins ] + ( $dg ? [ 'diagrams' => $dg ] : [] );
			}
			$name  = Input::str( $b, 'name', 60 );
			$out[] = [ 'name' => '' !== $name ? $name : sprintf( /* translators: %d: block number */ __( 'Blok %d', 'online-basketball-coach' ), $n + 1 ), 'minutes' => $min( $b['minutes'] ?? 0 ), 'items' => $items ];
		}
		return $out;
	}

	/** Length of a block: its own minutes, else the sum of its parts. */
	private static function block_len( array $b ): int {
		$m = (int) ( $b['minutes'] ?? 0 );
		return $m > 0 ? $m : (int) array_sum( array_map( static fn( $it ) => is_array( $it ) ? (int) ( $it['minutes'] ?? 0 ) : 0, (array) ( $b['items'] ?? [] ) ) );
	}

	/**
	 * Divides $total minutes over parts in proportion to their current minutes (parts without minutes stay 0).
	 * Whole multiples of 5 when everything allows it, the largest remainders get the rest.
	 */
	public static function spread( array $mins, int $total ): array {
		$sum = array_sum( $mins );
		if ( $sum <= 0 || $total <= 0 ) {
			return $mins;
		}
		$unit = 0 === $total % 5 && ! array_filter( $mins, static fn( $m ) => $m > 0 && $m < 5 ) ? 5 : 1;
		$out  = [];
		$rest = [];
		foreach ( $mins as $i => $m ) {
			$raw        = $m * $total / $sum / $unit;
			$out[ $i ]  = $m > 0 ? max( 1, (int) floor( $raw ) ) * $unit : 0;
			$rest[ $i ] = $m > 0 ? $raw - floor( $raw ) : -1;
		}
		$left = (int) ( ( $total - array_sum( $out ) ) / $unit );
		arsort( $rest );
		$keys = array_keys( array_filter( $rest, static fn( $r ) => $r >= 0 ) );
		for ( $n = 0; $left > 0 && $keys; $n++, $left-- ) {
			$out[ $keys[ $n % count( $keys ) ] ] += $unit;
		}
		while ( $left < 0 ) { // more than the total by rounding up to one unit: take from the largest part
			$big          = array_keys( $out, max( $out ), true )[0];
			$out[ $big ] -= $unit;
			$left++;
		}
		return $out;
	}

	/** Blocks (and the minutes of their parts) scaled to a training of $span minutes. Unchanged when it already fits. */
	public static function fit_blocks( array $blocks, int $span ): array {
		$lens = array_map( static fn( $b ) => self::block_len( $b ), $blocks );
		if ( $span <= 0 || array_sum( $lens ) <= 0 || array_sum( $lens ) === $span ) {
			return $blocks;
		}
		$new = self::spread( $lens, $span );
		foreach ( $blocks as $i => $b ) {
			$items = array_values( (array) ( $b['items'] ?? [] ) );
			$im    = array_map( static fn( $it ) => is_array( $it ) ? (int) ( $it['minutes'] ?? 0 ) : 0, $items );
			if ( array_sum( $im ) > 0 ) {
				$target = array_sum( $im ) >= $lens[ $i ] ? $new[ $i ] : (int) round( array_sum( $im ) * $new[ $i ] / max( 1, $lens[ $i ] ) );
				foreach ( self::spread( $im, $target ) as $k => $m ) {
					$items[ $k ]['minutes'] = $m;
				}
				$blocks[ $i ]['items'] = $items;
			}
			if ( (int) ( $b['minutes'] ?? 0 ) > 0 ) {
				$blocks[ $i ]['minutes'] = $new[ $i ];
			}
		}
		return $blocks;
	}

	private static function blocks_out( $json ): array {
		$list = is_string( $json ) && '' !== $json ? json_decode( $json, true ) : [];
		return is_array( $list ) ? array_values( array_filter( $list, 'is_array' ) ) : [];
	}

	/* ---------- reading ---------- */

	private function teams_by_id( array $ids ): array {
		$out = [];
		if ( $ids ) {
			foreach ( $this->ctx->repo( 'teams' )->all( [], [ 'raw' => \OBC\Infrastructure\Repositories\Repository::in_sql( 'id', $ids ) ] ) as $t ) {
				$out[ (int) $t['id'] ] = $t;
			}
		}
		return $out;
	}

	private function summary( array $r, array $teams ): array {
		$blocks = self::blocks_out( $r['blocks'] );
		$t      = $r['team_id'] ? ( $teams[ (int) $r['team_id'] ] ?? null ) : null;
		return [
			'id'          => (int) $r['id'],
			'template'    => (bool) (int) $r['is_template'],
			'team'        => $t ? [ 'id' => (int) $t['id'], 'name' => $t['name'] ] : null,
			'date'        => $r['date'],
			'start_time'  => $r['start_time'] ? substr( (string) $r['start_time'], 0, 5 ) : null,
			'end_time'    => $r['end_time'] ? substr( (string) $r['end_time'], 0, 5 ) : null,
			'title'       => (string) $r['title'],
			'status'      => 'given' === $r['status'] ? 'given' : 'planned',
			'location'    => $this->location_name( $r ),
			'minutes'     => array_sum( array_column( $blocks, 'minutes' ) ),
			'exercises'   => array_sum( array_map( static fn( $b ) => count( $b['items'] ?? [] ), $blocks ) ),
			'can_edit'    => $this->may_edit( $r ),
		];
	}

	private array $loc_names = [];

	private function location_name( array $r ): ?array {
		$id = (int) ( $r['location_id'] ?? 0 );
		if ( ! $id ) {
			return null;
		}
		if ( ! array_key_exists( $id, $this->loc_names ) ) {
			$l                      = $this->ctx->repo( 'locations' )->find( $id );
			$this->loc_names[ $id ] = $l ? $l['name'] : null;
		}
		return null !== $this->loc_names[ $id ] ? [ 'id' => $id, 'name' => $this->loc_names[ $id ] ] : null;
	}

	/** GET trainings: teams the user may plan for, trainings of the season and his templates. */
	public function list( array $q = [], array $extra = [] ): array {
		$s   = Input::int( $q, 'season_id' ) ? $this->ctx->repo( 'seasons' )->get( Input::int( $q, 'season_id' ) ) : SeasonService::current( $this->ctx );
		$sid = $s ? (int) $s['id'] : 0;
		$all = $this->reads_all();
		$mine = $this->my_teams();
		$teams = [];
		foreach ( $sid ? $this->ctx->repo( 'teams' )->all( [ 'season_id' => $sid ], [ 'orderby' => 'name' ] ) : [] as $t ) {
			$tid = (int) $t['id'];
			if ( 'archived' === ( $t['status'] ?? '' ) || ( ! $all && ! in_array( $tid, $mine, true ) ) ) {
				continue;
			}
			$teams[ $tid ] = $t;
		}
		$rows  = $teams ? $this->ctx->repo( 'trainings' )->all( [ 'team_id' => array_keys( $teams ), 'is_template' => 0 ], [ 'orderby' => 'date' ] ) : [];
		$tpl   = $this->ctx->user ? $this->ctx->repo( 'trainings' )->all( [ 'is_template' => 1, 'created_by' => $this->ctx->user ], [ 'orderby' => 'id' ] ) : [];
		$cats  = [];
		foreach ( $this->ctx->repo( 'categories' )->all() as $c ) {
			$cats[ (int) $c['id'] ] = $c['name'];
		}
		$tlist = array_values( array_map( fn( $t ) => [
			'id'       => (int) $t['id'],
			'name'     => $t['name'],
			'category' => $t['category_id'] ? ( $cats[ (int) $t['category_id'] ] ?? null ) : null,
			'mine'     => in_array( (int) $t['id'], $mine, true ),
			'next'     => in_array( (int) $t['id'], $mine, true ) ? $this->next_dates( $t ) : [],
		], $teams ) );
		usort( $tlist, static fn( $a, $b ) => [ ! $a['mine'], $a['name'] ] <=> [ ! $b['mine'], $b['name'] ] );
		return [
			'season'    => $s ? SeasonService::present( $s ) : null,
			'today'     => current_time( 'Y-m-d' ),
			'teams'     => $tlist,
			'items'     => array_map( fn( $r ) => $this->summary( $r, $teams ), $rows ),
			'templates' => array_map( fn( $r ) => $this->summary( $r, [] ), $tpl ),
			'can_plan'  => (bool) array_filter( $tlist, static fn( $t ) => $t['mine'] ),
			'blocks'    => array_column( self::default_blocks(), 'name' ),
			'locations' => $this->locations(),
		] + $extra;
	}

	/** GET trainings/{id}: the training with its blocks, the week from the season planning and the next dates. */
	public function get( int $id, array $extra = [] ): array {
		$r     = $this->row( $id );
		$team  = $r['team_id'] ? $this->ctx->repo( 'teams' )->find( (int) $r['team_id'] ) : null;
		$teams = $team ? [ (int) $team['id'] => $team ] : [];
		$item  = $this->summary( $r, $teams ) + [ 'blocks' => $this->readable( self::blocks_out( $r['blocks'] ) ), 'marked' => \OBC\Domain\Plans\SkillLibrary::ids( $r['marked_ids'] ), 'notes' => self::notes_out( $r['notes'] ?? '' ) ];
		$week  = null;
		if ( $team && $r['date'] ) {
			$week = ( new SeasonPlanService( $this->ctx ) )->week_for( $team, (string) $r['date'] );
		}
		if ( $team ) {
			$cat                      = $team['category_id'] ? $this->ctx->repo( 'categories' )->find( (int) $team['category_id'] ) : null;
			$item['team']['category'] = $cat ? $cat['name'] : null;
		}
		$item['lrn'] = $team ? $this->lrn_of( $r, $team ) : null;
		$by  = $r['updated_by'] ? get_userdata( (int) $r['updated_by'] ) : null;
		$cur = SeasonService::current( $this->ctx );
		$sid = $team ? (int) $team['season_id'] : (int) ( $cur['id'] ?? 0 );
		$own = array_values( array_filter( $this->teams_by_id( $this->my_teams() ), static fn( $t ) => (int) $t['season_id'] === $sid && 'archived' !== ( $t['status'] ?? '' ) ) );
		return [
			'item'      => $item + [ 'updated_at' => $r['updated_at'], 'updated_by' => $by ? $by->display_name : null ],
			'week'      => $week,
			'next'      => $team && $item['can_edit'] ? $this->next_dates( $team ) : [],
			'teams'     => array_map( fn( $t ) => [ 'id' => (int) $t['id'], 'name' => $t['name'], 'next' => $this->next_dates( $t ) ], $own ),
			'previous'  => (int) $r['is_template'] ? null : $this->previous( $r ),
			'locations' => $this->locations(),
		] + $extra;
	}

	/* ---------- writing ---------- */

	/** Team the current user may plan for, in a season that is not closed. */
	private function team_for_write( int $tid ): array {
		$t = $this->ctx->repo( 'teams' )->get( $tid );
		if ( ! $this->trains( $tid ) ) {
			throw ApiException::forbidden();
		}
		SeasonService::assert_writable( $this->ctx, (int) $t['season_id'] );
		return $t;
	}

	private function date_in( array $in, bool $required ): ?string {
		$d = Input::date( $in, 'date' );
		if ( $required && ! $d ) {
			throw ApiException::invalid( 'required', __( 'Kies een datum.', 'online-basketball-coach' ), [ 'field' => 'date' ] );
		}
		return $d;
	}

	private function times( array $in, array &$f ): void {
		foreach ( [ 'start_time', 'end_time' ] as $k ) {
			if ( array_key_exists( $k, $in ) ) {
				$f[ $k ] = self::time( $in[ $k ] );
			}
		}
		if ( ! empty( $f['start_time'] ) && ! empty( $f['end_time'] ) && $f['end_time'] <= $f['start_time'] ) {
			throw ApiException::invalid( 'invalid_period', __( 'De eindtijd moet na de begintijd liggen.', 'online-basketball-coach' ), [ 'field' => 'end_time' ] );
		}
	}

	/**
	 * POST trainings: {team_id, date, start_time?, end_time?, title?, from_id?, blocks?} — from_id copies the blocks of a
	 * training or template; blocks gives the build-up itself (e.g. a training of the week plan).
	 */
	public function create( array $in ): array {
		$team = $this->team_for_write( Input::int( $in, 'team_id' ) );
		$f    = [ 'season_id' => (int) $team['season_id'], 'team_id' => (int) $team['id'], 'date' => $this->date_in( $in, true ), 'title' => Input::str( $in, 'title', 160 ), 'status' => 'planned', 'is_template' => 0 ];
		$this->times( $in, $f );
		if ( ! array_key_exists( 'start_time', $in ) ) {
			$slot = current( array_filter( $this->next_dates( $team, 20 ), static fn( $x ) => $x['date'] === $f['date'] ) );
			if ( $slot ) {
				$f['start_time'] = $slot['start_time'] . ':00';
				$f['end_time']   = $slot['end_time'] . ':00';
			}
		}
		// Location: as chosen, else that of the matching time in the training schedule.
		$f['location_id'] = $this->location_in( $in );
		if ( ! $f['location_id'] && ! array_key_exists( 'location_id', $in ) ) {
			$slots = array_values( array_filter( $this->next_dates( $team, 20 ), static fn( $x ) => $x['date'] === $f['date'] && $x['location_id'] ) );
			$match = array_values( array_filter( $slots, static fn( $x ) => isset( $f['start_time'] ) && $x['start_time'] . ':00' === (string) $f['start_time'] ) );
			$f['location_id'] = ( $match[0] ?? $slots[0] ?? [] )['location_id'] ?? null;
		}
		$from        = Input::int( $in, 'from_id' );
		$blocks      = $from ? self::blocks_out( $this->row( $from )['blocks'] ) : ( is_array( $in['blocks'] ?? null ) ? $this->blocks( $in['blocks'] ) : self::default_blocks() );
		// The times of the blocks follow the length of the training, e.g. 75 minutes instead of the 90 of the default.
		if ( ! empty( $f['start_time'] ) && ! empty( $f['end_time'] ) ) {
			$blocks = self::fit_blocks( $blocks, (int) ( ( strtotime( '2000-01-01 ' . $f['end_time'] ) - strtotime( '2000-01-01 ' . $f['start_time'] ) ) / 60 ) );
		}
		$f['blocks'] = wp_json_encode( $blocks );
		$id          = $this->ctx->repo( 'trainings' )->insert( $f + [ 'created_by' => $this->ctx->user, 'updated_by' => $this->ctx->user ] );
		AuditLogger::log( $this->ctx->club, 'training.created', 'training', $id, [ 'team' => (int) $team['id'], 'date' => $f['date'] ] );
		return $this->get( $id, [ 'item_id' => $id ] );
	}

	/** POST trainings/{id}/exercises: {exercise_id, block, minutes?} puts an exercise the user sees at the end of a block. */
	public function add_exercise( int $id, array $in ): array {
		$r = $this->row( $id );
		$this->need_edit( $r );
		if ( $r['team_id'] ) {
			SeasonService::assert_writable( $this->ctx, (int) $r['season_id'] );
		}
		$eid = Input::int( $in, 'exercise_id' );
		if ( ! $eid || ! in_array( $eid, ExerciseService::visible_ids( $this->ctx ), true ) ) {
			throw ApiException::not_found();
		}
		$blocks = self::blocks_out( $r['blocks'] );
		$n      = Input::int( $in, 'block' );
		if ( ! isset( $blocks[ $n ] ) ) {
			throw ApiException::invalid( 'invalid_block', __( 'Kies een blok van de training.', 'online-basketball-coach' ), [ 'field' => 'block' ] );
		}
		$items = is_array( $blocks[ $n ]['items'] ?? null ) ? array_values( $blocks[ $n ]['items'] ) : [];
		if ( count( $items ) >= self::MAX_ITEMS ) {
			/* translators: %d: maximum */
			throw ApiException::invalid( 'too_many_items', sprintf( __( 'Maximaal %d onderdelen per blok.', 'online-basketball-coach' ), self::MAX_ITEMS ), [ 'field' => 'block' ] );
		}
		$items[]                = [ 'exercise_id' => $eid, 'note' => '', 'minutes' => is_numeric( $in['minutes'] ?? null ) ? max( 0, min( 240, (int) $in['minutes'] ) ) : 0 ];
		$blocks[ $n ]['items'] = $items;
		$this->ctx->repo( 'trainings' )->update( $id, [ 'blocks' => wp_json_encode( $blocks ), 'updated_by' => $this->ctx->user ] );
		AuditLogger::log( $this->ctx->club, 'training.exercise_added', 'training', $id, [ 'exercise' => $eid ] );
		return $this->get( $id, [ 'item_id' => $id, 'block' => $n ] );
	}

	/**
	 * Raw items (exercise or free part, as from the app) at the end of block $n; cleaned like a save from the app.
	 * Used by the playbook: a play goes in as a free part with its steps, followed by its exercises.
	 */
	public function append_items( int $id, int $n, array $add ): array {
		$r = $this->row( $id );
		$this->need_edit( $r );
		if ( $r['team_id'] ) {
			SeasonService::assert_writable( $this->ctx, (int) $r['season_id'] );
		}
		$blocks = self::blocks_out( $r['blocks'] );
		if ( ! isset( $blocks[ $n ] ) ) {
			throw ApiException::invalid( 'invalid_block', __( 'Kies een blok van de training.', 'online-basketball-coach' ), [ 'field' => 'block' ] );
		}
		$items = is_array( $blocks[ $n ]['items'] ?? null ) ? array_values( $blocks[ $n ]['items'] ) : [];
		if ( count( $items ) + count( $add ) > self::MAX_ITEMS ) {
			/* translators: %d: maximum */
			throw ApiException::invalid( 'too_many_items', sprintf( __( 'Maximaal %d onderdelen per blok.', 'online-basketball-coach' ), self::MAX_ITEMS ), [ 'field' => 'block' ] );
		}
		$clean                 = $this->blocks( [ [ 'name' => 'x', 'items' => $add ] ] )[0]['items'];
		$blocks[ $n ]['items'] = array_merge( $items, $clean );
		$this->ctx->repo( 'trainings' )->update( $id, [ 'blocks' => wp_json_encode( $blocks ), 'updated_by' => $this->ctx->user ] );
		return $this->get( $id, [ 'item_id' => $id, 'block' => $n ] );
	}

	/** PATCH trainings/{id}: date, times, title, blocks. */
	public function update( int $id, array $in ): array {
		$r = $this->row( $id );
		$this->need_edit( $r );
		if ( $r['team_id'] ) {
			SeasonService::assert_writable( $this->ctx, (int) $r['season_id'] );
		}
		$f = [];
		if ( array_key_exists( 'date', $in ) && ! (int) $r['is_template'] ) {
			$f['date'] = $this->date_in( $in, true );
		}
		if ( array_key_exists( 'title', $in ) ) {
			$f['title'] = Input::str( $in, 'title', 160 );
			if ( (int) $r['is_template'] && '' === $f['title'] ) {
				throw ApiException::invalid( 'required', __( 'Geef het sjabloon een naam.', 'online-basketball-coach' ), [ 'field' => 'title' ] );
			}
		}
		$this->times( $in + [ 'start_time' => $r['start_time'], 'end_time' => $r['end_time'] ], $f );
		if ( array_key_exists( 'blocks', $in ) ) {
			$f['blocks'] = wp_json_encode( $this->blocks( $in['blocks'] ) );
		}
		if ( array_key_exists( 'location_id', $in ) && ! (int) $r['is_template'] ) {
			$f['location_id'] = $this->location_in( $in );
		}
		if ( array_key_exists( 'notes', $in ) && ! (int) $r['is_template'] ) {
			$f['notes'] = self::notes_in( $in['notes'], $r['notes'] ?? '' );
		}
		$this->ctx->repo( 'trainings' )->update( $id, $f + [ 'updated_by' => $this->ctx->user ] );
		AuditLogger::log( $this->ctx->club, 'training.updated', 'training', $id );
		return $this->get( $id, [ 'saved' => true ] );
	}

	/** DELETE trainings/{id}. */
	public function delete( int $id ): array {
		$r = $this->row( $id );
		$this->need_edit( $r );
		$this->ctx->repo( 'trainings' )->delete( $id );
		AuditLogger::log( $this->ctx->club, 'training.deleted', 'training', $id, [ 'date' => $r['date'] ] );
		return $this->list( [ 'season_id' => (int) $r['season_id'] ] );
	}

	/** POST trainings/{id}/copy: {team_id, date} for a new training, or {template: true, title} for a personal template. */
	public function copy( int $id, array $in ): array {
		$r = $this->row( $id );
		if ( ! empty( $in['template'] ) ) {
			$title = Input::str( $in, 'title', 160 );
			if ( '' === $title ) {
				throw ApiException::invalid( 'required', __( 'Geef het sjabloon een naam.', 'online-basketball-coach' ), [ 'field' => 'title' ] );
			}
			$new = $this->ctx->repo( 'trainings' )->insert( [ 'season_id' => null, 'team_id' => null, 'date' => null, 'title' => $title, 'status' => 'planned', 'is_template' => 1, 'blocks' => $r['blocks'], 'created_by' => $this->ctx->user, 'updated_by' => $this->ctx->user ] );
			AuditLogger::log( $this->ctx->club, 'training.template_saved', 'training', $new, [ 'from' => $id ] );
			return $this->get( $new, [ 'item_id' => $new ] );
		}
		return $this->create( [ 'team_id' => Input::int( $in, 'team_id' ) ?: (int) $r['team_id'], 'date' => $in['date'] ?? null, 'title' => (int) $r['is_template'] ? '' : (string) $r['title'], 'from_id' => $id ] + array_intersect_key( $in, [ 'start_time' => 1, 'end_time' => 1 ] ) );
	}

	/**
	 * POST trainings/{id}/given: {given: true, item_ids: [season skill ids]} marks the training as given and ticks off
	 * those skills in the team's season planning; {given: false} sets it back to planned (ticks stay).
	 */
	public function given( int $id, array $in ): array {
		$r = $this->row( $id );
		$this->need_edit( $r );
		if ( (int) $r['is_template'] ) {
			throw ApiException::invalid( 'is_template', __( 'Een sjabloon kun je niet geven.', 'online-basketball-coach' ) );
		}
		$team = $this->team_for_write( (int) $r['team_id'] );
		if ( in_array( $in['given'] ?? true, [ false, 0, '0', 'false' ], true ) ) {
			$this->ctx->repo( 'trainings' )->update( $id, [ 'status' => 'planned', 'updated_by' => $this->ctx->user ] );
			return $this->get( $id );
		}
		$ids   = SkillLibrary::ids( $in['item_ids'] ?? [] );
		$done  = [];
		if ( $ids && SeasonPlanService::available( $this->ctx ) ) {
			$marks = $this->ctx->repo( 'season_marks' );
			foreach ( $this->ctx->repo( 'season_skills' )->all( [ 'season_id' => (int) $team['season_id'], 'category_id' => (int) $team['category_id'] ] ) as $it ) {
				$sid = (int) $it['id'];
				if ( ! in_array( $sid, $ids, true ) ) {
					continue;
				}
				if ( ! $marks->count( [ 'team_id' => (int) $team['id'], 'season_skill_id' => $sid ] ) ) {
					$marks->insert( [ 'team_id' => (int) $team['id'], 'season_skill_id' => $sid, 'done_at' => ( $r['date'] ?: current_time( 'Y-m-d' ) ) . ' ' . gmdate( 'H:i:s' ), 'done_by' => $this->ctx->user ] );
				}
				$done[] = $sid;
			}
		}
		$f = [ 'status' => 'given', 'marked_ids' => $done ? implode( ',', $done ) : null, 'updated_by' => $this->ctx->user ];
		if ( Leerlijn::enabled() ) {
			if ( array_key_exists( 'goals', $in ) ) {
				$all    = Trained::valid( array_merge( (array) $in['goals'], (array) ( $in['manual'] ?? [] ) ) );
				$manual = array_values( array_intersect( Trained::valid( $in['manual'] ?? [] ), $all ) );
				$f['lrn_goals'] = Trained::codes_out( array_values( array_diff( $all, $manual ) ), $manual );
			} else {
				$lrn            = $this->lrn_of( $r, $team );
				$f['lrn_goals'] = $lrn ? Trained::codes_out( array_column( $lrn['found'], 'goal' ), [] ) : null;
			}
		}
		$this->ctx->repo( 'trainings' )->update( $id, $f );
		AuditLogger::log( $this->ctx->club, 'training.given', 'training', $id, [ 'marked' => count( $done ), 'goals' => isset( $f['lrn_goals'] ) ? count( array_filter( explode( ',', (string) $f['lrn_goals'] ) ) ) : 0 ] );
		return $this->get( $id );
	}

	/**
	 * An exercise leaves the bank: trainings that use it keep a copy (title, text and diagrams) as a free part,
	 * so old trainings stay readable.
	 */
	/** A training item with an exercise, as a free part with a copy of its title, goal, description and diagrams. */
	private static function as_part( array $ex, array $it ): array {
		$text = trim( wp_strip_all_tags( str_replace( [ '</p>', '<br>', '</li>' ], "\n", (string) $ex['goal'] . "\n" . (string) $ex['description'] ) ) );
		$dg   = [];
		foreach ( json_decode( (string) $ex['diagrams'], true ) ?: [] as $d ) {
			if ( is_array( $d ) && ! empty( $d['objects'] ) ) {
				unset( $d['underlay'] );
			}
			if ( is_array( $d ) ) {
				$dg[] = $d;
			}
		}
		return [ 'exercise_id' => null, 'title' => $ex['title'], 'text' => mb_substr( $text, 0, 4000 ), 'note' => $it['note'] ?? '', 'minutes' => $it['minutes'] ?? 0 ] + ( $dg ? [ 'diagrams' => $dg ] : [] );
	}

	/**
	 * Learning goals of the leerlijn for a training of a team with an age: goals found in its exercises (with the
	 * parts), titles of parts without a goal, the goals chosen when it was given and the goals of the age to add by hand.
	 */
	private function lrn_of( array $r, array $team ): ?array {
		if ( ! Leerlijn::enabled() || ! $team['category_id'] || (int) $r['is_template'] ) {
			return null;
		}
		$cat = $this->ctx->repo( 'categories' )->find( (int) $team['category_id'] );
		$age = $cat ? SeasonPlanService::lrn_age( (string) $cat['code'] ) : null;
		if ( ! $age ) {
			return null;
		}
		$goals = Leerlijn::goals();
		$fb    = Trained::from_blocks( self::blocks_out( $r['blocks'] ), $age );
		$row   = static fn( $g ) => [ 'goal' => $g['code'], 'name' => $g['name'], 'theme' => $g['theme'], 'phase' => $g['ages'][ $age ] ?? null ];
		$found = [];
		foreach ( $goals as $c => $g ) {
			if ( isset( $fb['goals'][ $c ] ) ) {
				$found[] = $row( $g ) + [ 'parts' => $fb['goals'][ $c ] ];
			}
		}
		$chosen = null;
		if ( 'given' === $r['status'] ) {
			$chosen = [];
			foreach ( Trained::of_training( $r, $age ) as $c => $x ) {
				if ( isset( $goals[ $c ] ) ) {
					$chosen[] = $row( $goals[ $c ] ) + $x;
				}
			}
		}
		return [
			'age'    => $age,
			'found'  => $found,
			'none'   => $fb['none'],
			'chosen' => $chosen,
			'goals'  => array_values( array_map( $row, array_filter( $goals, static fn( $g ) => ! empty( $g['ages'][ $age ] ) ) ) ),
		];
	}

	/** Exercises the reader does not see (not shared by their maker) are shown as a free part with their content. */
	private function readable( array $blocks ): array {
		$ok = null;
		foreach ( $blocks as &$b ) {
			foreach ( (array) ( $b['items'] ?? [] ) as $k => $it ) {
				$eid = (int) ( $it['exercise_id'] ?? 0 );
				if ( ! $eid ) {
					continue;
				}
				$ok ??= ExerciseService::visible_ids( $this->ctx );
				if ( ! in_array( $eid, $ok, true ) && ( $ex = ExerciseService::find_any( $eid ) ) ) {
					$b['items'][ $k ] = self::as_part( $ex, $it );
				}
			}
		}
		unset( $b );
		return $blocks;
	}

	public static function forget_exercise( Context $ctx, array $ex ): void {
		// Central and shared exercises are used in other coaches' trainings too: every workspace keeps a copy.
		global $wpdb;
		$eid = (int) $ex['id'];
		$tt  = Db::table( 'trainings' );
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$tt} WHERE blocks LIKE %s", '%"exercise_id":' . $eid . ',%' ), ARRAY_A ) ?: [] as $t ) { // phpcs:ignore
			$repo = \OBC\Infrastructure\Repositories\Repository::for( 'trainings', (int) $t['club_id'] );
			$blocks = self::blocks_out( $t['blocks'] );
			foreach ( $blocks as &$b ) {
				foreach ( $b['items'] as &$it ) {
					if ( (int) ( $it['exercise_id'] ?? 0 ) === $eid ) {
						$it = self::as_part( $ex, $it );
					}
				}
				unset( $it );
			}
			unset( $b );
			$repo->update( (int) $t['id'], [ 'blocks' => wp_json_encode( $blocks ) ] );
		}
	}
}
