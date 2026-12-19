<?php
/**
 * Which learning goals of the leerlijn a training covers: found from its exercises (classified in the leerlijn) and
 * confirmed or added by the coach when he marks the training as given.
 *
 * @package OnlineBasketballCoach
 */

declare( strict_types=1 );

namespace OBC\Domain\Leerlijn;

use OBC\Domain\Plans\ExerciseService;

defined( 'ABSPATH' ) || exit;

final class Trained {

	public const MAX = 40;

	private static array $ex = [];

	/** "L004,m:L022" → ['auto' => ['L004'], 'manual' => ['L022']]. */
	public static function codes_in( $csv ): array {
		$out = [ 'auto' => [], 'manual' => [] ];
		foreach ( explode( ',', (string) $csv ) as $p ) {
			$p   = strtoupper( trim( $p ) );
			$man = str_starts_with( $p, 'M:' );
			$c   = $man ? substr( $p, 2 ) : $p;
			if ( preg_match( '/^L\d{3}$/', $c ) ) {
				$out[ $man ? 'manual' : 'auto' ][] = $c;
			}
		}
		$out['auto']   = array_values( array_unique( $out['auto'] ) );
		$out['manual'] = array_values( array_diff( array_unique( $out['manual'] ), $out['auto'] ) );
		return $out;
	}

	public static function codes_out( array $auto, array $manual ): string {
		$manual = array_diff( $manual, $auto );
		return implode( ',', array_merge( $auto, array_map( static fn( $c ) => 'm:' . $c, $manual ) ) );
	}

	/** Only codes of goals in the published leerlijn, at most MAX. */
	public static function valid( $list ): array {
		$goals = Leerlijn::goals();
		$out   = [];
		foreach ( is_array( $list ) ? $list : [] as $c ) {
			$c = strtoupper( trim( (string) $c ) );
			if ( isset( $goals[ $c ] ) && ! in_array( $c, $out, true ) ) {
				$out[] = $c;
			}
		}
		return array_slice( $out, 0, self::MAX );
	}

	private static function exercise( int $id ): ?array {
		if ( ! array_key_exists( $id, self::$ex ) ) {
			$r               = ExerciseService::find_any( $id );
			self::$ex[ $id ] = $r ? [ 'title' => (string) $r['title'], 'skills' => (string) ( $r['lrn_skills'] ?? '' ), 'ages' => (string) ( $r['lrn_ages'] ?? '' ) ] : null;
		}
		return self::$ex[ $id ];
	}

	/**
	 * Goals the parts of a training cover at an age: ['goals' => [code => [part titles]], 'none' => [titles]].
	 * A part counts for a goal when its exercise is classified for the age and has an active skill of that goal there
	 * (the same rule as the leerlijn page). Free parts and unclassified exercises go to 'none'.
	 */
	public static function from_blocks( array $blocks, ?string $age, int $club = 0 ): array {
		$skills = Leerlijn::skills_for( $club );
		$by     = [];
		$none   = [];
		$sk     = [];
		foreach ( $blocks as $b ) {
			foreach ( (array) ( $b['items'] ?? [] ) as $it ) {
				if ( ! is_array( $it ) ) {
					continue;
				}
				$eid   = (int) ( $it['exercise_id'] ?? 0 );
				$ex    = $eid ? self::exercise( $eid ) : null;
				$title = trim( $ex ? $ex['title'] : (string) ( $it['title'] ?? '' ) );
				if ( '' === $title ) {
					continue;
				}
				$hit = [];
				if ( $ex && $age ) {
					$ages = Classifier::ages_in( $ex['ages'] );
					if ( isset( $ages[ $age ] ) ) {
						foreach ( Classifier::skill_codes( $ex['skills'] ) as $sc ) {
							$s = $skills[ $sc ] ?? null;
							if ( $s && ! empty( $s['ages'][ $age ] ) ) {
								$hit[ $s['goal'] ] = true;
								$sk[ $sc ]         = $s['goal'];
							}
						}
					}
				}
				if ( $hit ) {
					foreach ( array_keys( $hit ) as $g ) {
						$by[ $g ][] = $title;
					}
				} else {
					$none[] = $title;
				}
			}
		}
		return [ 'goals' => array_map( static fn( $t ) => array_values( array_unique( $t ) ), $by ), 'none' => array_values( array_unique( $none ) ), 'skills' => $sk ];
	}

	/**
	 * The goals of one given training: [code => ['parts' => titles, 'manual' => bool]]. A training given before goals
	 * were kept (lrn_goals empty) counts with the goals found in its exercises.
	 */
	public static function of_training( array $r, ?string $age ): array {
		return self::of_training_with_skills( $r, $age )[0];
	}

	/**
	 * The goals of one given training and the skills its exercises trained: [goals, [skill code => true]]. A skill only
	 * counts when its goal is one of the training's goals (a goal taken off at "Training gegeven" does not count).
	 */
	public static function of_training_with_skills( array $r, ?string $age, int $club = 0 ): array {
		$all   = self::from_blocks( json_decode( (string) $r['blocks'], true ) ?: [], $age, $club );
		$found = $all['goals'];
		$set   = null === ( $r['lrn_goals'] ?? null ) ? [ 'auto' => array_keys( $found ), 'manual' => [] ] : self::codes_in( $r['lrn_goals'] );
		$out = [];
		foreach ( $set['auto'] as $c ) {
			$out[ $c ] = [ 'parts' => $found[ $c ] ?? [], 'manual' => false ];
		}
		foreach ( $set['manual'] as $c ) {
			$out[ $c ] = [ 'parts' => [], 'manual' => true ];
		}
		$skills = [];
		foreach ( $all['skills'] as $sc => $g ) {
			if ( isset( $out[ $g ] ) ) {
				$skills[ $sc ] = true;
			}
		}
		return [ $out, $skills ];
	}
}
