<?php
namespace OBC\Domain\Core;

use OBC\Domain\Plans\ExerciseService;
use OBC\Domain\Plans\PlanService;
use OBC\Domain\Plans\SkillLibrary;
use OBC\Domain\Plans\SkillMedia;
use OBC\Infrastructure\AttachmentStore;
use OBC\Infrastructure\Context;
use OBC\Infrastructure\Db;
use OBC\Infrastructure\Repositories\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * The central bank is the site's master library, kept by the site administrator: age categories, the skills of
 * onlinebasketballcoach.nl (and his own), the exercises of onlinebasketballcoach.nl linked to those skills and age
 * categories, and the Masterplan skills.
 *
 * A new coach gets a copy of every central skill except the Masterplan ones (source as in the bank, central_id = the
 * bank's skill, central_hash = fingerprint of his copy). Central exercises he sees directly; their skills map onto his
 * copies. Loading the Masterplan is his choice: then the Masterplan skills are copied from the bank and the Masterplan
 * exercises come into his own workspace. When the site administrator changes a skill in the bank, copies the coach
 * did not change follow.
 */
final class CentralBank {

	/** Source of a library skill: where it came from. */
	public const SOURCES = [ 'masterplan', 'bank', 'own', 'import' ];

	/** Source of a template row: the skill bank of onlinebasketballcoach.nl or the Masterplan. */
	public static function template_source( array $row ): string {
		return 'obc' === ( $row['group'] ?? '' ) ? 'bank' : 'masterplan';
	}

	private static function template(): array {
		$tpls = PlanService::templates( Context::system( 0 ) );
		return (array) ( $tpls['nbb-masterplan-2026'] ?? reset( $tpls ) ?: [] );
	}

	/**
	 * Lower-case title => template row. Masterplan techniques that are the same as a skill of onlinebasketballcoach.nl
	 * (e.g. Crossover = Cross over dribbel) are left out: that skill stands for both.
	 */
	public static function template_rows(): array {
		$out   = [];
		$alias = self::aliases();
		$nbb   = \OBC\Domain\Plans\ContentI18n::nbb();
		foreach ( (array) ( self::template()['skills'] ?? [] ) as $r ) {
			$k = mb_strtolower( (string) $r['title'] );
			// Without the NBB (a site in another language) the bank holds the skills of onlinebasketballcoach.nl only.
			if ( ! $nbb && 'obc' !== ( $r['group'] ?? '' ) ) {
				continue;
			}
			if ( ! isset( $alias[ $k ] ) ) {
				$out[ $k ] = $r;
			}
		}
		return $out;
	}

	/** Lower-case Masterplan title => title of the skill of onlinebasketballcoach.nl that stands for it. */
	public static function aliases(): array {
		static $a = null;
		if ( null === $a ) {
			$a = [];
			foreach ( (array) ( self::template()['skills'] ?? [] ) as $r ) {
				if ( ! empty( $r['masterplan'] ) ) {
					$a[ mb_strtolower( (string) $r['masterplan'] ) ] = (string) $r['title'];
				}
			}
		}
		return $a;
	}

	public static function alias_title( string $title ): string {
		return self::aliases()[ mb_strtolower( trim( $title ) ) ] ?? $title;
	}

	/**
	 * Template rows with the Masterplan titles that have a counterpart replaced by it (also in related). Rows for the
	 * same skill after that are dropped, the first one stays.
	 */
	public static function alias_rows( array $rows ): array {
		$out  = [];
		$seen = [];
		foreach ( $rows as $r ) {
			$t = self::alias_title( (string) ( $r['title'] ?? '' ) );
			$k = mb_strtolower( $t );
			if ( isset( $seen[ $k ] ) ) {
				continue;
			}
			$seen[ $k ]   = true;
			$r['title']   = $t;
			if ( ! empty( $r['related'] ) ) {
				$r['related'] = array_values( array_unique( array_filter( array_map( static fn( $x ) => self::alias_title( (string) $x ), (array) $r['related'] ), static fn( $x ) => mb_strtolower( $x ) !== $k ) ) );
			}
			$out[] = $r;
		}
		return $out;
	}

	/**
	 * One skill instead of two in a workspace: references to $from (opleidingsplan, planbord, exercises, plays, related
	 * skills) go to $to, then $from is deleted.
	 */
	public static function merge( int $club, int $from, int $to ): void {
		global $wpdb;
		if ( $from === $to ) {
			return;
		}
		$p = $wpdb->prefix . 'obc_';
		// Planbord and opleidingsplan: where both are already, the copy of $from goes.
		foreach ( [ 'season_skills' => [ 'season_id', 'category_id' ], 'plan_skills' => [ 'plan_id', 'category_id' ] ] as $tbl => $keys ) {
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$p}{$tbl} WHERE club_id = %d AND skill_id = %d", $club, $from ), ARRAY_A ) as $r ) { // phpcs:ignore
				$dup = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$p}{$tbl} WHERE club_id = %d AND skill_id = %d AND {$keys[0]} = %d AND {$keys[1]} = %d LIMIT 1", $club, $to, (int) $r[ $keys[0] ], (int) $r[ $keys[1] ] ) ); // phpcs:ignore
				if ( $dup && 'season_skills' === $tbl ) {
					$wpdb->delete( $p . 'season_marks', [ 'season_skill_id' => (int) $r['id'] ] );
					$wpdb->delete( $p . $tbl, [ 'id' => (int) $r['id'] ] );
				} elseif ( $dup ) {
					$wpdb->update( $p . $tbl, [ 'repeats_of' => (int) $dup ], [ 'repeats_of' => (int) $r['id'] ] );
					$wpdb->delete( $p . $tbl, [ 'id' => (int) $r['id'] ] );
				} else {
					$wpdb->update( $p . $tbl, [ 'skill_id' => $to ], [ 'id' => (int) $r['id'] ] );
				}
			}
		}
		$swap = static function ( $list ) use ( $from, $to ) {
			$ids = SkillLibrary::ids( $list );
			if ( ! in_array( $from, $ids, true ) ) {
				return null;
			}
			$ids = array_values( array_unique( array_map( static fn( $i ) => $i === $from ? $to : $i, $ids ) ) );
			return $ids ? implode( ',', $ids ) : null;
		};
		$like = '%' . $wpdb->esc_like( (string) $from ) . '%';
		foreach ( [ 'exercises' => 'skill_ids', 'plays' => 'skill_ids', 'skill_library' => 'related' ] as $tbl => $col ) {
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, {$col} AS v FROM {$p}{$tbl} WHERE {$col} LIKE %s", $like ), ARRAY_A ) as $r ) { // phpcs:ignore
				$v = $swap( $r['v'] );
				if ( null !== $v || SkillLibrary::ids( $r['v'] ) === [ $from ] ) {
					if ( 'skill_library' === $tbl && (int) $r['id'] === $to ) {
						$v = implode( ',', array_diff( SkillLibrary::ids( $v ), [ $to ] ) ) ?: null;
					}
					$wpdb->update( $p . $tbl, [ $col => $v ], [ 'id' => (int) $r['id'] ] );
				}
			}
		}
		$wpdb->update( $p . 'skill_library', [ 'central_id' => $to ], [ 'central_id' => $from ] );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT media FROM {$p}skill_library WHERE id = %d", $from ), ARRAY_A ); // phpcs:ignore
		foreach ( SkillMedia::decode( $row['media'] ?? '' ) as $m ) {
			if ( 'image' === $m['k'] ) {
				AttachmentStore::remove( $club, [ 'kind' => 'file', 'path' => $m['path'] ] );
			}
		}
		$wpdb->delete( $p . 'skill_library', [ 'id' => $from ] );
		( new SkillLibrary( Context::system( $club ) ) )->refresh_drafts( $to );
	}

	/** Merges, in one workspace, each Masterplan technique into the skill of onlinebasketballcoach.nl that stands for it. */
	public static function dedupe( int $club ): int {
		global $wpdb;
		$t    = Db::table( 'skill_library' );
		$by   = [];
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, title FROM {$t} WHERE club_id = %d ORDER BY id", $club ), ARRAY_A ) as $r ) { // phpcs:ignore
			$by[ mb_strtolower( trim( (string) $r['title'] ) ) ] ??= (int) $r['id'];
		}
		$n = 0;
		foreach ( self::aliases() as $mp => $title ) {
			$k = mb_strtolower( $title );
			if ( isset( $by[ $mp ], $by[ $k ] ) ) {
				self::merge( $club, $by[ $mp ], $by[ $k ] );
				++$n;
			}
		}
		return $n;
	}

	/**
	 * Make sure the bank holds the template's skills (with their source) and exercises, and that its exercises are
	 * linked to age categories. Safe to run again; changes nothing the administrator made.
	 */
	public static function sync(): void {
		$central = ClubService::central_id( true );
		$ctx     = Context::system( $central );
		$rows    = self::template_rows();
		$lib     = $ctx->repo( 'skill_library' );
		$have    = [];
		foreach ( $lib->all() as $r ) {
			$k          = mb_strtolower( trim( (string) $r['title'] ) );
			$have[ $k ] = true;
			// A skill still under its Dutch title is the same skill: no translated copy next to it.
			$have[ mb_strtolower( \OBC\Domain\Plans\ContentI18n::title_ci( (string) $r['title'] ) ) ] = true;
			if ( empty( $r['source'] ) ) {
				$lib->update( (int) $r['id'], [ 'source' => isset( $rows[ $k ] ) ? self::template_source( $rows[ $k ] ) : 'own' ] );
			}
		}
		$missing = array_values( array_filter( $rows, static fn( $r ) => ! isset( $have[ mb_strtolower( (string) $r['title'] ) ] ) ) );
		if ( $missing ) {
			$sl = new SkillLibrary( $ctx );
			$sl->import( [ 'rows' => array_map( static fn( $row, $n ) => array_diff_key( $row, [ 'start' => 1, 'repeat' => 1 ] ) + [ '_line' => $n + 1 ], $missing, array_keys( $missing ) ), 'dry_run' => false, 'update_existing' => false, 'source' => 'template' ] );
			$sl->link_related_by_title( $missing );
		}
		self::link_exercise_ages( $ctx );
	}

	/** Does this workspace have the Masterplan loaded (its skills in the library)? */
	public static function has_masterplan( Context $ctx ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . Db::table( 'skill_library' ) . " WHERE club_id = %d AND source = 'masterplan' LIMIT 1", $ctx->club ) ); // phpcs:ignore
	}

	/** Titles (lower case) of the Masterplan skills in the template. */
	public static function masterplan_titles(): array {
		$out = [];
		foreach ( self::template_rows() as $k => $r ) {
			if ( 'masterplan' === self::template_source( $r ) ) {
				$out[ $k ] = true;
			}
		}
		return $out;
	}

	/**
	 * Central exercises without age categories get those of their skills: the age category in which the Masterplan
	 * (or the skill bank) starts each linked skill.
	 */
	public static function link_exercise_ages( Context $ctx ): int {
		$rows  = self::template_rows();
		$cats  = [];
		foreach ( PlanService::categories_for( $ctx ) as $c ) {
			$cats[ mb_strtolower( (string) $c['code'] ) ] = (int) $c['id'];
		}
		$title = [];
		foreach ( $ctx->repo( 'skill_library' )->all() as $s ) {
			$title[ (int) $s['id'] ] = mb_strtolower( trim( (string) $s['title'] ) );
		}
		$repo = $ctx->repo( 'exercises' );
		$n    = 0;
		foreach ( $repo->all() as $e ) {
			if ( ! empty( $e['category_ids'] ) ) {
				continue;
			}
			$ids = [];
			foreach ( SkillLibrary::ids( $e['skill_ids'] ) as $sid ) {
				$start = $rows[ $title[ $sid ] ?? '' ]['start'] ?? null;
				if ( $start && isset( $cats[ mb_strtolower( $start ) ] ) ) {
					$ids[] = $cats[ mb_strtolower( $start ) ];
				}
			}
			if ( $ids ) {
				$repo->update( (int) $e['id'], [ 'category_ids' => implode( ',', array_values( array_unique( $ids ) ) ) ] );
				++$n;
			}
		}
		return $n;
	}

	/** An image of the bank copied into another workspace; null when the file is gone. */
	private static function copy_media( array $list, int $from, int $to ): array {
		$out = [];
		foreach ( $list as $m ) {
			if ( 'image' === $m['k'] ) {
				$src = AttachmentStore::path( $from, [ 'path' => $m['path'] ] );
				if ( ! $src || ! is_readable( $src ) ) {
					continue;
				}
				require_once ABSPATH . 'wp-admin/includes/file.php';
				$tmp = wp_tempnam( 'obc-img' );
				if ( ! @copy( $src, $tmp ) ) { // phpcs:ignore
					continue;
				}
				$m['path'] = AttachmentStore::store_local( $to, $tmp, pathinfo( (string) $m['path'], PATHINFO_EXTENSION ) ?: 'jpg' );
			}
			$out[] = $m;
		}
		return $out;
	}

	/** Type id in a workspace by the name of a type in the bank (made when missing). */
	private static function type_in( Context $ctx, ?array $type ): ?int {
		if ( ! $type ) {
			return null;
		}
		$types = PlanService::types_for( $ctx );
		foreach ( $types as $t ) {
			if ( mb_strtolower( $t['name'] ) === mb_strtolower( $type['name'] ) ) {
				return (int) $t['id'];
			}
		}
		return (int) $ctx->repo( 'plan_skill_types' )->insert( [ 'name' => $type['name'], 'color' => $type['color'], 'sort' => count( $types ) + 1 ] );
	}

	/** Shared skills of the bank, with their type. */
	public static function skills(): array {
		$central = ClubService::central_id( false );
		if ( ! $central ) {
			return [];
		}
		$ctx   = Context::system( $central );
		$types = array_column( PlanService::types_for( $ctx ), null, 'id' );
		$out   = [];
		foreach ( SkillLibrary::shared_rows( $ctx ) as $r ) {
			$r['_type'] = $r['type_id'] ? ( $types[ (int) $r['type_id'] ] ?? null ) : null;
			$out[]      = $r;
		}
		return $out;
	}

	/**
	 * Copies skills of the bank into a coach's library: all but the Masterplan skills, or those with these titles. Skills
	 * with the same name stay as they are. Returns the number copied.
	 */
	public static function copy_to( Context $ctx, ?array $titles = null ): int {
		$central = ClubService::central_id( false );
		if ( ! $central || (int) $ctx->club === $central ) {
			return 0;
		}
		$want = null === $titles ? null : array_flip( array_map( static fn( $t ) => mb_strtolower( trim( (string) $t ) ), $titles ) );
		$lib  = $ctx->repo( 'skill_library' );
		$have = [];
		foreach ( $lib->all() as $r ) {
			$have[ mb_strtolower( trim( (string) $r['title'] ) ) ] = (int) $r['id'];
			$have[ mb_strtolower( \OBC\Domain\Plans\ContentI18n::title_ci( (string) $r['title'] ) ) ] ??= (int) $r['id'];
		}
		$bank   = self::skills();
		$titles = [];
		foreach ( $bank as $b ) {
			$titles[ (int) $b['id'] ] = mb_strtolower( trim( (string) $b['title'] ) );
		}
		$made = [];
		foreach ( $bank as $b ) {
			$k = $titles[ (int) $b['id'] ];
			if ( ( null === $want && 'masterplan' === $b['source'] ) || ( null !== $want && ! isset( $want[ $k ] ) ) || isset( $have[ $k ] ) ) {
				continue;
			}
			$id = $lib->insert(
				[
					'type_id'     => self::type_in( $ctx, $b['_type'] ),
					'title'       => $b['title'],
					'tags'        => $b['tags'],
					'description' => $b['description'],
					'points'      => $b['points'],
					'media'       => SkillMedia::encode( self::copy_media( SkillMedia::decode( $b['media'] ), $central, (int) $ctx->club ) ),
					'created_by'  => $ctx->user ?: null,
					'shared'      => 1,
					'source'      => $b['source'] ?: 'own',
					'central_id'  => (int) $b['id'],
				]
			);
			$have[ $k ]          = $id;
			$made[ (int) $b['id'] ] = $id;
		}
		// Related skills by name, then the fingerprint of each copy.
		foreach ( $bank as $b ) {
			if ( ! isset( $made[ (int) $b['id'] ] ) ) {
				continue;
			}
			$rel = array_values( array_filter( array_map( static fn( $x ) => $have[ $titles[ $x ] ?? '' ] ?? 0, SkillLibrary::ids( $b['related'] ) ) ) );
			$id  = $made[ (int) $b['id'] ];
			if ( $rel ) {
				$lib->update( $id, [ 'related' => implode( ',', $rel ) ] );
			}

			$lib->update( $id, [ 'central_hash' => SkillLibrary::content_hash( $lib->get( $id ) ) ] );
		}
		// A part of a technique (a skill of onlinebasketballcoach.nl under a Masterplan technique) hangs under it, as in the
		// bank, once both are in the library; also when the technique comes later. A part set by the coach stays.
		if ( $made ) {
			foreach ( $bank as $b ) {
				$par = (int) ( $b['parent_id'] ?? 0 );
				$me  = $have[ $titles[ (int) $b['id'] ] ] ?? 0;
				$to  = $par && isset( $titles[ $par ] ) ? ( $have[ $titles[ $par ] ] ?? 0 ) : 0;
				if ( $me && $to && $me !== $to ) {
					$row = $lib->get( (int) $me );
					if ( $row && empty( $row['parent_id'] ) && ! $lib->first( [ 'parent_id' => (int) $me ] ) ) {
						$lib->update( (int) $me, [ 'parent_id' => (int) $to ] );
					}
				}
			}
		}
		return count( $made );
	}

	/** The administrator changed a skill of the bank: every copy follows (text, tags, points, pictures, category). */
	public static function propagate( int $lid ): void {
		global $wpdb;
		$central = ClubService::central_id( false );
		if ( ! $central ) {
			return;
		}
		$b = Repository::for( 'skill_library', $central )->get( $lid );
		$types = array_column( PlanService::types_for( Context::system( $central ) ), null, 'id' );
		$type  = $b['type_id'] ? ( $types[ (int) $b['type_id'] ] ?? null ) : null;
		$t     = Db::table( 'skill_library' );
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE central_id = %d AND club_id <> %d", $lid, $central ), ARRAY_A ) as $r ) { // phpcs:ignore
			// Coaches cannot change these copies; one changed before that rule follows the bank too.
			$club = (int) $r['club_id'];
			$ctx  = Context::system( $club );
			foreach ( SkillMedia::decode( $r['media'] ) as $m ) {
				if ( 'image' === $m['k'] ) {
					AttachmentStore::remove( $club, [ 'kind' => 'file', 'path' => $m['path'] ] );
				}
			}
			$repo = $ctx->repo( 'skill_library' );
			$repo->update(
				(int) $r['id'],
				[
					'title'       => $b['title'],
					'tags'        => $b['tags'],
					'description' => $b['description'],
					'points'      => $b['points'],
					'type_id'     => self::type_in( $ctx, $type ),
					'media'       => SkillMedia::encode( self::copy_media( SkillMedia::decode( $b['media'] ), $central, $club ) ),
				]
			);
			$repo->update( (int) $r['id'], [ 'central_hash' => SkillLibrary::content_hash( $repo->get( (int) $r['id'] ) ) ] );
			( new SkillLibrary( $ctx ) )->refresh_drafts( (int) $r['id'] );
		}
	}
}
