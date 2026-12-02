<?php
namespace OBC\Domain\Plans;

use OBC\Infrastructure\ApiException;
use OBC\Infrastructure\Audit\AuditLogger;
use OBC\Infrastructure\Authorization\Policy;
use OBC\Infrastructure\Context;
use OBC\Infrastructure\Input;

defined( 'ABSPATH' ) || exit;

/**
 * Skill library of a club: every skill once, reused by each version of the training plan. A plan keeps a copy of the
 * content it shows. Drafts follow the library (an edit here updates every draft that uses the skill); adopted and
 * archived versions keep the content they were adopted with. Names are unique per club, so a csv import can match
 * on them. The TC (document.write) manages the library: plan placement, import, categories and every shared skill.
 * Everyone who trains a team also adds skills, like exercises: a new skill is shared with the club, with the maker's
 * name, unless the maker ticks "not shared"; then only he sees it. A trainer edits his own skills. A skill that is not
 * shared never goes into a training plan or season planning.
 */
final class SkillLibrary {

	public const CONTENT  = [ 'type_id', 'title', 'tags', 'description', 'points', 'media', 'related' ];
	public const MAX_ROWS = 500;

	/** A description for a pdf: HTML from the editor (cleaned again), or older plain text with line breaks. */
	public static function description_html( $text ): string {
		$text = (string) $text;
		if ( '' === trim( $text ) ) {
			return '';
		}
		return preg_match( '/<[a-z][\s\S]*>/i', $text ) ? \OBC\Infrastructure\Html::clean( $text ) : nl2br( esc_html( $text ) );
	}

	public function __construct( private Context $ctx ) {}

	/** The TC: manages the library and the plan. */
	private function curator(): bool {
		return $this->ctx->can( 'document.write' );
	}

	private function need(): void {
		if ( ! $this->curator() ) {
			throw ApiException::forbidden();
		}
	}

	/** Who may add skills: the TC and everyone who trains a team (as with exercises). */
	public static function may_create( Context $ctx ): bool {
		return ExerciseService::may_create( $ctx );
	}

	private function need_create(): void {
		if ( ! self::may_create( $this->ctx ) ) {
			throw ApiException::forbidden();
		}
	}

	private function mine( array $r ): bool {
		return $this->ctx->user && (int) ( $r['created_by'] ?? 0 ) === (int) $this->ctx->user;
	}

	public static function shared( array $r ): bool {
		return ! array_key_exists( 'shared', $r ) || (int) $r['shared'];
	}

	private function visible( array $r ): bool {
		return self::shared( $r ) || $this->mine( $r );
	}

	/** The maker edits his own skill; the TC edits every shared skill (the plan depends on them). Not a central one. */
	private function may_edit( array $r ): bool {
		return ! $this->locked( $r ) && ( $this->mine( $r ) || ( self::shared( $r ) && $this->curator() ) );
	}

	/**
	 * Skills of the central bank (onlinebasketballcoach.nl, Masterplan) are kept by the site administrator only: in a
	 * coach's workspace they cannot be changed or deleted. Own and imported skills can.
	 */
	public function locked( array $r ): bool {
		$uid = (int) $this->ctx->user;
		if ( ! $uid || Policy::is_platform_admin( $uid ) || (int) $this->ctx->club === \OBC\Domain\Core\ClubService::central_id( false ) ) {
			return false;
		}
		return ! empty( $r['central_id'] ) || in_array( (string) ( $r['source'] ?? '' ), [ 'masterplan', 'bank' ], true );
	}

	private function row_for_edit( int $lid ): array {
		$r = $this->ctx->repo( 'skill_library' )->get( $lid );
		if ( ! $this->visible( $r ) ) {
			throw ApiException::not_found();
		}
		if ( $this->locked( $r ) ) {
			throw new ApiException( 'central_skill', __( 'Deze vaardigheid komt uit de centrale bank; alleen de sitebeheerder kan haar aanpassen of verwijderen.', 'online-basketball-coach' ), 403 );
		}
		if ( ! $this->may_edit( $r ) ) {
			throw ApiException::forbidden();
		}
		return $r;
	}

	/** Library rows the current user sees: shared ones and his own. */
	public static function visible_rows( Context $ctx, array $opts = [] ): array {
		$uid = (int) $ctx->user;
		return array_values( array_filter( $ctx->repo( 'skill_library' )->all( [], $opts ), static fn( $r ) => self::shared( $r ) || ( $uid && (int) ( $r['created_by'] ?? 0 ) === $uid ) ) );
	}

	/** Library rows that may go into a plan or season planning. */
	public static function shared_rows( Context $ctx, array $opts = [] ): array {
		return array_values( array_filter( $ctx->repo( 'skill_library' )->all( [], $opts ), [ self::class, 'shared' ] ) );
	}

	/** A skill that is not shared stays out of the training plan and the season planning. */
	public static function assert_shared( array $r ): void {
		if ( ! self::shared( $r ) ) {
			/* translators: %s: skill name */
			throw ApiException::conflict( 'skill_not_shared', sprintf( __( '"%s" is niet gedeeld en kan daarom niet in het opleidingsplan of de seizoensplanning.', 'online-basketball-coach' ), $r['title'] ) );
		}
	}

	/** Is the skill used in a plan version or season planning? Then it stays shared. */
	/**
	 * Template rows can name related skills by title ("related": ["Create Advantage 1v1", …]): link them in the
	 * library (both ways, as when a coach links them). Titles that are not in the library are skipped.
	 */
	public function link_related_by_title( array $rows ): void {
		$by = [];
		foreach ( self::visible_rows( $this->ctx ) as $r ) {
			$by[ mb_strtolower( trim( (string) $r['title'] ) ) ] = $r;
		}
		foreach ( $rows as $row ) {
			$self = $by[ mb_strtolower( trim( (string) ( $row['title'] ?? '' ) ) ) ] ?? null;
			if ( ! $self || empty( $row['related'] ) ) {
				continue;
			}
			$ids = self::ids( $self['related'] );
			foreach ( (array) $row['related'] as $title ) {
				$x = $by[ mb_strtolower( trim( (string) $title ) ) ] ?? null;
				if ( $x && (int) $x['id'] !== (int) $self['id'] && ! in_array( (int) $x['id'], $ids, true ) ) {
					$ids[] = (int) $x['id'];
				}
			}
			if ( $ids !== self::ids( $self['related'] ) ) {
				$this->ctx->repo( 'skill_library' )->update( (int) $self['id'], [ 'related' => implode( ',', $ids ) ] );
				$this->sync( (int) $self['id'] );
			}
		}
	}

