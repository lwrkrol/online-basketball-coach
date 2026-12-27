<?php
/**
 * Week plan per age category: how the goals of a block spread over its training weeks.
 *
 * A block runs through four stages: aanleren (basic form), toepassen (with resistance), verbeteren (game forms, under pressure) and
 * terugblik (evaluation and repetition). The coach sets per block how many weeks each stage gets (settings themes[i].stages);
 * without a choice the block weeks split about 3 : 4 : 2 : 1.
 *
 * Per week: the accent goals every week; the other goals of the block (new ones and herhaling) spread over the weeks of
 * each stage, so every goal comes back in every stage; herhaling only in aanleren and terugblik; doorlopend goals take
 * turns (about half of them each week). Terugblik shows all goals of the block. The week's lead goal (first accent, else
 * the first new goal) gives the game principle with its als-dan rules and coaching question for this age.
 *
 * @package OBC
 */

namespace OBC\Domain\Plans;

use OBC\Domain\Leerlijn\Dataset;
use OBC\Domain\Leerlijn\Leerlijn;
use OBC\Domain\Leerlijn\Moments;

defined( 'ABSPATH' ) || exit;

final class WeekPlan {

	public const STAGES = [ 'A', 'T', 'V', 'R' ];

	/** Weeks per stage [A, T, V, R] for a block of $weeks training weeks: the choice when it adds up, else the default. */
	public static function stages( int $weeks, $choice = null ): array {
		if ( is_array( $choice ) && 4 === count( $choice ) ) {
			$n = array_map( static fn( $v ) => max( 0, (int) $v ), array_values( $choice ) );
			if ( array_sum( $n ) === $weeks ) {
				return $n;
			}
		}
		if ( $weeks <= 0 ) {
			return [ 0, 0, 0, 0 ];
		}
		if ( $weeks < 4 ) {
			return [ 1, max( 0, $weeks - 1 ), 0, 0 ];
		}
		$rest = $weeks - 1;
		$a    = max( 1, (int) round( $rest * 0.35 ) );
		$v    = max( 1, (int) round( $rest * 0.25 ) );
		return [ $a, $rest - $a - $v, $v, 1 ];
	}

	/** A stored stage choice from the settings form: four whole numbers, or null (use the default). */
	public static function stages_in( $raw ): ?array {
		if ( ! is_array( $raw ) || 4 !== count( $raw ) ) {
			return null;
		}
		return array_map( static fn( $v ) => max( 0, min( 20, (int) $v ) ), array_values( $raw ) );
	}

