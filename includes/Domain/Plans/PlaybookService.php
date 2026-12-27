<?php
namespace OBC\Domain\Plans;

use OBC\Domain\Core\SeasonService;
use OBC\Infrastructure\ApiException;
use OBC\Infrastructure\Audit\AuditLogger;
use OBC\Infrastructure\Authorization\Policy;
use OBC\Infrastructure\Context;
use OBC\Infrastructure\Db;
use OBC\Infrastructure\Input;

defined( 'ABSPATH' ) || exit;

/**
 * Playbook of a team: plays in a category (attack, defense, inbound, special situations, fastbreak), each a series of
 * steps. A step is a drawn court (the exercise diagram format) that continues from the previous one, with a short
 * explanation. Everyone who trains the team (head and assistants) edits it; the TC reads every team's playbook.
 * Players have no account: the trainer can switch on a secret link that shows the plays with status "practiced",
 * read-only. For that page every step keeps an svg drawn by the app, cleaned here and shown in a sandbox.
 * Basketball only for now, like diagrams.
 */
final class PlaybookService {

	public const CATEGORIES = [ 'attack', 'defense', 'inbound', 'special', 'fastbreak' ];
	public const AGAINST    = [ 'man', 'zone', 'both' ];
	public const STATUSES   = [ 'new', 'practiced' ];
	public const MAX_STEPS  = 12;
	public const MAX_SVG    = 700000;

	public function __construct( private Context $ctx ) {}

	public static function available( Context $ctx ): bool {
		return ExerciseService::diagrams_enabled( $ctx );
	}

	public static function category_labels(): array {
		return [
			'attack'    => __( 'Aanval', 'online-basketball-coach' ),
			'defense'   => __( 'Verdediging', 'online-basketball-coach' ),
			'inbound'   => __( 'Inbounds', 'online-basketball-coach' ),
			'special'   => __( 'Special situations', 'online-basketball-coach' ),
			'fastbreak' => __( 'Fastbreak', 'online-basketball-coach' ),
		];
	}

	private function need_available(): void {
		if ( ! self::available( $this->ctx ) ) {
			throw ApiException::conflict( 'playbook_unavailable', __( 'Het playbook is voorlopig alleen beschikbaar voor basketbal.', 'online-basketball-coach' ) );
		}
	}

	private function trains( int $team ): bool {
		return $this->ctx->user && in_array( $team, Policy::trainer_teams( (int) $this->ctx->user, (int) $this->ctx->club ), true );
	}

	private function reads_all(): bool {
		return $this->ctx->can( 'document.write' );
	}

	private function team( int $tid, bool $edit ): array {
		$t = $this->ctx->repo( 'teams' )->get( $tid );
		if ( $edit ? ! $this->trains( $tid ) : ! ( $this->trains( $tid ) || $this->reads_all() ) ) {
			throw $edit && $this->reads_all() ? ApiException::forbidden() : ApiException::not_found();
		}
		return $t;
	}

	/* ---------- input ---------- */

	/** The app's svg of a step, for the players' page: only drawing elements, no scripts, links or events. */
	public static function clean_svg( $svg ): ?string {
		if ( ! is_string( $svg ) || '' === trim( $svg ) || strlen( $svg ) > self::MAX_SVG ) {
			return null;
		}
		$attrs = array_fill_keys( [ 'viewbox', 'xmlns', 'd', 'x', 'y', 'x1', 'y1', 'x2', 'y2', 'cx', 'cy', 'r', 'rx', 'ry', 'width', 'height', 'fill', 'fill-opacity', 'stroke', 'stroke-width', 'stroke-dasharray', 'stroke-linecap', 'stroke-linejoin', 'stroke-opacity', 'opacity', 'paint-order', 'marker-end', 'marker-start', 'transform', 'text-anchor', 'dominant-baseline', 'font-size', 'font-weight', 'font-family', 'points', 'id', 'refx', 'refy', 'markerwidth', 'markerheight', 'markerunits', 'orient', 'href', 'preserveaspectratio', 'role', 'aria-label' ], true );
		$tags  = array_fill_keys( [ 'svg', 'g', 'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon', 'text', 'tspan', 'defs', 'marker', 'image', 'title' ], $attrs );
		$out   = wp_kses( $svg, $tags, [ 'data' ] );
		// An image may only be an embedded png or jpeg (the underlay to trace).
		$out = preg_replace( '#href="(?!data:image/(?:png|jpeg);base64,)[^"]*"#i', 'href=""', $out );
		return str_starts_with( ltrim( $out ), '<svg' ) ? $out : null;
	}

