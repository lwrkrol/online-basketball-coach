<?php
namespace OBC\Domain\Plans;

use OBC\Infrastructure\ApiException;
use OBC\Infrastructure\Audit\AuditLogger;
use OBC\Infrastructure\Context;
use OBC\Infrastructure\Db;
use OBC\Infrastructure\Input;

defined( 'ABSPATH' ) || exit;

/**
 * Technical training plan of a club (owned by the TC). One adopted version at a time, drafts for the next season.
 * Chapters are free text; one chapter of kind "skills" is the training line: skills per age category of the club, each
 * with a type (Techniek, Spelinzicht … set by the club), tags, description, learning points, images and video links. A skill
 * belongs to one age category and can be repeated in later categories; a repetition always shows the original's
 * content plus its own accent. Moving a skill drops repetitions that would no longer be later. Skills come from the
 * club's library (SkillLibrary): a plan row links to a library skill and keeps a copy of its content, which drafts
 * keep in step with the library.
 *
 * Rights: everyone in the club reads the adopted plan (and archived versions). document.write (TC member, TC chair,
 * club admin) edits drafts. meeting.manage (technisch coördinator, beheerder) adopts: that
 * archives the previous version and asks trainers to confirm they read it.
 */
final class PlanService {

	public const STATES = [ 'draft', 'adopted', 'archived' ];

	/** The six colours a skill category can have (same list as the app). */
	public const COLORS = [ '#015c8c', '#b44a0f', '#2f6e22', '#5b6b78', '#6b4c9a', '#8a6d1f' ];

	public function __construct( private Context $ctx ) {}

	/**
	 * The plan that currently applies: the adopted one, else the newest draft (a TC can start planning while the
	 * plan is still being written). Null when the club has no plan.
	 */
	public static function leading( Context $ctx ): ?array {
		$all = $ctx->repo( 'plans' )->all( [], [ 'orderby' => 'id', 'order' => 'DESC' ] );
		foreach ( [ 'adopted', 'draft' ] as $st ) {
			foreach ( $all as $p ) {
				if ( $st === $p['status'] ) {
					return $p;
				}
			}
		}
		return null;
	}
	/** Plan templates for the club's sport: data/plan-templates/*.json (chapters, skills with ages, evaluation forms, wiki pages). */
	public static function templates( Context $ctx ): array {
		$sport = 'basketball';
		$out   = [];
		foreach ( glob( OBC_DIR . 'data/plan-templates/*.json' ) ?: [] as $f ) {
			$t = json_decode( (string) file_get_contents( $f ), true ); // phpcs:ignore
			if ( is_array( $t ) && ! empty( $t['key'] ) && ( empty( $t['sport'] ) || $t['sport'] === $sport ) ) {
				$out[ $t['key'] ] = ContentI18n::template( $t );
			}
		}
		return $out;
	}