	/**
	 * The plan per block: [no, theme, from, to, stages, weeks => [[monday, week, n, stage, lead, goals, principle]]].
	 * $weeks and $blocks come from SeasonPlanService (frame), $goals are its goal items with skills, the carried doorlopend
	 * goals included. $over: the TC's changes per monday (see over()); $pool: per goal code a goal item of this age, for
	 * goals the TC adds that are not planned in the block (role "extra").
	 */
	public static function build( int $club, array $set, array $weeks, array $blocks, array $goals, ?string $age, array $over = [], array $pool = [] ): array {
		$by = [];
		foreach ( $goals as $g ) {
			$by[ (int) $g['block'] ][] = $g;
		}
		$why = self::principles( $club, $age );
		$cur = Leerlijn::enabled() ? Leerlijn::current() : null;
		$tnm = array_column( (array) ( $cur['data']['themes'] ?? [] ), 'name', 'code' ); // theme code => name
		$out = [];
		foreach ( $blocks as $b ) {
			$no     = (int) $b['no'];
			$list   = array_values( array_filter( $weeks, static fn( $w ) => $w['block'] === $no ) );
			$stages = self::stages( count( $list ), $set['themes'][ $no - 1 ]['stages'] ?? null );
			$of     = [];
			foreach ( $stages as $i => $count ) {
				for ( $k = 0; $k < $count; $k++ ) {
					$of[] = self::STAGES[ $i ];
				}
			}
			$plan = self::spread( $by[ $no ] ?? [], $of );
			$mine = array_column( $by[ $no ] ?? [], null, 'goal' );
			$rows = [];
			foreach ( $list as $i => $w ) {
				$g  = $plan[ $i ] ?? [];
				$ch = $over[ $w['monday'] ] ?? null;
				if ( $ch && null !== $ch['goals'] ) {
					$g = [];
					foreach ( $ch['goals'] as $code ) {
						$x = $mine[ $code ] ?? ( isset( $pool[ $code ] ) ? [ 'role' => 'extra' ] + $pool[ $code ] : null );
						if ( $x ) {
							$g[] = $x;
						}
					}
				}
				$lead = null;
				if ( $ch && '' !== $ch['lead'] ) {
					$lead = current( array_filter( $g, static fn( $x ) => $x['goal'] === $ch['lead'] ) ) ?: null;
				}
				foreach ( [ 'accent', '' ] as $role ) {
					foreach ( $g as $x ) {
						if ( null === $lead && $role === $x['role'] ) {
							$lead = $x;
						}
					}
				}
				$lead ??= $g[0] ?? null;
				$prin   = $ch && $ch['principle'] ? self::principle( self::principle_row( $ch['principle'] ), $age ) : null;
				$rows[] = [
					'monday'    => $w['monday'],
					'week'      => $w['week'],
					'n'         => $w['n'],
					'stage'     => $of[ $i ] ?? 'T',
					'lead'      => $lead ? $lead['goal'] : null,
					'goals'     => array_map( static fn( $x ) => [ 'goal' => $x['goal'], 'name' => $x['name'], 'role' => $x['role'], 'theme' => $x['theme'] ?? '', 'theme_name' => (string) ( $tnm[ $x['theme'] ?? '' ] ?? '' ), 'skills' => array_map( static fn( $k ) => [ 'code' => $k['code'], 'name' => $k['name'], 'phase' => $k['phase'] ], $x['skills'] ?? [] ) ], $g ),
					'principle' => $prin ?? ( $lead ? self::principle( $why[ $lead['goal'] ] ?? null, $age ) : null ),
					'note'      => $ch ? $ch['note'] : '',
					'changed'   => null !== $ch,
					// What the TC chose itself (the editor starts from it): own goal list, own principle.
					'own'       => [ 'goals' => $ch && null !== $ch['goals'], 'principle' => $ch ? $ch['principle'] : 0 ],
				];
			}
			$out[] = [ 'no' => $no, 'theme' => $b['theme'], 'from' => $b['from'], 'to' => $b['to'], 'stages' => $stages, 'weeks' => $rows ];
		}
		return $out;
	}

	/** A stored change row as build() reads it: goals (codes, or null = as spread), lead, principle id and note. */
	public static function over( array $r ): array {
		$goals = null;
		if ( null !== $r['goals'] && '' !== (string) $r['goals'] ) {
			$goals = array_values( array_filter( array_map( 'strval', (array) json_decode( (string) $r['goals'], true ) ) ) );
		}
		return [ 'goals' => $goals, 'lead' => (string) ( $r['lead_goal'] ?? '' ), 'principle' => (int) ( $r['principle'] ?? 0 ), 'note' => (string) ( $r['note'] ?? '' ) ];
	}

	/** The game principles the TC can choose for a week: all except the general ones. */
	public static function principle_list(): array {
		$cur = Leerlijn::enabled() ? Leerlijn::current() : null;
		$out = [];
		foreach ( (array) ( $cur['data']['principles'] ?? [] ) as $p ) {
			if ( Moments::ALL !== ( $p['moment'] ?? '' ) ) {
				$out[] = [ 'id' => (int) $p['id'], 'name' => (string) $p['name'], 'moment' => (string) ( $p['moment'] ?? '' ) ];
			}
		}
		return $out;
	}

	private static function principle_row( int $id ): ?array {
		$cur = Leerlijn::enabled() ? Leerlijn::current() : null;
		foreach ( (array) ( $cur['data']['principles'] ?? [] ) as $p ) {
			if ( (int) $p['id'] === $id ) {
				return $p;
			}
		}
		return null;
	}

