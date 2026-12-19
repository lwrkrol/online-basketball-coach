<?php
namespace OBC\Domain\Leerlijn;

use OBC\Infrastructure\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Which part of the leerlijn an exercise trains: skill IDs of the leerlijn (lrn_skills, e.g. "DRI-007,DRI-011"),
 * and per age whether it suits and in which phase (lrn_ages, e.g. "U10:A,U12:T"). Theme and goal follow from the skills.
 *
 * lrn_mode "auto": proposed by the plugin from the skills of the skill bank the exercise is linked to (via
 * data/leerlijn/skill-map.json) and its age groups; recomputed when the exercise or the leerlijn changes.
 * lrn_mode "manual": set by an author; never overwritten.
 */
final class Classifier {

	private static ?array $map    = null;
	private static ?array $titles = null;
	private static ?array $codes  = null;

	public static function forget(): void {
		self::$titles = null;
		self::$codes  = null;
	}

	public static function norm( string $t ): string {
		$t = remove_accents( mb_strtolower( $t ) );
		return trim( preg_replace( '/[^a-z0-9]+/', ' ', $t ) );
	}

	private static function map(): array {
		if ( null === self::$map ) {
			$j         = json_decode( (string) file_get_contents( OBC_DIR . 'data/leerlijn/skill-map.json' ), true );
			self::$map = (array) ( $j['map'] ?? [] );
		}
		return self::$map;
	}

	/** Leerlijn codes of a library skill by its title (Dutch or the site language), from data/leerlijn/skill-map.json. */
	public static function codes_of_title( string $title ): array {
		return array_values( (array) ( self::map()[ self::norm( $title ) ] ?? [] ) );
	}

	/** Leerlijn skill code => code of its learning goal (the site's leerlijn, else the one in the plugin). */
	public static function goal_of_codes(): array {
		$skills = Leerlijn::skills();
		if ( ! $skills ) {
			$b      = Leerlijn::bundled();
			$skills = array_column( (array) ( $b['data']['skills'] ?? [] ), null, 'code' );
		}
		$out = [];
		foreach ( $skills as $code => $s ) {
			if ( ! empty( $s['goal'] ) ) {
				$out[ (string) $code ] = (string) $s['goal'];
			}
		}
		return $out;
	}

	/** skill_library id → title (own title, and that of the central skill it was copied from). */
	private static function titles(): array {
		if ( null === self::$titles ) {
			global $wpdb;
			$t   = Db::table( 'skill_library' );
			$out = [];
			$all = (array) $wpdb->get_results( "SELECT id, title, central_id FROM {$t}", ARRAY_A ); // phpcs:ignore
			$by  = array_column( $all, 'title', 'id' );
			foreach ( $all as $r ) {
				$out[ (int) $r['id'] ] = array_values( array_unique( array_filter( [ $r['title'], $r['central_id'] ? ( $by[ $r['central_id'] ] ?? null ) : null ] ) ) );
			}
			self::$titles = $out;
		}
		return self::$titles;
	}

	/** category id → age code of the leerlijn (U22 and seniors follow U20). */
	private static function codes(): array {
		if ( null === self::$codes ) {
			global $wpdb;
			$out = [];
			foreach ( (array) $wpdb->get_results( 'SELECT id, code FROM ' . Db::table( 'categories' ), ARRAY_A ) as $r ) { // phpcs:ignore
				$c                     = strtoupper( (string) $r['code'] );
				$out[ (int) $r['id'] ] = in_array( $c, Dataset::AGES, true ) ? $c : ( in_array( $c, [ 'U22', 'SE', 'SEN' ], true ) ? 'U20' : null );
			}
			self::$codes = $out;
		}
		return self::$codes;
	}

	public static function ids( $csv ): array {
		return array_values( array_filter( array_map( 'intval', explode( ',', (string) $csv ) ) ) );
	}

	public static function skill_codes( $csv ): array {
		return array_values( array_unique( array_filter( array_map( 'trim', explode( ',', strtoupper( (string) $csv ) ) ), static fn( $c ) => (bool) preg_match( '/^[A-Z]{3}-\d{3}$/', $c ) ) ) );
	}

