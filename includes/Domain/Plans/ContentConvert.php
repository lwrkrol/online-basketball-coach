<?php
namespace OBC\Domain\Plans;

use OBC\Domain\Core\CentralBank;
use OBC\Domain\Core\ClubService;
use OBC\Infrastructure\Context;
use OBC\Infrastructure\Db;
use OBC\Infrastructure\Html;
use OBC\Infrastructure\Repositories\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Brings library content that is already in the database into the site language, once per language (option
 * obc_content_lang). For a site that was filled in Dutch and now runs in English:
 *  - skill categories (types) get their English name; a second, English category made next to it is merged into it;
 *  - skills of onlinebasketballcoach.nl get their English title, and their text, coaching points and tags when nobody
 *    changed those; an English copy made next to the Dutch skill (the bank synced in English) is merged into it, so
 *    plans, exercises and links keep working;
 *  - exercises imported from onlinebasketballcoach.nl get their English text when nobody changed it;
 *  - the age category "Senioren" is renamed.
 *  - without the NBB (ContentI18n::nbb()) the Masterplan skills nobody uses leave the central bank.
 * Own skills and exercises of coaches, changed texts and the Masterplan stay as they are.
 */
final class ContentConvert {

	private const OPTION = 'obc_content_lang';
	private const LOCK   = 'obc_content_convert_lock';
	/** Raised when the conversion learns something new, so sites that already converted run it again. */
	private const VERSION = 3;

	/** Runs the conversion when the site language changed to one with an overlay. */
	public static function maybe_run(): void {
		$lang = ContentI18n::lang();
		if ( '' === $lang || get_option( self::OPTION ) === $lang . ':' . self::VERSION || get_transient( self::LOCK ) ) {
			return;
		}
		set_transient( self::LOCK, 1, 10 * MINUTE_IN_SECONDS );
		try {
			self::run();
			update_option( self::OPTION, $lang . ':' . self::VERSION, true );
		} finally {
			delete_transient( self::LOCK );
		}
	}

	/** The conversion itself; safe to run again. Returns counts per kind. */
	public static function run(): array {
		@set_time_limit( 600 ); // phpcs:ignore
		$out     = [ 'types' => 0, 'merged' => 0, 'skills' => 0, 'exercises' => 0, 'categories' => 0, 'masterplan' => 0 ];
		$central = ClubService::central_id( false );
		$clubs   = self::clubs( $central );
		foreach ( $clubs as $club ) {
			$out['types']      += self::types( $club );
			$out['categories'] += self::categories( $club );
		}
		// The bank first: merging there points the copies of an English duplicate at the Dutch skill.
		foreach ( $clubs as $club ) {
			[ $m, $n ]      = self::skills( $club, $club === $central );
			$out['merged'] += $m;
			$out['skills'] += $n;
		}
		if ( $central ) {
			$out['exercises'] = self::exercises( $central );
			if ( ! ContentI18n::nbb() ) {
				$out['masterplan'] = self::drop_masterplan( $central );
			}
		}
		return $out;
	}

	/** Workspaces with library content, the central bank first. */
	private static function clubs( int $central ): array {
		global $wpdb;
		$ids = array_map( 'intval', (array) $wpdb->get_col( 'SELECT DISTINCT club_id FROM ' . Db::table( 'skill_library' ) . ' UNION SELECT DISTINCT club_id FROM ' . Db::table( 'plan_skill_types' ) . ' UNION SELECT DISTINCT club_id FROM ' . Db::table( 'categories' ) ) ); // phpcs:ignore
		$ids = array_values( array_unique( array_filter( $ids ) ) );
		usort( $ids, static fn( $a, $b ) => ( $b === $central ) <=> ( $a === $central ) ?: $a <=> $b );
		return $ids;
	}

	private static function key( string $s ): string {
		return mb_strtolower( trim( $s ) );
	}