	/**
	 * POST skills/template {group?}: the skills of the Masterplan template (or one group of it, e.g. "techniek") in the
	 * library; skills with the same name are left as they are. With a draft plan they are placed in its training line.
	 */
	/** Rows of a template group: "techniek", "obc" (onlinebasketballcoach.nl) or "masterplan" (everything but "obc"). */
	private function template_rows( array $in ): array {
		if ( 'central' === sanitize_key( (string) ( $in['group'] ?? '' ) ) ) {
			return $this->central_rows();
		}
		$tpls  = PlanService::templates( $this->ctx );
		$tpl   = $tpls[ (string) ( $in['template'] ?? '' ) ] ?? reset( $tpls );
		$group = sanitize_key( (string) ( $in['group'] ?? '' ) );
		if ( ! ContentI18n::nbb() ) {
			$group = 'obc'; // The Masterplan and its techniques are only for a site that works with the NBB.
		}
		$rows  = array_values( array_filter( (array) ( $tpl['skills'] ?? [] ), static function ( $r ) use ( $group ) {
			$g = $r['group'] ?? 'spelprincipe';
			return ! $group || ( 'masterplan' === $group ? 'obc' !== $g : $g === $group );
		} ) );
		// A Masterplan technique that is the same as a skill of onlinebasketballcoach.nl shows (and is added) as that skill.
		return 'obc' === $group ? $rows : \OBC\Domain\Core\CentralBank::alias_rows( $rows );
	}

	/** Skills of the central bank as template rows (for the preview and for copying). */
	private function central_rows(): array {
		$tpl   = \OBC\Domain\Core\CentralBank::template_rows();
		$bank  = \OBC\Domain\Core\CentralBank::skills();
		$title = array_column( $bank, 'title', 'id' );
		// The Masterplan skills only for a coach who loaded the Masterplan.
		if ( ! ContentI18n::nbb() || ! \OBC\Domain\Core\CentralBank::has_masterplan( $this->ctx ) ) {
			$bank = array_values( array_filter( $bank, static fn( $b ) => 'masterplan' !== $b['source'] ) );
		}
		$out   = [];
		foreach ( $bank as $b ) {
			$media = SkillMedia::decode( $b['media'] );
			$t     = $tpl[ mb_strtolower( (string) $b['title'] ) ] ?? [];
			$out[] = [
				'title'       => $b['title'],
				'type'        => $b['_type']['name'] ?? '',
				'tags'        => (string) $b['tags'],
				'description' => (string) $b['description'],
				'points'      => (string) $b['points'],
				'start'       => $t['start'] ?? '',
				'repeat'      => '',
				'related'     => array_values( array_filter( array_map( static fn( $x ) => $title[ $x ] ?? null, self::ids( $b['related'] ) ) ) ),
				'video_url'   => array_values( array_map( static fn( $m ) => $m['url'], array_filter( $media, static fn( $m ) => 'video' === $m['k'] ) ) ),
				'images'      => array_values( array_filter( $media, static fn( $m ) => 'image' === $m['k'] ) ),
				'group'       => 'bank' === $b['source'] ? 'obc' : '',
			];
		}
		return $out;
	}

