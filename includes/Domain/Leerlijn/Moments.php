<?php
/**
 * The four game moments (spelmomenten) of a block: per moment the game principles that the planned goals work on,
 * the goals with what the trainer looks for in a game, and one coaching question for this age.
 *
 * @package OBC
 */

namespace OBC\Domain\Leerlijn;

defined( 'ABSPATH' ) || exit;

final class Moments {

	public const ORDER = [ 'Aanval', 'Transitie naar aanval', 'Verdediging', 'Transitie naar verdediging' ];
	public const ALL   = 'Alle spelmomenten';
	public const TOP   = 3; // principles and goals named per moment; the other goals only by name ("more")
	private const RANK = [ 'accent' => 0, 'herhaling' => 1, '' => 2, 'doorlopend' => 3 ];

	/**
	 * Per block number: [moments => [[moment, principles => [[id, name]] (at most TOP, the most worked on first), goals => [[goal, name, look]], question]],
	 * all => [[id, name]] (principles for every moment)]. $goals are goal items with block and goal (code), the
	 * doorlopend ones carried into later blocks included. Blocks without goals are left out.
	 */
	public static function per_block( int $club, ?string $age, array $goals ): array {
		$cur = Leerlijn::enabled() ? Leerlijn::current() : null;
		if ( ! $cur || ! $age || ! $goals ) {
			return [];
		}
		$prin = [];
		foreach ( (array) ( $cur['data']['principles'] ?? [] ) as $p ) {
			$prin[ (int) $p['id'] ] = $p;
		}
		$gdata = array_column( (array) ( $cur['data']['goals'] ?? [] ), null, 'code' );

		// The game principles of each goal in this age: the core ("kern") of its skills, or all their principles.
		$of = [];
		foreach ( Leerlijn::skills_for( $club ) as $k ) {
			if ( empty( $k['goal'] ) || empty( $k['ages'][ $age ] ) || '-' === $k['ages'][ $age ] ) {
				continue;
			}
			$ids = self::ids( '' !== (string) ( $k['kern'] ?? '' ) ? $k['kern'] : ( $k['pr'] ?? '' ) );
			foreach ( $ids as $id ) {
				if ( isset( $prin[ $id ] ) ) {
					$of[ $k['goal'] ][ $id ] = ( $of[ $k['goal'] ][ $id ] ?? 0 ) + 1;
				}
			}
		}

		$by   = [];
		$role = [];
		foreach ( $goals as $g ) {
			$by[ (int) $g['block'] ][ (string) $g['goal'] ] = (string) ( $g['name'] ?? '' );
			$role[ (int) $g['block'] ][ (string) $g['goal'] ] = (string) ( $g['role'] ?? '' );
		}
		$out = [];
		foreach ( $by as $no => $codes ) {
			$m   = array_fill_keys( self::ORDER, [ 'principles' => [], 'goals' => [], 'weight' => [], 'rank' => [] ] );
			$pos = array_flip( array_keys( $codes ) );
			$all = [];
			foreach ( $codes as $code => $name ) {
				foreach ( $of[ $code ] ?? [] as $id => $n ) {
					$moment = (string) ( $prin[ $id ]['moment'] ?? '' );
					if ( self::ALL === $moment ) {
						$all[ $id ] = [ 'id' => $id, 'name' => (string) $prin[ $id ]['name'] ];
						continue;
					}
					if ( ! isset( $m[ $moment ] ) ) {
						continue;
					}
					$m[ $moment ]['principles'][ $id ] = [ 'id' => $id, 'name' => (string) $prin[ $id ]['name'] ];
					$m[ $moment ]['weight'][ $id ]     = ( $m[ $moment ]['weight'][ $id ] ?? 0 ) + $n;
					$m[ $moment ]['goals'][ $code ]    = [ 'goal' => $code, 'name' => $name ?: (string) ( $gdata[ $code ]['name'] ?? $code ), 'look' => (string) ( $gdata[ $code ]['look'] ?? '' ) ];
					$m[ $moment ]['rank'][ $code ]     = ( $m[ $moment ]['rank'][ $code ] ?? 0 ) + $n;
				}
			}
			$list = [];
			foreach ( $m as $moment => $x ) {
				arsort( $x['weight'] );
				$q = null;
				foreach ( array_keys( $x['weight'] ) as $id ) { // the question of the principle the most skills work on
					$q = self::question( $prin[ $id ], $age );
					if ( $q ) {
						break;
					}
				}
				$top    = array_slice( array_keys( $x['weight'] ), 0, self::TOP ); // the principles most skills work on
				// The goals with an accent first, then the ones with the most skills for this moment, then as planned.
				$order = array_keys( $x['goals'] );
				$r     = $role[ $no ];
				usort( $order, static fn( $a, $b ) => [ self::RANK[ $r[ $a ] ?? '' ] ?? 9, -$x['rank'][ $a ], $pos[ $a ] ] <=> [ self::RANK[ $r[ $b ] ?? '' ] ?? 9, -$x['rank'][ $b ], $pos[ $b ] ] );
				$list[] = [
					'moment'     => $moment,
					'principles' => array_values( array_map( static fn( $id ) => $x['principles'][ $id ], $top ) ),
					'goals'      => array_map( static fn( $c ) => $x['goals'][ $c ], array_slice( $order, 0, self::TOP ) ),
					'more'       => array_map( static fn( $c ) => $x['goals'][ $c ]['name'], array_slice( $order, self::TOP ) ),
					'question'   => $q,
				];
			}
			ksort( $all );
			$out[ $no ] = [ 'moments' => $list, 'all' => array_values( $all ) ];
		}
		return $out;
	}

	/** The coaching question of a principle for an age (stap 3, "vraag" with van/tot), else its coaching cue. */
	public static function question( array $p, string $age ): ?string {
		$ages = Dataset::AGES;
		$at   = array_search( $age, $ages, true );
		foreach ( (array) ( $p['vraag'] ?? [] ) as $v ) {
			$from = isset( $v['van'] ) ? array_search( $v['van'], $ages, true ) : 0;
			$to   = isset( $v['tot'] ) ? array_search( $v['tot'], $ages, true ) : count( $ages );
			if ( '' !== trim( (string) ( $v['tekst'] ?? '' ) ) && false !== $at && $at >= $from && $at <= $to ) {
				return trim( (string) $v['tekst'] );
			}
		}
		$c = trim( (string) ( $p['coach'] ?? '' ) );
		return '' !== $c ? $c : null;
	}

	private static function ids( $csv ): array {
		return array_values( array_filter( array_map( 'intval', explode( ',', (string) $csv ) ) ) );
	}
}