	/** "U10:A,U12:T" → ['U10' => 'A', 'U12' => 'T']. */
	public static function ages_in( $csv ): array {
		$out = [];
		foreach ( explode( ',', (string) $csv ) as $p ) {
			[ $a, $ph ] = array_pad( explode( ':', strtoupper( trim( $p ) ), 2 ), 2, '' );
			if ( in_array( $a, Dataset::AGES, true ) && in_array( $ph, Dataset::PHASES, true ) ) {
				$out[ $a ] = $ph;
			}
		}
		return $out;
	}

	public static function ages_out( array $ages ): string {
		$out = [];
		foreach ( Dataset::AGES as $a ) {
			if ( isset( $ages[ $a ] ) && in_array( $ages[ $a ], Dataset::PHASES, true ) ) {
				$out[] = $a . ':' . $ages[ $a ];
			}
		}
		return implode( ',', $out );
	}

	/** Proposal for an exercise row: [skill codes, ages => phase]. Empty when nothing maps. */
	public static function suggest( array $row ): array {
		$skills = Leerlijn::skills();
		if ( ! $skills ) {
			return [ [], [] ];
		}
		$map   = self::map();
		$codes = [];
		foreach ( self::ids( $row['skill_ids'] ?? '' ) as $sid ) {
			foreach ( self::titles()[ $sid ] ?? [] as $title ) {
				foreach ( $map[ self::norm( (string) $title ) ] ?? [] as $c ) {
					if ( isset( $skills[ $c ] ) ) {
						$codes[ $c ] = true;
					}
				}
			}
		}
		$codes = array_keys( $codes );
		if ( ! $codes ) {
			return [ [], [] ];
		}
		$ages = self::ages_for( $codes, (string) ( $row['category_ids'] ?? '' ) );
		return [ $codes, $ages ];
	}

	/** Per age the earliest phase of these skills in the leerlijn, limited to the exercise's age categories. */
	public static function ages_for( array $codes, string $category_ids ): array {
		$skills = Leerlijn::skills();
		$cat    = array_values( array_unique( array_filter( array_map( static fn( $id ) => self::codes()[ $id ] ?? null, self::ids( $category_ids ) ) ) ) );
		$ages   = [];
		foreach ( Dataset::AGES as $a ) {
			if ( $cat && ! in_array( $a, $cat, true ) ) {
				continue;
			}
			$ph = array_values( array_filter( array_map( static fn( $c ) => $skills[ $c ]['ages'][ $a ] ?? null, $codes ) ) );
			if ( $ph ) {
				usort( $ph, static fn( $x, $y ) => Dataset::ORDER[ $x ] <=> Dataset::ORDER[ $y ] );
				$ages[ $a ] = $ph[0];
			}
		}
		return $ages;
	}

	/** Fields to store for an exercise in auto mode. */
	public static function auto_fields( array $row ): array {
		[ $codes, $ages ] = self::suggest( $row );
		return [ 'lrn_skills' => $codes ? implode( ',', $codes ) : null, 'lrn_ages' => $ages ? self::ages_out( $ages ) : null, 'lrn_mode' => 'auto' ];
	}

	/** Recomputes every exercise that is not classified by hand. */
	public static function refresh_all(): int {
		global $wpdb;
		$t = Db::table( 'exercises' );
		if ( ! Leerlijn::current() ) {
			return 0;
		}
		self::forget();
		$n = 0;
		foreach ( (array) $wpdb->get_results( "SELECT id, skill_ids, category_ids, lrn_skills, lrn_ages FROM {$t} WHERE lrn_mode IS NULL OR lrn_mode = 'auto'", ARRAY_A ) as $r ) { // phpcs:ignore
			$f = self::auto_fields( $r );
			if ( $f['lrn_skills'] !== $r['lrn_skills'] || $f['lrn_ages'] !== $r['lrn_ages'] ) {
				$n++;
			}
			$wpdb->update( $t, $f, [ 'id' => (int) $r['id'] ] );
		}
		return $n;
	}

	/** Counts for the administrator: auto with a proposal, auto without, manual. */
	public static function stats(): array {
		global $wpdb;
		$t = Db::table( 'exercises' );
		return [
			'auto'    => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE lrn_mode = 'auto' AND lrn_skills IS NOT NULL AND lrn_ages IS NOT NULL" ), // phpcs:ignore
			'none'    => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE ( lrn_mode IS NULL OR lrn_mode = 'auto' ) AND ( lrn_skills IS NULL OR lrn_ages IS NULL )" ), // phpcs:ignore
			'manual'  => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE lrn_mode = 'manual'" ), // phpcs:ignore
		];
	}
}