	/**
	 * GET skills/template?group=: what adding a template group would bring, before anything changes: per skill its
	 * category, age, media and whether the library already has it (then it is left as it is).
	 */
	public function template_preview( array $in ): array {
		$this->need();
		$rows  = $this->template_rows( $in );
		$lib   = [];
		foreach ( self::visible_rows( $this->ctx ) as $r ) {
			$lib[ mb_strtolower( trim( (string) $r['title'] ) ) ] = true;
		}
		$types = [];
		foreach ( PlanService::types_for( $this->ctx ) as $t ) {
			$types[ mb_strtolower( $t['name'] ) ] = $t['color'];
		}
		$cats = [];
		foreach ( PlanService::categories_for( $this->ctx ) as $c ) {
			$cats[ mb_strtolower( $c['code'] ) ] = $c['name'];
		}
		$items = [];
		foreach ( $rows as $r ) {
			$type   = trim( explode( ',', (string) ( $r['type'] ?? '' ) )[0] );
			$vids   = is_array( $r['video_url'] ?? null ) ? count( $r['video_url'] ) : ( empty( $r['video_url'] ) ? 0 : 1 );
			$points = is_array( $r['points'] ?? null ) ? $r['points'] : array_filter( preg_split( '/\r\n|\r|\n/', (string) ( $r['points'] ?? '' ) ) );
			$html   = preg_replace( '#</?(p|li|h[1-6]|ul|ol|div|br|table|tr|td)\b[^>]*>#i', ' ', (string) ( $r['description'] ?? '' ) );
			$text   = trim( preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
			$start  = (string) ( $r['start'] ?? '' );
			$items[] = [
				'title'   => (string) $r['title'],
				'type'    => '' !== $type ? [ 'name' => $type, 'color' => $types[ mb_strtolower( $type ) ] ?? '#8a8f98' ] : null,
				'tags'    => array_values( array_filter( array_map( 'trim', explode( ',', (string) ( $r['tags'] ?? '' ) ) ), static fn( $t ) => '' !== $t && 'onlinebasketballcoach.nl' !== $t && 'Masterplan' !== $t ) ),
				'start'   => '' !== $start ? ( $cats[ mb_strtolower( $start ) ] ?? $start ) : null,
				'repeats' => count( array_filter( preg_split( '/[,;\/|]+/', (string) ( $r['repeat'] ?? '' ) ) ) ),
				'points'  => count( $points ),
				'videos'  => $vids,
				'images'  => count( (array) ( $r['images'] ?? [] ) ),
				'related' => array_values( (array) ( $r['related'] ?? [] ) ),
				'excerpt' => mb_strlen( $text ) > 180 ? rtrim( mb_substr( $text, 0, 177 ) ) . '…' : $text,
				'exists'  => isset( $lib[ mb_strtolower( trim( (string) $r['title'] ) ) ] ),
			];
		}
		$draft = current( $this->drafts() ) ?: null;
		$plan  = $draft ? $this->ctx->repo( 'plans' )->get( $draft ) : null;
		$new_types = array_values( array_unique( array_filter( array_map( static fn( $i ) => $i['type'] && '#8a8f98' === $i['type']['color'] && ! $i['exists'] ? $i['type']['name'] : null, $items ) ) ) );
		return [
			'group'     => sanitize_key( (string) ( $in['group'] ?? '' ) ),
			'items'     => $items,
			'draft'     => $plan ? [ 'id' => (int) $plan['id'], 'title' => $plan['title'] ] : null,
			'new_types' => $new_types,
		];
	}

	/**
	 * POST skills/template {group?, titles?}: the skills of a template group in the library; skills with the same name
	 * are left as they are. titles: only these (the selection in the preview). With a draft plan they are placed in it.
	 */
	public function add_template_skills( array $in ): array {
		$this->need();
		$rows = $this->template_rows( $in );
		if ( isset( $in['titles'] ) && is_array( $in['titles'] ) ) {
			$want = array_flip( array_map( static fn( $t ) => mb_strtolower( trim( (string) $t ) ), $in['titles'] ) );
			$rows = array_values( array_filter( $rows, static fn( $r ) => isset( $want[ mb_strtolower( trim( (string) $r['title'] ) ) ] ) ) );
		}
		if ( ! $rows ) {
			throw ApiException::invalid( 'no_template_skills', __( 'Er zijn geen vaardigheden gekozen.', 'online-basketball-coach' ) );
		}
		if ( 'central' === sanitize_key( (string) ( $in['group'] ?? '' ) ) ) {
			$n = \OBC\Domain\Core\CentralBank::copy_to( $this->ctx, array_column( $rows, 'title' ) );
			self::link_parents( $this->ctx );
			/* translators: %d: number of skills */
			return $this->list( [ 'notice' => sprintf( __( '%d vaardigheden uit de centrale bank toegevoegd. Wijzigt de sitebeheerder ze in de bank, dan volgen ze zolang je ze zelf niet aanpast.', 'online-basketball-coach' ), $n ), 'image_jobs' => [], 'added' => $n ] );
		}
		$draft = current( $this->drafts() ) ?: null;
		$r     = $this->import( [ 'rows' => array_map( static fn( $row, $n ) => $row + [ '_line' => $n + 1 ], $rows, array_keys( $rows ) ), 'dry_run' => false, 'update_existing' => false, 'place_existing' => true, 'plan_id' => $draft, 'source' => 'template' ] );
		$this->link_related_by_title( $rows );
		self::link_parents( $this->ctx );
		$new  = (int) $r['summary']['create'];
		$old  = (int) $r['summary']['skip'] + (int) $r['summary']['unchanged'] + (int) $r['summary']['update'];
		/* translators: 1: added, 2: where, 3: already there */
		$note = sprintf( __( '%1$d vaardigheden toegevoegd%2$s.', 'online-basketball-coach' ), $new, $draft && $new ? __( ' en in je concept-opleidingsplan gezet', 'online-basketball-coach' ) : '' );
		if ( $old ) {
			/* translators: %d: number */
			$note .= ' ' . sprintf( __( '%d stonden al in je bibliotheek: niet gewijzigd.', 'online-basketball-coach' ), $old );
		}
		if ( $r['notes'] ) {
			$note .= ' ' . implode( ' ', $r['notes'] );
		}
		// Pictures elsewhere are fetched one by one by the app (POST skills/{id}/media {remote_url}); bundled ones are already in.
		return $this->list( [ 'notice' => $note, 'image_jobs' => $r['image_jobs'], 'added' => $new ] );
	}

	/** Fingerprint of a library skill's content: a change by the coach (text, category, tags, media, related) changes it. */
	public static function content_hash( array $r ): string {
		return sha1( wp_json_encode( [ (int) $r['type_id'], (string) $r['title'], (string) $r['tags'], (string) $r['description'], (string) $r['points'], (string) $r['media'], (string) $r['related'] ] ) );
	}

	private function in_plans( int $lid ): bool {
		return (bool) $this->ctx->repo( 'plan_skills' )->all( [ 'skill_id' => $lid ] ) || (bool) $this->ctx->repo( 'season_skills' )->all( [ 'skill_id' => $lid ] );
	}

	private array $authors = [];

	private function author( $uid ): ?string {
		$uid = (int) $uid;
		if ( ! $uid ) {
			return null;
		}
		if ( ! array_key_exists( $uid, $this->authors ) ) {
			$u                     = get_userdata( $uid );
			$this->authors[ $uid ] = $u ? $u->display_name : null;
		}
		return $this->authors[ $uid ];
	}

	/** Validated content fields; $create requires a name. */
	public function fields( array $in, bool $create ): array {
		$out = [];
		if ( $create || array_key_exists( 'title', $in ) ) {
			$out['title'] = Input::str( $in, 'title', 160 );
			if ( '' === $out['title'] ) {
				throw ApiException::invalid( 'required', __( 'Geef de vaardigheid een naam.', 'online-basketball-coach' ), [ 'field' => 'title' ] );
			}
		}
		if ( array_key_exists( 'type_id', $in ) ) {
			$tid            = Input::int( $in, 'type_id' ) ?: null;
			$out['type_id'] = $tid ? (int) $this->ctx->repo( 'plan_skill_types' )->get( $tid )['id'] : null;
		}
		if ( array_key_exists( 'tags', $in ) ) {
			$tags        = is_array( $in['tags'] ) ? $in['tags'] : preg_split( '/[,;]+/', (string) $in['tags'] );
			$out['tags'] = mb_substr( implode( ',', array_unique( array_filter( array_map( static fn( $t ) => sanitize_text_field( ltrim( trim( (string) $t ), '#' ) ), $tags ) ) ) ), 0, 255 ) ?: null;
		}
		if ( array_key_exists( 'description', $in ) ) {
			// Edited with the wiki's WYSIWYG: HTML cleaned with the wiki's tag list. Older and imported text has no tags.
			$html               = is_scalar( $in['description'] ) ? \OBC\Infrastructure\Html::clean( (string) $in['description'] ) : '';
			$out['description'] = '' !== trim( wp_strip_all_tags( $html ) ) ? mb_substr( $html, 0, 20000 ) : null;
		}
		if ( array_key_exists( 'points', $in ) ) {
			$out['points'] = SkillMedia::points_in( $in['points'] );
		}
		if ( array_key_exists( 'related', $in ) ) {
			$ids            = array_values( array_intersect( self::ids( $in['related'] ), array_map( 'intval', array_column( self::visible_rows( $this->ctx ), 'id' ) ) ) );
			$out['related'] = $ids ? implode( ',', array_slice( $ids, 0, 30 ) ) : null;
		}
		if ( array_key_exists( 'parent_id', $in ) ) {
			$out['parent_id'] = Input::int( $in, 'parent_id' ) ?: null;
		}
		return $out;
	}

	/**
	 * A skill can be part of one other skill (a skill of onlinebasketballcoach.nl under a Masterplan technique). One level
	 * only: the parent is a visible skill without a parent of its own, and a skill with parts of its own has no parent.
	 */
	private function assert_parent( ?int $lid, ?int $parent ): void {
		if ( ! $parent ) {
			return;
		}
		$rows = array_column( self::visible_rows( $this->ctx ), null, 'id' );
		$p    = $rows[ $parent ] ?? null;
		if ( ! $p || $parent === $lid ) {
			throw ApiException::invalid( 'invalid_parent', __( 'Kies een vaardigheid uit de bibliotheek.', 'online-basketball-coach' ), [ 'field' => 'parent_id' ] );
		}
		if ( ! empty( $p['parent_id'] ) ) {
			throw ApiException::invalid( 'invalid_parent', __( 'Deze vaardigheid is zelf al een onderdeel. Kies de vaardigheid waar ze onder valt.', 'online-basketball-coach' ), [ 'field' => 'parent_id' ] );
		}
		if ( $lid && $this->ctx->repo( 'skill_library' )->first( [ 'parent_id' => $lid ] ) ) {
			throw ApiException::invalid( 'invalid_parent', __( 'Deze vaardigheid heeft zelf onderdelen en kan daarom geen onderdeel zijn.', 'online-basketball-coach' ), [ 'field' => 'parent_id' ] );
		}
	}

	/** Template rows (lower-case title) → lower-case titles to try instead: the Masterplan twin, then the parent. */
	public static function fallbacks( Context $ctx ): array {
		$tpls = PlanService::templates( $ctx );
		$tpl  = $tpls['nbb-masterplan-2026'] ?? reset( $tpls ) ?: [];
		$out  = [];
		foreach ( (array) ( $tpl['skills'] ?? [] ) as $r ) {
			$k = mb_strtolower( trim( (string) ( $r['title'] ?? '' ) ) );
			foreach ( [ 'masterplan', 'parent' ] as $f ) {
				if ( ! empty( $r[ $f ] ) ) {
					$out[ $k ][] = mb_strtolower( trim( (string) $r[ $f ] ) );
				}
			}
		}
		return $out;
	}

	/**
	 * The parents of the template in this library: a skill whose template row names a parent gets it, when both are in
	 * the library and the skill has no parent yet (a parent set by hand is left alone). Returns the number linked.
	 */
	public static function link_parents( Context $ctx ): int {
		$tpls = PlanService::templates( $ctx );
		$tpl  = $tpls['nbb-masterplan-2026'] ?? reset( $tpls ) ?: [];
		$repo = $ctx->repo( 'skill_library' );
		$lib  = [];
		foreach ( $repo->all() as $r ) {
			$lib[ mb_strtolower( trim( (string) $r['title'] ) ) ] = $r;
		}
		$n = 0;
		foreach ( (array) ( $tpl['skills'] ?? [] ) as $t ) {
			if ( empty( $t['parent'] ) ) {
				continue;
			}
			$me  = $lib[ mb_strtolower( trim( (string) $t['title'] ) ) ] ?? null;
			$par = $lib[ mb_strtolower( trim( (string) $t['parent'] ) ) ] ?? null;
			if ( $me && $par && empty( $me['parent_id'] ) && empty( $par['parent_id'] ) && (int) $me['id'] !== (int) $par['id'] ) {
				$repo->update( (int) $me['id'], [ 'parent_id' => (int) $par['id'] ] );
				++$n;
			}
		}
		return $n;
	}

	/** Library ids from a stored "3,8" list or an array. */
	public static function ids( $raw ): array {
		$list = is_array( $raw ) ? $raw : preg_split( '/[\s,;]+/', (string) $raw );
		return array_values( array_unique( array_filter( array_map( 'intval', $list ) ) ) );
	}

	/** Parent id → ids of its parts, by title. */
	public static function children( array $rows ): array {
		usort( $rows, static fn( $a, $b ) => strcasecmp( (string) $a['title'], (string) $b['title'] ) );
		$out = [];
		foreach ( $rows as $r ) {
			if ( ! empty( $r['parent_id'] ) ) {
				$out[ (int) $r['parent_id'] ][] = (int) $r['id'];
			}
		}
		return $out;
	}

	/** Related skills both ways: A lists B or B lists A. Library id → [library id => true]. */
	public static function relations( array $rows, string $key = 'id' ): array {
		$rel = [];
		foreach ( $rows as $r ) {
			$me = (int) $r[ $key ];
			foreach ( self::ids( $r['related'] ?? '' ) as $x ) {
				if ( $x !== $me ) {
					$rel[ $me ][ $x ] = true;
					$rel[ $x ][ $me ] = true;
				}
			}
		}
		return $rel;
	}

	private function assert_unique( string $title, ?int $except ): void {
		foreach ( $this->ctx->repo( 'skill_library' )->all() as $r ) {
			if ( (int) $r['id'] !== $except && 0 === strcasecmp( trim( $r['title'] ), trim( $title ) ) ) {
				if ( ! $this->visible( $r ) ) {
					throw ApiException::conflict( 'skill_exists_private', __( 'Iemand anders heeft al een niet-gedeelde vaardigheid met deze naam. Kies een andere naam.', 'online-basketball-coach' ) );
				}
				/* translators: %s: skill name */
				throw ApiException::conflict( 'skill_exists', sprintf( __( 'Er staat al een vaardigheid "%s" in de bibliotheek.', 'online-basketball-coach' ), $r['title'] ), [ 'skill_id' => (int) $r['id'] ] );
			}
		}
	}

	/** New library skill from raw input; returns its id. $shared false: only the maker sees it. */
	public function insert( array $in, bool $shared = true ): int {
		$this->need_create();
		$data = $this->fields( $in, true );
		$this->assert_unique( $data['title'], null );
		$this->assert_parent( null, $data['parent_id'] ?? null );
		$id = $this->ctx->repo( 'skill_library' )->insert( $data + [ 'created_by' => $this->ctx->user ?: null, 'shared' => $shared ? 1 : 0, 'source' => 'own' ] );
		AuditLogger::log( $this->ctx->club, 'skill.created', 'skill', $id );
		return $id;
	}

	/** Pass a skill's content on to the drafts that use it (after a change from outside, e.g. the central bank). */
	public function refresh_drafts( int $lid ): void {
		$this->sync( $lid );
	}

	/** Write validated content and pass it on to every draft that uses the skill. */
	public function update_content( int $lid, array $data ): void {
		$this->row_for_edit( $lid );
		if ( isset( $data['title'] ) ) {
			$this->assert_unique( $data['title'], $lid );
		}
		if ( array_key_exists( 'parent_id', $data ) ) {
			$this->assert_parent( $lid, $data['parent_id'] );
		}
		$keep = null;
		if ( array_key_exists( 'related', $data ) ) {
			$keep            = array_values( array_diff( self::ids( $data['related'] ), [ $lid ] ) );
			$data['related'] = $keep ? implode( ',', $keep ) : null;
		}
		if ( $data ) {
			$this->ctx->repo( 'skill_library' )->update( $lid, $data );
		}
		$this->sync( $lid );
		if ( (int) $this->ctx->club === \OBC\Domain\Core\ClubService::central_id( false ) ) {
			\OBC\Domain\Core\CentralBank::propagate( $lid );
		}
		if ( null !== $keep ) {
			// A link the other skill holds and that was removed here goes there too.
			foreach ( $this->ctx->repo( 'skill_library' )->all() as $x ) {
				$ids = self::ids( $x['related'] );
				if ( (int) $x['id'] !== $lid && in_array( $lid, $ids, true ) && ! in_array( (int) $x['id'], $keep, true ) ) {
					$left = array_values( array_diff( $ids, [ $lid ] ) );
					$this->ctx->repo( 'skill_library' )->update( (int) $x['id'], [ 'related' => $left ? implode( ',', $left ) : null ] );
					$this->sync( (int) $x['id'] );
				}
			}
		}
	}

	private function drafts(): array {
		return array_map( 'intval', array_column( $this->ctx->repo( 'plans' )->all( [ 'status' => 'draft' ] ), 'id' ) );
	}

	private function sync( int $lid ): void {
		$data = array_intersect_key( $this->ctx->repo( 'skill_library' )->get( $lid ), array_flip( self::CONTENT ) );
		foreach ( $this->drafts() as $pid ) {
			foreach ( $this->ctx->repo( 'plan_skills' )->all( [ 'plan_id' => $pid, 'skill_id' => $lid ] ) as $s ) {
				if ( ! $s['repeats_of'] ) {
					$this->ctx->repo( 'plan_skills' )->update( (int) $s['id'], $data );
				}
			}
		}
	}

	/** A new draft takes the current library content of its skills. */
	public function sync_plan( int $pid ): void {
		$lib = array_column( $this->ctx->repo( 'skill_library' )->all(), null, 'id' );
		foreach ( $this->ctx->repo( 'plan_skills' )->all( [ 'plan_id' => $pid ] ) as $s ) {
			if ( ! $s['repeats_of'] && $s['skill_id'] && isset( $lib[ (int) $s['skill_id'] ] ) ) {
				$this->ctx->repo( 'plan_skills' )->update( (int) $s['id'], array_intersect_key( $lib[ (int) $s['skill_id'] ], array_flip( self::CONTENT ) ) );
			}
		}
	}

	/** Rows of the matrix in a draft. */
	public function brief(): array {
		return array_map( static fn( $r ) => [ 'id' => (int) $r['id'], 'title' => $r['title'], 'type_id' => $r['type_id'] ? (int) $r['type_id'] : null ], self::shared_rows( $this->ctx, [ 'orderby' => 'title' ] ) );
	}

	/** One skill for reading (season planning, also for trainers); media URLs point to $route. The caller checks access. */
	public function view( int $lid, string $route ): array {
		$r     = $this->ctx->repo( 'skill_library' )->get( $lid );
		$tmap  = array_column( PlanService::types_for( $this->ctx ), null, 'id' );
		$all   = $this->ctx->repo( 'skill_library' )->all();
		$item  = $this->present( $r, $tmap, self::relations( $all ), array_map( 'strval', array_column( $all, 'title', 'id' ) ), self::children( $all ) );
		$item['media'] = SkillMedia::present( SkillMedia::decode( $r['media'] ), $route );
		return $item;
	}

	/** Image of a skill for readers of the season planning; the caller checks access. */
	public function stream_media( int $lid, int $n ): void {
		$r = $this->ctx->repo( 'skill_library' )->get( $lid );
		SkillMedia::stream( $this->ctx->club, SkillMedia::decode( $r['media'] ), $n, $r['title'] );
	}

	/* ---------- library screen ---------- */

	private function present( array $r, array $tmap, array $rel = [], array $titles = [], array $kids = [] ): array {
		$type    = $r['type_id'] ? ( $tmap[ (int) $r['type_id'] ] ?? null ) : null;
		$related = [];
		foreach ( array_keys( $rel[ (int) $r['id'] ] ?? [] ) as $x ) {
			if ( isset( $titles[ $x ] ) ) {
				$related[] = [ 'id' => $x, 'title' => $titles[ $x ] ];
			}
		}
		usort( $related, static fn( $a, $b ) => strcasecmp( $a['title'], $b['title'] ) );
		return [
			'id'          => (int) $r['id'],
			'title'       => $r['title'],
			'type'        => $type ? [ 'id' => (int) $type['id'], 'name' => $type['name'], 'color' => $type['color'] ] : null,
			'tags'        => array_values( array_filter( array_map( 'trim', explode( ',', (string) $r['tags'] ) ) ) ),
			'description' => (string) $r['description'],
			'points'      => SkillMedia::points_out( $r['points'] ),
			'media'       => SkillMedia::present( SkillMedia::decode( $r['media'] ), "obc/v1/clubs/{$this->ctx->club}/skills/" . (int) $r['id'] ),
			'related'     => $related,
			'parent'      => ! empty( $r['parent_id'] ) && isset( $titles[ (int) $r['parent_id'] ] ) ? [ 'id' => (int) $r['parent_id'], 'title' => $titles[ (int) $r['parent_id'] ] ] : null,
			'children'    => array_map( static fn( $x ) => [ 'id' => $x, 'title' => $titles[ $x ] ?? '' ], $kids[ (int) $r['id'] ] ?? [] ),
			'shared'      => self::shared( $r ),
			'source'      => in_array( $r['source'] ?? '', \OBC\Domain\Core\CentralBank::SOURCES, true ) ? $r['source'] : 'own',
			'central'     => ! empty( $r['central_id'] ),
			'mine'        => $this->mine( $r ),
			'author'      => $this->author( $r['created_by'] ?? null ),
			'can_edit'    => $this->may_edit( $r ),
			'locked'      => $this->locked( $r ),
		];
	}

	/** Library skill id → [start, repeats] (category names) in one plan. */
	private function placements( ?array $plan, array $cats ): array {
		if ( ! $plan ) {
			return [];
		}
		$rows = $this->ctx->repo( 'plan_skills' )->all( [ 'plan_id' => (int) $plan['id'] ] );
		$orig = [];
		foreach ( $rows as $s ) {
			if ( ! $s['repeats_of'] && $s['skill_id'] ) {
				$orig[ (int) $s['id'] ] = (int) $s['skill_id'];
			}
		}
		$out = [];
		foreach ( $rows as $s ) {
			if ( ! $s['repeats_of'] && $s['skill_id'] ) {
				$out[ (int) $s['skill_id'] ]['start']    = $cats[ (int) $s['category_id'] ] ?? '?';
				$out[ (int) $s['skill_id'] ]['start_id'] = (int) $s['category_id'];
				$out[ (int) $s['skill_id'] ]['repeats'] ??= [];
				$out[ (int) $s['skill_id'] ]['repeat_ids'] ??= [];
			}
		}
		$order = array_flip( array_keys( $cats ) );
		foreach ( $rows as $s ) {
			if ( $s['repeats_of'] && isset( $orig[ (int) $s['repeats_of'] ] ) ) {
				$out[ $orig[ (int) $s['repeats_of'] ] ]['_r'][ $order[ (int) $s['category_id'] ] ?? 99 ] = $cats[ (int) $s['category_id'] ] ?? '?';
				$out[ $orig[ (int) $s['repeats_of'] ] ]['repeat_ids'][]                              = (int) $s['category_id'];
			}
		}
		foreach ( $out as &$o ) {
			$r = $o['_r'] ?? [];
			ksort( $r );
			$o['repeats'] = array_values( $r );
			unset( $o['_r'] );
		}
		return $out;
	}

	/** GET skills: the library, with where each skill sits in the newest draft and in the adopted plan. */
	public function list( array $extra = [] ): array {
		$this->need_create();
		$cats  = array_column( PlanService::categories_for( $this->ctx ), 'name', 'id' );
		$types = PlanService::types_for( $this->ctx );
		$tmap  = array_column( $types, null, 'id' );
		$plans = $this->ctx->repo( 'plans' )->all( [], [ 'orderby' => 'id', 'order' => 'DESC' ] );
		$draft = current( array_filter( $plans, static fn( $p ) => 'draft' === $p['status'] ) ) ?: null;
		$cur   = current( array_filter( $plans, static fn( $p ) => 'adopted' === $p['status'] ) ) ?: null;
		$wd    = $this->placements( $draft, $cats );
		$wc    = $this->placements( $cur, $cats );
		$all   = self::visible_rows( $this->ctx, [ 'orderby' => 'title' ] );
		$rel   = self::relations( $all );
		$names = array_map( 'strval', array_column( $all, 'title', 'id' ) );
		$kids  = self::children( $all );
		return [
			'items'      => array_map( fn( $r ) => $this->present( $r, $tmap, $rel, $names, $kids ) + [ 'draft' => $wd[ (int) $r['id'] ] ?? null, 'current' => $wc[ (int) $r['id'] ] ?? null ], $all ),
			'types'      => array_map( static fn( $t ) => [ 'id' => (int) $t['id'], 'name' => $t['name'], 'color' => $t['color'] ], $types ),
			'categories' => array_map( static fn( $id, $name ) => [ 'id' => (int) $id, 'name' => $name ], array_keys( $cats ), $cats ),
			'draft'      => $draft ? [ 'id' => (int) $draft['id'], 'title' => $draft['title'] ] : null,
			'current'    => $cur ? [ 'id' => (int) $cur['id'], 'title' => $cur['title'] ] : null,
			'curator'    => $this->curator(),
		] + $extra;
	}

	/**
	 * POST skills / PATCH skills/{id}. Optional placement {plan_id, start_id, repeat_ids}: where the skill sits in that
	 * draft (start_id empty = not in the plan).
	 */
	public function save( ?int $lid, array $in ): array {
		$this->need_create();
		$place  = isset( $in['placement'] ) && is_array( $in['placement'] ) ? $in['placement'] : null;
		$shared = ! array_key_exists( 'shared', $in ) || ! in_array( $in['shared'], [ false, 0, '0', 'false', '', null ], true );
		if ( $place ) {
			$this->need();
			( new PlanService( $this->ctx ) )->draft( Input::int( $place, 'plan_id' ) );
		}
		if ( ! $lid ) {
			$lid = $this->insert( $in, $shared );
		} else {
			$row  = $this->row_for_edit( $lid );
			$data = $this->fields( $in, false );
			// Only the maker decides whether his skill is shared; a skill in a plan stays shared.
			if ( $this->mine( $row ) && array_key_exists( 'shared', $in ) && $shared !== self::shared( $row ) ) {
				if ( ! $shared && $this->in_plans( $lid ) ) {
					throw ApiException::conflict( 'skill_in_plan', __( 'Deze vaardigheid staat in het opleidingsplan of de seizoensplanning en blijft daarom gedeeld.', 'online-basketball-coach' ) );
				}
				$this->ctx->repo( 'skill_library' )->update( $lid, [ 'shared' => $shared ? 1 : 0 ] );
			}
			$this->update_content( $lid, $data );
		}
		if ( $place ) {
			( new PlanService( $this->ctx ) )->set_placement( Input::int( $place, 'plan_id' ), $lid, Input::int( $place, 'start_id' ) ?: null, self::ids( $place['repeat_ids'] ?? [] ) );
		}
		return $this->list( [ 'item_id' => $lid ] );
	}

	/** DELETE skills/{id}: out of the library and out of every draft; adopted versions keep their copy. */
	public function delete( int $lid ): array {
		$row  = $this->row_for_edit( $lid );
		if ( ! $this->curator() && $this->in_plans( $lid ) ) {
			throw ApiException::conflict( 'skill_in_plan', __( 'Deze vaardigheid staat in het opleidingsplan of op het planbord. Haal haar daar eerst weg.', 'online-basketball-coach' ) );
		}
		$repo = $this->ctx->repo( 'plan_skills' );
		foreach ( $this->drafts() as $pid ) {
			foreach ( $repo->all( [ 'plan_id' => $pid, 'skill_id' => $lid ] ) as $s ) {
				$repo->delete_where( [ 'repeats_of' => (int) $s['id'] ] );
				$repo->delete( (int) $s['id'] );
			}
		}
		foreach ( $this->ctx->repo( 'season_skills' )->all( [ 'skill_id' => $lid ] ) as $ss ) {
			$this->ctx->repo( 'season_marks' )->delete_where( [ 'season_skill_id' => (int) $ss['id'] ] );
		}
		$this->ctx->repo( 'season_skills' )->delete_where( [ 'skill_id' => $lid ] );
		ExerciseService::forget_skill( $this->ctx, $lid );
		// Its parts stay, as skills of their own.
		foreach ( $this->ctx->repo( 'skill_library' )->all( [ 'parent_id' => $lid ] ) as $x ) {
			$this->ctx->repo( 'skill_library' )->update( (int) $x['id'], [ 'parent_id' => null ] );
		}
		$this->ctx->repo( 'skill_library' )->delete( $lid );
		AuditLogger::log( $this->ctx->club, 'skill.deleted', 'skill', $lid, [ 'title' => $row['title'] ] );
		return $this->list();
	}

	/** POST skills/delete {ids}: several skills at once, each as with DELETE skills/{id}. */
	public function delete_many( array $in ): array {
		$this->need();
		$ids = array_values( array_unique( array_filter( array_map( 'intval', is_array( $in['ids'] ?? null ) ? $in['ids'] : [] ) ) ) );
		if ( ! $ids ) {
			throw ApiException::invalid( 'no_selection', __( 'Kies eerst een of meer vaardigheden.', 'online-basketball-coach' ) );
		}
		if ( count( $ids ) > self::MAX_ROWS ) {
			/* translators: %d: maximum */
			throw ApiException::invalid( 'too_many', sprintf( __( 'Maximaal %d vaardigheden per keer.', 'online-basketball-coach' ), self::MAX_ROWS ) );
		}
		foreach ( $ids as $lid ) {
			$this->ctx->repo( 'skill_library' )->get( $lid );
		}
		foreach ( $ids as $lid ) {
			$this->delete( $lid );
		}
		return $this->list();
	}

	/* ---------- images and videos ---------- */

	/** Change the media list of a library skill; drafts follow. */
	public function edit_media( int $lid, callable $fn ): void {
		$row = $this->row_for_edit( $lid );
		$this->update_content( $lid, [ 'media' => SkillMedia::encode( $fn( SkillMedia::decode( $row['media'] ) ) ) ] );
	}

	public function add_media( int $lid, ?array $file, array $in ): array {
		$this->row_for_edit( $lid );
		$item = SkillMedia::from_request( $this->ctx->club, $file, $in );
		$this->edit_media( $lid, static fn( $l ) => SkillMedia::add( $l, $item ) );
		return $this->list( [ 'item_id' => $lid ] );
	}

	public function remove_media( int $lid, int $n ): array {
		$this->edit_media( $lid, static fn( $l ) => SkillMedia::remove( $l, $n ) );
		return $this->list( [ 'item_id' => $lid ] );
	}

	public function move_media( int $lid, int $n, array $in ): array {
		$this->edit_media( $lid, static fn( $l ) => SkillMedia::move( $l, $n, Input::int( $in, 'position' ) ) );
		return $this->list( [ 'item_id' => $lid ] );
	}

	public function media( int $lid, int $n ): void {
		$this->need_create();
		$r = $this->ctx->repo( 'skill_library' )->get( $lid );
		if ( ! $this->visible( $r ) ) {
			throw ApiException::not_found();
		}
		SkillMedia::stream( $this->ctx->club, SkillMedia::decode( $r['media'] ), $n, $r['title'] );
	}

	/* ---------- csv import ---------- */

	private static function clean( $v, int $max ): string {
		return is_scalar( $v ) ? mb_substr( trim( preg_replace( '/\s+/', ' ', sanitize_text_field( (string) $v ) ) ), 0, $max ) : '';
	}

	/**
	 * POST import/skills {rows, dry_run, update_existing, plan_id}. The browser parses the csv and maps the columns
	 * (title, type, tags, description, points, video_url, start, repeat). Skills match on name; empty cells never overwrite.
	 * Learning points are separated by line breaks or ";"; video links by spaces, ";" or line breaks, and are added to the
	 * skill's videos (never removed).
	 * With a draft, start places the skill in that age category (or moves it there) and repeat adds repetitions in
	 * later categories; nothing is taken out of the plan.
	 */
	public function import( array $in ): array {
		$this->need();
		$rows = isset( $in['rows'] ) && is_array( $in['rows'] ) ? array_values( array_filter( $in['rows'], 'is_array' ) ) : [];
		if ( ! $rows ) {
			throw ApiException::invalid( 'no_rows', __( 'Het bestand bevat geen rijen.', 'online-basketball-coach' ) );
		}
		if ( count( $rows ) > self::MAX_ROWS ) {
			/* translators: %d: maximum */
			throw ApiException::invalid( 'too_many_rows', sprintf( __( 'Maximaal %d rijen per keer.', 'online-basketball-coach' ), self::MAX_ROWS ) );
		}
		$dry    = ! empty( $in['dry_run'] );
		$update = ! empty( $in['update_existing'] );
		$plans  = new PlanService( $this->ctx );
		$pid    = Input::int( $in, 'plan_id' ) ?: null;
		$made   = false;
		if ( $pid ) {
			$plans->draft( $pid );
		} elseif ( ! empty( $in['create_draft'] ) ) {
			// No draft yet: the import makes one. A dry run previews the placements against an empty plan.
			$made = ! $dry;
			$pid  = $dry ? -1 : (int) $plans->create( [] )['plan']['id'];
		}
		$cats  = PlanService::categories_for( $this->ctx );
		$cname = array_column( $cats, 'name', 'id' );
		$rank  = [];
		$find  = [];
		foreach ( array_values( $cats ) as $n => $c ) {
			$rank[ (int) $c['id'] ]                   = $n;
			$find[ mb_strtolower( $c['code'] ) ]      = (int) $c['id'];
			$find[ mb_strtolower( $c['name'] ) ]      = (int) $c['id'];
		}
		$types = [];
		foreach ( PlanService::types_for( $this->ctx ) as $t ) {
			$types[ mb_strtolower( $t['name'] ) ] = (int) $t['id'];
		}
		$lib = [];
		foreach ( $this->ctx->repo( 'skill_library' )->all() as $r ) {
			$lib[ mb_strtolower( trim( $r['title'] ) ) ] = $r;
		}
		$placed = [];
		if ( $pid ) {
			$ps   = $this->ctx->repo( 'plan_skills' )->all( [ 'plan_id' => $pid ] );
			$orig = [];
			foreach ( $ps as $s ) {
				if ( ! $s['repeats_of'] && $s['skill_id'] ) {
					$orig[ (int) $s['id'] ]            = (int) $s['skill_id'];
					$placed[ (int) $s['skill_id'] ] = [ 'cat' => (int) $s['category_id'], 'reps' => [] ];
				}
			}
			foreach ( $ps as $s ) {
				if ( $s['repeats_of'] && isset( $orig[ (int) $s['repeats_of'] ] ) ) {
					$placed[ $orig[ (int) $s['repeats_of'] ] ]['reps'][] = (int) $s['category_id'];
				}
			}
		}

		$new_types = [];
		$jobs      = [];
		$seen      = [];
		$out       = [];
		$sum       = [ 'create' => 0, 'update' => 0, 'unchanged' => 0, 'skip' => 0, 'error' => 0 ];
		foreach ( $rows as $n => $raw ) {
			$res = [ 'line' => (int) ( $raw['_line'] ?? $n + 2 ), 'action' => 'error', 'name' => '', 'changes' => [], 'warnings' => [], 'links' => [] ];
			try {
				$title       = self::clean( $raw['title'] ?? '', 160 );
				$res['name'] = $title;
				if ( '' === $title ) {
					throw ApiException::invalid( 'required', __( 'De naam van de vaardigheid ontbreekt.', 'online-basketball-coach' ) );
				}
				$key = mb_strtolower( $title );
				if ( isset( $seen[ $key ] ) ) {
					/* translators: %d: line number */
					throw ApiException::invalid( 'duplicate_row', sprintf( __( 'Staat dubbel in het bestand (zie regel %d).', 'online-basketball-coach' ), $seen[ $key ] ) );
				}
				$seen[ $key ] = $res['line'];
				$fields       = [ 'title' => $title ];
				$filled = static fn( $v ) => is_array( $v ) ? (bool) array_filter( $v, static fn( $x ) => is_scalar( $x ) && '' !== trim( (string) $x ) ) : is_scalar( $v ) && '' !== trim( (string) $v );
				foreach ( [ 'tags', 'description' ] as $k ) {
					if ( $filled( $raw[ $k ] ?? '' ) ) {
						$fields[ $k ] = $raw[ $k ];
					}
				}
				if ( $filled( $raw['points'] ?? '' ) ) {
					$fields['points'] = is_array( $raw['points'] ) ? $raw['points'] : preg_split( '/\r\n|\r|\n|;/', (string) $raw['points'] );
				}
				$images = array_values( array_unique( array_filter( array_map( static fn( $u ) => is_string( $u ) && preg_match( '#^https?://#i', $u ) ? mb_substr( trim( $u ), 0, 500 ) : '', is_array( $raw['images'] ?? null ) ? $raw['images'] : [] ) ) ) );
				// Pictures that ship with the plugin (templates): copied straight into the new skill, no download.
				$bundled = array_values( array_unique( array_filter( is_array( $raw['images'] ?? null ) ? $raw['images'] : [], static fn( $u ) => is_string( $u ) && str_starts_with( $u, 'skill-images/' ) ) ) );
				$res['images'] = count( $images );
				$videos = [];
				foreach ( is_array( $raw['video_url'] ?? null ) ? $raw['video_url'] : preg_split( '/[\s;|]+/', trim( (string) ( $raw['video_url'] ?? '' ) ) ) as $u ) {
					if ( '' !== $u ) {
						$videos[] = SkillMedia::video( $u, 'video_url' );
					}
				}
				// "Aanval, Passen": the first is the skill category, the others become tags.
				$tparts  = array_values( array_filter( array_map( static fn( $t ) => self::clean( $t, 60 ), preg_split( '/[,;|]+/', is_scalar( $raw['type'] ?? '' ) ? (string) ( $raw['type'] ?? '' ) : '' ) ), 'strlen' ) );
				$tname   = $tparts[0] ?? '';
				if ( count( $tparts ) > 1 ) {
					$more           = array_slice( $tparts, 1 );
					$fields['tags'] = isset( $fields['tags'] ) ? ( is_array( $fields['tags'] ) ? array_merge( $fields['tags'], $more ) : $fields['tags'] . ',' . implode( ',', $more ) ) : $more;
				}
				$new_tag = false;
				if ( '' !== $tname ) {
					$tk = mb_strtolower( $tname );
					if ( ! isset( $types[ $tk ] ) ) {
						$new_types[ $tk ] = $tname;
						$new_tag          = true;
						if ( ! $dry ) {
							$n            = count( $types );
							$types[ $tk ] = $this->ctx->repo( 'plan_skill_types' )->insert( [ 'name' => $tname, 'color' => PlanService::COLORS[ $n % count( PlanService::COLORS ) ], 'sort' => $n + 1 ] );
						}
					}
					if ( isset( $types[ $tk ] ) ) {
						$fields['type_id'] = $types[ $tk ];
					}
				}
				$data  = $this->fields( $fields, true );
				$match = $lib[ $key ] ?? null;
				if ( $match ) {
					$changes = [];
					foreach ( $data as $k => $v ) {
						if ( 'title' !== $k && null !== $v && (string) $v !== (string) ( $match[ $k ] ?? '' ) ) {
							$changes[ $k ] = $v;
						}
					}
					$have  = SkillMedia::decode( $match['media'] ?? null );
					$extra = array_values( array_filter( $videos, static fn( $v ) => ! in_array( $v['url'], array_column( $have, 'url' ), true ) ) );
					if ( $extra ) {
						$changes['media'] = SkillMedia::encode( array_slice( array_merge( $have, $extra ), 0, SkillMedia::MAX ) );
					}
					$keys = array_keys( $changes );
					if ( $new_tag ) {
						$keys[] = 'type_id';
					}
					$res['action']  = ! $update || $this->locked( $match ) ? ( ! empty( $in['place_existing'] ) ? 'unchanged' : 'skip' ) : ( $keys ? 'update' : 'unchanged' );
					$res['changes'] = array_values( array_unique( $keys ) );
					$lid            = (int) $match['id'];
					if ( ! $dry && 'update' === $res['action'] && $changes ) {
						$this->update_content( $lid, $changes );
					}
				} else {
					$res['action'] = 'create';
					$lid           = 0;
					if ( $videos ) {
						$data['media'] = SkillMedia::encode( array_slice( array_values( array_column( array_map( static fn( $v ) => [ $v['url'], $v ], $videos ), 1, 0 ) ), 0, SkillMedia::MAX ) );
					}
					if ( ! $dry && $bundled ) {
						$have = SkillMedia::decode( $data['media'] ?? null );
						foreach ( $bundled as $rel ) {
							$item = count( $have ) < SkillMedia::MAX ? SkillMedia::bundled( $this->ctx->club, $rel ) : null;
							if ( $item ) {
								$have[] = $item;
							}
						}
						$data['media'] = SkillMedia::encode( $have );
					}
					if ( ! $dry ) {
						$lid         = $this->ctx->repo( 'skill_library' )->insert( $data + [ 'created_by' => $this->ctx->user ?: null, 'shared' => 1, 'source' => 'template' === ( $in['source'] ?? '' ) ? \OBC\Domain\Core\CentralBank::template_source( $raw ) : ( in_array( $in['source'] ?? '', \OBC\Domain\Core\CentralBank::SOURCES, true ) ? $in['source'] : 'import' ) ] );
						$lib[ $key ] = [ 'id' => $lid ] + $data;
					}
				}

				$start = self::clean( $raw['start'] ?? '', 64 );
				$reps  = array_values( array_filter( array_map( 'trim', preg_split( '/[,;\/|]+/', (string) ( $raw['repeat'] ?? '' ) ) ) ) );
				if ( 'skip' !== $res['action'] && ( '' !== $start || $reps ) ) {
					if ( ! $pid ) {
						$res['warnings'][] = __( 'Kies een concept om de leeftijdscategorieën te koppelen.', 'online-basketball-coach' );
					} else {
						$cur  = $match ? ( $placed[ (int) $match['id'] ] ?? null ) : null;
						$scid = '' !== $start ? ( $find[ mb_strtolower( $start ) ] ?? null ) : null;
						if ( '' !== $start && ! $scid ) {
							/* translators: %s: age category from the file */
							$res['warnings'][] = sprintf( __( 'Leeftijdscategorie "%s" bestaat niet.', 'online-basketball-coach' ), $start );
						}
						$scid = $scid ?: ( $cur['cat'] ?? null );
						if ( ! $scid ) {
							$res['warnings'][] = __( 'Herhalingen zonder leeftijdscategorie waar de vaardigheid begint, zijn overgeslagen.', 'online-basketball-coach' );
						} else {
							$links = [];
							if ( ! $cur ) {
								$links[] = $cname[ $scid ];
							} elseif ( $cur['cat'] !== $scid ) {
								$links[] = $cname[ $cur['cat'] ] . ' → ' . $cname[ $scid ];
							}
							$kept = $cur ? array_values( array_filter( $cur['reps'], static fn( $x ) => $rank[ $x ] > $rank[ $scid ] ) ) : [];
							$add  = [];
							foreach ( $reps as $rn ) {
								$rc = $find[ mb_strtolower( $rn ) ] ?? null;
								if ( ! $rc ) {
									/* translators: %s: age category from the file */
									$res['warnings'][] = sprintf( __( 'Leeftijdscategorie "%s" bestaat niet.', 'online-basketball-coach' ), $rn );
								} elseif ( $rank[ $rc ] <= $rank[ $scid ] ) {
									/* translators: 1: repetition, 2: start */
									$res['warnings'][] = sprintf( __( 'Herhaling in %1$s overgeslagen: die ligt niet na %2$s.', 'online-basketball-coach' ), $cname[ $rc ], $cname[ $scid ] );
								} elseif ( ! in_array( $rc, $kept, true ) && ! in_array( $rc, $add, true ) ) {
									$add[]   = $rc;
									$links[] = '↻ ' . $cname[ $rc ];
								}
							}
							if ( $links ) {
								$res['links'] = $links;
								if ( 'unchanged' === $res['action'] ) {
									$res['action'] = 'update';
								}
								if ( ! $dry ) {
									$plans->link( $pid, $lid, $scid, $add );
									$placed[ $lid ] = [ 'cat' => $scid, 'reps' => array_merge( $kept, $add ) ];
								}
							}
						}
					}
				}
				if ( ! $dry && $images && $lid && in_array( $res['action'], [ 'create', 'update', 'unchanged' ], true ) ) {
					$jobs[] = [ 'skill_id' => $lid, 'title' => $title, 'urls' => array_slice( $images, 0, SkillMedia::MAX ) ];
				}
			} catch ( ApiException $e ) {
				$res['action']  = 'error';
				$res['message'] = $e->getMessage();
			}
			++$sum[ $res['action'] ];
			$out[] = $res;
		}
		$notes = [];
		if ( $new_types ) {
			/* translators: %s: list of names */
			$notes[] = sprintf( $dry ? __( 'Deze vaardigheidscategorieën worden aangemaakt: %s. De kleur pas je daarna aan onder Instellingen.', 'online-basketball-coach' ) : __( 'Aangemaakte vaardigheidscategorieën: %s. De kleur pas je aan onder Instellingen.', 'online-basketball-coach' ), implode( ', ', $new_types ) );
		}
		if ( ! $dry ) {
			AuditLogger::log( $this->ctx->club, 'skill.imported', 'skill', 0, [ 'created' => $sum['create'], 'updated' => $sum['update'], 'plan_id' => $pid ] );
		}
		if ( $made ) {
			$notes[] = __( 'Er is een nieuw concept van het opleidingsplan gemaakt met deze vaardigheden.', 'online-basketball-coach' );
		}
		return [ 'summary' => $sum, 'rows' => $out, 'notes' => $notes, 'image_jobs' => $jobs ];
	}
}