	private function steps_in( $raw ): array {
		$raw = is_array( $raw ) ? array_values( $raw ) : [];
		if ( count( $raw ) > self::MAX_STEPS ) {
			/* translators: %d: maximum */
			throw ApiException::invalid( 'too_many_steps', sprintf( __( 'Maximaal %d stappen per play.', 'online-basketball-coach' ), self::MAX_STEPS ), [ 'field' => 'steps' ] );
		}
		$out = [];
		foreach ( $raw as $s ) {
			if ( ! is_array( $s ) ) {
				continue;
			}
			$out[] = [
				'title'   => Input::str( $s, 'title', 80 ),
				'text'    => Input::text( [ 'text' => self::plain( $s['text'] ?? '' ) ], 'text', 1000 ),
				'diagram' => is_array( $s['diagram'] ?? null ) ? ExerciseService::diagram( $s['diagram'] ) : null,
				'svg'     => self::clean_svg( $s['svg'] ?? null ),
			];
		}
		return $out;
	}

	private function fields( array $in, bool $create ): array {
		$out = [];
		if ( $create || array_key_exists( 'title', $in ) ) {
			$out['title'] = Input::str( $in, 'title', 160 );
			if ( '' === $out['title'] ) {
				throw ApiException::invalid( 'required', __( 'Geef de play een naam.', 'online-basketball-coach' ), [ 'field' => 'title' ] );
			}
		}
		if ( $create || array_key_exists( 'category', $in ) ) {
			$out['category'] = Input::enum( $in, 'category', self::CATEGORIES, 'attack' ) ?? 'attack';
		}
		if ( $create || array_key_exists( 'against', $in ) ) {
			$out['against'] = Input::enum( $in, 'against', self::AGAINST, 'man' ) ?? 'man';
		}
		if ( $create || array_key_exists( 'status', $in ) ) {
			$out['status'] = Input::enum( $in, 'status', self::STATUSES, 'new' ) ?? 'new';
		}
		if ( array_key_exists( 'call_name', $in ) ) {
			$out['call_name'] = Input::str( $in, 'call_name', 120 ) ?: null;
		}
		if ( array_key_exists( 'steps', $in ) ) {
			$steps        = $this->steps_in( $in['steps'] );
			$out['steps'] = $steps ? wp_json_encode( $steps ) : null;
		}
		if ( array_key_exists( 'skill_ids', $in ) ) {
			$ids              = array_values( array_intersect( SkillLibrary::ids( $in['skill_ids'] ), array_map( 'intval', array_column( SkillLibrary::visible_rows( $this->ctx ), 'id' ) ) ) );
			$out['skill_ids'] = $ids ? implode( ',', array_slice( $ids, 0, 30 ) ) : null;
		}
		if ( array_key_exists( 'exercise_ids', $in ) ) {
			$ids                 = array_values( array_intersect( SkillLibrary::ids( $in['exercise_ids'] ), ExerciseService::visible_ids( $this->ctx ) ) );
			$out['exercise_ids'] = $ids ? implode( ',', array_slice( $ids, 0, 20 ) ) : null;
		}
		return $out;
	}

	/* ---------- output ---------- */

	private static function steps_out( $json, bool $svg = false ): array {
		$list = is_string( $json ) && '' !== $json ? json_decode( $json, true ) : [];
		$out  = [];
		foreach ( is_array( $list ) ? $list : [] as $s ) {
			if ( is_array( $s ) ) {
				$out[] = [ 'title' => (string) ( $s['title'] ?? '' ), 'text' => (string) ( $s['text'] ?? '' ), 'diagram' => is_array( $s['diagram'] ?? null ) ? $s['diagram'] : null ] + ( $svg ? [ 'svg' => (string) ( $s['svg'] ?? '' ) ] : [] );
			}
		}
		return $out;
	}