	/** Text for comparing: no tags, entities or spacing differences. */
	private static function norm( $s ): string {
		$s = is_array( $s ) ? implode( "\n", $s ) : (string) $s;
		$s = preg_replace( '#</?(p|li|h[1-6]|ul|ol|div|br)\b[^>]*>#i', ' ', $s );
		return mb_strtolower( trim( preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $s ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) );
	}

	/* ---------- skill categories ---------- */

	private static function types( int $club ): int {
		global $wpdb;
		$t    = Db::table( 'plan_skill_types' );
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, name FROM {$t} WHERE club_id = %d ORDER BY id", $club ), ARRAY_A ); // phpcs:ignore
		$by   = [];
		foreach ( $rows as $r ) {
			$by[ self::key( $r['name'] ) ] ??= (int) $r['id'];
		}
		$n = 0;
		foreach ( $rows as $r ) {
			$en = ContentI18n::type( (string) $r['name'] );
			if ( $en === $r['name'] || ( $by[ self::key( $r['name'] ) ] ?? 0 ) !== (int) $r['id'] ) {
				continue;
			}
			$id  = (int) $r['id'];
			$dup = $by[ self::key( $en ) ] ?? 0;
			if ( $dup && $dup !== $id ) {
				foreach ( [ 'skill_library', 'plan_skills' ] as $tbl ) {
					$wpdb->update( Db::table( $tbl ), [ 'type_id' => $id ], [ 'club_id' => $club, 'type_id' => $dup ] );
				}
				$wpdb->delete( $t, [ 'id' => $dup ] );
			}
			$wpdb->update( $t, [ 'name' => $en ], [ 'id' => $id ] );
			$by[ self::key( $en ) ] = $id;
			++$n;
		}
		return $n;
	}

	/* ---------- age categories ---------- */

	private static function categories( int $club ): int {
		global $wpdb;
		$n = 0;
		foreach ( ClubService::NBB_CATEGORIES as [ $name ] ) {
			$en = ContentI18n::category( $name );
			if ( $en !== $name ) {
				$n += (int) $wpdb->update( Db::table( 'categories' ), [ 'name' => $en ], [ 'club_id' => $club, 'name' => $name ] );
			}
		}
		return $n;
	}

	/* ---------- skills ---------- */

	/** Lower-case Dutch title => Dutch template row of the skill bank of onlinebasketballcoach.nl. */
	private static function sources(): array {
		static $out = null;
		if ( null === $out ) {
			$out = [];
			$t   = json_decode( (string) file_get_contents( OBC_DIR . 'data/plan-templates/nbb-masterplan-2026.json' ), true ); // phpcs:ignore
			foreach ( (array) ( $t['skills'] ?? [] ) as $r ) {
				if ( 'obc' === ( $r['group'] ?? '' ) ) {
					$out[ self::key( (string) $r['title'] ) ] = $r;
				}
			}
		}
		return $out;
	}

