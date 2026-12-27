<?php
namespace OBC\Domain\Plans;

use OBC\Domain\Core\SeasonService;
use OBC\Infrastructure\ApiException;
use OBC\Infrastructure\Audit\AuditLogger;
use OBC\Infrastructure\Context;
use OBC\Infrastructure\Db;
use OBC\Infrastructure\Input;
use OBC\Infrastructure\Pdf;

defined( 'ABSPATH' ) || exit;

/**
 * Season planning: the TC spreads library skills over blocks of training weeks per age category. Trainers see per
 * team what is planned in the current block, tick off what they covered (per skill per block) and keep a note per week.
 * Weeks run Monday to Sunday from the first training week; holiday weeks do not count, so the blocks shift.
 * Settings per season (JSON in seasons.plan_settings): first week, weeks per block, number of blocks, holiday weeks,
 * theme and focus per block (default: the blocks of the club's plan template, e.g. the NBB Masterplan).
 *
 * Plan: document.write. Read: team.read (trainers only their own teams). Tick off and notes: trainers of the team, or document.write.
 */
final class SeasonPlanService {

	public const WEEKS  = 10;
	public const BLOCKS = 4;
	public const GOAL_ROLES = [ 'accent', 'doorlopend', 'herhaling' ];

	/** Block names of the first Masterplan template; seasons that still have them get the names of the Masterplan text. */
	private const OLD_THEMES = [ 'Fundament & Oriëntatie', 'Intensivering & Decision-Making', 'Wedstrijdtoepassing & Peakfase', 'Competitie & Consolidatie' ];

	private ?array $lib = null;

	public function __construct( private Context $ctx ) {}

	/**
	 * Season planning is available as soon as the club has an opleidingsplan (adopted or draft). Block themes come from
	 * the plan's template when it has them (e.g. the NBB Masterplan); otherwise the TC sets blocks and themes itself.
	 */
	/** The planbord is always there, with or without an opleidingsplan (Masterplan). */
	public static function available( Context $ctx ): bool { // phpcs:ignore
		return true;
	}

	private function need_available(): void {
		if ( ! self::available( $this->ctx ) ) {
			throw ApiException::not_found();
		}
	}

	private function edits(): bool {
		return $this->ctx->can( 'document.write' );
	}

	private function need_edit(): void {
		if ( ! $this->edits() ) {
			throw ApiException::forbidden();
		}
	}

	private function season( int $id ): array {
		$s = $id ? $this->ctx->repo( 'seasons' )->get( $id ) : SeasonService::current( $this->ctx );
		if ( ! $s ) {
			throw ApiException::not_found();
		}
		return $s;
	}

	/* ---------- weeks and blocks ---------- */

	public static function monday( string $date ): string {
		$t = strtotime( substr( $date, 0, 10 ) . ' 12:00:00' );
		return gmdate( 'Y-m-d', $t - ( (int) gmdate( 'N', $t ) - 1 ) * DAY_IN_SECONDS );
	}

	private static function plus( string $date, int $days ): string {
		return gmdate( 'Y-m-d', strtotime( $date . ' 12:00:00' ) + $days * DAY_IN_SECONDS );
	}

	/**
	 * Block themes from the template of the club's leading plan (adopted, else newest draft). Only when that plan was
	 * made from a template with blocks (e.g. the NBB Masterplan); otherwise none, and the TC sets the blocks itself.
	 */
	public static function template_blocks( Context $ctx ): array {
		$plan = PlanService::leading( $ctx );
		$key  = $plan['template_key'] ?? null;
		$t    = $key ? ( PlanService::templates( $ctx )[ $key ] ?? null ) : null;
		if ( ! $t || empty( $t['blocks'] ) || ! is_array( $t['blocks'] ) ) {
			return [];
		}
		return array_values( array_map( static fn( $b ) => [ 'theme' => (string) ( $b['theme'] ?? '' ), 'focus' => (string) ( $b['focus'] ?? '' ), 'weeks' => (int) ( $b['weeks'] ?? 0 ) ], $t['blocks'] ) );
	}

	/** Default first training week: the week of 1 September when the season starts in summer, else the season start. */
	private static function default_start( array $s ): string {
		$m = (int) substr( (string) $s['start_at'], 5, 2 );
		return in_array( $m, [ 6, 7, 8 ], true ) ? self::monday( substr( (string) $s['start_at'], 0, 4 ) . '-09-01' ) : self::monday( (string) $s['start_at'] );
	}