	private function present( array $r ): array {
		$visible = ExerciseService::visible_ids( $this->ctx );
		return [
			'id'           => (int) $r['id'],
			'team_id'      => (int) $r['team_id'],
			'category'     => in_array( $r['category'], self::CATEGORIES, true ) ? $r['category'] : 'attack',
			'title'        => $r['title'],
			'call_name'    => (string) $r['call_name'],
			'against'      => in_array( $r['against'], self::AGAINST, true ) ? $r['against'] : 'man',
			'status'       => 'practiced' === $r['status'] ? 'practiced' : 'new',
			'steps'        => self::steps_out( $r['steps'] ),
			'skill_ids'    => SkillLibrary::ids( $r['skill_ids'] ),
			'exercise_ids' => array_values( array_intersect( SkillLibrary::ids( $r['exercise_ids'] ), $visible ) ),
			'svg_missing'  => self::svg_missing( $r['steps'] ),
			'updated_at'   => $r['updated_at'],
		];
	}

	/** Formatted text (for example a play from TC Portaal) as plain lines: paragraphs and list items each on a line. */
	private static function plain( $v ): string {
		$t = is_scalar( $v ) ? (string) $v : '';
		if ( ! preg_match( '/<[a-z]/i', $t ) ) {
			return $t;
		}
		$t = preg_replace( '#<li[^>]*>#i', '• ', $t );
		$t = preg_replace( '#</(p|li|ul|ol|h[1-6]|div)>|<br\s*/?>#i', "\n", $t );
		$t = html_entity_decode( wp_strip_all_tags( $t ), ENT_QUOTES, 'UTF-8' );
		return trim( preg_replace( "/\n{3,}/", "\n\n", preg_replace( "/[ \t]*\n[ \t]*/", "\n", $t ) ) );
	}

