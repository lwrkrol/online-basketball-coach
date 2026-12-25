<?php
namespace OBC\Domain\Plans;

use OBC\Infrastructure\ApiException;
use OBC\Infrastructure\Audit\AuditLogger;
use OBC\Infrastructure\Authorization\Policy;
use OBC\Infrastructure\Context;
use OBC\Infrastructure\Db;
use OBC\Infrastructure\Input;
use OBC\Infrastructure\AttachmentStore;

defined( 'ABSPATH' ) || exit;

/**
 * Exercises of a club, following the exercise template of the NBB Masterplan: goal, game phase, linked skills from the
 * library, description, variation, decision-making accent (coach question) and an optional intended learning effect
 * (text fields as cleaned HTML; older plain text has no tags), the minimum number of players and an intensity (1-10).
 * Plus age categories, video links and diagrams. Diagrams are drawn in the app and stored as data (field, players,
 * lines); for now only for basketball clubs.
 * Everyone who can (TC via document.write, and everyone who trains a team) adds exercises. A new exercise goes into
 * the club's bank with the maker's name; the maker can mark it "not shared", then only he sees it. Only the maker
 * edits an exercise; the TC may delete shared ones. Everyone who adds exercises can copy one he sees (copy_of) as the
 * base for an exercise of his own; images are copied along, the original stays as it is.
 */
final class ExerciseService {

	public const PHASES       = [ 'attack', 'to_defense', 'defense', 'to_attack', 'all' ];
	public const MAX_PLAYERS  = 50;
	public const MAX_DIAGRAMS = 12;
	public const MAX_OBJECTS  = 200;
	public const LAYERS       = [ 'bucket', 'lane', 'three', 'center', 'nocharge' ];
	/** Colours a diagram object may have; none means the default look. */
	public const COLORS       = [ 'blue', 'red', 'orange', 'green', 'purple', 'grey' ];
	/** An underlay (image to trace, e.g. from a pdf) as a png/jpeg data url, at most this many bytes. */
	public const MAX_UNDERLAY = 600000;

	public function __construct( private Context $ctx ) {}

	public static function phase_labels(): array {
		return [
			'attack'     => __( 'Aanval', 'online-basketball-coach' ),
			'to_defense' => __( 'Transitie naar verdediging', 'online-basketball-coach' ),
			'defense'    => __( 'Verdediging', 'online-basketball-coach' ),
			'to_attack'  => __( 'Transitie naar aanval', 'online-basketball-coach' ),
			'all'        => __( 'Alle spelmomenten', 'online-basketball-coach' ),
		];
	}

	/**
	 * Core and game principles per phase, from the overview table in chapter 2 of the NBB Masterplan. Basketball only.
	 */
	public static function phase_info(): array {
		return [
			'attack'     => [ __( 'Voordeel creëren en benutten', 'online-basketball-coach' ), [ 'Spacing & Positie', 'Timing & Passinglijnen', 'Drive & Kick', 'Create Advantage 1v1', 'Screening', 'Herkennen van Mismatch', 'Use of Advantage' ] ],
			'to_defense' => [ __( 'Direct omschakelen na balverlies', 'online-basketball-coach' ), [ 'Rebounding-aanvallend', 'Immediate Defensive Transition', 'Stop the Ball Early', 'Defending Numerical Advantages', 'Defending Spatial Advantages' ] ],
			'defense'    => [ __( 'Score voorkomen, bal heroveren', 'online-basketball-coach' ), [ 'Protect the Paint', 'Help & Recover', 'Close-Out & Contain', 'Communicatie & Assignments', 'Box-Out & Positioning', 'Switching/Rotations' ] ],
			'to_attack'  => [ __( 'Numeriek voordeel uitspelen', 'online-basketball-coach' ), [ 'Secure Rebound & Outlet', 'Fastbreak/Early Offense', 'Exploiting Numerical Advantages', 'Exploiting Spatial Advantages', 'Secondary Break & Flow' ] ],
			'all'        => [ __( 'Geldt continu', 'online-basketball-coach' ), [ 'Rebounden', 'Decision-Making onder druk', 'Tempo Control', 'Balance Offense-Defense' ] ],
		];
	}

	/** Diagrams (drawing a court): always on, this is a basketball platform. */
	public static function diagrams_enabled( Context $ctx ): bool {
		return true;
	}

	/** Who may add exercises: the TC (document.write) and everyone who trains a team. */
	public static function may_create( Context $ctx ): bool {
		return $ctx->can( 'document.write' ) || null !== $ctx->team_scope() || ( $ctx->user && Policy::trainer_teams( (int) $ctx->user, (int) $ctx->club ) );
	}

	private function need(): void {
		if ( ! self::may_create( $this->ctx ) ) {
			throw ApiException::forbidden();
		}
	}

	/*
	 * Visibility across workspaces (Online Basketball Coach):
	 *  - own: the exercises of this workspace (the coach's own; in the central bank: the central exercises);
	 *  - central: the central exercise bank of the site, for every coach;
	 *  - shared: exercises another coach shared with all coaches;
	 *  - coach: unshared exercises of other coaches, seen only by site administrators.
	 * Only the own workspace's exercises are edited; the rest can be used in trainings and copied.
	 * Exercise ids are unique over the whole table, so they never collide between workspaces.
	 */

	private function mine( array $r ): bool {
		return (int) $r['club_id'] === (int) $this->ctx->club;
	}

	public static function site_admin( Context $ctx ): bool {
		return $ctx->user && Policy::is_platform_admin( (int) $ctx->user );
	}

	private static function sees( Context $ctx, array $r ): bool {
		$club = (int) $r['club_id'];
		return $club === (int) $ctx->club || $club === \OBC\Domain\Core\ClubService::central_id( false ) || (int) $r['shared'] || self::site_admin( $ctx );
	}

	private function visible( array $r ): bool {
		return self::sees( $this->ctx, $r );
	}

	private function source( array $r ): string {
		if ( (int) $r['club_id'] === \OBC\Domain\Core\ClubService::central_id( false ) ) {
			return 'central';
		}
		return $this->mine( $r ) ? 'own' : ( (int) $r['shared'] ? 'shared' : 'coach' );
	}