	public function settings( array $s ): array {
		$raw  = json_decode( (string) ( $s['plan_settings'] ?? '' ), true );
		$raw  = is_array( $raw ) ? $raw : [];
		$tpl  = self::template_blocks( $this->ctx );
		$list = isset( $raw['themes'] ) && is_array( $raw['themes'] ) ? $raw['themes'] : $tpl;
		$start = isset( $raw['start'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $raw['start'] ) ? self::monday( $raw['start'] ) : self::default_start( $s );
		return [
			'start'       => $start,
			'block_weeks' => max( 1, min( 20, (int) ( $raw['block_weeks'] ?? ( $tpl[0]['weeks'] ?? 0 ) ?: self::WEEKS ) ) ),
			'blocks'      => max( 1, min( 8, (int) ( $raw['blocks'] ?? ( count( $tpl ) ?: self::BLOCKS ) ) ) ),
			'skip'        => array_values( array_unique( array_filter( (array) ( $raw['skip'] ?? [] ), static fn( $d ) => is_string( $d ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d ) ) ) ),
			'themes'      => array_values( array_map( static fn( $t, $n ) => in_array( (string) ( $t['theme'] ?? '' ), self::OLD_THEMES, true ) && isset( $tpl[ $n ] ) ? [ 'theme' => $tpl[ $n ]['theme'], 'focus' => $tpl[ $n ]['focus'] ] : [ 'theme' => (string) ( $t['theme'] ?? '' ), 'focus' => (string) ( $t['focus'] ?? '' ) ], array_values( array_filter( $list, 'is_array' ) ), array_keys( array_values( array_filter( $list, 'is_array' ) ) ) ) ),
		];
	}

	/** Every week from the first training week to the season end: monday, ISO week, holiday or block + week in block. */
	public function weeks( array $s, array $set ): array {
		$out = [];
		$n   = 0;
		$max = $set['blocks'] * $set['block_weeks'];
		$d   = $set['start'];
		$end = substr( (string) $s['end_at'], 0, 10 );
		for ( $i = 0; $i < 70 && $d <= $end; $i++ ) {
			$skip  = in_array( $d, $set['skip'], true );
			$block = ! $skip && $n < $max ? intdiv( $n, $set['block_weeks'] ) + 1 : null;
			$out[] = [ 'monday' => $d, 'week' => (int) gmdate( 'W', strtotime( $d . ' 12:00:00' ) ), 'skip' => $skip, 'block' => $block, 'n' => $block ? $n % $set['block_weeks'] + 1 : null ];
			if ( ! $skip ) {
				++$n;
			}
			$d = self::plus( $d, 7 );
		}
		return $out;
	}

	public function blocks( array $weeks, array $set ): array {
		$b = [];
		for ( $k = 1; $k <= $set['blocks']; $k++ ) {
			$b[ $k ] = [ 'no' => $k, 'from' => null, 'to' => null, 'weeks' => 0, 'theme' => $set['themes'][ $k - 1 ]['theme'] ?? '', 'focus' => $set['themes'][ $k - 1 ]['focus'] ?? '' ];
		}
		foreach ( $weeks as $w ) {
			if ( $w['block'] ) {
				$b[ $w['block'] ]['from'] ??= $w['monday'];
				$b[ $w['block'] ]['to'] = self::plus( $w['monday'], 6 );
				++$b[ $w['block'] ]['weeks'];
			}
		}
		return array_values( $b );
	}

	private function frame( array $s ): array {
		$set   = $this->settings( $s );
		$weeks = $this->weeks( $s, $set );
		return [ $set, $weeks, $this->blocks( $weeks, $set ) ];
	}

	/* ---------- skills ---------- */

	private function library(): array {
		if ( null === $this->lib ) {
			$types     = array_column( PlanService::types_for( $this->ctx ), null, 'id' );
			$this->lib = [];
			foreach ( SkillLibrary::shared_rows( $this->ctx, [ 'orderby' => 'title' ] ) as $r ) {
				$t = $r['type_id'] ? ( $types[ (int) $r['type_id'] ] ?? null ) : null;
				$this->lib[ (int) $r['id'] ] = [ 'id' => (int) $r['id'], 'title' => $r['title'], 'type' => $t ? [ 'id' => (int) $t['id'], 'name' => $t['name'], 'color' => $t['color'] ] : null ];
			}
		}
		return $this->lib;
	}

	private function items( int $sid, int $cat ): array {
		$lib = $this->library();
		$out = [];
		foreach ( $this->ctx->repo( 'season_skills' )->all( [ 'season_id' => $sid, 'category_id' => $cat ] ) as $r ) {
			$l = $lib[ (int) $r['skill_id'] ] ?? null;
			if ( $l ) {
				$out[] = [ 'id' => (int) $r['id'], 'block' => (int) $r['block_no'], 'sort' => (int) $r['sort'], 'skill_id' => $l['id'], 'title' => $l['title'], 'type' => $l['type'] ];
			}
		}
		usort( $out, static fn( $a, $b ) => [ $a['block'], $a['sort'], $a['id'] ] <=> [ $b['block'], $b['sort'], $b['id'] ] );
		return $out;
	}

	private function pdf_url( array $q ): ?string {
		return Pdf::available() ? add_query_arg( array_merge( $q, [ '_wpnonce' => wp_create_nonce( 'wp_rest' ) ] ), rest_url( "obc/v1/clubs/{$this->ctx->club}/season-plan/pdf" ) ) : null;
	}

	/* ---------- TC: planning per age category ---------- */

	public function overview( array $q, array $extra = [] ): array {
		$this->need_available();
		if ( ! $this->edits() && ! $this->ctx->can( 'team.read' ) ) {
			throw ApiException::forbidden();
		}
		$s                         = $this->season( Input::int( $q, 'season_id' ) );
		$sid                       = (int) $s['id'];
		[ $set, $weeks, $blocks ]  = $this->frame( $s );
		$teams = [];
		foreach ( $this->ctx->repo( 'teams' )->all( [ 'season_id' => $sid ] ) as $t ) {
			if ( $t['category_id'] && 'archived' !== ( $t['status'] ?? '' ) ) {
				$teams[ (int) $t['category_id'] ] = ( $teams[ (int) $t['category_id'] ] ?? 0 ) + 1;
			}
		}
		$planned = [];
		foreach ( $this->ctx->repo( 'season_skills' )->all( [ 'season_id' => $sid ] ) as $r ) {
			$planned[ (int) $r['category_id'] ] = ( $planned[ (int) $r['category_id'] ] ?? 0 ) + 1;
		}
		$goals_n = [];
		$lrn     = \OBC\Domain\Leerlijn\Leerlijn::enabled();
		if ( $lrn ) {
			foreach ( $this->ctx->repo( 'season_goals' )->all( [ 'season_id' => $sid ] ) as $r ) {
				$goals_n[ (int) $r['category_id'] ] = ( $goals_n[ (int) $r['category_id'] ] ?? 0 ) + 1;
			}
		}
		$cats = array_map( static fn( $c ) => [ 'id' => (int) $c['id'], 'name' => $c['name'], 'code' => (string) ( $c['code'] ?? '' ), 'teams' => $teams[ (int) $c['id'] ] ?? 0, 'planned' => $planned[ (int) $c['id'] ] ?? 0, 'goals' => $goals_n[ (int) $c['id'] ] ?? 0 ], PlanService::categories_for( $this->ctx ) );
		$cid  = Input::int( $q, 'category_id' );
		if ( ! $cid || ! in_array( $cid, array_column( $cats, 'id' ), true ) ) {
			$with = array_values( array_filter( $cats, static fn( $c ) => $c['teams'] > 0 ) );
			$cid  = (int) ( ( $with[0] ?? $cats[0] ?? [ 'id' => 0 ] )['id'] );
		}
		return [
			'season'          => SeasonService::present( $s ),
			'settings'        => $set,
			'weeks'           => $weeks,
			'blocks'          => $blocks,
			'today'           => self::monday( current_time( 'Y-m-d' ) ),
			'categories'      => $cats,
			'category_id'     => $cid ?: null,
			'items'           => $cid ? $this->items( $sid, $cid ) : [],
			'library'         => $this->edits() ? array_values( $this->library() ) : [],
			'types'           => array_map( static fn( $t ) => [ 'id' => (int) $t['id'], 'name' => $t['name'], 'color' => $t['color'] ], PlanService::types_for( $this->ctx ) ),
			'template_blocks' => $this->edits() ? self::template_blocks( $this->ctx ) : [],
			'has_basis'       => $this->edits() && 'closed' !== $s['status'] && (bool) $this->template_season_plan(),
			'can_edit'        => $this->edits() && 'closed' !== $s['status'],
			'pdf_url'         => $cid ? $this->pdf_url( [ 'season_id' => $sid, 'category_id' => $cid ] ) : null,
		] + ( $lrn ? $this->goal_board( $sid, $cid, $cats ) : [ 'leerlijn' => false ] ) + $extra;
	}

	public function update_settings( array $in ): array {
		$this->need_available();
		$this->need_edit();
		$s   = SeasonService::assert_writable( $this->ctx, Input::int( $in, 'season_id' ) ?: (int) ( SeasonService::current( $this->ctx )['id'] ?? 0 ) );
		$cur = $this->settings( $s );
		$new = $cur;
		if ( array_key_exists( 'start', $in ) ) {
			$d = Input::date( $in, 'start' );
			if ( ! $d || $d < substr( (string) $s['start_at'], 0, 10 ) || $d > substr( (string) $s['end_at'], 0, 10 ) ) {
				throw ApiException::invalid( 'invalid_date', __( 'De eerste trainingsweek moet binnen het seizoen liggen.', 'online-basketball-coach' ), [ 'field' => 'start' ] );
			}
			$new['start'] = self::monday( $d );
		}
		if ( array_key_exists( 'block_weeks', $in ) ) {
			$new['block_weeks'] = max( 1, min( 20, Input::int( $in, 'block_weeks' ) ) );
		}
		if ( array_key_exists( 'blocks', $in ) ) {
			$new['blocks'] = max( 1, min( 8, Input::int( $in, 'blocks' ) ) );
		}
		if ( array_key_exists( 'skip', $in ) ) {
			$new['skip'] = array_values( array_unique( array_map( [ self::class, 'monday' ], array_filter( (array) $in['skip'], static fn( $d ) => is_string( $d ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d ) ) ) ) );
			sort( $new['skip'] );
		}
		if ( array_key_exists( 'themes', $in ) ) {
			$new['themes'] = array_slice( array_values( array_map( static fn( $t ) => [ 'theme' => Input::str( (array) $t, 'theme', 120 ), 'focus' => Input::str( (array) $t, 'focus', 300 ) ], array_filter( (array) $in['themes'], 'is_array' ) ) ), 0, 8 );
		}
		$this->ctx->repo( 'seasons' )->update( (int) $s['id'], [ 'plan_settings' => wp_json_encode( $new ) ] );
		AuditLogger::log( $this->ctx->club, 'season_plan.settings', 'season', (int) $s['id'] );
		// Skills in blocks that no longer exist move to the last block.
		$last = $new['blocks'];
		foreach ( $this->ctx->repo( 'season_skills' )->all( [ 'season_id' => (int) $s['id'] ] ) as $r ) {
			if ( (int) $r['block_no'] > $last ) {
				$this->ctx->repo( 'season_skills' )->update( (int) $r['id'], [ 'block_no' => $last ] );
			}
		}
		return $this->overview( [ 'season_id' => (int) $s['id'], 'category_id' => Input::int( $in, 'category_id' ) ] );
	}

	private function block_no( array $s, int $n ): int {
		$set = $this->settings( $s );
		if ( $n < 1 || $n > $set['blocks'] ) {
			throw ApiException::invalid( 'invalid_block', __( 'Dit blok bestaat niet.', 'online-basketball-coach' ) );
		}
		return $n;
	}

	public function add_item( array $in ): array {
		$this->need_available();
		$this->need_edit();
		$s     = SeasonService::assert_writable( $this->ctx, Input::int( $in, 'season_id' ) );
		$cat   = (int) $this->ctx->repo( 'categories' )->get( Input::int( $in, 'category_id' ) )['id'];
		$skill = $this->ctx->repo( 'skill_library' )->get( Input::int( $in, 'skill_id' ) );
		SkillLibrary::assert_shared( $skill );
		$block = $this->block_no( $s, Input::int( $in, 'block' ) );
		$repo  = $this->ctx->repo( 'season_skills' );
		if ( $repo->count( [ 'season_id' => (int) $s['id'], 'category_id' => $cat, 'block_no' => $block, 'skill_id' => (int) $skill['id'] ] ) ) {
			/* translators: 1: skill, 2: block */
			throw ApiException::conflict( 'exists', sprintf( __( '%1$s staat al in blok %2$d.', 'online-basketball-coach' ), $skill['title'], $block ) );
		}
		$sort = count( $repo->all( [ 'season_id' => (int) $s['id'], 'category_id' => $cat, 'block_no' => $block ] ) ) + 1;
		$id   = $repo->insert( [ 'season_id' => (int) $s['id'], 'category_id' => $cat, 'block_no' => $block, 'skill_id' => (int) $skill['id'], 'sort' => $sort ] );
		AuditLogger::log( $this->ctx->club, 'season_plan.added', 'season_skill', $id, [ 'skill' => $skill['title'], 'block' => $block ] );
		return $this->overview( [ 'season_id' => (int) $s['id'], 'category_id' => $cat ] );
	}

	/** Move to another block and/or position (0-based, within the target block). */
	public function move_item( int $id, array $in ): array {
		$this->need_available();
		$this->need_edit();
		$repo  = $this->ctx->repo( 'season_skills' );
		$it    = $repo->get( $id );
		$s     = SeasonService::assert_writable( $this->ctx, (int) $it['season_id'] );
		$block = array_key_exists( 'block', $in ) ? $this->block_no( $s, Input::int( $in, 'block' ) ) : (int) $it['block_no'];
		$where = [ 'season_id' => (int) $it['season_id'], 'category_id' => (int) $it['category_id'], 'block_no' => $block ];
		if ( $block !== (int) $it['block_no'] && $repo->count( $where + [ 'skill_id' => (int) $it['skill_id'] ] ) ) {
			throw ApiException::conflict( 'exists', __( 'Deze vaardigheid staat al in dat blok.', 'online-basketball-coach' ) );
		}
		$list = array_values( array_filter( $repo->all( $where ), static fn( $r ) => (int) $r['id'] !== $id ) );
		usort( $list, static fn( $a, $b ) => [ (int) $a['sort'], (int) $a['id'] ] <=> [ (int) $b['sort'], (int) $b['id'] ] );
		$pos = array_key_exists( 'position', $in ) ? max( 0, min( count( $list ), Input::int( $in, 'position' ) ) ) : count( $list );
		array_splice( $list, $pos, 0, [ $it ] );
		Db::transaction(
			function () use ( $repo, $list, $id, $block ) {
				foreach ( $list as $n => $r ) {
					$repo->update( (int) $r['id'], (int) $r['id'] === $id ? [ 'block_no' => $block, 'sort' => $n + 1 ] : [ 'sort' => $n + 1 ] );
				}
			}
		);
		return $this->overview( [ 'season_id' => (int) $it['season_id'], 'category_id' => (int) $it['category_id'] ] );
	}

	public function remove_item( int $id ): array {
		$this->need_available();
		$this->need_edit();
		$it = $this->ctx->repo( 'season_skills' )->get( $id );
		SeasonService::assert_writable( $this->ctx, (int) $it['season_id'] );
		$this->ctx->repo( 'season_marks' )->delete_where( [ 'season_skill_id' => $id ] );
		$this->ctx->repo( 'season_skills' )->delete( $id );
		AuditLogger::log( $this->ctx->club, 'season_plan.removed', 'season_skill', $id );
		return $this->overview( [ 'season_id' => (int) $it['season_id'], 'category_id' => (int) $it['category_id'] ] );
	}

	/* ---------- basisplanning from the plan template (Masterplan) ---------- */

	/**
	 * The template's planning: age category code => [block 1 titles, block 2 titles, ...]. Without the Masterplan: the
	 * basic planning of the skills of onlinebasketballcoach.nl (basis_obc; in U20, U22 and Senioren a repetition of
	 * important skills). With the Masterplan: its principles and techniques together with those skills (season_plan).
	 */
	private function template_season_plan(): array {
		$plan = PlanService::leading( $this->ctx );
		$tpls = PlanService::templates( $this->ctx );
		$t    = $tpls[ $plan['template_key'] ?? '' ] ?? reset( $tpls );
		$key  = \OBC\Domain\Core\CentralBank::has_masterplan( $this->ctx ) ? 'season_plan' : 'basis_obc';
		$out  = $t[ $key ] ?? $t['season_plan'] ?? null;
		return is_array( $out ) ? $out : [];
	}

	/**
	 * After loading the Masterplan the planbord follows it: per age category its principles and techniques are added in
	 * the block of the Masterplan planning. Skills of onlinebasketballcoach.nl that stand for a Masterplan technique
	 * (Cross over dribbel = Crossover …) move to where the Masterplan starts them, unless the coach moved or ticked them
	 * off. Other planning by the coach stays as it is; an empty age category gets the whole planning.
	 * Returns [added, moved].
	 */
	public static function apply_masterplan( Context $ctx ): array {
		$s = SeasonService::current( $ctx );
		if ( ! $s || 'closed' === ( $s['status'] ?? '' ) ) {
			return [ 0, 0 ];
		}
		$svc  = new self( $ctx );
		$tpls = PlanService::templates( $ctx );
		$tpl  = $tpls['nbb-masterplan-2026'] ?? reset( $tpls );
		$mp   = (array) ( $tpl['season_plan'] ?? [] );
		$obc  = (array) ( $tpl['basis_obc'] ?? [] );
		if ( ! $mp ) {
			return [ 0, 0 ];
		}
		[ $set ] = $svc->frame( $s );
		$sid   = (int) $s['id'];
		$rows  = [];
		foreach ( (array) ( $tpl['skills'] ?? [] ) as $r ) {
			$rows[ mb_strtolower( (string) $r['title'] ) ] = $r;
		}
		$lib = [];
		foreach ( SkillLibrary::shared_rows( $ctx ) as $r ) {
			$lib[ mb_strtolower( trim( (string) $r['title'] ) ) ] = (int) $r['id'];
		}
		$cats = [];
		foreach ( PlanService::categories_for( $ctx ) as $c ) {
			$cats[ (string) $c['code'] ] = (int) $c['id'];
		}
		// Where the basic planning of onlinebasketballcoach.nl starts a skill: [code, block].
		$start = [];
		foreach ( $obc as $code => $blocks ) {
			foreach ( array_values( (array) $blocks ) as $i => $titles ) {
				foreach ( (array) $titles as $t ) {
					$start[ mb_strtolower( (string) $t ) ] ??= [ (string) $code, $i + 1 ];
				}
			}
		}
		$repo  = $ctx->repo( 'season_skills' );
		$marks = $ctx->repo( 'season_marks' );
		$added = 0;
		$moved = 0;
		foreach ( $mp as $code => $blocks ) {
			$cid = $cats[ (string) $code ] ?? 0;
			if ( ! $cid ) {
				continue;
			}
			$on  = [];
			$cnt = [];
			foreach ( $repo->all( [ 'season_id' => $sid, 'category_id' => $cid ] ) as $r ) {
				$on[ (int) $r['skill_id'] ] = true;
				$cnt[ (int) $r['block_no'] ] = ( $cnt[ (int) $r['block_no'] ] ?? 0 ) + 1;
			}
			$empty = ! $on;
			foreach ( array_slice( array_values( (array) $blocks ), 0, $set['blocks'] ) as $i => $titles ) {
				$block = $i + 1;
				foreach ( (array) $titles as $t ) {
					$k   = mb_strtolower( (string) $t );
					$row = $rows[ $k ] ?? null;
					$lid = $lib[ $k ] ?? 0;
					if ( ! $row || ! $lid ) {
						continue;
					}
					$alias = ! empty( $row['masterplan'] );
					if ( isset( $on[ $lid ] ) ) {
						// Same age already: an untouched technique of the basic planning moves to the Masterplan's block.
						if ( $alias && isset( $start[ $k ] ) && $start[ $k ][0] === (string) $code && (int) $start[ $k ][1] !== $block ) {
							foreach ( $repo->all( [ 'season_id' => $sid, 'category_id' => $cid, 'skill_id' => $lid, 'block_no' => (int) $start[ $k ][1] ] ) as $old ) {
								if ( ! $marks->count( [ 'season_skill_id' => (int) $old['id'] ] ) ) {
									$cnt[ $block ] = ( $cnt[ $block ] ?? 0 ) + 1;
									$repo->update( (int) $old['id'], [ 'block_no' => $block, 'sort' => $cnt[ $block ] ] );
									++$moved;
									++$added; // counted as moved, not as new (see return)
								}
							}
						}
						continue;
					}
					if ( 'obc' === ( $row['group'] ?? '' ) && ! $alias && ! $empty ) {
						continue; // the coach's planning of the skill bank stays
					}
					if ( $alias && isset( $start[ $k ] ) ) {
						[ $c0, $b0 ] = $start[ $k ];
						$cid0 = $cats[ $c0 ] ?? 0;
						foreach ( $cid0 ? $repo->all( [ 'season_id' => $sid, 'category_id' => $cid0, 'skill_id' => $lid, 'block_no' => $b0 ] ) : [] as $old ) {
							if ( ! $marks->count( [ 'season_skill_id' => (int) $old['id'] ] ) ) {
								$repo->delete( (int) $old['id'] );
								++$moved;
							}
						}
					}
					$cnt[ $block ] = ( $cnt[ $block ] ?? 0 ) + 1;
					$repo->insert( [ 'season_id' => $sid, 'category_id' => $cid, 'block_no' => $block, 'skill_id' => $lid, 'sort' => $cnt[ $block ] ] );
					$on[ $lid ] = true;
					++$added;
				}
			}
		}
		if ( $added ) {
			AuditLogger::log( $ctx->club, 'season_plan.masterplan', 'season', $sid, [ 'added' => $added, 'moved' => $moved ] );
		}
		return [ $added - $moved, $moved ];
	}

	/** The planbord of the active season: [different skills, places (a skill in several age categories counts each time)]. */
	public static function board_counts( Context $ctx ): array {
		$s = SeasonService::current( $ctx );
		if ( ! $s ) {
			return [ 0, 0 ];
		}
		$rows = $ctx->repo( 'season_skills' )->all( [ 'season_id' => (int) $s['id'] ] );
		return [ count( array_unique( array_map( static fn( $r ) => (int) $r['skill_id'], $rows ) ) ), count( $rows ) ];
	}

	/**
	 * Fills the planbord of the active season with the basic planning, for every age category whose planbord is still
	 * empty. For a new workspace; the coach changes it on the planbord. Returns the number of skills placed.
	 */
	public static function seed_basis( Context $ctx ): int {
		$s = SeasonService::current( $ctx );
		if ( ! $s ) {
			return 0;
		}
		$svc  = new self( $ctx );
		// With the leerlijn the board also gets its learning goals, for the categories that have none yet.
		if ( \OBC\Domain\Leerlijn\Leerlijn::enabled() ) {
			try {
				$svc->goals_basis( [ 'season_id' => (int) $s['id'] ] );
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
		$prev = $svc->basis_preview( [ 'season_id' => (int) $s['id'] ] );
		$cats = array_values( array_map( static fn( $c ) => (int) $c['id'], array_filter( $prev['categories'], static fn( $c ) => 0 === (int) $c['planned'] && (int) $c['new'] > 0 ) ) );
		if ( ! $cats ) {
			return 0;
		}
		$before = count( $ctx->repo( 'season_skills' )->all( [ 'season_id' => (int) $s['id'] ] ) );
		$svc->basis_apply( [ 'season_id' => (int) $s['id'], 'category_ids' => $cats ] );
		return count( $ctx->repo( 'season_skills' )->all( [ 'season_id' => (int) $s['id'] ] ) ) - $before;
	}

	/** Template rows (skills) by lower-case title. */
	private function template_rows(): array {
		$plan = PlanService::leading( $this->ctx );
		$tpls = PlanService::templates( $this->ctx );
		$t    = $tpls[ $plan['template_key'] ?? '' ] ?? reset( $tpls );
		$out  = [];
		foreach ( (array) ( $t['skills'] ?? [] ) as $r ) {
			$out[ mb_strtolower( (string) $r['title'] ) ] = $r;
		}
		return $out;
	}

	/** Titles of a block of the basic plan: the Masterplan skills only when the Masterplan is loaded. */
	private function basis_titles( $titles ): array {
		$titles = (array) $titles;
		if ( \OBC\Domain\Core\CentralBank::has_masterplan( $this->ctx ) ) {
			return $titles;
		}
		$mp = \OBC\Domain\Core\CentralBank::masterplan_titles();
		return array_values( array_filter( $titles, static fn( $t ) => ! isset( $mp[ mb_strtolower( (string) $t ) ] ) ) );
	}

	/**
	 * GET season-plan/basis?season_id=: per age category of the club that the template plans, the skills per block and
	 * whether each is already on the board (any block of that category) or still has to come in the library.
	 */
	public function basis_preview( array $q ): array {
		$this->need_available();
		$this->need_edit();
		$s     = $this->season( Input::int( $q, 'season_id' ) );
		$plan  = $this->template_season_plan();
		if ( ! $plan ) {
			throw ApiException::not_found();
		}
		[ $set ] = $this->frame( $s );
		$rows  = $this->template_rows();
		$lib   = [];
		foreach ( SkillLibrary::visible_rows( $this->ctx ) as $r ) {
			$lib[ mb_strtolower( trim( (string) $r['title'] ) ) ] = (int) $r['id'];
		}
		$types = [];
		foreach ( PlanService::types_for( $this->ctx ) as $t ) {
			$types[ mb_strtolower( $t['name'] ) ] = $t['color'];
		}
		$cats = [];
		foreach ( PlanService::categories_for( $this->ctx ) as $c ) {
			$code = (string) $c['code'];
			if ( ! isset( $plan[ $code ] ) ) {
				continue;
			}
			$on = [];
			foreach ( $this->ctx->repo( 'season_skills' )->all( [ 'season_id' => (int) $s['id'], 'category_id' => (int) $c['id'] ] ) as $r ) {
				$on[ (int) $r['skill_id'] ] = true;
			}
			$blocks = [];
			$new    = 0;
			foreach ( array_slice( array_values( (array) $plan[ $code ] ), 0, $set['blocks'] ) as $titles ) {
				$items = [];
				foreach ( $this->basis_titles( $titles ) as $title ) {
					$k    = mb_strtolower( (string) $title );
					$row  = $rows[ $k ] ?? null;
					$type = $row ? trim( explode( ',', (string) $row['type'] )[0] ) : '';
					$lid  = $lib[ $k ] ?? 0;
					$here = $lid && isset( $on[ $lid ] );
					$new += $here ? 0 : 1;
					$items[] = [ 'title' => (string) $title, 'type' => '' !== $type ? [ 'name' => $type, 'color' => $types[ mb_strtolower( $type ) ] ?? '#8a8f98' ] : null, 'bank' => 'obc' === ( $row['group'] ?? '' ), 'on_board' => $here, 'in_library' => (bool) $lid ];
				}
				$blocks[] = $items;
			}
			$cats[] = [ 'id' => (int) $c['id'], 'name' => $c['name'], 'code' => $code, 'blocks' => $blocks, 'new' => $new, 'planned' => count( $on ) ];
		}
		return [ 'season' => SeasonService::present( $s ), 'themes' => $set['themes'], 'categories' => $cats ];
	}

	/**
	 * POST season-plan/basis {season_id, category_ids}: the template's planning on the board for these categories.
	 * Skills not yet in the library are added first; a skill already on the board of that category stays where it is.
	 */
	public function basis_apply( array $in ): array {
		$this->need_available();
		$this->need_edit();
		$s    = SeasonService::assert_writable( $this->ctx, Input::int( $in, 'season_id' ) );
		$sid  = (int) $s['id'];
		$plan = $this->template_season_plan();
		[ $set ] = $this->frame( $s );
		$want = array_map( 'intval', (array) ( $in['category_ids'] ?? [] ) );
		$cats = array_values( array_filter( PlanService::categories_for( $this->ctx ), static fn( $c ) => in_array( (int) $c['id'], $want, true ) && isset( $plan[ (string) $c['code'] ] ) ) );
		if ( ! $cats ) {
			throw ApiException::invalid( 'no_categories', __( 'Kies een of meer leeftijdscategorieën.', 'online-basketball-coach' ) );
		}
		// Missing skills into the library (shared within the workspace), without placing them in the opleidingsplan.
		$rows  = $this->template_rows();
		$lib   = [];
		foreach ( SkillLibrary::visible_rows( $this->ctx ) as $r ) {
			$lib[ mb_strtolower( trim( (string) $r['title'] ) ) ] = (int) $r['id'];
		}
		$need  = [];
		foreach ( $cats as $c ) {
			foreach ( array_slice( (array) $plan[ (string) $c['code'] ], 0, $set['blocks'] ) as $titles ) {
				foreach ( $this->basis_titles( $titles ) as $t ) {
					$k = mb_strtolower( (string) $t );
					if ( ! isset( $lib[ $k ] ) && isset( $rows[ $k ] ) ) {
						$need[ $k ] = array_diff_key( $rows[ $k ], [ 'start' => 1, 'repeat' => 1 ] );
					}
				}
			}
		}
		$added_lib = 0;
		if ( $need ) {
			// First from the central bank (linked to it); what it does not have from the template.
			$added_lib = \OBC\Domain\Core\CentralBank::copy_to( $this->ctx, array_column( $need, 'title' ) );
			foreach ( SkillLibrary::visible_rows( $this->ctx ) as $row ) {
				unset( $need[ mb_strtolower( trim( (string) $row['title'] ) ) ] );
			}
		}
		if ( $need ) {
			$sl = new SkillLibrary( $this->ctx );
			$r  = $sl->import( [ 'rows' => array_map( static fn( $row, $n ) => $row + [ '_line' => $n + 1 ], array_values( $need ), array_keys( array_values( $need ) ) ), 'dry_run' => false, 'update_existing' => false, 'source' => 'template' ] );
			$sl->link_related_by_title( array_values( $need ) );
			$added_lib += (int) $r['summary']['create'];
			foreach ( SkillLibrary::visible_rows( $this->ctx ) as $row ) {
				$lib[ mb_strtolower( trim( (string) $row['title'] ) ) ] = (int) $row['id'];
			}
		}
		$repo   = $this->ctx->repo( 'season_skills' );
		$added  = 0;
		$unique = [];
		$shared = [];
		foreach ( SkillLibrary::shared_rows( $this->ctx ) as $row ) {
			$shared[ (int) $row['id'] ] = true;
		}
		foreach ( $cats as $c ) {
			$cid = (int) $c['id'];
			$on  = [];
			$cnt = [];
			foreach ( $repo->all( [ 'season_id' => $sid, 'category_id' => $cid ] ) as $r ) {
				$on[ (int) $r['skill_id'] ] = true;
				$cnt[ (int) $r['block_no'] ] = ( $cnt[ (int) $r['block_no'] ] ?? 0 ) + 1;
			}
			foreach ( array_slice( array_values( (array) $plan[ (string) $c['code'] ] ), 0, $set['blocks'] ) as $i => $titles ) {
				$block = $i + 1;
				foreach ( $this->basis_titles( $titles ) as $t ) {
					$lid = $lib[ mb_strtolower( (string) $t ) ] ?? 0;
					if ( ! $lid || isset( $on[ $lid ] ) || ! isset( $shared[ $lid ] ) ) {
						continue;
					}
					$cnt[ $block ] = ( $cnt[ $block ] ?? 0 ) + 1;
					$repo->insert( [ 'season_id' => $sid, 'category_id' => $cid, 'block_no' => $block, 'skill_id' => $lid, 'sort' => $cnt[ $block ] ] );
					$on[ $lid ]       = true;
					$unique[ $lid ] = true;
					++$added;
				}
			}
		}
		AuditLogger::log( $this->ctx->club, 'season_plan.basis', 'season', $sid, [ 'categories' => array_column( $cats, 'code' ), 'added' => $added ] );
		/* translators: 1: number of different skills, 2: number of age categories, 3: places on the board (with repetitions) */
		$note = count( $unique ) === $added
			? sprintf( __( 'Basisplanning ingevuld: %1$d vaardigheden in %2$d leeftijdscategorieën.', 'online-basketball-coach' ), $added, count( $cats ) )
			: sprintf( __( 'Basisplanning ingevuld: %1$d vaardigheden in %2$d leeftijdscategorieën. Een deel komt in oudere categorieën terug als herhaling; daarmee staan er %3$d op het planbord.', 'online-basketball-coach' ), count( $unique ), count( $cats ), $added );
		if ( $added_lib ) {
			/* translators: %d: number */
			$note .= ' ' . sprintf( __( '%d vaardigheden zijn eerst aan je bibliotheek toegevoegd.', 'online-basketball-coach' ), $added_lib );
		}
		return $this->overview( [ 'season_id' => $sid, 'category_id' => (int) ( Input::int( $in, 'category_id' ) ?: $cats[0]['id'] ) ], [ 'notice' => $note ] );
	}

	/** Adds the planning of another category (same season) to this one; skills already in a block stay once. */
	public function copy( array $in ): array {
		$this->need_available();
		$this->need_edit();
		$s    = SeasonService::assert_writable( $this->ctx, Input::int( $in, 'season_id' ) );
		$sid  = (int) $s['id'];
		$from = (int) $this->ctx->repo( 'categories' )->get( Input::int( $in, 'from_category_id' ) )['id'];
		$to   = (int) $this->ctx->repo( 'categories' )->get( Input::int( $in, 'category_id' ) )['id'];
		$repo = $this->ctx->repo( 'season_skills' );
		$have = [];
		foreach ( $repo->all( [ 'season_id' => $sid, 'category_id' => $to ] ) as $r ) {
			$have[ $r['block_no'] . ':' . $r['skill_id'] ] = true;
		}
		$n = 0;
		foreach ( $this->items( $sid, $from ) as $it ) {
			if ( ! isset( $have[ $it['block'] . ':' . $it['skill_id'] ] ) ) {
				$repo->insert( [ 'season_id' => $sid, 'category_id' => $to, 'block_no' => $it['block'], 'skill_id' => $it['skill_id'], 'sort' => 100 + $it['sort'] ] );
				++$n;
			}
		}
		AuditLogger::log( $this->ctx->club, 'season_plan.copied', 'season', $sid, [ 'from' => $from, 'to' => $to, 'added' => $n ] );
		/* translators: %d: number of skills */
		return $this->overview( [ 'season_id' => $sid, 'category_id' => $to ], [ 'notice' => sprintf( _n( '%d vaardigheid overgenomen.', '%d vaardigheden overgenomen.', $n, 'online-basketball-coach' ), $n ) ] );
	}

	/* ---------- trainer: per team ---------- */

	/** The current user trains this team (assignment with the user or the linked person). */
	private function trains( int $team ): bool {
		return $this->ctx->user && in_array( $team, \OBC\Infrastructure\Authorization\Policy::trainer_teams( $this->ctx->user, $this->ctx->club ), true );
	}

	private function visible_teams( int $sid ): array {
		$scope = $this->ctx->team_scope();
		$all   = $this->ctx->can( 'team.read' ) || $this->edits();
		$out   = [];
		foreach ( $this->ctx->repo( 'teams' )->all( [ 'season_id' => $sid ], [ 'orderby' => 'name' ] ) as $t ) {
			if ( ! $t['category_id'] || 'archived' === ( $t['status'] ?? '' ) ) {
				continue;
			}
			$tid = (int) $t['id'];
			if ( ( null === $scope && $all ) || ( null !== $scope && in_array( $tid, $scope, true ) ) || $this->trains( $tid ) ) {
				$out[] = $t + [ '_mine' => null !== $scope ? in_array( $tid, $scope, true ) : $this->trains( $tid ) ];
			}
		}
		usort( $out, static fn( $a, $b ) => [ ! $a['_mine'], $a['name'] ] <=> [ ! $b['_mine'], $b['name'] ] );
		return $out;
	}

	private function may_mark( int $team ): bool {
		$scope = $this->ctx->team_scope();
		return $this->edits() || ( null !== $scope && in_array( $team, $scope, true ) ) || $this->trains( $team );
	}

	public function team( array $q, array $extra = [] ): array {
		$this->need_available();
		$s     = $this->season( Input::int( $q, 'season_id' ) );
		$sid   = (int) $s['id'];
		$teams = $this->visible_teams( $sid );
		[ $set, $weeks, $blocks ] = $this->frame( $s );
		$base = [ 'season' => SeasonService::present( $s ), 'weeks' => $weeks, 'blocks' => $blocks, 'today' => self::monday( current_time( 'Y-m-d' ) ), 'teams' => array_map( static fn( $t ) => [ 'id' => (int) $t['id'], 'name' => $t['name'], 'mine' => (bool) $t['_mine'] ], $teams ) ];
		if ( ! $teams ) {
			return $base + [ 'team' => null, 'items' => [], 'notes' => [], 'can_mark' => false ] + $extra;
		}
		$want = Input::int( $q, 'team_id' );
		$team = current( array_filter( $teams, static fn( $t ) => (int) $t['id'] === $want ) ) ?: $teams[0];
		$tid  = (int) $team['id'];
		$cat  = $this->ctx->repo( 'categories' )->find( (int) $team['category_id'] );
		$marks = [];
		foreach ( $this->ctx->repo( 'season_marks' )->all( [ 'team_id' => $tid ] ) as $m ) {
			$u = $m['done_by'] ? get_userdata( (int) $m['done_by'] ) : null;
			$marks[ (int) $m['season_skill_id'] ] = [ 'at' => $m['done_at'], 'by' => $u ? $u->display_name : null ];
		}
		$notes = [];
		foreach ( $this->ctx->repo( 'season_notes' )->all( [ 'team_id' => $tid ], [ 'orderby' => 'week', 'order' => 'DESC' ] ) as $n ) {
			$u       = $n['updated_by'] ? get_userdata( (int) $n['updated_by'] ) : null;
			$notes[] = [ 'week' => $n['week'], 'note' => (string) $n['note'], 'by' => $u ? $u->display_name : null, 'at' => $n['updated_at'] ];
		}
		$items = array_map( static fn( $it ) => $it + [ 'done' => $marks[ $it['id'] ] ?? null ], $this->items( $sid, (int) $team['category_id'] ) );
		$goals = \OBC\Domain\Leerlijn\Leerlijn::enabled() ? $this->goal_items( $sid, (int) $team['category_id'], true, true ) : [];
		$age   = $cat ? self::lrn_age( (string) $cat['code'] ) : null;
		return $base + [
			'team'     => [ 'id' => $tid, 'name' => $team['name'], 'category' => $cat ? $cat['name'] : null ],
			'items'    => $items,
			'goals'    => $goals,
			'moments'  => (object) \OBC\Domain\Leerlijn\Moments::per_block( (int) $this->ctx->club, $age, $goals ),
			'coach'    => $goals ? \OBC\Domain\Leerlijn\CoachCard::texts( $age ) : null,
			'evals'    => (object) ( $goals ? $this->evals( $sid, $tid ) : [] ),
			'treated'  => (object) ( $goals ? $this->treated( $sid, $tid, $age, $blocks ) : [] ),
			'can_plan' => $this->edits() && 'closed' !== $s['status'],
			'age'      => $age,
			'notes'    => $notes,
			'can_mark' => $this->may_mark( $tid ) && 'closed' !== $s['status'],
			'pdf_url'  => $this->pdf_url( [ 'season_id' => $sid, 'team_id' => $tid ] ),
		] + $extra;
	}

	/* ---------- block evaluation ---------- */

	public const EVAL_FLAGS = [ 'ex' => 'seen_ex', 'form' => 'seen_form', 'match' => 'seen_match', 'more' => 'more_time' ];

	/** The block evaluation of a team: ["2:L008" => {ex, form, match, more, note, by, at}]. */
	private function evals( int $sid, int $tid ): array {
		$out = [];
		foreach ( $this->ctx->repo( 'season_evals' )->all( [ 'season_id' => $sid, 'team_id' => $tid ] ) as $r ) {
			$out[ (int) $r['block'] . ':' . $r['goal_code'] ] = self::eval_row( $r );
		}
		return $out;
	}

	private static function eval_row( array $r ): array {
		$u   = ! empty( $r['updated_by'] ) ? get_userdata( (int) $r['updated_by'] ) : null;
		$out = [];
		foreach ( self::EVAL_FLAGS as $k => $col ) {
			$out[ $k ] = (bool) (int) $r[ $col ];
		}
		return $out + [ 'note' => (string) ( $r['note'] ?? '' ), 'by' => $u ? $u->display_name : null, 'at' => $r['updated_at'] ];
	}

	/**
	 * How often each learning goal was treated in a given training of the team within each block (by date):
	 * ["2:L008" => 3]. A training outside every block does not count.
	 */
	private function treated( int $sid, int $tid, ?string $age, array $blocks ): array {
		$out = [];
		foreach ( $this->given_by_team( $sid, $tid )[ $tid ] ?? [] as $r ) {
			$d  = substr( (string) $r['date'], 0, 10 );
			$no = 0;
			foreach ( $blocks as $b ) {
				if ( $b['from'] && $b['from'] <= $d && $d <= $b['to'] ) {
					$no = (int) $b['no'];
					break;
				}
			}
			if ( ! $no ) {
				continue;
			}
			foreach ( array_keys( \OBC\Domain\Leerlijn\Trained::of_training( $r, $age ) ) as $c ) {
				$out[ $no . ':' . $c ] = ( $out[ $no . ':' . $c ] ?? 0 ) + 1;
			}
		}
		return $out;
	}

	/**
	 * PUT season-plan/team/{id}/evaluation {block, goal, ex?, form?, match?, more?, note?}: the trainer's evaluation of
	 * a learning goal in a block (planned or doorlopend there). Only the fields sent change; all empty removes the row.
	 */
	public function set_evaluation( int $tid, array $in ): array {
		$this->need_available();
		$t     = $this->team_for_write( $tid );
		$sid   = (int) $t['season_id'];
		$block = Input::int( $in, 'block' );
		$goal  = strtoupper( Input::str( $in, 'goal', 8 ) );
		$in_block = $block && array_filter( $this->goal_items( $sid, (int) $t['category_id'], false, true ), static fn( $g ) => $g['block'] === $block && $g['goal'] === $goal );
		if ( ! $in_block ) {
			throw ApiException::not_found();
		}
		$repo  = $this->ctx->repo( 'season_evals' );
		$where = [ 'season_id' => $sid, 'team_id' => $tid, 'block' => $block, 'goal_code' => $goal ];
		$row   = current( $repo->all( $where ) ) ?: null;
		$data  = [];
		foreach ( self::EVAL_FLAGS as $k => $col ) {
			$data[ $col ] = array_key_exists( $k, $in ) ? ( in_array( $in[ $k ], [ false, 0, '0', 'false', '', null ], true ) ? 0 : 1 ) : (int) ( $row[ $col ] ?? 0 );
		}
		$data['note'] = array_key_exists( 'note', $in ) ? Input::text( $in, 'note', 400 ) : (string) ( $row['note'] ?? '' );
		$empty = ! array_filter( array_intersect_key( $data, array_flip( self::EVAL_FLAGS ) ) ) && '' === trim( $data['note'] );
		if ( $row && $empty ) {
			$repo->delete( (int) $row['id'] );
		} elseif ( $row ) {
			$repo->update( (int) $row['id'], $data + [ 'updated_by' => $this->ctx->user ?: null ] );
		} elseif ( ! $empty ) {
			$repo->insert( $where + $data + [ 'updated_by' => $this->ctx->user ?: null ] );
		}
		return $this->team( [ 'season_id' => $sid, 'team_id' => $tid ] );
	}

	/**
	 * POST season-plan/team/{id}/herhaling {block, goal}: the goal needs extra time, so it comes back as Herhaling in
	 * the next block of the planning of the team's age category (added, or a plain goal there gets the role).
	 */
	public function repeat_next( int $tid, array $in ): array {
		$this->need_available();
		$this->need_edit();
		$t     = $this->ctx->repo( 'teams' )->get( $tid );
		$s     = SeasonService::assert_writable( $this->ctx, (int) $t['season_id'] );
		$sid   = (int) $s['id'];
		$cid   = (int) $t['category_id'];
		$block = $this->block_no( $s, Input::int( $in, 'block' ) );
		$goal  = strtoupper( Input::str( $in, 'goal', 8 ) );
		if ( $block >= (int) $this->settings( $s )['blocks'] ) {
			throw ApiException::invalid( 'last_block', __( 'Dit is het laatste blok van het seizoen.', 'online-basketball-coach' ) );
		}
		if ( ! $cid || ! isset( \OBC\Domain\Leerlijn\Leerlijn::goals()[ $goal ] ) ) {
			throw ApiException::not_found();
		}
		$repo = $this->ctx->repo( 'season_goals' );
		$row  = current( $repo->all( [ 'season_id' => $sid, 'category_id' => $cid, 'block' => $block + 1, 'goal_code' => $goal ] ) ) ?: null;
		if ( ! $row ) {
			$sort = count( $repo->all( [ 'season_id' => $sid, 'category_id' => $cid, 'block' => $block + 1 ] ) ) + 1;
			$id   = $repo->insert( [ 'season_id' => $sid, 'category_id' => $cid, 'block' => $block + 1, 'goal_code' => $goal, 'sort' => $sort, 'role' => 'herhaling' ] );
		} elseif ( '' === self::role( $row ) ) {
			$id = (int) $row['id'];
			$repo->update( $id, [ 'role' => 'herhaling' ] );
		} else {
			$id = (int) $row['id'];
		}
		AuditLogger::log( $this->ctx->club, 'season_plan.goal_repeated', 'season_goal', $id, [ 'goal' => $goal, 'block' => $block + 1 ] );
		return $this->team( [ 'season_id' => $sid, 'team_id' => $tid ] );
	}

	/* ---------- handover (fase 9) ---------- */

	public const HANDOVER_MAX = 2000;

	/**
	 * The handover of a team: per pillar the learning goals of the season with how far the team got (from the block
	 * evaluation and the trainings), the goals that are still open, what is new in the next age, and the texts of the
	 * trainer. status: match (seen in a match), form, ex, treated (only trained), open, later (block not started); more: the last evaluation asked
	 * for extra time.
	 */
	public function handover_of( array $team, array $blocks ): array {
		$sid   = (int) $team['season_id'];
		$tid   = (int) $team['id'];
		$age   = $this->cat_age( (int) $team['category_id'] );
		$items = $this->goal_items( $sid, (int) $team['category_id'] );
		$ev    = $this->evals( $sid, $tid );
		$tr    = $this->treated( $sid, $tid, $age, $blocks );
		$today = current_time( 'Y-m-d' );
		$start = array_column( array_filter( $blocks, static fn( $b ) => $b['from'] && $b['from'] <= $today ), 'no' );
		$goals = [];
		foreach ( $items as $g ) {
			$c          = $g['goal'];
			$goals[ $c ] ??= [ 'goal' => $c, 'name' => $g['name'], 'theme' => $g['theme'], 'blocks' => [], 'treated' => 0, 'ex' => false, 'form' => false, 'match' => false, 'more' => false, 'notes' => [] ];
			$goals[ $c ]['blocks'][] = $g['block'];
		}
		$last = [];
		foreach ( $ev as $k => $e ) {
			[ $b, $c ] = explode( ':', $k, 2 );
			if ( ! isset( $goals[ $c ] ) ) {
				continue;
			}
			foreach ( [ 'ex', 'form', 'match' ] as $f ) {
				$goals[ $c ][ $f ] = $goals[ $c ][ $f ] || $e[ $f ];
			}
			if ( '' !== $e['note'] ) {
				$goals[ $c ]['notes'][] = $e['note'];
			}
			if ( (int) $b >= ( $last[ $c ] ?? 0 ) ) {
				$last[ $c ]            = (int) $b;
				$goals[ $c ]['more'] = $e['more'];
			}
		}
		foreach ( $tr as $k => $n ) {
			$c = explode( ':', $k, 2 )[1];
			if ( isset( $goals[ $c ] ) ) {
				$goals[ $c ]['treated'] += $n;
			}
		}
		$pillars = [];
		foreach ( \OBC\Domain\Leerlijn\Pillars::all() as $p ) {
			$pillars[ $p['key'] ] = $p + [ 'goals' => [] ];
		}
		$open = [];
		foreach ( $goals as $g ) {
			$g['status'] = $g['match'] ? 'match' : ( $g['form'] ? 'form' : ( $g['ex'] ? 'ex' : ( $g['treated'] ? 'treated' : 'open' ) ) );
			$g['blocks'] = array_values( array_unique( $g['blocks'] ) );
			$started     = (bool) array_intersect( $g['blocks'], $start );
			if ( ! $started && 'open' === $g['status'] ) {
				$g['status'] = 'later'; // its block has not started yet
			}
			if ( $started && ( $g['more'] || 'open' === $g['status'] ) ) {
				$open[] = [ 'goal' => $g['goal'], 'name' => $g['name'], 'more' => $g['more'], 'status' => $g['status'] ];
			}
			$pillars[ \OBC\Domain\Leerlijn\Pillars::of_theme( (string) $g['theme'] ) ]['goals'][] = $g;
		}
		// The next age of the leerlijn and the goals that start there (no phase in this age yet).
		$ages = \OBC\Domain\Leerlijn\Dataset::AGES;
		$i    = $age ? array_search( $age, $ages, true ) : false;
		$next = false !== $i && isset( $ages[ $i + 1 ] ) ? $ages[ $i + 1 ] : null;
		$new  = [];
		if ( $next ) {
			foreach ( \OBC\Domain\Leerlijn\Leerlijn::current()['data']['goals'] ?? [] as $g ) {
				if ( ! empty( $g['ages'][ $next ] ) && empty( $g['ages'][ $age ] ) ) {
					$new[] = [ 'goal' => $g['code'], 'name' => $g['name'], 'phase' => $g['ages'][ $next ] ];
				}
			}
		}
		$row = current( $this->ctx->repo( 'season_handovers' )->all( [ 'season_id' => $sid, 'team_id' => $tid ] ) ) ?: [];
		$u   = ! empty( $row['updated_by'] ) ? get_userdata( (int) $row['updated_by'] ) : null;
		return [
			'team'    => [ 'id' => $tid, 'name' => (string) $team['name'] ],
			'age'     => $age,
			'next'    => $next,
			'pillars' => array_values( $pillars ),
			'open'    => $open,
			'new'     => $new,
			'texts'   => [ 'mentaal' => (string) ( $row['mentaal'] ?? '' ), 'toegewijd' => (string) ( $row['toegewijd'] ?? '' ), 'note' => (string) ( $row['note'] ?? '' ) ],
			'by'      => $u ? $u->display_name : null,
			'at'      => $row['updated_at'] ?? null,
		];
	}

	/** GET season-plan/team/{id}/overdracht: the handover of one team (trainers of the team and the TC). */
	public function handover( int $tid ): array {
		$this->need_available();
		$t = $this->ctx->repo( 'teams' )->get( $tid );
		if ( ! $this->may_mark( $tid ) && ! $this->ctx->can( 'team.read' ) && ! $this->edits() ) {
			throw ApiException::forbidden();
		}
		$s = $this->season( (int) $t['season_id'] );
		[ , , $blocks ] = $this->frame( $s );
		return $this->handover_of( $t, $blocks ) + [ 'season' => SeasonService::present( $s ), 'can_edit' => $this->may_mark( $tid ) && 'closed' !== $s['status'] ];
	}

	/**
	 * GET season-plan/team/{id}/voorbeeldtraining {block?}: the example trainings of a block for this team (fase 7),
	 * one per training day in the schedule, as long as that session; about the goals of the block, accents first. Without a block: the current one (else the first with goals).
	 */
	public function example_training( int $tid, array $q ): array {
		$this->need_available();
		$t = $this->ctx->repo( 'teams' )->get( $tid );
		if ( ! $this->may_mark( $tid ) && ! $this->ctx->can( 'team.read' ) && ! $this->edits() ) {
			throw ApiException::forbidden();
		}
		$s   = $this->season( (int) $t['season_id'] );
		$sid = (int) $s['id'];
		$cid = (int) $t['category_id'];
		[ , , $blocks ] = $this->frame( $s );
		$goals = \OBC\Domain\Leerlijn\Leerlijn::enabled() && $cid ? $this->goal_items( $sid, $cid, true, true ) : [];
		$with  = array_values( array_unique( array_column( array_filter( $goals, static fn( $g ) => empty( $g['from'] ) ), 'block' ) ) );
		$today = current_time( 'Y-m-d' );
		$no    = Input::int( $q, 'block' );
		if ( ! $no ) {
			foreach ( $blocks as $b ) {
				if ( $b['from'] && $b['from'] <= $today && $today <= $b['to'] ) {
					$no = (int) $b['no'];
				}
			}
			$no = in_array( $no, $with, true ) ? $no : ( $with ? min( $with ) : 0 );
		}
		$block = current( array_filter( $blocks, static fn( $b ) => (int) $b['no'] === $no ) ) ?: null;
		$age   = $this->cat_age( $cid );
		$base  = [ 'team' => [ 'id' => $tid, 'name' => (string) $t['name'] ], 'block' => $block, 'blocks' => $with, 'age' => $age, 'can_take' => $this->may_mark( $tid ) && 'closed' !== $s['status'], 'trainings' => [] ];
		$mine  = array_values( array_filter( $goals, static fn( $g ) => (int) $g['block'] === $no ) );
		if ( ! $block || ! $mine ) {
			return $base;
		}

		$days = $this->team_days( $tid );

		$moments = \OBC\Domain\Leerlijn\Moments::per_block( (int) $this->ctx->club, $age, $goals )[ $no ] ?? null;
		$maker   = new ExampleTraining( $this->ctx );
		$start   = max( $today, (string) $block['from'] );
		foreach ( $days as $i => $d ) {
			$min = $d['from'] ? ExampleTraining::span( $d['from'], $d['to'] ) : 0;
			$tr  = $maker->build( $mine, $age, $cid, $min ?: ExampleTraining::default_minutes( $age ), $i, null, $moments );
			if ( $tr ) {
				$date = null;
				if ( $d['weekday'] ) { // the first date on this weekday from the start of the block (or today)
					$ts   = strtotime( $start . ' 12:00:00' );
					$date = gmdate( 'Y-m-d', $ts + ( ( $d['weekday'] - (int) gmdate( 'N', $ts ) + 7 ) % 7 ) * DAY_IN_SECONDS );
				}
				$base['trainings'][] = $d + [ 'day' => $i, 'date' => $date ] + $tr;
			}
		}
		return $base;
	}

	private function team_days( int $tid ): array {
		$days = [];
		$ses  = $this->ctx->repo( 'team_sessions' )->all( [ 'team_id' => $tid ] );
		usort( $ses, static fn( $a, $b ) => [ 'hall' === ( $a['schedule'] ?? '' ), (int) $a['weekday'], $a['start_time'] ] <=> [ 'hall' === ( $b['schedule'] ?? '' ), (int) $b['weekday'], $b['start_time'] ] );
		foreach ( $ses as $x ) {
			$days[ (int) $x['weekday'] ] ??= [ 'weekday' => (int) $x['weekday'], 'from' => substr( (string) $x['start_time'], 0, 5 ), 'to' => substr( (string) $x['end_time'], 0, 5 ) ];
		}
		ksort( $days );
		return array_slice( array_values( $days ), 0, 4 ) ?: [ [ 'weekday' => null, 'from' => null, 'to' => null ] ];
	}

	/**
	 * GET season-plan/weken/trainingen {team_id, week}: a ready training for every training day of the team in that
	 * week, made from the goals of the week (WeekPlan) in the phase of the week: exercises in aanleren, toepassen or
	 * verbeteren first; in terugblik the goals take turns. The game principle of the week gives the coaching cue of the
	 * game form and the question of the look back. With the training the team already has on that day, if any.
	 */
	public function week_trainings( array $q ): array {
		$this->need_available();
		$tid = Input::int( $q, 'team_id' );
		$t   = $this->ctx->repo( 'teams' )->get( $tid );
		if ( ! $this->may_mark( $tid ) && ! $this->ctx->can( 'team.read' ) && ! $this->edits() ) {
			throw ApiException::forbidden();
		}
		$s                        = $this->season( (int) $t['season_id'] );
		$sid                      = (int) $s['id'];
		$cid                      = (int) $t['category_id'];
		$mon                      = self::monday( (string) ( $q['week'] ?? current_time( 'Y-m-d' ) ) );
		[ $set, $weeks, $blocks ] = $this->frame( $s );
		$age                      = $cid ? $this->cat_age( $cid ) : null;
		$out                      = [ 'team' => [ 'id' => $tid, 'name' => (string) $t['name'] ], 'week' => $mon, 'stage' => null, 'can_take' => $this->may_mark( $tid ) && 'closed' !== $s['status'], 'trainings' => [] ];
		$at                       = current( array_filter( $weeks, static fn( $w ) => $w['monday'] === $mon ) );
		if ( ! $cid || ! \OBC\Domain\Leerlijn\Leerlijn::enabled() || ! $at || ! $at['block'] ) {
			return $out;
		}
		$no    = (int) $at['block'];
		$items = $this->goal_items( $sid, $cid, true, true );
		$over  = [];
		$pool  = [];
		$plan  = WeekPlan::build( (int) $this->ctx->club, $set, $weeks, [ $blocks[ $no - 1 ] ], $items, $age, $over, $pool );
		$week  = current( array_filter( $plan[0]['weeks'] ?? [], static fn( $w ) => $w['monday'] === $mon ) );
		if ( ! $week || ! $week['goals'] ) {
			return $out;
		}
		$stage        = $week['stage'];
		$out['stage'] = $stage;
		$out['n']     = $week['n'];
		// Goal items of the block.
		$known = $pool;
		foreach ( $items as $g ) {
			if ( (int) $g['block'] === $no ) {
				$known[ $g['goal'] ] = $g;
			}
		}
		$mine = array_values( array_filter( array_map( static fn( $c ) => $known[ $c ] ?? null, array_column( $week['goals'], 'goal' ) ) ) );
		$list = ExampleTraining::main_goals( $mine );
		if ( ! $list ) {
			$list = $mine;
			$mine = array_map( static fn( $g ) => [ 'from' => null ] + $g, $mine );
		}
		$codes = array_column( $list, 'goal' );
		$lead  = max( 0, (int) array_search( $week['lead'], $codes, true ) );

		// The phase of the week, where a goal has skills in it.
		$accent = [];
		if ( 'R' !== $stage ) {
			foreach ( $mine as $g ) {
				if ( in_array( $stage, array_column( $g['skills'] ?? [], 'phase' ), true ) ) {
					$accent[ $g['goal'] ] = $stage;
				}
			}
		}
		$p       = $week['principle'];
		$moments = $p && $p['question'] ? [ 'moments' => [ [ 'goals' => array_map( static fn( $c ) => [ 'goal' => $c ], $codes ), 'question' => $p['question'] ] ] ] : null;
		$cue     = $p && $p['rules'] ? sprintf( /* translators: 1: situation, 2: what to do */ __( 'Coach op: als %1$s, dan %2$s', 'online-basketball-coach' ), rtrim( self::lc( $p['rules'][0]['als'] ), '.' ), self::lc( $p['rules'][0]['dan'] ) ) : null;
		$label   = [ 'A' => __( 'Aanleren', 'online-basketball-coach' ), 'T' => __( 'Toepassen', 'online-basketball-coach' ), 'V' => __( 'Verbeteren', 'online-basketball-coach' ), 'R' => __( 'Terugblik', 'online-basketball-coach' ) ][ $stage ];

		$given = [];
		foreach ( $this->ctx->repo( 'trainings' )->all( [ 'team_id' => $tid, 'is_template' => 0 ] ) as $r ) {
			if ( $r['date'] && $r['date'] >= $mon && $r['date'] <= gmdate( 'Y-m-d', strtotime( $mon . ' 12:00:00' ) + 6 * DAY_IN_SECONDS ) ) {
				$given[ $r['date'] ][] = [ 'id' => (int) $r['id'], 'title' => (string) $r['title'], 'status' => 'given' === $r['status'] ? 'given' : 'planned' ];
			}
		}
		// Masterplan, basismodel: training 1 = leren en verbeteren, training 2 = toepassen en beslissen on the same
		// goal; training 3 and later = game forms on the other goals of the week.
		$days  = $this->team_days( $tid );
		$main_of = static fn( array $c, int $l, int $i ): string => $c[ ( $l + max( 0, $i - 1 ) ) % count( $c ) ];
		$kind_of = static fn( int $i ): string => 0 === $i ? 'learn' : 'apply';
		// How often each goal was the main goal in the earlier weeks of the block: later turns take other exercises.
		$turns = [];
		foreach ( $plan[0]['weeks'] as $w ) {
			if ( $w['monday'] >= $mon ) {
				break;
			}
			$c = array_column( ExampleTraining::main_goals( array_values( array_filter( array_map( static fn( $x ) => $known[ $x ] ?? null, array_column( $w['goals'], 'goal' ) ) ) ) ), 'goal' );
			$l = max( 0, (int) array_search( $w['lead'], $c, true ) );
			foreach ( array_keys( $days ) as $i ) {
				if ( $c ) {
					$k           = $kind_of( $i ) . ':' . $main_of( $c, $l, $i );
					$turns[ $k ] = ( $turns[ $k ] ?? 0 ) + 1;
				}
			}
		}
		$maker = new ExampleTraining( $this->ctx );
		$used  = []; // exercises of the earlier trainings of the week, those of the practice block first
		foreach ( $days as $i => $d ) {
			$min  = $d['from'] ? ExampleTraining::span( $d['from'], $d['to'] ) : 0;
			$main = $main_of( $codes, $lead, $i );
			$kind = $kind_of( $i );
			$turn = $turns[ $kind . ':' . $main ] ?? 0;
			$mins = $min ?: ExampleTraining::default_minutes( $age );
			$tr   = 'learn' === $kind
				? $maker->build( $mine, $age, $cid, $mins, $i, $main, $moments, $accent, $turn )
				: $maker->apply( $mine, $age, $cid, $mins, $main, $moments, $turn, $used, 1 === $i );
			if ( ! $tr ) {
				continue;
			}
			$at = array_flip( array_column( $tr['blocks'], 'key' ) );
			$by = 'learn' === $kind ? array_values( array_unique( array_merge( [ $at['practice'] ?? 0 ], array_keys( $tr['blocks'] ) ) ) ) : array_keys( $tr['blocks'] );
			foreach ( $by as $bi ) {
				foreach ( $tr['blocks'][ $bi ]['items'] ?? [] as $it ) {
					if ( $it['exercise_id'] && ! in_array( (int) $it['exercise_id'], $used, true ) ) {
						$used[] = (int) $it['exercise_id'];
					}
				}
			}
			if ( 'learn' === $kind && $cue && isset( $at['close'], $tr['blocks'][ $at['close'] ]['items'][0] ) ) {
				$tr['blocks'][ $at['close'] ]['items'][0]['note'] = mb_substr( $cue, 0, 250 );
			}
			$tr['kind'] = [
				'n'     => count( $days ) > 1 ? $i + 1 : 0,
				'type'  => $kind,
				'label' => 'learn' === $kind ? __( 'Leren en verbeteren', 'online-basketball-coach' ) : ( 1 === $i ? __( 'Toepassen en beslissen', 'online-basketball-coach' ) : __( 'Spelvormen', 'online-basketball-coach' ) ),
			];
			// Calendar week with its ISO year, e.g. "52-2026".
			$wk          = gmdate( 'W-o', strtotime( $mon . ' 12:00:00' ) );
			$tr['title'] = mb_substr(
				count( $days ) > 1
					/* translators: 1: calendar week and year (52-2026), 2: phase of the week, 3: number of the training, 4: learning goal */
					? sprintf( __( 'Week %1$s · %2$s · Training %3$d: %4$s', 'online-basketball-coach' ), $wk, $label, $i + 1, $tr['goal']['name'] )
					/* translators: 1: calendar week and year (52-2026), 2: phase of the week, 3: learning goal */
					: sprintf( __( 'Week %1$s · %2$s: %3$s', 'online-basketball-coach' ), $wk, $label, $tr['goal']['name'] ),
				0,
				160
			);
			$date        = $d['weekday'] ? gmdate( 'Y-m-d', strtotime( $mon . ' 12:00:00' ) + ( $d['weekday'] - 1 ) * DAY_IN_SECONDS ) : null;
			$out['trainings'][] = $d + [ 'day' => $i, 'date' => $date, 'existing' => $date ? ( $given[ $date ] ?? [] ) : [] ] + $tr;
		}
		$out['trainings'] = self::parts( $out['trainings'], $maker );
		return $out;
	}

	/**
	 * An exercise in more than one training of the week is split in parts: part 1 (learning it) in the first
	 * training, part 2 (applying it) in the next. Each item gets `part` {n, of, text, note}; the note starts with
	 * the part, so it goes along when the training is taken over.
	 */
	private static function parts( array $trainings, ExampleTraining $maker ): array {
		$count = [];
		foreach ( $trainings as $t ) {
			foreach ( $t['blocks'] as $b ) {
				foreach ( $b['items'] as $it ) {
					if ( $it['exercise_id'] ) {
						$count[ (int) $it['exercise_id'] ] = ( $count[ (int) $it['exercise_id'] ] ?? 0 ) + 1;
					}
				}
			}
		}
		$seen = [];
		foreach ( $trainings as &$t ) {
			foreach ( $t['blocks'] as &$b ) {
				foreach ( $b['items'] as &$it ) {
					$id = (int) $it['exercise_id'];
					if ( ! $id || ( $count[ $id ] ?? 0 ) < 2 ) {
						continue;
					}
					$n    = $seen[ $id ] = ( $seen[ $id ] ?? 0 ) + 1;
					$text = $maker->part( $id, $n, $count[ $id ] );
					$note = (string) ( $it['note'] ?? '' );
					$it['part'] = [ 'n' => $n, 'of' => $count[ $id ], 'text' => $text, 'note' => $note ];
					/* translators: 1: number of the part, 2: number of parts, 3: what the part asks */
					$it['note'] = mb_substr( sprintf( __( 'Deel %1$d van %2$d · %3$s', 'online-basketball-coach' ), $n, $count[ $id ], $text ) . ( '' !== $note ? ' · ' . $note : '' ), 0, 500 );
				}
				unset( $it );
			}
			unset( $b );
		}
		unset( $t );
		return $trainings;
	}

	/**
	 * GET season-plan/weken?season_id=&category_id=: the week plan of an age category (WeekPlan). Without a category the
	 * category of the user's own team, else the first with teams.
	 */
	public function week_plan( array $q ): array {
		$this->need_available();
		$this->need_read();
		$s                        = $this->season( Input::int( $q, 'season_id' ) );
		$sid                      = (int) $s['id'];
		[ $set, $weeks, $blocks ] = $this->frame( $s );
		$cats = [];
		$with = [];
		foreach ( $this->ctx->repo( 'teams' )->all( [ 'season_id' => $sid ] ) as $t ) {
			if ( $t['category_id'] && 'archived' !== ( $t['status'] ?? '' ) ) {
				$with[ (int) $t['category_id'] ] = true;
			}
		}
		foreach ( PlanService::categories_for( $this->ctx ) as $c ) {
			if ( self::lrn_age( (string) ( $c['code'] ?? '' ) ) ) {
				$cats[] = [ 'id' => (int) $c['id'], 'name' => $c['name'], 'code' => (string) ( $c['code'] ?? '' ), 'teams' => ! empty( $with[ (int) $c['id'] ] ) ];
			}
		}
		$ids = array_column( $cats, 'id' );
		$cid = Input::int( $q, 'category_id' );
		if ( ! in_array( $cid, $ids, true ) ) {
			$cid  = 0;
			$mine = array_values( array_filter( $this->visible_teams( $sid ), static fn( $t ) => $t['_mine'] && in_array( (int) $t['category_id'], $ids, true ) ) );
			$cid  = $mine ? (int) $mine[0]['category_id'] : (int) ( ( array_values( array_filter( $cats, static fn( $c ) => $c['teams'] ) )[0] ?? $cats[0] ?? [ 'id' => 0 ] )['id'] );
		}
		$age = $cid ? $this->cat_age( $cid ) : null;
		return [
			'season'      => SeasonService::present( $s ),
			'categories'  => $cats,
			'category_id' => $cid ?: null,
			'age'         => $age,
			'today'       => self::monday( current_time( 'Y-m-d' ) ),
			// Weeks without training (holidays): the week plan shows them as such, also when it is this week.
			'skip'        => array_values( array_column( array_filter( $weeks, static fn( $w ) => $w['skip'] ), 'monday' ) ),
			'can_edit'    => false,
			'teams'       => array_map( static fn( $t ) => [ 'id' => (int) $t['id'], 'name' => (string) $t['name'], 'mine' => (bool) $t['_mine'] ], array_values( array_filter( $this->visible_teams( $sid ), static fn( $t ) => (int) $t['category_id'] === $cid ) ) ),
			'mine'        => array_values( array_unique( array_map( static fn( $t ) => (int) $t['category_id'], array_filter( $this->visible_teams( $sid ), static fn( $t ) => $t['_mine'] && in_array( (int) $t['category_id'], $ids, true ) ) ) ) ),
			'blocks'      => $cid && \OBC\Domain\Leerlijn\Leerlijn::enabled() ? WeekPlan::build( (int) $this->ctx->club, $set, $weeks, $blocks, $this->goal_items( $sid, $cid, true, true ), $age ) : [],
			'pick'        => null,
		];
	}

	private static function lc( string $t ): string {
		return preg_match( '/^\p{Lu}\p{Ll}*(?:\s|$)/u', $t ) ? mb_strtolower( mb_substr( $t, 0, 1 ) ) . mb_substr( $t, 1 ) : $t;
	}

	/** PUT season-plan/team/{id}/overdracht {mentaal?, toegewijd?, note?}: the texts of the trainer. */
	public function set_handover( int $tid, array $in ): array {
		$this->need_available();
		$t    = $this->team_for_write( $tid );
		$repo = $this->ctx->repo( 'season_handovers' );
		$row  = current( $repo->all( [ 'season_id' => (int) $t['season_id'], 'team_id' => $tid ] ) ) ?: null;
		$data = [];
		foreach ( [ 'mentaal', 'toegewijd', 'note' ] as $k ) {
			$data[ $k ] = array_key_exists( $k, $in ) ? Input::text( $in, $k, self::HANDOVER_MAX ) : (string) ( $row[ $k ] ?? '' );
		}
		$data['updated_by'] = $this->ctx->user ?: null;
		if ( $row ) {
			$repo->update( (int) $row['id'], $data );
		} else {
			$repo->insert( [ 'season_id' => (int) $t['season_id'], 'team_id' => $tid ] + $data );
		}
		return $this->handover( $tid );
	}

	private function team_for_write( int $tid ): array {
		$t = $this->ctx->repo( 'teams' )->get( $tid );
		if ( ! $this->may_mark( $tid ) ) {
			throw ApiException::forbidden();
		}
		SeasonService::assert_writable( $this->ctx, (int) $t['season_id'] );
		return $t;
	}

	public function mark( int $tid, array $in ): array {
		$this->need_available();
		$t  = $this->team_for_write( $tid );
		$it = $this->ctx->repo( 'season_skills' )->get( Input::int( $in, 'item_id' ) );
		if ( (int) $it['season_id'] !== (int) $t['season_id'] || (int) $it['category_id'] !== (int) $t['category_id'] ) {
			throw ApiException::not_found();
		}
		$repo = $this->ctx->repo( 'season_marks' );
		$repo->delete_where( [ 'team_id' => $tid, 'season_skill_id' => (int) $it['id'] ] );
		if ( ! in_array( $in['done'] ?? true, [ false, 0, '0', 'false' ], true ) ) {
			$repo->insert( [ 'team_id' => $tid, 'season_skill_id' => (int) $it['id'], 'done_at' => Db::now(), 'done_by' => $this->ctx->user ] );
		}
		return $this->team( [ 'season_id' => (int) $t['season_id'], 'team_id' => $tid ] );
	}

	public function note( int $tid, array $in ): array {
		$this->need_available();
		$t    = $this->team_for_write( $tid );
		$s    = $this->ctx->repo( 'seasons' )->get( (int) $t['season_id'] );
		$week = Input::date( $in, 'week' );
		if ( ! $week || $week < self::monday( (string) $s['start_at'] ) || $week > substr( (string) $s['end_at'], 0, 10 ) ) {
			throw ApiException::invalid( 'invalid_date', __( 'Deze week valt buiten het seizoen.', 'online-basketball-coach' ) );
		}
		$week = self::monday( $week );
		$text = Input::text( $in, 'note', 4000 );
		$repo = $this->ctx->repo( 'season_notes' );
		$row  = $repo->first( [ 'team_id' => $tid, 'week' => $week ] );
		if ( '' === trim( $text ) ) {
			if ( $row ) {
				$repo->delete( (int) $row['id'] );
			}
		} elseif ( $row ) {
			$repo->update( (int) $row['id'], [ 'note' => $text, 'updated_by' => $this->ctx->user ] );
		} else {
			$repo->insert( [ 'team_id' => $tid, 'week' => $week, 'note' => $text, 'updated_by' => $this->ctx->user ] );
		}
		return $this->team( [ 'season_id' => (int) $t['season_id'], 'team_id' => $tid ], [ 'saved' => $week ] );
	}

	/**
	 * The week of a date for one team: week, block (a holiday week or a week after the last block shows the nearest
	 * block) and the skills planned in that block with the team's ticks. Null without season planning or outside the season.
	 */
	public function week_for( array $team, string $date ): ?array {
		if ( ! self::available( $this->ctx ) || ! $team['category_id'] ) {
			return null;
		}
		$s = $this->ctx->repo( 'seasons' )->find( (int) $team['season_id'] );
		if ( ! $s ) {
			return null;
		}
		[ $set, $weeks, $blocks ] = $this->frame( $s );
		$mon                  = self::monday( $date );
		$idx                  = null;
		foreach ( $weeks as $i => $w ) {
			if ( $w['monday'] === $mon ) {
				$idx = $i;
				break;
			}
		}
		if ( null === $idx ) {
			return null;
		}
		$no = $weeks[ $idx ]['block'];
		foreach ( $no ? [] : array_merge( array_slice( $weeks, $idx ), array_reverse( array_slice( $weeks, 0, $idx ) ) ) as $x ) {
			if ( $x['block'] ) {
				$no = $x['block'];
				break;
			}
		}
		$marks = [];
		foreach ( $this->ctx->repo( 'season_marks' )->all( [ 'team_id' => (int) $team['id'] ] ) as $m ) {
			$marks[ (int) $m['season_skill_id'] ] = $m['done_at'];
		}
		$items = [];
		foreach ( $no ? $this->items( (int) $s['id'], (int) $team['category_id'] ) : [] as $it ) {
			if ( $it['block'] === $no ) {
				$items[] = $it + [ 'done' => $marks[ $it['id'] ] ?? null ];
			}
		}
		$age  = self::lrn_age( (string) ( $this->ctx->repo( 'categories' )->find( (int) $team['category_id'] )['code'] ?? '' ) );
		$plan = null;
		if ( $no && \OBC\Domain\Leerlijn\Leerlijn::enabled() && $weeks[ $idx ]['block'] ) {
			foreach ( WeekPlan::build( (int) $this->ctx->club, $set, $weeks, [ $blocks[ $no - 1 ] ], $this->goal_items( (int) $s['id'], (int) $team['category_id'], true, true ), $age ) as $b ) {
				foreach ( $b['weeks'] as $x ) {
					if ( $x['monday'] === $mon ) {
						$plan = [ 'stage' => $x['stage'], 'lead' => $x['lead'], 'of' => count( $b['weeks'] ) ];
					}
				}
			}
		}
		return [ 'week' => $weeks[ $idx ], 'block' => $no ? ( $blocks[ $no - 1 ] ?? null ) : null, 'items' => $items, 'goals' => $this->week_goals( $team, (int) $s['id'], (int) $no ), 'age' => $age, 'plan' => $plan ];
	}

	/* ---------- what a team has trained (leerlijn) ---------- */

	/** Given trainings of a season (no templates), by team id. */
	private function given_by_team( int $sid, ?int $tid = null ): array {
		$out = [];
		foreach ( $this->ctx->repo( 'trainings' )->all( [ 'season_id' => $sid, 'status' => 'given', 'is_template' => 0 ] + ( $tid ? [ 'team_id' => $tid ] : [] ), [ 'orderby' => 'date', 'order' => 'ASC' ] ) as $r ) {
			if ( $r['team_id'] && $r['date'] ) {
				$out[ (int) $r['team_id'] ][] = $r;
			}
		}
		return $out;
	}

	/** First block a goal is planned in for a category: [code => block]. */
	private function planned_blocks( int $sid, int $cid ): array {
		$out = [];
		foreach ( $this->ctx->repo( 'season_goals' )->all( [ 'season_id' => $sid, 'category_id' => $cid ] ) as $r ) {
			$c         = (string) $r['goal_code'];
			$out[ $c ] = isset( $out[ $c ] ) ? min( $out[ $c ], (int) $r['block'] ) : (int) $r['block'];
		}
		return $out;
	}

	/**
	 * GET season-plan/trained?season_id=&team_id=: per learning goal of the team's age (and any goal planned or trained)
	 * the planned block and every given training that covered it, with the parts. The client works out the status.
	 */
	public function trained( array $q ): array {
		$this->need_available();
		if ( ! \OBC\Domain\Leerlijn\Leerlijn::enabled() ) {
			throw ApiException::not_found();
		}
		$s     = $this->season( Input::int( $q, 'season_id' ) );
		$sid   = (int) $s['id'];
		$teams = $this->visible_teams( $sid );
		[ , $weeks, $blocks ] = $this->frame( $s );
		$cur   = \OBC\Domain\Leerlijn\Leerlijn::current();
		$base  = [
			'season'   => SeasonService::present( $s ),
			'weeks'    => $weeks,
			'blocks'   => $blocks,
			'today'    => self::monday( current_time( 'Y-m-d' ) ),
			'themes'   => array_map( static fn( $t ) => [ 'code' => $t['code'], 'name' => $t['name'] ], $cur['data']['themes'] ),
			'teams'    => array_map( static fn( $t ) => [ 'id' => (int) $t['id'], 'name' => $t['name'], 'mine' => (bool) $t['_mine'] ], $teams ),
			'can_club' => $this->edits(),
		];
		if ( ! $teams ) {
			return $base + [ 'team' => null, 'age' => null, 'goals' => [], 'given' => 0 ];
		}
		$want  = Input::int( $q, 'team_id' );
		$mine  = array_values( array_filter( $teams, static fn( $t ) => $t['_mine'] ) );
		$team  = current( array_filter( $teams, static fn( $t ) => (int) $t['id'] === $want ) ) ?: ( $mine[0] ?? $teams[0] );
		$tid   = (int) $team['id'];
		$cid   = (int) $team['category_id'];
		$cat   = $this->ctx->repo( 'categories' )->find( $cid );
		$age   = $this->cat_age( $cid );
		$plan  = $this->planned_blocks( $sid, $cid );
		$given = $this->given_by_team( $sid, $tid )[ $tid ] ?? [];
		$sess  = [];
		$sk_n  = [];
		foreach ( $given as $r ) {
			[ $of, $sk ] = \OBC\Domain\Leerlijn\Trained::of_training_with_skills( $r, $age, (int) $this->ctx->club );
			foreach ( $of as $c => $x ) {
				$sess[ $c ][] = [ 'date' => $r['date'], 'training_id' => (int) $r['id'], 'title' => (string) $r['title'], 'parts' => $x['parts'], 'manual' => $x['manual'] ];
			}
			foreach ( array_keys( $sk ) as $sc ) {
				$sk_n[ $sc ] = [ 'n' => ( $sk_n[ $sc ]['n'] ?? 0 ) + 1, 'last' => $r['date'] ];
			}
		}
		// How far each goal is: its skills at this age, with how often and when last trained.
		$by_goal = [];
		foreach ( $age ? \OBC\Domain\Leerlijn\Leerlijn::skills_for( (int) $this->ctx->club ) : [] as $sc => $k ) {
			$ph = $k['ages'][ $age ] ?? null;
			if ( $ph ) {
				$by_goal[ $k['goal'] ][] = [ 'code' => (string) $sc, 'name' => (string) $k['name'], 'phase' => $ph, 'n' => $sk_n[ $sc ]['n'] ?? 0, 'last' => $sk_n[ $sc ]['last'] ?? null ];
			}
		}
		$goals = [];
		foreach ( $cur['data']['goals'] as $g ) {
			$c  = $g['code'];
			$ph = $age ? ( $g['ages'][ $age ] ?? null ) : null;
			if ( ! $ph && ! isset( $plan[ $c ] ) && ! isset( $sess[ $c ] ) ) {
				continue;
			}
			$goals[] = [ 'goal' => $c, 'name' => $g['name'], 'theme' => $g['theme'], 'phase' => $ph, 'block' => $plan[ $c ] ?? null, 'sessions' => $sess[ $c ] ?? [], 'skills' => $by_goal[ $c ] ?? [] ];
		}
		return $base + [
			'team'  => [ 'id' => $tid, 'name' => $team['name'], 'category' => $cat ? $cat['name'] : null ],
			'age'   => $age,
			'goals' => $goals,
			'given' => count( $given ),
		];
	}

	/**
	 * GET season-plan/trained/club?season_id= (technical committee): per team with an age, the goals planned in the
	 * blocks that have started and how many of them were trained, in total and per theme.
	 */
	public function trained_club( array $q ): array {
		$this->need_available();
		$this->need_edit();
		if ( ! \OBC\Domain\Leerlijn\Leerlijn::enabled() ) {
			throw ApiException::not_found();
		}
		$s     = $this->season( Input::int( $q, 'season_id' ) );
		$sid   = (int) $s['id'];
		[ , , $blocks ] = $this->frame( $s );
		$today   = current_time( 'Y-m-d' );
		$started = array_column( array_filter( $blocks, static fn( $b ) => $b['from'] && $b['from'] <= $today ), 'no' );
		$cur     = \OBC\Domain\Leerlijn\Leerlijn::current();
		$gtheme  = array_column( $cur['data']['goals'], 'theme', 'code' );
		$given   = $this->given_by_team( $sid );
		$plans   = [];
		$out     = [];
		foreach ( $this->visible_teams( $sid ) as $t ) {
			$tid = (int) $t['id'];
			$cid = (int) $t['category_id'];
			$age = $this->cat_age( $cid );
			if ( ! $age ) {
				continue;
			}
			$plans[ $cid ] ??= $this->planned_blocks( $sid, $cid );
			$done = [];
			foreach ( $given[ $tid ] ?? [] as $r ) {
				$done += array_fill_keys( array_keys( \OBC\Domain\Leerlijn\Trained::of_training( $r, $age ) ), true );
			}
			$themes = [];
			$pl     = 0;
			$tr     = 0;
			foreach ( $plans[ $cid ] as $c => $b ) {
				if ( ! in_array( $b, $started, true ) || ! isset( $gtheme[ $c ] ) ) {
					continue;
				}
				$th              = $gtheme[ $c ];
				$themes[ $th ] ??= [ 0, 0 ];
				++$themes[ $th ][0];
				++$pl;
				if ( isset( $done[ $c ] ) ) {
					++$themes[ $th ][1];
					++$tr;
				}
			}
			$cat   = $this->ctx->repo( 'categories' )->find( $cid );
			$out[] = [ 'id' => $tid, 'name' => $t['name'], 'category' => $cat ? $cat['name'] : null, 'age' => $age, 'given' => count( $given[ $tid ] ?? [] ), 'planned' => $pl, 'trained' => $tr, 'themes' => (object) $themes, 'any_plan' => (bool) $plans[ $cid ] ];
		}
		return [
			'season' => SeasonService::present( $s ),
			'blocks' => $started,
			'themes' => array_map( static fn( $t ) => [ 'code' => $t['code'], 'name' => $t['name'] ], $cur['data']['themes'] ),
			'teams'  => $out,
		];
	}

	/* ---------- learning goals of the leerlijn on the board ---------- */

	/** Age of the leerlijn for a category code (U22 and seniors follow U20); null for other categories. */
	public static function lrn_age( string $code ): ?string {
		$c = strtoupper( $code );
		return in_array( $c, \OBC\Domain\Leerlijn\Dataset::AGES, true ) ? $c : ( in_array( $c, [ 'U22', 'SE', 'SEN' ], true ) ? 'U20' : null );
	}

	private function cat_age( int $cid ): ?string {
		if ( ! $cid ) {
			return null;
		}
		$c = $this->ctx->repo( 'categories' )->find( $cid );
		return $c ? self::lrn_age( (string) $c['code'] ) : null;
	}

	/** Goals planned for a category: [id, block, sort, goal, name, theme, phase]. */
	public function goal_items( int $sid, int $cid, bool $skills = false, bool $carry = false ): array {
		$age   = $this->cat_age( $cid );
		$goals = \OBC\Domain\Leerlijn\Leerlijn::goals();
		$under = [];
		if ( $skills && $age ) {
			foreach ( \OBC\Domain\Leerlijn\Leerlijn::skills_for( (int) $this->ctx->club ) as $k ) {
				if ( ! empty( $k['ages'][ $age ] ) ) {
					$under[ $k['goal'] ][] = [ 'code' => $k['code'], 'name' => $k['name'], 'phase' => $k['ages'][ $age ], 'desc' => (string) ( $k['desc'] ?? '' ), 'teach' => (string) ( $k['teach'] ?? '' ) ];
				}
			}
		}
		$out = [];
		foreach ( $this->ctx->repo( 'season_goals' )->all( [ 'season_id' => $sid, 'category_id' => $cid ] ) as $r ) {
			$g = $goals[ $r['goal_code'] ] ?? null;
			if ( $g ) {
				$out[] = [ 'id' => (int) $r['id'], 'block' => (int) $r['block'], 'sort' => (int) $r['sort'], 'goal' => $g['code'], 'name' => $g['name'], 'theme' => $g['theme'], 'phase' => $age ? ( $g['ages'][ $age ] ?? null ) : null, 'role' => self::role( $r ), 'desc' => (string) ( $g['desc'] ?? '' ), 'look' => (string) ( $g['look'] ?? '' ) ] + ( $skills ? [ 'skills' => $under[ $g['code'] ] ?? [] ] : [] );
			}
		}
		if ( $carry ) {
			$season = $this->ctx->repo( 'seasons' )->find( $sid );
			$out    = array_merge( $out, self::carried( $out, $season ? (int) $this->settings( $season )['blocks'] : self::BLOCKS ) );
		}
		usort( $out, static fn( $a, $b ) => [ $a['block'], ! empty( $a['from'] ), $a['sort'], $a['id'] ] <=> [ $b['block'], ! empty( $b['from'] ), $b['sort'], $b['id'] ] );
		return $out;
	}

	/** The role of a planned goal row (accent, doorlopend, herhaling or ''). */
	public static function role( array $r ): string {
		$role = (string) ( $r['role'] ?? '' );
		return in_array( $role, self::GOAL_ROLES, true ) ? $role : '';
	}

	/**
	 * A doorlopend goal comes back in every later block of the season: one entry per later block where the goal is not
	 * planned itself, with id 0 and "from" (the block it is doorlopend from). These are not rows of the planning.
	 */
	public static function carried( array $items, int $blocks ): array {
		$from = [];
		$here = [];
		foreach ( $items as $it ) {
			$here[ $it['block'] . ':' . $it['goal'] ] = true;
			if ( 'doorlopend' === $it['role'] && ( ! isset( $from[ $it['goal'] ] ) || $it['block'] < $from[ $it['goal'] ]['block'] ) ) {
				$from[ $it['goal'] ] = $it;
			}
		}
		$out = [];
		foreach ( $from as $code => $it ) {
			for ( $b = $it['block'] + 1; $b <= $blocks; $b++ ) {
				if ( ! isset( $here[ $b . ':' . $code ] ) ) {
					$out[] = [ 'id' => 0, 'block' => $b, 'sort' => $it['sort'], 'role' => 'doorlopend', 'from' => $it['block'] ] + array_diff_key( $it, [ 'id' => 0, 'block' => 0, 'sort' => 0, 'role' => 0 ] );
				}
			}
		}
		return $out;
	}

	private function goal_board( int $sid, int $cid, array $cats ): array {
		$cur   = \OBC\Domain\Leerlijn\Leerlijn::current();
		$age   = $this->cat_age( $cid );
		$lib   = [];
		$mix   = [];
		foreach ( \OBC\Domain\Leerlijn\Leerlijn::skills_for( (int) $this->ctx->club ) as $k ) {
			$p = $age ? ( $k['ages'][ $age ] ?? null ) : null;
			if ( $p ) {
				$mix[ $k['goal'] ] ??= [ 'A' => 0, 'T' => 0, 'V' => 0 ];
				$mix[ $k['goal'] ][ $p ] = ( $mix[ $k['goal'] ][ $p ] ?? 0 ) + 1;
			}
		}
		foreach ( $cur['data']['goals'] as $g ) {
			if ( $age && ! empty( $g['ages'][ $age ] ) ) {
				// mix: how many of the goal's skills are in each phase at this age.
				$lib[] = [ 'goal' => $g['code'], 'name' => $g['name'], 'theme' => $g['theme'], 'phase' => $g['ages'][ $age ], 'mix' => $mix[ $g['code'] ] ?? null ];
			}
		}
		return [
			'leerlijn' => true,
			'age'      => $age,
			'themes'   => array_map( static fn( $t ) => [ 'code' => $t['code'], 'name' => $t['name'] ], $cur['data']['themes'] ),
			'goals'    => $cid ? $this->goal_items( $sid, $cid, true ) : [],
			'carried'  => $cid ? array_values( array_filter( $this->goal_items( $sid, $cid, false, true ), static fn( $g ) => ! empty( $g['from'] ) ) ) : [],
			'goal_lib' => $lib,
		];
	}

	public function add_goal( array $in ): array {
		$this->need_available();
		$this->need_edit();
		$s     = SeasonService::assert_writable( $this->ctx, Input::int( $in, 'season_id' ) );
		$cat   = (int) $this->ctx->repo( 'categories' )->get( Input::int( $in, 'category_id' ) )['id'];
		$code  = strtoupper( Input::str( $in, 'goal', 8 ) );
		$goals = \OBC\Domain\Leerlijn\Leerlijn::goals();
		if ( ! isset( $goals[ $code ] ) ) {
			throw ApiException::not_found();
		}
		$block = $this->block_no( $s, Input::int( $in, 'block' ) );
		$repo  = $this->ctx->repo( 'season_goals' );
		if ( $repo->count( [ 'season_id' => (int) $s['id'], 'category_id' => $cat, 'block' => $block, 'goal_code' => $code ] ) ) {
			/* translators: 1: goal, 2: block */
			throw ApiException::conflict( 'exists', sprintf( __( '%1$s staat al in blok %2$d.', 'online-basketball-coach' ), $goals[ $code ]['name'], $block ) );
		}
		$sort = count( $repo->all( [ 'season_id' => (int) $s['id'], 'category_id' => $cat, 'block' => $block ] ) ) + 1;
		$role = Input::enum( $in, 'role', self::GOAL_ROLES ) ?? '';
		$id   = $repo->insert( [ 'season_id' => (int) $s['id'], 'category_id' => $cat, 'block' => $block, 'goal_code' => $code, 'sort' => $sort, 'role' => $role ] );
		AuditLogger::log( $this->ctx->club, 'season_plan.goal_added', 'season_goal', $id, [ 'goal' => $code, 'block' => $block ] );
		return $this->overview( [ 'season_id' => (int) $s['id'], 'category_id' => $cat ] );
	}

	public function move_goal( int $id, array $in ): array {
		$this->need_available();
		$this->need_edit();
		$repo  = $this->ctx->repo( 'season_goals' );
		$it    = $repo->get( $id );
		$s     = SeasonService::assert_writable( $this->ctx, (int) $it['season_id'] );
		if ( array_key_exists( 'role', $in ) ) { // accent, doorlopend, herhaling or '' (a goal of the block)
			$role = '' === (string) $in['role'] || null === $in['role'] ? '' : Input::enum( $in, 'role', self::GOAL_ROLES );
			if ( null === $role ) {
				throw ApiException::invalid( 'invalid_role', __( 'Kies Accent, Doorlopend of Herhaling.', 'online-basketball-coach' ) );
			}
			$repo->update( $id, [ 'role' => $role ] );
			if ( ! array_key_exists( 'block', $in ) && ! array_key_exists( 'position', $in ) ) {
				return $this->overview( [ 'season_id' => (int) $it['season_id'], 'category_id' => (int) $it['category_id'] ] );
			}
		}
		$block = array_key_exists( 'block', $in ) ? $this->block_no( $s, Input::int( $in, 'block' ) ) : (int) $it['block'];
		$where = [ 'season_id' => (int) $it['season_id'], 'category_id' => (int) $it['category_id'], 'block' => $block ];
		if ( $block !== (int) $it['block'] && $repo->count( $where + [ 'goal_code' => $it['goal_code'] ] ) ) {
			throw ApiException::conflict( 'exists', __( 'Dit leerdoel staat al in dat blok.', 'online-basketball-coach' ) );
		}
		$list = array_values( array_filter( $repo->all( $where ), static fn( $r ) => (int) $r['id'] !== $id ) );
		usort( $list, static fn( $a, $b ) => [ (int) $a['sort'], (int) $a['id'] ] <=> [ (int) $b['sort'], (int) $b['id'] ] );
		$pos = array_key_exists( 'position', $in ) ? max( 0, min( count( $list ), Input::int( $in, 'position' ) ) ) : count( $list );
		array_splice( $list, $pos, 0, [ $it ] );
		Db::transaction(
			function () use ( $repo, $list, $id, $block ) {
				foreach ( $list as $n => $r ) {
					$repo->update( (int) $r['id'], (int) $r['id'] === $id ? [ 'block' => $block, 'sort' => $n + 1 ] : [ 'sort' => $n + 1 ] );
				}
			}
		);
		return $this->overview( [ 'season_id' => (int) $it['season_id'], 'category_id' => (int) $it['category_id'] ] );
	}

	public function remove_goal( int $id ): array {
		$this->need_available();
		$this->need_edit();
		$it = $this->ctx->repo( 'season_goals' )->get( $id );
		SeasonService::assert_writable( $this->ctx, (int) $it['season_id'] );
		$this->ctx->repo( 'season_goals' )->delete( $id );
		return $this->overview( [ 'season_id' => (int) $it['season_id'], 'category_id' => (int) $it['category_id'] ] );
	}

	/**
	 * Basisplanning in learning goals: the active goals of the age spread evenly over the blocks, what is learned
	 * (A) first, then applying (T) and improving (V). Only for categories without goals yet (or all with replace).
	 */
	public function goals_basis( array $in ): array {
		$this->need_available();
		$this->need_edit();
		$s    = SeasonService::assert_writable( $this->ctx, Input::int( $in, 'season_id' ) );
		$set  = $this->settings( $s );
		$cats = Input::int( $in, 'category_id' ) ? [ $this->ctx->repo( 'categories' )->get( Input::int( $in, 'category_id' ) ) ] : PlanService::categories_for( $this->ctx );
		$repo = $this->ctx->repo( 'season_goals' );
		$made = 0;
		foreach ( $cats as $c ) {
			$age = self::lrn_age( (string) $c['code'] );
			if ( ! $age || $repo->count( [ 'season_id' => (int) $s['id'], 'category_id' => (int) $c['id'] ] ) ) {
				continue;
			}
			$list = self::spread_goals( \OBC\Domain\Leerlijn\Leerlijn::goals(), $age, (int) $set['blocks'] );
			foreach ( $list as $block => $codes ) {
				foreach ( $codes as $n => $code ) {
					$repo->insert( [ 'season_id' => (int) $s['id'], 'category_id' => (int) $c['id'], 'block' => $block, 'goal_code' => $code, 'sort' => $n + 1 ] );
					$made++;
				}
			}
		}
		/* translators: %d: number of goals */
		$note = $made ? sprintf( __( '%d leerdoelen ingepland.', 'online-basketball-coach' ), $made ) : __( 'Er stonden al leerdoelen in deze leeftijdscategorie; er is niets veranderd.', 'online-basketball-coach' );
		return $this->overview( [ 'season_id' => (int) $s['id'], 'category_id' => Input::int( $in, 'category_id' ) ], [ 'notice' => $note ] );
	}

	/** block number → goal codes. */
	public static function spread_goals( array $goals, string $age, int $blocks ): array {
		$order = \OBC\Domain\Leerlijn\Dataset::ORDER;
		$act   = array_values( array_filter( $goals, static fn( $g ) => ! empty( $g['ages'][ $age ] ) ) );
		usort( $act, static fn( $a, $b ) => $order[ $a['ages'][ $age ] ] <=> $order[ $b['ages'][ $age ] ] ?: strcmp( $a['code'], $b['code'] ) );
		$blocks = max( 1, $blocks );
		$per    = (int) ceil( count( $act ) / $blocks ) ?: 1;
		$out    = [];
		foreach ( $act as $i => $g ) {
			$out[ min( $blocks, intdiv( $i, $per ) + 1 ) ][] = $g['code'];
		}
		return $out;
	}

	/** Goals of the team's category in a block (for the training's week panel). */
	private function week_goals( array $team, int $sid, int $no ): array {
		if ( ! \OBC\Domain\Leerlijn\Leerlijn::enabled() || ! $no ) {
			return [];
		}
		return array_values( array_filter( $this->goal_items( $sid, (int) $team['category_id'] ), static fn( $g ) => $g['block'] === $no ) );
	}

	/* ---------- reading a skill (trainers too) ---------- */

	private function need_read(): void {
		if ( ! $this->edits() && ! $this->ctx->can( 'team.read' ) && ! $this->ctx->team_scope() ) {
			throw ApiException::forbidden();
		}
	}

	public function skill( int $lid ): array {
		$this->need_available();
		$this->need_read();
		return [ 'item' => ( new SkillLibrary( $this->ctx ) )->view( $lid, "obc/v1/clubs/{$this->ctx->club}/season-plan/skills/{$lid}" ) ];
	}

	public function media( int $lid, int $n ): void {
		$this->need_available();
		$this->need_read();
		( new SkillLibrary( $this->ctx ) )->stream_media( $lid, $n );
	}

	/* ---------- pdf ---------- */

	public function pdf( array $q ): void {
		$this->need_available();
		$tid = Input::int( $q, 'team_id' );
		$d   = $tid ? $this->team( $q ) : $this->overview( $q );
		if ( $tid && ( ! $d['team'] || (int) $d['team']['id'] !== $tid ) ) {
			throw ApiException::forbidden();
		}
		$e     = static fn( $x ) => esc_html( (string) $x );
		$df    = static fn( $x ) => $x ? wp_date( 'j M', strtotime( $x . ' 12:00:00' ) ) : '';
		$cat   = $tid ? (string) $d['team']['category'] : (string) ( current( array_filter( $d['categories'], static fn( $c ) => $c['id'] === $d['category_id'] ) )['name'] ?? '' );
		$title = $tid ? $d['team']['name'] : $cat;
		global $wpdb;
		$club  = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT name FROM ' . Db::table( 'clubs' ) . ' WHERE id = %d', $this->ctx->club ) ); // phpcs:ignore
		$h     = '<div class="kicker">' . $e( sprintf( /* translators: %s: season */ __( 'Seizoensplanning %s', 'online-basketball-coach' ), $d['season']['name'] ) ) . '</div><h1>' . $e( $title ) . '</h1>';
		$skip  = array_values( array_filter( $d['weeks'], static fn( $w ) => $w['skip'] ) );
		if ( $skip ) {
			$h .= '<p class="muted small">' . $e( __( 'Vakantieweken:', 'online-basketball-coach' ) . ' ' . implode( ', ', array_map( static fn( $w ) => sprintf( /* translators: %d: week */ __( 'week %d', 'online-basketball-coach' ), $w['week'] ), $skip ) ) ) . '</p>';
		}
		foreach ( $d['blocks'] as $b ) {
			$h .= '<h2>' . $e( sprintf( /* translators: %d: block */ __( 'Blok %d', 'online-basketball-coach' ), $b['no'] ) ) . ( $b['from'] ? ' · ' . $e( $df( $b['from'] ) . ' – ' . $df( $b['to'] ) ) : '' ) . ( $b['theme'] ? ' · ' . $e( $b['theme'] ) : '' ) . '</h2>';
			if ( $b['focus'] ) {
				$h .= '<p class="muted">' . $e( $b['focus'] ) . '</p>';
			}
			$its = array_values( array_filter( $d['items'], static fn( $i ) => $i['block'] === $b['no'] ) );
			if ( ! $its ) {
				$h .= '<p class="muted small">' . $e( __( 'Geen vaardigheden gepland.', 'online-basketball-coach' ) ) . '</p>';
				continue;
			}
			$h .= '<table class="list"><thead><tr><th>' . $e( __( 'Vaardigheid', 'online-basketball-coach' ) ) . '</th><th>' . $e( __( 'Categorie', 'online-basketball-coach' ) ) . '</th>' . ( $tid ? '<th>' . $e( __( 'Behandeld', 'online-basketball-coach' ) ) . '</th>' : '' ) . '</tr></thead><tbody>';
			foreach ( $its as $i ) {
				$h .= '<tr><td>' . $e( $i['title'] ) . '</td><td class="muted">' . $e( $i['type']['name'] ?? '' ) . '</td>' . ( $tid ? '<td>' . ( $i['done'] ? '✓ ' . $e( wp_date( 'j-n-Y', strtotime( $i['done']['at'] ) ) ) : '' ) . '</td>' : '' ) . '</tr>';
			}
			$h .= '</tbody></table>';
		}
		if ( $tid && $d['notes'] ) {
			$h .= '<h2>' . $e( __( 'Notities', 'online-basketball-coach' ) ) . '</h2><table class="list long"><tbody>';
			foreach ( array_reverse( $d['notes'] ) as $n ) {
				$h .= '<tr><td style="width:28mm" class="muted">' . $e( $df( $n['week'] ) ) . '</td><td>' . nl2br( $e( $n['note'] ) ) . '</td></tr>';
			}
			$h .= '</tbody></table>';
		}
		$foot = '<div class="pdf-foot"><table><tr><td>' . $e( $club ) . '</td><td style="text-align:right">{PAGENO} / {nbpg}</td></tr></table></div>';
		Pdf::stream( Pdf::render( Pdf::base_css(), $h, [ 'title' => $title, 'club' => $this->ctx->club, 'footer' => $foot ] ), sanitize_title( 'seizoensplanning-' . $title ) . '.pdf' );
	}
}