	/** Returns [merged, translated]. */
	private static function skills( int $club, bool $is_central ): array {
		$changes = ContentI18n::title_changes();
		if ( ! ContentI18n::data() ) {
			return [ 0, 0 ];
		}
		$repo = Repository::for( 'skill_library', $club );
		$by   = [];
		foreach ( $repo->all( [], [ 'orderby' => 'id' ] ) as $r ) {
			$by[ self::key( $r['title'] ) ] ??= (int) $r['id'];
		}
		// English duplicates next to the Dutch skill go into it.
		$merged = 0;
		foreach ( $changes as $nl => $en ) {
			$a = $by[ $nl ] ?? 0;
			$b = $by[ self::key( $en ) ] ?? 0;
			if ( $a && $b && $a !== $b ) {
				CentralBank::merge( $club, $b, $a );
				unset( $by[ self::key( $en ) ] );
				++$merged;
			}
		}
		$src   = self::sources();
		$data  = ContentI18n::data();
		$types = [];
		foreach ( PlanService::types_for( Context::system( $club ) ) as $t ) {
			$types[ self::key( $t['name'] ) ] = (int) $t['id'];
		}
		$lib = new SkillLibrary( Context::system( $club ) );
		$n   = 0;
		// Every skill of the bank still under its Dutch title (also those whose title is the same in English).
		$todo = $changes;
		foreach ( $src as $nl => $s ) {
			$todo[ $nl ] ??= (string) ContentI18n::title( (string) $s['title'] );
		}
		foreach ( $todo as $nl => $en ) {
			$id = $by[ $nl ] ?? 0;
			if ( ! $id ) {
				continue;
			}
			$r   = $repo->get( $id );
			$s   = $src[ $nl ] ?? null;
			$upd = [ 'title' => $nl === self::key( $en ) ? $r['title'] : $en ];
			if ( $s ) {
				$tr = $data['skills'][ (string) $s['title'] ] ?? [];
				if ( ! empty( $tr['d'] ) && self::norm( $r['description'] ) === self::norm( $s['description'] ?? '' ) ) {
					$upd['description'] = Html::clean( (string) $tr['d'] );
				}
				if ( ! empty( $tr['p'] ) && self::norm( $r['points'] ) === self::norm( (array) ( $s['points'] ?? [] ) ) ) {
					$upd['points'] = implode( "\n", (array) $tr['p'] );
				}
			}
			if ( ! empty( $r['tags'] ) ) {
				$upd['tags'] = (string) ContentI18n::tag_list( (string) $r['tags'] );
			}
			if ( $s && ! empty( $s['type'] ) && ! $r['type_id'] && isset( $types[ self::key( ContentI18n::type( (string) $s['type'] ) ) ] ) ) {
				$upd['type_id'] = $types[ self::key( ContentI18n::type( (string) $s['type'] ) ) ];
			}
			if ( array_intersect_assoc( $upd, $r ) === $upd ) {
				continue;
			}
			$repo->update( $id, $upd );
			if ( ! $is_central && ! empty( $r['central_id'] ) ) {
				$repo->update( $id, [ 'central_hash' => SkillLibrary::content_hash( $repo->get( $id ) ) ] );
			}
			$lib->refresh_drafts( $id );
			++$n;
		}
		// Copies of the bank follow the bank (coaches cannot change them), like CentralBank::propagate without pictures.
		$central = $is_central ? 0 : ClubService::central_id( false );
		if ( $central ) {
			$bank = Repository::for( 'skill_library', $central );
			foreach ( $repo->all( [], [ 'orderby' => 'id' ] ) as $r ) {
				$b = $r['central_id'] ? $bank->find( (int) $r['central_id'] ) : null;
				if ( ! $b ) {
					continue;
				}
				$upd = array_intersect_key( $b, array_flip( [ 'title', 'tags', 'description', 'points' ] ) );
				if ( array_intersect_assoc( $upd, $r ) === $upd || isset( $by[ self::key( $b['title'] ) ] ) && $by[ self::key( $b['title'] ) ] !== (int) $r['id'] ) {
					continue;
				}
				$repo->update( (int) $r['id'], $upd );
				$repo->update( (int) $r['id'], [ 'central_hash' => SkillLibrary::content_hash( $repo->get( (int) $r['id'] ) ) ] );
				$lib->refresh_drafts( (int) $r['id'] );
				++$n;
			}
		}
		return [ $merged, $n ];
	}

	/* ---------- the Masterplan (NBB) ---------- */