	/** An exercise by id, in any workspace (null when it does not exist). */
	public static function find_any( int $id ): ?array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::table( 'exercises' ) . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore
		return $r ?: null;
	}

	/** All exercises the user sees, over all workspaces, by title. */
	public static function rows_visible( Context $ctx ): array {
		global $wpdb;
		$t = Db::table( 'exercises' );
		if ( self::site_admin( $ctx ) ) {
			return $wpdb->get_results( "SELECT * FROM {$t} ORDER BY title", ARRAY_A ) ?: []; // phpcs:ignore
		}
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE club_id = %d OR club_id = %d OR shared = 1 ORDER BY title", $ctx->club, \OBC\Domain\Core\ClubService::central_id( false ) ), ARRAY_A ) ?: []; // phpcs:ignore
	}

	private function may_edit( array $r ): bool {
		return $this->mine( $r ) && ! $this->locked( $r );
	}

	private function may_delete( array $r ): bool {
		return $this->mine( $r ) && ! $this->locked( $r );
	}

	/** The Masterplan exercises (come with loading the Masterplan) are kept by the site administrator only. */
	private function locked( array $r ): bool {
		$uid = (int) $this->ctx->user;
		return $uid && ! empty( $r['origin_plan_id'] ) && ! Policy::is_platform_admin( $uid );
	}

	/** A stored image of another exercise (possibly of another workspace) as a new file of this workspace. */
	private function duplicate_image( array $m, ?int $from_club = null ): ?array {
		$src = AttachmentStore::path( $from_club ?? $this->ctx->club, $m );
		if ( ! $src || ! is_readable( $src ) ) {
			return null;
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$tmp = wp_tempnam( 'obc-img' );
		if ( ! @copy( $src, $tmp ) ) { // phpcs:ignore
			return null;
		}
		return [ 'path' => AttachmentStore::store_local( $this->ctx->club, $tmp, pathinfo( $m['path'], PATHINFO_EXTENSION ) ?: 'jpg' ) ] + $m;
	}

	private function need_edit( array $r ): void {
		if ( ! $this->may_edit( $r ) ) {
			throw ApiException::forbidden();
		}
	}

	/** Exercises the current user sees: own, central bank, shared by coaches (site admin: all). */
	public static function visible_ids( Context $ctx ): array {
		return array_map( static fn( $r ) => (int) $r['id'], self::rows_visible( $ctx ) );
	}

	/** Ids of skills and age categories of other workspaces, translated to this one by skill title and category code. */
	private array $xmap = [ 'skill' => [], 'cat' => [] ];

	private function build_xmap( array $rows, array $skills, array $cats ): void {
		global $wpdb;
		$sid = [];
		$cid = [];
		foreach ( $rows as $r ) {
			if ( ! $this->mine( $r ) ) {
				$sid = array_merge( $sid, SkillLibrary::ids( $r['skill_ids'] ) );
				$cid = array_merge( $cid, SkillLibrary::ids( $r['category_ids'] ) );
			}
		}
		$by_title = [];
		foreach ( $skills as $s ) {
			$by_title[ mb_strtolower( trim( $s['title'] ) ) ] = (int) $s['id'];
		}
		$by_code = [];
		foreach ( $cats as $c ) {
			$by_code[ strtoupper( $c['code'] ) ] = (int) $c['id'];
		}
		if ( $sid ) {
			$sid = array_values( array_unique( $sid ) );
			// Copies of central skills point at them (central_id); the rest is matched by name below.
			foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT id, central_id FROM ' . Db::table( 'skill_library' ) . ' WHERE club_id = %d AND central_id IN (' . implode( ',', array_fill( 0, count( $sid ), '%d' ) ) . ')', array_merge( [ $this->ctx->club ], $sid ) ), ARRAY_A ) ?: [] as $x ) { // phpcs:ignore
				if ( isset( $skills[ (int) $x['id'] ] ) ) {
					$this->xmap['skill'][ (int) $x['central_id'] ] = (int) $x['id'];
				}
			}
			foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT id, title FROM ' . Db::table( 'skill_library' ) . ' WHERE id IN (' . implode( ',', array_fill( 0, count( $sid ), '%d' ) ) . ')', $sid ), ARRAY_A ) ?: [] as $x ) { // phpcs:ignore
				$t = mb_strtolower( trim( $x['title'] ) );
				if ( isset( $by_title[ $t ] ) && ! isset( $this->xmap['skill'][ (int) $x['id'] ] ) ) {
					$this->xmap['skill'][ (int) $x['id'] ] = $by_title[ $t ];
				}
			}
		}
		if ( $cid ) {
			$cid = array_values( array_unique( $cid ) );
			foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT id, code FROM ' . Db::table( 'categories' ) . ' WHERE id IN (' . implode( ',', array_fill( 0, count( $cid ), '%d' ) ) . ')', $cid ), ARRAY_A ) ?: [] as $x ) { // phpcs:ignore
				$c = strtoupper( $x['code'] );
				if ( isset( $by_code[ $c ] ) ) {
					$this->xmap['cat'][ (int) $x['id'] ] = $by_code[ $c ];
				}
			}
		}
	}

	private static function flag( array $in, string $k, bool $default ): bool {
		if ( ! array_key_exists( $k, $in ) ) {
			return $default;
		}
		return ! in_array( $in[ $k ], [ false, 0, '0', 'false', '', null ], true );
	}

	private array $authors = [];

	private function author( $uid ): ?string {
		$uid = (int) $uid;
		if ( ! $uid ) {
			return null;
		}
		if ( ! array_key_exists( $uid, $this->authors ) ) {
			$u                      = get_userdata( $uid );
			$this->authors[ $uid ] = $u ? $u->display_name : null;
		}
		return $this->authors[ $uid ];
	}

	/** One diagram from the app, cleaned: field settings, at most 200 objects, coordinates clamped, labels as plain text. */
	public static function diagram( $d ): array {
		if ( ! is_array( $d ) ) {
			throw ApiException::invalid( 'invalid_diagram', __( 'Het diagram kon niet worden gelezen.', 'online-basketball-coach' ) );
		}
		$f      = is_array( $d['field'] ?? null ) ? $d['field'] : [];
		$given  = is_array( $f['layers'] ?? null ) ? $f['layers'] : [];
		$layers = [];
		foreach ( self::LAYERS as $k ) {
			$layers[ $k ] = ! array_key_exists( $k, $given ) || ! empty( $given[ $k ] );
		}
		$num   = static fn( $v ) => is_numeric( $v ) ? round( max( -50.0, min( 330.0, (float) $v ) ), 1 ) : 0.0;
		$label = static fn( $v, int $max ) => is_scalar( $v ) ? mb_substr( sanitize_text_field( (string) $v ), 0, $max ) : '';
		$color = static fn( array $o ) => in_array( $o['color'] ?? '', self::COLORS, true ) ? [ 'color' => $o['color'] ] : [];
		$objs  = [];
		foreach ( array_slice( is_array( $d['objects'] ?? null ) ? array_values( $d['objects'] ) : [], 0, self::MAX_OBJECTS ) as $o ) {
			if ( ! is_array( $o ) ) {
				continue;
			}
			$kind = $o['kind'] ?? '';
			if ( 'player' === $kind ) {
				$objs[] = [
					'kind'  => 'player',
					'style' => in_array( $o['style'] ?? '', [ 'attack', 'ball', 'alt', 'defense' ], true ) ? $o['style'] : 'attack',
					'label' => $label( $o['label'] ?? '', 12 ),
					'x'     => $num( $o['x'] ?? 0 ),
					'y'     => $num( $o['y'] ?? 0 ),
				] + $color( $o );
			} elseif ( 'misc' === $kind && in_array( $o['what'] ?? '', [ 'basket', 'ball', 'pole', 'pylon', 'text' ], true ) ) {
				$objs[] = [
					'kind'  => 'misc',
					'what'  => $o['what'],
					'x'     => $num( $o['x'] ?? 0 ),
					'y'     => $num( $o['y'] ?? 0 ),
					'rot'   => is_numeric( $o['rot'] ?? null ) ? (int) round( fmod( (float) $o['rot'], 360 ) ) : 0,
					'label' => 'text' === $o['what'] ? $label( $o['label'] ?? '', 80 ) : '',
				] + $color( $o );
			} elseif ( 'line' === $kind && in_array( $o['type'] ?? '', [ 'move', 'pass', 'dribble', 'screen' ], true ) ) {
				$nodes = [];
				foreach ( array_slice( is_array( $o['nodes'] ?? null ) ? array_values( $o['nodes'] ) : [], 0, 10 ) as $n ) {
					if ( ! is_array( $n ) ) {
						continue;
					}
					$t    = ! $nodes ? 'M' : ( 'Q' === ( $n['t'] ?? '' ) ? 'Q' : 'L' );
					$node = [ 't' => $t, 'x' => $num( $n['x'] ?? 0 ), 'y' => $num( $n['y'] ?? 0 ) ];
					if ( 'Q' === $t ) {
						$node['cx'] = $num( $n['cx'] ?? 0 );
						$node['cy'] = $num( $n['cy'] ?? 0 );
					}
					$nodes[] = $node;
				}
				if ( count( $nodes ) >= 2 ) {
					$objs[] = [ 'kind' => 'line', 'type' => $o['type'], 'nodes' => $nodes ] + $color( $o );
				}
			}
		}
		$out = [];
		$u   = is_array( $d['underlay'] ?? null ) ? $d['underlay'] : null;
		if ( $u && is_string( $u['src'] ?? null ) && strlen( $u['src'] ) <= self::MAX_UNDERLAY && preg_match( '#^data:image/(png|jpeg);base64,[A-Za-z0-9+/=]+$#', $u['src'] ) ) {
			$f2              = static fn( $v, float $lo, float $hi, float $def ) => is_numeric( $v ) ? round( max( $lo, min( $hi, (float) $v ) ), 2 ) : $def;
			$out['underlay'] = [ 'src' => $u['src'], 'opacity' => $f2( $u['opacity'] ?? null, 0.1, 1, 0.5 ), 'scale' => $f2( $u['scale'] ?? null, 0.4, 2.5, 1 ), 'dx' => $f2( $u['dx'] ?? null, -90, 90, 0 ), 'dy' => $f2( $u['dy'] ?? null, -160, 160, 0 ) ];
		}
		return $out + [
			'caption' => $label( $d['caption'] ?? '', 1000 ),
			'field'   => [ 'size' => 'half' === ( $f['size'] ?? '' ) ? 'half' : 'full', 'margin' => ! empty( $f['margin'] ), 'layers' => $layers ],
			'objects' => $objs,
		];
	}

	/** The text fields of an exercise, in the order of the editor (all rich text). */
	public const TEXT = [ 'situation', 'goal', 'effect', 'setup', 'description', 'easier', 'harder', 'variation', 'question', 'coaching' ];

	/**
	 * The exercise card: only the practical facts {minutes, material}; everything else on the printed card comes from
	 * the exercise itself. $legacy keeps the texts of the old card (easier, harder, kern) for the move into the exercise.
	 */
	public static function card_in( $in, bool $legacy = false ): ?array {
		if ( ! is_array( $in ) ) {
			return null;
		}
		$out = [];
		$min = $in['minutes'] ?? null;
		if ( is_numeric( $min ) && (int) $min >= 1 && (int) $min <= 180 ) {
			$out['minutes'] = (int) $min;
		}
		$mat = is_scalar( $in['material'] ?? null ) ? trim( (string) preg_replace( '/[ \t]+/', ' ', wp_strip_all_tags( (string) $in['material'] ) ) ) : '';
		if ( '' !== $mat ) {
			$out['material'] = mb_substr( $mat, 0, 200 );
		}
		if ( $legacy ) {
			foreach ( [ 'easier', 'harder' ] as $k ) {
				if ( is_scalar( $in[ $k ] ?? null ) && '' !== trim( (string) $in[ $k ] ) ) {
					$out[ $k ] = mb_substr( wp_strip_all_tags( (string) $in[ $k ] ), 0, 600 );
				}
			}
			if ( is_array( $in['kern'] ?? null ) ) {
				$out['kern'] = array_intersect_key( $in['kern'], array_flip( [ 'situation', 'setup' ] ) );
			}
		}
		return $out ?: null;
	}

	/**
	 * Older exercises and import files keep the set-up in the description ("Opstelling: …"), Makkelijker/Moeilijker in
	 * the variation and texts on the card. Moves them to their own fields, only where the input does not give those
	 * fields itself (the editor always does). Works on input arrays and on stored rows.
	 */
	public static function upgrade( array $in ): array {
		$has = static fn( $k ) => array_key_exists( $k, $in ) && '' !== trim( wp_strip_all_tags( (string) $in[ $k ] ) );
		$p   = static fn( $t ) => '<p>' . esc_html( trim( (string) $t ) ) . '</p>';
		$cap = static fn( $html ) => preg_replace_callback( '/^(<p>\s*)(\p{Ll})/u', static fn( $m ) => $m[1] . mb_strtoupper( $m[2] ), $html );
		$label = static function ( string $html, string $name ): array {
			// Paragraphs that start with <strong>Name:</strong> (also "Name</strong>:"), taken out of the html.
			$got = [];
			$rest = preg_replace_callback(
				'~<p>\s*<(strong|b)>\s*' . $name . '\s*:?\s*</\1>\s*:?\s*(.*?)</p>~isu',
				static function ( $m ) use ( &$got ) {
					$got[] = '<p>' . trim( $m[2] ) . '</p>';
					return '';
				},
				$html
			);
			return [ implode( '', $got ), trim( (string) $rest ) ];
		};
		if ( ! array_key_exists( 'setup', $in ) && isset( $in['description'] ) && is_string( $in['description'] ) ) {
			[ $setup, $rest ] = $label( $in['description'], 'Opstelling' );
			if ( '' === $setup ) {
				[ $setup, $rest ] = $label( $in['description'], 'Set-?up' );
			}
			if ( '' !== $setup ) {
				$in['setup']       = $cap( $setup );
				$in['description'] = $rest;
			}
		}
		if ( ! array_key_exists( 'easier', $in ) && ! array_key_exists( 'harder', $in ) && isset( $in['variation'] ) && is_string( $in['variation'] ) ) {
			[ $easy, $rest ]  = $label( $in['variation'], 'Makkelijker' );
			[ $hard, $rest ]  = $label( $rest, 'Moeilijker' );
			if ( '' === $easy && '' === $hard ) {
				[ $easy, $rest ] = $label( $in['variation'], 'Easier' );
				[ $hard, $rest ] = $label( $rest, 'Harder' );
			}
			if ( '' !== $easy || '' !== $hard ) {
				$in['easier']    = $cap( $easy );
				$in['harder']    = $cap( $hard );
				$in['variation'] = '' !== trim( wp_strip_all_tags( $rest ) ) ? $rest : '';
			}
		}
		$card = is_string( $in['card'] ?? null ) ? json_decode( $in['card'], true ) : ( $in['card'] ?? null );
		if ( is_array( $card ) ) {
			foreach ( [ 'easier', 'harder' ] as $k ) {
				if ( ! $has( $k ) && is_scalar( $card[ $k ] ?? null ) && '' !== trim( (string) $card[ $k ] ) ) {
					$in[ $k ] = $p( wp_strip_all_tags( (string) $card[ $k ] ) );
				}
			}
			$kern = is_array( $card['kern'] ?? null ) ? $card['kern'] : [];
			foreach ( [ 'situation', 'setup' ] as $k ) {
				if ( ! $has( $k ) && is_scalar( $kern[ $k ] ?? null ) && '' !== trim( (string) $kern[ $k ] ) ) {
					$in[ $k ] = '<p>' . wp_kses( (string) $kern[ $k ], [ 'strong' => [], 'em' => [] ] ) . '</p>';
				}
			}
		}
		if ( isset( $in['coaching'] ) && is_string( $in['coaching'] ) ) {
			[ $rules, $rest ] = self::split_rules( $in['coaching'] );
			if ( $rules ) {
				$q              = is_string( $in['question'] ?? null ) ? $in['question'] : '';
				$keep           = self::split_rules( $q )[0];
				$in['question'] = '<ul><li>' . implode( '</li><li>', array_merge( $keep, $rules ) ) . '</li></ul>';
				$in['coaching'] = $rest;
			}
		}
		return $in;
	}

	/**
	 * The "Als …, dan …" rules in a text (list items or paragraphs that start with Als, or If on an English site) and the text without them.
	 * They belong in the decision-making accent (question); coaching points are what the coach watches.
	 */
	public static function split_rules( string $html ): array {
		$rules = [];
		$rest  = preg_replace_callback(
			'~<(li|p)>(.*?)</\1>~isu',
			static function ( $m ) use ( &$rules ) {
				if ( preg_match( '/^\s*(<(strong|em|b)>\s*)?(als|if)\b/iu', $m[2] ) ) {
					$rules[] = trim( $m[2] );
					return '';
				}
				return $m[0];
			},
			$html
		);
		$rest = preg_replace( '~<(ul|ol)>\s*</\1>~i', '', (string) $rest );
		return [ $rules, '' !== trim( wp_strip_all_tags( $rest ) ) ? trim( $rest ) : '' ];
	}

	/** The stored card as an object for the app (empty object when there is none). */
	public static function card_out( $json ): array {
		$d = is_string( $json ) && '' !== $json ? json_decode( $json, true ) : null;
		return self::card_in( $d ) ?? [];
	}

	private static function diagrams_out( $json ): array {
		$list = is_string( $json ) && '' !== $json ? json_decode( $json, true ) : [];
		return is_array( $list ) ? array_values( array_filter( $list, 'is_array' ) ) : [];
	}

	/** Validated fields; $create requires a name. */
	private function fields( array $in, bool $create ): array {
		$out = [];
		if ( $create || array_key_exists( 'title', $in ) ) {
			$out['title'] = Input::str( $in, 'title', 160 );
			if ( '' === $out['title'] ) {
				throw ApiException::invalid( 'required', __( 'Geef de oefening een naam.', 'online-basketball-coach' ), [ 'field' => 'title' ] );
			}
		}
		if ( array_key_exists( 'tags', $in ) ) {
			$out['tags'] = self::tags_in( $in['tags'] );
		}
		$in = self::upgrade( $in );
		// Text fields are edited with the same WYSIWYG as the wiki: HTML cleaned with the wiki's tag list.
		foreach ( self::TEXT as $k ) {
			if ( array_key_exists( $k, $in ) ) {
				$html      = is_scalar( $in[ $k ] ) ? \OBC\Infrastructure\Html::clean( (string) $in[ $k ] ) : '';
				$out[ $k ] = '' !== trim( wp_strip_all_tags( $html ) ) ? mb_substr( $html, 0, 20000 ) : null;
			}
		}
		// Leerlijn: {skills: [codes], ages: {U10: 'A'}} sets the classification by hand; 'auto' goes back to the proposal.
		if ( array_key_exists( 'lrn', $in ) ) {
			if ( 'auto' === $in['lrn'] || null === $in['lrn'] ) {
				$out['lrn_mode'] = 'auto';
			} elseif ( is_array( $in['lrn'] ) ) {
				$known = \OBC\Domain\Leerlijn\Leerlijn::skills();
				$codes = array_values( array_filter( \OBC\Domain\Leerlijn\Classifier::skill_codes( implode( ',', array_map( 'strval', (array) ( $in['lrn']['skills'] ?? [] ) ) ) ), static fn( $c ) => isset( $known[ $c ] ) ) );
				$ages  = [];
				foreach ( (array) ( $in['lrn']['ages'] ?? [] ) as $a => $ph ) {
					$ages[] = $a . ':' . $ph;
				}
				$ages              = \OBC\Domain\Leerlijn\Classifier::ages_in( implode( ',', $ages ) );
				if ( ! array_key_exists( 'ages', $in['lrn'] ) ) {
					// The editor no longer asks for a phase per age: it follows from the leerlijn.
					$cats = $in['category_ids'] ?? '';
					$ages = \OBC\Domain\Leerlijn\Classifier::ages_for( $codes, is_array( $cats ) ? implode( ',', array_map( 'intval', $cats ) ) : (string) $cats );
				}
				$out['lrn_skills'] = $codes ? implode( ',', array_slice( $codes, 0, 40 ) ) : null;
				$out['lrn_ages']   = $ages ? \OBC\Domain\Leerlijn\Classifier::ages_out( $ages ) : null;
				$out['lrn_mode']   = 'manual';
			}
		}
		if ( $create || array_key_exists( 'phase', $in ) ) {
			$out['phase'] = Input::enum( $in, 'phase', self::PHASES, 'all' );
			if ( null === $out['phase'] ) {
				throw ApiException::invalid( 'invalid_phase', __( 'Kies een spelmoment.', 'online-basketball-coach' ), [ 'field' => 'phase' ] );
			}
		}
		if ( array_key_exists( 'skill_ids', $in ) ) {
			$have             = array_map( 'intval', array_column( SkillLibrary::visible_rows( $this->ctx ), 'id' ) );
			$ids              = array_values( array_intersect( SkillLibrary::ids( $in['skill_ids'] ), $have ) );
			$out['skill_ids'] = $ids ? implode( ',', array_slice( $ids, 0, 60 ) ) : null;
		}
		if ( array_key_exists( 'category_ids', $in ) ) {
			$have                = array_map( 'intval', array_column( PlanService::categories_for( $this->ctx ), 'id' ) );
			$ids                 = array_values( array_intersect( SkillLibrary::ids( $in['category_ids'] ), $have ) );
			$out['category_ids'] = $ids ? implode( ',', $ids ) : null;
		}
		// Minimum number of players and intensity (1-10): optional, empty clears.
		foreach ( [ 'min_players' => [ self::MAX_PLAYERS, __( 'Vul een aantal spelers in van 1 tot %d.', 'online-basketball-coach' ) ], 'intensity' => [ 10, __( 'Kies een intensiteit van 1 tot %d.', 'online-basketball-coach' ) ] ] as $k => [ $max, $msg ] ) {
			if ( array_key_exists( $k, $in ) ) {
				$v = $in[ $k ];
				if ( null === $v || '' === $v ) {
					$out[ $k ] = null;
				} elseif ( ! is_numeric( $v ) || (int) $v != $v || (int) $v < 1 || (int) $v > $max ) { // phpcs:ignore
					throw ApiException::invalid( 'invalid_' . $k, sprintf( $msg, $max ), [ 'field' => $k ] );
				} else {
					$out[ $k ] = (int) $v;
				}
			}
		}
		if ( array_key_exists( 'card', $in ) ) {
			$card        = self::card_in( $in['card'] );
			$out['card'] = $card ? wp_json_encode( $card ) : null;
		}
		if ( array_key_exists( 'videos', $in ) ) {
			$list = [];
			foreach ( is_array( $in['videos'] ) ? $in['videos'] : [] as $v ) {
				$url = is_array( $v ) ? (string) ( $v['url'] ?? '' ) : (string) $v;
				if ( '' === trim( $url ) ) {
					continue;
				}
				$item = SkillMedia::video( $url, 'videos' );
				if ( ! in_array( $item['url'], array_column( $list, 'url' ), true ) ) {
					$list[] = $item;
				}
			}
			$out['_videos'] = $list;
		}
		if ( array_key_exists( 'diagrams', $in ) ) {
			$raw = is_array( $in['diagrams'] ) ? array_values( $in['diagrams'] ) : [];
			if ( $raw && ! self::diagrams_enabled( $this->ctx ) ) {
				throw ApiException::invalid( 'diagrams_unavailable', __( 'Diagrammen zijn voorlopig alleen beschikbaar voor basketbal.', 'online-basketball-coach' ), [ 'field' => 'diagrams' ] );
			}
			if ( count( $raw ) > self::MAX_DIAGRAMS ) {
				/* translators: %d: maximum */
				throw ApiException::invalid( 'too_many_diagrams', sprintf( __( 'Maximaal %d diagrammen per oefening.', 'online-basketball-coach' ), self::MAX_DIAGRAMS ), [ 'field' => 'diagrams' ] );
			}
			$out['diagrams'] = $raw ? wp_json_encode( array_map( [ self::class, 'diagram' ], $raw ) ) : null;
		}
		return $out;
	}

	private function present( array $r, array $skills, array $cats, bool $full = true ): array {
		$mine = $this->mine( $r );
		$sids = SkillLibrary::ids( $r['skill_ids'] );
		$cids = SkillLibrary::ids( $r['category_ids'] );
		if ( ! $mine ) {
			$sids = array_values( array_unique( array_filter( array_map( fn( $id ) => $this->xmap['skill'][ $id ] ?? 0, $sids ) ) ) );
			$cids = array_values( array_unique( array_filter( array_map( fn( $id ) => $this->xmap['cat'][ $id ] ?? 0, $cids ) ) ) );
		}
		$source = $this->source( $r );
		return [
			'id'           => (int) $r['id'],
			'title'        => $r['title'],
			'tags'         => array_values( array_filter( explode( ',', (string) ( $r['tags'] ?? '' ) ), 'strlen' ) ),
			'phase'        => in_array( $r['phase'], self::PHASES, true ) ? $r['phase'] : 'all',
			'min_players'  => (int) ( $r['min_players'] ?? 0 ) ?: null,
			'intensity'    => (int) ( $r['intensity'] ?? 0 ) ?: null,
			'card'         => (object) self::card_out( $r['card'] ?? null ),
			'goal'         => (string) $r['goal'],
			'situation'    => $full ? (string) ( $r['situation'] ?? '' ) : '',
			'setup'        => $full ? (string) ( $r['setup'] ?? '' ) : '',
			'description'  => $full ? (string) $r['description'] : '',
			'easier'       => $full ? (string) ( $r['easier'] ?? '' ) : '',
			'harder'       => $full ? (string) ( $r['harder'] ?? '' ) : '',
			'variation'    => $full ? (string) $r['variation'] : '',
			'question'     => $full ? (string) $r['question'] : '',
			'coaching'     => $full ? (string) ( $r['coaching'] ?? '' ) : '',
			'effect'       => $full ? (string) $r['effect'] : '',
			'skill_ids'    => array_values( array_filter( $sids, static fn( $id ) => isset( $skills[ $id ] ) ) ),
			'category_ids' => array_values( array_filter( array_keys( $cats ), static fn( $id ) => in_array( $id, $cids, true ) ) ),
			'images'       => self::images_out( (int) $r['id'], $r['media'], $this->ctx->club ),
			'source'       => $source,
			'videos'       => array_map( static fn( $m ) => [ 'url' => $m['url'], 'embed' => SkillMedia::embed( $m['url'] ), 'host' => preg_replace( '/^www\./', '', (string) wp_parse_url( $m['url'], PHP_URL_HOST ) ) ], array_values( array_filter( SkillMedia::decode( $r['media'] ), static fn( $m ) => 'video' === $m['k'] ) ) ),
			'diagrams'     => $full ? self::diagrams_out( $r['diagrams'] ) : [],
			'n_diagrams'   => $r['diagrams'] ? count( (array) json_decode( (string) $r['diagrams'], true ) ) : 0,
			'light'        => ! $full,
			'text'         => $full ? '' : self::plain_excerpt( (string) $r['description'], 160 ),
			'shared'       => (bool) (int) $r['shared'],
			'mine'         => $mine,
			'author'       => 'central' === $source || 'own' === $source ? null : $this->author( $r['created_by'] ),
			'can_edit'     => $this->may_edit( $r ),
			'can_delete'   => $this->may_delete( $r ),
			'locked'       => $this->locked( $r ),
			'lrn'          => [ 'skills' => \OBC\Domain\Leerlijn\Classifier::skill_codes( $r['lrn_skills'] ?? '' ), 'ages' => (object) \OBC\Domain\Leerlijn\Classifier::ages_in( $r['lrn_ages'] ?? '' ), 'mode' => (string) ( $r['lrn_mode'] ?? '' ) ],
			'created_at'   => $r['created_at'],
			'updated_at'   => $r['updated_at'],
		];
	}

	/* ---------- tags of the central exercise bank (site administrator) ---------- */

	private function need_tag_admin(): void {
		if ( ! self::site_admin( $this->ctx ) || \OBC\Domain\Core\ClubService::central_id( false ) !== (int) $this->ctx->club ) {
			throw ApiException::forbidden();
		}
	}

	/** GET exercises/tags: every tag in the bank with the number of exercises. */
	public function tags(): array {
		$this->need_tag_admin();
		$count = [];
		foreach ( $this->ctx->repo( 'exercises' )->all() as $r ) {
			foreach ( array_filter( explode( ',', (string) $r['tags'] ), 'strlen' ) as $t ) {
				$k = mb_strtolower( $t );
				$count[ $k ] = [ 'tag' => $count[ $k ]['tag'] ?? $t, 'count' => ( $count[ $k ]['count'] ?? 0 ) + 1 ];
			}
		}
		$out = array_values( $count );
		usort( $out, static fn( $a, $b ) => strnatcasecmp( $a['tag'], $b['tag'] ) );
		return [ 'items' => $out ];
	}

	/**
	 * POST exercises/tags {action: rename|delete, from, to}: renames a tag in every exercise of the bank (to an existing
	 * tag = merge) or removes it. Returns the tag list and the bank.
	 */
	public function tags_update( array $in ): array {
		$this->need_tag_admin();
		$from = mb_strtolower( trim( ltrim( (string) ( $in['from'] ?? '' ), '#' ) ) );
		$del  = 'delete' === ( $in['action'] ?? '' );
		$to   = $del ? '' : (string) self::tags_in( [ (string) ( $in['to'] ?? '' ) ] );
		if ( '' === $from || ( ! $del && '' === $to ) ) {
			throw ApiException::invalid( 'tag', __( 'Vul een tag in.', 'online-basketball-coach' ) );
		}
		$repo = $this->ctx->repo( 'exercises' );
		$n    = 0;
		foreach ( $repo->all() as $r ) {
			$list = array_filter( explode( ',', (string) $r['tags'] ), 'strlen' );
			if ( ! in_array( $from, array_map( 'mb_strtolower', $list ), true ) ) {
				continue;
			}
			$new = [];
			foreach ( $list as $t ) {
				$new[] = mb_strtolower( $t ) === $from ? $to : $t;
			}
			$repo->update( (int) $r['id'], [ 'tags' => self::tags_in( array_filter( $new, 'strlen' ) ), 'updated_by' => $this->ctx->user ?: null ] );
			++$n;
		}
		\OBC\Infrastructure\Audit\AuditLogger::log( $this->ctx->club, $del ? 'exercise_tag.deleted' : 'exercise_tag.renamed', 'club', $this->ctx->club, [ 'from' => $from, 'to' => $to, 'exercises' => $n ] );
		/* translators: %d: number of exercises */
		$notice = $del ? sprintf( _n( 'Tag verwijderd bij %d oefening.', 'Tag verwijderd bij %d oefeningen.', $n, 'online-basketball-coach' ), $n ) : sprintf( _n( 'Tag aangepast bij %d oefening.', 'Tag aangepast bij %d oefeningen.', $n, 'online-basketball-coach' ), $n );
		return $this->tags() + [ 'notice' => $notice, 'bank' => $this->list() ];
	}

	/** The fixed tag of a small sided game: a game with few players per side (2-tegen-2, 3-tegen-3, 4-tegen-4), as in TC Portaal. */
	public const SSG_TAG = 'Small sided game';

	/** Other spellings of the fixed tag, and tags that make an exercise a small sided game. */
	private const SSG_SAME  = [ 'small sided game', 'small-sided game', 'small sided games', 'small-sided games', 'ssg' ];
	private const SSG_HINTS = [ '2-tegen-2', '3-tegen-3', '4-tegen-4', '2 tegen 2', '3 tegen 3', '4 tegen 4', '2v2', '3v3', '4v4', '2 vs 2', '3 vs 3', '4 vs 4', '2-vs-2', '3-vs-3', '4-vs-4' ];

	/** Is this a small sided game: the fixed tag or one of its spellings, a game-form tag, or 2–4 against as many in the title? */
	public static function is_ssg( ?string $tags, string $title ): bool {
		foreach ( array_filter( explode( ',', (string) $tags ), 'strlen' ) as $t ) {
			$t = mb_strtolower( trim( $t ) );
			if ( in_array( $t, self::SSG_SAME, true ) || in_array( $t, self::SSG_HINTS, true ) ) {
				return true;
			}
		}
		return (bool) preg_match( '/(?<![\d.])([2-4])\s*-?\s*(?:tegen|vs?\.?|on|x)\s*-?\s*\1(?![\d.])/iu', $title );
	}

	/** The tags with the fixed tag for a small sided game (other spellings replaced); unchanged for anything else. */
	public static function ssg_tags( ?string $tags, string $title ): ?string {
		if ( ! self::is_ssg( $tags, $title ) ) {
			return $tags;
		}
		$list = array_filter( explode( ',', (string) $tags ), static fn( $t ) => '' !== trim( $t ) && ! in_array( mb_strtolower( trim( $t ) ), self::SSG_SAME, true ) );
		array_unshift( $list, self::SSG_TAG );
		return self::tags_in( $list );
	}

	/**
	 * One spelling per tag (dec. 2026): other spellings and longer or shorter forms of the same tag (lower case) and the
	 * tag they become. Saving and importing (Dutch site only) and
	 * migration v33 use it; Spelvorm/Partijvorm/Wedstrijdje stay apart.
	 */
	public const TAG_SAME = [
		'screens' => 'Screen',
		'downscreen' => 'Down screen',
		'backscreen' => 'Back screen',
		'give-and-go' => 'Give & go',
		'give and go' => 'Give & go',
		'closeout' => 'Close-out',
		'rebound' => 'Rebounden',
		'fastbreak' => 'Fast break',
		'dribbel' => 'Dribbelen',
		'lay-up' => 'Lay-ups',
		'pick-and-roll' => 'Pick & roll',
		'pick-and-pop' => 'Pick & pop',
		'drive-and-kick' => 'Drive & kick',
		'catch-and-shoot' => 'Catch & shoot',
		'pass-and-cut' => 'Pass & cut',
		'pass en beweeg' => 'Pass & cut',
		'box-out' => 'Uitboxen',
		'box-out & positioning' => 'Uitboxen',
		'postspel' => 'Post',
		'richtingsverandering' => 'Richtingverandering',
		'driepuntsschot' => 'Driepunter',
		'denial' => 'Deny',
		'flare' => 'Flare cut',
		'flash' => 'Flash cut',
		'curl' => 'Curl cut',
		'backdoor' => 'Backdoor cut',
		'kick-out pass' => 'Kick-out',
		'outlet pass' => 'Outlet',
		'uithouding' => 'Uithoudingsvermogen',
		'pass vanuit dribbel' => 'Pass uit de dribbel',
		'terugrennen' => 'Terugsprinten',
		'spin' => 'Spin dribble',
		'pivot' => 'Pivoteren',
		'sprongstop' => 'Jump stop',
		'helpverdediging' => 'Help',
		'hook' => 'Hook shot',
		'hand-off' => 'Dribble hand-off',
		'2-1' => '2-tegen-1',
		'3-2' => '3-tegen-2',
		'4-3' => '4-tegen-3',
		'romp' => 'Rompstabiliteit',
		'tussen man en basket' => 'Tussen man en basket blijven',
	];

	/** Tags from a list or a "a, b" text: cleaned, without #, one spelling (TAG_SAME, Dutch site), unique (case-insensitive), at most 1000 characters. */
	public static function tags_in( $raw ): ?string {
		$list = is_array( $raw ) ? $raw : preg_split( '/[,;]+/', (string) $raw );
		$out  = [];
		$same = '' === ContentI18n::lang(); // the fixed spellings are Dutch; a site in another language keeps its own tags
		foreach ( $list as $t ) {
			$t = mb_substr( trim( ltrim( sanitize_text_field( html_entity_decode( (string) $t, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ), '#' ) ), 0, 60 );
			if ( $same ) {
				$t = self::TAG_SAME[ mb_strtolower( $t ) ] ?? $t;
			}
			if ( '' !== $t && ! in_array( mb_strtolower( $t ), array_map( 'mb_strtolower', $out ), true ) ) {
				$out[] = $t;
			}
		}
		$s = implode( ',', $out );
		while ( mb_strlen( $s ) > 1000 ) {
			array_pop( $out );
			$s = implode( ',', $out );
		}
		return '' !== $s ? $s : null;
	}

	/** Plain text of rich text, cut at $max characters (for searching and a preview in the light list). */
	private static function plain_excerpt( string $html, int $max ): string {
		$t = trim( preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( preg_replace( '#</?(p|li|h[1-6]|ul|ol|br|div)\b[^>]*>#i', ' ', $html ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
		return mb_strlen( $t ) > $max ? rtrim( mb_substr( $t, 0, $max - 1 ) ) . '…' : $t;
	}

	/** Uploaded images of an exercise: [{n, url}], n = place in the media list (route exercises/{id}/media/{n}). */
	private static function images_out( int $id, $media, int $club ): array {
		$nonce = wp_create_nonce( 'wp_rest' );
		$out   = [];
		foreach ( SkillMedia::decode( $media ) as $n => $m ) {
			if ( 'image' === $m['k'] ) {
				$out[] = [ 'n' => $n, 'url' => add_query_arg( '_wpnonce', $nonce, rest_url( "obc/v1/clubs/{$club}/exercises/{$id}/media/{$n}" ) ) ];
			}
		}
		return $out;
	}

	/**
	 * New media list from the form: images kept (keep_images = their n; absent = keep all) followed by the videos.
	 * Files of dropped images are removed.
	 */
	private function merge_media( ?array $row, array &$f, array $in ): void {
		$old    = $row ? SkillMedia::decode( $row['media'] ) : [];
		$keep   = array_key_exists( 'keep_images', $in ) ? array_map( 'intval', is_array( $in['keep_images'] ) ? $in['keep_images'] : [] ) : null;
		$images = [];
		foreach ( $old as $n => $m ) {
			if ( 'image' !== $m['k'] ) {
				continue;
			}
			if ( null === $keep || in_array( $n, $keep, true ) ) {
				$images[] = $m;
			} else {
				AttachmentStore::remove( $this->ctx->club, [ 'kind' => 'file', 'path' => $m['path'] ] );
			}
		}
		$videos = $f['_videos'] ?? array_values( array_filter( $old, static fn( $m ) => 'video' === $m['k'] ) );
		unset( $f['_videos'] );
		if ( null === $keep && ! array_key_exists( 'videos', $in ) ) {
			return;
		}
		if ( count( $images ) + count( $videos ) > SkillMedia::MAX ) {
			/* translators: %d: maximum */
			throw ApiException::invalid( 'too_many_media', sprintf( __( 'Maximaal %d afbeeldingen en video’s per oefening.', 'online-basketball-coach' ), SkillMedia::MAX ), [ 'field' => 'videos' ] );
		}
		$f['media'] = SkillMedia::encode( array_merge( $images, $videos ) );
	}

	/** POST exercises/{id}/media: upload an image (png or jpg). */
	public function add_media( int $id, ?array $file ): array {
		$row = $this->ctx->repo( 'exercises' )->get( $id );
		$this->need_edit( $row );
		$list = SkillMedia::decode( $row['media'] );
		if ( ! $file ) {
			$sent = (int) ( $_SERVER['CONTENT_LENGTH'] ?? 0 ); // phpcs:ignore
			/* translators: %s: maximum size */
			throw ApiException::invalid( $sent ? 'file_too_large' : 'required', $sent ? sprintf( __( 'De afbeelding is te groot voor deze server (maximaal %s). Kies een kleinere afbeelding.', 'online-basketball-coach' ), size_format( wp_max_upload_size() ) ) : __( 'Kies een afbeelding.', 'online-basketball-coach' ) );
		}
		if ( count( $list ) >= SkillMedia::MAX ) {
			/* translators: %d: maximum */
			throw ApiException::invalid( 'too_many_media', sprintf( __( 'Maximaal %d afbeeldingen en video’s per oefening.', 'online-basketball-coach' ), SkillMedia::MAX ) );
		}
		$list[] = SkillMedia::image( $this->ctx->club, $file );
		$this->ctx->repo( 'exercises' )->update( $id, [ 'media' => SkillMedia::encode( $list ), 'updated_by' => $this->ctx->user ?: null ] );
		AuditLogger::log( $this->ctx->club, 'exercise.image_added', 'exercise', $id );
		return $this->list( [ 'item_id' => $id ] );
	}

	/** GET exercises/{id}/media/{n}: everyone who sees the exercise sees its images. */
	public function media( int $id, int $n ): void {
		$row = self::find_any( $id );
		if ( ! $row || ! $this->visible( $row ) ) {
			throw ApiException::not_found();
		}
		SkillMedia::stream( (int) $row['club_id'], SkillMedia::decode( $row['media'] ), $n, $row['title'] );
	}

	/**
	 * GET exercises: all exercises plus what the screen needs to show and filter them. The list is light: no diagrams
	 * and no long texts, only their number and a short plain text (light: true). Full items: GET exercises?ids=1,2,3
	 * (only those), and the item just saved (item_id).
	 */
	public function list( array $extra = [], ?array $ids = null ): array {
		$tmap   = array_column( PlanService::types_for( $this->ctx ), null, 'id' );
		$skills = [];
		foreach ( SkillLibrary::visible_rows( $this->ctx, [ 'orderby' => 'title' ] ) as $s ) {
			$t                          = $s['type_id'] ? ( $tmap[ (int) $s['type_id'] ] ?? null ) : null;
			$skills[ (int) $s['id'] ] = [ 'id' => (int) $s['id'], 'title' => $s['title'], 'type' => $t ? [ 'id' => (int) $t['id'], 'name' => $t['name'], 'color' => $t['color'] ] : null ];
		}
		$cats = [];
		foreach ( PlanService::categories_for( $this->ctx ) as $c ) {
			$cats[ (int) $c['id'] ] = [ 'id' => (int) $c['id'], 'name' => $c['name'], 'code' => $c['code'] ];
		}
		$labels = self::phase_labels();
		$info   = self::diagrams_enabled( $this->ctx ) ? self::phase_info() : [];
		$rows   = self::rows_visible( $this->ctx );
		$this->build_xmap( $rows, $skills, $cats );
		$full = [];
		if ( null !== $ids ) {
			$want = array_flip( array_map( 'intval', $ids ) );
			$rows = array_values( array_filter( $rows, static fn( $r ) => isset( $want[ (int) $r['id'] ] ) ) );
			$full = $want;
		} elseif ( ! empty( $extra['item_id'] ) ) {
			$full = [ (int) $extra['item_id'] => true ];
		}
		$central = (int) $this->ctx->club === \OBC\Domain\Core\ClubService::central_id( false );
		return [
			'items'      => array_values( array_map( fn( $r ) => $this->present( $r, $skills, $cats, isset( $full[ (int) $r['id'] ] ) ), $rows ) ),
			'is_central' => $central,
			'can_import_obc' => $central && Policy::is_platform_admin( (int) $this->ctx->user ) && ExerciseImport::available(),
			'can_import_start' => $central && Policy::is_platform_admin( (int) $this->ctx->user ) && StartpakketImport::available(),
			'site_admin' => self::site_admin( $this->ctx ),
			'content_lang' => ExerciseTranslator::language(),
			'translate'  => ExerciseTranslator::available( $this->ctx ),
			'skills'     => array_values( $skills ),
			'categories' => array_values( $cats ),
			'phases'     => array_map( static fn( $k ) => [ 'key' => $k, 'name' => $labels[ $k ] ] + ( isset( $info[ $k ] ) && ContentI18n::nbb() ? [ 'core' => $info[ $k ][0], 'principles' => $info[ $k ][1] ] : [] ), self::PHASES ),
			'can_edit'   => self::may_create( $this->ctx ),
			'diagrams'   => self::diagrams_enabled( $this->ctx ),
			'ai'         => self::diagrams_enabled( $this->ctx ) && DiagramVision::configured() && self::may_create( $this->ctx ),
			'pdf_ai'     => DiagramVision::configured() && self::may_create( $this->ctx ) && self::site_admin( $this->ctx ),
		] + $extra;
	}

	/** POST exercises / PATCH exercises/{id}. */
	public function save( ?int $id, array $in ): array {
		$repo = $this->ctx->repo( 'exercises' );
		if ( $id ) {
			$row = $repo->get( $id );
			$this->need_edit( $row );
			$f = $this->fields( $in, false );
			// The coach decides whether his exercise is shared with all coaches; the central bank is always visible.
			if ( array_key_exists( 'shared', $in ) ) {
				$f['shared'] = $this->is_central() || self::flag( $in, 'shared', false ) ? 1 : 0;
			}
			$this->merge_media( $row, $f, $in );
			$repo->update( $id, $f + [ 'updated_by' => $this->ctx->user ?: null ] );
			self::classify( $id );
			AuditLogger::log( $this->ctx->club, 'exercise.updated', 'exercise', $id );
		} else {
			$this->need();
			$f = $this->fields( $in, true );
			$this->merge_media( null, $f, $in );
			// A copy: the form brings the content; the images kept (keep_images, absent = all) are copied from the original.
			$from = Input::int( $in, 'copy_of' );
			if ( $from ) {
				$src = self::find_any( $from );
				if ( ! $src || ! $this->visible( $src ) ) {
					throw ApiException::not_found();
				}
				$keep   = array_key_exists( 'keep_images', $in ) ? array_map( 'intval', is_array( $in['keep_images'] ) ? $in['keep_images'] : [] ) : null;
				$copied = [];
				foreach ( SkillMedia::decode( $src['media'] ) as $n => $m ) {
					if ( 'image' === $m['k'] && ( null === $keep || in_array( $n, $keep, true ) ) ) {
						$dup = $this->duplicate_image( $m, (int) $src['club_id'] );
						if ( $dup ) {
							$copied[] = $dup;
						}
					}
				}
				if ( $copied ) {
					$f['media'] = SkillMedia::encode( array_slice( array_merge( $copied, SkillMedia::decode( $f['media'] ?? null ) ), 0, SkillMedia::MAX ) );
				}
			}
			$f['shared'] = $this->is_central() || self::flag( $in, 'shared', false ) ? 1 : 0;
			$f['tags']   = self::ssg_tags( $f['tags'] ?? null, (string) $f['title'] );
			$id = $repo->insert( $f + [ 'created_by' => $this->ctx->user ?: null, 'updated_by' => $this->ctx->user ?: null ] );
			self::classify( $id );
			AuditLogger::log( $this->ctx->club, 'exercise.created', 'exercise', $id, $from ? [ 'copy_of' => $from ] : [] );
		}
		return $this->list( [ 'item_id' => $id ] );
	}

	/** Leerlijn proposal for an exercise that is not classified by hand (after every save). */
	public static function classify( int $id ): void {
		global $wpdb;
		if ( ! \OBC\Domain\Leerlijn\Leerlijn::current() ) {
			return;
		}
		$t = Db::table( 'exercises' );
		$r = $wpdb->get_row( $wpdb->prepare( "SELECT id, skill_ids, category_ids, lrn_mode FROM {$t} WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore
		if ( $r && 'manual' !== $r['lrn_mode'] ) {
			$wpdb->update( $t, \OBC\Domain\Leerlijn\Classifier::auto_fields( $r ), [ 'id' => $id ] );
		}
	}

	private function is_central(): bool {
		return (int) $this->ctx->club === \OBC\Domain\Core\ClubService::central_id( false );
	}

	/**
	 * One exercise from an import into this workspace (the central bank): the same checks as the form, without the
	 * list afterwards. $images are media items already stored in this workspace. Returns the new id.
	 */
	public function import_one( array $in, array $images ): int {
		$this->need();
		$f      = $this->fields( $in, true );
		$videos = $f['_videos'] ?? [];
		unset( $f['_videos'] );
		$media       = array_slice( array_merge( $images, $videos ), 0, SkillMedia::MAX );
		$f['media']  = $media ? SkillMedia::encode( $media ) : null;
		$f['shared'] = $this->is_central() ? 1 : 0;
		$f['tags']   = self::ssg_tags( $f['tags'] ?? null, (string) $f['title'] );
		$id          = $this->ctx->repo( 'exercises' )->insert( $f + [ 'created_by' => $this->ctx->user ?: null, 'updated_by' => $this->ctx->user ?: null ] );
		self::classify( $id );
		AuditLogger::log( $this->ctx->club, 'exercise.imported', 'exercise', $id, [ 'title' => $f['title'] ] );
		return $id;
	}

	/** Fingerprint of an exercise's content: a change by the coach changes it. */
	public static function content_hash( array $r ): string {
		$keys = [ 'title', 'tags', 'phase', 'goal', 'description', 'variation', 'question', 'effect', 'skill_ids', 'category_ids', 'media', 'diagrams', 'min_players', 'intensity', 'shared' ];
		// Coaching points came later: only part of the fingerprint when filled, so older fingerprints stay valid.
		// Likewise the fields of the exercise in one place (situation, set-up, easier, harder).
		foreach ( [ 'coaching', 'situation', 'setup', 'easier', 'harder' ] as $k ) {
			if ( '' !== (string) ( $r[ $k ] ?? '' ) ) {
				$keys[] = $k;
			}
		}
		return sha1( wp_json_encode( array_map( static fn( $k ) => (string) ( $r[ $k ] ?? '' ), $keys ) ) );
	}

	/**
	 * Exercises of a plan template (Masterplan) into this workspace, linked to the template's skills (by name) and age
	 * categories (by code). An exercise with the same name is left alone. With a draft, each remembers it and its
	 * fingerprint, so deleting the draft removes the ones nobody changed or used. Returns the number added.
	 */
	public function import_template( array $rows, ?int $plan_id ): int {
		if ( ! $rows || ! self::may_create( $this->ctx ) ) {
			return 0;
		}
		$repo  = $this->ctx->repo( 'exercises' );
		$have  = [];
		// Also the central bank's: an exercise every coach already sees is not copied.
		foreach ( $this->is_central() ? $repo->all() : self::rows_visible( $this->ctx ) as $r ) {
			$have[ mb_strtolower( trim( (string) $r['title'] ) ) ] = true;
		}
		$skill = [];
		foreach ( SkillLibrary::visible_rows( $this->ctx ) as $r ) {
			$skill[ mb_strtolower( trim( (string) $r['title'] ) ) ] = (int) $r['id'];
		}
		$cats = [];
		foreach ( PlanService::categories_for( $this->ctx ) as $c ) {
			$cats[ mb_strtolower( (string) $c['code'] ) ] = (int) $c['id'];
		}
		$n = 0;
		foreach ( $rows as $row ) {
			$title = trim( (string) ( $row['title'] ?? '' ) );
			if ( '' === $title || isset( $have[ mb_strtolower( $title ) ] ) ) {
				continue;
			}
			try {
				$id = $this->import_one(
					[
						'title'        => $title,
						'tags'         => (array) ( $row['tags'] ?? [] ),
						'phase'        => (string) ( $row['phase'] ?? 'all' ),
						'goal'         => (string) ( $row['goal'] ?? '' ),
						'description'  => (string) ( $row['description'] ?? '' ),
						'variation'    => (string) ( $row['variation'] ?? '' ),
						'question'     => (string) ( $row['question'] ?? '' ),
						'coaching'     => (string) ( $row['coaching'] ?? '' ),
						'effect'       => (string) ( $row['effect'] ?? '' ),
						'skill_ids'    => array_values( array_unique( array_filter( array_map( static fn( $t ) => $skill[ mb_strtolower( \OBC\Domain\Core\CentralBank::alias_title( (string) $t ) ) ] ?? 0, (array) ( $row['skills'] ?? [] ) ) ) ) ),
						'category_ids' => array_values( array_filter( array_map( static fn( $c ) => $cats[ mb_strtolower( (string) $c ) ] ?? 0, (array) ( $row['ages'] ?? [] ) ) ) ),
						'min_players'  => $row['min_players'] ?? null,
						'intensity'    => $row['intensity'] ?? null,
						'diagrams'     => (array) ( $row['diagrams'] ?? [] ),
					],
					[]
				);
			} catch ( ApiException $e ) {
				continue;
			}
			$have[ mb_strtolower( $title ) ] = true;
			if ( $plan_id ) {
				$repo->update( $id, [ 'origin_plan_id' => $plan_id, 'origin_hash' => self::content_hash( $repo->get( $id ) ) ] );
			}
			++$n;
		}
		return $n;
	}

	/** Template exercises of a deleted draft: removed when unchanged and in no training; else they stay as the coach's own. */
	public static function purge_template( Context $ctx, int $plan_id ): int {
		global $wpdb;
		$repo = $ctx->repo( 'exercises' );
		$tt   = Db::table( 'trainings' );
		$gone = 0;
		foreach ( $repo->all( [ 'origin_plan_id' => $plan_id ] ) as $r ) {
			$id   = (int) $r['id'];
			$used = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$tt} WHERE blocks LIKE %s", '%"exercise_id":' . $id . ',%' ) ); // phpcs:ignore
			if ( ! $used && self::content_hash( $r ) === (string) $r['origin_hash'] ) {
				foreach ( SkillMedia::decode( $r['media'] ) as $m ) {
					if ( 'image' === $m['k'] ) {
						AttachmentStore::remove( $ctx->club, [ 'kind' => 'file', 'path' => $m['path'] ] );
					}
				}
				$repo->delete( $id );
				++$gone;
			} else {
				$repo->update( $id, [ 'origin_plan_id' => null, 'origin_hash' => null ] );
			}
		}
		return $gone;
	}

	/** DELETE exercises/{id}. */
	public function delete( int $id ): array {
		$row = $this->ctx->repo( 'exercises' )->get( $id );
		if ( ! $this->may_delete( $row ) ) {
			throw ApiException::forbidden();
		}
		foreach ( SkillMedia::decode( $row['media'] ) as $m ) {
			if ( 'image' === $m['k'] ) {
				AttachmentStore::remove( $this->ctx->club, [ 'kind' => 'file', 'path' => $m['path'] ] );
			}
		}
		TrainingService::forget_exercise( $this->ctx, $row );
		$this->ctx->repo( 'exercises' )->delete( $id );
		AuditLogger::log( $this->ctx->club, 'exercise.deleted', 'exercise', $id, [ 'title' => $row['title'] ] );
		return $this->list();
	}

	/** A skill leaves the library: take it out of every exercise. */
	public static function forget_skill( Context $ctx, int $lid ): void {
		$repo = $ctx->repo( 'exercises' );
		foreach ( $repo->all() as $r ) {
			$ids = SkillLibrary::ids( $r['skill_ids'] );
			if ( in_array( $lid, $ids, true ) ) {
				$left = array_values( array_diff( $ids, [ $lid ] ) );
				$repo->update( (int) $r['id'], [ 'skill_ids' => $left ? implode( ',', $left ) : null ] );
			}
		}
	}
}