	/** Skills (placed in the new draft by age category code), evaluation templates and wiki pages from a template. */
	private function apply_template( int $id, array $tpl ): string {
		$notes = [];
		// The skill bank of onlinebasketballcoach.nl (group "obc") is added from the library on request, not with every concept.
		// Masterplan techniques that are the same as a skill of onlinebasketballcoach.nl use that skill (no second one).
		$rows  = \OBC\Domain\Core\CentralBank::alias_rows( array_values( array_filter( (array) ( $tpl['skills'] ?? [] ), static fn( $r ) => 'obc' !== ( $r['group'] ?? '' ) ) ) );
		if ( $rows ) {
			global $wpdb;
			$before = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(MAX(id),0) FROM ' . Db::table( 'skill_library' ) . ' WHERE club_id = %d', $this->ctx->club ) ); // phpcs:ignore
			// The Masterplan skills come from the central bank (so they follow changes there); the import then places them.
			$copied = \OBC\Domain\Core\CentralBank::copy_to( $this->ctx, array_column( $rows, 'title' ) );
			$r = ( new SkillLibrary( $this->ctx ) )->import( [ 'rows' => array_map( static fn( $row, $n ) => $row + [ '_line' => $n + 1 ], $rows, array_keys( $rows ) ), 'dry_run' => false, 'update_existing' => false, 'place_existing' => true, 'plan_id' => $id, 'source' => 'template' ] );
			( new SkillLibrary( $this->ctx ) )->link_related_by_title( $rows );
			// Remember which skills this draft brought in: deleting the draft removes the ones nobody changed.
			$lib = $this->ctx->repo( 'skill_library' );
			foreach ( $lib->all( [], [ 'raw' => [ 'id > %d', [ $before ] ] ] ) as $new ) {
				$lib->update( (int) $new['id'], [ 'origin_plan_id' => $id, 'origin_hash' => SkillLibrary::content_hash( $new ) ] );
			}
			$old = max( 0, (int) $r['summary']['skip'] + (int) $r['summary']['unchanged'] + (int) $r['summary']['update'] - $copied );
			/* translators: 1: new skills, 2: existing skills */
			$notes[] = sprintf( __( '%1$d Masterplan-vaardigheden toegevoegd aan de bibliotheek en in het concept gezet.', 'online-basketball-coach' ), (int) $r['summary']['create'] + $copied ) . ( $old ? ' ' . sprintf( __( '%d stonden al in je bibliotheek: niet gewijzigd, wel in het concept gezet.', 'online-basketball-coach' ), $old ) : '' );
		}
		// The planbord follows the Masterplan: its skills in their block, the techniques of onlinebasketballcoach.nl moved there.
		if ( $rows ) {
			try {
				[ $pa, $pm ] = SeasonPlanService::apply_masterplan( $this->ctx );
				if ( $pa || $pm ) {
					/* translators: 1: skills added, 2: skills moved */
					$notes[] = sprintf( __( 'Planbord: %1$d Masterplan-vaardigheden ingepland, %2$d technieken verplaatst naar de leeftijd en het blok van het Masterplan.', 'online-basketball-coach' ), $pa, $pm );
				}
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
		// Exercises of the template (e.g. for Box-Out & Positioning), linked to its skills and age categories.
		$ex = ( new ExerciseService( $this->ctx ) )->import_template( array_values( (array) ( $tpl['exercises'] ?? [] ) ), $id );
		if ( $ex ) {
			/* translators: %d: number of exercises */
			$notes[] = sprintf( __( '%d Masterplan-oefeningen staan bij je oefeningen, gekoppeld aan hun vaardigheden.', 'online-basketball-coach' ), $ex );
		}
		return implode( ' ', $notes );
	}

	/**
	 * The basic plan: the skills of the skill bank (from the central bank, so they follow changes there) placed in the
	 * draft by the age category where the basic planning starts them, with its repetitions. Then the planbord: every
	 * age category that is still empty gets the basic planning.
	 */
	private function apply_basis( int $id, array $tpl ): string {
		$notes = [];
		$rows  = array_values( (array) ( $tpl['skills'] ?? [] ) );
		if ( $rows ) {
			global $wpdb;
			$before = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(MAX(id),0) FROM ' . Db::table( 'skill_library' ) . ' WHERE club_id = %d', $this->ctx->club ) ); // phpcs:ignore
			$copied = \OBC\Domain\Core\CentralBank::copy_to( $this->ctx, array_column( $rows, 'title' ) );
			$sl     = new SkillLibrary( $this->ctx );
			$r      = $sl->import( [ 'rows' => array_map( static fn( $row, $n ) => $row + [ '_line' => $n + 1 ], $rows, array_keys( $rows ) ), 'dry_run' => false, 'update_existing' => false, 'place_existing' => true, 'plan_id' => $id, 'source' => 'template' ] );
			$sl->link_related_by_title( $rows );
			$lib = $this->ctx->repo( 'skill_library' );
			foreach ( $lib->all( [], [ 'raw' => [ 'id > %d', [ $before ] ] ] ) as $new ) {
				$lib->update( (int) $new['id'], [ 'origin_plan_id' => $id, 'origin_hash' => SkillLibrary::content_hash( $new ) ] );
			}
			$placed = count( array_filter( $this->ctx->repo( 'plan_skills' )->all( [ 'plan_id' => $id ] ), static fn( $x ) => empty( $x['repeats_of'] ) ) );
			$added  = (int) $r['summary']['create'] + $copied;
			/* translators: %d: number of skills */
			$notes[] = sprintf( __( 'Concept gemaakt met %d vaardigheden in hun leeftijdscategorie.', 'online-basketball-coach' ), $placed ?: count( $rows ) ) . ( $added ? ' ' . sprintf( __( '%d vaardigheden zijn eerst aan je bibliotheek toegevoegd.', 'online-basketball-coach' ), $added ) : '' );
		}
		try {
			$n = SeasonPlanService::seed_basis( $this->ctx );
			if ( $n ) {
				[ $diff, $places ] = SeasonPlanService::board_counts( $this->ctx );
				/* translators: 1: different skills, 2: places on the board */
				$notes[] = $diff === $places
					? sprintf( __( 'Planbord: %d vaardigheden ingepland in de lege leeftijdscategorieën.', 'online-basketball-coach' ), $places )
					: sprintf( __( 'Planbord: de %1$d vaardigheden zijn ingepland in de lege leeftijdscategorieën. Met de herhalingen in oudere categorieën staan er %2$d op het planbord.', 'online-basketball-coach' ), $diff, $places );
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return implode( ' ', $notes );
	}

	/** The templates a coach can start a concept from: the basic plan, and the Masterplan where the NBB applies. */
	private function template_list(): array {
		$list  = [];
		$basis = BasisTemplate::get( $this->ctx );
		if ( ContentI18n::nbb() ) {
			$list = array_values( self::templates( $this->ctx ) );
		}
		if ( $basis ) {
			$list[] = $basis;
		}
		return array_map( static fn( $t ) => [ 'key' => $t['key'], 'name' => $t['name'], 'short' => $t['short'] ?? $t['name'], 'description' => $t['description'] ?? '', 'source' => $t['source'] ?? '' ], $list );
	}

	public static function default_chapters(): array {
		return [
			[ 'text', __( 'Visie en doelen', 'online-basketball-coach' ) ],
			[ 'text', __( 'Mijn teams en spelers', 'online-basketball-coach' ) ],
			[ 'skills', __( 'Opleidingslijn', 'online-basketball-coach' ) ],
			[ 'text', __( 'Coachstijl en werkwijze', 'online-basketball-coach' ) ],
			[ 'text', __( 'Doorstroming en niveaus', 'online-basketball-coach' ) ],
			[ 'text', __( 'Seizoensopbouw', 'online-basketball-coach' ) ],
			[ 'text', __( 'Evaluatie en herziening', 'online-basketball-coach' ) ],
		];
	}

	public static function default_types(): array {
		return [ [ __( 'Techniek', 'online-basketball-coach' ), '#015c8c' ], [ __( 'Spelinzicht', 'online-basketball-coach' ), '#b44a0f' ], [ __( 'Fysiek', 'online-basketball-coach' ), '#2f6e22' ], [ __( 'Houding', 'online-basketball-coach' ), '#5b6b78' ] ];
	}

	private function edits(): bool {
		return $this->ctx->can( 'document.write' );
	}

	private function plan( int $id ): array {
		$p = $this->ctx->repo( 'plans' )->get( $id );
		if ( 'draft' === $p['status'] && ! $this->edits() ) {
			throw ApiException::not_found();
		}
		return $p;
	}

	public function draft( int $id ): array {
		if ( ! $this->edits() ) {
			throw ApiException::forbidden();
		}
		$p = $this->plan( $id );
		if ( 'draft' !== $p['status'] ) {
			throw ApiException::conflict( 'plan_locked', __( 'Een vastgestelde versie wijzig je niet. Maak een nieuwe versie.', 'online-basketball-coach' ) );
		}
		return $p;
	}

	private function touch( int $id ): void {
		$this->ctx->repo( 'plans' )->update( $id, [ 'title' => $this->ctx->repo( 'plans' )->get( $id )['title'] ] );
	}

	/** Age categories of the club, youngest first. */
	public static function categories_for( Context $ctx ): array {
		$cats = $ctx->repo( 'categories' )->all();
		usort( $cats, static fn( $a, $b ) => [ (int) $a['age_max'], (int) $a['age_min'], (int) $a['sort'], (int) $a['id'] ] <=> [ (int) $b['age_max'], (int) $b['age_min'], (int) $b['sort'], (int) $b['id'] ] );
		return $cats;
	}

	private function categories(): array {
		return self::categories_for( $this->ctx );
	}

	private function types(): array {
		return self::types_for( $this->ctx );
	}

	/** Skill types of the club; a club without any gets the defaults. */
	public static function types_for( Context $ctx ): array {
		$repo = $ctx->repo( 'plan_skill_types' );
		if ( ! $repo->count() ) {
			foreach ( self::default_types() as $n => [ $name, $color ] ) {
				$repo->insert( [ 'name' => ContentI18n::type( $name ), 'color' => $color, 'sort' => $n + 1 ] );
			}
		}
		return $repo->all( [], [ 'orderby' => 'sort' ] );
	}

	/* ---------- reading ---------- */

	/** GET plan: the adopted plan, versions, and drafts for editors. */
	public function overview(): array {
		$all     = $this->ctx->repo( 'plans' )->all( [], [ 'orderby' => 'id', 'order' => 'DESC' ] );
		$current = current( array_filter( $all, static fn( $p ) => 'adopted' === $p['status'] ) ) ?: null;
		$seasons = array_column( $this->ctx->repo( 'seasons' )->all(), 'name', 'id' );
		$list    = array_map( fn( $p ) => $this->summary( $p, $seasons ), array_values( array_filter( $all, fn( $p ) => 'draft' !== $p['status'] || $this->edits() ) ) );
		return [
			'current'  => $current ? $this->detail( (int) $current['id'] )['plan'] : null,
			'versions' => $list,
			'can_edit' => $this->edits(),
			'can_skills' => SkillLibrary::may_create( $this->ctx ),
			'templates' => $this->edits() ? $this->template_list() : [],
			'can_adopt' => $this->ctx->can( 'meeting.manage' ),
		];
	}

	private function summary( array $p, array $seasons ): array {
		return [ 'id' => (int) $p['id'], 'title' => $p['title'], 'status' => $p['status'], 'season' => $p['season_id'] ? ( $seasons[ (int) $p['season_id'] ] ?? null ) : null, 'adopted_at' => $p['adopted_at'], 'updated_at' => $p['updated_at'] ];
	}

	public function detail( int $id, array $extra = [] ): array {
		$p        = $this->plan( $id );
		$cats     = $this->categories();
		$types    = $this->types();
		$tmap     = array_column( $types, null, 'id' );
		$rows     = $this->ctx->repo( 'plan_skills' )->all( [ 'plan_id' => $id ], [ 'orderby' => 'sort' ] );
		$byid     = array_column( $rows, null, 'id' );
		$origs    = array_values( array_filter( $rows, static fn( $s ) => ! $s['repeats_of'] && $s['skill_id'] ) );
		$bylib    = array_column( $origs, null, 'skill_id' );
		$rel      = SkillLibrary::relations( $origs, 'skill_id' );
		$names    = 'draft' === $p['status'] && $this->edits() ? array_map( 'strval', array_column( SkillLibrary::shared_rows( $this->ctx ), 'title', 'id' ) ) : [];
		$skills   = array_map( fn( $s ) => $this->present_skill( $s, $byid, $tmap, $rel, $bylib, $names ), $rows );
		$decision = null;
		$season   = $p['season_id'] ? $this->ctx->repo( 'seasons' )->find( (int) $p['season_id'] ) : null;
		$acked    = 'adopted' === $p['status'] && $this->ctx->user ? (bool) $this->ctx->repo( 'plan_acks' )->count( [ 'plan_id' => $id, 'user_id' => $this->ctx->user ] ) : false;
		return [
			'plan' => [
				'id'          => $id,
				'title'       => $p['title'],
				'status'      => $p['status'],
				'season'      => $season ? [ 'id' => (int) $season['id'], 'name' => $season['name'] ] : null,
				'adopted_at'  => $p['adopted_at'],
				'decision'    => $decision ? [ 'id' => (int) $decision['id'], 'ref' => $decision['ref'] ] : null,
				'imported'    => (bool) $p['source_file'],
				'pdf_url'     => \OBC\Infrastructure\Pdf::available() ? add_query_arg( '_wpnonce', wp_create_nonce( 'wp_rest' ), rest_url( "obc/v1/clubs/{$this->ctx->club}/plan/{$id}/pdf" ) ) : null,
				'chapters'    => array_map( static fn( $c ) => [ 'id' => (int) $c['id'], 'kind' => $c['kind'], 'title' => $c['title'], 'body' => self::html( (string) $c['body'] ) ], $this->ctx->repo( 'plan_chapters' )->all( [ 'plan_id' => $id ], [ 'orderby' => 'sort' ] ) ),
				'categories'  => array_map( static fn( $c ) => [ 'id' => (int) $c['id'], 'name' => $c['name'], 'age_min' => (int) $c['age_min'], 'age_max' => (int) $c['age_max'] ], $cats ),
				'types'       => array_map( static fn( $t ) => [ 'id' => (int) $t['id'], 'name' => $t['name'], 'color' => $t['color'] ], $types ),
				'skills'      => $skills,
				'library'     => 'draft' === $p['status'] && $this->edits() ? ( new SkillLibrary( $this->ctx ) )->brief() : [],
				'needs_ack'   => 'adopted' === $p['status'] && ! $acked && in_array( $this->ctx->user, $this->ack_users(), true ),
				'acked'       => $acked,
				'perms'       => [ 'edit' => 'draft' === $p['status'] && $this->edits(), 'adopt' => 'draft' === $p['status'] && $this->ctx->can( 'meeting.manage' ) ],
			],
		] + $extra;
	}

	private ?array $locked_ids = null;

	/** Library skills of the central bank in this workspace (the coach cannot change their content). */
	private function locked_skill( int $lid ): bool {
		if ( null === $this->locked_ids ) {
			$lib              = new SkillLibrary( $this->ctx );
			$this->locked_ids = [];
			foreach ( $this->ctx->repo( 'skill_library' )->all() as $r ) {
				if ( $lib->locked( $r ) ) {
					$this->locked_ids[ (int) $r['id'] ] = true;
				}
			}
		}
		return isset( $this->locked_ids[ $lid ] );
	}

	private function present_skill( array $s, array $byid, array $tmap, array $rel = [], array $bylib = [], array $names = [] ): array {
		$orig = $s['repeats_of'] ? ( $byid[ (int) $s['repeats_of'] ] ?? null ) : null;
		$src  = $orig ?: $s; // a repetition always shows the original's content
		$type = $src['type_id'] ? ( $tmap[ (int) $src['type_id'] ] ?? null ) : null;
		$related = [];
		foreach ( array_keys( $rel[ (int) $src['skill_id'] ] ?? [] ) as $x ) {
			if ( isset( $bylib[ $x ] ) ) {
				$related[] = [ 'id' => (int) $bylib[ $x ]['id'], 'library_id' => $x, 'title' => $bylib[ $x ]['title'] ];
			} elseif ( isset( $names[ $x ] ) ) {
				$related[] = [ 'id' => null, 'library_id' => $x, 'title' => $names[ $x ] ];
			}
		}
		usort( $related, static fn( $a, $b ) => strcasecmp( $a['title'], $b['title'] ) );
		return [
			'id'          => (int) $s['id'],
			'category_id' => (int) $s['category_id'],
			'repeats_of'  => $orig ? (int) $orig['id'] : null,
			'library_id'  => $src['skill_id'] ? (int) $src['skill_id'] : null,
			'title'       => $src['title'],
			'type'        => $type ? [ 'id' => (int) $type['id'], 'name' => $type['name'], 'color' => $type['color'] ] : null,
			'tags'        => array_values( array_filter( array_map( 'trim', explode( ',', (string) $src['tags'] ) ) ) ),
			'description' => (string) $src['description'],
			'points'      => SkillMedia::points_out( $src['points'] ),
			'media'       => SkillMedia::present( SkillMedia::decode( $src['media'] ), "obc/v1/clubs/{$this->ctx->club}/plan/skills/" . (int) $src['id'] ),
			'related'     => $related,
			'locked'      => $src['skill_id'] ? $this->locked_skill( (int) $src['skill_id'] ) : false,
			'accent'      => $s['accent'] ?: null,
			'sort'        => (int) $s['sort'],
		];
	}

	/** Users who confirm reading: trainers of the club. */
	private function ack_users(): array {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT wp_user_id FROM ' . Db::table( 'club_memberships' ) . " WHERE club_id = %d AND role_key = 'trainer' AND status = 'active'", $this->ctx->club ) ) ?: [] );
	}

	/* ---------- versions ---------- */

	/** POST plan {season_id?, from_id?, title?}: a new draft, copied from a version or from the default chapters. */
	public function create( array $in ): array {
		if ( ! $this->edits() ) {
			throw ApiException::forbidden();
		}
		$from   = Input::int( $in, 'from_id' ) ?: null;
		$tkey   = Input::str( $in, 'template', 60 );
		$tpl    = BasisTemplate::KEY === $tkey ? BasisTemplate::get( $this->ctx ) : ( $tkey && ContentI18n::nbb() ? ( self::templates( $this->ctx )[ $tkey ] ?? null ) : null );
		if ( $tkey && ! $tpl ) {
			throw ApiException::invalid( 'unknown_template', __( 'Dit sjabloon bestaat niet (meer).', 'online-basketball-coach' ) );
		}
		if ( $tpl ) {
			$from = null;
		}
		$season = Input::int( $in, 'season_id' ) ? $this->ctx->repo( 'seasons' )->get( Input::int( $in, 'season_id' ) ) : \OBC\Domain\Core\SeasonService::current( $this->ctx );
		$title  = Input::str( $in, 'title', 160 ) ?: ( $tpl ? mb_substr( sprintf( (string) $tpl['title'], $season['name'] ?? '' ), 0, 160 ) : sprintf( __( 'Technisch opleidingsplan %s', 'online-basketball-coach' ), $season['name'] ?? '' ) );
		// A copy keeps the template of its source, so season planning keeps the Masterplan blocks.
		$tkey   = $tpl ? (string) $tpl['key'] : ( $from ? ( $this->plan( $from )['template_key'] ?? null ) : null );
		$id     = Db::transaction(
			function () use ( $from, $season, $title, $tpl, $tkey ) {
				$id = $this->ctx->repo( 'plans' )->insert( [ 'season_id' => $season ? (int) $season['id'] : null, 'title' => $title, 'status' => 'draft', 'based_on_id' => $from, 'template_key' => $tkey ?: null, 'created_by' => $this->ctx->user ] );
				if ( $tpl ) {
					foreach ( array_values( (array) ( $tpl['chapters'] ?? [] ) ) as $n => $c ) {
						$this->ctx->repo( 'plan_chapters' )->insert( [ 'plan_id' => $id, 'kind' => 'skills' === ( $c['kind'] ?? '' ) ? 'skills' : 'text', 'title' => mb_substr( (string) $c['title'], 0, 160 ), 'body' => (string) ( $c['body'] ?? '' ), 'sort' => $n + 1 ] );
					}
				} elseif ( $from ) {
					$this->copy( $this->plan( $from ), $id );
				} else {
					foreach ( self::default_chapters() as $n => [ $kind, $t ] ) {
						$this->ctx->repo( 'plan_chapters' )->insert( [ 'plan_id' => $id, 'kind' => $kind, 'title' => $t, 'body' => '', 'sort' => $n + 1 ] );
					}
				}
				return $id;
			}
		);
		AuditLogger::log( $this->ctx->club, 'plan.created', 'plan', $id, [ 'from' => $from, 'template' => $tpl ? $tpl['key'] : null ] );
		if ( $tpl ) {
			return $this->detail( $id, [ 'notice' => BasisTemplate::KEY === $tpl['key'] ? $this->apply_basis( $id, $tpl ) : $this->apply_template( $id, $tpl ) ] );
		}
		return $this->detail( $id );
	}

	private function copy( array $from, int $to ): void {
		foreach ( $this->ctx->repo( 'plan_chapters' )->all( [ 'plan_id' => (int) $from['id'] ], [ 'orderby' => 'sort' ] ) as $c ) {
			$this->ctx->repo( 'plan_chapters' )->insert( [ 'plan_id' => $to, 'kind' => $c['kind'], 'title' => $c['title'], 'body' => $c['body'], 'sort' => $c['sort'] ] );
		}
		$map  = [];
		$rows = $this->ctx->repo( 'plan_skills' )->all( [ 'plan_id' => (int) $from['id'] ], [ 'orderby' => 'id' ] );
		foreach ( array_merge( array_filter( $rows, static fn( $s ) => ! $s['repeats_of'] ), array_filter( $rows, static fn( $s ) => $s['repeats_of'] ) ) as $s ) {
			$data = array_intersect_key( $s, array_flip( [ 'skill_id', 'category_id', 'type_id', 'title', 'tags', 'description', 'points', 'media', 'related', 'accent', 'sort' ] ) );
			if ( $s['repeats_of'] ) {
				if ( ! isset( $map[ (int) $s['repeats_of'] ] ) ) {
					continue;
				}
				$data['repeats_of'] = $map[ (int) $s['repeats_of'] ];
			}
			$map[ (int) $s['id'] ] = $this->ctx->repo( 'plan_skills' )->insert( [ 'plan_id' => $to ] + $data );
		}
		( new SkillLibrary( $this->ctx ) )->sync_plan( $to );
	}

	public function update( int $id, array $in ): array {
		$this->draft( $id );
		$title = Input::str( $in, 'title', 160 );
		if ( '' === $title ) {
			throw ApiException::invalid( 'required', __( 'Geef het plan een titel.', 'online-basketball-coach' ), [ 'field' => 'title' ] );
		}
		$this->ctx->repo( 'plans' )->update( $id, [ 'title' => $title ] );
		return $this->detail( $id );
	}

	public function delete( int $id ): array {
		$this->draft( $id );
		foreach ( [ 'plan_chapters', 'plan_skills' ] as $t ) {
			$this->ctx->repo( $t )->delete_where( [ 'plan_id' => $id ] );
		}
		$this->ctx->repo( 'plans' )->delete( $id );
		ExerciseService::purge_template( $this->ctx, $id );
		[ $gone, $kept ] = $this->purge_template_skills( $id );
		AuditLogger::log( $this->ctx->club, 'plan.deleted', 'plan', $id, [ 'skills_removed' => $gone, 'skills_kept' => $kept ] );
		$notice = $gone || $kept ? trim(
			( $gone ? sprintf( /* translators: %d: number of skills */ _n( '%d vaardigheid uit het sjabloon is ook verwijderd.', '%d vaardigheden uit het sjabloon zijn ook verwijderd.', $gone, 'online-basketball-coach' ), $gone ) : '' ) . ' ' .
			( $kept ? sprintf( /* translators: %d: number of skills */ _n( '%d aangepaste of gebruikte vaardigheid blijft in je bibliotheek.', '%d aangepaste of gebruikte vaardigheden blijven in je bibliotheek.', $kept, 'online-basketball-coach' ), $kept ) : '' )
		) : null;
		return [ 'deleted' => true, 'notice' => $notice ];
	}

	/**
	 * Skills a template put in the library with this draft: removed when unchanged (same fingerprint) and not used
	 * elsewhere (another plan, the season planning, an exercise or a play). The rest stays, as the coach's own skill.
	 *
	 * @return array{0:int,1:int} removed, kept
	 */
	private function purge_template_skills( int $plan_id ): array {
		$lib  = $this->ctx->repo( 'skill_library' );
		$gone = 0;
		$kept = 0;
		$used = static function ( Context $ctx, int $lid ): bool {
			if ( $ctx->repo( 'plan_skills' )->count( [ 'skill_id' => $lid ] ) || $ctx->repo( 'season_skills' )->count( [ 'skill_id' => $lid ] ) ) {
				return true;
			}
			foreach ( [ 'exercises', 'plays' ] as $t ) {
				foreach ( $ctx->repo( $t )->all( [], [ 'raw' => [ 'skill_ids IS NOT NULL', [] ] ] ) as $r ) {
					if ( in_array( $lid, SkillLibrary::ids( $r['skill_ids'] ), true ) ) {
						return true;
					}
				}
			}
			return false;
		};
		$skills = new SkillLibrary( $this->ctx );
		foreach ( $lib->all( [ 'origin_plan_id' => $plan_id ] ) as $s ) {
			$lid = (int) $s['id'];
			if ( SkillLibrary::content_hash( $s ) === (string) $s['origin_hash'] && ! $used( $this->ctx, $lid ) ) {
				$skills->delete( $lid );
				++$gone;
			} else {
				$lib->update( $lid, [ 'origin_plan_id' => null, 'origin_hash' => null ] );
				++$kept;
			}
		}
		return [ $gone, $kept ];
	}

	/** POST plan/{id}/adopt: previous version archived, trainers asked to confirm. */
	public function adopt( int $id ): array {
		$this->ctx->need( 'meeting.manage' );
		$p = $this->draft( $id );
		Db::transaction(
			function () use ( $id ) {
				global $wpdb;
				$wpdb->update( Db::table( 'plans' ), [ 'status' => 'archived', 'updated_at' => Db::now() ], [ 'club_id' => $this->ctx->club, 'status' => 'adopted' ] );
				$this->ctx->repo( 'plans' )->update( $id, [ 'status' => 'adopted', 'adopted_at' => Db::now(), 'adopted_by' => $this->ctx->user ] );
			}
		);
		AuditLogger::log( $this->ctx->club, 'plan.adopted', 'plan', $id );
		return $this->detail( $id, [ 'notice' => __( 'Vastgesteld. De vorige versie is gearchiveerd.', 'online-basketball-coach' ) ] );
	}

	public function acknowledge( int $id ): array {
		$p = $this->plan( $id );
		if ( 'adopted' !== $p['status'] ) {
			throw ApiException::conflict( 'not_adopted', __( 'Alleen het vastgestelde plan kun je bevestigen.', 'online-basketball-coach' ) );
		}
		if ( ! $this->ctx->repo( 'plan_acks' )->count( [ 'plan_id' => $id, 'user_id' => $this->ctx->user ] ) ) {
			$this->ctx->repo( 'plan_acks' )->insert( [ 'plan_id' => $id, 'user_id' => $this->ctx->user, 'acked_at' => Db::now() ] );
			AuditLogger::log( $this->ctx->club, 'plan.acknowledged', 'plan', $id );
		}
		return $this->detail( $id );
	}

	/* ---------- chapters ---------- */

	public function add_chapter( int $id, array $in ): array {
		$this->draft( $id );
		$title = Input::str( $in, 'title', 160 );
		if ( '' === $title ) {
			throw ApiException::invalid( 'required', __( 'Geef het hoofdstuk een titel.', 'online-basketball-coach' ), [ 'field' => 'title' ] );
		}
		$max = max( array_merge( [ 0 ], array_map( 'intval', array_column( $this->ctx->repo( 'plan_chapters' )->all( [ 'plan_id' => $id ] ), 'sort' ) ) ) );
		$this->ctx->repo( 'plan_chapters' )->insert( [ 'plan_id' => $id, 'kind' => 'text', 'title' => $title, 'body' => \OBC\Infrastructure\Html::clean( mb_substr( (string) ( $in['body'] ?? '' ), 0, 200000 ) ), 'sort' => $max + 1 ] );
		$this->touch( $id );
		return $this->detail( $id );
	}

	public function update_chapter( int $id, int $cid, array $in ): array {
		$this->draft( $id );
		$repo = $this->ctx->repo( 'plan_chapters' );
		$c    = $repo->get( $cid );
		if ( (int) $c['plan_id'] !== $id ) {
			throw ApiException::not_found();
		}
		$data = [];
		if ( array_key_exists( 'title', $in ) ) {
			$data['title'] = Input::str( $in, 'title', 160 ) ?: $c['title'];
		}
		if ( array_key_exists( 'body', $in ) ) {
			$data['body'] = \OBC\Infrastructure\Html::clean( mb_substr( (string) $in['body'], 0, 200000 ) );
		}
		$repo->update( $cid, $data );
		if ( isset( $in['position'] ) ) {
			$list = array_values( array_filter( $repo->all( [ 'plan_id' => $id ], [ 'orderby' => 'sort' ] ), static fn( $x ) => (int) $x['id'] !== $cid ) );
			array_splice( $list, max( 0, min( count( $list ), (int) $in['position'] ) ), 0, [ $c ] );
			foreach ( $list as $n => $row ) {
				$repo->update( (int) $row['id'], [ 'sort' => $n + 1 ] );
			}
		}
		$this->touch( $id );
		return $this->detail( $id );
	}

	public function remove_chapter( int $id, int $cid ): array {
		$this->draft( $id );
		$c = $this->ctx->repo( 'plan_chapters' )->get( $cid );
		if ( (int) $c['plan_id'] !== $id ) {
			throw ApiException::not_found();
		}
		if ( 'skills' === $c['kind'] ) {
			throw ApiException::conflict( 'skills_chapter', __( 'De opleidingslijn kun je niet verwijderen. Laat hem leeg als je hem niet gebruikt.', 'online-basketball-coach' ) );
		}
		$this->ctx->repo( 'plan_chapters' )->delete( $cid );
		return $this->detail( $id );
	}

	/* ---------- skills ---------- */

	private function category_rank( int $category_id ): array {
		foreach ( $this->categories() as $n => $c ) {
			if ( (int) $c['id'] === $category_id ) {
				return [ $n, $c ];
			}
		}
		throw ApiException::invalid( 'category', __( 'Kies een van je leeftijdscategorieën.', 'online-basketball-coach' ), [ 'field' => 'category_id' ] );
	}

	private function skill_fields( array $in, bool $create ): array {
		return ( new SkillLibrary( $this->ctx ) )->fields( $in, $create );
	}

	/** The row of a library skill in a plan (not a repetition). */
	private function original( int $id, int $lid ): ?array {
		foreach ( $this->ctx->repo( 'plan_skills' )->all( [ 'plan_id' => $id, 'skill_id' => $lid ] ) as $s ) {
			if ( ! $s['repeats_of'] ) {
				return $s;
			}
		}
		return null;
	}

	private function place( int $id, int $lid, int $cid ): int {
		$row = $this->ctx->repo( 'skill_library' )->get( $lid );
		SkillLibrary::assert_shared( $row );
		return $this->ctx->repo( 'plan_skills' )->insert( [ 'plan_id' => $id, 'skill_id' => $lid, 'category_id' => $cid, 'sort' => 999 ] + array_intersect_key( $row, array_flip( SkillLibrary::CONTENT ) ) );
	}

	/** Move a skill or a repetition to another age category. */
	private function move( array $s, int $cid ): void {
		$repo     = $this->ctx->repo( 'plan_skills' );
		[ $rank ] = $this->category_rank( $cid );
		if ( $s['repeats_of'] ) {
			[ $orank ] = $this->category_rank( (int) $repo->get( (int) $s['repeats_of'] )['category_id'] );
			if ( $rank <= $orank ) {
				throw ApiException::conflict( 'repeat_not_later', __( 'Een herhaling staat in een latere leeftijdscategorie dan de vaardigheid zelf.', 'online-basketball-coach' ) );
			}
			if ( $repo->count( [ 'repeats_of' => (int) $s['repeats_of'], 'category_id' => $cid ] ) ) {
				throw ApiException::conflict( 'already_repeated', __( 'Deze vaardigheid wordt in die categorie al herhaald.', 'online-basketball-coach' ) );
			}
		} else {
			// Repetitions that would no longer come later are dropped.
			foreach ( $repo->all( [ 'repeats_of' => (int) $s['id'] ] ) as $r ) {
				if ( $this->category_rank( (int) $r['category_id'] )[0] <= $rank ) {
					$repo->delete( (int) $r['id'] );
				}
			}
		}
		$repo->update( (int) $s['id'], [ 'category_id' => $cid ] );
	}

	/** POST skills {category_id, skill_id}: a library skill into the plan. Without skill_id the content first becomes a new library skill. */
	public function add_skill( int $id, array $in ): array {
		$this->draft( $id );
		$cid = Input::int( $in, 'category_id' );
		$this->category_rank( $cid );
		$this->types();
		$lid = Input::int( $in, 'skill_id' );
		if ( $lid && $this->original( $id, $lid ) ) {
			throw ApiException::conflict( 'already_in_plan', __( 'Deze vaardigheid staat al in het plan. Versleep hem of voeg een herhaling toe.', 'online-basketball-coach' ) );
		}
		if ( ! $lid ) {
			try {
				$lid = ( new SkillLibrary( $this->ctx ) )->insert( $in );
			} catch ( ApiException $e ) {
				if ( 'skill_exists' !== $e->error_code ) {
					throw $e;
				}
				$have = (int) ( $e->details['skill_id'] ?? 0 );
				/* translators: %s: skill name */
				throw ApiException::conflict( 'skill_exists', sprintf( $this->original( $id, $have ) ? __( '"%s" staat al in dit plan. Voeg een herhaling toe of versleep de vaardigheid.', 'online-basketball-coach' ) : __( '"%s" staat al in de bibliotheek. Kies de vaardigheid bij "Uit de bibliotheek".', 'online-basketball-coach' ), Input::str( $in, 'title', 160 ) ), [ 'skill_id' => $have ] );
			}
		}
		$sid = $this->place( $id, $lid, $cid );
		AuditLogger::log( $this->ctx->club, 'plan.skill_added', 'plan', $id, [ 'skill_id' => $sid ] );
		$this->touch( $id );
		return $this->detail( $id, [ 'skill_id' => $sid ] );
	}

	/**
	 * POST cells {skill_id, category_id, on}: one cell of the matrix (library skill × age category). On: start there
	 * when the skill is not in the plan yet, a repetition when it lies later than the start, a move of the start when
	 * it lies earlier. Off: the repetition goes, or (on the start) the skill with its repetitions.
	 */
	public function cell( int $id, array $in ): array {
		$this->draft( $id );
		$lid = Input::int( $in, 'skill_id' );
		$cid = Input::int( $in, 'category_id' );
		$this->ctx->repo( 'skill_library' )->get( $lid );
		[ $rank ] = $this->category_rank( $cid );
		$repo     = $this->ctx->repo( 'plan_skills' );
		$o        = $this->original( $id, $lid );
		$on       = ! empty( $in['on'] );
		if ( ! $o ) {
			if ( $on ) {
				$this->place( $id, $lid, $cid );
			}
		} else {
			$orank = $this->category_rank( (int) $o['category_id'] )[0];
			$rep   = current( array_filter( $repo->all( [ 'repeats_of' => (int) $o['id'] ] ), static fn( $r ) => (int) $r['category_id'] === $cid ) ) ?: null;
			if ( $on && $rank < $orank ) {
				$this->move( $o, $cid );
			} elseif ( $on && $rank > $orank && ! $rep ) {
				$repo->insert( [ 'plan_id' => $id, 'category_id' => $cid, 'repeats_of' => (int) $o['id'], 'sort' => 999 ] );
			} elseif ( ! $on && $rep ) {
				$repo->delete( (int) $rep['id'] );
			} elseif ( ! $on && $rank === $orank ) {
				$repo->delete_where( [ 'repeats_of' => (int) $o['id'] ] );
				$repo->delete( (int) $o['id'] );
			}
		}
		$this->touch( $id );
		return $this->detail( $id );
	}

	/** Exactly this placement of a library skill in a draft: start $cid (null = out of the plan) and repetitions in $repeat. */
	public function set_placement( int $id, int $lid, ?int $cid, array $repeat ): void {
		$this->draft( $id );
		$this->ctx->repo( 'skill_library' )->get( $lid );
		$repo = $this->ctx->repo( 'plan_skills' );
		$o    = $this->original( $id, $lid );
		if ( ! $cid ) {
			if ( $o ) {
				$repo->delete_where( [ 'repeats_of' => (int) $o['id'] ] );
				$repo->delete( (int) $o['id'] );
			}
			$this->touch( $id );
			return;
		}
		[ $rank ] = $this->category_rank( $cid );
		$want     = [];
		foreach ( $repeat as $r ) {
			if ( $this->category_rank( (int) $r )[0] > $rank ) {
				$want[] = (int) $r;
			}
		}
		if ( ! $o ) {
			$o = $repo->get( $this->place( $id, $lid, $cid ) );
		} elseif ( (int) $o['category_id'] !== $cid ) {
			$this->move( $o, $cid );
		}
		foreach ( $repo->all( [ 'repeats_of' => (int) $o['id'] ] ) as $r ) {
			if ( ! in_array( (int) $r['category_id'], $want, true ) ) {
				$repo->delete( (int) $r['id'] );
			}
		}
		foreach ( $want as $r ) {
			if ( ! $repo->count( [ 'repeats_of' => (int) $o['id'], 'category_id' => $r ] ) ) {
				$repo->insert( [ 'plan_id' => $id, 'category_id' => $r, 'repeats_of' => (int) $o['id'], 'sort' => 999 ] );
			}
		}
		$this->touch( $id );
	}

	/** For the csv import: start in $cid (add or move there) plus repetitions; ranks are checked by the caller. */
	public function link( int $id, int $lid, int $cid, array $repeat ): void {
		$this->draft( $id );
		$repo = $this->ctx->repo( 'plan_skills' );
		$o    = $this->original( $id, $lid );
		if ( ! $o ) {
			$o = $repo->get( $this->place( $id, $lid, $cid ) );
		} elseif ( (int) $o['category_id'] !== $cid ) {
			$this->move( $o, $cid );
		}
		foreach ( $repeat as $r ) {
			if ( ! $repo->count( [ 'repeats_of' => (int) $o['id'], 'category_id' => (int) $r ] ) ) {
				$repo->insert( [ 'plan_id' => $id, 'category_id' => (int) $r, 'repeats_of' => (int) $o['id'], 'sort' => 999 ] );
			}
		}
		$this->touch( $id );
	}

	private function skill( int $id, int $sid ): array {
		$s = $this->ctx->repo( 'plan_skills' )->get( $sid );
		if ( (int) $s['plan_id'] !== $id ) {
			throw ApiException::not_found();
		}
		return $s;
	}

	/** PATCH skills/{sid}: content (originals only), accent (repetitions), category_id (move), position within the column. */
	public function update_skill( int $id, int $sid, array $in ): array {
		$this->draft( $id );
		$repo = $this->ctx->repo( 'plan_skills' );
		$s    = $this->skill( $id, $sid );
		$data = [];
		if ( ! $s['repeats_of'] ) {
			$fields = $this->skill_fields( $in, false );
			$lib_row = $s['skill_id'] ? $this->ctx->repo( 'skill_library' )->find( (int) $s['skill_id'] ) : null;
			if ( $fields && $lib_row && ( new SkillLibrary( $this->ctx ) )->locked( $lib_row ) ) {
				throw new ApiException( 'central_skill', __( 'Deze vaardigheid komt uit de centrale bank; alleen de sitebeheerder kan haar aanpassen.', 'online-basketball-coach' ), 403 );
			}
			if ( $fields && $lib_row ) {
				( new SkillLibrary( $this->ctx ) )->update_content( (int) $s['skill_id'], $fields ); // also updates this draft
			} else {
				$data = $fields;
			}
		}
		if ( array_key_exists( 'accent', $in ) ) {
			$data['accent'] = Input::str( $in, 'accent', 255 ) ?: null;
		}
		if ( $data ) {
			$repo->update( $sid, $data );
		}
		if ( isset( $in['category_id'] ) && (int) $in['category_id'] !== (int) $s['category_id'] ) {
			$this->move( $s, (int) $in['category_id'] );
		}
		if ( isset( $in['position'] ) ) {
			$cat  = (int) ( $in['category_id'] ?? $s['category_id'] );
			$list = array_values( array_filter( $repo->all( [ 'plan_id' => $id, 'category_id' => $cat ], [ 'orderby' => 'sort' ] ), static fn( $x ) => (int) $x['id'] !== $sid ) );
			array_splice( $list, max( 0, min( count( $list ), (int) $in['position'] ) ), 0, [ [ 'id' => $sid ] ] );
			foreach ( $list as $n => $row ) {
				$repo->update( (int) $row['id'], [ 'sort' => $n + 1 ] );
			}
		}
		$this->touch( $id );
		return $this->detail( $id );
	}

	/** POST skills/{sid}/repeat {category_id, accent}: repetition in a later age category. */
	public function repeat_skill( int $id, int $sid, array $in ): array {
		$this->draft( $id );
		$s = $this->skill( $id, $sid );
		if ( $s['repeats_of'] ) {
			throw ApiException::conflict( 'repeat_of_repeat', __( 'Herhaal de vaardigheid zelf, niet een herhaling.', 'online-basketball-coach' ) );
		}
		$cid = Input::int( $in, 'category_id' );
		if ( $this->category_rank( $cid )[0] <= $this->category_rank( (int) $s['category_id'] )[0] ) {
			throw ApiException::conflict( 'repeat_not_later', __( 'Een herhaling staat in een latere leeftijdscategorie dan de vaardigheid zelf.', 'online-basketball-coach' ) );
		}
		if ( $this->ctx->repo( 'plan_skills' )->count( [ 'repeats_of' => $sid, 'category_id' => $cid ] ) ) {
			throw ApiException::conflict( 'already_repeated', __( 'Deze vaardigheid wordt in die categorie al herhaald.', 'online-basketball-coach' ) );
		}
		$this->ctx->repo( 'plan_skills' )->insert( [ 'plan_id' => $id, 'category_id' => $cid, 'repeats_of' => $sid, 'accent' => Input::str( $in, 'accent', 255 ) ?: null, 'sort' => 999 ] );
		$this->touch( $id );
		return $this->detail( $id );
	}

	public function remove_skill( int $id, int $sid ): array {
		$this->draft( $id );
		$s = $this->skill( $id, $sid );
		$this->ctx->repo( 'plan_skills' )->delete_where( [ 'repeats_of' => $sid ] );
		$this->ctx->repo( 'plan_skills' )->delete( $sid );
		AuditLogger::log( $this->ctx->club, 'plan.skill_removed', 'plan', $id, [ 'skill_id' => $sid, 'title' => $s['title'] ] );
		return $this->detail( $id );
	}

	/** Media of a plan skill: through the library when it is linked, otherwise on the plan row itself. */
	private function edit_media( int $id, int $sid, callable $fn ): array {
		$this->draft( $id );
		$s = $this->skill( $id, $sid );
		if ( $s['repeats_of'] ) {
			throw ApiException::conflict( 'repeat', __( 'Een herhaling toont de afbeeldingen en video’s van de vaardigheid zelf.', 'online-basketball-coach' ) );
		}
		if ( $s['skill_id'] && $this->ctx->repo( 'skill_library' )->find( (int) $s['skill_id'] ) ) {
			( new SkillLibrary( $this->ctx ) )->edit_media( (int) $s['skill_id'], $fn );
		} else {
			$this->ctx->repo( 'plan_skills' )->update( $sid, [ 'media' => SkillMedia::encode( $fn( SkillMedia::decode( $s['media'] ) ) ) ] );
		}
		$this->touch( $id );
		return $this->detail( $id );
	}

	/** POST skills/{sid}/media: an image (file) or a video ({url}). */
	public function add_media( int $id, int $sid, ?array $file, array $in ): array {
		$this->draft( $id );
		$this->skill( $id, $sid );
		$item = SkillMedia::from_request( $this->ctx->club, $file, $in );
		return $this->edit_media( $id, $sid, static fn( $l ) => SkillMedia::add( $l, $item ) );
	}

	public function remove_media( int $id, int $sid, int $n ): array {
		return $this->edit_media( $id, $sid, static fn( $l ) => SkillMedia::remove( $l, $n ) );
	}

	public function move_media( int $id, int $sid, int $n, array $in ): array {
		return $this->edit_media( $id, $sid, static fn( $l ) => SkillMedia::move( $l, $n, Input::int( $in, 'position' ) ) );
	}

	public function media( int $sid, int $n ): void {
		$s = $this->ctx->repo( 'plan_skills' )->get( $sid );
		$this->plan( (int) $s['plan_id'] );
		SkillMedia::stream( $this->ctx->club, SkillMedia::decode( $s['media'] ), $n, $s['title'] );
	}

	/* ---------- skill types ---------- */

	public function save_type( ?int $tid, array $in ): array {
		if ( ! $this->edits() ) {
			throw ApiException::forbidden();
		}
		$name  = Input::str( $in, 'name', 60 );
		$color = sanitize_hex_color( (string) ( $in['color'] ?? '' ) ) ?: '#5b6b78';
		if ( '' === $name ) {
			throw ApiException::invalid( 'required', __( 'Geef de categorie een naam.', 'online-basketball-coach' ), [ 'field' => 'name' ] );
		}
		$repo = $this->ctx->repo( 'plan_skill_types' );
		$tid ? $repo->update( (int) $repo->get( $tid )['id'], [ 'name' => $name, 'color' => $color ] ) : $repo->insert( [ 'name' => $name, 'color' => $color, 'sort' => $repo->count() + 1 ] );
		return [ 'types' => array_map( static fn( $t ) => [ 'id' => (int) $t['id'], 'name' => $t['name'], 'color' => $t['color'] ], $this->types() ) ];
	}

	public function delete_type( int $tid ): array {
		if ( ! $this->edits() ) {
			throw ApiException::forbidden();
		}
		$this->ctx->repo( 'plan_skill_types' )->get( $tid );
		global $wpdb;
		$wpdb->update( Db::table( 'plan_skills' ), [ 'type_id' => null ], [ 'club_id' => $this->ctx->club, 'type_id' => $tid ] );
		$wpdb->update( Db::table( 'skill_library' ), [ 'type_id' => null ], [ 'club_id' => $this->ctx->club, 'type_id' => $tid ] );
		$this->ctx->repo( 'plan_skill_types' )->delete( $tid );
		return [ 'types' => array_map( static fn( $t ) => [ 'id' => (int) $t['id'], 'name' => $t['name'], 'color' => $t['color'] ], $this->types() ) ];
	}

	/** Chapter text as HTML. Older chapters (and imports) are plain text: blank lines become paragraphs, single newlines a <br>. */
	public static function html( string $body ): string {
		if ( '' === trim( $body ) ) {
			return '';
		}
		if ( preg_match( '#<(p|h[2-4]|ul|ol|table|blockquote|br)\b#i', $body ) ) {
			return $body;
		}
		$paras = preg_split( "/\n\s*\n/", trim( str_replace( "\r", '', $body ) ) );
		return implode( '', array_map( static fn( $x ) => '<p>' . nl2br( esc_html( trim( $x ) ), false ) . '</p>', $paras ) );
	}
}