	/** Whether a step with a drawing has no svg yet (an imported or older play): the app then draws them. */
	private static function svg_missing( $json ): bool {
		foreach ( self::steps_out( $json, true ) as $s ) {
			if ( ! empty( $s['diagram']['objects'] ) && '' === $s['svg'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * POST playbook/plays/{id}/svgs {svgs}: the drawings of the steps for the players' link, made by the app for a
	 * play that has none yet. Only fills steps without one; changes nothing else and leaves no trace in the log.
	 */
	public function svgs( int $id, array $in ): array {
		$this->need_available();
		$repo = $this->ctx->repo( 'plays' );
		$row  = $repo->get( $id );
		$this->team( (int) $row['team_id'], true );
		$list = json_decode( (string) $row['steps'], true );
		$new  = is_array( $in['svgs'] ?? null ) ? array_values( $in['svgs'] ) : [];
		$n    = 0;
		foreach ( is_array( $list ) ? $list : [] as $k => $s ) {
			if ( is_array( $s ) && ! empty( $s['diagram']['objects'] ) && '' === (string) ( $s['svg'] ?? '' ) && ( $svg = self::clean_svg( $new[ $k ] ?? null ) ) ) {
				$list[ $k ]['svg'] = $svg;
				++$n;
			}
		}
		if ( $n ) {
			global $wpdb;
			$wpdb->update( Db::table( 'plays' ), [ 'steps' => wp_json_encode( $list ) ], [ 'id' => $id, 'club_id' => (int) $this->ctx->club ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return [ 'updated' => $n ];
	}

	private function share_url( string $token ): string {
		return rest_url( "obc/v1/playbook/{$token}" );
	}

	/** Signature of one play under a team's players' link: the link of a single play, without giving away the team link. */
	private static function play_sig( int $play, string $token ): string {
		return substr( hash_hmac( 'sha256', 'play:' . $play, $token ), 0, 32 );
	}

	/** Players' link of one play; it works as long as the team link works (new link or link off = this one stops too). */
	private function play_url( int $play, string $token ): string {
		return rest_url( 'obc/v1/playbook/play/' . $play . '-' . self::play_sig( $play, $token ) );
	}

	/** GET playbook?team_id: the teams you see (yours first), the plays of the chosen team and its players' link. */
	public function view( array $q = [], array $extra = [] ): array {
		$this->need_available();
		$s    = SeasonService::current( $this->ctx );
		$mine = $this->ctx->user ? Policy::trainer_teams( (int) $this->ctx->user, (int) $this->ctx->club ) : [];
		$all  = $this->reads_all();
		$list = [];
		foreach ( $s ? $this->ctx->repo( 'teams' )->all( [ 'season_id' => (int) $s['id'] ], [ 'orderby' => 'name' ] ) : [] as $t ) {
			$tid = (int) $t['id'];
			if ( 'archived' !== ( $t['status'] ?? '' ) && ( $all || in_array( $tid, $mine, true ) ) ) {
				$list[] = [ 'id' => $tid, 'name' => $t['name'], 'mine' => in_array( $tid, $mine, true ) ];
			}
		}
		// Teams of an earlier season you trained, to copy plays from.
		usort( $list, static fn( $a, $b ) => [ ! $a['mine'], $a['name'] ] <=> [ ! $b['mine'], $b['name'] ] );
		$tid   = Input::int( $q, 'team_id' ) ?: ( $list[0]['id'] ?? 0 );
		$team  = $tid ? $this->team( $tid, false ) : null;
		$edit  = $team && $this->trains( (int) $team['id'] );
		$rows  = $team ? $this->ctx->repo( 'plays' )->all( [ 'team_id' => (int) $team['id'] ], [ 'orderby' => 'sort' ] ) : [];
		$link  = $team ? $this->ctx->repo( 'playbooks' )->first( [ 'team_id' => (int) $team['id'] ] ) : null;
		$from  = [];
		if ( $edit ) {
			foreach ( array_diff( $mine, [ (int) $team['id'] ] ) as $other ) {
				$o = $this->ctx->repo( 'teams' )->find( (int) $other );
				if ( $o && $this->ctx->repo( 'plays' )->count( [ 'team_id' => (int) $o['id'] ] ) ) {
					$season = $this->ctx->repo( 'seasons' )->find( (int) $o['season_id'] );
					$from[] = [ 'id' => (int) $o['id'], 'name' => $o['name'] . ( $season ? ' (' . $season['name'] . ')' : '' ) ];
				}
			}
		}
		$labels = self::category_labels();
		return [
			'teams'      => $list,
			'team'       => $team ? [ 'id' => (int) $team['id'], 'name' => $team['name'] ] : null,
			'items'      => array_map( fn( $r ) => $this->present( $r ), $rows ),
			'categories' => array_map( static fn( $k ) => [ 'key' => $k, 'name' => $labels[ $k ] ], self::CATEGORIES ),
			'can_edit'   => $edit,
			'share'      => $edit ? [ 'on' => (bool) ( $link && $link['token'] ), 'url' => $link && $link['token'] ? $this->share_url( $link['token'] ) : null, 'plays' => $link && $link['token'] ? (object) array_column( array_map( fn( $r ) => [ (string) (int) $r['id'], $this->play_url( (int) $r['id'], (string) $link['token'] ) ], array_filter( $rows, static fn( $r ) => 'practiced' === $r['status'] ) ), 1, 0 ) : null ] : null,
			'copy_from'  => $from,
			'editors'    => $team ? $this->editors( (int) $team['id'] ) : [],
		] + $extra;
	}

	/** Names of the trainers of a team, head first. */
	private function editors( int $tid ): array {
		$out = [];
		foreach ( $this->ctx->repo( 'trainer_assignments' )->all( [ 'team_id' => $tid ] ) as $a ) {
			$p = $a['person_id'] ? $this->ctx->repo( 'persons' )->find( (int) $a['person_id'] ) : null;
			if ( $p ) {
				$out[] = [ 'name' => trim( $p['first_name'] . ' ' . $p['last_name'] ), 'role' => 'head' === $a['role'] ? __( 'hoofdtrainer', 'online-basketball-coach' ) : __( 'assistent', 'online-basketball-coach' ), 'head' => 'head' === $a['role'] ];
			}
		}
		usort( $out, static fn( $a, $b ) => [ ! $a['head'], $a['name'] ] <=> [ ! $b['head'], $b['name'] ] );
		return $out;
	}

	/** POST playbook/plays {team_id, …} / PATCH playbook/plays/{id}. */
	public function save( ?int $id, array $in ): array {
		$this->need_available();
		$repo = $this->ctx->repo( 'plays' );
		if ( $id ) {
			$row = $repo->get( $id );
			$this->team( (int) $row['team_id'], true );
			$repo->update( $id, $this->fields( $in, false ) + [ 'updated_by' => $this->ctx->user ?: null ] );
			AuditLogger::log( $this->ctx->club, 'play.updated', 'play', $id );
			$tid = (int) $row['team_id'];
		} else {
			$tid = (int) $this->team( Input::int( $in, 'team_id' ), true )['id'];
			$id  = $repo->insert( $this->fields( $in, true ) + [ 'team_id' => $tid, 'sort' => $repo->count( [ 'team_id' => $tid ] ) + 1, 'created_by' => $this->ctx->user ?: null, 'updated_by' => $this->ctx->user ?: null ] );
			AuditLogger::log( $this->ctx->club, 'play.created', 'play', $id );
		}
		return $this->view( [ 'team_id' => $tid ], [ 'item_id' => $id ] );
	}

	/**
	 * GET playbook/links?exercise_id=: the plays of the teams you train (current season), each with whether this
	 * exercise is linked; also the plays of other teams you may read that already use it.
	 */
	public function links( array $q ): array {
		$this->need_available();
		$ex = Input::int( $q, 'exercise_id' );
		if ( ! $ex || ! in_array( $ex, ExerciseService::visible_ids( $this->ctx ), true ) ) {
			throw ApiException::not_found();
		}
		$s      = SeasonService::current( $this->ctx );
		$mine   = $this->ctx->user ? Policy::trainer_teams( (int) $this->ctx->user, (int) $this->ctx->club ) : [];
		$labels = self::category_labels();
		$teams  = [];
		foreach ( $s ? $this->ctx->repo( 'teams' )->all( [ 'season_id' => (int) $s['id'] ], [ 'orderby' => 'name' ] ) : [] as $t ) {
			$tid  = (int) $t['id'];
			$edit = in_array( $tid, $mine, true );
			if ( 'archived' === ( $t['status'] ?? '' ) || ! ( $edit || $this->reads_all() ) ) {
				continue;
			}
			$plays = [];
			foreach ( $this->ctx->repo( 'plays' )->all( [ 'team_id' => $tid ], [ 'orderby' => 'sort' ] ) as $r ) {
				$on = in_array( $ex, SkillLibrary::ids( $r['exercise_ids'] ), true );
				if ( $edit || $on ) {
					$plays[] = [ 'id' => (int) $r['id'], 'title' => $r['title'], 'category' => $labels[ $r['category'] ] ?? '', 'linked' => $on, 'count' => count( SkillLibrary::ids( $r['exercise_ids'] ) ) ];
				}
			}
			if ( $edit || $plays ) {
				$teams[] = [ 'id' => $tid, 'name' => $t['name'], 'can_edit' => $edit, 'plays' => $plays ];
			}
		}
		return [ 'teams' => $teams, 'linked' => array_sum( array_map( static fn( $t ) => count( array_filter( $t['plays'], static fn( $p ) => $p['linked'] ) ), $teams ) ) ];
	}

	/** POST playbook/plays/{id}/exercise {exercise_id, on}: link or unlink one exercise. */
	public function link_exercise( int $id, array $in ): array {
		$this->need_available();
		$row = $this->ctx->repo( 'plays' )->get( $id );
		$this->team( (int) $row['team_id'], true );
		$ex  = Input::int( $in, 'exercise_id' );
		$ids = SkillLibrary::ids( $row['exercise_ids'] );
		$ids = ! empty( $in['on'] ) ? array_values( array_unique( array_merge( $ids, [ $ex ] ) ) ) : array_values( array_diff( $ids, [ $ex ] ) );
		if ( count( $ids ) > 20 ) {
			throw ApiException::conflict( 'too_many', __( 'Aan een play koppel je hoogstens 20 oefeningen.', 'online-basketball-coach' ) );
		}
		$this->save( $id, [ 'exercise_ids' => $ids ] );
		return $this->links( [ 'exercise_id' => $ex ] );
	}

	public function delete( int $id ): array {
		$row = $this->ctx->repo( 'plays' )->get( $id );
		$this->team( (int) $row['team_id'], true );
		$this->ctx->repo( 'plays' )->delete( $id );
		AuditLogger::log( $this->ctx->club, 'play.deleted', 'play', $id, [ 'title' => $row['title'] ] );
		return $this->view( [ 'team_id' => (int) $row['team_id'] ] );
	}

	/** POST playbook/copy {team_id, from_team_id}: the plays of another team you train (e.g. last season) as status new. */
	public function copy( array $in ): array {
		$to   = (int) $this->team( Input::int( $in, 'team_id' ), true )['id'];
		$from = (int) $this->team( Input::int( $in, 'from_team_id' ), true )['id'];
		$repo = $this->ctx->repo( 'plays' );
		$n    = $repo->count( [ 'team_id' => $to ] );
		$made = 0;
		foreach ( $repo->all( [ 'team_id' => $from ], [ 'orderby' => 'sort' ] ) as $r ) {
			$repo->insert( array_intersect_key( $r, array_flip( [ 'category', 'title', 'call_name', 'against', 'steps', 'skill_ids', 'exercise_ids' ] ) ) + [ 'team_id' => $to, 'status' => 'new', 'sort' => ++$n, 'created_by' => $this->ctx->user ?: null, 'updated_by' => $this->ctx->user ?: null ] );
			++$made;
		}
		AuditLogger::log( $this->ctx->club, 'play.copied', 'team', $to, [ 'from' => $from, 'count' => $made ] );
		/* translators: %d: number of plays */
		return $this->view( [ 'team_id' => $to ], [ 'notice' => sprintf( _n( '%d play overgenomen, met status Nieuw.', '%d plays overgenomen, met status Nieuw.', $made, 'online-basketball-coach' ), $made ) ] );
	}

	/** POST playbook/share {team_id, on, renew}: the players' link on, off or new (the old link stops working). */
	public function share( array $in ): array {
		$tid  = (int) $this->team( Input::int( $in, 'team_id' ), true )['id'];
		$repo = $this->ctx->repo( 'playbooks' );
		$row  = $repo->first( [ 'team_id' => $tid ] );
		$on   = ! empty( $in['on'] );
		$tok  = $on ? ( ! empty( $in['renew'] ) || ! $row || ! $row['token'] ? wp_generate_password( 32, false, false ) : $row['token'] ) : null;
		if ( $row ) {
			$repo->update( (int) $row['id'], [ 'token' => $tok ] );
		} else {
			$repo->insert( [ 'team_id' => $tid, 'token' => $tok ] );
		}
		AuditLogger::log( $this->ctx->club, $on ? 'playbook.shared' : 'playbook.unshared', 'team', $tid );
		return $this->view( [ 'team_id' => $tid ] );
	}

	/**
	 * POST playbook/plays/{id}/training {training_id, block}: the play as a free part (title, steps as text, the step
	 * diagrams with the step title as caption), followed by its linked exercises.
	 */
	public function to_training( int $id, array $in ): array {
		$row   = $this->ctx->repo( 'plays' )->get( $id );
		$this->team( (int) $row['team_id'], false );
		$steps = self::steps_out( $row['steps'] );
		$text  = implode( "\n", array_map( static fn( $s, $n ) => ( $n + 1 ) . '. ' . trim( $s['title'] . ( '' !== $s['title'] && '' !== $s['text'] ? ': ' : '' ) . $s['text'] ), $steps, array_keys( $steps ) ) );
		$dgs   = [];
		foreach ( array_slice( $steps, 0, ExerciseService::MAX_DIAGRAMS ) as $n => $s ) {
			if ( $s['diagram'] ) {
				$dgs[] = [ 'caption' => ( $n + 1 ) . '. ' . $s['title'] ] + $s['diagram'];
			}
		}
		$items = [ [ 'title' => sprintf( /* translators: %s: play name */ __( 'Play: %s', 'online-basketball-coach' ), $row['title'] ), 'text' => mb_substr( ( $row['call_name'] ? '“' . $row['call_name'] . "”\n" : '' ) . $text, 0, 4000 ), 'note' => '', 'minutes' => 0, 'diagrams' => $dgs ] ];
		foreach ( array_intersect( SkillLibrary::ids( $row['exercise_ids'] ), ExerciseService::visible_ids( $this->ctx ) ) as $eid ) {
			$items[] = [ 'exercise_id' => (int) $eid, 'note' => '', 'minutes' => 0 ];
		}
		$res = ( new TrainingService( $this->ctx ) )->append_items( Input::int( $in, 'training_id' ), Input::int( $in, 'block' ), $items );
		AuditLogger::log( $this->ctx->club, 'play.to_training', 'play', $id, [ 'training' => Input::int( $in, 'training_id' ) ] );
		return $res;
	}

	/* ---------- players' page ---------- */

	public static function register_public(): void {
		register_rest_route(
			'obc/v1',
			'/playbook/(?P<token>[A-Za-z0-9]{32})',
			[
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => static function ( \WP_REST_Request $r ) {
					self::public_page( (string) $r['token'] );
				},
			]
		);
		register_rest_route(
			'obc/v1',
			'/playbook/play/(?P<id>\d+)-(?P<sig>[a-f0-9]{32})',
			[
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => static function ( \WP_REST_Request $r ) {
					self::public_page( (string) ( self::play_token( (int) $r['id'], (string) $r['sig'] ) ?? '' ), (int) $r['id'] );
				},
			]
		);
	}

	/** The team link a play link was made with: the token of the team that has the play. */
	public static function play_token( int $id, string $sig ): ?string {
		global $wpdb;
		$p = $wpdb->get_row( $wpdb->prepare( 'SELECT id, club_id, team_id FROM ' . Db::table( 'plays' ) . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore
		if ( ! $p || ! $p['team_id'] ) {
			return null;
		}
		$tok = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT token FROM ' . Db::table( 'playbooks' ) . ' WHERE club_id = %d AND team_id = %d', (int) $p['club_id'], (int) $p['team_id'] ) ); // phpcs:ignore
		return '' !== $tok && hash_equals( self::play_sig( $id, $tok ), $sig ) ? $tok : null;
	}

	/** Read-only page for the players: the plays with status practiced, per category, step by step; $only: just that play, opened. */
	public static function public_page( string $token, int $only = 0 ): void {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::table( 'playbooks' ) . ' WHERE token = %s', $token ), ARRAY_A ); // phpcs:ignore
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Referrer-Policy: no-referrer' );
		header( "Content-Security-Policy: default-src 'none'; img-src data:; style-src 'unsafe-inline'; sandbox" );
		header( 'Content-Type: text/html; charset=utf-8' );
		$e = static fn( $s ) => esc_html( (string) $s );
		if ( ! $row || ! $row['token'] ) {
			status_header( 404 );
			echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Playbook</title><p style="font-family:system-ui;padding:24px">' . $e( __( 'Deze link werkt niet meer. Vraag je trainer om de nieuwe link.', 'online-basketball-coach' ) ) . '</p>';
			exit;
		}
		$club  = (int) $row['club_id'];
		$team  = $wpdb->get_row( $wpdb->prepare( 'SELECT name FROM ' . Db::table( 'teams' ) . ' WHERE id = %d AND club_id = %d', (int) $row['team_id'], $club ), ARRAY_A ); // phpcs:ignore
		$cname = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT name FROM ' . Db::table( 'clubs' ) . ' WHERE id = %d', $club ) ); // phpcs:ignore
		$plays = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Db::table( 'plays' ) . " WHERE club_id = %d AND team_id = %d AND status = 'practiced' ORDER BY sort, title", $club, (int) $row['team_id'] ), ARRAY_A ) ?: []; // phpcs:ignore
		if ( $only ) {
			$plays = array_values( array_filter( $plays, static fn( $p ) => (int) $p['id'] === $only ) );
		}
		$labels = self::category_labels();
		$h      = '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $e( sprintf( /* translators: %s: team */ __( 'Playbook %s', 'online-basketball-coach' ), $team['name'] ?? '' ) ) . '</title>'
			. '<style>body{margin:0;font-family:system-ui,-apple-system,"Segoe UI",sans-serif;color:#12293b;background:#f5f5f5;line-height:1.45}header{background:#015c8c;color:#fff;padding:18px 18px 16px}header small{display:block;opacity:.8}h1{margin:2px 0 0;font-size:24px}main{max-width:760px;margin:0 auto;padding:12px}nav{display:flex;gap:6px;flex-wrap:wrap;margin:6px 0 14px}nav a{background:#fff;border:1px solid #d3d7de;border-radius:999px;padding:8px 13px;color:#12293b;text-decoration:none;font-weight:600;font-size:14px}h2{font-size:15px;text-transform:uppercase;letter-spacing:.05em;color:#b44a0f;margin:22px 4px 8px}details{background:#fff;border:1px solid #e4e6ea;border-radius:12px;margin-bottom:10px;overflow:hidden}summary{padding:14px 16px;cursor:pointer;font-weight:700;font-size:17px;list-style:none;min-height:24px}summary span{display:block;font-weight:500;font-size:13px;color:#b44a0f;font-family:ui-monospace,monospace}.step{padding:0 16px 16px}.step svg{width:100%;height:auto;display:block;border-radius:8px;background:#fff;border:1px solid #eef1f4}.step svg text{paint-order:stroke}.step p{margin:8px 0 0;font-size:16px}.step b{color:#b44a0f}.empty{padding:20px;color:#5b6b78}</style></head><body>'
			. '<header><small>' . $e( $cname ) . '</small><h1>' . $e( sprintf( /* translators: %s: team */ __( 'Playbook %s', 'online-basketball-coach' ), $team['name'] ?? '' ) ) . '</h1></header><main>';
		if ( ! $plays ) {
			$h .= '<p class="empty">' . $e( __( 'Er staan nog geen geoefende plays in het playbook.', 'online-basketball-coach' ) ) . '</p>';
		}
		$by = [];
		foreach ( $plays as $p ) {
			$by[ in_array( $p['category'], self::CATEGORIES, true ) ? $p['category'] : 'attack' ][] = $p;
		}
		if ( count( $by ) > 1 && ! $only ) {
			$h .= '<nav>';
			foreach ( self::CATEGORIES as $k ) {
				if ( ! empty( $by[ $k ] ) ) {
					$h .= '<a href="#' . $k . '">' . $e( $labels[ $k ] ) . '</a>';
				}
			}
			$h .= '</nav>';
		}
		foreach ( self::CATEGORIES as $k ) {
			if ( empty( $by[ $k ] ) ) {
				continue;
			}
			$h .= '<h2 id="' . $k . '">' . $e( $labels[ $k ] ) . '</h2>';
			foreach ( $by[ $k ] as $p ) {
				$h .= '<details' . ( $only ? ' open' : '' ) . '><summary>' . $e( $p['title'] ) . ( $p['call_name'] ? '<span>“' . $e( $p['call_name'] ) . '”</span>' : '' ) . '</summary>';
				foreach ( self::steps_out( $p['steps'], true ) as $n => $s ) {
					$h .= '<div class="step">' . ( self::clean_svg( $s['svg'] ) ?? '' ) . '<p><b>' . ( $n + 1 ) . '.</b> ' . ( '' !== $s['title'] ? '<strong>' . $e( $s['title'] ) . '.</strong> ' : '' ) . nl2br( $e( $s['text'] ) ) . '</p></div>';
				}
				$h .= '</details>';
			}
		}
		echo $h . '</main></body></html>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above, svg cleaned with kses
		exit;
	}
}
