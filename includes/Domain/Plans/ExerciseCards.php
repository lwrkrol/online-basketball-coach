<?php
namespace OBC\Domain\Plans;

use OBC\Domain\Leerlijn\Classifier;
use OBC\Domain\Leerlijn\Leerlijn;
use OBC\Infrastructure\Context;
use OBC\Infrastructure\ApiException;

defined( 'ABSPATH' ) || exit;

/**
 * Exercise cards (as TC Portaal): one A4 per exercise that the coach takes into the hall. Besides the exercise itself
 * (texts, drawings, the card fields) a card shows, for one age: the learning goal the exercise trains, its phase at
 * that age (aanleren, toepassen, verfijnen), the game principles (when the learning line has them) and the three forms
 * of that goal (a basic form, a form with opposition and a game form), so the coach can make it easier or harder.
 */
final class ExerciseCards {

	public const AGES = [ 'U10', 'U12', 'U14', 'U16', 'U18', 'U20' ];
	public const MAX  = 40;

	public function __construct( private Context $ctx ) {}

	/**
	 * GET exercises/kaarten?ids=1,2&age=U12: the cards of these exercises (in this order). Without an age each card
	 * takes the first age the exercise is classified for.
	 */
	public function cards( array $ids, ?string $age ): array {
		$ids = array_slice( array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) ), 0, self::MAX );
		if ( ! $ids ) {
			throw ApiException::invalid( 'no_exercises', __( 'Kies een of meer oefeningen.', 'online-basketball-coach' ) );
		}
		$age  = in_array( $age, self::AGES, true ) ? $age : null;
		$ex   = new ExerciseService( $this->ctx );
		$list = $ex->list( [], $ids );
		$by   = array_column( $list['items'], null, 'id' );
		$raw  = array_column( ExerciseService::rows_visible( $this->ctx ), null, 'id' );

		$cur    = Leerlijn::current();
		$goals  = Leerlijn::goals();
		$skills = Leerlijn::skills();
		$themes = array_column( (array) ( $cur['data']['themes'] ?? [] ), 'name', 'code' );
		$prin   = array_column( (array) ( $cur['data']['principles'] ?? [] ), null, 'id' );

		$cards = [];
		foreach ( $ids as $id ) {
			if ( ! isset( $by[ $id ] ) ) {
				continue;
			}
			$item    = $by[ $id ];
			$ages    = Classifier::ages_in( $raw[ $id ]['lrn_ages'] ?? '' );
			$a       = $age ?? ( array_values( array_intersect( self::AGES, array_keys( $ages ) ) )[0] ?? null );
			$codes   = array_values( array_filter( Classifier::skill_codes( $raw[ $id ]['lrn_skills'] ?? '' ), static fn( $c ) => isset( $skills[ $c ] ) ) );
			$goal    = $this->main_goal( $codes, $skills, $a );
			$g       = $goal ? ( $goals[ $goal ] ?? null ) : null;
			$cards[] = [
				'item'       => $item,
				'age'        => $a,
				'ages'       => array_values( array_intersect( self::AGES, array_keys( $ages ) ) ),
				'phase'      => $a ? ( $ages[ $a ] ?? null ) : null,
				'ssg'        => ExerciseService::is_ssg( $raw[ $id ]['tags'] ?? null, (string) $item['title'] ),
				'goal'       => $g ? [ 'code' => $goal, 'name' => (string) $g['name'], 'look' => (string) ( $g['look'] ?? '' ), 'theme' => (string) ( $themes[ $g['theme'] ?? '' ] ?? '' ) ] : null,
				'skills'     => array_values( array_map( static fn( $c ) => (string) $skills[ $c ]['name'], array_filter( $codes, static fn( $c ) => ( $skills[ $c ]['goal'] ?? '' ) === $goal ) ) ),
				'principles' => $this->principles( $codes, $skills, $goal, $prin ),
				'forms'      => $g ? $this->forms( $id, $goal, $skills, $a, $raw ) : [],
			];
		}
		return [
			'cards'    => $cards,
			'age'      => $age,
			'diagrams' => $list['diagrams'] ?? null,
			'phases'   => $list['phases'] ?? [],
		];
	}

	/** The goal with most of the exercise's skills; at an age, skills that belong there count first. */
	private function main_goal( array $codes, array $skills, ?string $age ): ?string {
		$score = [];
		foreach ( $codes as $c ) {
			$g = (string) ( $skills[ $c ]['goal'] ?? '' );
			if ( '' === $g ) {
				continue;
			}
			$score[ $g ] = ( $score[ $g ] ?? 0 ) + ( $age && ! empty( $skills[ $c ]['ages'][ $age ] ) ? 10 : 1 );
		}
		if ( ! $score ) {
			return null;
		}
		arsort( $score );
		return (string) array_key_first( $score );
	}

	/** Game principles of the exercise's skills in that goal (core first, at most two): [{name, moment}]. */
	private function principles( array $codes, array $skills, ?string $goal, array $prin ): array {
		if ( ! $prin ) {
			return [];
		}
		$count = [];
		foreach ( $codes as $c ) {
			$s = $skills[ $c ];
			if ( $goal && ( $s['goal'] ?? '' ) !== $goal ) {
				continue;
			}
			$kern = array_filter( explode( ',', (string) ( $s['kern'] ?? '' ) ) );
			foreach ( array_filter( explode( ',', (string) ( $s['pr'] ?? '' ) ) ) as $p ) {
				$count[ $p ] = ( $count[ $p ] ?? 0 ) + ( in_array( $p, $kern, true ) ? 3 : 1 );
			}
		}
		arsort( $count );
		$out = [];
		foreach ( array_keys( $count ) as $p ) {
			if ( isset( $prin[ $p ] ) && count( $out ) < 2 ) {
				$out[] = [ 'name' => (string) $prin[ $p ]['name'], 'moment' => (string) ( $prin[ $p ]['moment'] ?? '' ) ];
			}
		}
		return $out;
	}

	/**
	 * Exercises for a goal, best first: the most skills of that goal, then those that fit the age, then the central bank
	 * and own exercises before other coaches', then by title.
	 */
	private function rank( string $goal, array $skills, ?string $age, array $rows ): array {
		$score = [];
		foreach ( $rows as $id => $r ) {
			$n = 0;
			foreach ( Classifier::skill_codes( $r['lrn_skills'] ?? '' ) as $c ) {
				if ( ( $skills[ $c ]['goal'] ?? '' ) === $goal ) {
					++$n;
				}
			}
			if ( $n ) {
				$score[ $id ] = [ $n, $age && isset( Classifier::ages_in( $r['lrn_ages'] ?? '' )[ $age ] ) ? 1 : 0, (string) $r['title'] ];
			}
		}
		uasort( $score, static fn( $a, $b ) => [ $b[1], $b[0], $a[2] ] <=> [ $a[1], $a[0], $b[2] ] );
		return array_map( 'intval', array_keys( $score ) );
	}

	/**
	 * The three forms of a goal at an age: a basic form (phase aanleren), a form with opposition (toepassen or
	 * verfijnen) and a game form (small sided game). The exercise of the card takes its own place; the others are the
	 * best fitting exercise the coach can see, or empty when there is none. [{kind: basis|weerstand|spelvorm, id, title, self}]
	 */
	private function forms( int $id, string $goal, array $skills, ?string $age, array $rows ): array {
		$rank = $this->rank( $goal, $skills, $age, $rows );
		$kind = function ( int $x ) use ( $rows, $age ): string {
			$r = $rows[ $x ];
			if ( ExerciseService::is_ssg( $r['tags'] ?? null, (string) $r['title'] ) ) {
				return 'spelvorm';
			}
			$ph = $age ? ( Classifier::ages_in( $r['lrn_ages'] ?? '' )[ $age ] ?? '' ) : '';
			return 'A' === $ph ? 'basis' : ( '' === $ph && ! $age ? 'basis' : 'weerstand' );
		};
		$own = isset( $rows[ $id ] ) ? $kind( $id ) : null;
		$out = [];
		foreach ( [ 'basis', 'weerstand', 'spelvorm' ] as $k ) {
			if ( $own === $k ) {
				$out[] = [ 'kind' => $k, 'id' => $id, 'title' => (string) $rows[ $id ]['title'], 'self' => true ];
				continue;
			}
			$pick = null;
			foreach ( $rank as $x ) {
				if ( $x !== $id && ( ! $age || isset( Classifier::ages_in( $rows[ $x ]['lrn_ages'] ?? '' )[ $age ] ) ) && $kind( $x ) === $k ) {
					$pick = $x;
					break;
				}
			}
			$out[] = [ 'kind' => $k, 'id' => $pick, 'title' => $pick ? (string) $rows[ $pick ]['title'] : '', 'self' => false ];
		}
		return $out;
	}
}