	/** Goals per week index of a block, given the stage of every week. */
	private static function spread( array $goals, array $of ): array {
		$n = count( $of );
		if ( ! $n ) {
			return [];
		}
		$pick = static fn( string $role ) => array_values( array_filter( $goals, static fn( $g ) => $role === $g['role'] ) );
		$acc  = $pick( 'accent' );
		$new  = $pick( '' );
		$rep  = $pick( 'herhaling' );
		$run  = $pick( 'doorlopend' );
		$out  = array_fill( 0, $n, [] );
		// Accent: every week except terugblik (which gets everything below).
		foreach ( $of as $i => $st ) {
			if ( 'R' !== $st ) {
				$out[ $i ] = $acc;
			}
		}
		// New goals (and herhaling in aanleren) spread over the weeks of each stage.
		foreach ( [ 'A', 'T', 'V' ] as $st ) {
			$idx  = array_keys( array_filter( $of, static fn( $x ) => $x === $st ) );
			$pool = 'A' === $st ? array_merge( $rep, $new ) : $new;
			if ( ! $idx || ! $pool ) {
				continue;
			}
			$k = count( $idx );
			foreach ( $pool as $j => $g ) {
				$out[ $idx[ $j % $k ] ][] = $g;
			}
			// More weeks than goals: the later weeks of the stage take the goals again, in the same order.
			for ( $j = count( $pool ); $j < $k; $j++ ) {
				$out[ $idx[ $j ] ][] = $pool[ $j % count( $pool ) ];
			}
		}
		// Doorlopend: about half of them each week, taking turns.
		if ( $run ) {
			$per = max( 1, (int) ceil( count( $run ) / 2 ) );
			$c   = 0;
			foreach ( $of as $i => $st ) {
				if ( 'R' === $st ) {
					continue;
				}
				for ( $j = 0; $j < $per; $j++ ) {
					$out[ $i ][] = $run[ $c % count( $run ) ];
					++$c;
				}
			}
		}
		// Terugblik: every goal of the block, accent and herhaling first.
		foreach ( $of as $i => $st ) {
			if ( 'R' === $st ) {
				$out[ $i ] = array_merge( $acc, $rep, $new, $run );
			}
		}
		// One entry per goal and week.
		return array_map(
			static function ( $l ) {
				$seen = [];
				return array_values( array_filter( $l, static function ( $g ) use ( &$seen ) {
					if ( isset( $seen[ $g['goal'] ] ) ) {
						return false;
					}
					return $seen[ $g['goal'] ] = true;
				} ) );
			},
			$out
		);
	}

	/** Per goal code the principle most of its skills (core first) work on at this age. */
	private static function principles( int $club, ?string $age ): array {
		$cur = Leerlijn::enabled() ? Leerlijn::current() : null;
		if ( ! $cur || ! $age ) {
			return [];
		}
		$prin = array_column( (array) ( $cur['data']['principles'] ?? [] ), null, 'id' );
		$cnt  = [];
		foreach ( Leerlijn::skills_for( $club ) as $k ) {
			if ( empty( $k['goal'] ) || empty( $k['ages'][ $age ] ) || '-' === $k['ages'][ $age ] ) {
				continue;
			}
			$ids = array_filter( array_map( 'intval', explode( ',', (string) ( '' !== (string) ( $k['kern'] ?? '' ) ? $k['kern'] : ( $k['pr'] ?? '' ) ) ) ) );
			foreach ( $ids as $id ) {
				if ( isset( $prin[ $id ] ) && Moments::ALL !== ( $prin[ $id ]['moment'] ?? '' ) ) {
					$cnt[ $k['goal'] ][ $id ] = ( $cnt[ $k['goal'] ][ $id ] ?? 0 ) + 1;
				}
			}
		}
		$out = [];
		foreach ( $cnt as $goal => $ids ) {
			arsort( $ids );
			$out[ $goal ] = $prin[ array_key_first( $ids ) ];
		}
		return $out;
	}

	/** The principle with what fits this age: name, moment, coaching cue, als-dan rules and the coaching question. */
	private static function principle( ?array $p, ?string $age ): ?array {
		if ( ! $p || ! $age ) {
			return null;
		}
		$ages = Dataset::AGES;
		$at   = array_search( $age, $ages, true );
		$fits = static function ( array $x ) use ( $ages, $at ): bool {
			$from = isset( $x['van'] ) ? array_search( $x['van'], $ages, true ) : 0;
			$to   = isset( $x['tot'] ) ? array_search( $x['tot'], $ages, true ) : count( $ages );
			return false !== $at && $at >= $from && $at <= $to;
		};
		$rules = [];
		foreach ( (array) ( $p['alsdan'] ?? [] ) as $r ) {
			if ( '' !== trim( (string) ( $r['als'] ?? '' ) ) && $fits( (array) $r ) ) {
				$rules[] = [ 'als' => trim( (string) $r['als'] ), 'dan' => trim( (string) ( $r['dan'] ?? '' ) ) ];
			}
		}
		return [
			'id'       => (int) $p['id'],
			'name'     => (string) $p['name'],
			'moment'   => (string) ( $p['moment'] ?? '' ),
			'coach'    => (string) ( $p['coach'] ?? '' ),
			'rules'    => array_slice( $rules, 0, 3 ),
			'question' => Moments::question( $p, $age ),
		];
	}
}