	/**
	 * A site without the NBB has no use for the Masterplan skills in its central bank (Dutch, of Basketball Nederland):
	 * those nobody uses go. Skills in a plan, planning board, exercise or play, or copied by a coach, stay.
	 */
	private static function drop_masterplan( int $central ): int {
		global $wpdb;
		$lib  = Db::table( 'skill_library' );
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id FROM {$lib} WHERE club_id = %d AND source = 'masterplan'", $central ), ARRAY_A ); // phpcs:ignore
		if ( ! $rows ) {
			return 0;
		}
		$used = [];
		foreach ( [ 'plan_skills', 'season_skills' ] as $t ) {
			foreach ( (array) $wpdb->get_col( 'SELECT DISTINCT skill_id FROM ' . Db::table( $t ) ) as $id ) { // phpcs:ignore
				$used[ (int) $id ] = true;
			}
		}
		foreach ( [ 'exercises', 'plays' ] as $t ) {
			foreach ( (array) $wpdb->get_col( 'SELECT skill_ids FROM ' . Db::table( $t ) . " WHERE skill_ids IS NOT NULL AND skill_ids <> ''" ) as $v ) { // phpcs:ignore
				foreach ( SkillLibrary::ids( $v ) as $id ) {
					$used[ $id ] = true;
				}
			}
		}
		foreach ( (array) $wpdb->get_col( "SELECT DISTINCT central_id FROM {$lib} WHERE central_id IS NOT NULL" ) as $id ) { // phpcs:ignore
			$used[ (int) $id ] = true;
		}
		$gone = array_values( array_filter( array_map( static fn( $r ) => (int) $r['id'], $rows ), static fn( $id ) => ! isset( $used[ $id ] ) ) );
		if ( ! $gone ) {
			return 0;
		}
		// Links from other skills ("related") to them go too.
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, related FROM {$lib} WHERE club_id = %d AND related IS NOT NULL AND related <> ''", $central ), ARRAY_A ) as $r ) { // phpcs:ignore
			$left = array_values( array_diff( SkillLibrary::ids( $r['related'] ), $gone ) );
			if ( count( $left ) !== count( SkillLibrary::ids( $r['related'] ) ) ) {
				$wpdb->update( $lib, [ 'related' => $left ? implode( ',', $left ) : null ], [ 'id' => (int) $r['id'] ] );
			}
		}
		$wpdb->query( "DELETE FROM {$lib} WHERE id IN (" . implode( ',', $gone ) . ')' ); // phpcs:ignore
		return count( $gone );
	}

	/* ---------- exercises ---------- */

	private static function exercises( int $central ): int {
		$map  = get_option( 'obc_ex_import', [] );
		$file = OBC_DIR . 'data/exercises/onlinebasketballcoach.json.gz';
		if ( ! is_array( $map ) || ! $map || ! is_readable( $file ) ) {
			return 0;
		}
		$raw  = json_decode( (string) gzdecode( (string) file_get_contents( $file ) ), true ); // phpcs:ignore
		$nl   = array_column( (array) ( $raw['items'] ?? [] ), null, 'src' );
		$en   = array_column( ContentI18n::exercises( array_values( $nl ) ), null, 'src' );
		$repo = Repository::for( 'exercises', $central );
		$n    = 0;
		foreach ( $map as $src => $id ) {
			$a = $nl[ (int) $src ] ?? null;
			$b = $en[ (int) $src ] ?? null;
			$r = $a && $b ? $repo->find( (int) $id ) : null;
			if ( ! $r || self::norm( $r['title'] ) !== self::norm( (string) $a['title'] ) ) {
				continue;
			}
			$upd = [ 'title' => mb_substr( (string) $b['title'], 0, 190 ) ];
			if ( self::norm( $r['goal'] ) === self::norm( $a['goal'] ) ) {
				$upd['goal'] = '' !== (string) $b['goal'] ? '<p>' . esc_html( (string) $b['goal'] ) . '</p>' : null;
			}
			foreach ( [ 'description', 'variation' ] as $f ) {
				if ( self::norm( $r[ $f ] ) === self::norm( $a[ $f ] ) && '' !== trim( (string) $b[ $f ] ) ) {
					$upd[ $f ] = Html::clean( (string) $b[ $f ] );
				}
			}
			if ( ! empty( $r['tags'] ) ) {
				$upd['tags'] = ExerciseService::tags_in( ContentI18n::tag_list( (string) $r['tags'] ) );
			}
			$dg = json_decode( (string) $r['diagrams'], true );
			if ( is_array( $dg ) && $dg ) {
				$upd['diagrams'] = wp_json_encode( ContentI18n::diagrams( $dg ) );
			}
			if ( array_intersect_assoc( $upd, $r ) === $upd ) {
				continue;
			}
			$repo->update( (int) $id, $upd );
			++$n;
		}
		return $n;
	}
}
